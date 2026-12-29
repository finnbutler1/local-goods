<?php

namespace Database\Seeders;

use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Services\CreditLedger;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\TaxBreakdown;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Four months before the demo seed's own history, so the impact reports in
 * "Try it yourself" have months and quarters to show (ADR 0060). Sandboxes
 * only: run() refuses unless the default connection is the sandbox template
 * being built. The live site and the demo seed never get it.
 *
 * Every month adds up to nothing left over: what the employer buys is given
 * out, all of it is spent, and the shops are paid at the end of the month. So no balance, "owed" or "not given out" anywhere else changes.
 * Never Jordan or the planted collusion patterns' employees. All fictional.
 */
class SandboxEarlierMonthsSeeder
{
    public const MONTHS = 4;

    public const SEED = 20260029;

    private const MONTHLY_CENTS = 6000;

    /** Shops that join later, in the month with this number (0 = from the start). */
    private const JOINS = ['Triangle Stems' => 1, 'K Street Cuts' => 2];

    private const TYPICAL = ['cafe' => [395, 1250], 'restaurant' => [1100, 2600], 'retail' => [900, 3200], 'salon' => [2800, 4200], 'fitness' => [1800, 2900]];

    public function run(): void
    {
        if (DB::getDefaultConnection() !== SandboxTemplateBuilder::CONNECTION) {
            throw new RuntimeException('The earlier months are for sandbox templates only. Nothing was seeded.');
        }

        app(SolvencyGuard::class)->paused(fn () => $this->seed());

        $history = app(SolvencyCheck::class)->history();
        if (! $history->passed()) {
            throw new RuntimeException('The sandbox\'s earlier months break the solvency rule. '.$history->summary());
        }
    }

    private function seed(): void
    {
        $random = new Randomizer(new Mt19937(self::SEED));
        $ledger = app(CreditLedger::class);
        $zone = config('fraud.timezone');
        $employer = Employer::where('is_demo', true)->orderBy('id')->firstOrFail();
        $people = Employee::where('employer_id', $employer->id)->whereNotIn('display_name', config('demo_activity.excluded_employees'))->orderBy('id')->get();
        $shops = Merchant::where('is_demo', true)->where('district_id', $employer->district_id)->orderBy('id')->get();
        // The first month the demo seed already has.
        $already = Carbon::parse((string) CreditLedgerEntry::min('created_at'), 'UTC')->setTimezone($zone)->startOfMonth();

        $sales = [];
        $payouts = [];

        foreach (range(0, self::MONTHS - 1) as $n) {
            $month = $already->copy()->subMonths(self::MONTHS - $n);
            // A few more people each month.
            $taking = $people->take(22 + 4 * $n);
            $open = $shops->filter(fn (Merchant $shop) => (self::JOINS[$shop->name] ?? 0) <= $n)->values();

            $ledger->purchase($employer, self::MONTHLY_CENTS * $taking->count(), 'Invoice '.$month->format('Y-m'), $month->copy()->setTime(5, 0)->utc());
            foreach ($taking as $person) {
                $ledger->allocate($employer, $person, self::MONTHLY_CENTS, $month->copy()->setTime(6, 0)->utc());
                array_push($sales, ...$this->spendAll($person, $open, $month, $random));
            }
            $payouts[] = $month->copy()->endOfMonth()->setTime(20, 0)->utc();
        }

        // The demo shop's last, so it still has the newest sale: the sale pop-up looks for a higher number (OrderAlertCursor).
        $last = config('demo.accounts.merchant.business');
        foreach (collect($sales)->sortBy(fn (array $sale) => [$sale[1]->name === $last, $sale[3]->timestamp]) as $sale) {
            $this->record($ledger, ...$sale);
        }
        foreach ($payouts as $at) {
            foreach ($shops as $shop) {
                $owed = (int) DB::table('credit_ledger_entries')->where('merchant_id', $shop->id)->where('created_at', '<', $at)->sum('amount_cents');
                if ($owed > 0) {
                    $ledger->payout($shop, $owed, MerchantPayout::STATUS_SIMULATED, $at);
                }
            }
        }
    }

    /**
     * @param  Collection<int, Merchant>  $open
     * @return list<array{0: Employee, 1: Merchant, 2: int, 3: Carbon}>
     */
    private function spendAll(Employee $person, Collection $open, Carbon $month, Randomizer $random): array
    {
        $left = self::MONTHLY_CENTS;
        $amounts = $places = [];
        while ($left > 0) {
            $shop = $open[$random->getInt(0, $open->count() - 1)];
            [$low, $high] = self::TYPICAL[$shop->category];
            if ($left < $low) {
                // Too little for this kind of shop: the last visit was a little bigger.
                $amounts[count($amounts) - 1] += $left;
                break;
            }
            $amounts[] = $cents = min($left, intdiv($random->getInt($low, $high), 5) * 5);
            $places[] = $shop;
            $left -= $cents;
        }

        $days = array_map(fn () => $random->getInt(2, 26), $amounts);
        sort($days);
        $sales = [];
        foreach ($amounts as $i => $cents) {
            $at = $month->copy()->addDays($days[$i] - 1);
            $at = ($at->isWeekend() ? $at->subDays(2) : $at)->max($month)->copy()->setTime($random->getInt(8, 17), $random->getInt(0, 59))->utc();
            $sales[] = [$person, $places[$i], $cents, $at];
        }

        return $sales;
    }

    private function record(CreditLedger $ledger, Employee $person, Merchant $shop, int $cents, Carbon $at): void
    {
        $sale = Redemption::create([
            'employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED,
            'scored_by' => 'seed', 'created_at' => $at, 'tax_basis' => TaxBreakdown::INCLUDED,
        ]);
        CreditLedgerEntry::create([
            'employee_id' => $person->id, 'amount_cents' => -$cents, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'redemption_id' => $sale->id,
            'description' => 'Redemption at '.$shop->name, 'created_at' => $at,
        ]);
        $ledger->creditMerchant($sale, $at);
    }
}
