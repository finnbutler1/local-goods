<?php

namespace App\Services;

use App\Enums\Occasion;
use App\Enums\TaxCover;
use App\Exceptions\EmployeeCantReceive;
use App\Exceptions\EmployeeOptedOut;
use App\Models\Correction;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\PayoutRepayment;
use App\Models\Redemption;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\PaymentsBlocked;
use App\Services\Solvency\SolvencyGuard;
use App\Support\EmployerPlatformFee;
use App\Support\MerchantFee;
use App\Support\Money;
use App\Support\ParticipatingEmployees;
use App\Support\PlatformFee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Every money movement outside a redemption itself: buying credits, handing
 * them to employees, crediting merchants for cleared redemptions, and paying
 * merchants out. Each one writes a record and its ledger entries in one
 * transaction; balances are only ever sums of ledger entries.
 */
class CreditLedger
{
    public const NOT_THIS_EMPLOYERS = 'That employee does not work for this employer.';

    /** Every operation here that we decide is checked against the solvency rule at its end (ADR 0033). */
    public function __construct(private SolvencyGuard $solvency) {}

    public function purchase(Employer $employer, int $amountCents, string $reference, ?Carbon $at = null): CreditPurchase
    {
        $this->ensurePositive($amountCents);
        $this->refuseSimulated();
        $at ??= now();

        return $this->solvency->transaction('buying credits', function () use ($employer, $amountCents, $reference, $at) {
            $purchase = CreditPurchase::create([
                'employer_id' => $employer->id,
                'amount_cents' => $amountCents,
                'reference' => $reference,
                'purchased_at' => $at,
            ]);

            CreditLedgerEntry::create([
                'employer_id' => $employer->id,
                'amount_cents' => $amountCents,
                'type' => CreditLedgerEntry::TYPE_PURCHASE,
                'credit_purchase_id' => $purchase->id,
                'description' => 'Credits purchased ('.$reference.')',
                'created_at' => $at,
            ]);

            return $purchase;
        });
    }

    /**
     * The employer asks to buy credits. Only a pending purchase record is
     * written, never a ledger entry: until it is paid the credits can't be
     * handed out or spent (ADR 0014). The platform fee (0 unless it is on,
     * ADR 0021) is fixed here, so a later change to the setting never
     * changes what this purchase costs. Leave $reference out for the next one:
     * it is numbered under the employer lock, so two purchases at once never
     * share one (ADR 0052).
     */
    public function requestPurchase(Employer $employer, int $amountCents, ?string $reference = null, ?Carbon $at = null): CreditPurchase
    {
        $this->ensurePositive($amountCents);
        PaymentsBlocked::refuse();

        return DB::transaction(function () use ($employer, $amountCents, $reference, $at) {
            // The employer first (lock order: StripeFunding). A new row's foreign key check needs
            // the employer row, and a redemption locking the purchases waits on the new row.
            Employer::whereKey($employer->id)->lockForUpdate()->first();
            $at ??= now();
            $reference ??= EmployerProgram::nextReference($employer, $at);

            return CreditPurchase::create([
                'employer_id' => $employer->id,
                'amount_cents' => $amountCents,
                'platform_fee_cents' => PlatformFee::centsFor($amountCents),
                'reference' => $reference,
                'purchased_at' => $at,
                'status' => CreditPurchase::STATUS_PENDING,
            ] + $this->employerFeeFor($employer, $at));
        });
    }

    /**
     * No credits without a payment (ADR 0051): refused here, so no page can
     * get around it, except where payments may be simulated. Only the demo
     * seed's history is still written.
     */
    private function refuseSimulated(): void
    {
        if (! $this->solvency->isSeeding()) {
            PaymentsBlocked::refuseSimulated();
        }
    }

    /**
     * The employer platform fee columns for a new purchase (ADR 0042), or
     * nothing (today's row) when the fee is off, this month's fee is
     * already on another pending or paid purchase, or nobody took part last
     * month. Read under the employer lock taken just before, so two
     * requests at once see each other; the unique employer_fee_key is the
     * backstop that keeps it to one fee a month even so. Never for a
     * residential building (ADR 0062): it is a fee per employee.
     *
     * @return array<string, int|string>
     */
    private function employerFeeFor(Employer $employer, Carbon $at): array
    {
        if (! EmployerPlatformFee::charges() || $employer->isBuilding()) {
            return [];
        }

        $month = EmployerPlatformFee::monthOf($at);
        $key = EmployerPlatformFee::key($employer, $month);
        if (CreditPurchase::where('employer_fee_key', $key)->exists()) {
            return [];
        }

        $employees = ParticipatingEmployees::lastMonth($employer, $at);
        if ($employees === 0) {
            return [];
        }

        $unit = EmployerPlatformFee::unitCents();

        return [
            'employer_fee_cents' => $employees * $unit,
            'employer_fee_employees' => $employees,
            'employer_fee_unit_cents' => $unit,
            'employer_fee_month' => $month,
            'employer_fee_key' => $key,
        ];
    }

