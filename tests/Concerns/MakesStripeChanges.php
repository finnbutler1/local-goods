<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\MoneyCheck;
use App\Models\SolvencyCheckRun;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows in every ADR 0051 table, as the code will write them. The ledger lines
 * use existing types with amount 0, so no balance moves: the new line types
 * come with the money code. Call after the demo seed.
 */
trait MakesStripeChanges
{
    private const STRIPE_CHANGE_TABLES = ['stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements', 'money_checks'];

    protected function stripeChange(array $with = []): StripeChange
    {
        return StripeChange::create($with + [
            'kind' => StripeChange::KIND_REFUND, 'stripe_id' => 're_fake_'.Str::random(10), 'stripe_parent_id' => 'pi_fake_1',
            'credit_purchase_id' => CreditPurchase::orderBy('id')->firstOrFail()->id, 'amount_cents' => 10000, 'currency' => 'usd',
            'status' => 'succeeded', 'state' => StripeChange::STATE_RECORDED, 'stripe_created_at' => now(), 'read_at_ms' => now()->getTimestampMs(),
        ]);
    }

    protected function stripeMovement(StripeChange $change, array $with = []): StripeMovement
    {
        return StripeMovement::create($with + [
            'stripe_change_id' => $change->id, 'balance_transaction_id' => 'txn_fake_'.Str::random(10), 'type' => StripeMovement::TYPE_REFUND,
            'amount_cents' => -10000, 'occurred_at' => now(), 'recorded_via' => StripeMovement::VIA_WEBHOOK,
        ]);
    }

    protected function shortfallSettlement(StripeChange $change, User $admin, array $with = []): StripeShortfallSettlement
    {
        return StripeShortfallSettlement::create($with + [
            'stripe_change_id' => $change->id, 'method' => StripeShortfallSettlement::COLLECT, 'amount_cents' => 4000, 'reviewed_against_cents' => 7000,
            'reason' => 'Example reason (synthetic).', 'decided_by_user_id' => $admin->id, 'request_key' => (string) Str::uuid(),
        ]);
    }

    protected function ledgerLineFor(StripeMovement|StripeShortfallSettlement $source, string $type = CreditLedgerEntry::TYPE_EMPLOYER_REFUNDED): CreditLedgerEntry
    {
        return $source->ledgerEntries()->create([
            'employer_id' => $source->change->creditPurchase->employer_id, 'type' => $type, 'amount_cents' => 0,
            'credit_purchase_id' => $source->change->credit_purchase_id, 'description' => 'Synthetic test line', 'created_at' => now(),
        ]);
    }

    /** One row (at least) in each new table, each with its ledger line, by the platform admin given. */
    protected function fillStripeChangeTables(?User $admin = null): User
    {
        $admin ??= User::factory()->role(Role::PlatformAdmin)->create();
        $change = $this->stripeChange();
        $this->ledgerLineFor($this->stripeMovement($change, ['recorded_via' => StripeMovement::VIA_ADMIN, 'recorded_by_user_id' => $admin->id]));
        $this->ledgerLineFor($this->shortfallSettlement($change, $admin));
        $check = MoneyCheck::start();
        $run = SolvencyCheckRun::record(app(SolvencyCheck::class)->history(), SolvencyCheckRun::TRIGGER_COMMAND);
        $check->finish(MoneyCheck::STATUS_PASSED, true, solvencyCheckId: $run->id);

        return $admin;
    }

    /** @return array<string, list<array<string, mixed>>> every ledger, purchase and ADR 0051 row, in full */
    protected function moneyRows(?string $connection = null): array
    {
        return collect(['credit_ledger_entries', 'credit_purchases', 'merchant_payouts', ...self::STRIPE_CHANGE_TABLES])
            ->mapWithKeys(fn ($t) => [$t => DB::connection($connection)->table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }
}
