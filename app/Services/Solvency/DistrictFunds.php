<?php

namespace App\Services\Solvency;

use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use Illuminate\Support\Facades\DB;

/**
 * What a BID admin sees on Where the Money Is (ADR 0047 step 4, Finn's
 * decision): the customer funds held for one district's employers,
 * employees and merchants, counted the way SolvencyCheck::now() counts the
 * whole platform (each account above zero only, held payments by their own
 * ledger lines). None of Local Goods' own money: no operating funds, money
 * in hand, Stripe balances or sweeps.
 *
 * Display only, read-only: it writes nothing, and the solvency rule, its
 * guard and reconciliation never read it.
 */
class DistrictFunds
{
    /** @return array{employer_cents: int, employee_cents: int, merchant_cents: int, held_cents: int, held_count: int, total_cents: int} */
    public function for(District $district): array
    {
        $employers = Employer::inDistrict($district)->select('id');
        $employees = Employee::whereIn('employer_id', Employer::inDistrict($district)->select('id'))->select('id');
        $merchants = Merchant::inDistrict($district)->select('id');

        $positive = fn (string $column, $ids) => (int) DB::query()->fromSub(
            DB::table('credit_ledger_entries')->whereIn($column, $ids)->groupBy($column)
                ->havingRaw('SUM(amount_cents) > 0')->selectRaw('SUM(amount_cents) as balance'),
            'balances'
        )->sum('balance');

        // A payment is held while its own line has no clearing or denial line yet (as SolvencyCheck::now()).
        $held = DB::table('credit_ledger_entries')
            ->whereIn('redemption_id', DB::table('redemptions')->whereIn('merchant_id', $merchants)->select('id'))
            ->whereIn('type', [LedgerTranches::HOLDS_REDEMPTION, ...LedgerTranches::RESOLVES_HELD])
            ->groupBy('redemption_id')->havingRaw('SUM(amount_cents) < 0')
            ->selectRaw('-SUM(amount_cents) as held')->pluck('held')->map(fn ($v) => (int) $v);

        $figures = [
            'employer_cents' => $positive('employer_id', $employers),
            'employee_cents' => $positive('employee_id', $employees),
            'merchant_cents' => $positive('merchant_id', $merchants),
            'held_cents' => (int) $held->sum(),
            'held_count' => $held->count(),
        ];

        return $figures + ['total_cents' => $figures['employer_cents'] + $figures['employee_cents'] + $figures['merchant_cents'] + $figures['held_cents']];
    }
}