    /**
     * Pays a pending purchase. Simulated until Stripe test mode: no real
     * money moves. This is the only place a requested purchase reaches the
     * ledger, which unlocks its credits. Only flips a purchase that is still
     * pending, so paying twice (a double click, two tabs) writes one entry.
     */
    public function payPurchase(CreditPurchase $purchase, ?Carbon $at = null): CreditPurchase
    {
        $this->refuseSimulated();
        $at ??= now();

        return $this->solvency->transaction('paying for credits', function () use ($purchase, $at) {
            $changed = CreditPurchase::whereKey($purchase->id)
                ->where('status', CreditPurchase::STATUS_PENDING)
                ->update(['status' => CreditPurchase::STATUS_SIMULATED]);

            $purchase->refresh();

            if ($changed === 0) {
                throw new InvalidArgumentException($purchase->isCancelled() ? 'That purchase was cancelled.' : 'That purchase is already paid.');
            }

            CreditLedgerEntry::create([
                'employer_id' => $purchase->employer_id,
                'amount_cents' => $purchase->amount_cents,
                'type' => CreditLedgerEntry::TYPE_PURCHASE,
                'credit_purchase_id' => $purchase->id,
                'description' => 'Credits purchased ('.$purchase->reference.'), paid (simulated, no real money)',
                'created_at' => $at,
            ]);
            $this->recordPlatformFee($purchase, $at, 'simulated, no real money');

            return $purchase;
        });
    }

    /**
     * Stripe confirmed (by a verified webhook) that a purchase was paid in
     * test mode. The only place a Stripe payment reaches the ledger. Like
     * payPurchase it only flips a purchase that is still pending, so a
     * replayed or duplicate event writes nothing. Refuses a payment whose
     * amount or currency doesn't match the purchase (credits plus any
     * platform fee). Returns false when the purchase was already paid or was
     * cancelled (nothing written).
     */
    public function markPurchasePaidByStripe(CreditPurchase $purchase, string $paymentIntentId, ?string $chargeId, int $amountCents, string $currency, ?Carbon $at = null): bool
    {
        if ($amountCents !== $purchase->totalCents() || strtolower($currency) !== config('services.stripe.currency')) {
            throw new InvalidArgumentException('The Stripe payment ('.Money::format($amountCents).' '.strtoupper($currency)
                .') does not match purchase '.$purchase->reference.' ('.Money::format($purchase->totalCents()).' USD).');
        }

        $at ??= now();

        // Stripe already has the money: recorded whatever the check finds, then checked (ADR 0033).
        $paid = DB::transaction(function () use ($purchase, $paymentIntentId, $chargeId, $at) {
            // The employer before the purchase, the lock order in StripeFunding. The ledger line
            // below needs the employer row: holding the purchase while waiting for it can deadlock
            // with giving out credits (holds the employer, needs an employee) and a redemption
            // (holds that employee, needs the purchases).
            Employer::whereKey($purchase->employer_id)->lockForUpdate()->first();

            $changed = CreditPurchase::whereKey($purchase->id)
                ->where('status', CreditPurchase::STATUS_PENDING)
                ->update([
                    'status' => CreditPurchase::STATUS_PAID,
                    'stripe_payment_intent_id' => $paymentIntentId,
                    'stripe_charge_id' => $chargeId,
                    'paid_at' => $at,
                    'payment_error' => null,
                ]);

            $purchase->refresh();

            if ($changed === 0) {
                return false;
            }

            CreditLedgerEntry::create([
                'employer_id' => $purchase->employer_id,
                'amount_cents' => $purchase->amount_cents,
                'type' => CreditLedgerEntry::TYPE_PURCHASE,
                'credit_purchase_id' => $purchase->id,
                'description' => 'Credits purchased ('.$purchase->reference.'), paid by card in Stripe test mode ('.$paymentIntentId.')',
                'created_at' => $at,
            ]);
            $this->recordPlatformFee($purchase, $at, 'Stripe test mode, '.$paymentIntentId);

            return true;
        });

        if ($paid) {
            $this->solvency->afterRecorded('a Stripe payment for '.$purchase->reference);
        }

        return $paid;
    }

