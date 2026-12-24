<?php

namespace App\Services\Solvency;

use App\Models\BidProgramFeePayment;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry as E;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\StripeChange;
use App\Models\StripeEvent;
use App\Models\StripeMovement;
use App\Services\Payments\OpenShortfalls;
use Illuminate\Support\Facades\DB;

/**
 * The solvency rule (ADR 0033), read from the ledger. now() is the cheap
 * check of the current position (a handful of aggregate queries), used
 * after every money operation. history() replays every ledger line in
 * time order and checks the rule after each moment, so a moment of
 * insolvency in the past can't be hidden by a later correction.
 * recordsAgree() checks the ledger against the purchase, payout and
 * refund records it was written from. Read-only: never writes anything.
 */
class SolvencyCheck
{
    public function now(): SolvencyPosition
    {
        $byType = DB::table('credit_ledger_entries')->groupBy('type')->selectRaw('type, SUM(amount_cents) as total')
            ->pluck('total', 'type')->map(fn ($v) => (int) $v);
        $sum = fn (string ...$types) => array_sum(array_map(fn ($t) => $byType[$t] ?? 0, $types));

        $negatives = [];
        $negativeCents = 0;
        $accounts = [];
        foreach ([LedgerTranches::EMPLOYEE, LedgerTranches::EMPLOYER, LedgerTranches::MERCHANT] as $kind) {
            $column = LedgerTranches::ACCOUNT_COLUMNS[$kind];
            $accounts[$kind] = 0;
            foreach (DB::table('credit_ledger_entries')->whereNotNull($column)->groupBy($column)
                ->havingRaw('SUM(amount_cents) <> 0')->selectRaw("{$column} as id, SUM(amount_cents) as balance")->get() as $row) {
                $balance = (int) $row->balance;
                if ($balance > 0) {
                    $accounts[$kind] += $balance;
                } else {
                    $negatives[] = $kind.':'.$row->id;
                    $negativeCents += $balance;
                }
            }
        }
        $platform = (int) DB::table('credit_ledger_entries')->where('platform', true)->sum('amount_cents');
        if ($platform < 0) {
            $negatives[] = LedgerTranches::PLATFORM;
            $negativeCents += $platform;
        }

        // A redemption is held while its own line has no clearing or denial line yet.
        $held = DB::table('credit_ledger_entries')->whereNotNull('redemption_id')
            ->whereIn('type', [LedgerTranches::HOLDS_REDEMPTION, ...LedgerTranches::RESOLVES_HELD])
            ->groupBy('redemption_id')->havingRaw('SUM(amount_cents) < 0')
            ->selectRaw('-SUM(amount_cents) as held')->pluck('held')->map(fn ($v) => (int) $v);

        $refunded = $this->refundedByCorrection();
        $holds = DB::table('credit_ledger_entries')->whereNotNull('correction_id')->whereIn('type', LedgerTranches::REFUND_HOLD_TYPES)
            ->groupBy('correction_id')->selectRaw('correction_id, -SUM(amount_cents) as held')->pluck('held', 'correction_id')
            ->map(fn ($held, $id) => max(0, (int) $held - ($refunded[$id]['all'] ?? 0)))->filter();

        $stripeLines = DB::table('credit_ledger_entries as e')->join('merchant_payouts as p', 'p.id', '=', 'e.merchant_payout_id')
            ->where('p.status', '!=', MerchantPayout::STATUS_SIMULATED)
            ->whereIn('e.type', [E::TYPE_PAYOUT, E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL])
            ->groupBy('e.type')->selectRaw('e.type, SUM(e.amount_cents) as total')->pluck('total', 'type')->map(fn ($v) => (int) $v);
        // Sweeps sent through Stripe (or reserved for it) are Stripe money out, like a transfer (ADR 0034).
        $stripeSwept = -(int) DB::table('credit_ledger_entries as e')->join('operating_sweeps as s', 's.id', '=', 'e.operating_sweep_id')
            ->where('s.channel', OperatingSweep::CHANNEL_STRIPE)->whereIn('e.type', LedgerTranches::SWEEP_TYPES)->sum('e.amount_cents');
        $stripeIn = (int) DB::table('credit_ledger_entries as e')->join('credit_purchases as c', 'c.id', '=', 'e.credit_purchase_id')
            ->where('c.status', CreditPurchase::STATUS_PAID)->whereIn('e.type', [E::TYPE_PURCHASE, ...E::PURCHASE_FEE_TYPES])->sum('e.amount_cents')
            // The BID program fee (ADR 0044) is only ever written from a verified Stripe payment: all of it is Stripe money in.
            + $sum(E::TYPE_BID_PROGRAM_FEE);
        // Refunds made in the Stripe Dashboard: all of what Stripe moved, which can be more than their lines took (ADR 0051).
        $takenInStripe = -array_sum($this->stripePaymentMovements());

        return new SolvencyPosition(
            employerCents: $accounts[LedgerTranches::EMPLOYER],
            employeeCents: $accounts[LedgerTranches::EMPLOYEE],
            merchantCents: $accounts[LedgerTranches::MERCHANT],
            heldRedemptionsCents: (int) $held->sum(),
            heldRedemptions: $held->count(),
            refundHoldsCents: (int) $holds->sum(),
            refundHolds: $holds->count(),
            operatingCents: max(0, $platform),
            creditsPaidInCents: $sum(E::TYPE_PURCHASE),
            feesPaidInCents: $sum(...[...E::PURCHASE_FEE_TYPES, E::TYPE_BID_PROGRAM_FEE]),
            paidOutCents: -$sum(E::TYPE_PAYOUT),
            takenInStripeCents: $takenInStripe,
            pulledBackCents: $sum(E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL),
            refundedCents: array_sum(array_column($refunded, 'all')),
            stripeInCents: $stripeIn,
            stripeOutCents: -($stripeLines[E::TYPE_PAYOUT] ?? 0) - ($stripeLines[E::TYPE_PAYOUT_REVERSED] ?? 0)
                - ($stripeLines[E::TYPE_REFUND_REVERSAL] ?? 0) + array_sum(array_column($refunded, 'stripe')) + $stripeSwept + $takenInStripe,
            negativeAccounts: $negatives,
            negativeCents: $negativeCents,
            sweptCents: -$sum(...LedgerTranches::SWEEP_TYPES),
            sweepMismatches: $this->sweepMismatches(),
        );
    }

