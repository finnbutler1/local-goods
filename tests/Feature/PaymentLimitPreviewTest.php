<?php

namespace Tests\Feature;

use App\Models\DemoActivityAction;
use App\Models\DemoActivityDay;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** payments:limit-preview (ADR 0053): what a limit would have held, counted without writing anything. */
class PaymentLimitPreviewTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    /** A past payment, as the AI answered it. $at is DC time. */
    private function payment(int $cents, string $at = '2026-10-20 12:00:00', int $employee = 0, array $with = []): Redemption
    {
        $made = Carbon::parse($at, 'America/New_York')->utc();

        return Redemption::create($with + [
            'employee_id' => Employee::orderBy('id')->skip($employee)->firstOrFail()->id,
            'merchant_id' => Merchant::orderBy('id')->firstOrFail()->id,
            'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'risk_score' => 10, 'ai_decision' => 'clear',
            'ai_explanation' => 'Example.', 'signals' => [], 'scored_by' => 'claude-example', 'created_at' => $made,
        ]);
    }

    private function preview(): string
    {
        $this->assertSame(0, Artisan::call('payments:limit-preview'));

        return Artisan::output();
    }

    /** The cells of the row that starts with these. @return list<string> */
    private function row(string $output, string ...$starts): array
    {
        foreach (explode("\n", $output) as $line) {
            $cells = array_map('trim', explode('|', trim($line, "| \r")));
            if (count($cells) > count($starts) && array_slice($cells, 0, count($starts)) === $starts
                && (count($starts) > 1 || str_ends_with($cells[2] ?? '', '%'))) {
                return array_slice($cells, count($starts));
            }
        }
        $this->fail('No row '.implode(' / ', $starts)." in:\n".$output);
    }

    public function test_seeded_history_alone_counts_as_nothing(): void
    {
        $this->assertGreaterThan(0, Redemption::where('amount_cents', '>', 5000)->count(), 'The seed has payments over $50.');

        $output = $this->preview();

        $this->assertStringContainsString('Payments the AI cleared by itself: 0,', $output);
        $this->assertStringContainsString('Read-only: nothing was changed.', $output);
    }

    public function test_exactly_at_a_limit_clears_and_one_cent_over_waits(): void
    {
        foreach ([2500, 2501, 5000, 5001, 7500, 7501, 10000, 10001] as $i => $cents) {
            $this->payment($cents, employee: $i);
        }

        $output = $this->preview();

        $this->assertStringContainsString('Payments the AI cleared by itself: 8, $500.04 in total.', $output);
        $this->assertSame(['7', '87.5%', '$475.04', '0', '7'], $this->row($output, '$25.00'));
        $this->assertSame(['5', '62.5%', '$400.03', '0', '5'], $this->row($output, '$50.00'));
        $this->assertSame(['3', '37.5%', '$275.02', '0', '3'], $this->row($output, '$75.00'));
        $this->assertSame(['1', '12.5%', '$100.01', '0', '1'], $this->row($output, '$100.00'));
    }

    public function test_payments_the_ai_held_or_could_not_check_are_left_out(): void
    {
        $this->payment(6000, with: ['ai_decision' => 'hold', 'status' => Redemption::STATUS_UNDER_REVIEW]);
        $this->payment(6000, with: ['ai_decision' => 'hold', 'reviewed_at' => now()]);
        $this->payment(6000, with: ['ai_decision' => 'hold', 'scored_by' => 'fallback']);
        $this->payment(6000);

        $output = $this->preview();

        $this->assertStringContainsString('Payments the AI cleared by itself: 1, $60.00 in total.', $output);
        $this->assertSame('1', $this->row($output, '$50.00')[0]);
    }

    public function test_the_24_hour_total_catches_splitting_at_two_shops_and_both_ways_of_paying(): void
    {
        $this->payment(4500, '2026-10-20 12:00:00');
        $this->payment(4500, '2026-10-20 13:00:00', with: [
            'merchant_id' => Merchant::orderByDesc('id')->firstOrFail()->id, 'channel' => Redemption::CHANNEL_IN_PERSON,
        ]);
        $this->payment(4500, '2026-10-20 13:00:00', employee: 1); // someone else's own total

        $output = $this->preview();

        $this->assertSame('0', $this->row($output, '$50.00')[0]);
        $this->assertSame(['1', '1', '33.3%', '1.0', '1'], $this->row($output, '$50.00', '$75.00'));
        $this->assertSame(['0', '0', '0.0%', '0.0', '0'], $this->row($output, '$50.00', '$100.00'));
    }

    public function test_exactly_at_the_24_hour_total_clears_and_one_cent_over_waits(): void
    {
        $this->payment(4500, '2026-10-20 12:00:00');
        $this->payment(3000, '2026-10-20 13:00:00');
        $this->payment(4500, '2026-10-20 12:00:00', employee: 1);
        $this->payment(3001, '2026-10-20 13:00:00', employee: 1);

        $this->assertSame('1', $this->row($this->preview(), '$50.00', '$75.00')[0]);
    }

    public function test_24_hours_is_not_a_calendar_day(): void
    {
        // Across midnight, one second inside 24 hours: the second waits.
        $this->payment(4500, '2026-10-20 23:00:00');
        $this->payment(4500, '2026-10-21 22:59:59');
        // Exactly 24 hours apart: the first no longer counts.
        $this->payment(4500, '2026-10-20 23:00:00', employee: 1);
        $this->payment(4500, '2026-10-21 23:00:00', employee: 1);

        $this->assertSame('1', $this->row($this->preview(), '$50.00', '$75.00')[0]);
    }

    public function test_a_payment_that_would_have_waited_uses_up_no_room(): void
    {
        $this->payment(6000, '2026-10-20 12:00:00'); // waits by itself at $50
        $this->payment(4500, '2026-10-20 13:00:00');
        $this->payment(3000, '2026-10-20 14:00:00'); // 45 + 30 = exactly 75

        $output = $this->preview();

        $this->assertSame(['0', '1'], array_slice($this->row($output, '$50.00', '$75.00'), 0, 2));
        // At a $75 limit the $60 clears, so it does count, and both later ones wait.
        $this->assertSame(['2', '2'], array_slice($this->row($output, '$75.00', '$75.00'), 0, 2));
    }

    public function test_demo_activity_is_counted_apart_and_days_are_dc_days(): void
    {
        $generated = $this->payment(6000, '2026-10-20 21:30:00'); // already Oct 21 in UTC
        $this->payment(7000, '2026-10-20 12:00:00', employee: 1);
        $this->payment(8000, '2026-10-22 12:00:00', employee: 2);
        $day = DemoActivityDay::create(['date' => '2026-10-20', 'seed' => 1, 'plan' => []]);
        DemoActivityAction::create(['day_id' => $day->id, 'slot' => 'r01', 'kind' => DemoActivityAction::KIND_REDEMPTION,
            'status' => DemoActivityAction::STATUS_DONE, 'redemption_id' => $generated->id]);

        $output = $this->preview();

        $this->assertStringContainsString('Made by demo activity: 1. Everything else: 2.', $output);
        $this->assertStringContainsString('From 2026-10-20 to 2026-10-22 (DC time), 2 days with at least one of them.', $output);
        $this->assertSame(['3', '100.0%', '$210.00', '1', '2'], $this->row($output, '$50.00'));
        $this->assertSame(['0', '3', '100.0%', '1.5', '2'], $this->row($output, '$50.00', '$75.00'));
    }

    public function test_it_only_reads_calls_nobody_and_names_nobody(): void
    {
        Http::preventStrayRequests();
        $paid = $this->payment(6000)->load('employee', 'merchant');
        $before = Redemption::orderBy('id')->get()->toArray();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });

        $output = $this->preview();

        $this->assertSame([[], $before], [$writes, Redemption::orderBy('id')->get()->toArray()]);
        $this->assertStringNotContainsString($paid->employee->display_name, $output);
        $this->assertStringNotContainsString($paid->merchant->name, $output);
    }
}
