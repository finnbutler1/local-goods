<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantChangeRequest;
use App\Models\MerchantStatusChange;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\TestCase;

/**
 * applications:purge (retention): deletes non-sample applications, with
 * their steps, 12 months after their last step; applications sent on or
 * before the promised date (2026-12-31) go once it has passed. Samples,
 * newer ones and any merchant made from them stay. Counts only.
 */
class PurgeApplicationsTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    /** The shop's row exists from the moment it starts setting up. */
    private function startedShop(MerchantApplication $application): Merchant
    {
        app(MerchantApplications::class)->startOnboarding($application);

        return $application->fresh()->merchant;
    }

    private function nonSampleIds(): array
    {
        return MerchantApplication::where('is_sample', false)->orderBy('id')->pluck('id')->all();
    }

    public function test_the_promised_date_deletes_every_application_sent_in_2026_once_it_has_passed(): void
    {
        $this->travelTo('2026-11-15 12:00');
        [$old] = $this->apply();
        $live = $this->approved(['contact_email' => 'merchant@example.com']);
        app(MerchantApplications::class)->startOnboarding($live);
        [$sample] = app(MerchantApplications::class)->submit($this->applicationData(['contact_email' => 's@example.com']), District::default(), isSample: true);
        $this->travelTo(Carbon::parse('2026-12-31 23:30', 'America/New_York'));
        [$lastMinute] = $this->apply(['contact_email' => 'late@example.com']);
        $this->travelTo(Carbon::parse('2027-01-01 00:30', 'America/New_York'));
        [$new] = $this->apply(['contact_email' => 'new@example.com']);
        $merchant = $live->fresh()->merchant;

        // Still 2026 in DC: nothing is due yet.
        $this->travelTo(Carbon::parse('2026-12-31 23:59', 'America/New_York'));
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 0 merchant application(s)')->assertSuccessful();

        $this->travelTo(Carbon::parse('2027-01-01 03:30', 'America/New_York'));
        $this->artisan('applications:purge')
            ->expectsOutputToContain('Deleted 3 merchant application(s)')
            ->doesntExpectOutputToContain('example.com')
            ->doesntExpectOutputToContain('Kettle')
            ->assertSuccessful();

        $this->assertSame([$new->id], $this->nonSampleIds());
        $this->assertSame(0, DB::table('merchant_application_events')->whereIn('merchant_application_id', [$old->id, $live->id, $lastMinute->id])->count());
        $this->assertTrue(MerchantApplication::whereKey($sample->id)->exists());
        $this->assertNotNull($merchant->fresh(), 'the merchant made from it stays');
    }

    public function test_after_that_an_application_goes_twelve_months_after_its_last_step(): void
    {
        $this->travelTo('2027-02-01 12:00');
        [$quiet] = $this->apply();                                     // last step: when it was sent
        $this->travelTo('2027-02-01 12:00');
        $decided = $this->checked(['contact_email' => 'decided@example.com']);
        $this->travelTo('2027-06-01 12:00');
        app(MerchantApplications::class)->approve($decided, $this->staff(), 'Independent, inside the district.', $this->reviewed($decided));   // last step in June

        $this->travelTo('2028-02-01 11:59');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 0 merchant application(s)')->assertSuccessful();

        $this->travelTo('2028-02-01 12:01');
        $this->artisan('applications:purge', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 merchant application(s)')->assertSuccessful();
        $this->assertCount(2, $this->nonSampleIds(), 'a dry run deletes nothing');

        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->assertSuccessful();
        $this->assertSame([$decided->id], $this->nonSampleIds(), 'the one decided in June is kept until June 2028');

        $this->travelTo('2028-06-01 12:01');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->assertSuccessful();
        $this->assertSame([], $this->nonSampleIds());
        $this->assertGreaterThan(0, MerchantApplication::where('is_sample', true)->count());
    }

    /** Kept with the shop, then seven years after it leaves (ADR 0058). */
    public function test_a_joined_shops_application_goes_seven_years_after_the_shop_left(): void
    {
        $this->travelTo('2027-02-01 12:00');
        $shop = $this->startedShop($application = $this->approved());
        $shop->forceFill(['live_at' => now()])->save();
        MerchantStatusChange::create(['merchant_id' => $shop->id, 'action' => MerchantStatusChange::SUSPENDED, 'reason' => 'Example reason.']);
        MerchantChangeRequest::create(['merchant_id' => $shop->id, 'kind' => 'name', 'old_details' => ['legal_name' => 'Example One'], 'new_details' => ['legal_name' => 'Example Two'],
            'status' => MerchantChangeRequest::DECLINED, 'decided_at' => now()]);

        $this->travelTo('2031-02-01 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 0 merchant application(s)')->assertSuccessful();
        $shop->forceFill(['left_at' => now()])->save();
        $this->travelTo('2038-01-31 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 0 merchant application(s)')->assertSuccessful();
        $this->assertSame('Kettle & Crumb LLC', $shop->fresh()->legal_name);

        $this->travelTo('2038-02-02 12:00');
        $this->artisan('applications:purge', ['--dry-run' => true])->expectsOutputToContain('Would clear the legal name and license number of 1 shop(s)')->assertSuccessful();
        $this->assertSame('Kettle & Crumb LLC', $shop->fresh()->legal_name, 'a dry run clears nothing');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->doesntExpectOutputToContain('Kettle')->assertSuccessful();

        $this->assertSame([null, null], [$shop->fresh()->legal_name, $shop->fresh()->licence_number]);
        $this->assertSame('Kettle & Crumb', $shop->fresh()->name, 'the money records still say which shop');
        foreach (['merchant_application_statements', 'merchant_application_checks', 'merchant_application_events'] as $table) {
            $this->assertSame(0, DB::table($table)->where('merchant_application_id', $application->id)->count(), $table);
        }
        $this->assertSame(0, MerchantStatusChange::where('merchant_id', $shop->id)->count() + MerchantChangeRequest::where('merchant_id', $shop->id)->count());
    }

    public function test_a_shop_that_never_finished_loses_its_legal_name_with_its_application(): void
    {
        $this->travelTo('2027-02-01 12:00');
        $shop = $this->startedShop($this->approved());
        $this->travelTo('2028-01-31 12:00');
        $this->artisan('applications:purge')->assertSuccessful();
        $this->assertNotNull($shop->fresh()->legal_name);
        $this->travelTo('2028-02-02 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->assertSuccessful();
        $this->assertSame([null, null], [$shop->fresh()->legal_name, $shop->fresh()->licence_number]);
    }

    /** Deleted on January 1, 2027 as promised, also when the shop joined; what the shop itself still needs stays. */
    public function test_the_2026_promise_wins_over_keeping_it_with_the_shop(): void
    {
        $this->travelTo('2026-12-30 12:00');
        $shop = $this->startedShop($this->approved());
        $shop->forceFill(['live_at' => now()])->save();
        $this->travelTo('2027-01-02 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->assertSuccessful();
        $this->assertSame('Kettle & Crumb LLC', $shop->fresh()->legal_name);
    }

    /** The form before ADR 0058 said twelve months to everyone, and had nothing to sign. */
    public function test_a_joined_shop_that_never_signed_keeps_the_older_twelve_month_promise(): void
    {
        $this->travelTo('2027-02-01 12:00');
        $application = $this->approved();
        $this->startedShop($application)->forceFill(['live_at' => now()])->save();
        DB::table('merchant_application_statements')->delete();
        $this->travelTo('2028-02-02 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 1 merchant application(s)')->assertSuccessful();
    }
}