    /**
     * Replays every ledger line in time order (created_at, then id) and
     * checks the rule after each moment: all lines with the same timestamp
     * are one moment, as one operation writes its lines together.
     */
    public function history(): SolvencyHistory
    {
        $started = hrtime(true);
        $stripePurchases = array_flip(DB::table('credit_purchases')->where('status', CreditPurchase::STATUS_PAID)->pluck('id')->all());
        $simulatedPayouts = array_flip(DB::table('merchant_payouts')->where('status', MerchantPayout::STATUS_SIMULATED)->pluck('id')->all());
        $stripeSweeps = array_flip(DB::table('operating_sweeps')->where('channel', OperatingSweep::CHANNEL_STRIPE)->pluck('id')->all());
        $refundLines = $this->refundLineAmounts();
        $stripeMovements = $this->stripePaymentMovements();
        $recordedShort = 0; // open shortfalls from Dashboard refunds, by their own lines (ADR 0051)

        $balances = [];
        $gross = [LedgerTranches::EMPLOYEE => 0, LedgerTranches::EMPLOYER => 0, LedgerTranches::MERCHANT => 0, LedgerTranches::PLATFORM => 0];
        $negatives = [];
        $heldBy = [];
        $heldCents = 0;
        $holdBy = [];
        $holdCents = 0;
        $in = ['credits' => 0, 'fees' => 0, 'out' => 0, 'back' => 0, 'refunded' => 0, 'swept' => 0, 'taken' => 0, 'stripe_in' => 0, 'stripe_out' => 0];

        $entries = 0;
        $moments = 0;
        $first = null;
        $moment = null;
        $windows = [];
        $open = null;
        $failedMoments = 0;

        $bump = function (array &$map, int|string $key, int $delta, int &$total): void {
            $old = $map[$key] ?? 0;
            $new = $old + $delta;
            $total += max(0, $new) - max(0, $old);
            $map[$key] = $new;
        };

        // A real closure with references: an arrow function would copy the totals once, when it is made.
        $position = function () use (&$gross, &$heldCents, &$heldBy, &$holdCents, &$holdBy, &$in, &$negatives) {
            return new SolvencyPosition(
                employerCents: $gross[LedgerTranches::EMPLOYER],
                employeeCents: $gross[LedgerTranches::EMPLOYEE],
                merchantCents: $gross[LedgerTranches::MERCHANT],
                heldRedemptionsCents: $heldCents,
                heldRedemptions: count(array_filter($heldBy, fn ($c) => $c > 0)),
                refundHoldsCents: $holdCents,
                refundHolds: count(array_filter($holdBy, fn ($c) => $c > 0)),
                operatingCents: $gross[LedgerTranches::PLATFORM],
                creditsPaidInCents: $in['credits'],
                feesPaidInCents: $in['fees'],
                paidOutCents: $in['out'],
                pulledBackCents: $in['back'],
                refundedCents: $in['refunded'],
                stripeInCents: $in['stripe_in'],
                stripeOutCents: $in['stripe_out'],
                negativeAccounts: array_keys($negatives),
                negativeCents: array_sum($negatives),
                sweptCents: $in['swept'],
                takenInStripeCents: $in['taken'],
            );
        };

        $check = function (string $at) use (&$windows, &$open, &$failedMoments, &$recordedShort, $position): void {
            $now = $position();
            if ($now->passes()) {
                if ($open !== null) {
                    $windows[] = $open + ['to' => $at];
                    $open = null;
                }

                return;
            }
            $failedMoments++;
            // Exactly what refunds and disputes in Stripe left, and nothing else wrong: recorded when it happened, and over once it is settled.
            $known = $now->shortfallCents() === $recordedShort && $now->surplusCents() === 0 && $now->stripeOutCents - $now->takenInStripeCents <= $now->stripeInCents;
            $worst = $now->shortfallCents() + $now->stripeShortfallCents() + $now->surplusCents();
            if ($open === null) {
                $open = ['from' => $at, 'problem' => $now->problem(), 'worst_cents' => $worst, 'worst_at' => $at, 'accounts' => $now->negativeAccounts, 'known' => $known, 'moments' => 1];
            } else {
                $open['known'] = $open['known'] && $known;
                $open['moments']++;
                if ($worst > $open['worst_cents']) {
                    $open = ['worst_cents' => $worst, 'worst_at' => $at, 'problem' => $now->problem(), 'accounts' => $now->negativeAccounts] + $open;
                }
            }
        };

        $lines = DB::table('credit_ledger_entries')->orderBy('created_at')->orderBy('id')
            ->select(['id', 'created_at', 'type', 'amount_cents', 'employee_id', 'employer_id', 'merchant_id', 'platform',
                'redemption_id', 'correction_id', 'credit_purchase_id', 'merchant_payout_id', 'operating_sweep_id', 'stripe_movement_id'])->cursor();

        foreach ($lines as $line) {
            $at = (string) $line->created_at;
            if ($moment !== null && $at !== $moment) {
                $moments++;
                $check($moment);
            }
            $moment = $at;
            $first ??= $at;
            $entries++;

            $amount = (int) $line->amount_cents;
            $kind = match (true) {
                $line->employee_id !== null => LedgerTranches::EMPLOYEE,
                $line->employer_id !== null => LedgerTranches::EMPLOYER,
                $line->merchant_id !== null => LedgerTranches::MERCHANT,
                default => LedgerTranches::PLATFORM,
            };
            $key = $kind === LedgerTranches::PLATFORM ? $kind : $kind.':'.$line->{LedgerTranches::ACCOUNT_COLUMNS[$kind]};
            $bump($balances, $key, $amount, $gross[$kind]);
            if ($balances[$key] < 0) {
                $negatives[$key] = $balances[$key];
            } else {
                unset($negatives[$key]);
            }

            $type = $line->type;
            if ($line->redemption_id !== null && ($type === LedgerTranches::HOLDS_REDEMPTION || in_array($type, LedgerTranches::RESOLVES_HELD, true))) {
                $bump($heldBy, $line->redemption_id, -$amount, $heldCents);
            }
            if ($line->correction_id !== null && in_array($type, LedgerTranches::REFUND_HOLD_TYPES, true)) {
                $bump($holdBy, $line->correction_id, -$amount, $holdCents);
            }

            // The first line of a movement is when Stripe moved it, for its whole amount.
            if (isset($stripeMovements[$line->stripe_movement_id ?? 0])) {
                $moved = $stripeMovements[$line->stripe_movement_id];
                unset($stripeMovements[$line->stripe_movement_id]);
                $in['taken'] -= $moved;
                $in['stripe_out'] -= $moved;
                $recordedShort -= $moved;
            }
            if (in_array($type, E::STRIPE_PAYMENT_TYPES, true)) {
                $recordedShort += $amount;
            }
            $stripePayout = $line->merchant_payout_id !== null && ! isset($simulatedPayouts[$line->merchant_payout_id]);
            match ($type) {
                E::TYPE_PURCHASE => $in['credits'] += $amount,
                E::TYPE_PLATFORM_FEE, E::TYPE_EMPLOYER_PLATFORM_FEE, E::TYPE_BID_PROGRAM_FEE => $in['fees'] += $amount,
                E::TYPE_PAYOUT => $in['out'] -= $amount,
                E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL => $in['back'] += $amount,
                E::TYPE_OPERATING_SWEEP, E::TYPE_OPERATING_SWEEP_RETURNED, E::TYPE_OPERATING_SWEEP_REVERSED => $in['swept'] -= $amount,
                default => null,
            };
            if (in_array($type, LedgerTranches::SWEEP_TYPES, true) && isset($stripeSweeps[$line->operating_sweep_id])) {
                $in['stripe_out'] -= $amount;
            }
            if (in_array($type, [E::TYPE_PURCHASE, ...E::PURCHASE_FEE_TYPES], true) && isset($stripePurchases[$line->credit_purchase_id])) {
                $in['stripe_in'] += $amount;
            }
            if ($type === E::TYPE_BID_PROGRAM_FEE) {
                $in['stripe_in'] += $amount;
            }
            if (in_array($type, [E::TYPE_PAYOUT, E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL], true) && $stripePayout) {
                $in['stripe_out'] -= $amount;
            }
            if (($refund = $refundLines[$line->id] ?? null) !== null) {
                $in['refunded'] += $refund['amount'];
                $bump($holdBy, $line->correction_id, -$refund['amount'], $holdCents);
                if ($refund['stripe']) {
                    $in['stripe_out'] += $refund['amount'];
                }
            }
        }

        if ($moment !== null) {
            $moments++;
            $check($moment);
        }
        if ($open !== null) {
            $windows[] = $open + ['to' => null];
        }

        // A shortfall a Dashboard refund or a dispute left that was settled since is history, not a failure. One still open is a failure.
        $settled = array_values(array_filter($windows, fn ($w) => $w['known'] && $w['to'] !== null));
        $strip = fn (array $list) => array_map(fn ($w) => array_diff_key($w, ['known' => true, 'moments' => true]), $list);

        return new SolvencyHistory(
            entries: $entries,
            moments: $moments,
            firstEntryAt: $first,
            lastEntryAt: $moment,
            final: $position(),
            windows: $strip(array_values(array_filter($windows, fn ($w) => ! ($w['known'] && $w['to'] !== null)))),
            failedMoments: $failedMoments - array_sum(array_column($settled, 'moments')),
            mismatches: $this->recordsAgree(),
            durationMs: (int) round((hrtime(true) - $started) / 1e6),
            settled: $strip($settled),
        );
    }