    /**
     * Each fee on its own line on the platform account (the percent fee, ADR
     * 0021; the employer platform fee, ADR 0042), in the same transaction as
     * the purchase entry. Nothing when the purchase has no fee, so with the
     * fees off the ledger is as before.
     */
    private function recordPlatformFee(CreditPurchase $purchase, Carbon $at, string $how): void
    {
        if ($purchase->platform_fee_cents > 0) {
            CreditLedgerEntry::create([
                'platform' => true,
                'amount_cents' => $purchase->platform_fee_cents,
                'type' => CreditLedgerEntry::TYPE_PLATFORM_FEE,
                'credit_purchase_id' => $purchase->id,
                'description' => 'Platform fee on '.$purchase->reference.' ('.$how.')',
                'created_at' => $at,
            ]);
        }

        // The employer platform fee (ADR 0042) on its own line: Local Goods revenue, never credits.
        if ($purchase->hasEmployerFee()) {
            CreditLedgerEntry::create([
                'platform' => true,
                'amount_cents' => $purchase->employer_fee_cents,
                'type' => CreditLedgerEntry::TYPE_EMPLOYER_PLATFORM_FEE,
                'credit_purchase_id' => $purchase->id,
                'description' => 'Employer platform fee for '.$purchase->employer_fee_month.': '.$purchase->employer_fee_employees
                    .' participating '.($purchase->employer_fee_employees === 1 ? 'employee' : 'employees').' × '.Money::format($purchase->employer_fee_unit_cents)
                    .' on '.$purchase->reference.' ('.$how.')',
                'created_at' => $at,
            ]);
        }
    }

    /**
     * The employer dashboard's allocation: the same amount to each of these
     * employees, all or nothing. Refuses more than the employer's available
     * balance or what is left of this month's budget, before writing anything.
     *
     * @param  iterable<Employee>  $employees
     * @return list<CreditAllocation>
     */
    public function allocateMany(Employer $employer, iterable $employees, int $amountCents, Occasion $occasion, ?Carbon $at = null, ?TaxCover $taxCover = null): array
    {
        return $this->allocateEach($employer, collect($employees)->values()->map(fn (Employee $employee) => [$employee, $amountCents])->all(), $occasion, $at, $taxCover);
    }

    /**
     * The same, with an amount of its own for each person (a monthly gift
     * with groups, ADR 0061). Still all or nothing.
     *
     * @param  list<array{0: Employee, 1: int}>  $gifts
     * @return list<CreditAllocation>
     */
    public function allocateEach(Employer $employer, array $gifts, Occasion $occasion, ?Carbon $at = null, ?TaxCover $taxCover = null): array
    {
        if ($gifts === []) {
            throw new InvalidArgumentException('Choose at least one employee.');
        }
        array_walk($gifts, fn (array $gift) => $this->ensurePositive($gift[1]));
        $employees = collect($gifts)->map(fn (array $gift) => $gift[0]);
        $total = array_sum(array_column($gifts, 1));
        $at ??= now();

        return $this->solvency->transaction('giving credits to employees', function () use ($employer, $employees, $gifts, $occasion, $at, $total, $taxCover) {
            $employer = Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();

            // Lock order: employer, then employees (by id). Anyone who chose to stop
            // receiving credits (ADR 0046), or left (ADR 0061), refuses the whole gift before anything is written.
            // First of all: everyone works for this employer, so a refusal says nothing about anyone else's people.
            $locked = Employee::whereKey($employees->pluck('id'))->orderBy('id')->lockForUpdate()->get();
            if ($locked->contains(fn (Employee $employee) => $employee->employer_id !== $employer->id)) {
                throw new InvalidArgumentException(self::NOT_THIS_EMPLOYERS);
            }
            $locked->each(self::mustReceive(...));
            OpenShortfalls::refuseGifts($employer);

            // Never the true balance: trying amounts would show credit the employer can't see yet (ReturnedCredit).
            $ready = $employer->readyCents();
            if ($total > $ready) {
                throw new InvalidArgumentException('That needs '.Money::format($total).' but only '
                    .Money::format($ready).' of paid credits is available. Buy more credits first.');
            }

            $remaining = EmployerProgram::remainingBudgetCents($employer, $at);

            if ($remaining !== null && $total > $remaining) {
                throw new InvalidArgumentException('That needs '.Money::format($total).' but only '
                    .Money::format($remaining).' is left in this month\'s budget.');
            }

            return array_map(fn (array $gift) => $this->allocate($employer, $gift[0], $gift[1], $at, $occasion, $taxCover), $gifts);
        });
    }

    /** Opted out (ADR 0046), left, or their access was removed (ADR 0061): nothing is given. $locked is the locked row. */
    private static function mustReceive(Employee $locked): void
    {
        if ($locked->hasOptedOutOfCredits()) {
            throw EmployeeOptedOut::for($locked);
        }
        if (($reason = EmployeeCantReceive::reason($locked)) !== null) {
            throw $reason;
        }
    }

