<?php

namespace Tests\Feature;

use App\Models\Bid;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\CreditLedger;
use App\Services\EmployerMetrics;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/**
 * The employer dashboard's "got out into the neighborhood" numbers, on a
 * small hand-built history where every answer can be counted by eye, and
 * nothing about fewer than 5 people (ADR 0060).
 */
class EmployerMetricsTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase;

    private Employer $employer;

    /** @var list<Employee> */
    private array $staff;

    private Merchant $cafe;

    private Merchant $books;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-15 12:00', 'America/New_York'));

        $district = $this->inTheDistrict()['district_id'];
        $bid = Bid::create(['name' => 'Golden Triangle', 'city' => 'Washington, DC']);   // not linked: one test seeds the demo BID on top
        $this->employer = Employer::create(['district_id' => $district, 'name' => 'Meridian Policy Group', 'monthly_allowance_cents' => 15000, 'staff_count' => 120]);
        $this->staff = array_map(fn ($n) => Employee::create(['employer_id' => $this->employer->id, 'display_name' => "Employee {$n}"]), range(1, 10));
        $this->cafe = Merchant::create(['name' => 'Farragut Grind', 'category' => 'cafe', 'address' => '1 Test St NW', ...$this->inTheDistrict()]);
        $this->books = Merchant::create(['name' => 'Page & Quill Books', 'category' => 'retail', 'address' => '2 Test St NW', ...$this->inTheDistrict()]);
    }

    private function redemption(int $employee, Merchant $merchant, int $cents, string $when, string $status = Redemption::STATUS_APPROVED): void
    {
        $at = Carbon::parse($when, 'America/New_York')->utc();
        $redemption = Redemption::create([
            'employee_id' => $this->staff[$employee]->id, 'merchant_id' => $merchant->id, 'amount_cents' => $cents,
            'status' => $status, 'scored_by' => 'seed', 'created_at' => $at,
        ]);
        // The figures are read from the ledger (ADR 0060): its own line, then how it ended.
        $line = ['redemption_id' => $redemption->id, 'employee_id' => $redemption->employee_id, 'description' => 'Synthetic test line', 'created_at' => $at];
        CreditLedgerEntry::create($line + ['type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents]);
        match ($status) {
            Redemption::STATUS_APPROVED => app(CreditLedger::class)->creditMerchant($redemption, $at),
            Redemption::STATUS_REJECTED => CreditLedgerEntry::create($line + ['type' => CreditLedgerEntry::TYPE_REVIEW_REJECTED, 'amount_cents' => $cents]),
            default => null,
        };
    }

    /** Five people by Oct 6, five more by Oct 14: the page shows the first five's update and nothing after it. */
    public function test_each_number_on_a_history_counted_by_hand(): void
    {
        $this->redemption(0, $this->cafe, 500, '2026-09-20 09:00');      // last month
        // Just after midnight on Oct 1 in DC (still Sep 30 in UTC) counts as October.
        $this->redemption(2, $this->cafe, 300, '2026-10-01 00:05');
        $this->redemption(0, $this->cafe, 650, '2026-10-02 08:30');      // back at a known place
        $this->redemption(5, $this->cafe, 900, '2026-10-02 19:30', Redemption::STATUS_UNDER_REVIEW);
        $this->redemption(1, $this->cafe, 700, '2026-10-05 09:15');      // first time there
        $this->redemption(3, $this->cafe, 400, '2026-10-05 09:30');
        $this->redemption(0, $this->books, 2400, '2026-10-06 08:00');    // first time there
        $this->redemption(4, $this->books, 1000, '2026-10-06 10:00');    // the fifth person
        $this->redemption(1, $this->cafe, 725, '2026-10-06 23:50');      // same day, same pair again
        $this->assertNothingShows('Five have spent, but nobody after them yet');

        foreach (range(5, 8) as $n) {
            $this->redemption($n, $this->cafe, 1111, '2026-10-07 09:00');
        }
        $this->redemption(6, $this->books, 4000, '2026-10-09 18:00', Redemption::STATUS_REJECTED);
        $this->assertNothingShows('Four people after them');
        $this->redemption(9, $this->cafe, 1111, '2026-10-14 09:00');     // the fifth of the second group
        $this->redemption(9, $this->cafe, 1111, '2026-10-15 09:00');     // today: not in any update yet

        // Eight of the ten were given credits. One of them left since, and still counts (ADR 0061).
        foreach (range(0, 7) as $n) {
            CreditAllocation::create(['employer_id' => $this->employer->id, 'employee_id' => $this->staff[$n]->id, 'amount_cents' => 5000, 'allocated_at' => Carbon::parse('2026-09-01 09:00', 'America/New_York')->utc()]);
        }
        $this->staff[7]->forceFill(['left_at' => now()])->save();
        $m = app(EmployerMetrics::class)->for($this->employer);

        $this->assertTrue($m['enough']);
        $this->assertSame(['2026-10-15', '2026-10-07 00:00'], [$m['updated']->toDateString(), $m['through']->format('Y-m-d H:i')]);
        $this->assertSame([9, 8, 120], [$m['enrolled'], $m['given_people'], $m['staff']]);
        $this->assertSame([5, 63, 4], [$m['redeemers'], $m['participation_pct'], $m['staff_pct']], '5 of 8, and 5 of 120, rounded');
        $this->assertSame([2, 2], [$m['participating'], $m['businesses']]);
        $this->assertSame([7, 5], [$m['visits'], $m['first_visits']]);
        $this->assertSame(300 + 650 + 700 + 400 + 2400 + 1000 + 725, $m['spent_cents']);
        $this->assertSame(1, $m['held_count'], 'That one waits, but not how much');
        $this->assertArrayNotHasKey('held_cents', $m);
    }

    private function assertNothingShows(string $why): void
    {
        $m = app(EmployerMetrics::class)->for($this->employer);
        $this->assertFalse($m['enough'], $why);
        foreach (['updated', 'through', 'held_count', 'redeemers', 'participation_pct', 'staff_pct', 'visits', 'businesses', 'first_visits', 'spent_cents'] as $figure) {
            $this->assertNull($m[$figure], $why.': '.$figure);
        }
    }

    public function test_categories_are_for_the_last_finished_month_and_small_ones_join_other(): void
    {
        $gym = Merchant::create(['name' => 'Example Gym', 'category' => 'fitness', 'address' => '3 Test St NW', ...$this->inTheDistrict()]);
        foreach (range(0, 5) as $n) {
            $this->redemption($n, $this->cafe, 1000 + $n, '2026-09-10 09:00');
            $this->redemption($n, $this->books, 700 + $n, '2026-09-11 09:00');
        }
        $this->redemption(0, $gym, 300, '2026-09-12 09:00');
        $this->redemption(6, $this->cafe, 9900, '2026-10-02 09:00');     // this month: not in it

        $m = app(EmployerMetrics::class)->for($this->employer);
        $this->assertSame('2026-09', $m['categories_month']->format('Y-m'));
        // The gym alone is one person's, so the shops joined it: nobody can take the total apart.
        $this->assertSame([['label' => 'Food & drink', 'cents' => 6015], ['label' => 'Other', 'cents' => 4215 + 300]], $m['categories']);

        $this->travelTo(Carbon::parse('2026-10-04 12:00', 'America/New_York'));
        $this->assertSame('2026-08', app(EmployerMetrics::class)->for($this->employer)['categories_month']->format('Y-m'), 'September opens on the 5th');
    }

    public function test_the_trend_has_eight_monday_weeks_of_people_and_no_dollars(): void
    {
        foreach (range(0, 4) as $n) {
            $this->redemption($n, $this->cafe, 500, '2026-08-24 09:00');  // Monday of the oldest week
        }
        $this->redemption(0, $this->cafe, 600, '2026-08-23 09:00');      // the Sunday before: outside
        $this->redemption(1, $this->cafe, 700, '2026-10-12 09:00');      // this week, one person
        $this->redemption(2, $this->cafe, 800, '2026-10-05 10:00', Redemption::STATUS_UNDER_REVIEW);

        $weeks = app(EmployerMetrics::class)->for($this->employer)['weeks'];

        $this->assertSame(['2026-08-24', '2026-10-12'], [$weeks[0]['start']->toDateString(), $weeks[7]['start']->toDateString()]);
        $this->assertSame([5, 0, 0, 0, 0, 0, null, null], array_column($weeks, 'people'), 'October has no update yet; the week of Sep 28 has its September days');
        $this->assertSame([false, true, true], array_column(array_slice($weeks, 5), 'later'));
        $this->assertSame(['start', 'people', 'later'], array_keys($weeks[0]));
    }

    public function test_no_redemptions_gives_nothing_to_show_not_errors(): void
    {
        $m = app(EmployerMetrics::class)->for($this->employer);

        $this->assertSame([false, null, null, [], null], [$m['enough'], $m['visits'], $m['spent_cents'], $m['categories'], $m['held_count']]);
    }

    public function test_the_seeded_demo_has_a_trend_in_every_week(): void
    {
        $this->travelBack();
        $this->seed(DatabaseSeeder::class); // a second employer, the demo's Meridian

        $m = app(EmployerMetrics::class)->for(Employer::latest('id')->firstOrFail());

        $this->assertSame(40, $m['enrolled']);
        foreach (array_slice($m['weeks'], 0, 7) as $week) {
            $this->assertNotSame(0, $week['people'], 'Week of '.$week['start']->toDateString());
        }
    }

    /** ADR 0047 step 2: participating businesses are approved and live in the employer's district, never by the employer's own BID link (retired). */
    public function test_participating_businesses_are_the_districts_approved_and_live_merchants(): void
    {
        $metrics = app(EmployerMetrics::class);
        $this->assertSame(2, $metrics->for($this->employer)['participating']);

        $this->books->forceFill(['live_at' => null])->saveQuietly();
        $this->assertSame(1, $metrics->for($this->employer)['participating'], 'Not live yet: not counted');

        $this->employer->update(['district_id' => null]);
        $this->assertSame(0, $metrics->for($this->employer->fresh())['participating'], 'No district: no participating businesses');
        $this->assertSame(0, Merchant::redeemableFor($this->staff[0]->fresh())->count(), 'No district: the wallet lists no merchant');
    }
}
