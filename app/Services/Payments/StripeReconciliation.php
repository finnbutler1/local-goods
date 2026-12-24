<?php

namespace App\Services\Payments;

use App\Models\Bid;
use App\Models\BidProgramFeePayment;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\MerchantPayout;
use App\Models\OperatingAccount;
use App\Models\OperatingSweep;
use App\Models\Redemption;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\Solvency\SolvencyCheck;
use App\Support\Money;
use App\Support\StripeEnvironment;
use App\Support\StripeMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Puts the ledger next to Stripe for Stripe-funded activity only (ADR 0015):
 * purchases paid in Stripe test mode (credits plus any platform fee, ADR
 * 0021) against Stripe's payments, Stripe-
 * channel payouts against Stripe's transfers, and the platform balance.
 * Simulated purchases and payouts are not part of the check; they are only
 * counted. Each difference comes back as a plain-English sentence.
 *
 * The window starts at the last Reset demo (when the BID row was seeded),
 * because a reset clears Local Goods' records but not Stripe's.
 *
 * Only this environment's objects are counted (StripeEnvironment): local
 * development and production can share one Stripe sandbox. An object
 * counts if its tag matches, or if it has no tag (made before tagging) but
 * this database already knows its id. Everything else is listed in a
 * separate "From another environment, not counted" note with its totals.
 *
 * Corrections (ADR 0028): refund reversals Local Goods made are taken off
 * the transfers it counts (Stripe nets them off too), each reversal and
 * each card refund to an employer is matched by id and amount, and refunds
 * have their own total. With no corrections every number is as before.
 * What was reversed in the Stripe Dashboard and booked (ADR 0051) is taken off
 * the transfers and sweeps it counts too.
 *
 * The merchant fee (ADR 0029): a transfer is the sale less the fee, so the
 * fee stays in the platform's balance, and the expected balance already
 * includes it. Each sent transfer plus its fee must be its redemption's
 * total, and the platform account's fee lines must add up to the fees on
 * cleared sales less what completed refunds gave back. With no fee (the
 * default) every number and sentence is as before.
 *
 * Two accounts (ADR 0034): the platform balance is the customer funds
 * account, so the balance it should hold is also net of sweeps to Local
 * Goods Operating. Each sweep is matched by id and amount to Stripe's
 * transfer, both ways, and one reversed in Stripe is a mismatch until
 * its webhook books it (ADR 0051). Local Goods Operating's own balance is checked too:
 * only this environment sends to it and it is never paid out, so it must
 * equal every sweep sent, unless sweeps were cleared by a Reset demo since
 * it was made (then it is a note). With no sweeps every number is as before.
 *
 * Changes made without the app (ADR 0051): every refund and dispute of our
 * payments, every reversal of our transfers and every payout from the
 * platform balance is named when the ledger doesn't have it for the same
 * amount, and every one the ledger has must be in Stripe. 'complete' is true
 * only when everything was read: anything else is "not fully checked", never
 * "matches", even with no mismatch found.
 */
class StripeReconciliation
{
    /** Payments and transfers grow with every sale; refunds, disputes and payouts are rare. At a limit the report is not complete. */
    private const READ_AT_MOST = ['payments' => 2000, 'transfers' => 2000, 'refunds' => 300, 'disputes' => 300, 'payouts from the platform balance' => 300];

    private const UNCLEAR = ' It doesn\'t add up, so it can\'t be booked: a person must look at it in Stripe.';

    /** @var list<array{kind: string, id: string, parent: string, cents: int, what: string}> see report()['unrecorded'] */
    private array $unrecorded = [];

    /** @var list<array{kind: string, line: string, since: Carbon}> differences that only wait for Stripe's webhook */
    private array $awaiting = [];

    /** @var list<array{kind: string, line: string}> total lines that such a wait also throws out */
    private array $knockOn = [];

    public function __construct(private StripeGateway $stripe, private SolvencyCheck $solvency) {}