    /**
     * Moves credits from the employer to one employee. Refuses more than the
     * employer has bought and not yet handed out. $taxCover is only recorded
     * for payroll (ADR 0065): it changes no amount and no ledger line.
     */
    public function allocate(Employer $employer, Employee $employee, int $amountCents, ?Carbon $at = null, ?Occasion $occasion = null, ?TaxCover $taxCover = null): CreditAllocation
    {
        $this->ensurePositive($amountCents);

        if ($employee->employer_id !== $employer->id) {
            throw new InvalidArgumentException(self::NOT_THIS_EMPLOYERS);
        }
        if ($taxCover !== null && $employer->isBuilding()) {
            throw new InvalidArgumentException('A gift to a resident has no payroll tax choice.');
        }

        $at ??= now();

        return $this->solvency->transaction('giving credits to an employee', function () use ($employer, $employee, $amountCents, $at, $occasion, $taxCover) {
            Employer::whereKey($employer->id)->lockForUpdate()->first();

            // Every allocation passes here (dashboard, demo activity, seeders). The
            // employee row is locked after the employer's, as CreditOptOut locks it,
            // so an opt-out and a gift at the same moment never cross (ADR 0046).
            self::mustReceive(Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail());
            OpenShortfalls::refuseGifts($employer);

            if ($amountCents > $employer->balanceCents()) {
                throw new InvalidArgumentException('The employer has not bought enough credits for that.');
            }

            $allocation = CreditAllocation::create([
                'employer_id' => $employer->id,
                'employee_id' => $employee->id,
                'amount_cents' => $amountCents,
                'allocated_at' => $at,
                'occasion' => $occasion,
            ] + ($taxCover === null ? [] : ['tax_cover' => $taxCover]));

            CreditLedgerEntry::create([
                'employer_id' => $employer->id,
                'amount_cents' => -$amountCents,
                'type' => CreditLedgerEntry::TYPE_ALLOCATION_OUT,
                'credit_allocation_id' => $allocation->id,
                'description' => $employer->isBuilding() ? 'Credits given to a resident' : 'Credits given to an employee',
                'created_at' => $at,
            ]);

            CreditLedgerEntry::create([
                'employee_id' => $employee->id,
                'amount_cents' => $amountCents,
                'type' => CreditLedgerEntry::TYPE_ALLOWANCE,
                'credit_allocation_id' => $allocation->id,
                'description' => $occasion === null || $occasion === Occasion::Monthly
                    ? 'Allowance from '.$employer->name.' ('.$at->copy()->setTimezone(config('fraud.timezone'))->format('F').')'
                    : $occasion->label().' from '.$employer->name,
                'created_at' => $at,
            ]);

            return $allocation;
        });
    }

    /**
     * The merchant is owed a redemption once it has cleared, never while it
     * is held. Called inside the transaction that clears it.
     *
     * The Local Goods merchant fee snapshotted on it (ADR 0029) moves from
     * the merchant to the platform account in the same transaction, as two
     * lines that add up to zero, so the merchant is owed the sale less the
     * fee. Nothing when the fee is 0 (always, until it is turned on), so the
     * ledger is then exactly as before.
     */
    public function creditMerchant(Redemption $redemption, ?Carbon $at = null): CreditLedgerEntry
    {
        if ($redemption->status !== Redemption::STATUS_APPROVED) {
            throw new InvalidArgumentException('Only a cleared redemption earns the merchant anything.');
        }

        $at ??= now();
        $earned = CreditLedgerEntry::create([
            'merchant_id' => $redemption->merchant_id,
            'amount_cents' => $redemption->amount_cents,
            'type' => CreditLedgerEntry::TYPE_MERCHANT_EARNED,
            'redemption_id' => $redemption->id,
            'description' => 'Cleared redemption of '.Money::format($redemption->amount_cents),
            'created_at' => $at,
        ]);

        if (($fee = (int) $redemption->merchant_fee_cents) > 0) {
            $base = ['redemption_id' => $redemption->id, 'created_at' => $at];
            CreditLedgerEntry::create($base + [
                'merchant_id' => $redemption->merchant_id,
                'amount_cents' => -$fee,
                'type' => CreditLedgerEntry::TYPE_MERCHANT_FEE,
                'description' => 'Local Goods fee of '.Money::format($fee).' on a cleared redemption of '.Money::format($redemption->amount_cents).' ('.MerchantFee::of($redemption)->label().')',
            ]);
            CreditLedgerEntry::create($base + [
                'platform' => true,
                'amount_cents' => $fee,
                'type' => CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE,
                'description' => 'Local Goods fee kept on redemption '.$redemption->reference(),
            ]);
        }

        return $earned;
    }