    /**
     * The ledger next to the records it was written from: paid purchases,
     * payouts that went out, and employer refunds that went through. A
     * mismatch means a record moved money with no ledger line, or the other
     * way round. Returns one sentence per mismatch; empty when they agree.
     *
     * @return list<string>
     */
    public function recordsAgree(): array
    {
        $line = fn (string ...$types) => (int) DB::table('credit_ledger_entries')->whereIn('type', $types)->sum('amount_cents');
        $paid = CreditPurchase::whereIn('status', CreditPurchase::PAID_STATUSES);
        $money = fn (int $cents) => '$'.number_format($cents / 100, 2);
        $mismatches = [];

        $purchases = (int) (clone $paid)->sum('amount_cents') + (int) (clone $paid)->sum('platform_fee_cents') + (int) (clone $paid)->sum('employer_fee_cents');
        if ($purchases !== $line(E::TYPE_PURCHASE, ...E::PURCHASE_FEE_TYPES)) {
            $mismatches[] = 'Paid purchases come to '.$money($purchases).' but their ledger lines to '.$money($line(E::TYPE_PURCHASE, ...E::PURCHASE_FEE_TYPES)).'.';
        }

        // The BID program fee (ADR 0044): one line per paid program year.
        $bidFees = (int) BidProgramFeePayment::where('status', BidProgramFeePayment::STATUS_PAID)->sum('amount_cents');
        if ($bidFees !== $line(E::TYPE_BID_PROGRAM_FEE)) {
            $mismatches[] = 'Paid BID program fees come to '.$money($bidFees).' but their ledger lines to '.$money($line(E::TYPE_BID_PROGRAM_FEE)).'.';
        }

        // What came back of a payout has its own lines, checked in reversalMismatches().
        $payouts = (int) MerchantPayout::whereIn('status', MerchantPayout::WENT_OUT_STATUSES)->sum('amount_cents');
        $payoutLines = -$line(E::TYPE_PAYOUT);
        if ($payouts !== $payoutLines) {
            $mismatches[] = 'Payouts sent or simulated come to '.$money($payouts).' but their ledger lines to '.$money($payoutLines).'.';
        }

        // A sweep's line is written when it is reserved; a refused one also has its returned line (ADR 0034).
        $sweeps = (int) OperatingSweep::whereIn('status', [OperatingSweep::STATUS_PENDING, ...OperatingSweep::DONE_STATUSES])->sum('amount_cents') - array_sum($this->reversedInStripe('operating_sweep_id'));
        $sweepLines = -$line(...LedgerTranches::SWEEP_TYPES);
        if ($sweeps !== $sweepLines) {
            $mismatches[] = 'Sweeps to Local Goods Operating come to '.$money($sweeps).' but their ledger lines to '.$money($sweepLines).'.';
        }

        array_push($mismatches, ...$this->reversalMismatches(), ...$this->sweepMismatches(), ...$this->doubleTransfers(), ...$this->stripeRefundMismatches());

        $refunds = (int) CorrectionAction::where('status', CorrectionAction::STATUS_SUCCEEDED)->whereNotNull('credit_purchase_id')
            ->whereHas('correction', fn ($q) => $q->where('type', Correction::TYPE_EMPLOYER_REFUND))->sum('amount_cents');
        $refundLines = array_sum(array_column($this->refundedByCorrection(), 'all'));
        if ($refunds !== $refundLines) {
            $mismatches[] = 'Employer refunds that went through come to '.$money($refunds).' but the ledger records '.$money($refundLines).'.';
        }

        return $mismatches;
    }