    public function report(): array
    {
        $since = Bid::orderBy('id')->value('created_at');
        $since = $since ? Carbon::parse($since) : now()->subDays(30);

        $report = [
            'active' => StripeMode::active(),
            'problem' => StripeMode::problem(),
            'since' => $since,
            'simulated' => [
                'purchases' => CreditPurchase::where('status', CreditPurchase::STATUS_SIMULATED)->count(),
                'purchase_cents' => (int) CreditPurchase::where('status', CreditPurchase::STATUS_SIMULATED)->sum('amount_cents'),
                'payouts' => MerchantPayout::where('status', MerchantPayout::STATUS_SIMULATED)->count(),
                'payout_cents' => (int) MerchantPayout::where('status', MerchantPayout::STATUS_SIMULATED)->sum('amount_cents'),
                'refunds' => CorrectionAction::where('kind', CorrectionAction::KIND_SIMULATED)->count(),
                'refund_cents' => (int) CorrectionAction::where('kind', CorrectionAction::KIND_SIMULATED)->sum('amount_cents'),
            ],
            'environment' => StripeEnvironment::label(),
            'error' => null,
            // True only when Stripe was read, all of it. Never say "matches" without it (ADR 0051).
            'complete' => false,
            // Why not, in plain words.
            'unread' => [],
            // Refunds, disputes and reversals made in Stripe that "Record from Stripe" can book.
            'unrecorded' => [],
            'mismatches' => [],
            // Set when every mismatch is only a webhook not here yet (oldest first), for the demo
            // activity generator, which waits a while before counting it (ADR 0032).
            'only_awaiting_webhooks_since' => null,
            'notes' => [],
            // Local Goods Operating's check (ADR 0034); only in Stripe test mode.
            'operating' => null,
            'other' => ['payments' => 0, 'payment_cents' => 0, 'transfers' => 0, 'transfer_cents' => 0, 'refunds' => 0, 'refund_cents' => 0, 'lines' => []],
        ];

        $local = $this->localTotals();
        $report['ledger'] = $local;

        if (! $report['active']) {
            $report['unread'][] = 'Stripe is off or blocked on this server, so nothing was read from it.';

            return $report;
        }

        try {
            $allIntents = collect($this->read($report, 'payments', $this->stripe->listPaymentIntents(...), $since));
            $intents = $allIntents
                ->filter(fn ($pi) => isset($pi['metadata']['lg_purchase_token']) && ($pi['status'] ?? null) === 'succeeded')
                ->keyBy('id');
            // The BID program fee (ADR 0044): its own metadata key, never a credit purchase.
            $bidIntents = $allIntents
                ->filter(fn ($pi) => isset($pi['metadata']['lg_bid_fee_token']) && ($pi['status'] ?? null) === 'succeeded')
                ->keyBy('id');
            $allTransfers = collect($this->read($report, 'transfers', $this->stripe->listTransfers(...), $since));
            $transfers = $allTransfers->filter(fn ($tr) => isset($tr['metadata']['lg_payout_key']))->keyBy('id');
            $sweepTransfers = $allTransfers->filter(fn ($tr) => isset($tr['metadata']['lg_sweep_key']))->keyBy('id');
            // Every refund, so one made by hand in the Stripe dashboard on a BID program fee is seen too.
            $allRefunds = collect($this->read($report, 'refunds', $this->stripe->listRefunds(...), $since));
            $refunds = $allRefunds
                ->filter(fn ($re) => isset($re['metadata']['lg_correction_key']))
                ->keyBy('id');
            $disputes = collect($this->read($report, 'disputes', $this->stripe->listDisputes(...), $since));
            $payouts = collect($this->read($report, 'payouts from the platform balance', $this->stripe->listPayouts(...), $since));
            $balance = $this->stripe->retrieveBalance();
        } catch (StripeGatewayException $e) {
            $report['error'] = $e->getMessage();
            $report['unread'][] = 'Stripe could not be read: '.$e->getMessage();

            return $report;
        }

        [$intents, $otherIntents] = $intents->partition(fn ($pi) => $this->ourPayment($pi));
        [$transfers, $otherTransfers] = $transfers->partition(fn ($tr) => $this->ourTransfer($tr));
        [$refunds, $otherRefunds] = $refunds->partition(fn ($re) => $this->ourRefund($re));
        [$sweepTransfers, $otherSweeps] = $sweepTransfers->partition(fn ($tr) => $this->ourSweep($tr));
        // Always tagged (the fee came after tagging), so only another environment's tag puts one aside.
        [$bidIntents, $otherBidIntents] = $bidIntents->partition(fn ($pi) => StripeEnvironment::of($pi['metadata'] ?? null) !== StripeEnvironment::OTHER);
        $report['other'] = $this->otherEnvironments($otherIntents->merge($otherBidIntents), $otherTransfers->merge($otherSweeps), $otherRefunds);
        $succeeded = $refunds->where('status', 'succeeded');

        $report['stripe'] = [
            'purchase_cents' => (int) $intents->sum(fn ($pi) => $pi['amount_received'] ?? $pi['amount']),
            'purchases' => $intents->count(),
            'transfer_cents' => (int) $transfers->sum(fn ($tr) => $tr['amount'] - ($tr['amount_reversed'] ?? 0)),
            'transfers' => $transfers->count(),
            'refund_cents' => (int) $succeeded->sum('amount'),
            'refunds' => $succeeded->count(),
            'bid_fee_cents' => (int) $bidIntents->sum(fn ($pi) => $pi['amount_received'] ?? $pi['amount']),
            'bid_fees' => $bidIntents->count(),
            'balance_cents' => self::usd($balance['available'] ?? []) + self::usd($balance['pending'] ?? []),
            'available_cents' => self::usd($balance['available'] ?? []),
        ];

        [$this->awaiting, $this->knockOn, $this->unrecorded] = [[], [], []];
        $report['mismatches'] = [...$this->comparePurchases($intents), ...$this->compareTransfers($transfers),
            ...$this->compareReversals($transfers), ...$this->compareRefunds($refunds), ...$this->compareMerchantFees(), ...$this->compareSweeps($sweepTransfers),
            ...$this->compareBidProgramFees($bidIntents, $allRefunds, $local)];
        try {
            array_push($report['mismatches'], ...$this->compareDashboardPayments($allRefunds, $disputes, $intents, $bidIntents, $since, $report),
                ...$this->compareDashboardReversals($transfers, $sweepTransfers), ...$this->comparePlatformPayouts($payouts));
        } catch (StripeGatewayException $e) {
            $report['unread'][] = 'Stripe could not show every reversal of a transfer: '.$e->getMessage();
        }
        $report['unrecorded'] = $this->unrecorded;

        if ($local['purchase_cents'] !== $report['stripe']['purchase_cents']) {
            $report['mismatches'][] = $this->knockOn('purchase', 'Purchases: the ledger counts '.Money::format($local['purchase_cents']).' paid through Stripe'.self::feeSplit($local).'; Stripe received '
                .Money::format($report['stripe']['purchase_cents']).'. Difference: '.Money::format($report['stripe']['purchase_cents'] - $local['purchase_cents']).'.');
        }
        // The fee's own ledger lines, on the platform account, must add up to the fees those purchases charged.
        if ($local['fee_cents'] !== $local['fee_line_cents']) {
            $report['mismatches'][] = 'Platform fees: Stripe-paid purchases charged '.Money::format($local['fee_cents']).' in platform fees, but the platform account in the ledger has '
                .Money::format($local['fee_line_cents']).' for them.';
        }
        if ($local['transfer_cents'] !== $report['stripe']['transfer_cents']) {
            $report['mismatches'][] = $this->knockOn('reversal', 'Transfers: the ledger counts '.Money::format($local['transfer_cents']).' sent to merchants through Stripe; Stripe shows '
                .Money::format($report['stripe']['transfer_cents']).'. Difference: '.Money::format($report['stripe']['transfer_cents'] - $local['transfer_cents']).'.');
        }

        if ($local['refund_cents'] !== $report['stripe']['refund_cents']) {
            $report['mismatches'][] = $this->knockOn('refund', 'Refunds to employers: the ledger counts '.Money::format($local['refund_cents']).' refunded to cards through Stripe; Stripe shows '
                .Money::format($report['stripe']['refund_cents']).'. Difference: '.Money::format($report['stripe']['refund_cents'] - $local['refund_cents']).'.');
        }
        $report['operating'] = $this->operating($sweepTransfers, $since);
        if ($report['operating']['mismatch'] !== null) {
            $report['mismatches'][] = $report['operating']['mismatch'];
        }
        if ($report['operating']['error'] !== null) {
            $report['unread'][] = 'Local Goods Operating\'s balance could not be read.';
        }
        $report['complete'] = $report['unread'] === [];
        $report['only_awaiting_webhooks_since'] = $this->onlyAwaitingSince($report['mismatches']);

        $expected = $local['purchase_cents'] + $local['bid_fee_cents'] - $local['transfer_cents'] - $local['refund_cents'] - $local['dashboard_refund_cents'] - $local['sweep_cents']
            - (int) self::leftForBank($payouts)->sum('amount');
        $report['expected_balance_cents'] = $expected;
        if ($report['stripe']['balance_cents'] !== $expected) {
            $report['notes'][] = 'Stripe\'s platform balance, the customer funds account ('.Money::format($report['stripe']['balance_cents']).'), differs from Stripe-paid purchases'
                .($local['bid_fee_cents'] > 0 ? ' and BID program fees' : '').' minus transfers'.($local['refund_cents'] + $local['dashboard_refund_cents'] > 0 ? ', refunds' : '')
                .($local['sweep_cents'] > 0 ? ' and sweeps to Local Goods Operating' : '').' ('
                .Money::format($expected).') by '.Money::format($report['stripe']['balance_cents'] - $expected).'. That is expected: in test mode Stripe takes its card fees from this balance, and it also holds test activity from before the last Reset demo and from other environments sharing this Stripe account. Not counted as a mismatch.';
        }
        if ($report['operating']['note'] !== null) {
            $report['notes'][] = $report['operating']['note'];
        }
        foreach (OperatingSweep::where('status', OperatingSweep::STATUS_PENDING)->get() as $sweep) {
            $report['notes'][] = 'Sweep #'.$sweep->id.' of '.Money::format($sweep->amount_cents).' to Local Goods Operating is reserved but Stripe has not confirmed it'
                .($sweep->failure_reason ? ' ('.$sweep->failure_reason.')' : '').'. Press Retry owed transfers: Local Goods asks Stripe what it has first, and only sends if nothing is there.';
        }

        $unsent = MerchantPayout::stripe()->where(fn ($q) => $q->whereIn('status', MerchantPayout::UNSENT_STATUSES)
            ->orWhere('status', MerchantPayout::STATUS_REVERSED)->orWhereNotNull('reversed_at'))->with('merchant')->get();
        foreach ($unsent as $row) {
            $owed = $row->wasReversedInStripe() ? PayAgain::owedCents($row) : $row->amount_cents;
            if ($owed === 0) {
                continue;
            }
            $report['notes'][] = Money::format($owed).' owed to '.$row->merchant->name.' through Stripe is not sent yet ('
                .match (true) {
                    $row->status === MerchantPayout::STATUS_OWED => 'waiting for the merchant to finish Stripe onboarding',
                    $row->wasReversedInStripe() => 'reversed in Stripe; a person decides what happens next',
                    default => $row->failure_reason ?? 'being sent',
                }.').';
        }

        foreach (CorrectionAction::whereIn('kind', [CorrectionAction::KIND_TRANSFER_REVERSAL, CorrectionAction::KIND_CARD_REFUND])
            ->whereIn('status', [CorrectionAction::STATUS_PENDING, CorrectionAction::STATUS_PROCESSING, CorrectionAction::STATUS_FAILED])->get() as $action) {
            $report['notes'][] = 'Correction #'.$action->correction_id.': '.Money::format($action->amount_cents)
                .($action->kind === CorrectionAction::KIND_CARD_REFUND ? ' card refund' : ' refund reversal').' not confirmed yet ('
                .($action->status === CorrectionAction::STATUS_FAILED ? 'Stripe refused it: '.$action->failure_reason : 'waiting for Stripe\'s webhook').'). Not in the totals above until it is.';
        }

        return $report;
    }

