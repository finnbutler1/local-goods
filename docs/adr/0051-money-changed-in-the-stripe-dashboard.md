# 0051. Money changed in the Stripe Dashboard

**Status:** Accepted (Finn, 2026-12-23). Built and deployed (`ea86c3c`, 2026-12-25). The run against Stripe's test mode passed on 2026-12-24.

This replaces "refunds of the BID program fee are never recorded" in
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

**Paying a merchant who is owed again** is a person's decision: see "Pay again, as built".

## Refunds and shortfalls, as built

`CardPaymentChanges` handles `refund.created`, `.updated` and `.failed` for credit purchases and the BID program fee:

- **The app's own refunds come first, unchanged.** Anything with `lg_correction_key`, or that one of our actions made, never
  reaches the new path.
- **All of the payment's refunds are read before the transaction,** so one event also books one that was missed. If Stripe can't
  be read, the webhook answers 503 and nothing is saved.
- **Then the employer and the purchase are locked before any other read.** When a fee may be involved, no sweep can run at the
  same time.
- **What Stripe moved is on `stripe_movements`; what could be taken is on the ledger:** `stripe_credits_taken` (employer) and
  `stripe_fees_taken` (platform), and `stripe_credits_returned` and `stripe_fees_returned` when it comes back. The difference
  is the open shortfall, always worked out (`OpenShortfalls`), never stored. There is always at least one line, even of 0, so
  the replayed history knows when the money moved.
- **A fee can be taken only while it is unswept.** A BID program fee has no employer, so its shortfall pauses nobody and can
  only be covered.
- **A refund before its payment** is saved as waiting and booked in the same transaction as the payment.
- **A refund of a payment that was never credited** (a cancelled purchase) is ignored: there is nothing to take back.
- **What doesn't add up is flagged, not booked** (succeeded with no Stripe movement, not in dollars, more than was paid, failed
  with no money returned). The full solvency check fails until it does.

**Settling** (`ShortfallSettlements`): platform admin only, with a reason and the amount they reviewed. `shortfall_collected`
comes off the employer's unspent credits, `shortfall_covered` off Stripe-earned unswept fees; all or part, once per form. If the
money comes back later, `shortfall_cover_repaid` returns what Local Goods covered.

**The pause.** `CreditLedger::allocate` and `allocateMany`, and approving or re-sending a refund to that employer, refuse while
its shortfall is open. Buying credits, employees spending, merchant refunds and closing a request still work.

**Solvency.** Money in hand is less everything Stripe took. The check fails while a shortfall is open. Once settled, that past
window is listed as settled instead of failing forever, but only if it was exactly the recorded shortfall and nothing else was
wrong at any moment of it; the page then says money was short once, never "at every moment".

**Old refunds.** `stripe:check-refunds` puts every Dashboard refund next to the ledger and words what booking each missed one
would do. Read-only, no option to fix anything.

## Disputes, as built

`CardPaymentChanges` handles the five `charge.dispute.*` events the same way: the dispute is read from Stripe first, and each
of its movements is booked once.

- **Whose it is:** a dispute carries none of our metadata, so its payment decides. One before its payment waits for it.
- **Opened:** Stripe takes the disputed amount at once, so it is booked like a refund. **Lost:** nothing more. **Won:** the
  money clears an open shortfall, then repays what Local Goods covered, then returns as credits and fees.
- **An inquiry** is saved as flagged with no ledger line. It fails no check and pauses nobody. If it becomes a dispute, the money
  is booked then.
- **The $15 dispute fee** is saved on the movement (`fee_cents`) and shown on Where the Money Is to staff. No ledger line, balance or
  check uses it. Winning doesn't return it.
- **A refund and a dispute of the same payment** can make Stripe take more than was paid. The employer never gives back more
  than it paid (`CardPaymentChanges::stillTakeable`: credits and fees taken or collected, plus refunds the app made or holds
  credits for). The rest is an open shortfall that can only be covered.
- **App refunds leave out a payment with an open or lost dispute,** since Stripe refuses them. After a win they are allowed.
- **What doesn't add up is flagged, not booked:** no movement on a real dispute, not in dollars, more than was paid, or more
  returned than taken.

## Employers that also have simulated credits, as built

Seeded purchases, and any bought while Stripe was off, have no money behind them. `StripeCredits::leftCents` is how many of an
employer's credits were bought through Stripe and are still unused: bought, less spent through a Stripe payout, refunded, taken
or collected. Four things never go past it:

- **Taking credits** for a Dashboard refund or a dispute. The rest is an open shortfall, even if simulated credits are left.
- **Collect.** Simulated credits can't settle it: Cover, or wait until the employer buys more through Stripe.
- **A payout.** A sale beyond it is cleared as usual, but its payout is simulated: no Stripe transfer. Otherwise a later sale
  would be paid from Local Goods' own fees, with the solvency check still passing.