    /**
     * Each sweep next to its own ledger lines (ADR 0048): money that went to
     * Local Goods Operating, or is reserved for it, is off the books by
     * exactly its amount; a refused sweep nets to nothing,
     * and what was reversed in the Stripe Dashboard is back on them (ADR 0051). A sweep returned in
     * the ledger that has a Stripe transfer did leave, so it is a mismatch.
     *
     * @return list<string>
     */
    public function sweepMismatches(): array
    {
        $lines = DB::table('credit_ledger_entries')->whereNotNull('operating_sweep_id')->whereIn('type', LedgerTranches::SWEEP_TYPES)
            ->groupBy('operating_sweep_id')->selectRaw('operating_sweep_id, -SUM(amount_cents) as swept')->pluck('swept', 'operating_sweep_id');
        $back = $this->reversedInStripe('operating_sweep_id');
        $out = [];

        foreach (DB::table('operating_sweeps')->orderBy('id')->get(['id', 'amount_cents', 'status', 'stripe_transfer_id']) as $sweep) {
            $left = $sweep->status !== OperatingSweep::STATUS_FAILED || $sweep->stripe_transfer_id !== null ? (int) $sweep->amount_cents - ($back[$sweep->id] ?? 0) : 0;
            $booked = (int) ($lines[$sweep->id] ?? 0);
            if ($left !== $booked) {
                $out[] = 'Sweep #'.$sweep->id.' to Local Goods Operating moved $'.number_format($left / 100, 2).' but its ledger lines say $'.number_format($booked / 100, 2).'.';
            }
        }

        return $out;
    }