    /**
     * Stripe accepted a Transfer for a Stripe-channel payout row: the row is
     * sent and the merchant's account gets its one payout entry. Only flips
     * a row not yet paid, so it can't be recorded twice.
     */
    public function recordStripeTransfer(MerchantPayout $payout, string $transferId, ?Carbon $at = null): bool
    {
        $at ??= now();

        $recorded = DB::transaction(function () use ($payout, $transferId, $at) {
            // Any row not yet paid: if Stripe made the transfer it is paid, even one marked failed (ADR 0048).
            $changed = MerchantPayout::whereKey($payout->id)
                ->whereIn('status', MerchantPayout::SENDABLE_STATUSES)
                ->update(['status' => MerchantPayout::STATUS_SENT, 'stripe_transfer_id' => $transferId, 'paid_at' => $at, 'failure_reason' => null]);

            $payout->refresh();

            if ($changed === 0) {
                return false;
            }
            PayoutRepayment::markSent($payout);

            CreditLedgerEntry::create([
                'merchant_id' => $payout->merchant_id,
                'amount_cents' => -$payout->amount_cents,
                'type' => CreditLedgerEntry::TYPE_PAYOUT,
                'merchant_payout_id' => $payout->id,
                // A merchant adjustment ("I wasn't paid", ADR 0028) that sent this row; null for every other transfer.
                'correction_id' => Correction::where('type', Correction::TYPE_MERCHANT_ADJUSTMENT)->where('merchant_payout_id', $payout->id)
                    ->whereIn('status', [Correction::STATUS_PROCESSING, Correction::STATUS_FAILED])->value('id'),
                'description' => 'Stripe test-mode transfer '.$transferId.' to '.$payout->merchant->name,
                'created_at' => $at,
            ]);

            return true;
        });

        if ($recorded) {
            $this->solvency->afterRecorded('Stripe transfer '.$transferId);
        }

        return $recorded;
    }

    /**
     * Part or all of a sent transfer was reversed in the Stripe Dashboard
     * (ADR 0051): the merchant is owed exactly this movement's amount again,
     * through Stripe, and it is never re-sent automatically. Called only by
     * TransferReversals, in the transaction that saves the movement, with the
     * payout locked. A refund's own reversal is refundRedemption, not this.
     */
    public function recordStripeReversal(MerchantPayout $payout, StripeMovement $movement, ?Carbon $at = null): CreditLedgerEntry
    {
        $at ??= now();
        $line = CreditLedgerEntry::create([
            'merchant_id' => $payout->merchant_id,
            'amount_cents' => $movement->amount_cents,
            'type' => CreditLedgerEntry::TYPE_PAYOUT_REVERSED,
            'merchant_payout_id' => $payout->id,
            'stripe_movement_id' => $movement->id,
            'description' => Money::format($movement->amount_cents).' of Stripe test-mode transfer '.$payout->stripe_transfer_id.' reversed in Stripe; owed again',
            'created_at' => $at,
        ]);

        // All of it came back, some perhaps for refunds: nothing is with the merchant.
        $back = (int) CreditLedgerEntry::where('merchant_payout_id', $payout->id)
            ->whereIn('type', [CreditLedgerEntry::TYPE_PAYOUT_REVERSED, CreditLedgerEntry::TYPE_REFUND_REVERSAL])->sum('amount_cents');
        $payout->update(['reversed_at' => $payout->reversed_at ?? $at] + ($back < $payout->amount_cents ? []
            : ['status' => MerchantPayout::STATUS_REVERSED, 'failure_reason' => 'Reversed in Stripe. Owed again; a person decides what happens next.']));

        $this->solvency->afterRecorded('a reversal of Stripe transfer '.$payout->stripe_transfer_id);

        return $line;
    }

    /** Part or all of a sent sweep was reversed in the Stripe Dashboard (ADR 0051): that much is back with the unswept fees. Called like recordStripeReversal. */
    public function recordSweepReversal(OperatingSweep $sweep, StripeMovement $movement, ?Carbon $at = null): CreditLedgerEntry
    {
        $line = CreditLedgerEntry::create([
            'platform' => true,
            'amount_cents' => $movement->amount_cents,
            'type' => CreditLedgerEntry::TYPE_OPERATING_SWEEP_REVERSED,
            'operating_sweep_id' => $sweep->id,
            'stripe_movement_id' => $movement->id,
            'description' => Money::format($movement->amount_cents).' of sweep transfer '.$sweep->stripe_transfer_id.' reversed in Stripe; back in the customer funds account',
            'created_at' => $at ?? now(),
        ]);

        $this->solvency->afterRecorded('a reversal of sweep transfer '.$sweep->stripe_transfer_id);

        return $line;
    }

