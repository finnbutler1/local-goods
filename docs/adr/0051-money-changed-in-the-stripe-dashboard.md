# 0051. Money changed in the Stripe Dashboard

**Status:** Accepted (Finn, 2026-12-23), being built. Tables and transfer reversals are done, not deployed. Refunds, disputes,
reconciliation by name and the daily job are not built yet; their gap tests still fail.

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
events change nothing. A refund or dispute whose purchase isn't recorded yet waits for it. A reversal doesn't need to: it
proves its transfer was made, so the transfer is recorded first.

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

## Transfer reversals, as built

`TransferReversals` handles `transfer.reversed` for payouts and sweeps:

- **Our own refunds come first, unchanged.** An event that holds only reversals the app made never asks Stripe anything and
  never touches the new tables.
- **For anything else, Stripe is read before the transaction.** If that fails, the webhook answers 503 and nothing is saved.
- **Then the payout or sweep is locked before any other read,** so two events at once can't both book a reversal.
- **One `payout_reversed` line per reversal,** for its own amount. A sweep's is `operating_sweep_reversed` (new), and that
  money can be swept again.
- **The payout stays "sent" while part of it is with the merchant,** with `reversed_at` set. It becomes "reversed" when nothing
  is. Either way it is never re-sent, never paid as simulated, and refuses refunds and "I wasn't paid" requests.
- **What doesn't add up is flagged, not booked** (no Stripe movement id, not in dollars, more than was sent, or on top of a
  whole-transfer line the old code wrote). The full solvency check fails until a person has looked.

**Behavior that changed besides the amounts.** If Stripe ever made a second reversal for one app refund, or a second transfer
for one payout and that was reversed first, the old code also marked the real payout as owed again. Now neither reaches the
ledger, as ADR 0048 intended; reconciliation names a second refund reversal.

**Old mistakes.** `stripe:check-reversals` puts every transfer and sweep next to Stripe and words the correcting line for each
difference. It is read-only and has no option to fix anything: Finn approves any correction, and it is a new line.

## Tables

`stripe_changes` has one row per refund, dispute or reversal (`stripe_id` unique). `stripe_movements` has
one per time Stripe moved money (`balance_transaction_id` required and unique). `stripe_shortfall_settlements`
holds each Collect or Cover decision (`request_key` unique). A ledger line can point at a movement or a
settlement, with at most one line of each type for each. All of it is saved in one transaction, so a
repeat leaves nothing behind.

**Deletes.** The database refuses to delete a purchase, payout, sweep, fee payment, change, movement or
settlement that one of these rows or a ledger line points at. If a login is removed, only the "who" on its
rows becomes empty. If a solvency result is removed, the daily check stays without its link. No purge
touches these tables, and a membership of someone who recorded or settled is kept 7 years.
`StripeChangesDeletionTest` runs every deletion path the app has.

**The daily check** (`money_checks`) has one row per day in DC. One that errors, or says "running" for 30
minutes, counts as not finished and can start again the same day. Only the newest attempt can save a
result. Admin Home warns when none has finished in 24 hours. It runs at a fixed UTC time, so the clock
change in November doesn't cause a false warning.

## Consequences

- One migration that only adds tables and columns (`2026_12_23_000001_add_stripe_changes`).
- Rolling back means redeploying the older code, short-term, never `migrate:rollback`: `docs/runbooks/rollback-stripe-changes.md`.
- Five `charge.dispute.*` events must be added to the "Your account" webhook after the deploy.
- The daily job uses the cron line the deploy hook already installs (ADR 0032) and assumes one instance.
- Old Dashboard changes on live are reported first. Nothing is corrected without Finn's decision.
- Dispute evidence is still sent in Stripe, not the app. Bank debits stay off.
