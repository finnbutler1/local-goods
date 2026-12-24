<?php

namespace Tests\Feature;

use App\Models\MoneyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The daily money check's record (ADR 0051): once a day, again the same day
 * only after an error or a crash, and overdue after 24 hours with none finished.
 */
class MoneyCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-28 09:00', 'UTC'));
    }

    public function test_it_runs_once_a_day_in_dc(): void
    {
        $check = MoneyCheck::start();
        $this->assertSame(['2026-12-28', 'running', 1], [$check->ran_on, $check->status, $check->attempts]);
        $this->assertNull(MoneyCheck::start(), 'Another server: it is running');

        $this->assertTrue($check->finish(MoneyCheck::STATUS_FAILED, false, ['Example mismatch.'], 7000));
        $check = MoneyCheck::sole();
        $this->assertSame(['failed', false, 1, ['Example mismatch.'], 7000, null], [$check->status, $check->fully_checked, $check->mismatch_count, $check->mismatches, $check->open_shortfall_cents, $check->error]);
        $this->assertNull(MoneyCheck::start(), 'It finished, even though it found a problem');

        $this->travelTo(Carbon::parse('2026-12-29 04:59', 'UTC'));
        $this->assertNull(MoneyCheck::start(), 'Still December 28 in DC');
        $this->travelTo(Carbon::parse('2026-12-29 05:00', 'UTC'));
        $this->assertSame('2026-12-29', MoneyCheck::start()->ran_on);
    }

    public function test_after_an_error_it_can_run_again_the_same_day(): void
    {
        $this->assertTrue(MoneyCheck::start()->fail('Stripe could not be reached.'));
        $this->assertSame('error', MoneyCheck::sole()->status);

        $again = MoneyCheck::start();
        $this->assertSame([2, 'running'], [$again->attempts, $again->status]);
        $this->assertNull(MoneyCheck::start(), 'The second attempt is running');
        $this->assertTrue($again->finish(MoneyCheck::STATUS_PASSED, true));

        $check = MoneyCheck::sole();
        $this->assertSame(['passed', 'Stripe could not be reached.'], [$check->status, $check->error], 'Why the first attempt failed is kept');
    }

    public function test_a_crashed_check_is_stuck_after_thirty_minutes_and_can_run_again(): void
    {
        $crashed = MoneyCheck::start();

        $this->travel(29)->minutes();
        $this->assertNull(MoneyCheck::start());
        $this->assertFalse($crashed->fresh()->isStuck());

        $this->travel(1)->minutes();
        $this->assertTrue($crashed->fresh()->isStuck());
        $again = MoneyCheck::start();
        $this->assertSame([2, 'Attempt 1 stopped without finishing.'], [$again->attempts, $again->error]);

        // The first one wakes up late: its result is not saved over the second's.
        $this->assertFalse($crashed->finish(MoneyCheck::STATUS_PASSED, true));
        $this->assertFalse($crashed->fail('Late'));
        $this->assertSame('running', MoneyCheck::sole()->status);
        $this->assertTrue($again->finish(MoneyCheck::STATUS_PASSED, true));
    }

    public function test_it_is_overdue_when_none_has_finished_in_24_hours(): void
    {
        $this->assertTrue(MoneyCheck::isOverdue(), 'None ever');
        $check = MoneyCheck::start();
        $this->assertFalse(MoneyCheck::isOverdue(), 'The first is running');
        $check->finish(MoneyCheck::STATUS_FAILED, true, ['Example mismatch.']);

        $this->travel(24)->hours();
        $this->assertFalse(MoneyCheck::isOverdue());
        $this->travel(1)->seconds();
        $this->assertTrue(MoneyCheck::isOverdue());

        $next = MoneyCheck::start();
        $this->assertFalse(MoneyCheck::isOverdue(), 'Today\'s is running now');
        $this->travel(30)->minutes();
        $this->assertTrue(MoneyCheck::isOverdue(), 'Today\'s is stuck');

        $next = MoneyCheck::start();
        $next->fail('Stripe could not be reached.');
        $this->assertTrue(MoneyCheck::isOverdue(), 'An error is not a finished check');
        MoneyCheck::start()->finish(MoneyCheck::STATUS_PASSED, true);
        $this->assertFalse(MoneyCheck::isOverdue());
    }

    public function test_a_result_is_passed_or_failed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyCheck::start()->finish(MoneyCheck::STATUS_ERROR, true);
    }
}