    /**
     * A redemption refund has completed (ADR 0028): the employee gets the
     * credits back and the merchant's earning for that part is taken back.
     * With $reversedFrom, Stripe reversed that part of the merchant's
     * transfer, so the money that came back is its own merchant line and
     * the merchant nets to zero. Without it (simulated), the merchant simply
     * has less owed. When a simulated merchant has already been paid out and
     * isn't owed enough to cover it, $reversedFrom is its latest simulated
     * payout and $pulledBackCents the part not covered: a simulated
     * pull-back (refund_reversal, no real money) that came back from that
     * payout, so the merchant never goes below zero (ADR 0033; this
     * replaces ADR 0028's "can dip below zero until its next payout").
     * Every line links the redemption and the correction. Called inside the
     * transaction that marks the correction's action done, so it is
     * written once.
     *
     * The refund's share of the Local Goods merchant fee (ADR 0029,
     * $correction->fee_cents) goes back from the platform to the merchant
     * as a pair of lines that adds up to zero, so the merchant gives back
     * only what it received: the reversal is the refund less that share.
     * With no fee, exactly as before.
     */
    public function refundRedemption(Correction $correction, int $amountCents, ?MerchantPayout $reversedFrom = null, ?string $reversalId = null, ?Carbon $at = null, ?int $pulledBackCents = null): void
    {
        $this->ensurePositive($amountCents);
        $redemption = $correction->redemption;
        $at ??= now();
        $fee = min($amountCents, (int) $correction->fee_cents);
        $simulatedPullBack = $reversedFrom !== null && $reversalId === null;

        // Refunds of one sale never add up to more than the sale (ADR 0057). CorrectionLimits
        // says it first, with the redemption locked by the caller. Money Stripe has already
        // moved is recorded whatever it adds up to, and a person is told.
        $refunded = (int) CreditLedgerEntry::where('redemption_id', $redemption->id)->where('type', CreditLedgerEntry::TYPE_REFUND)->sum('amount_cents');
        if ($refunded + $amountCents > $redemption->amount_cents) {
            if ($reversalId === null) {
                throw new InvalidArgumentException('That would refund more than this redemption was for.');
            }
            Log::critical('Refunds of one sale add up to more than the sale; a person must check', ['redemption' => $redemption->id, 'correction' => $correction->id]);
        }

        if ($simulatedPullBack && ($pulledBackCents === null || $pulledBackCents <= 0 || $pulledBackCents > $amountCents - $fee)) {
            throw new InvalidArgumentException('A simulated pull-back is more than zero and at most what the merchant received for this part.');
        }
        $how = match (true) {
            $simulatedPullBack => 'simulated: '.Money::format($pulledBackCents).' pulled back from simulated payout #'.$reversedFrom->id.', the rest deducted from what the merchant is owed',
            $reversedFrom !== null => 'Stripe test mode, '.$reversalId,
            $fee === $amountCents => 'all of it was the Local Goods fee, so nothing to reverse',
            default => 'simulated, deducted from the merchant\'s next payout',
        };
        $base = ['redemption_id' => $redemption->id, 'correction_id' => $correction->id, 'created_at' => $at];

        CreditLedgerEntry::create($base + [
            'employee_id' => $redemption->employee_id,
            'amount_cents' => $amountCents,
            'type' => CreditLedgerEntry::TYPE_REFUND,
            'description' => 'Refund from '.$redemption->merchant->name,
        ]);

        CreditLedgerEntry::create($base + [
            'merchant_id' => $redemption->merchant_id,
            'amount_cents' => -$amountCents,
            'type' => CreditLedgerEntry::TYPE_MERCHANT_REFUNDED,
            'description' => 'Refund of '.Money::format($amountCents).' on a cleared redemption ('.$how.')',
        ]);

        if ($fee > 0) {
            CreditLedgerEntry::create($base + [
                'merchant_id' => $redemption->merchant_id,
                'amount_cents' => $fee,
                'type' => CreditLedgerEntry::TYPE_MERCHANT_FEE_RETURNED,
                'description' => 'Local Goods fee of '.Money::format($fee).' given back on the refund',
            ]);
            CreditLedgerEntry::create($base + [
                'platform' => true,
                'amount_cents' => -$fee,
                'type' => CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE_RETURNED,
                'description' => 'Local Goods fee given back on a refund of redemption '.$redemption->reference(),
            ]);
        }

        if ($simulatedPullBack) {
            CreditLedgerEntry::create($base + [
                'merchant_id' => $redemption->merchant_id,
                'amount_cents' => $pulledBackCents,
                'type' => CreditLedgerEntry::TYPE_REFUND_REVERSAL,
                'merchant_payout_id' => $reversedFrom->id,
                'description' => 'Simulated pull-back of '.Money::format($pulledBackCents).' from simulated payout #'.$reversedFrom->id.' for the refund (simulated, no real money)',
            ]);
        } elseif ($reversedFrom !== null) {
            CreditLedgerEntry::create($base + [
                'merchant_id' => $redemption->merchant_id,
                'amount_cents' => $amountCents - $fee,
                'type' => CreditLedgerEntry::TYPE_REFUND_REVERSAL,
                'merchant_payout_id' => $reversedFrom->id,
                'description' => 'Stripe test-mode transfer '.$reversedFrom->stripe_transfer_id.' reversed by '.Money::format($amountCents - $fee).' for the refund ('.$reversalId.')',
            ]);
        }
    }