- **An app refund to a card.** The rest goes back to simulated purchases.

An employer with only Stripe credits always has at least its unspent balance plus what its employees hold, so the limit never
applies; one with only simulated credits never reaches it. `credits:check-mixed` lists employers with both. Read-only.

## Blocked payments, as built

Before this, missing, incomplete or live Stripe keys fell back to simulated payments, so on a real server credits would have been
free. Now there are three states (`StripeMode`):

- **Stripe test mode:** all three settings are there and are test keys.
- **Simulated:** no keys at all, and only on a computer, in tests or in a sandbox. If the environment is unknown, or the two places
  Laravel keeps it disagree, it isn't one of those.
- **Blocked:** everything else. The ledger refuses to sell credits or sweep, so no page can get around it, and the deploy check
  refuses to deploy, naming the setting and never its value. Outside a computer, tests and sandboxes the ledger never writes
  simulated credits, whatever the keys; only the demo seed does.

Sign-in, giving credits, spending and every page still work while blocked. A sale is matched to unused Stripe money if there is
any; if not, its payout is `unfunded`: owed, never simulated and never sent. When the employer next buys through Stripe, waiting
sales are matched oldest first (a sale too big for what is left waits without holding up a smaller one), then sent like any other:
fraud gate, solvency check, one Stripe key per sale. Reconciliation's Retry does the same. Matching has its own transaction after
the payment's, because the webhook reads before it locks. `unfunded` is a new status rather than `owed`, so older code can't send
such a row after a rollback; it needs no migration. A refund of a waiting sale waits too. A purchase whose card form was opened
can't be cancelled while blocked, since Stripe can't be asked to close it.

With test keys on, a sale beyond an employer's Stripe credits is still simulated, as before: the seeded demo depends on it.

## Pay again, as built

A payout reversed in the Dashboard is owed again and never re-sent by itself. `PayAgain` lets a platform admin pay it, with a
reason, for exactly what the ledger says is still owed on that payout. The new payment is a payout row of its own, with no sale and
no purchase claimed: the money that came back pays for it. The decision is a `payout_repayments` row. It can't pay twice:

- the reversed payout is locked before anything is read, so two admins queue and the second sees the first's decision;
- only what came back and isn't already being paid again can be paid, and only if it is still the amount the admin reviewed;
- the database allows one open decision per payout and one per form, even without the lock;
- the new payout has its own Stripe key, so the reversed transfer is never taken for it, and Stripe is asked before any retry.

The fraud gate is asked about the original sale, and the solvency check runs, before it is sent. If Stripe's balance is too low, or
the merchant's account is closed or restricted, or the merchant is no longer live, the money stays owed; one already decided is
retried as the same payment by Retry owed transfers and by the merchant's next payout. If the second payment is reversed too, that
payout is owed again and can be paid again the same way. A sale paid again still can't be refunded in the app
(`REVERSED_IN_DASHBOARD`), as for any reversed payout. The button is on Stripe Changes.

## App refunds that fail late, as built

Stripe has the money back, so an amount-0 `employer_refund_returned` line says
so and the correction is "failed" again with its credits still held: a platform admin retries it, or closes it and the credits
go back. If the employer has asked for another refund since, both can be open. If the correction was already closed, the credits
go straight back. Stripe can deliver old news late, so once a refund has failed, any later news of it is checked with Stripe
first. The history check counts each time the money went out or came back, never the same refund twice.

One from before ADR 0051 is not reopened by itself. `stripe:check-app-refunds` finds it, and any refund whose result never
arrived. Read-only, no option to fix anything.

## Reconciliation, as built

`StripeReconciliation` also reads Stripe's disputes and its payouts from the platform balance. It names, by Stripe id:

- a refund or dispute of our payments whose amount in the ledger isn't what Stripe has taken and not returned;
- a reversal of our transfers or sweeps that the ledger doesn't have;
- one the ledger has and Stripe doesn't show;
- every payout from the platform balance to a bank. The app never makes one, and the ledger can't record it.

It judges a refund or dispute by the same code that books it. `complete` is true only when Stripe answered every question and no
list was cut short (2,000 payments, 2,000 transfers, 300 of anything else). Otherwise the page says "Not fully checked" and why,
and nothing on it says "Matches". The demo activity generator counts that as not matching.

## The daily check, as built

`money:daily-check` runs at 10:00 UTC (5 or 6 AM in DC) from the scheduler, whatever the demo switch says. An hourly
`--if-needed` line does something only if that day's check was missed, crashed or couldn't read Stripe. It saves a solvency result
and the reconciliation result, and never writes to the ledger or Stripe. An open shortfall is a problem even when the two agree.

