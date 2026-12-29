<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\MerchantApplication;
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
}