    /** One list from Stripe. At its limit there may be more, so the report is not complete. */
    private function read(array &$report, string $what, callable $list, Carbon $since): array
    {
        $most = self::READ_AT_MOST[$what];
        $found = $list($since->getTimestamp(), $most);
        if (count($found) >= $most) {
            $report['unread'][] = 'Stripe has '.number_format($most).' or more '.$what.' since '.$since->copy()->setTimezone('America/New_York')->format('M j, Y').'. Only the newest '.number_format($most).' were read.';
        }

        return $found;
    }

    /**
     * Refunds and disputes nobody made through the app (ADR 0051), both ways:
     * what each one took from Stripe and has not returned must be what the
     * ledger has booked for it. An inquiry has moved nothing: a note.
     *
     * @return list<string>
     */
    private function compareDashboardPayments(Collection $refunds, Collection $disputes, Collection $intents, Collection $bidIntents, Carbon $since, array &$report): array
    {
        $out = [];
        $purchases = CreditPurchase::whereNotNull('stripe_payment_intent_id')->with('employer')->get()->keyBy('stripe_payment_intent_id');
        $fees = BidProgramFeePayment::whereNotNull('stripe_payment_intent_id')->get()->keyBy('stripe_payment_intent_id');
        $ours = $purchases->keys()->merge($fees->keys())->merge($intents->keys())->merge($bidIntents->keys())->flip();
        $changes = StripeChange::whereIn('kind', [StripeChange::KIND_REFUND, StripeChange::KIND_DISPUTE])
            ->withSum(['movements as booked_cents' => fn ($q) => $q->whereIn('type', StripeMovement::PAYMENT_TYPES)], 'amount_cents')->get()->keyBy('stripe_id');
        $about = fn (string $payment) => match (true) {
            $purchases->has($payment) => $purchases[$payment]->reference.' ('.$purchases[$payment]->employer->name.')',
            $fees->has($payment) || $bidIntents->has($payment) => 'a BID program fee payment',
            default => 'payment '.$payment,
        };
        $seen = [];

        $made = $refunds->reject(fn ($r) => isset($r['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($r))->map(fn ($r) => [StripeChange::KIND_REFUND, $r])
            ->concat($disputes->map(fn ($d) => [StripeChange::KIND_DISPUTE, $d]));
        foreach ($made as [$kind, $object]) {
            $payment = $object['payment_intent'] ?? '';
            if (! $ours->has($payment)) {
                continue;
            }
            $seen[] = $object['id'];
            $dispute = $kind === StripeChange::KIND_DISPUTE;
            $what = $about($payment);
            $now = CardPaymentChanges::asStripeHasIt($kind, $object);
            $change = $changes->get($object['id']);
            if ($dispute && $now['moves'] === [] && $now['problem'] === null) {
                $report['notes'][] = 'A bank asked about '.Money::format($now['amount']).' of '.$what.' ('.$object['id'].'). No money has moved. Answer it in Stripe.';

                continue;
            }
            $took = -(int) array_sum(array_column($now['moves'], 'cents'));
            $booked = -(int) ($change?->booked_cents ?? 0);
            $unclear = $now['problem'] !== null || $change?->state === StripeChange::STATE_FLAGGED;
            if ($took === $booked && ! $unclear) {
                continue;
            }
            $paid = $purchases->get($payment)?->isStripe() || $fees->get($payment)?->isPaid();
            // A refund of the BID program fee that isn't recorded here yet is already named by compareBidProgramFees.
            if ($dispute || $purchases->has($payment) || $intents->has($payment) || $change?->state === StripeChange::STATE_RECORDED) {
                $out[] = 'A '.Money::format($now['amount']).($dispute ? ' dispute' : ' refund').' of '.$what.' ('.$object['id'].') was '.($dispute ? 'opened by the cardholder\'s bank' : 'made in the Stripe dashboard')
                    .'. Stripe has taken '.Money::format($took).' for it; the ledger has '.Money::format($booked).'.'.match (true) {
                        $unclear => self::UNCLEAR,
                        ! $paid => ' Its payment isn\'t recorded here yet either, so that comes first.',
                        default => ' Record it on Stripe Changes.',
                    };
            }
            if (! $unclear && $paid) {
                $this->unrecorded[] = ['kind' => $kind, 'id' => $object['id'], 'parent' => $payment, 'cents' => $took - $booked, 'what' => $what];
            }
        }

        // The other way: booked here, gone from Stripe. Only for lists read to the end.
        foreach ($changes->reject(fn ($c) => in_array($c->stripe_id, $seen, true))->where('state', StripeChange::STATE_RECORDED) as $change) {
            $cut = count($change->kind === StripeChange::KIND_DISPUTE ? $disputes : $refunds) >= self::READ_AT_MOST[$change->kind === StripeChange::KIND_DISPUTE ? 'disputes' : 'refunds'];
            if (! $cut && ($change->stripe_created_at === null || $change->stripe_created_at->gte($since))) {
                $out[] = 'The ledger has a '.Money::format($change->amount_cents).' '.$change->kind.' ('.$change->stripe_id.'), but Stripe shows no such '.$change->kind.' since the last reset.';
            }
        }

        return $out;
    }

    /**
     * Reversals made in the Stripe Dashboard on transfers and sweeps recorded
     * here (ADR 0051), against the ledger's own reversal lines.
     *
     * @return list<string>
     *
     * @throws StripeGatewayException when Stripe can't list a transfer's reversals
     */
    private function compareDashboardReversals(Collection $transfers, Collection $sweepTransfers): array
    {
        $out = [];
        $payouts = MerchantPayout::whereIn('status', [MerchantPayout::STATUS_SENT, MerchantPayout::STATUS_REVERSED])->with('merchant')->get();
        $records = $payouts->toBase()->concat(OperatingSweep::where('status', OperatingSweep::STATUS_SENT)->get());
        $byId = $transfers->union($sweepTransfers);

        foreach ($records as $record) {
            $transfer = $byId->get($record->stripe_transfer_id);
            if ($transfer === null) {
                continue; // named by compareTransfers or compareSweeps
            }
            $total = (int) ($transfer['amount_reversed'] ?? 0);
            $made = collect($transfer['reversals']['data'] ?? []);
            if ((int) $made->sum('amount') !== $total) {
                $made = collect($this->stripe->findReversals($transfer['id'])); // The transfer lists only its newest few.
            }
            $dashboard = $made->reject(fn ($r) => isset($r['metadata']['lg_correction_key']) || CorrectionProcessor::madeReversal($r));
            $booked = (int) $record->reversalLines()->sum('amount_cents');
            if ((int) $dashboard->sum('amount') === $booked) {
                continue;
            }
            $what = $record instanceof MerchantPayout ? 'the payment to '.$record->merchant->name : 'sweep #'.$record->id.' to Local Goods Operating';
            $changes = StripeChange::whereIn('stripe_id', $dashboard->pluck('id'))->pluck('state', 'stripe_id');
            $new = $dashboard->reject(fn ($r) => ($changes[$r['id']] ?? null) === StripeChange::STATE_RECORDED);
            // The code before ADR 0051 booked the whole transfer with no Stripe id: nothing can be booked on top of that.
            $before = $record->reversalLines()->whereNull('stripe_movement_id')->exists();
            foreach ($new as $reversal) {
                $flagged = $before || ($changes[$reversal['id']] ?? null) === StripeChange::STATE_FLAGGED;
                $out[] = Money::format($reversal['amount']).' of '.$what.' ('.$transfer['id'].') was reversed in the Stripe dashboard ('.$reversal['id'].'), and the ledger doesn\'t have it.'
                    .($flagged ? self::UNCLEAR : ' Record it on Stripe Changes.');
                if (! $flagged) {
                    $this->unrecorded[] = ['kind' => StripeChange::KIND_TRANSFER_REVERSAL, 'id' => $reversal['id'], 'parent' => $transfer['id'], 'cents' => (int) $reversal['amount'], 'what' => $what];
                }
            }
            if ($new->isEmpty()) {
                $out[] = 'The ledger says '.Money::format($booked).' of '.$what.' ('.$transfer['id'].') was reversed in the Stripe dashboard; Stripe shows '.Money::format((int) $dashboard->sum('amount')).'.';
            }
        }

        return $out;
    }

    /**
     * Money Stripe paid from the platform balance to a bank. The app never
     * does this, so each one is customer money that left without a record.
     *
     * @return list<string>
     */
    private function comparePlatformPayouts(Collection $payouts): array
    {
        return self::leftForBank($payouts)->map(fn ($p) => 'Stripe paid '.Money::format($p['amount']).' from the platform balance to a bank account ('.$p['id']
            .'). Local Goods never does this, and the ledger can\'t record it. Check it in Stripe, and set the payout schedule to manual.')->values()->all();
    }

    private static function leftForBank(Collection $payouts): Collection
    {
        // A failed or cancelled payout, or one Stripe took back, returned the money.
        return $payouts->reject(fn ($p) => in_array($p['status'] ?? null, ['failed', 'canceled'], true) || ($p['reversed_by'] ?? null) !== null || ($p['original_payout'] ?? null) !== null);
    }

    /**
     * purchase_cents is what the employer paid: credits plus platform fees,
     * both kinds (ADR 0021, ADR 0042; 0 while the fees are off).
     *
     * transfer_cents is sent transfers less the refund reversals on them
     * (ADR 0028) and what was reversed in the Dashboard (ADR 0051), as Stripe nets them off; refund_cents is card refunds to
     * employers Stripe confirmed.
     *
     * @return array{purchase_cents: int, credit_cents: int, fee_cents: int, fee_line_cents: int, purchases: int, transfer_cents: int, transfers: int, refund_reversal_cents: int, refund_cents: int, refunds: int}
     */
    private function localTotals(): array
    {
        $paid = CreditPurchase::where('status', CreditPurchase::STATUS_PAID);
        $sent = MerchantPayout::where('status', MerchantPayout::STATUS_SENT);
        $wentOut = MerchantPayout::whereIn('status', [MerchantPayout::STATUS_SENT, MerchantPayout::STATUS_REVERSED]);
        $credits = (int) (clone $paid)->sum('amount_cents');
        $fees = (int) (clone $paid)->sum('platform_fee_cents') + (int) (clone $paid)->sum('employer_fee_cents');
        $reversed = (int) CorrectionAction::where('kind', CorrectionAction::KIND_TRANSFER_REVERSAL)->where('status', CorrectionAction::STATUS_SUCCEEDED)
            ->whereIn('merchant_payout_id', (clone $wentOut)->select('id'))->sum('amount_cents');
        $refunds = CorrectionAction::where('kind', CorrectionAction::KIND_CARD_REFUND)->where('status', CorrectionAction::STATUS_SUCCEEDED);

        return [
            'purchase_cents' => $credits + $fees,
            'credit_cents' => $credits,
            'fee_cents' => $fees,
            'fee_line_cents' => (int) CreditLedgerEntry::where('platform', true)->whereIn('type', CreditLedgerEntry::PURCHASE_FEE_TYPES)
                ->whereIn('credit_purchase_id', (clone $paid)->select('id'))->sum('amount_cents'),
            'purchases' => (clone $paid)->count(),
            'transfer_cents' => (int) (clone $wentOut)->sum('amount_cents') - $reversed
                - (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)->whereIn('merchant_payout_id', (clone $wentOut)->select('id'))->sum('amount_cents'),
            'transfers' => (clone $sent)->count(),
            'refund_reversal_cents' => $reversed,
            'refund_cents' => (int) (clone $refunds)->sum('amount_cents'),
            'refunds' => (clone $refunds)->count(),
            // Refunds made in the Stripe Dashboard and booked, less those that failed (ADR 0051).
            'dashboard_refund_cents' => -(int) StripeMovement::whereIn('type', StripeMovement::PAYMENT_TYPES)->sum('amount_cents'),
            // Kept by the platform on Stripe-paid sales, net of fees given back on refunds (ADR 0029). Already inside the expected balance.
            'merchant_fee_cents' => (int) CreditLedgerEntry::where('platform', true)
                ->whereIn('type', [CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE, CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE_RETURNED])
                ->whereIn('redemption_id', (clone $sent)->select('redemption_id'))->sum('amount_cents'),
            // Sent to Local Goods Operating through Stripe (ADR 0034): no longer in the customer funds account.
            'sweep_cents' => self::sentSweepCents(),
            'sweeps' => OperatingSweep::where('status', OperatingSweep::STATUS_SENT)->count(),
            // The BID program fee (ADR 0044), always paid through Stripe, and its platform ledger lines.
            'bid_fee_cents' => (int) BidProgramFeePayment::where('status', BidProgramFeePayment::STATUS_PAID)->sum('amount_cents'),
            'bid_fees' => BidProgramFeePayment::where('status', BidProgramFeePayment::STATUS_PAID)->count(),
            'bid_fee_line_cents' => (int) CreditLedgerEntry::where('platform', true)->where('type', CreditLedgerEntry::TYPE_BID_PROGRAM_FEE)->sum('amount_cents'),
        ];
    }

    /**
     * The BID program fee (ADR 0044), both ways: every paid program year has
     * its successful Stripe payment at the same amount, every BID fee payment
     * Stripe has is a paid year here, the ledger lines add up to the paid
     * years, and every refund of one is recorded. The app never refunds this
     * fee, so a refund can only have been made by hand in the Stripe
     * dashboard; its webhook records it (ADR 0051), and until then it is flagged.
     *
     * @return list<string>
     */
    private function compareBidProgramFees($intents, $allRefunds, array $local): array
    {
        $out = [];
        $paid = BidProgramFeePayment::where('status', BidProgramFeePayment::STATUS_PAID)->with('district')->orderBy('id')->get();
        $label = fn (BidProgramFeePayment $p) => 'the '.($p->district?->name ?? 'district').' program fee for program year '.$p->program_year;

        foreach ($paid as $payment) {
            $pi = $intents->get($payment->stripe_payment_intent_id);
            if ($pi === null) {
                $out[] = 'Local Goods counts '.$label($payment).' ('.Money::format($payment->amount_cents).') as paid through Stripe ('
                    .$payment->stripe_payment_intent_id.'), but Stripe has no such successful payment since the last reset.';
            } elseif (($pi['amount_received'] ?? $pi['amount']) !== $payment->amount_cents) {
                $out[] = ucfirst($label($payment)).' is '.Money::format($payment->amount_cents).' in the ledger but Stripe received '
                    .Money::format($pi['amount_received'] ?? $pi['amount']).' ('.$pi['id'].').';
            }
        }

        foreach ($intents->except($paid->pluck('stripe_payment_intent_id')->filter()->all()) as $pi) {
            $pending = BidProgramFeePayment::where('payment_token', $pi['metadata']['lg_bid_fee_token'])->where('status', BidProgramFeePayment::STATUS_PENDING)->first();
            $out[] = $pending
                ? $this->awaiting('bid_fee', $pending->updated_at, 'Stripe received '.Money::format($pi['amount_received'] ?? $pi['amount']).' for '.$label($pending).' ('.$pi['id'].'), but Local Goods still shows it due: the webhook has not arrived. Check the webhook endpoint in Stripe.')
                : 'Stripe has a '.Money::format($pi['amount_received'] ?? $pi['amount']).' BID program fee payment ('.$pi['id'].') that Local Goods has no ledger record of (for example a program year paid twice, or a payment that did not match). Check before acting: Local Goods never refunds this fee in the app.';
        }

        if ($local['bid_fee_cents'] !== $local['bid_fee_line_cents']) {
            $out[] = 'BID program fees: paid program years come to '.Money::format($local['bid_fee_cents']).', but the platform account in the ledger has '
                .Money::format($local['bid_fee_line_cents']).' for them.';
        }

        $byIntent = $paid->keyBy('stripe_payment_intent_id');
        $feeIntents = $intents->keys()->merge($byIntent->keys())->filter()->unique()->all();
        $recorded = StripeChange::whereNotNull('bid_program_fee_payment_id')->where('state', StripeChange::STATE_RECORDED)->pluck('stripe_id')->all();
        foreach ($allRefunds->filter(fn ($re) => in_array($re['payment_intent'] ?? null, $feeIntents, true) && ($re['status'] ?? null) !== 'failed' && ! in_array($re['id'], $recorded, true)) as $refund) {
            $payment = $byIntent->get($refund['payment_intent']);
            $out[] = 'A '.Money::format($refund['amount']).' refund ('.$refund['id'].') of '.($payment ? $label($payment) : 'a BID program fee payment ('.$refund['payment_intent'].')')
                .' was made in the Stripe dashboard, and Local Goods has not recorded it. Check before acting: Local Goods never refunds this fee in the app.';
        }

        return $out;
    }

    /**
     * The merchant fee (ADR 0029): every sent transfer plus the fee held
     * back from it is its redemption's total, at the redemption's own
     * snapshot; and the platform account's merchant fee lines are the fees
     * on cleared sales less the shares completed refunds gave back.
     *
     * @return list<string>
     */
    private function compareMerchantFees(): array
    {
        $out = [];

        foreach (MerchantPayout::where('status', MerchantPayout::STATUS_SENT)->whereNotNull('redemption_id')->with('redemption')->get() as $row) {
            if ($row->redemption && ($row->amount_cents + $row->fee_cents !== $row->redemption->amount_cents || $row->fee_cents !== (int) $row->redemption->merchant_fee_cents)) {
                $out[] = 'Transfer '.$row->stripe_transfer_id.' ('.Money::format($row->amount_cents).') plus the Local Goods fee held back ('.Money::format($row->fee_cents)
                    .') should be redemption '.$row->redemption->reference().'\'s '.Money::format($row->redemption->amount_cents).' less its '.Money::format((int) $row->redemption->merchant_fee_cents).' fee.';
            }
        }

        $charged = (int) Redemption::where('status', Redemption::STATUS_APPROVED)->sum('merchant_fee_cents');
        $returned = (int) Correction::where('type', Correction::TYPE_REDEMPTION_REFUND)->where('status', Correction::STATUS_COMPLETED)->sum('fee_cents');
        $lines = (int) CreditLedgerEntry::where('platform', true)
            ->whereIn('type', [CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE, CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE_RETURNED])->sum('amount_cents');

        if ($lines !== $charged - $returned) {
            $out[] = 'Local Goods fees on merchant sales: cleared sales charged '.Money::format($charged).' and refunds gave back '.Money::format($returned)
                .', but the platform account in the ledger has '.Money::format($lines).' for them.';
        }

        return $out;
    }

    /** @return list<string> */
    private function comparePurchases($intents): array
    {
        $out = [];
        $paid = CreditPurchase::where('status', CreditPurchase::STATUS_PAID)->get();

        foreach ($paid as $purchase) {
            $pi = $intents->get($purchase->stripe_payment_intent_id);
            if ($pi === null) {
                $out[] = 'Local Goods counts '.$purchase->reference.' ('.Money::format($purchase->totalCents()).') as paid through Stripe ('
                    .$purchase->stripe_payment_intent_id.'), but Stripe has no such successful payment since the last reset.';
            } elseif (($pi['amount_received'] ?? $pi['amount']) !== $purchase->totalCents()) {
                $out[] = $purchase->reference.' is '.Money::format($purchase->totalCents()).' in the ledger'
                    .($purchase->platform_fee_cents > 0 ? ' (credits '.Money::format($purchase->amount_cents).' + platform fee '.Money::format($purchase->platform_fee_cents).')' : '')
                    .($purchase->hasEmployerFee() ? ' (credits '.Money::format($purchase->amount_cents).' + employer platform fee '.Money::format($purchase->employer_fee_cents).')' : '')
                    .' but Stripe received '
                    .Money::format($pi['amount_received'] ?? $pi['amount']).' ('.$pi['id'].').';
            }
        }

        $known = $paid->pluck('stripe_payment_intent_id')->filter()->all();
        foreach ($intents->except($known) as $pi) {
            $pending = CreditPurchase::where('payment_token', $pi['metadata']['lg_purchase_token'])->where('status', CreditPurchase::STATUS_PENDING)->first();
            $out[] = $pending
                ? $this->awaiting('purchase', $pending->updated_at, 'Stripe received '.Money::format($pi['amount_received'] ?? $pi['amount']).' for '.$pending->reference.' ('.$pi['id'].'), but Local Goods still shows it pending: the webhook has not arrived. Check the webhook endpoint in Stripe.')
                : 'Stripe has a '.Money::format($pi['amount_received'] ?? $pi['amount']).' payment ('.$pi['id'].') that Local Goods has no ledger record of (for example a purchase paid twice). Check before refunding it in Stripe.';
        }

        return $out;
    }

    /** @return list<string> */
    private function compareTransfers($transfers): array
    {
        $out = [];
        $rows = MerchantPayout::whereIn('status', [MerchantPayout::STATUS_SENT, MerchantPayout::STATUS_REVERSED])->with('merchant')->get();

        foreach ($rows as $row) {
            $tr = $transfers->get($row->stripe_transfer_id);
            if ($tr === null) {
                $out[] = 'Local Goods recorded transfer '.$row->stripe_transfer_id.' of '.Money::format($row->amount_cents).' to '.$row->merchant->name.', but Stripe has no such transfer since the last reset.';
            } elseif ($tr['amount'] !== $row->amount_cents) {
                $out[] = 'Transfer '.$tr['id'].' is '.Money::format($row->amount_cents).' in the ledger but '.Money::format($tr['amount']).' in Stripe.';
            } elseif (($tr['reversed'] ?? false) && $row->status === MerchantPayout::STATUS_SENT && self::refundReversedCents($row) + $row->reversedCents() !== $tr['amount']) {
                $out[] = $this->knockOn('reversal', 'Stripe shows transfer '.$tr['id'].' to '.$row->merchant->name.' as reversed, but Local Goods still counts it as paid.');
            }
        }

        $known = $rows->pluck('stripe_transfer_id')->filter()->all();
        foreach ($transfers->except($known) as $tr) {
            $key = $tr['metadata']['lg_payout_key'] ?? null;
            $row = StripeSendKey::itemOf($key) === null ? null : MerchantPayout::stripe()->with('merchant')
                ->where(fn ($q) => StripeSendKey::orWhereItem($q, $key))->first();

            if ($row !== null && $rows->contains('id', $row->id)) {
                // Sent twice (ADR 0048). Once the extra one is reversed in full the money is back and nothing is off.
                if (($tr['amount_reversed'] ?? 0) < $tr['amount']) {
                    $out[] = 'Stripe has a second '.Money::format($tr['amount']).' transfer ('.$tr['id'].') to '.$row->merchant->name.' for a sale already paid by '.$row->stripe_transfer_id
                        .'. The shop was sent the money twice. Check both in Stripe before reversing the second.';
                }

                continue;
            }

            $out[] = $row !== null
                ? 'Stripe made transfer '.$tr['id'].' of '.Money::format($tr['amount']).' to '.$row->merchant->name.', but Local Goods still shows it as not sent. Press Retry owed transfers to record it; nothing is sent again.'
                : 'Stripe has a '.Money::format($tr['amount']).' transfer ('.$tr['id'].') to '.($tr['destination'] ?? 'a connected account').' that Local Goods has no record of.';
        }

        return $out;
    }

    /**
     * Sweeps to Local Goods Operating (ADR 0034) against Stripe's transfers,
     * by id and amount, both ways. What was reversed in Stripe is booked by
     * its webhook (ADR 0051); until then it is a mismatch.
     *
     * @return list<string>
     */
    private function compareSweeps($transfers): array
    {
        $out = [];
        $sent = OperatingSweep::where('status', OperatingSweep::STATUS_SENT)->get();
        $destination = OperatingAccount::current()?->stripe_account_id;

        foreach ($sent as $sweep) {
            $tr = $transfers->get($sweep->stripe_transfer_id);
            if ($tr === null) {
                $out[] = 'Local Goods recorded sweep #'.$sweep->id.' of '.Money::format($sweep->amount_cents).' to Local Goods Operating ('.$sweep->stripe_transfer_id.'), but Stripe has no such transfer since the last reset.';
            } elseif ($tr['amount'] !== $sweep->amount_cents) {
                $out[] = 'Sweep transfer '.$tr['id'].' is '.Money::format($sweep->amount_cents).' in the ledger but '.Money::format($tr['amount']).' in Stripe.';
            } elseif (($tr['destination'] ?? null) !== $destination) {
                $out[] = 'Sweep transfer '.$tr['id'].' went to '.($tr['destination'] ?? 'an unknown account').', not to Local Goods Operating.';
            } elseif (($missing = ($tr['amount_reversed'] ?? 0) - (int) $sweep->reversalLines()->sum('amount_cents')) !== 0) {
                $out[] = 'Stripe shows '.Money::format($missing).' of sweep transfer '.$tr['id'].' reversed back to the customer funds account, but the ledger still counts it as swept: the webhook has not arrived. Check the webhook endpoint in Stripe.';
            }
        }

        // Each sweep against its own ledger lines (ADR 0048).
        array_push($out, ...$this->solvency->sweepMismatches());

        $byItem = OperatingSweep::whereNotNull('idempotency_key')->get()->keyBy(fn ($s) => StripeSendKey::itemOf($s->idempotency_key) ?? $s->idempotency_key);
        foreach ($transfers->except($sent->pluck('stripe_transfer_id')->filter()->all()) as $tr) {
            $sweep = $byItem->get(StripeSendKey::itemOf($tr['metadata']['lg_sweep_key']) ?? $tr['metadata']['lg_sweep_key']);
            if ($sweep !== null && $sweep->status !== OperatingSweep::STATUS_PENDING) {
                // Reversed in full: the money is back, so nothing is off.
                if (($tr['amount_reversed'] ?? 0) < $tr['amount']) {
                    $out[] = $sweep->status === OperatingSweep::STATUS_SENT
                        ? 'Stripe has a second '.Money::format($tr['amount']).' transfer ('.$tr['id'].') for sweep #'.$sweep->id.', already sent as '.$sweep->stripe_transfer_id.'. Check both in Stripe before reversing the second.'
                        : 'Stripe made sweep transfer '.$tr['id'].' of '.Money::format($tr['amount']).' for sweep #'.$sweep->id.', but the ledger says that money came back. A person decides what happens next; nothing is changed automatically.';
                }

                continue;
            }
            $out[] = $sweep !== null
                ? 'Stripe made sweep transfer '.$tr['id'].' of '.Money::format($tr['amount']).' for sweep #'.$sweep->id.', but Local Goods never got the answer. Press Retry owed transfers to record it; nothing is sent again.'
                : 'Stripe has a '.Money::format($tr['amount']).' sweep transfer ('.$tr['id'].') that Local Goods has no record of.';
        }

        return $out;
    }

    /**
     * Local Goods Operating's own balance against the sweeps sent to it.
     *
     * @return array{set_up: bool, account_id: ?string, expected_cents: int, balance_cents: ?int, matches: ?bool, error: ?string, mismatch: ?string, note: ?string}
     */
    private function operating($transfers, Carbon $since): array
    {
        $account = OperatingAccount::current();
        $out = ['set_up' => $account?->stripe_account_id !== null, 'account_id' => $account?->stripe_account_id,
            'expected_cents' => self::sentSweepCents(),
            'balance_cents' => null, 'matches' => null, 'error' => null, 'mismatch' => null, 'note' => null];

        if (! $out['set_up']) {
            $out['note'] = 'Local Goods Operating is not set up in Stripe yet, so there is no operating balance to check. Create it below.';

            return $out;
        }

        try {
            $balance = $this->stripe->retrieveAccountBalance($account->stripe_account_id);
        } catch (StripeGatewayException $e) {
            $out['error'] = $e->getMessage();
            $out['note'] = 'Couldn\'t read Local Goods Operating\'s balance from Stripe just now: '.$e->getMessage();

            return $out;
        }

        $out['balance_cents'] = self::usd($balance['available'] ?? []) + self::usd($balance['pending'] ?? []);
        $out['matches'] = $out['balance_cents'] === $out['expected_cents'];
        if (! $out['matches']) {
            $line = 'Local Goods Operating holds '.Money::format($out['balance_cents']).' in Stripe, but the sweeps sent to it come to '.Money::format($out['expected_cents']).'.';
            // Only this environment sends to it and it is never paid out, so it must match, unless a Reset demo has
            // cleared sweeps made before it (Stripe keeps the money; Local Goods forgets the records).
            $account->created_at->lt($since)
                ? $out['note'] = $line.' That can be expected here: a Reset demo since the account was made cleared earlier sweeps from the ledger, but not the money in Stripe. Not counted as a mismatch.'
                : $out['mismatch'] = $line.' Only Local Goods sends money there, so they should be equal. Check before changing anything.';
        }

        return $out;
    }

    /** Sent to Local Goods Operating, less what was reversed since (ADR 0051). */
    private static function sentSweepCents(): int
    {
        $sent = OperatingSweep::where('status', OperatingSweep::STATUS_SENT);

        return (int) (clone $sent)->sum('amount_cents') - (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_OPERATING_SWEEP_REVERSED)
            ->whereIn('operating_sweep_id', (clone $sent)->select('id'))->sum('amount_cents');
    }

    /** Refund reversals (ADR 0028) Stripe confirmed on this payout's transfer. */
    private static function refundReversedCents(MerchantPayout $row): int
    {
        return (int) CorrectionAction::where('kind', CorrectionAction::KIND_TRANSFER_REVERSAL)->where('merchant_payout_id', $row->id)
            ->where('status', CorrectionAction::STATUS_SUCCEEDED)->sum('amount_cents');
    }

    /**
     * Every refund reversal (ADR 0028) against the reversals Stripe lists on
     * our transfers: each one recorded here must be there with the same
     * amount, and each one of ours Stripe has must be recorded here.
     *
     * @return list<string>
     */
    private function compareReversals($transfers): array
    {
        $out = [];
        $stripe = $transfers->flatMap(fn ($tr) => collect($tr['reversals']['data'] ?? [])->map(fn ($r) => $r + ['transfer' => $tr['id']]))
            ->filter(fn ($r) => isset($r['metadata']['lg_correction_key']))->keyBy('id');
        $actions = CorrectionAction::where('kind', CorrectionAction::KIND_TRANSFER_REVERSAL)->with('payout.merchant')->get();

        foreach ($actions->where('status', CorrectionAction::STATUS_SUCCEEDED) as $action) {
            $reversal = $stripe->get($action->stripe_id);
            if ($reversal === null) {
                $out[] = 'Local Goods recorded refund reversal '.$action->stripe_id.' of '.Money::format($action->amount_cents).' on transfer '.$action->payout->stripe_transfer_id
                    .' to '.$action->payout->merchant->name.', but Stripe shows no such reversal since the last reset.';
            } elseif ($reversal['amount'] !== $action->amount_cents) {
                $out[] = 'Refund reversal '.$action->stripe_id.' is '.Money::format($action->amount_cents).' in the ledger but '.Money::format($reversal['amount']).' in Stripe.';
            }
        }

        $byItem = self::byItem($actions);
        foreach ($stripe->except($actions->where('status', CorrectionAction::STATUS_SUCCEEDED)->pluck('stripe_id')->all()) as $reversal) {
            $action = self::actionOf($reversal, $byItem) ?? $actions->firstWhere('stripe_id', $reversal['id']);
            if ($action?->status === CorrectionAction::STATUS_SUCCEEDED) {
                $out[] = 'Stripe has a second '.Money::format($reversal['amount']).' reversal ('.$reversal['id'].') on transfer '.$reversal['transfer'].' for a refund already recorded as '.$action->stripe_id.'. The shop was charged for it twice. A person decides what happens next.';

                continue;
            }
            $out[] = $action
                ? $this->awaiting('reversal', $action->updated_at, 'Stripe reversed '.Money::format($reversal['amount']).' of transfer '.$reversal['transfer'].' for a refund ('.$reversal['id'].'), but Local Goods hasn\'t recorded it yet: the webhook has not arrived. Check the webhook endpoint in Stripe.')
                : 'Stripe has a '.Money::format($reversal['amount']).' refund reversal ('.$reversal['id'].') on transfer '.$reversal['transfer'].' that Local Goods has no record of.';
        }

        return $out;
    }

    /**
     * Card refunds to employers (ADR 0028), by id and amount, both ways.
     *
     * @return list<string>
     */
    private function compareRefunds($refunds): array
    {
        $out = [];
        $actions = CorrectionAction::where('kind', CorrectionAction::KIND_CARD_REFUND)->with('creditPurchase')->get();

        foreach ($actions->where('status', CorrectionAction::STATUS_SUCCEEDED) as $action) {
            $refund = $refunds->get($action->stripe_id);
            if ($refund === null) {
                $out[] = 'Local Goods recorded card refund '.$action->stripe_id.' of '.Money::format($action->amount_cents).' on '.$action->creditPurchase->reference.', but Stripe shows no such refund since the last reset.';
            } elseif ($refund['amount'] !== $action->amount_cents) {
                $out[] = 'Card refund '.$action->stripe_id.' is '.Money::format($action->amount_cents).' in the ledger but '.Money::format($refund['amount']).' in Stripe.';
            } elseif (($refund['status'] ?? null) !== 'succeeded') {
                $out[] = 'Local Goods counts card refund '.$action->stripe_id.' as done, but Stripe shows it as '.($refund['status'] ?? 'unknown').'.';
            }
        }

        $byItem = self::byItem($actions);
        foreach ($refunds->where('status', 'succeeded')->except($actions->where('status', CorrectionAction::STATUS_SUCCEEDED)->pluck('stripe_id')->all()) as $refund) {
            $action = self::actionOf($refund, $byItem) ?? $actions->firstWhere('stripe_id', $refund['id']);
            if ($action?->status === CorrectionAction::STATUS_SUCCEEDED) {
                $out[] = 'Stripe has a second '.Money::format($refund['amount']).' card refund ('.$refund['id'].') for a refund already recorded as '.$action->stripe_id.'. The card was refunded twice. A person decides what happens next.';

                continue;
            }
            $out[] = $action
                ? $this->awaiting('refund', $action->updated_at, 'Stripe refunded '.Money::format($refund['amount']).' ('.$refund['id'].'), but Local Goods hasn\'t recorded it yet: the webhook has not arrived. Check the webhook endpoint in Stripe.')
                : 'Stripe has a '.Money::format($refund['amount']).' refund ('.$refund['id'].') that Local Goods has no record of.';
        }

        return $out;
    }

    /** Correction actions by the item their key is for, whatever the attempt (ADR 0048). */
    private static function byItem(Collection $actions): Collection
    {
        return $actions->whereNotNull('idempotency_key')->keyBy(fn ($a) => StripeSendKey::itemOf($a->idempotency_key) ?? $a->idempotency_key);
    }

    private static function actionOf(array $object, Collection $byItem): ?CorrectionAction
    {
        $key = $object['metadata']['lg_correction_key'];

        return $byItem->get(StripeSendKey::itemOf($key) ?? $key);
    }

    private function awaiting(string $kind, $since, string $line): string
    {
        $this->awaiting[] = ['kind' => $kind, 'line' => $line, 'since' => Carbon::parse($since ?? now())];

        return $line;
    }

    private function knockOn(string $kind, string $line): string
    {
        $this->knockOn[] = ['kind' => $kind, 'line' => $line];

        return $line;
    }

    /**
     * When the oldest webhook still on its way was sent, if waiting for
     * webhooks is all that is wrong: every mismatch is one of them, or a
     * total line of the same kind that they throw out. Anything else, or
     * nothing waiting, gives null.
     *
     * @param  list<string>  $mismatches
     */
    private function onlyAwaitingSince(array $mismatches): ?Carbon
    {
        $waiting = collect($this->awaiting);
        $explained = $waiting->pluck('line')
            ->merge(collect($this->knockOn)->whereIn('kind', $waiting->pluck('kind')->unique()->all())->pluck('line'));

        return $waiting->isNotEmpty() && collect($mismatches)->diff($explained)->isEmpty()
            ? $waiting->pluck('since')->sort()->first()
            : null;
    }

    /** " (credits $X + platform fees $Y)", or nothing while no Stripe-paid purchase has a fee. */
    private static function feeSplit(array $local): string
    {
        return $local['fee_cents'] > 0
            ? ' (credits '.Money::format($local['credit_cents']).' + platform fees '.Money::format($local['fee_cents']).')'
            : '';
    }

    /** Made by this environment: tagged for it, or untagged (before tagging) but already known to this database. */
    private function ourPayment(array $pi): bool
    {
        return match (StripeEnvironment::of($pi['metadata'] ?? null)) {
            StripeEnvironment::SAME => true,
            StripeEnvironment::OTHER => false,
            default => CreditPurchase::where('stripe_payment_intent_id', $pi['id'])
                ->orWhere('payment_token', $pi['metadata']['lg_purchase_token'])->exists(),
        };
    }

    private function ourTransfer(array $tr): bool
    {
        return match (StripeEnvironment::of($tr['metadata'] ?? null)) {
            StripeEnvironment::SAME => true,
            StripeEnvironment::OTHER => false,
            default => MerchantPayout::stripe()->where(fn ($q) => $q->where('stripe_transfer_id', $tr['id'])
                ->orWhere('idempotency_key', $tr['metadata']['lg_payout_key']))->exists(),
        };
    }

    private function ourSweep(array $tr): bool
    {
        return match (StripeEnvironment::of($tr['metadata'] ?? null)) {
            StripeEnvironment::SAME => true,
            StripeEnvironment::OTHER => false,
            default => OperatingSweep::where('stripe_transfer_id', $tr['id'])->orWhere('idempotency_key', $tr['metadata']['lg_sweep_key'])->exists(),
        };
    }

    /** Made by this environment: tagged for it, or untagged but already known to this database. */
    private function ourRefund(array $refund): bool
    {
        return match (StripeEnvironment::of($refund['metadata'] ?? null)) {
            StripeEnvironment::SAME => true,
            StripeEnvironment::OTHER => false,
            default => CorrectionAction::where('stripe_id', $refund['id'])->orWhere('idempotency_key', $refund['metadata']['lg_correction_key'])->exists(),
        };
    }

    /** The "From another environment, not counted" note: totals, then one line per object. */
    private function otherEnvironments($intents, $transfers, $refunds): array
    {
        $lines = [];

        foreach ($intents as $pi) {
            $amount = Money::format($pi['amount_received'] ?? $pi['amount']);
            $lines[] = StripeEnvironment::of($pi['metadata'] ?? null) === StripeEnvironment::OTHER
                ? 'A '.$amount.' payment ('.$pi['id'].') made by another environment ('.StripeEnvironment::label($pi['metadata']).').'
                : 'A '.$amount.' payment ('.$pi['id'].') with no environment tag (made before tagging) and no record here. Most likely another environment\'s; if it was made from this one, check before refunding.';
        }

        foreach ($transfers as $tr) {
            $amount = Money::format($tr['amount'] - ($tr['amount_reversed'] ?? 0));
            $to = ' to '.($tr['destination'] ?? 'a connected account');
            $lines[] = StripeEnvironment::of($tr['metadata'] ?? null) === StripeEnvironment::OTHER
                ? 'A '.$amount.' transfer ('.$tr['id'].')'.$to.' made by another environment ('.StripeEnvironment::label($tr['metadata']).').'
                : 'A '.$amount.' transfer ('.$tr['id'].')'.$to.' with no environment tag (made before tagging) and no record here.';
        }

        foreach ($refunds as $refund) {
            $lines[] = 'A '.Money::format($refund['amount']).' refund ('.$refund['id'].') made by another environment ('.StripeEnvironment::label($refund['metadata']).').';
        }

        return [
            'refunds' => $refunds->count(),
            'refund_cents' => (int) $refunds->sum('amount'),
            'payments' => $intents->count(),
            'payment_cents' => (int) $intents->sum(fn ($pi) => $pi['amount_received'] ?? $pi['amount']),
            'transfers' => $transfers->count(),
            'transfer_cents' => (int) $transfers->sum(fn ($tr) => $tr['amount'] - ($tr['amount_reversed'] ?? 0)),
            'lines' => $lines,
        ];
    }

    private static function usd(array $amounts): int
    {
        return (int) collect($amounts)->where('currency', 'usd')->sum('amount');
    }
}
