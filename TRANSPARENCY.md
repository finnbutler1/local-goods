# Transparency

This page explains how Local Goods uses AI inside the product and how AI
(Claude Code) was used to build it. It describes what the code does today.
Anything not built yet is marked **planned**.

## AI inside the product

Local Goods has two named AI functions:

| Function | Status | What it does |
|---|---|---|
| **Redemption Fraud Detection** | Live | Scores every redemption for abuse, such as credit-to-cash collusion. |
| **Merchant Eligibility Matching** | Built, as a triage tool | Suggests whether a real business in the BID counts as independent under the program's rule, with reasoning and a confidence score. It never approves a business; a BID admin decides. See [Which merchants are eligible](#which-merchants-are-eligible). |

The sections up to "Checking the person's labels" cover Redemption Fraud Detection.

### What goes to Claude: anonymous signals only

When an employee redeems credits, the app calculates a small set of signals in
PHP ([`SignalCalculator`](app/Services/Fraud/SignalCalculator.php)) and sends
only those signals to Claude. **No names go to the AI. That includes the
employee, the employer and the merchant.** Claude sees:

- the amount and the balance before the redemption
- whether the amount is a round number, or uses nearly the whole balance
- how many times this employee visited this merchant in the last 7 and 30 days
- how many redemptions the employee has made before, and their median amount
- the merchant's category (cafe, restaurant, retail, salon, fitness) and the
  typical ticket range for that category
- the local hour, and whether it falls outside business hours

The full instructions Claude receives are in
[`resources/prompts/redemption-fraud-detection.md`](resources/prompts/redemption-fraud-detection.md).

### Product menus: display only

Employees can pick items from a demo merchant's menu when they redeem
([ADR 0023](docs/adr/0023-product-menus-are-display-only.md)). **Products
don't affect fraud detection yet.** The redemption is scored on its total
amount and the signals above, exactly as before menus; what was bought is
stored afterwards and only shown to people (the employee, the merchant,
the BID admin in Fraud review, the employer by initials). Fraud review
says so next to the items. A test checks that the AI's input is identical
with and without items. Using products to catch abuse would be a new
signal, so a new prompt version and a fresh unseen holdout. Only the
fictional demo merchants have menus; real DC businesses never do.

