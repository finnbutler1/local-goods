# 0051. Money changed in the Stripe Dashboard

**Status:** Accepted (Finn, 2026-12-23), not implemented yet. The tests that prove each gap are written and fail; the Stripe trial is done.

When built, this replaces "refunds of the BID program fee are never recorded" in
[0044](0044-bid-program-fee-charged-no-pilot-year.md) and "a reversed sweep is only flagged" in
[0034](0034-two-separate-stripe-balances.md). It follows the send-once rules in
[0048](0048-unclear-stripe-answers.md). Stripe test mode and synthetic data only.

## Context

Someone with access to the Stripe Dashboard can refund a payment or reverse a transfer without the
app, and a cardholder can dispute a payment. The app only knew about changes it made itself.
`StripeDashboardChangesTest` (and one test in `BidProgramFeeChargeTest`) shows what happens:

- **Refunds of a credit purchase and disputes are ignored.** The credits stay. The solvency check
  and reconciliation both still pass.
- **A partial transfer reversal is recorded as the whole transfer.** Reconciliation's total notices;
  solvency doesn't.
- **An app refund followed by a Dashboard reversal of the rest owes the merchant too much,** by the
  refunded part. Neither check notices.
- **A reversal or refund that arrives before the thing it changes is lost.**
- **An app refund that succeeds and later fails** leaves its correction "completed", so it can't be
  retried or closed and the credits stay held. If the refund was split over two payments and the
  other part was still waiting, it can be retried, and the history check then counts it twice.
- **BID program fee refunds and sweep reversals** never reach the ledger.
- **Reconciliation** doesn't look at disputes or platform payouts, drops refunds and reversals without
  our key, and reads at most 300 of each kind without saying so.
- **Nothing checks daily.** Solvency runs on deploys, after some Stripe events, and on weekdays only
  while the demo activity generator is on.

## What Stripe actually does (trial of 2026-12-23)

`scripts/stripe-trial-dashboard-changes.php` asked Stripe's test mode. Its scrubbed payloads are in
`tests/Fixtures/stripe/dashboard/`, and `StripeDashboardTrialTest` holds these facts:

- **A pending refund has already taken the money.** Its movement exists before it succeeds.
- **A refund can succeed and fail later** (126 seconds here). The money comes back as a second
  movement with its own id. Stripe then refused another refund to the same card.
- **Disputes and inquiries carry none of our metadata,** only the payment they are about.
- **A dispute takes the amount when it opens,** with the $15 fee on the same movement but listed apart.
  Winning returns the amount, not the fee. Losing takes nothing more. An inquiry moves nothing.
- **Stripe refuses a refund while a dispute is open or lost.** After a win, or during an inquiry, it
  allows one; refunding the inquiry closed it.
- **Each transfer reversal has its own movement,** and the event lists them all.

## Decision

**An event is a prompt to look.** Before the database transaction, the current refund, dispute or
transfer is read from Stripe. If it can't be read, nothing is saved and Stripe is told to send the
event again. Each movement is booked once, by its own Stripe id, so repeated, late or out-of-order
events change nothing. A change whose purchase or transfer isn't recorded yet waits for it.

**Refund, or dispute opened:** the credits come off the employer's unspent balance, never below zero;
credits first, then any fee on that purchase. **Refund failed, or dispute won:** the money came back.
It clears any shortfall first, then repays Local Goods if it covered some, then returns as credits.
**Dispute lost:** nothing more is taken. **Inquiry:** flagged only, since no money moves.

**A pending refund** is booked at once. **A dispute** is matched through its payment, and only the disputed
amount is booked.

**An app refund that fails after succeeding** puts its correction back to failed with the credits still
held, so a platform admin can retry it, or close it and return the credits. Stripe may refuse the retry,
so closing must always work. The history check counts what each refund really moved, never its ledger
line twice. An app refund skips payments with an open or lost dispute.

**Transfer reversal:** the merchant is owed exactly what was reversed, one entry per reversal. It is
never re-sent automatically. A reversed sweep goes back to the fees not yet swept.

**When the credits are already spent,** the part that can't be taken is a recorded shortfall.
Merchants keep what they earned and employees keep their credits. The solvency check fails by that
amount until a platform admin settles it, with a reason: collect it from the employer's unspent
credits later, or cover it from Stripe-earned fees not yet swept. There is no way to dismiss it.
While it is open, that employer can't give out new credits or have a refund approved.

**Reconciliation** compares every refund, dispute, reversal and platform payout both ways, and says
"not fully checked" when it couldn't read everything. **A daily job** runs the full solvency history
and reconciliation, whatever the demo switch says. It reports and never writes to the ledger.

**Stripe's dispute fee** is shown, not booked, like its card fees.

## Consequences

- One migration that only adds tables and columns; its design is reviewed before it is written.
- Five `charge.dispute.*` events must be added to the "Your account" webhook after the deploy.
- The daily job uses the cron line the deploy hook already installs (ADR 0032) and assumes one instance.
- Old Dashboard changes on live are reported first. Nothing is corrected without Finn's decision.
- Dispute evidence is still sent in Stripe, not the app. Bank debits stay off.