    /** @return array<int, int> cents Stripe moved back for reversals made in its Dashboard, by payout or sweep id (ADR 0051) */
    private function reversedInStripe(string $column): array
    {
        return DB::table('stripe_movements as m')->join('stripe_changes as c', 'c.id', '=', 'm.stripe_change_id')
            ->where('m.type', StripeMovement::TYPE_TRANSFER_REVERSAL)->whereNotNull('c.'.$column)
            ->groupBy('c.'.$column)->selectRaw('c.'.$column.' as record, SUM(m.amount_cents) as back')->pluck('back', 'record')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Payouts reversed in the Stripe Dashboard (ADR 0051), next to their own
     * ledger lines: each saved movement is owed again for its amount, no
     * payout gives back more than was sent, and none is marked reversed
     * without a line. Also names reversals that could not be booked. (Lines
     * from before ADR 0051 have no movement; stripe:check-reversals puts
     * those next to Stripe.)
     *
     * @return list<string>
     */
    private function reversalMismatches(): array
    {
        $money = fn (int $cents) => '$'.number_format($cents / 100, 2);
        $moved = $this->reversedInStripe('merchant_payout_id');
        $lines = DB::table('credit_ledger_entries')->whereNotNull('merchant_payout_id')->whereIn('type', [E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL])
            ->groupBy('merchant_payout_id')->selectRaw('merchant_payout_id as id, SUM(amount_cents) as back, SUM(CASE WHEN type = ? THEN amount_cents ELSE 0 END) as owed_again,'
                .' SUM(CASE WHEN type = ? AND stripe_movement_id IS NOT NULL THEN amount_cents ELSE 0 END) as moved', [E::TYPE_PAYOUT_REVERSED, E::TYPE_PAYOUT_REVERSED])->get()->keyBy('id');
        $out = [];

        foreach (DB::table('merchant_payouts')->where(fn ($q) => $q->whereIn('id', [...array_keys($moved), ...$lines->keys()->all()])->orWhere('status', MerchantPayout::STATUS_REVERSED))
            ->orderBy('id')->get(['id', 'amount_cents', 'status']) as $payout) {
            $line = $lines->get($payout->id);
            $booked = (int) ($line->moved ?? 0);
            if ($booked !== ($moved[$payout->id] ?? 0)) {
                $out[] = 'Stripe moved back '.$money($moved[$payout->id] ?? 0).' of payout #'.$payout->id.', but its ledger lines say '.$money($booked).'.';
            }
            if ((int) ($line->back ?? 0) > $payout->amount_cents) {
                $out[] = 'Payout #'.$payout->id.' was '.$money((int) $payout->amount_cents).', but the ledger says '.$money((int) $line->back).' of it came back.';
            }
            if ($payout->status === MerchantPayout::STATUS_REVERSED && (int) ($line->owed_again ?? 0) === 0) {
                $out[] = 'Payout #'.$payout->id.' is marked reversed, but the ledger has nothing owed again for it.';
            }
        }

        foreach (DB::table('stripe_changes')->where('kind', StripeChange::KIND_TRANSFER_REVERSAL)->where('state', StripeChange::STATE_FLAGGED)->orderBy('id')->get() as $change) {
            $out[] = 'Stripe reversed '.$money((int) $change->amount_cents).' of transfer '.$change->stripe_parent_id.' ('.$change->stripe_id.'), and it could not be booked. A person must check.';
        }

        return $out;
    }

    /** @return array<int, int> each saved movement of card money that has a ledger line, and its cents: negative left (ADR 0051) */
    private function stripePaymentMovements(): array
    {
        return DB::table('stripe_movements as m')->whereIn('m.type', StripeMovement::PAYMENT_TYPES)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('credit_ledger_entries as e')->whereColumn('e.stripe_movement_id', 'm.id'))
            ->pluck('m.amount_cents', 'm.id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Refunds made in the Stripe Dashboard (ADR 0051), next to their own
     * ledger lines: every movement has one, no refund took or gave back more
     * than Stripe moved, and each settlement's line is its amount. Also names
     * refunds that could not be booked.
     *
     * @return list<string>
     */
    private function stripeRefundMismatches(): array
    {
        $money = fn (int $cents) => '$'.number_format($cents / 100, 2);
        $out = [];

        foreach (DB::table('stripe_movements as m')->join('stripe_changes as c', 'c.id', '=', 'm.stripe_change_id')->whereIn('m.type', StripeMovement::PAYMENT_TYPES)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('credit_ledger_entries as e')->whereColumn('e.stripe_movement_id', 'm.id'))
            ->orderBy('m.id')->get(['c.stripe_id', 'm.amount_cents']) as $row) {
            $out[] = 'Stripe moved '.$money(abs((int) $row->amount_cents)).' for '.$row->stripe_id.', but the ledger has no line for it.';
        }
        foreach (OpenShortfalls::byChange() as $id => $open) {
            if ($open < 0) {
                $out[] = 'The ledger took '.$money(-$open).' more than Stripe did for '.DB::table('stripe_changes')->where('id', $id)->value('stripe_id').'.';
            }
        }
        foreach (DB::table('stripe_shortfall_settlements as s')->leftJoin('credit_ledger_entries as e', 'e.stripe_shortfall_settlement_id', '=', 's.id')
            ->groupBy('s.id', 's.amount_cents')->havingRaw('COALESCE(SUM(e.amount_cents), 0) + s.amount_cents <> 0')->orderBy('s.id')->get(['s.id', 's.amount_cents']) as $row) {
            $out[] = 'Shortfall settlement #'.$row->id.' is '.$money((int) $row->amount_cents).', but its ledger line says something else.';
        }
        foreach (DB::table('stripe_changes')->whereIn('kind', [StripeChange::KIND_REFUND, StripeChange::KIND_DISPUTE])->where('state', StripeChange::STATE_FLAGGED)->orderBy('id')->get() as $change) {
            if ($change->kind === StripeChange::KIND_DISPUTE && StripeChange::isInquiry($change->status)) {
                continue; // Only a question from the bank: no money moved.
            }
            $out[] = 'Stripe has a '.$money((int) $change->amount_cents).' '.$change->kind.' ('.$change->stripe_id.') of '.$change->stripe_parent_id.' that could not be booked as Stripe shows it. A person must check.';
        }

        return $out;
    }

    /**
     * Transfers Stripe reported for money already sent once (ADR 0048), still
     * not reversed in full. The ledger never counts them; a person decides.
     *
     * @return list<string>
     */
    private function doubleTransfers(): array
    {
        $events = DB::table('stripe_events')->whereIn('type', ['transfer.created', 'transfer.reversed'])->where('outcome', 'like', 'double transfer%')->pluck('outcome');
        $reversed = $events->filter(fn ($o) => str_starts_with($o, StripeEvent::DOUBLE_REVERSED))->map(fn ($o) => substr($o, strlen(StripeEvent::DOUBLE_REVERSED)));

        return $events->filter(fn ($o) => str_starts_with($o, StripeEvent::DOUBLE))->map(fn ($o) => substr($o, strlen(StripeEvent::DOUBLE)))
            ->diff($reversed)->unique()->map(fn ($id) => 'Stripe made a second transfer ('.$id.') for money already sent. See Reconciliation.')->values()->all();
    }

    /** "merchant:3" → "Farragut Grind (merchant)"; employees only by initials and number. */
    public static function accountLabel(string $key): string
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, null);