    /**
     * Unspent credits held for a refund to the employer (ADR 0028): they
     * leave the employer's balance at once, like a held redemption's
     * credits, so they can't be given to employees while the refund goes
     * through. Called inside the approval's transaction, after its checks.
     */
    public function holdEmployerRefund(Correction $correction, int $amountCents, ?Carbon $at = null): CreditLedgerEntry
    {
        $this->ensurePositive($amountCents);

        return CreditLedgerEntry::create([
            'employer_id' => $correction->employer_id,
            'amount_cents' => -$amountCents,
            'type' => CreditLedgerEntry::TYPE_EMPLOYER_REFUND_HOLD,
            'correction_id' => $correction->id,
            'description' => 'Unspent credits held for a refund of '.Money::format($amountCents),
            'created_at' => $at ?? now(),
        ]);
    }

    /**
     * One payment's part of an employer refund went through: Stripe's webhook
     * confirmed the card refund, or the simulated purchase was returned.
     * Amount 0, like review_approved: the hold already took the credits.
     */
    public function completeEmployerRefund(Correction $correction, CreditPurchase $purchase, int $amountCents, ?string $refundId = null, ?Carbon $at = null): CreditLedgerEntry
    {
        return CreditLedgerEntry::create([
            'employer_id' => $correction->employer_id,
            'amount_cents' => 0,
            'type' => CreditLedgerEntry::TYPE_EMPLOYER_REFUNDED,
            'credit_purchase_id' => $purchase->id,
            'correction_id' => $correction->id,
            'description' => Money::format($amountCents).' refunded on '.$purchase->reference
                .($refundId ? ' to the card (Stripe test mode, '.$refundId.')' : ' (simulated, no real money)'),
            'created_at' => $at ?? now(),
        ]);
    }

    /**
     * A card refund that had gone through failed later: Stripe has the money
     * back (ADR 0051). Amount 0: the hold still has the credits, until the
     * refund is sent again or closed.
     */
    public function returnEmployerRefund(Correction $correction, CreditPurchase $purchase, int $amountCents, string $refundId, Carbon $at): CreditLedgerEntry
    {
        return CreditLedgerEntry::create([
            'employer_id' => $correction->employer_id,
            'amount_cents' => 0,
            'type' => CreditLedgerEntry::TYPE_EMPLOYER_REFUND_RETURNED,
            'credit_purchase_id' => $purchase->id,
            'correction_id' => $correction->id,
            'description' => Money::format($amountCents).' refund on '.$purchase->reference.' failed after it went through (Stripe test mode, '.$refundId.'): the money is back',
            'created_at' => $at,
        ]);
    }

    /** A refund closed without happening (in full or in part): those held credits are the employer's again. */
    public function releaseEmployerRefund(Correction $correction, int $amountCents, ?Carbon $at = null): CreditLedgerEntry
    {
        $this->ensurePositive($amountCents);

        return CreditLedgerEntry::create([
            'employer_id' => $correction->employer_id,
            'amount_cents' => $amountCents,
            'type' => CreditLedgerEntry::TYPE_EMPLOYER_REFUND_RELEASED,
            'correction_id' => $correction->id,
            'description' => 'Refund closed: '.Money::format($amountCents).' of held credits back to give',
            'created_at' => $at ?? now(),
        ]);
    }

    /**
     * Stripe moved money of a card payment for a refund made in its Dashboard,
     * or a dispute (ADR 0051). Money taken: $credits come off the employer and $fees off
     * what Local Goods earned, both already limited to what is there. Money
     * back: the same in reverse, and $repaid returns what Local Goods covered.
     * There is always at least one line, even of 0: it says when Stripe moved
     * the money. Called only by CardPaymentChanges, in the transaction that
     * saves the movement.
     */
    public function recordStripePaymentMovement(StripeMovement $movement, int $credits, int $fees, int $repaid = 0): void
    {
        if (min($credits, $fees, $repaid) < 0 || $credits + $fees + $repaid > abs($movement->amount_cents)) {
            throw new InvalidArgumentException('Never more than Stripe moved.');
        }
        $change = $movement->change;
        $purchase = $change->creditPurchase;
        $back = $movement->amount_cents > 0;
        $what = $change->kind.' '.$change->stripe_id.' of '.Money::format(abs($movement->amount_cents)).' on '.($purchase?->reference ?? 'the BID program fee');
        $base = ['stripe_movement_id' => $movement->id, 'credit_purchase_id' => $purchase?->id, 'bid_program_fee_payment_id' => $change->bid_program_fee_payment_id];

        if ($purchase !== null) {
            CreditLedgerEntry::create($base + [
                'employer_id' => $purchase->employer_id,
                'amount_cents' => $back ? $credits : -$credits,
                'type' => $back ? CreditLedgerEntry::TYPE_STRIPE_CREDITS_RETURNED : CreditLedgerEntry::TYPE_STRIPE_CREDITS_TAKEN,
                'description' => $back ? 'Stripe returned the money of '.$what.', so these credits are back' : 'Credits taken back for '.$what.' in Stripe',
                'created_at' => $this->afterLastLine('employer_id', $purchase->employer_id),
            ]);
        }
        if ($purchase === null || $fees > 0) {
            CreditLedgerEntry::create($base + [
                'platform' => true,
                'amount_cents' => $back ? $fees : -$fees,
                'type' => $back ? CreditLedgerEntry::TYPE_STRIPE_FEES_RETURNED : CreditLedgerEntry::TYPE_STRIPE_FEES_TAKEN,
                'description' => $back ? 'Stripe returned the money of '.$what.', so this fee is back' : 'Fee given back for '.$what.' in Stripe',
                'created_at' => $this->afterLastLine('platform', true),
            ]);
        }
        if ($repaid > 0) {
            CreditLedgerEntry::create($base + [
                'platform' => true,
                'amount_cents' => $repaid,
                'type' => CreditLedgerEntry::TYPE_SHORTFALL_COVER_REPAID,
                'description' => 'Stripe returned the money of '.$what.', so Local Goods gets back what it covered',
                'created_at' => $this->afterLastLine('platform', true),
            ]);
        }
    }