Admin Home shows Pass, Problem or Not fully checked, and warns when no check has finished for 24 hours. The deploy hook runs
`money:daily-check --expect`, which notes once, on the first deploy, that checks are expected, so the 24 hours start then.
It can't stop a deploy.

## Stripe Changes, as built

One page, `/stripe-changes`, lists what is still missing, what a merchant is owed again, and what Stripe has that the ledger doesn't.

- **Collect** and **Cover** settle a shortfall, **Pay again** sends one new transfer, and **Record from Stripe** books what already
  happened. Each is for one exact amount that is never typed, asks "are you sure?", and is refused if the amount changed since.
  All but Record need a reason.
- **Record from Stripe** (`RecordFromStripe`) runs the webhook's own booking code, so it writes the same lines, and Stripe's
  movement id stops it from booking twice, also if the webhook comes later. The movement says which admin recorded it.
- **Who can press:** the `settle-stripe-changes` gate, on every route: a platform admin, never a judge, a shared demo login or
  anyone in a sandbox. The services check the role again.
- **Who sees:** the platform admin sees everything. A BID admin sees its own district and a judge the demo district, with the
  buttons greyed out and nothing that shows how much Local Goods has earned. Judges see only a count of what isn't recorded yet.

The employer's page says in plain words what happened to a refunded or disputed purchase (`PurchaseStory`), and why giving is paused.

## Tables

`stripe_changes` has one row per refund, dispute or reversal (`stripe_id` unique). `stripe_movements` has
one per time Stripe moved money (`balance_transaction_id` required and unique). `stripe_shortfall_settlements`
holds each Collect or Cover decision (`request_key` unique). A ledger line can point at a movement or a
settlement, with at most one line of each type for each. All of it is saved in one transaction, so a
repeat leaves nothing behind. `payout_repayments` has one row per Pay again; the database works out `open_payout_id` itself.

**Deletes.** The database refuses to delete a purchase, payout, sweep, fee payment, change, movement or
settlement that one of these rows or a ledger line points at. If a login is removed, only the "who" on its
rows becomes empty. If a solvency result is removed, the daily check stays without its link. No purge
touches these tables, and a membership of someone who recorded or settled is kept 7 years.
`StripeChangesDeletionTest` runs every deletion path the app has.

**The daily check** (`money_checks`) has one row per day in DC. One that errors, or says "running" for 30
minutes, counts as not finished and can start again the same day. Only the newest attempt can save a
result. Admin Home warns when none has finished in 24 hours. It runs at a fixed UTC time, so the clock
change in November doesn't cause a false warning.

## The run against Stripe's test mode (2026-12-24)

The committed code ran against Stripe's real test mode with its own SQLite database, `APP_KEY` and `lg_env=scratch`: 22 payments of
$2 to $8, transfers, sweeps, refunds, and four disputes, one of them only a bank question. Collect, Cover, Pay again and Record
from Stripe were pressed in a real browser. All 14 planned cases passed. Every booked movement was compared with
Stripe's own amount 11 times during the run (failed and pending refunds and disputes together, once they had finished), and all
82 messages sent again, also backwards under new event ids, changed nothing.

Two of the run's own expectations were wrong, not the app: credits only handed out still count as unused Stripe credits until they
are spent through a Stripe payout, and a sale paid with simulated credits has no payout row.

**Why the live site ignored it.** Local Goods puts `lg_env` and `lg_instance` on what it creates, and both must match; send-once
keys hold the instance too, and purchases use a random token, never a record number. The deployed code (`1f6586d`), given twins of
its own objects with the same record numbers, and then all 215 messages Stripe made
about the run, cleanup included, changed no row but `stripe_events`. `account.updated` was tried with a twin only. A refund made in the Dashboard has no
label: the live code finds no record with its Stripe id, so it only notes the message in `stripe_events`.

Not tried: a payout from the platform balance to a bank, and one race on MySQL against real Stripe (both have automated tests).

## Consequences

- Two migrations that only add tables and columns (`2026_12_23_000001_add_stripe_changes`, `2026_12_24_000001_create_payout_repayments`), in one deploy with one snapshot.
- Rolling back means redeploying the older code, short-term, never `migrate:rollback`: `docs/runbooks/rollback-stripe-changes.md`.
- Five `charge.dispute.*` events must be added to the "Your account" webhook after the deploy.
- The daily job uses the cron line the deploy hook already installs (ADR 0032) and assumes one instance.
- Old Dashboard changes on live are reported first. Nothing is corrected without Finn's decision.
- Dispute evidence is still sent in Stripe, not the app. Bank debits stay off.