        return match ($kind) {
            LedgerTranches::MERCHANT => (Merchant::find($id)?->name ?? 'Merchant #'.$id).' (merchant)',
            LedgerTranches::EMPLOYEE => (Employee::find($id)?->publicLabel() ?? '#'.$id).' (employee)',
            LedgerTranches::EMPLOYER => (Employer::find($id)?->name ?? 'Employer #'.$id).' (employer)',
            default => 'Local Goods platform account',
        };
    }

    /**
     * Employer refunds that went out, by correction: the employer_refunded
     * line (amount 0) is matched to its succeeded action, which holds the
     * amount. "stripe" is the part refunded to a card in test mode.
     *
     * @return array<int, array{all: int, stripe: int}>
     */
    private function refundedByCorrection(): array
    {
        $out = [];
        foreach ($this->refundActions() as $key => $action) {
            if (! $action['recorded']) {
                continue;
            }
            $id = (int) explode(':', $key)[0];
            $out[$id]['all'] = ($out[$id]['all'] ?? 0) + $action['amount'];
            $out[$id]['stripe'] = ($out[$id]['stripe'] ?? 0) + ($action['stripe'] ? $action['amount'] : 0);
        }

        return $out;
    }

    /**
     * Employer-refund actions keyed "correction:purchase" (one action per
     * payment per refund): succeeded only unless $all, and whether the
     * ledger has its line.
     *
     * @return array<string, array{amount: int, stripe: bool, recorded: bool, done: bool}>
     */
    private function refundActions(bool $all = false): array
    {
        $recorded = DB::table('credit_ledger_entries')->where('type', E::TYPE_EMPLOYER_REFUNDED)
            ->get(['correction_id', 'credit_purchase_id'])->mapWithKeys(fn ($r) => [$r->correction_id.':'.$r->credit_purchase_id => true]);

        return DB::table('correction_actions')->when(! $all, fn ($q) => $q->where('status', CorrectionAction::STATUS_SUCCEEDED))->whereNotNull('credit_purchase_id')
            ->get(['correction_id', 'credit_purchase_id', 'amount_cents', 'kind', 'status'])
            ->mapWithKeys(fn ($a) => [$a->correction_id.':'.$a->credit_purchase_id => [
                'amount' => (int) $a->amount_cents,
                'stripe' => $a->kind === CorrectionAction::KIND_CARD_REFUND,
                'recorded' => isset($recorded[$a->correction_id.':'.$a->credit_purchase_id]),
                'done' => $a->status === CorrectionAction::STATUS_SUCCEEDED,
            ]])->all();
    }

    /**
     * What each employer-refund line stands for, by its id, as those lines
     * are amount 0: money out when a refund went through, and back when it
     * failed later. A refund sent again after that has two "went through"
     * lines, so each is counted only if it was undone by its own "came back"
     * line, or is the newest and still done (ADR 0051). Late failures from
     * before that have no such line, and their refund isn't done: not counted.
     *
     * @return array<int, array{amount: int, stripe: bool}>
     */
    private function refundLineAmounts(): array
    {
        $actions = $this->refundActions(all: true);
        $out = [];
        foreach (DB::table('credit_ledger_entries')->whereIn('type', [E::TYPE_EMPLOYER_REFUNDED, E::TYPE_EMPLOYER_REFUND_RETURNED])->orderBy('id')
            ->get(['id', 'type', 'correction_id', 'credit_purchase_id'])->groupBy(fn ($l) => $l->correction_id.':'.$l->credit_purchase_id) as $key => $lines) {
            if (($action = $actions[$key] ?? null) === null) {
                continue;
            }
            foreach ($lines as $i => $line) {
                $next = $lines[$i + 1] ?? null;
                if ($line->type === E::TYPE_EMPLOYER_REFUND_RETURNED) {
                    $out[$line->id] = ['amount' => -$action['amount'], 'stripe' => $action['stripe']];
                } elseif ($next === null ? $action['done'] : $next->type === E::TYPE_EMPLOYER_REFUND_RETURNED) {
                    $out[$line->id] = ['amount' => $action['amount'], 'stripe' => $action['stripe']];
                }
            }
        }

        return $out;
    }
}