    /** A platform admin's decision on a shortfall (ADR 0051): one line, linked to it. Called only by ShortfallSettlements. */
    public function recordShortfallSettlement(StripeShortfallSettlement $settlement): CreditLedgerEntry
    {
        $purchase = $settlement->change->creditPurchase;
        $collect = $settlement->method === StripeShortfallSettlement::COLLECT;

        return CreditLedgerEntry::create(($collect ? ['employer_id' => $purchase->employer_id] : ['platform' => true]) + [
            'amount_cents' => -$settlement->amount_cents,
            'type' => $collect ? CreditLedgerEntry::TYPE_SHORTFALL_COLLECTED : CreditLedgerEntry::TYPE_SHORTFALL_COVERED,
            'credit_purchase_id' => $purchase?->id,
            'bid_program_fee_payment_id' => $settlement->change->bid_program_fee_payment_id,
            'stripe_shortfall_settlement_id' => $settlement->id,
            'decided_by' => $settlement->decided_by_user_id,
            'description' => ($collect ? 'Collected from unspent credits' : 'Covered from fees Local Goods earned').' for '.$settlement->change->kind.' '.$settlement->change->stripe_id.' in Stripe',
            'created_at' => $collect ? $this->afterLastLine('employer_id', $purchase->employer_id) : $this->afterLastLine('platform', true),
        ]);
    }

    /**
     * Now, or this account's newest line if that is later (Stripe's clock can
     * be a little ahead of ours): what was limited to the balance now must
     * never come before the lines that made it in the replayed history.
     */
    private function afterLastLine(string $column, int|bool $account): Carbon
    {
        $last = CreditLedgerEntry::where($column, $account)->max('created_at');

        return $last !== null && ($last = Carbon::parse($last))->isAfter(now()) ? $last : now();
    }

    /**
     * Pays a merchant out of what cleared redemptions earned it, with no
     * Stripe transfer (the seed's weekly payouts). Refuses more than the
     * simulated part of what the merchant is owed, so it can never pay out
     * money that is waiting for a Stripe transfer.
     */
    public function payout(Merchant $merchant, int $amountCents, string $status, ?Carbon $at = null): MerchantPayout
    {
        $this->ensurePositive($amountCents);
        $at ??= now();

        return $this->solvency->transaction('a payout to '.$merchant->name, function () use ($merchant, $amountCents, $status, $at) {
            Merchant::whereKey($merchant->id)->lockForUpdate()->first();

            if ($amountCents > $merchant->payableCents()) {
                throw new InvalidArgumentException('That is more than the merchant is owed.');
            }

            if ($status === MerchantPayout::STATUS_SIMULATED && $amountCents > $merchant->owedSimulatedCents()) {
                throw new InvalidArgumentException('Part of that is owed through Stripe test mode, so it can\'t be paid out as simulated.');
            }

            $payout = MerchantPayout::create([
                'merchant_id' => $merchant->id,
                'amount_cents' => $amountCents,
                'status' => $status,
                'paid_at' => $at,
            ]);

            CreditLedgerEntry::create([
                'merchant_id' => $merchant->id,
                'amount_cents' => -$amountCents,
                'type' => CreditLedgerEntry::TYPE_PAYOUT,
                'merchant_payout_id' => $payout->id,
                'description' => 'Payout to '.$merchant->name.($status === MerchantPayout::STATUS_SIMULATED ? ' (simulated, no Stripe transfer)' : ''),
                'created_at' => $at,
            ]);

            return $payout;
        });
    }

    private function ensurePositive(int $amountCents): void
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Amounts must be more than zero.');
        }
    }
}
