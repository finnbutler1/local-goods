<?php

namespace Tests\Feature;

use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The clean-up on January 1, 2027 with the seed's own two fictional samples
 * in the table, as on live: they hold no real person's data and stay, while
 * every real application sent in 2026 goes, as Privacy promised.
 */
class PurgeKeepsTheSamplesTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    private const SAMPLES = ['Nineteenth Street Tea House', 'Desk & Dumpling'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    /** The samples and their steps, every column. */
    private function samples(): array
    {
        $ids = DB::table('merchant_applications')->whereIn('business_name', self::SAMPLES)->orderBy('id')->pluck('id');

        return [
            DB::table('merchant_applications')->whereIn('id', $ids)->orderBy('id')->get()->toArray(),
            DB::table('merchant_application_events')->whereIn('merchant_application_id', $ids)->orderBy('id')->get()->toArray(),
        ];
    }

    public function test_january_first_deletes_every_real_application_and_neither_sample(): void
    {
        $before = $this->samples();
        $this->assertCount(2, $before[0]);
        $this->assertCount(5, $before[1], 'their steps');
        $this->assertSame([1, 1], array_map(fn ($row) => (int) $row->is_sample, $before[0]));
        $this->assertTrue(collect($before[0])->every(fn ($row) => $row->created_at < '2027-01-01'), 'sent in 2026, so only the mark keeps them');

        [$sent] = $this->apply();
        $waiting = $this->checked(['contact_email' => 'waiting@example.com']);
        $approved = $this->approved(['contact_email' => 'approved@example.com']);
        $declined = app(MerchantApplications::class)->decline($checked = $this->checked(['contact_email' => 'declined@example.com']), $this->staff(), 'Outside control.', $this->reviewed($checked));
        // A real shop may use a sample's name: the name must not save it.
        [$sameName] = $this->apply(['business_name' => self::SAMPLES[0], 'contact_email' => 'same-name@example.com']);
        $real = [$sent->id, $waiting->id, $approved->id, $declined->id, $sameName->id];

        $this->travelTo(Carbon::parse('2027-01-01 03:30', 'America/New_York'));
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 5 merchant application(s)')->assertSuccessful();

        $this->assertSame(0, MerchantApplication::whereIn('id', $real)->count());
        $this->assertSame(0, DB::table('merchant_application_events')->whereIn('merchant_application_id', $real)->count());
        $this->assertSame(0, MerchantApplication::where('is_sample', false)->count());
        $this->assertEquals($before, $this->samples(), 'the samples and their steps are untouched');
    }

    public function test_the_twelve_month_rule_never_takes_the_samples_either(): void
    {
        $before = $this->samples();

        $this->travelTo('2028-06-01 12:00');
        $this->artisan('applications:purge')->expectsOutputToContain('Deleted 0 merchant application(s)')->assertSuccessful();

        $this->assertEquals($before, $this->samples());
    }
}