Since sales tax display ([ADR 0027](docs/adr/0027-dc-sales-tax-shown-at-redemption.md)),
the total of a menu order includes DC tax on its items, and that total is
what the AI scores. Tax itself is never sent to it (see "Sales tax at
checkout" below).

### Paying in person: what the AI does and doesn't see

Employees can also pay at the counter with a one-time pay code that the
merchant types in and confirms
([ADR 0026](docs/adr/0026-pay-in-person-with-pay-codes.md)). **The AI sees
exactly the same as for ordering to go.** Confirming makes an ordinary
redemption: the same anonymous signals, the same prompt, the same hold or
clear, the same gate on Stripe transfers. Whether it was to go or in
person is stored for people to see and is never sent to Redemption Fraud
Detection; a test checks the AI's input is identical either way. The pay
code itself never reaches the AI, the logs or a URL.

How the codes are kept safe: 6 characters with nothing that reads two
ways (no 0/O, 1/I/L), 10 minutes, one use, one employee, one merchant and
one amount. Stored only as a keyed hash plus an encrypted copy, never in
plain text. A shop that types someone else's code gets the same "Code not
valid." as for a made-up one, and 5 wrong tries a minute make it wait.
Nothing moves until the merchant presses Confirm payment, and the balance
is checked again then.

If the AI holds an in-person payment, both screens say so in neutral words
and no money moves. If the customer then pays another way, the shop
presses **Cancel this payment** on its dashboard: the credits go back to
the employee through the same path as a "no purchase happened" denial, no
transfer ever happens, and it can't be approved later. Only that
payment's own merchant (or a BID or platform admin) may record a cancel;
the employee can't, and their screen tells them the shop can. It is
recorded as a cancel, not as a fraud decision, and like every review
decision it is never used as an eval label or in adjudication.

### Sales tax at checkout

When an employee pays from a merchant's menu, the wallet shows the DC sales
tax before they pay, for example "Latte $5.75, DC meals tax 10% $0.58,
total $6.33" ([ADR 0027](docs/adr/0027-dc-sales-tax-shown-at-redemption.md)).
No AI is involved.

**How it's calculated.** Each menu product has a tax category, which its
merchant can change: prepared food and drinks, general merchandise and
taxable services, or not taxed. Tax is worked out per category, on that
category's subtotal, rounded half up to the cent, in whole cents only, at
the rate in effect at that moment. A typed-in amount (alone, or as an
"Other amount" next to menu items) is the shop's own total with any tax
already in it, so nothing is added. The rate used is saved on each
redemption, so a later rate change never rewrites a receipt. Redemptions
from before tax display say "Tax not itemized (before tax display)".

**The rates and where they come from.** Checked on 2026-10-24 against DC's
Office of Tax and Revenue (OTR) and the DC Code, and kept in
`config/tax.php` with the date each took effect:

| Category | Rate | From |
|---|---|---|
| Prepared food and drinks ("DC meals tax") | 10% | in effect on 2025-10-01 |
| General merchandise and taxable services | 6% | 2025-10-01 |
| General merchandise and taxable services | 7% | 2027-10-01 |
| Not taxed (for example groceries, most personal services) | 0% | 2025-10-01 |

- [OTR Sales and Use Tax FAQs](https://otr.cfo.dc.gov/page/sales-and-use-tax-faqs):
  food and drink prepared for immediate consumption at 10%, the general
  rate at 6%, and "The general sales tax rate remains 6% through
  September 30, 2027."
- [OTR notice of October 1, 2025 tax changes](https://otr.cfo.dc.gov/release/notice-oct-1-2025-tax-changes):
  its banner says the increase to 7% is postponed to that date. The older
  body text of the same notice still says 7% from October 1, 2026; we
  follow the newer banner and FAQ, and will check again before
  October 2027.
- [OTR taxable and non-taxable services](https://otr.cfo.dc.gov/page/taxable-and-non-taxable-services):
  health-club services are taxed at the general rate, so the demo cycle
  studio's classes are taxed.
- [DC Code § 47-2001](https://code.dccouncil.gov/us/dc/council/code/sections/47-2001):
  groceries (SNAP "eligible foods") and personal service transactions are
  not retail sales, so salons start as not taxed. No OTR page says this
  about salons directly.

Not modelled: DC's soft drink rate and the rental vehicle, off-premises
alcohol, lodging and parking rates; no demo menu needs them. Two demo
items are judgment calls: the deli's fountain drink is taxed as part of a
prepared meal, and the cycle studio's bottled water is not taxed as a
grocery item.

**Where the money goes.** The total (subtotal plus tax) is what the
employee's credits pay, what the ledger records, what the merchant is owed
and what a Stripe test-mode transfer sends, exactly as for any amount. The
ledger rules, reconciliation and the gate on transfers didn't change.

**The AI.** Redemption Fraud Detection sees the amount charged, which for a
menu order now includes tax. It never sees tax, subtotal or category: a
test checks that a taxed menu order and a typed-in amount of the same
total give the AI identical input. One side effect, documented rather than
changed (the prompt is frozen): the "compared with this employee's usual
amount" signal now compares new taxed totals with older amounts, a
difference of at most the 10% rate.

**What this is and isn't.** It is a display for receipts and records, at
DC's published rates. It is not tax advice. The merchant files and remits
DC sales tax, never Local Goods, and the merchant dashboard says so next
to "Tax collected" (cleared menu orders, this month and last, plus a CSV).
Each product's category comes with "Confirm this with your accountant."
The employer dashboard carries one line with no numbers: "Credits that
work like cash are generally taxable wages for employees. Confirm the
treatment with your tax adviser."

### What Claude decides

Claude replies in a fixed JSON format with three things:

- a **risk score** from 0 to 100
- a **decision**: `clear` or `hold`
- a **plain-English explanation** that an HR manager can read

The app saves all three, along with the signals and the model that scored it.
The BID admin view (after [logging in](https://uselocalgoods.com/login))
shows them for every redemption, so the AI's reasoning is never hidden.

### The score-70 override

The app does not simply accept Claude's decision. If Claude says `clear` but
gives a risk score of **70 or higher**, the app holds the redemption anyway
([`config/fraud.php`](config/fraud.php), `hold_if_score_at_least`). This
means a high-risk score can never be approved because of an inconsistent reply.

### Failing closed

When the AI call fails, Local Goods holds the redemption instead of approving
it. Any of these counts as a failure:

- an API error or timeout
- a missing API key or a refusal
- malformed JSON
- a score out of range or an empty explanation

In each case the app records a hold with score 100, marks it `scored_by =
fallback`, and shows the explanation: *"Automatic hold: the AI check could not
be completed, so a person will review this redemption."* No money moves
until a person approves it (see below). See
[`RedemptionFraudDetector`](app/Services/Fraud/RedemptionFraudDetector.php)
and [ADR 0003](docs/adr/0003-fail-closed-fraud-detection.md).

### Human review of holds, and the gate on money

A held redemption is never thrown away and never approved automatically.
**No money moves for it until a person decides**
([ADR 0016](docs/adr/0016-fraud-detection-gates-stripe-transfers.md)):

- A held redemption is *under review*. The employee's credits stay
  reserved. The BID admin view shows the AI's score, decision, explanation
  and the anonymous signals it was given.
- A BID admin or the platform admin presses **Approve** or **Deny** and
  must write a short reason. Deny also asks why, which decides where the
  credit goes: *suspected abuse* sends it back to the employer (so a
  suspected colluder can't simply try again), *no purchase happened* gives
  it back to the employee. Every decision records who, when, the reason
  and what the AI originally said, and a redemption can only be decided
  once. Judges can see all of this but can't decide.
- **One gate for all money.** A transfer to a merchant happens only for a
  redemption the AI cleared itself or a person approved after a hold
  (`TransferGate`). Held, denied, unreviewed: no transfer. If the AI call
  failed, the redemption was held, so only a person can release it. In
  Stripe test mode an approved, Stripe-funded redemption sends exactly one
  test-mode transfer; otherwise payouts are simulated. Every money page
  says which. Nothing sent to Stripe names an employee. See
  [docs/STRIPE.md](docs/STRIPE.md).
- **Demo merchants' Stripe accounts say who set them up.** Stripe won't
  let a platform accept its terms for an Express account. So the
  fictional demo merchants with no login get test accounts that Local
  Goods filled in with Stripe's test values, and each reads "Demo account
  set up by Local Goods in test mode". Real merchants always onboard
  themselves through Stripe's Express pages, and real DC businesses never
  get a Stripe account (ADR 0022).
- **A dollar limit the AI can't override (ADR 0053).** A payment over $50, or
  over $75 for one employee in 24 hours, waits for a person even if the AI
  cleared it. Code checks this after the AI answers, and the AI is never told.
  The review page shows the limit apart from the AI's own answer, and the
  AI gets no credit for what only the limit stopped.
- Each redemption shows its path, e.g. *AI held (risk 88) → approved by
  BID admin S.T. → transferred tr_…*, on the review page. The
  merchant's dashboard shows the same steps without the AI's score: *Held by
  the automatic check → approved by …*. People are shown by initials only.
- **Reviewer decisions are not eval labels.** They are kept in their own
  table and never feed the fraud eval, holdout_3, adjudication or the
  `/eval` numbers. A person deciding a live case knows things the AI
  didn't (the merchant, the receipt), so counting their decisions as
  labels would change the score without the AI getting any better.
- **What the demo can and can't show.** BID and platform admins have a "Run
  a collusion example" button: one synthetic credit-to-cash redemption at
  Farragut Grind, checked by the real AI, with the real answer shown, even
  if the AI clears it. The two collusion patterns planted in the seed look
  ordinary one redemption at a time; one of them (three people at one
  salon within minutes) isn't visible in the signals the AI gets at all.
  The tests prove that a hold moves no money, not that the AI catches
  those patterns. Catching them needs a check across redemptions, which
  would mean new signals, a new prompt version and a fresh holdout.

### Refunds and corrections: how money mistakes get fixed

Mistakes happen: a wrong amount at a café, a transfer that never reached a
merchant, credits an employer no longer needs. Local Goods fixes them the
way a payments company would
([ADR 0028](docs/adr/0028-refunds-and-corrections.md)). No AI is involved.

**Who asks.** An employee ("Request a correction" on a cleared
redemption), a merchant ("Customer was charged wrongly" on a received
redemption, "I wasn't paid" on a Stripe payout) or the employer's HR
("Refund unspent credits"). They pick what went wrong and may add a note.
Only their own items; at most one open request per item (the database
enforces it); a few a minute. Asking moves no money.

**Who decides.** The Local Goods platform admin, never automatically and
always with a written reason, which the person who asked sees on the item.
The BID admin and judges can look but not decide. A request that can't go
through is rejected with that reason; a Stripe step that failed shows
Stripe's error in plain English and is retried safely or closed.

**What actually happens to the money.**

- *Refund of a redemption:* the credits go back to the employee. If the
  merchant was paid through Stripe, Local Goods reverses exactly that part
  of the merchant's Stripe transfer. If it was simulated (all seeded
  history), it is deducted from what the merchant is still owed; any part
  it was already paid out is pulled back, simulated, so a merchant is
  never left below zero ([ADR 0033](docs/adr/0033-customer-funds-and-the-solvency-rule.md)). Menu items are
  refunded with the tax that was charged on them, from the receipt's own
  snapshot, and never more tax than was charged. A refund waits until the
  merchant's Stripe transfer has gone out; a transfer reversed by hand in
  the Stripe dashboard is sorted out by hand.
- *Merchant adjustment:* a Stripe transfer the merchant is owed but never
  got is sent through the same path as every transfer (and the same gate),
  for exactly the amount the ledger shows.
- *Refund of unspent credits:* only credits not yet given to employees.
  They are held at once, so they can't be handed out meanwhile, and go back
  to the card as Stripe refunds on the original payments, newest payment
  first, never more than is left of each payment and never the platform
  fee. Simulated purchases are returned as simulated.

**The rules underneath.** Whole cents only. The ledger is append-only:
every fix is a new line linked to the original redemption or purchase and
to the request. The approval locks the item and re-checks every earlier
refund on it, so two approvals at the same moment can never refund more
than was paid. Every Stripe call has its own idempotency key, so a retry
can't act twice. The ledger lines for a Stripe refund are written when
Stripe's signed webhook confirms it, and the reconciliation page matches
every reversal and refund against Stripe. A refunded taxed order lowers
the merchant's "Tax collected" in the month the refund completed.

**Not the AI.** Corrections are never sent to Redemption Fraud Detection
and never change a fraud decision. A refund puts credits back in the
employee's balance, which the AI already sees, exactly like an allowance.

**Spending figures are net of refunds.** The BID impact, participation,
employer and landing pages take a completed refund off the dollars spent in
the week and month it completed, and say "net of refunds" where one did.
A refund still processing at Stripe isn't taken off yet; visits and people
counts don't change (the visit happened).

**Known limits.** A payout someone reversed
in the Stripe dashboard is owed to the merchant again, but sending it again is
handled by hand. A card payment refunded in the Stripe dashboard, or disputed, comes off the
employer's unspent credits, never an employee's; what was already given out is
a shortfall that pauses that employer's new credits and refunds until a
platform admin settles it with a reason
([ADR 0051](docs/adr/0051-money-changed-in-the-stripe-dashboard.md)). The demo
has one completed partial refund and one rejected request, both synthetic.

### The Local Goods fee on merchant sales

Local Goods has a way to earn money built in, but it is set to charge
nothing ([ADR 0029](docs/adr/0029-merchant-fee-ready-but-at-zero.md)). It
stays that way until we have talked with merchants about it.

- **What it is.** A fee on each cleared sale: a percent of the sale (tax
  included) plus an optional fixed amount, both capped, never more than
  the sale. It is kept out of the merchant's Stripe transfer. Employees
  and employers never pay it.
- **Who can change it.** Only the Local Goods platform admin, in two steps
  (review, then confirm), always with a reason. Every change is kept with
  who made it and when. The BID admin can see it.
- **What a change does.** It applies to new redemptions only: each one
  keeps the fee it was made with, so nothing already made is ever repriced.
- **Refunds.** The employee always gets the whole refund back. The fee is
  given back in the same proportion, worked out so that rounding never
  returns more fee than was charged.
- **Merchants see it.** The merchant dashboard says the current fee in
  plain words, and every cleared sale, payout and the CSV show Sale, Local
  Goods fee and You receive.
- **The AI never sees it.** Redemption Fraud Detection gets the same
  anonymous signals with or without a fee (`FraudInputMerchantFeeTest`),
  and the fee never changes whether a transfer is allowed.
- **No figures in public.** Public pages, judge views and the README show
  no fee or revenue figures (`PublicClaimsTest`).

### Where the money is: customer funds and the solvency rule

Employers pay for credits before anyone spends them, so most of the money
Local Goods holds is a promise, not ours
([ADR 0033](docs/adr/0033-customer-funds-and-the-solvency-rule.md)).

- **Two kinds of money, never mixed.**
  - *Customer funds held:* employer credits not yet given out, employee
    balances, money owed to merchants, and anything held waiting for a
    person.
  - *Operating funds:* only what Local Goods has earned. Today that is the
    employer platform fee and the BID program fee, both charged in Stripe
    test mode, and a few cents from a three-minute test of the merchant fee
    setting.

  Every line in the ledger belongs to one or the other, and a test checks
  every line of the demo's history. **Unspent credits are customer funds
  held for the program, never Local Goods' money:** they are never counted
  as income, spent or invested. Credits an employer hasn't given out yet
  stay on its balance and can be refunded if the employer asks and a Local
  Goods admin approves it; credits given to an
  employee stay in their wallet. Credits have no expiry date today.
  The rule for real money isn't decided.
- **The rule.** The money paid in, less what has been paid out to merchants
  and refunded to employers, must always cover every open promise.
  - Each account counts on its own, so one below zero never hides another.
  - Separately, Stripe test-mode money out may never exceed Stripe money
    in, so simulated money never pays for a Stripe transfer.
- **Checked over the whole history.** `php artisan ledger:check-solvency`
  replays every ledger entry in order and checks the rule after each one,
  so a moment that went wrong in the past can't be hidden by a later
  correction. It runs after every deploy, on every tick of the demo
  activity generator (a failure stops that day) and when the platform
  admin presses Run the check now.
- **Enforced.** After every money operation Local Goods decides (giving out
  credits, a redemption, a review decision, a refund, a payout) and before
  every Stripe transfer, the position is checked. Anything that would leave
  less money than has been promised is refused and nothing changes. Money
  Stripe has already moved is recorded, then checked and flagged.
- **Two separate Stripe balances (ADR 0034).** Employer money is held in
  the customer funds account (Local Goods' Stripe test-mode platform
  balance), which may only pay merchants and refund employers. Local Goods'
  own money is held in a separate Stripe test-mode account, Local Goods
  Operating. The only way money gets there is a recorded sweep of money
  Local Goods has earned: the platform admin decides it with a reason, it
  is never edited, and the solvency check refuses one that would leave
  customer funds short. Reconciliation checks both balances against
  Stripe. Apart from the two fees charged in Stripe test mode, the only money
  Local Goods has earned came from one sale during a three-minute test of
  the merchant fee setting on live; we
  recorded it as earned rather than build a new money path to give it
  back, and Where the money is says exactly that.
- **Still not a bank trust account.** That is a real separation of
  balances, but the customer funds account is not a bank FBO ("for benefit
  of") or trust account, both accounts are controlled by Local Goods
  through Stripe, and in test mode Stripe takes its own card fees from the
  customer funds balance. The seeded history is simulated. A real
  deployment would hold customer funds at a bank or a regulated payments
  partner, and money-transmission rules may apply. What exactly is required
  needs legal advice, which we have not had.
- **What it doesn't cover.**
  - That customer money is held the way a real deployment would need (see
    above).
  - Stripe's own balance (that is reconciliation).
  - Stripe's card fees, which in test mode Stripe takes from the customer
    funds balance.
  - Money still in flight between Stripe and its webhook.
  - Simulated money is not real money.
- **Found by it.** Two existing paths broke the rule, and both were fixed
  before it was enforced:
  - a refund on a simulated sale that had already been paid out left the
    merchant below zero;
  - on some seed dates, the planted collusion ring in the demo data
    overdrew its members' credits.
- **See it.** [Where the money is](https://uselocalgoods.com/where-the-money-is),
  for signed-in reviewers. Judges see customer funds and the check, never
  an operating funds figure.

### When two things happen at the same moment: the lock order

Redemptions, giving out credits, buying credits and refunds can all reach for
the same database rows at once. On MySQL, two of them can each hold a row the
other needs. That is a deadlock: MySQL cancels one, and that person's action
fails with nothing half-written. To make this less likely, every money
operation now takes its locks in one order: **employer, employee, the
employer's paid Stripe purchases, then everything else.** A redemption refund
never touches the employer or purchases, so it locks the employee, redemption,
payout and merchant. Fraud checks by the AI and calls to Stripe stay outside
these locks.

We tested this with real concurrent PHP processes against a local MySQL 8.4.13,
one 60-second run of each mix before the change and one after, reading MySQL's
own deadlock counter. There were no deadlocks in these runs after the change:

| What ran at once | Deadlocks before | Deadlocks after | Purchases over-claimed before | After |
|---|---|---|---|---|
| Demo activity tick and redemptions | 0 | 0 | 0 | 0 |
| Buying credits and redemptions | 14 | 0 | 1 | 0 |
| Tick, redemptions, giving out credits, buying and paying | 365 | 0 | 0 | 0 |

The over-claim is a separate bug fixed by the same change: two redemptions
counted the same Stripe-paid money.

This is evidence from these runs, not a promise that a deadlock can't happen.
The limits:

- **Not production.** One laptop, a fake Stripe and a fake AI, so no network
  delays and no real webhook timing. Each mix ran once, under artificial load.
- **The tick did little.** It was driven directly, skipping its reconciliation
  and solvency checks, and made only 1 to 4 redemptions a run. Its purchases
  were covered by a separate process buying credits far faster than a real
  tick would.
- **Not every path ran.** Pay codes, employer refunds, merchant adjustments and
  sweeps weren't in the mix. Where they take these locks, the order was checked
  by reading the code.
- **The scripts were throwaway** and aren't in this repository, so these exact
  runs can't be repeated from it. `MysqlStripeFundingSnapshotTest` stays, and
  checks the over-claim and the order on most of these paths; it doesn't count
  deadlocks.
- **It has a cost.** Cleared redemptions at one employer now run one at a time.
  Shopper actions fell 9 to 15% in these runs, and purchases in the buying run
  fell from 2,870 to 1,030 a minute, a rate far above real use.

Details: [ADR 0028](docs/adr/0028-refunds-and-corrections.md#one-lock-order-and-the-deadlock-runs-2026-11-04).

### How we measure it

We test Redemption Fraud Detection against a person's judgment, not our own
expectations:

1. We wrote 90 synthetic redemptions
   ([`data/fraud_eval_cases.csv`](data/fraud_eval_cases.csv)): clearly normal,
   clearly suspicious, and some genuine close calls.
2. **A person labeled every case** *normal* or *suspicious*, with a short
   reason, **before the AI saw any of them**. The labels were committed to Git
   first, so the history shows they came before the results.
3. **The newest 50 cases (`holdout_3`) are locked.**
   [`data/fraud_eval_lock.json`](data/fraud_eval_lock.json) holds a SHA-256 of
   every row (facts, label and note) and the commit the labels were made in
   (`5f594c1`). It was committed before the AI saw those cases.
   `php artisan fraud:eval` refuses to run if any locked row changes, and a
   test fails in CI if one does.
4. `php artisan fraud:eval` sends each case through the **real production
   check**: the same prompt file, the same model, and the same signal rules
   ([`SignalCalculator::fromFacts`](app/Services/Fraud/SignalCalculator.php)).
   A `hold` counts as suspicious and a `clear` counts as normal.
5. The cases come in groups. We may change the prompt to fix mistakes on the
   20 **dev** cases, but **never** because of a holdout case. `holdout_2` (10)
   and `holdout_3` (50) were labeled after the last prompt change and never
   seen while changing it.
6. We report two numbers, not just agreement. **Catch rate:** of the cases the
   person labeled suspicious, how many the AI held. **Hold precision:** of the
   cases the AI held, how many the person labeled suspicious. Each comes with a
   95% Wilson confidence interval and always says how many suspicious cases it
   was measured on.
7. Every miss and false alarm is grouped by **pattern tags** worked out from
   the case's facts only, never from the label or the AI's answer: round
   amount, 3x or more the usual amount, 90%+ of the balance, a merchant not
   visited in 30 days, outside business hours, 5+ visits in 7 days, above the
   category's typical range, and the merchant category.
8. We publish the real numbers, low or not, with every disagreement shown next
   to the person's reason. Every run is kept with its date, model and prompt
   version (a fingerprint of the prompt file).

**Headline: caught 17 of 26 suspicious cases; 17 of 19 holds were
suspicious.** Measured on the 50 locked `holdout_3` cases (26 labeled
suspicious) with the current prompt `8d5e1e70`. 95% confidence intervals:
catch rate 46–81%, hold precision 69–97%. Overall agreement 78% (39 of 50).

**The weak spot is misses, not false alarms.** The AI cleared 9 of the 26
suspicious cases, mostly ones with a single strong signal (a big jump over the
employee's usual spend, or nearly the whole balance) at normal hours and
inside the category's typical range. 4 of the 9 were at the salon, whose wide
$25–$90 typical range made amounts 2 to 3.5 times the employee's usual look
normal. A cleared redemption goes through without a person looking at it, so
a miss is the costlier mistake. The 2 false alarms are frequent visitors
spending a round amount well above their usual, which the prompt treats as
possible credit-to-cash collusion. A held redemption waits for a person, so a
false alarm costs a delay, not a wrong payout. The full per-pattern table, with
the AI's reasoning for each, is in the
[results](docs/evals/fraud-eval-results.md).

The prompt was frozen for this measurement and will not be changed because of
these results without a fresh set of unseen cases to measure the change.

Every run is kept (model `claude-opus-5-5`). Each cell is agreement, then how
many of the suspicious cases the AI caught:

| Run | Prompt | Dev | Holdout | Holdout 2 | Holdout 3 | Note |
|---|---|---|---|---|---|---|
| 1 | `e5bcf207` (original) | 85% (17/20), caught 6 of 7 | 80% (8/10), caught 3 of 4 | n/a | n/a | First run. Its holdout cases were unseen at the time. |
| 2 | `8d5e1e70` (change 1) | 90% (18/20), caught 7 of 7 | 90% (9/10), caught 4 of 4 | n/a | n/a | Holdout not fully independent (see below). |
| 3 | `8d5e1e70` (change 1) | 90% (18/20), caught 7 of 7 | 90% (9/10), caught 4 of 4 | 80% (8/10), caught 4 of 4 | n/a | The earlier headline. Holdout 2 had only 4 suspicious cases. |
| 4 | `8d5e1e70` (change 1) | 90% (18/20), caught 7 of 7 | 90% (9/10), caught 4 of 4 | 80% (8/10), caught 4 of 4 | **78% (39/50), caught 17 of 26** | **Headline.** 50 locked cases, 26 suspicious. |

Run 3's "0 suspicious cases missed" was measured on only 4 suspicious cases.
On 26 suspicious cases, the same prompt missed 9, which is why the headline
moved to `holdout_3`.

Change 1 added one rule to the prompt: using all or nearly all of the balance
at a merchant not visited in the last 30 days is enough to hold on its own. It
was written to fix one dev case (FE-18). **But the holdout results from run 1
had already been seen when it was made**, and holdout case FE-23 is a similar
pattern. So the 90% holdout score in runs 2 to 4 is not a fully independent
test. That is why the `holdout_2` and `holdout_3` cases were added.

Full results: [`docs/evals/fraud-eval-results.md`](docs/evals/fraud-eval-results.md),
also shown on the public `/eval` page. Limits: 50 cases is still a small
sample (the confidence intervals above are wide), the cases are synthetic, and
one person's labels are one opinion. Agreement shows how closely the AI matches
that person, not whether either of them is right about real fraud.

### Residential buildings: not tested

**Never tested on residential payments. Our accuracy figures come from
employee-style cases.** Residential buildings (ADR 0062) exist only in "Try it
yourself", with fictional people. The AI gets the same facts for a resident's
payment as for an employee's. It is never told that a building is involved,
which one, or what a gift was for, and its frozen prompt still speaks of an
"employee perk program".

One effect we expect but haven't measured: a large move-in gift spent all at
once can look like draining a balance, so it may wait for a person more often.
Before a real building joins, the AI needs new cases of this kind, labeled by a
person before it sees them.

### Checking the person's labels: blind adjudication (retired)

A blind human review of the disagreement cases was offered to BID staff,
judges and personal contacts but received no votes before it was retired, so
the evaluation results stand on the hand labels. One person's labels are one
opinion: agreement shows how closely the AI matches that person, not whether
either of them is right.

Reviewers would have rated the disputed cases seeing only each redemption's
facts, with agreed cases mixed in as hidden controls. Voting is closed and old
voting links show a "Voting has closed" page. The stored cases are kept, and
the platform admin can read them on a read-only page. It never changed a label
or a headline number
([ADR 0011](docs/adr/0011-blind-adjudication-of-eval-disagreements.md),
[ADR 0019](docs/adr/0019-personal-contacts-vote-separately.md),
[ADR 0020](docs/adr/0020-adjudication-in-balanced-batches-of-10.md),
[ADR 0041](docs/adr/0041-blind-adjudication-retired.md)).

### Which merchants are eligible

**The AI is a triage tool: it screens out obvious chains and franchises, routes anything it can't verify to a person, and never approves a merchant on its own.**

Merchant Eligibility Matching suggests whether a real business inside the
Golden Triangle BID is independent under the program's rule. **A person at the
BID makes every decision.** An AI "eligible" is shown to the BID admin as "AI
recommends eligible — confirm before approving", and nothing is approved until
they press Approve. This is enforced in code: a decision can only be saved by
a BID or platform admin (`MerchantReviewDecision`), and a test checks that the
review queue is the only code that writes one and that an eval run writes
none. Today employees can still only redeem at the demo's
fictional merchants: approving a real candidate records a decision and nothing
else ([ADR 0013](docs/adr/0013-merchant-eligibility-matching.md)).

**Real candidates from public data.** `data/merchant_candidates.csv` lists
219 real, consumer-facing businesses inside the BID, built by
`php artisan eligibility:build-candidates` from DC Open Data (the BID boundary
from DC GIS, and active Basic Business Licenses). A business is kept only if
DC's spatial query, the license's own BID field and our own point-in-polygon
check all place it inside the boundary
(`data/sources/merchant_candidates_report.md` has the counts). Each license's
business activity (for example "Restaurant" or "Barber Shop") is in
`data/sources/merchant_candidate_activity.csv`. Owner and agent names are
never requested, and a license whose only name is a person's is left out
(see "Merchant data: public business information only" below).
**None of these businesses has joined Local Goods**, none appears in the
demo's synthetic transactions, and every page that shows one labels it
"Candidate — not a Local Goods participant."

**What goes to Claude: four public facts.** The business's name, address,
category and license business activity, plus the independence rule word for
word ([prompt](resources/prompts/merchant-eligibility.md)). Nothing else. Finn's
labels, notes and sources are in a different file that the check never reads,
and tests check that none of them reaches the AI or the prompt.

**The AI has no web access.** It judges from what it already knows about the
business from its training. That knowledge may be out of date, and it knows
little or nothing about many small local businesses. The prompt tells it to
answer *undetermined* instead of guessing when it doesn't recognize a
business, and never to call a business independent just because it hasn't
heard of other locations. Wherever its reasoning is shown, a fixed notice says
it did not search the web and may not know about recent sales, closures or
new owners.

**What Claude returns.** `eligible` (yes or no), a `classification`
(independent, local chain, franchise, national chain, outside control or
undetermined), a `confidence` from 0 to 1, a few sentences of `reasoning`, and
`needs_human_review`. The app rejects an answer whose `eligible` contradicts
its classification, whose confidence is out of range, or whose reasoning is
blank. *Undetermined*, or a confidence below 0.7, is always flagged for a
person, whatever the AI said.

**It fails closed.** If the API call fails, the model declines, or the answer
is invalid, the business is marked *undetermined* and not eligible, with
confidence 0, and flagged for a person. It is never a guess.

**A person decides.** The BID admin's review queue lists every assessed
candidate with the AI's classification, confidence and reasoning, flagged ones
first. They choose Approve, Reject or Needs research, with an optional note.
Each decision is a new row in an append-only log with who, when and which AI
answer they saw. A change of mind is a new row; nothing is edited or deleted.
Finn's labels are not shown in the queue, so they can't steer the decision.
Judges see the queue read-only.

**How we measure it.** Finn labeled 60 of the candidates by hand in
`data/merchant_labels.csv` (independent, not independent, or undetermined, with
the reason and a public source), split 40 dev and 20 holdout. The labels were
locked in `data/merchant_labels_lock.json` (a SHA-256 per row and labeling
commit `37cc902`) before the AI saw any of them, and CI fails if a labeled row
changes. `php artisan merchant:eval` refuses to run if the labels don't match
the lock, and:

- **Dev and holdout are scored and reported separately, never pooled.** The
  prompt may be changed using dev cases only. The holdout is scored **once
  per prompt version**: a second holdout run with the same prompt is refused,
  and the results list every prompt version that has seen the holdout.
- **The labels are imbalanced** (14 independent, 46 not), so always answering
  "not eligible" already scores well. Next to eligible yes/no agreement, each
  split shows that baseline, **how many of Finn's independent businesses the
  AI found**, and **how many of the AI's "eligible" calls were right**, each as
  X of Y with a 95% Wilson interval.
- Also per split: a confusion matrix, matches by the reason Finn gave
  (franchise, local chain, national chain, outside control), how often the AI
  said undetermined on a business Finn could decide, and every disagreement
  with Finn's note and the AI's reasoning. No business is labeled undetermined,
  so "when Finn said undetermined, did the AI too, or did it guess?" can't be
  measured yet, and the results say so.
- Answers are cached by model, prompt and input, so re-running costs nothing.
  `--dry-run` reports the number of API calls first.

**Results.** The prompt went through one change, made from dev cases only:
answer *independent* only when sure of both local ownership and five or fewer
locations. It was then frozen as `458e8c2d` (CI fails if it changes), and the
holdout was run once with it.

| | Dev (40) | Holdout (20, run once) |
|---|---|---|
| Eligible yes/no agreement | 28 of 40 (70%) | 17 of 20 (85%) |
| Baseline: always "not eligible" | 29 of 40 (72.5%) | 17 of 20 (85%) |
| Independent businesses the AI found | 2 of 11 (18%, 95% CI 5–48%) | 0 of 3 (0%, 0–56%) |
| AI "eligible" calls that were right | 2 of 5 (40%, 12–77%) | none made |
| Chains and franchises correctly called not eligible | 22 of 29 (76%, 58–88%) | 15 of 17 (88%, 66–97%) |
| Chains and franchises wrongly called eligible | 3 of 29 (10%, 4–26%) | 0 of 17 (0%, 0–18%) |
| All cases routed to a person | 32 of 40 (80%) | 14 of 20 (70%) |

Read honestly: **agreement is no better than always saying "not eligible"**,
because the AI rarely confirms that a business is independent. Without web
access it recognized only 2 of 11 independent businesses on dev, and 0 of 3 on
the holdout; most came back *undetermined* and went to a person. What it does
well is screen out chains and franchises: on the holdout it called none of
them eligible. On dev it called 3 small local chains eligible, which is why
an "eligible" is only ever a recommendation for a person to confirm. Many
disagreements are only about the category (for example "franchise" vs
"national chain" for a company-operated store), where both answers mean "not
eligible". Finn notes that some of the fail_reason labels may be inaccurate
(for example, company-operated locations labeled franchise). The labels stay
locked and unchanged.

**Future work: web search.** A vetted web search tool would let the AI check
ownership and location counts instead of relying on memory. That needs a new
prompt version and a fresh set of unseen labeled businesses to measure it.

Full results: [`docs/evals/merchant-eval-results.md`](docs/evals/merchant-eval-results.md)
and `/eval/merchants`.

**Real names stay off public pages.** These are real businesses that never
joined Local Goods. The public `/eval/merchants` page shows totals only, with
no names, notes, sources or per-business tables. The same goes for the shared
"Public judge access" account, whose link is in the README. Named reviewers
and admins see the businesses, each labeled as a candidate. The committed
files in the repo (`data/merchant_candidates.csv`, `data/merchant_labels.csv`,
`data/merchant_assessments.json` and the results under `docs/evals/`) do name
them, because the repo holds the public source data the eval is built from.

### Merchant data: public business information only

The contest rule (Professor Yoest): "public business information only, with
no owner names or personal details." The merchant candidates are real
businesses from public DC records, and nothing about real people is kept.
For each candidate we keep its trade name, premises address, our category,
the license's business activity, a map point and a link to the public DC
record. Nothing else.

**What we never keep.** Owner, registrant or agent names, email addresses or
phone numbers. The build reads each license's legal entity name for one
purpose only, to leave out sole traders whose only name is a person's (16 were
left out), and never writes it to a file. The link to the DC record asks DC
for the trade name, address, business activity and status only.

**Removed on 2026-10-21, after an audit:**

- **Real people named by the AI.** Merchant Eligibility Matching judges from
  its own memory, and in a few answers it named four real people (among
  them a restaurateur and two chefs), and described one café's founders as
  military veterans. (Until 2026-11-06 this page said three people; an
  audit of the history found four different names.) Those words are
  replaced with "[name removed]" (or "local founders") in
  `data/merchant_assessments.json` and every eval output under `docs/evals/`.
  Each edited answer carries a "redacted" note, shown next to the reasoning.
  The classification and confidence are the AI's original answer: no metric
  changed and nothing was re-run. `MerchantOutputPrivacyTest` fails if a
  committed merchant output names an individual again. The prompt is frozen
  and unchanged; telling the AI not to name people would be a new prompt
  version with a fresh holdout.
- **Five candidates whose names are a person's** (a surname as the company
  name, a personal first name, a person's initials). None was labeled or
  assessed. The candidate list went from 224 to 219, and a rebuild skips them
  (`eligibility.excluded_candidates` holds only a hash, not the names).
- **The legal entity name in the DC record link** (for a sole trader that is a
  person's name, shown by DC's site) and **license numbers in the points
  file**.

**Kept on purpose.**

- **Shop names that include a first or family name** ("Henry's Salon",
  family-named jewelers and pharmacies) are the businesses' own public trade
  names, on their signs. Several of the 60 labeled businesses have one. They
  stay exactly as they are: they are business information, the AI was
  measured on these exact names, and changing a labeled row would break the
  label lock and the eval.
- **Finn's own tracking IDs in 8 evidence links.** Eight links in the locked
  label file (`data/merchant_labels.csv`) contain Finn's own Google ad-click
  and search tracking IDs (`gclid`, `gbraid`, `gad_*`, `utm_*`, `srsltid`),
  picked up while researching. They are Finn's data, no one else's. They are
  left in place to keep the label lock intact, and are stripped wherever the
  links are shown: on `/eval/merchants`, in the eval reports and in every eval
  output (`EvidenceUrl::withoutTracking`).

**The names are gone from the public git history too.** On 2026-11-07 the
history was rewritten once to replace the four people's names, the five
person-named candidates and the veterans detail with "[name removed]" in
every earlier commit ([ADR 0039](docs/adr/0039-history-rewrite.md),
[runbook](docs/history-rewrite-runbook.md)). Only commits from 2026-10-14 on
changed; the fraud eval lock's commit `5f594c1` is untouched, and the merchant
label lock was re-locked at the new labeling commit with every row unchanged.
The current code is byte-for-byte the same (same tree hash). Earlier commits
still have the license numbers and the old link format, which are public
records, not personal details. Old commit links can stay reachable on GitHub
until GitHub Support purges them, and anyone who cloned before keeps the old
history.

### How does the test recognize a named individual?

`MerchantOutputPrivacyTest` is how we check that the AI's merchant answers
don't name real people. It is a set of patterns, not a list of names and not
an AI. It reads the committed merchant outputs (`data/merchant_assessments.json`
and everything under `docs/evals/` for the merchant eval, nine files) and
fails the build if any of these appear:

- a role word (owner, founder, co-founder, chef, restaurateur, CEO,
  president, husband, wife and a few more) followed by a capitalized name;
- "founded", "started", "opened", "owned", "run", "created" or "led" "by"
  followed by two or more capitalized words, unless the phrase contains a
  company word such as Group, Inc, LLC, Capital or Holdings;
- a description of someone as a military veteran.

It does not remove anything. The names found in October 2026 were replaced
by hand with "[name removed]" on 2026-10-21, each with a "redacted" note; the
test only catches a new one.

**What it can miss.** It only looks inside the phrases above, so it can
miss:

- a name with no trigger phrase ("the flagship of Pat Example") or after
  another verb ("operated by", "backed by", "co-owned by");
- a single first name ("founded by Pat"), a lowercase name, a nickname or a
  misspelling that isn't inside a trigger phrase;
- names that start with a non-English capital letter or are written in
  another alphabet, and names with particles ("de la Cruz"), which end the
  match early;
- a name that contains a company word ("Pat Example Group"), because those
  are treated as companies;
- names that are also ordinary words (Rose, Grace, Hunter), which look like
  any other capitalized word;
- personal details other than veteran status (age, family, nationality,
  religion, health);
- files it does not scan: the hand-labeled `merchant_labels.csv`, the
  candidate list and the older runs under `docs/evals/runs/`.

**What a person checks by hand.** Whoever runs `merchant:eval` (Finn) reads
the new answers before committing them and redacts anything the test flags
or misses. BID admins read every candidate in the review queue. There is no
written checklist beyond that. The names removed on 2026-10-21 were also
removed from the git history on 2026-11-07 (ADR 0039).

Going the other way, a very short name can match inside ordinary text. The
page check for candidate business names once failed on "Ala", which turned
up inside a random security token on the page. That check now counts a name
only when it stands alone as a whole word (no letter or digit next to it on
either side), with no minimum length, so a short name that is really shown
is still caught.

This test lowers the chance that a name slips through. It doesn't prove none
has.

### How reviewers get in

Judges and other reviewers never create an account or choose a password. Finn
makes each one a personal **magic link**; opening it signs them into a
read-only view of the app. The README also has one **public judge link** to a
shared, generic reviewer account.

- **What a link can do:** look at every screen and leave feedback. It can't
  change data, approve or reject a redemption, or open the admin pages that list
  reviewers' names and emails. It can only ever sign in to a reviewer account.
- **How long it lasts:** until judging closes (November 30, 2026, 11:59 PM
  Eastern), unless Finn switches it off or replaces it sooner. Either way, any
  open session ends on its next click.
- **What we keep:** a fingerprint (hash) of each link, never the link itself,
  plus when each reviewer first and last visited and the feedback they send. The
  link's secret part never reaches our server logs.
- **Attribution:** feedback from a personal link carries that reviewer's name.
  Feedback from the public link is anonymous, labeled "Public judge access",
  and limited to a few notes a minute so one visitor can't flood the inbox.

### Districts, addresses and applications

How the district rules work, what the address checker and the Apply to
join form keep, and where the AI fits
([ADR 0031](docs/adr/0031-districts-partnerships-merchant-joining.md)).

- **The boundary.** The Golden Triangle BID boundary is the polygon DC
  publishes (DC GIS, Business Improvement Districts; edited by DC on
  2026-02-17, downloaded 2026-10-14). It is stored in our database and
  never fetched while the site runs. A merchant is approved only if its
  location is inside it, and the employer's credits can be spent only at
  merchants approved and live in the district.
- **Address lookups.** Addresses are looked up in DC's Master Address
  Repository, through the address points layer DC GIS publishes. Only the
  address text is sent: no cookies, nothing about who you are. The map is
  drawn from our own copy of the boundary, with no map service or tracker.
- **The public address checker keeps no typed address.** It stores only a
  fingerprint (SHA-256) of the address and the answer: found or not, the
  matched address and its coordinates. Those are deleted after 30 days.
  The checker uses the same lookup and the same inside/outside check as
  approval.
- **Apply to join.** The form says, before any field, that Local Goods is
  a student prototype in Stripe test mode and that applying enrolls no
  business in a real program; applicants must tick "I understand this is
  a prototype". We store what they type: trading name, legal name, DC
  business license number, address, category, the applicant's name, role,
  email and phone, their answers about independence, and the statement
  they sign ([ADR 0058](docs/adr/0058-a-stricter-merchant-application.md)).
  - The trading name, address and category go to Claude for an eligibility
    suggestion. Nothing else they type does, and neither does DC's license
    data.
  - The address and the license number are looked up in DC's public
    records. The names on DC's license record are compared and never saved
    or shown. Nothing else is shared, and nothing is sold.
  - A legal name can be a person's name. Only the shop, its BID and Local
    Goods can see it.
  - Applications that are declined or never finished are deleted 12 months
    after their last step, or on request. A joined shop's application is
    kept with the shop, then for 7 years after it leaves. Every
    application sent in 2026 is deleted on 2027-01-01, as first promised (`applications:purge`, daily from the scheduler;
    sample applications are kept). Reset demo also deletes them.
  - The applicant's private status link is shown once and never emailed;
    we keep only a fingerprint of it, and its secret part never reaches
    our server logs. With email on (ADR 0047 step 10) the applicant is
    emailed only that a decision was made, never the reason or the link.
- **The AI only suggests.** Merchant Eligibility Matching gives a
  classification, a confidence and its reasoning, with the same frozen
  prompt as for candidates. Whatever it says, the application waits for a
  BID admin, who approves (inside the district only) or declines with a
  reason the shop sees. A person at Local Goods then confirms an approved
  shop before it goes live. A failed AI call becomes "undetermined" for a
  person. Suggestions for applications were not measured: the prompt
  expects license facts, and an application has self-reported ones with no
  license activity.
- **Partnerships.** The demo partnership is labelled "Demo partnership —
  not an actual agreement". Only a BID admin or the platform admin changes a
  partnership, and every change is logged with who, when and why. Any revenue share is
  worked out for display only; no money goes to a BID. Judges see it in
  words, without amounts.
- **Reviewers** can see the applications queue with each contact email
  masked, and can't change anything.

### Generated demo activity

Between late October and judging, a scheduled generator makes a little
activity each weekday in Stripe test mode
([ADR 0032](docs/adr/0032-live-demo-activity-in-stripe-test-mode.md)), so
the live demo has weeks of real, dated history instead of a backdated one.

- **Same path as a person.** It buys credits (Stripe's test card, paid by
  the same signed webhook as Checkout), gives allowances, orders to go and
  pays in person at the fictional demo merchants, and about once a week
  files a refund request as the demo merchant. Redemption Fraud Detection
  scores every payment on the usual anonymous signals; nothing tells it the
  payment was generated (`DemoActivityFraudInputTest`).
- **Unusual on purpose, and said so.** About every other day one payment is
  planned to look unusual (a round amount far above a café's usual, at an
  odd hour, most of someone's balance), so the AI has something real to
  question. The AI is not told; the demo activity page shows which ones were
  planned that way and how often the AI actually held them. Payments only the
  dollar limit stopped are counted apart, and at most one a day is made,
  none while three or more payments wait.
- **A person decides.** It never approves, denies or decides a refund. Held
  payments and refund requests wait for a person, and the admin pages show
  how many are waiting and for how long. It stops making new ones while too
  many are waiting.
- **Marked.** Everything it made carries a **Demo activity** marker wherever
  a person-made one would look the same. Decisions people make are not
  marked. Monthly allowances it gives aren't marked on the employer page;
  they are listed on the demo activity page.
- **Limits.** Test mode only, off unless switched on, daily caps on actions
  and amounts, the day stops after repeated failures or two reconciliation
  mismatches in a row, and it ends by itself after judging. It never sends
  email and never touches reviewers, applications, the eval data, locks or
  adjudication (`DemoActivitySafetyTest`).

### Synthetic data

Every person, business and transaction in the demo is fictional. No real
employee, customer or card data is used. The demo has 40 synthetic Meridian
employees and eight weeks of synthetic redemptions at the eight fictional
merchants, including two planted collusion patterns for a future check to find
(described in `database/seeders/DemoHistorySeeder.php`). The real merchant
candidates above are kept out of all of it.

### Impact numbers

The BID impact page and the landing page strip count only cleared
redemptions in the credit ledger, using the same definitions as the employer
dashboard ([ADR 0017](docs/adr/0017-bid-impact-from-the-ledger.md)). Dollars
are net of completed refunds, in the week and month each refund completed
([ADR 0028](docs/adr/0028-refunds-and-corrections.md)). They are demo
numbers, labelled as fictional.

The landing page, the BID impact page and the README say that money spent at
independent local businesses tends to recirculate roughly 3x more in the
local economy than money spent at chains (the local multiplier). That is an
estimate from an outside study, not measured by Local Goods, and it is always
shown with that label and its source: Civic Economics, "Indie Impact Study
Series: National Summary Report" (with the American Booksellers
Association), data from 2011–2012, 134 businesses in 10 U.S. communities,
none in DC. Independents recirculated 52.3% of their revenue locally, chains
15.8%: about 3.3 times as much. Local Goods has not measured it here; real
results would be measured in a pilot. Nothing says Local Goods creates the
effect, and a test fails if the line appears without its label and source
([ADR 0024](docs/adr/0024-mission-framing-and-the-labelled-3x-line.md)).

### Business model projections

The Business model page, the public Impact projection page, the README's
Business model section and
[docs/finance/MODEL.md](docs/finance/MODEL.md) show projections, never
results, and each says "Projection, not results"
([ADR 0030](docs/adr/0030-business-model-projections.md)).

- **Where the numbers come from.** Every figure comes from
  `config/projections.php`. Each assumption has a public source, checked on
  2026-10-28, or is labelled "Assumption: to validate in customer
  discovery". The calculator never reads the live fee settings, the ledger
  or Stripe.
- **Customer money is not revenue.** The credits employers buy are customer
  funds, and so are the payouts owed to merchants. Breakage is never counted
  as revenue. A test checks that revenue doesn't change with how much
  employees spend. The Business model page shows an estimate of credits
  never spent, labelled "Unspent credits (estimate, not counted as
  revenue)"; a test checks it never moves revenue, profit or the break-even
  month (ADR 0043). Depending on state law, unspent balances may belong to
  the employer, the employee or the state (unclaimed property), so Local
  Goods doesn't rely on them. Local Goods charges no dormancy fees.
- **The BID program fee has no free pilot year.** Every district, the
  Golden Triangle included, pays from its program start date (ADR 0044).
  In the product it is charged in Stripe test mode only (no real money), at
  the price of the district's size tier, once per district per program
  year; the Golden Triangle's first program year was paid on 2026-11-14.
- **Who sees which figures.** Logged-out visitors see district numbers only.
  Fee, revenue and profit figures appear only on the signed-in Business
  model page and in the README section, each with the label and a link to
  the assumptions (`PublicClaimsTest`).
- **The reference model.** The model was shaped with a 2013 prepaid-card
  model shared by a mentor, used as a guideline. Its numbers are not used
  unless an assumption says so, and it is not named or included.

### Accessibility

Every page was checked with keyboard only, at phone width and with the axe
accessibility checker, and tests check labels, alt text and error wiring on
every page for every role. It has not been tested with a screen reader or on
a real phone. What was checked, what was fixed and what is still a known limit
is in [docs/accessibility.md](docs/accessibility.md).

### Security

A security pass on October 19, 2026. This lists only what was actually
checked or built, and how.

- **No secrets in the code's history.** Every line ever committed, on every
  branch (207 commits that day), was searched for Stripe, Anthropic and AWS
  keys, Laravel app keys, database addresses, private keys and values
  assigned to our secret settings. Nothing real was found; the only matches
  were obvious test placeholders. No key needed rotating. The check is
  [`scripts/scan-history-for-secrets.sh`](scripts/scan-history-for-secrets.sh):
  it never prints what it finds, and CI runs it on the full history (a
  partial copy fails rather than passing).
- **No names on judges' pages.** A test opens every page, and every "view
  as" page, as the shared public judge account, and checks that no
  employee's full name, real candidate business name, reviewer's name or
  account email appears. The same sweep runs for every other role.
- **Production settings.** Before each deploy or settings change, the
  server checks that debug mode is off, the environment is production, the
  login cookie is HTTPS-only and the CloudFront secret is set; if not, the
  deploy stops and the running site is unchanged. If debug mode were ever on
  anyway, production switches it off.
- **Only CloudFront reaches the server.** Requests that skip CloudFront
  (without its secret header) get "Forbidden", except the server's own
  health check ([ADR 0018](docs/adr/0018-only-cloudfront-reaches-beanstalk.md)).
  Built and tested; it is live from the first deploy after this pass.
- **Rate limits**, each with a test that sends one request too many:

  | What | Limit |
  |---|---|
  | Log in | 5 a minute per email and visitor |
  | Other sign-in forms (password change, confirm, reset) | 10 a minute per person or visitor |
  | Magic link sign-in | 10 a minute per visitor |
  | Feedback | public judge: 3 a minute and 20 a day per visitor; others: 10 a minute |
  | Adjudication votes | 60 a minute per judge |
  | Redeem (one Redemption Fraud Detection call each) | 10 a minute per employee |
  | Run a collusion example (one AI call) | 5 a minute |
  | Reset demo | 5 a minute |

  A test also fails any form whose code can reach Claude without a limit.
  Each limit counts on its own, so a busy button can't lock out another.
- **Tests on the money and AI code's refusals**: the transfer gate, ledger
  guards (wrong payment amounts, double recording, Stripe-owed money paid as
  simulated), a balance spent twice at once, and every kind of malformed AI
  reply. These tests found no bugs in the money or AI code.
- **Dependencies:** `composer audit` reported no known vulnerabilities in
  the PHP packages that day. Since November 6, CI runs `composer audit` on
  every push (since 2026-12-26, every push to `main` and every pull request)
  and fails on any advisory (below).

#### Headers, reporting and package checks (2026-11-10)

- **Browser headers** (`app/Http/Middleware/SecurityHeaders.php`, web group
  only; `/up` and `/stripe/webhook` get none): `X-Content-Type-Options:
  nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`,
  `X-Frame-Options: DENY`, a `Permissions-Policy` turning off camera,
  microphone and location, and `Strict-Transport-Security` (one year,
  includeSubDomains, no preload) on HTTPS requests. The
  `Content-Security-Policy-Report-Only` header allows Stripe's script, frames
  and API and nothing else outside our own domain. **It is not enforced**: it
  can't block anything, and it is not turned on before the contest in case it
  breaks the demo. Test: `SecurityHeadersTest`. (Enforced since ADR 0050's
  addendum: see "Content-Security-Policy enforced" below.)
- **Reporting:** `/.well-known/security.txt` and `SECURITY.md`
  (`SecurityTxtTest` fails when the Expires date passes: renew it by
  2027-11-10).
- **Packages:** `npm audit --omit=dev` found no vulnerabilities on
  2026-11-10; CI now fails on a high-severity one (skipped with a warning if
  npm's audit service doesn't answer in two minutes). Dependabot opens weekly
  PRs; none are merged before the Nov 16 freeze.
- **Plain-English page:** `/security`, each claim tied to a file
  (`SecurityPageTest` checks the files exist).
- **Cookies and sessions, as set:** HTTPS-only (production), HttpOnly,
  SameSite Lax, host-only, 120-minute lifetime. Since 2026-12-20 (ADR 0049)
  the session is an encrypted record in our database and the cookie holds
  only its id, also encrypted: logging out, or changing how an account signs
  in, ends old logins on the server. The record holds no IP address or
  browser string.

**Not done:** no penetration test or outside security review; the JavaScript
packages (npm) were not audited; the history scan only finds
secrets that match its patterns; the server's network rules don't yet block
non-CloudFront traffic (the app refuses it instead); limits are counted on
the one server and start again from zero after each deploy.

#### Symfony security advisories (2026-11-06)

`composer audit` reported 10 advisories, published October 28 to
November 4, in five Symfony 8.1 packages that Laravel is built on. We
checked each one against our own code. Only one touches code we run, and
there a protection we already had covers it in production. **We patched all
10 anyway**, with patch releases inside 8.1 (no other package changed,
still PHP 8.4.1): http-foundation 8.1.7 → 8.1.11, http-kernel 8.1.7 →
8.1.11, mime 8.1.7 → 8.1.10, routing 8.1.6 → 8.1.11, serializer 8.1.8 →
8.1.11. CI now runs `composer audit --locked` and fails the build on any
new advisory.

| Advisory | Package | Does our code use the affected part? |
|---|---|---|
| [CVE-2026-118514](https://symfony.com/cve-2026-118514): HEAD requests get past `methods` on `security.access_control` and firewalls | http-foundation | No. That's Symfony's own security layer, which Laravel doesn't use; our access checks are Laravel middleware and gates. |
| [GHSA-3h27-hjv7-fqjx](https://github.com/symfony/symfony/security/advisories/GHSA-3h27-hjv7-fqjx): path rules enforced in front of PHP can be bypassed through the script name | http-foundation | No. Our web server config has no path rules ([`laravel.conf`](.platform/nginx/conf.d/elasticbeanstalk/laravel.conf) sends everything to Laravel); every check runs inside the app. |
| [GHSA-xg2q-4rrq-657q](https://github.com/symfony/symfony/security/advisories/GHSA-xg2q-4rrq-657q): the `private_ranges` trusted-proxy shortcut trusts some disguised client addresses | http-foundation | No. We trust only the address that connected, and only when CloudFront's secret header matches; we never use `private_ranges`. |
| [GHSA-5mx8-mwrp-5693](https://github.com/symfony/symfony/security/advisories/GHSA-5mx8-mwrp-5693): generated URLs can point to a host the client chose | http-foundation | Yes, Laravel builds URLs with it. But in production every URL and the request itself are pinned to our real address ([ADR 0009](docs/adr/0009-https-through-cloudfront.md)), so a client's Host header is ignored. |
| [GHSA-wg5q-m2ww-f3c9](https://github.com/symfony/symfony/security/advisories/GHSA-wg5q-m2ww-f3c9): inline fragments let forwarded headers set the host, scheme and port | http-kernel | No. Fragments are a Symfony framework feature Laravel doesn't use, and we read only the forwarded IP, not host or scheme. |
| [CVE-2026-45070](https://symfony.com/cve-2026-45070) (medium): email header injection through MIME parameter names | mime | No in practice. It ships with Laravel's mailer, but Local Goods sends no email (there is no mail service; mail goes to the log). |
| [CVE-2026-118516](https://symfony.com/cve-2026-118516): host placeholders in compiled route matchers can match the start of the path | routing | No. We have no host-based routes and don't compile (cache) routes. |
| [CVE-2026-118515](https://symfony.com/cve-2026-118515): the Serializer builds uploaded files from request data | serializer | No. The Serializer is only installed for passkey sign-in (via Fortify), which is switched off; our code never uses it. |
| [GHSA-pxj9-jh84-vhm5](https://github.com/symfony/symfony/security/advisories/GHSA-pxj9-jh84-vhm5): `DataUriNormalizer` can open server files | serializer | No, for the same reason. |
| [GHSA-hqp2-7rr8-hf26](https://github.com/symfony/symfony/security/advisories/GHSA-hqp2-7rr8-hf26): `ObjectNormalizer` dotted keys get past `#[Ignore]` | serializer | No, for the same reason. |

Severity: Symfony rated only the mime advisory (medium); the other nine had
no rating when we checked.

#### Symfony and Guzzle security advisories (2026-12-16)

`composer audit --locked` began failing on 2026-12-16: 35 advisories, all
reported that day, in eight packages (seven Symfony components and Guzzle).
We checked each one against our own code. **None reaches a feature we use**,
except the two forwarded-header ones, which touch code we do run and are
covered by a protection we already had. **We patched all 35 anyway**, with
patch or minor releases inside the lines we were on, still PHP 8.4.1 and with
`composer.json` unchanged: error-handler, http-foundation, http-kernel,
mailer, mime and routing 8.2.0 → 8.2.2; serializer 8.1.13 → 8.1.15;
guzzle 8.6.4 → 8.8.1, plus guzzlehttp/psr7 3.6.1 → 3.7.0, which Guzzle
8.8.1 requires.

| Advisories | Package | Does our code use the affected part? |
|---|---|---|
| [CVE-2026-149622](https://symfony.com/cve-2026-149622), [CVE-2026-149602](https://symfony.com/cve-2026-149602): trusted forwarded headers sent on several lines, or malformed or long, let a client choose its IP | http-foundation | Yes, we read the forwarded IP. But we trust only `X-Forwarded-For`, and only from the address that connected when CloudFront's secret header matches ([`TrustCloudFront`](app/Http/Middleware/TrustCloudFront.php), `BehindCloudFrontTest`). |
| [CVE-2026-149603](https://symfony.com/cve-2026-149603): crafted multipart requests make `FileBag` build uploaded files that point to any server file | http-foundation | No. No page takes a file upload and no code reads an uploaded file. |
| [CVE-2026-149628](https://symfony.com/cve-2026-149628): parameter names PHP reads differently change URIs signed by `UriSigner` | http-foundation | No. We use no signed URLs. |
| [CVE-2026-151726](https://symfony.com/cve-2026-151726), [CVE-2026-150267](https://symfony.com/cve-2026-150267), [CVE-2026-149601](https://symfony.com/cve-2026-149601): `PdoSessionHandler` drops PostgreSQL TLS options, `SodiumMarshaller` stores plaintext, session handlers that don't lock | http-foundation | No. These are Symfony's session handlers; Laravel uses its own, and live runs cookie sessions on MySQL, not PostgreSQL. |
| [CVE-2026-151222](https://symfony.com/cve-2026-151222): query strings read differently poison an `HttpCache` entry | http-foundation | No. We don't use Symfony's `HttpCache`. |
| [CVE-2026-149646](https://symfony.com/cve-2026-149646), [CVE-2026-149617](https://symfony.com/cve-2026-149617), [CVE-2026-149623](https://symfony.com/cve-2026-149623), [CVE-2026-149618](https://symfony.com/cve-2026-149618): `HttpCache` digests, ESI tags, conditional requests and `default_ttl` | http-kernel | No, same reason. |
| [CVE-2026-151743](https://symfony.com/cve-2026-151743), [CVE-2026-150097](https://symfony.com/cve-2026-150097): the `#[Cache]` attribute (`target` option; declared before `#[IsGranted]`) | http-kernel | No. We use neither attribute; our access checks are Laravel middleware, gates and policies. |
| [CVE-2026-149630](https://symfony.com/cve-2026-149630): `{exception}` in messages makes Symfony's `ErrorListener` and `ErrorHandler` log the whole exception once per occurrence | error-handler, http-kernel | No. Errors go through Laravel's own handler and log channel. |
| [CVE-2026-149636](https://symfony.com/cve-2026-149636): malformed payloads exhaust memory while the Serializer collects denormalization errors | http-kernel, serializer | No. We never use the Serializer (see below). |
| [CVE-2026-149620](https://symfony.com/cve-2026-149620), [CVE-2026-149619](https://symfony.com/cve-2026-149619): routes made of `{!_locale}` or only optional variables bypass `access_control` | routing | No. We have no localized routes and no Symfony `access_control` (see the 2026-11-06 table). |
| [CVE-2026-149621](https://symfony.com/cve-2026-149621): `RedirectController` lets the kept query string choose the redirect's host | routing | No. Our redirects are Laravel's `Route::redirect` and `redirect()`, not Symfony's `RedirectController`. |
| [CVE-2026-151725](https://symfony.com/cve-2026-151725), [CVE-2026-149614](https://symfony.com/cve-2026-149614), [CVE-2026-149613](https://symfony.com/cve-2026-149613), [CVE-2026-149611](https://symfony.com/cve-2026-149611), [CVE-2026-149609](https://symfony.com/cve-2026-149609), [CVE-2026-149615](https://symfony.com/cve-2026-149615): union types, uploaded files, `XmlEncoder`, `CsvEncoder` and interface groups | serializer | No. The Serializer is installed only for Fortify's passkey code, which is switched off; our code never calls it. |
| [CVE-2026-151733](https://symfony.com/cve-2026-151733), [CVE-2026-149610](https://symfony.com/cve-2026-149610): S/MIME blind copies shown; bare line feeds in `SmtpTransport` | mailer | No. Local Goods sends no email (`MAIL_MAILER` is `log`), and `DemoMailGuard` refuses demo addresses. |
| [CVE-2026-149608](https://symfony.com/cve-2026-149608), [CVE-2026-149606](https://symfony.com/cve-2026-149606), [CVE-2026-149607](https://symfony.com/cve-2026-149607), [CVE-2026-149604](https://symfony.com/cve-2026-149604), [CVE-2026-149605](https://symfony.com/cve-2026-149605): DKIM signing, header whitespace, angle brackets in addresses, invalid UTF-8, display names | mime | No, same reason: no email is built or sent. |
| [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw): a `Proxy` request header used as the HTTP proxy on CLI application servers | guzzle | No. Guzzle's only users here are the DC address lookups and two data-fetching commands; we set no proxy, and the site runs on PHP-FPM behind nginx, not on a CLI application server such as Octane. |

Severity: we did not record a rating for these; each was judged by whether our
code reaches the affected part, not by its score. After the update
`composer audit --locked` reports no advisories and the full test suite passes.

#### Laravel Fortify security advisories (2026-12-21)

`composer audit --locked` began failing on 2026-12-21 on two advisories in
laravel/fortify, the package behind our sign-in pages. Both touch code we
run. **We patched both**: fortify 1.41.0 → 1.45.0, plus laravel/passkeys
0.2.1 → 0.3.1, which Fortify 1.45 requires (passkeys stay switched off). No
other package changed; still PHP 8.4.1 and `composer.json` unchanged.
Updating alone did not close the second one for us, because we use our own
sign-in limit instead of Fortify's, so we changed that limit too.

| Advisory | Does our code use the affected part? |
|---|---|
| [PKSA-xnd2-hds3-4npr](https://packagist.org/security-advisories/PKSA-xnd2-hds3-4npr) (fixed in 1.44.0): how long a failed sign-in takes could show whether an email has an account | Yes, every password sign-in. Fortify 1.44 makes each failed try take the same minimum time, and that covers our own sign-in check too. |
| [PKSA-z1cq-bhzt-f8td](https://packagist.org/security-advisories/PKSA-z1cq-bhzt-f8td) (fixed in 1.45.0): the sign-in limit counted the email as typed, so an email written another way (characters the database ignores when it compares) still found the account but got a fresh count | Yes. Our own limit counted the typed email and IP address, so the update didn't fix it. It now counts tries per account, whichever way the email is written, and separately per IP address, and both apply: 5 a minute per account, 10 a minute per IP address. An account is held up for a minute at most, so a stranger can't lock someone out for long ([`FortifyServiceProvider`](app/Providers/FortifyServiceProvider.php), `LoginThrottleTest`: other case, spaces, a zero-width character, and characters the MySQL collation ignores, run on MySQL in CI). |

Fortify 1.45 also limits the "confirm your password" form to 6 tries a minute,
on top of our 10. After the update `composer audit --locked` reports no
advisories and the full test suite passes on SQLite and MySQL.

#### Carbon security advisories (2026-12-26)

`composer audit --locked` began failing on 2026-12-26 on two advisories in
nesbot/carbon, the date package Laravel uses. **We patched both**: carbon
3.15.2 → 3.17.0, plus symfony/translation 8.2.0 → 8.2.2, a patch release that
came along with it. No other package changed.

| Advisory | Does our code use the affected part? |
|---|---|
| PKSA-b3p7-s4gx-q5h5 ([GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c), medium): `translateTimeString()` is slow on long dates written in another language | No. We never read dates in another language. |
| PKSA-nd2j-dhbc-377c ([GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8), low): `CarbonInterval::createFromFormat()` is slow on long text | No. Our code never uses it. |

One form does pass typed text of any length to Carbon: the dates of the
employer's payroll report. It goes to the ordinary date reader, not to either
affected function.

#### Content-Security-Policy enforced (ADR 0050 addendum)

The `Content-Security-Policy` header is now **enforced**, no longer report-only. Scripts run only
from our own domain, Stripe (`js.stripe.com`, `*.js.stripe.com`, `checkout.stripe.com`), or an
inline `<script>` carrying that response's nonce, a new random value on every response. So a script
slipped into a page would not run, even if escaping ever failed. Inline event handlers never run;
the three we had (select a copy-a-link box on focus) moved to `resources/js/app.js`.
`frame-ancestors 'none'` now applies too. Inline styles are still allowed; a stricter report-only
copy without them lists what removing them would block. Pages are never cached by CloudFront (its
cache policy is CachingDisabled, confirmed 2026-12-23; live pages say `Cache-Control: no-cache,
private`), so a nonce is never reused.
Switch: `CSP_ENFORCE=false` in Beanstalk sends the same policy report-only, without a redeploy.
Tests: `ContentSecurityPolicyTest` (every page as every role), `SecurityHeadersTest`, and every
browser test fails on a blocked item (`tests/e2e/csp-guard.mjs`).

## Email (ADR 0047 step 10)

Email goes out through Amazon SES only when `MAIL_MAILER` is `ses` in Beanstalk; otherwise nothing
is sent and the copy-a-link pages work as before. All of it goes through one class
(`app/Services/Email/Outbox.php`), only after the database change it reports is saved, never to a
demo, sandbox or judge address (one exception: alerts about the site go to the one address its
owner set on the server, even if a login also uses it, ADR 0055). We keep a 90-day send log with no addresses or text. Emails carry no
tracking, and no link in them contains an email address (`tests/Feature/NoEmailInUrlsTest.php`).
Bounces and spam complaints are handled by SES's own suppression list; the app can't see them yet,
which is why the copy link stays. Earlier advisories in Symfony's mailer and mime packages
(listed below) said "no email is sent"; those packages are patched, and now that email can be
switched on they are in use.

## How I built Local Goods with Claude Code

I built Local Goods with [Claude Code](https://claude.com/claude-code), working
in small steps and reviewing every change before committing it.

- **A project brain.** [`CLAUDE.md`](CLAUDE.md) holds the brief that Claude
  Code reads at the start of every session. It covers the customers, the MVP
  scope (one BID, one employer), the exact independence rule, the stack and
  the hard rules: never commit secrets, synthetic data only, small commits,
  tests for business logic.
- **Small, descriptive commits.** Each working change (schema, fraud scorer,
  wallet, admin view, each deploy fix) went in as its own commit.
- **Tests without the real API.** Claude Code wrote feature tests that swap the
  real Claude client for [`FakeClaudeClient`](tests/Fakes/FakeClaudeClient.php).
  The fail-closed rule and the score-70 override are covered by tests that
  never call the API. GitHub Actions runs the tests on
  every push to `main` and every pull request.
- **Deploying and debugging.** Claude Code helped write the Elastic Beanstalk
  config and deploy hooks, and helped diagnose live issues such as a 500 error
  on first deploy and a SQLite "database is locked" error.
- **Decisions on record.** The main design choices are written up as short
  decision records in [`docs/adr/`](docs/adr/).

I made the product decisions, reviewed the code and tested each change in
the browser. Claude Code did most of the typing.

## What we store about you

Every signed-in person can read this in plain words at `/account/data` ("What we
store about you" in the Account menu). It lists, per role: name, email, role, a
scrambled password, last-visit times, and the person's own records (credits and
spending, shop sales and payouts, decisions, feedback). Reviewers also see what a
magic link keeps: a hash of its secret, set-up and revoke dates, the reviewer type,
a session fingerprint in their cookie, and their votes. It also says what is not
stored: card numbers, location, page-by-page browsing, or anything naming a person
sent to the AI. Keep the page and this section true when columns change.

