# Local Goods — project brief for Claude

Read this first in every session. It is the source of truth for what we are
building, for whom, and the rules for working in this repo.

## Current state (2027-01-01)

- ADR 0066 (Explore home and shop pages), Release A: on the branch `explore-home`, not merged, pushed or deployed. No migration, but new web server files in `.platform/nginx` (checked on a real nginx, `tests/webserver/private-pages.mjs`). New FAQ and Privacy wording, dated 2027-01-02 (the planned deploy day). Releases B (hours, a shop's own words, real menus) and C (photos) are not built; show Finn B's migration first.
- ADR 0065 (tax tools for employers), all 5 steps: deployed in `5030a22` (`.deploy-log`). One additive migration (`2027_01_04_000001_add_payroll_tax_records`). New FAQ and Privacy wording, dated 2026-12-31 (the deploy day); Terms unchanged. Employers aren't asked to accept anything again.
- ADR 0064 (two database logins): deployed in `7f445f0` (2026-12-31, `.deploy-log`). No migration. Runbook: `docs/runbooks/database-logins.md`.
- ADR 0063 (encrypted database connection) and the unlimited-query scan: deployed in `0fb83e2` (2026-12-31 UTC, `.deploy-log`) and checked on live (Finn: encrypted, certificate checked). No migration.
- ADR 0062 (residential buildings), all 8 steps: deployed in `ba47ac5` (2026-12-30, `.deploy-log`). One additive migration (four columns). In sandboxes only.
- ADR 0061 (easier months for employers), all 8 steps: deployed in `cd997fc` (2026-12-30, `.deploy-log`). One additive migration. New FAQ, Terms and Privacy wording and employer terms version 2026-12-30 (approved by Finn; accepted again, demo employers are never asked). After the deploy: `credits:count-locked-out` (read-only, one number), then `employer-terms:notify` (a dry run; `--apply` only at Finn's word).
- ADR 0060 (impact reports): deployed in `cac0790` (2026-12-30 UTC, `.deploy-log`). One set of numbers (`Measures`), the group of 5, an employer's spending updated at most once a day, and reports for employers, the BID and shops. New employer terms version 2026-12-29 (accepted again; demo employers are never asked). No migration. After the deploy: `reports:check` (read-only), then `employer-terms:notify` (a dry run; `--apply` only at Finn's word).
- ADR 0059 (faster checkout, clear payment status): deployed in `1a9fe6f` (2026-12-29, `.deploy-log`). One additive migration. Finn does `docs/runbooks/real-phone-checkout-test.md`, then `payments:timings` on live.
- ADR 0058 (a stricter merchant application): all 7 steps, with the Privacy, Terms and Security wording, deployed in `2d33738` (2026-12-29 UTC, `.deploy-log`). One additive migration.
- `applications:check-unfinished` runs on live through `scripts/artisan-as-webapp.sh`: deployed in `2d33738` (2026-12-29 UTC, `.deploy-log`). No migration.
- Package updates (email-validator 4.0.7, commonmark 2.12.0, nette/utils 4.1.7), one rule for typed email addresses, and a shop finishing after its application is deleted (ADR 0031 addendum): deployed in `b208a1a` (2026-12-28, `.deploy-log`), before the January 1 deletion. No migration. `applications:check-unfinished` is read-only and must stay so.
- ADR 0057 (money rules in more places, the deploy check on the AI model, no inline styles): deployed in `04566e2` (2026-12-28, `.deploy-log`). One additive migration, which stops the deploy, changing nothing, if live already holds a repeated one-time line: then tell Finn, never fix it alone. `ANTHROPIC_MODEL` must be unset or the tested model. What waits for real money: `docs/before-real-money.md`.
- ADR 0056 (staff security: required two-step sign-in, 30-minute and 12-hour timeouts, password again, audit log, three alerts): deployed in `5edd24f` (2026-12-28, `.deploy-log`). One additive migration.
- ADR 0055 addendum (alerts reach `ALERT_EMAIL` even if a reviewer, shared demo or removed login uses it): deployed in `19d5bba` (2026-12-27, `.deploy-log`). No migration. After the deploy, press "Send a sample alert"; `/health` says "alert email ok" only then.
- ADR 0055 (alerts): deployed in `56111fe` (2026-12-26, `.deploy-log`). One additive migration (four new tables). Finn follows `docs/runbooks/aws-alerts.md`.
- ADR 0054 (faster CI, same tests): on `main` and pushed. No migration, no app code. Two parallel processes only if Tests (MySQL) still takes over 40 minutes on GitHub (Finn).
- ADR 0053 (a payment over $50, or over $75 for one employee in 24 hours, waits for a person): deployed in `e2450cf` (2026-12-26, `.deploy-log`). One additive migration. Step 1 (`payments:limit-preview`, a read-only count) is deployed in `2440d07` (2026-12-25).
- ADR 0052 (forms sent twice do their work once): deployed in `0f2355c` (2026-12-25, `.deploy-log`). One additive migration. After the deploy, `purchases:check-references` is run on live once (read-only).
- ADR 0051 (money changed in the Stripe Dashboard): deployed in `ea86c3c` (2026-12-25, `.deploy-log`). The run against Stripe test mode passed (2026-12-24, all 14 cases; ADR 0051). Two additive migrations. The deploy check now needs all three Stripe test keys and `STRIPE_CONNECT_WEBHOOK_SECRET` (no keys on live = nobody can buy, never free credits).
- CSP enforced (ADR 0050 addendum): deployed in `1f6586d` (2026-12-23), seen on live. Kill switch `CSP_ENFORCE=false` in Beanstalk. No migration.
- Fortify advisories (2026-12-21): fortify 1.45.0 + passkeys 0.3.1, and the `login` limiter now counts per matched account (5/min, clears within a minute) and per IP (10/min), both applying (`LoginThrottleTest`, MySQL collation case in the MySQL CI job). Deployed in `f34be20` and checked on live (Finn).
- ADR 0050 (security check of 11 common attacks): deployed in `f34be20` (2026-12-21), no migration. All 11 were already blocked; hardening: one CSV cell rule (`SpreadsheetCell`), the framework's unused `/storage/{path}` routes off, a wider deploy-zip check. CSP enforcement is proposed in the ADR as the next step; AWS WAF is on the pilot checklist.
- ADR 0049 (audit HIGH 4, old logins): deployed in `1dc19af` and checked on live (Finn, 2026-12-21: demo logins sign in and out, Try it yourself works, the email test arrived, and an old session cookie replayed after logout lands on the sign-in page). `policies_updated` and the Security page date 2026-12-21 are live since `f34be20`. `SESSION_DRIVER=database` and `SESSION_ENCRYPT=true` are set in the Beanstalk console too.
- ADR 0047: deployed, through step 11 part B (Finn, 2026-12-18: live and checked).
- ADR 0048 (audit fix step 1, money never sent to Stripe twice): deployed in `d151090` and checked on live (2026-12-19: reconciliation and Where the Money Is clean). No migration.
- Audit HIGH "restore never tried": done (drill 2026-12-19, `docs/runbooks/database-restore.md`). Next drill due 2027-06-19.

History, newest first: `docs/history/milestones.md`; search it before changing an area or deploying. Also `docs/adr/`, `CHANGELOG.md`, `TRANSPARENCY.md`.

Update this section whenever the milestone changes. Add the milestone's notes at the top of the history file, and any new standing rule here.

## Hard rules

- **Never commit secrets:** `.env`, API keys, `.pem`/`.key` files, or `deploy.zip`. Check `git status` before committing.
- **Run the secret-scan test before every commit, and stop if it fails** (`php -d memory_limit=2G vendor/bin/phpunit --filter SecretScanScriptTest`). It reads committed history only, so run it again right after committing, before anything else.
- **All demo people and transactions are synthetic.** Never use real employee names, real card data, or real customer records.
- **Small commits** with descriptive messages after every working change.
- **Write or update tests for business logic** (ledger, eligibility, fraud rules, payouts). Run `php artisan test` before committing.
- **Explain changes in plain English.** The owner is a beginner: say what changed, why, and how to check it worked, without jargon.
- **Ask before deleting files or adding paid services.**
- **Never touch a real database without asking first.** Never delete, overwrite or re-create `storage/database.sqlite` or any other database (local, RDS or otherwise) without asking Finn first. Never run `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:rollback`, `db:wipe`, `db:seed`, Reset demo or anything similar against one, and don't use `--env` or `DB_*` overrides as a workaround. If you need a database to try something, make a new SQLite file in the scratchpad and point `DB_DATABASE` at it. `php artisan test` is fine: tests use an in-memory database.

## Added at Finn's request (2026-12-18)

- Never run `php artisan tinker`.
- Leave `storage/database.sqlite` and `.env` untouched.
- Commit; don't push.

## What Local Goods is

- Employers inside a Business Improvement District (BID) buy credits.
- Their employees can spend those credits only at independent merchants in that BID.
- Stripe Connect (test mode) holds and moves the money.
- Local Goods keeps the entitlement ledger (who is owed what) and enforces the rules.

MVP scope: ONE BID (Golden Triangle, Washington DC). Employers fund credits; a residential building can too, in sandboxes only (ADR 0062). Do not
build for multiple BIDs. No tenant switching, no BID selector, no
multi-BID data model.

## Customers, in priority order

Major BID employers, through HR (the buyer and funder); then the Golden Triangle BID (our channel) and merchants.
The employer/HR experience gets the most polish.

## Redemption is closed-loop

- The employee's phone is the card. Redemptions happen in the app.
- Merchants are paid out through Stripe Connect.
- No Visa/Mastercard card program in the MVP. Do not add card issuing.

## The two named AI functions

1. Merchant Eligibility Matching. Decides whether a business in the BID is independent and eligible under the rule below, with written reasoning and a confidence score.
2. Redemption Fraud Detection. Scores every redemption for abuse such as credit-to-cash collusion. It gates real Stripe transfers: a flagged redemption is held and no money moves until it is cleared. It fails closed: any API error or invalid reply means hold, never clear. Only anonymous signals (no names) are sent to the AI.

Use these exact names in code, UI, and docs.

## Independence rule (verbatim — do not paraphrase in code or prompts)

> A merchant is independent and eligible only if (1) it is owned and operated
> by individuals or a company headquartered in the DC metro area with no
> outside parent, private-equity, or public-company control; (2) it and any
> sister brands have five or fewer locations; (3) it is not a franchisee. If
> ownership can't be established from public sources it is labeled
> undetermined.

## Stack

- Laravel — check `composer.json` for the version (currently `^13.17`, PHP `^8.4.1`, the real minimum of the locked packages; `config.platform.php` pins it and CI checks the lock against it).
- Tailwind via Vite (`npm run dev` / `npm run build`).
- Database: SQLite at `storage/database.sqlite` (gitignored) for local development; tests use in-memory SQLite. Production uses Amazon RDS MySQL (database `local_goods`), configured only through Beanstalk environment properties (`DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). CI runs the tests on both SQLite and MySQL.
- Deploys never wipe data. The predeploy hook (`.platform/hooks/predeploy/01_database.sh`, also run on config changes via `.platform/confighooks/`) checks the DB_ settings, then runs `migrate --force`, `demo:seed-accounts` and `demo:seed-if-empty`. It runs before PHP restarts, so a failure stops the deployment and the running site is unchanged. Never cache config in it. Never put `migrate:fresh`, `db:wipe` or `--seed` back in it (`tests/Unit/DeployHookTest.php` enforces this). Every migration must work on both SQLite and MySQL. Reset demo clears only `DemoResetter::DEMO_TABLES`.
- Claude API via the official `anthropic-ai/sdk` package, wrapped in `App\Services\Ai\ClaudeClient`. Key from `ANTHROPIC_API_KEY`; model from `ANTHROPIC_MODEL` (default `claude-opus-5-5`; the deploy check refuses any but `fraud.evaluated_model`, which changes only with a new evaluation). Prompts live in `resources/prompts/`. Tests use `Tests\Fakes\FakeClaudeClient` and never call the real API.
- AWS Elastic Beanstalk, PHP platform, single instance. Config lives in `.ebextensions/`. EB runs `composer install` on deploy, so `vendor/` is not shipped.
- Deploying: run `scripts/build-deploy-zip.sh`, then upload the resulting `deploy.zip` in the Elastic Beanstalk console. There is no auto-deploy from GitHub. Laravel's error log (`storage/logs/*.log`) is included in the console's Logs → Request logs downloads (`.ebextensions/laravel-logs.config`).
- Live URL is in `README.md`.

## How to run tests

- **SQLite (default):** `php artisan test`. Full suite: `php -d memory_limit=2G vendor/bin/phpunit`, default `APP_URL`.
- **Local MySQL:** only against an empty, throwaway local MySQL database for tests, never one holding data (overrides `phpunit.xml`, as in CI): make the two logins (`php tests/Support/database-logins-sql.php testing <example> | mysql …`), then `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=<port> DB_DATABASE=testing DB_USERNAME=lg_app DB_PASSWORD=<example> DB_TEST_SETUP_USERNAME=lg_migrate DB_TEST_SETUP_PASSWORD=<example> php -d memory_limit=2G vendor/bin/phpunit`
- **Browser tests (local only):** `npm run test:e2e`.

## Standing rules

### Money and Stripe

- Every Stripe object we create carries `StripeEnvironment::tag()` (`lg_env` + `lg_instance` from `APP_KEY`).
- Ledger (ADR 0012): one append-only ledger, each entry on exactly one account (employee, employer or merchant). A merchant earns a redemption only once it clears, never while held. Invariant: purchases − payouts (sent or simulated) − amounts under review = sum of all entries. With corrections (ADR 0028): payouts are net of `refund_reversal` lines, and employer refunds held or done come off too (`MakesCorrections::assertLedgerInvariant`).
- A new entry type must be added to `ACCOUNT_OF_TYPE` (`LedgerTranchesTest`). One that can only happen once for its record also needs a migration that adds it to `once_ref` (ADR 0057, `OneTimeLinesTest`); refunds, reversals and holds may repeat and stay off it.
- A Stripe message is "already handled" only if its own event id was saved (ADR 0057); any other clash saves nothing, answers 503 and alerts. Refunds of one sale are capped in `CreditLedger::refundRedemption` too; what Stripe already moved is written and alerted, never refused.
- Purchases: `CreditLedger::requestPurchase` writes only a `pending` `credit_purchases` row, no ledger entry; only a paid purchase (`simulated` or Stripe `paid`) is in the ledger, once. Pending credits can't be allocated or spent. Ledger invariant counts paid purchases only.
- Rule: money in hand (paid purchases + platform fees − payouts + reversals/refund reversals − employer refunds) ≥ promised (each employee/employer/merchant account above zero only + held redemptions + open refund holds + operating), at every moment; we expect exactly 0 (more = "not balanced"). Stripe floor: Stripe out ≤ Stripe in.
- Guard: `SolvencyGuard::transaction($what, fn)` around every money operation we decide. It reads once, at the end, inside the transaction (never before the operation's locks: MySQL snapshot). The seed runs `paused()` and must pass `history()`.
- _Simulated refunds:_ never below zero, never from Stripe-owed money.
- Lock order everywhere: employer, employee, purchases, then everything else (a redemption refund, which never touches the employer or purchases: employee, redemption, payout, merchant). A new transaction that locks these rows must follow it. `lockEmployer` and `lockPurchases` in `StripeFunding` come first in `redeem` (cleared only) and in `decide` (approve only), with Stripe on; `requestPurchase` and `markPurchasePaidByStripe` lock the employer first. Never put the AI call or Stripe inside these transactions.
- Forms sent twice (ADR 0052): a form that creates a record or moves money has `<x-request-key>`, a line in `FormSubmissions::ROUTES`, and `FormSubmissions::once()`. `finish()` is last inside the transaction that saves the record; every Stripe call comes after it. The key `tests/TestCase.php` adds proves nothing about a form: `FormKeyTest` reads the real pages (a new one goes in `Tests\Concerns\FillsRealForms`). Every other write route is in `WriteRoutesDoneOnceTest` with the reason a repeat is harmless. A decision's record is its own key: the same person, words and amounts shows the first outcome, never Stripe or an email again. A public form calls `PublicForms::lost()` before validating.
- A locking read sees the latest commit; a plain read after it doesn't. In a money transaction take every lock a check depends on before the first plain read.
- Say "no deadlocks in these runs", never "deadlock-free".
- `employees.credits_opted_out_at` + append-only `credit_opt_out_changes` (who, when, which way; never a reason). Only `CreditOptOut::stop/start` change them (employee row lock). Every allocation goes through `CreditLedger::allocate`, which refuses an opted-out employee (`EmployeeOptedOut`, an `InvalidArgumentException`); `allocateMany` checks all of them first. A new allocation path must use the ledger.
- `TransferGate::allows` re-reads the row: approved + merchant earning in the ledger + (AI cleared itself via `Redemption::wasClearedByAi`, or a `redemption_decisions` Approve). Held, denied, unreviewed, seed: never. `MerchantPayouts::sendOne` is the only `createTransfer` caller and asks the gate first; `FraudGateTest` checks this (source scan + gate shut). attempts only go up after a clear refusal.
- Automatic payment limit (ADR 0053): only `RedemptionService` records a payment, and only through `AutomaticPaymentLimit` (under the employee lock, after the AI's answer; `PaymentLimitTest` scans `app/`). It only makes a payment wait, never clears one; no valid limit = every payment waits. Only `PaymentLimitSettings::change` changes a limit (platform admin, reason; raising asks for the password). Never pass a limit, the 24-hour total or `limit_reason` to signals or the AI (`FraudInputPaymentLimitTest`), and never count a limit hold as an AI hold (`Redemption::stoppedOnlyByLimit()`). Dollar limits show only with the `see-payment-limits` gate: `limitLabel(true)` for the people who decide, nobody else is told why a payment waited (ADR 0059): not an employee, a shop or a judge, on a page, in its source, an export or an email. `App\Support\PaymentStatus` writes every status they read, the same whether the AI or the limit stopped it; their pages use `plainTrail()`, never `auditTrail()` (`WhyItWaitedIsHiddenTest`, `PaymentLimitWordingTest`).
- Sending money to Stripe (ADR 0048, `StripeSendKey`; payouts, sweeps, card refunds, reversals, and any new sender): only `StripeGatewayException::$definite` means refused; anything else is unknown and keeps its key. Claim the row under a lock, look at Stripe (`findTransfers`/`findReversals`/`findRefunds`) before any retry, send nothing if the lookup fails, and save an outcome only if the row is still as claimed. A new key only after a clear refusal and a lookup that finds nothing. `failure_reason` null on a claimed row means "being sent now". A second transfer is flagged, never written to the ledger.
- Purchases: pending until a signed `payment_intent.succeeded` (`CreditLedger::markPurchasePaidByStripe`, status `paid`, once). Never label one as the other. Simulated mode keeps `payPurchase` (status `simulated`).
- Transfer and sweep reversals made in the Stripe Dashboard (ADR 0051): only `TransferReversals` books them, once per Stripe balance transaction, for exactly their amount; our own refunds' reversals stay on `CorrectionProcessor::confirmReversal`. Read Stripe before the transaction, then lock the payout or sweep before any plain read. Use `MerchantPayout::wasReversedInStripe()`, never the status alone: a partly reversed payout stays `sent`. `stripe:check-reversals` is read-only and must stay so.
- Card payments refunded in the Stripe Dashboard, or disputed (ADR 0051): only `CardPaymentChanges` books them, once per Stripe balance transaction; our own refunds stay on `CorrectionProcessor::confirmRefund`, which also reopens one that fails after it succeeded (`employer_refund_returned`, amount 0). Never take an employee's or merchant's credits, or more than was paid (`stillTakeable`). Stripe's dispute fee is shown, never booked. What can't be taken is an open shortfall (`OpenShortfalls`, worked out, never stored), ended only by `ShortfallSettlements` (platform admin, reason, no dismiss). A new way to give out credits or refund an employer must refuse while one is open. `stripe:check-refunds`, `stripe:check-app-refunds` and `credits:check-mixed` are read-only and must stay so. Simulated credits never settle or pay for anything real: a new way to take, collect, refund or pay out through Stripe stays within `StripeCredits::leftCents`.
- Stripe Changes (ADR 0051, `/stripe-changes`): Collect, Cover, Pay again and Record from Stripe are behind the `settle-stripe-changes` gate (platform admin; never a judge, shared demo login or sandbox), each for one exact amount never typed and refused if it changed. `RecordFromStripe` books only through the webhook's own code. Never show a BID admin or judge what Local Goods has earned or covered.
- `money:daily-check` (ADR 0051) only reads and reports: never let it write to the ledger or Stripe. Never say "matches" unless `report()['complete']` is true; a new thing reconciliation reads must add to `unread` when it can't be read in full.
- Pay again (ADR 0051): only `PayAgain` pays what was reversed in the Dashboard (platform admin, reason, amount from the ledger, never automatic). One open `payout_repayments` row per payout, enforced by the database; never write `open_payout_id`. Its payout has no `redemption_id`: use `MerchantPayout::sale()`, and `PayAgain::owedCents()` for what is still owed, never `reversedCents()` alone.
- Payouts: two channels that never mix. everything else, including all seeded history, stays simulated and is never sent to Stripe. `MerchantPayouts::send` runs after commit, only once the merchant is onboarded. Ledger payout entries only for `sent`/`simulated` rows.
- Mode: `App\Support\StripeMode::active()` only with `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` all set and test keys. Simulated (`simulated()`) only with no keys at all, on a computer, in tests or a sandbox; anything else is `blocked()` (ADR 0051): no buying or sweeping, sales stay owed (`unfunded`, matched by `StripeFunding::fundWaiting`), and the deploy check refuses. `! active()` never means simulated: ask `simulated()` (`PaymentsBlockedTest`). Never print, log or commit keys. All Stripe calls go through `App\Services\Payments\StripeGateway`; tests use `Tests\Concerns\UsesFakeStripe` / `Tests\Fakes\FakeStripeGateway`. Every Stripe call is wrapped in `NoticeSafeStripeGateway`. Don't bind the SDK gateway unwrapped.
- Webhook `/stripe/webhook` in `routes/stripe.php`, outside the web group (no session/CSRF/user); signature is the only auth; `stripe_events` dedupes (not a demo table). The judge sweep skips only `stripe.webhook`. Cancel/Try again: `StripeCheckout::close()` (expire if open; complete = never cancel) before `cancelled` or a new token (`restart()`). Webhook refuses payments for cancelled purchases. GETs never create anything.
- _Checkout timeout:_ never a new Checkout by itself.
- GET return/refresh pages never create anything; Reset demo keeps `stripe_account_id`.
- Only `DatabaseSeeder::DEMO_MERCHANTS` with no login, never a name in `merchant_candidates.csv`. Idempotent, test mode only. Never use this path for anyone with a login or any real business; they self-onboard on Express pages.
- Reconciliation: `/admin/reconciliation`, Stripe-funded activity only, this environment only. Never suggest refunds without "check before".
- `OperatingAccountSetup` makes Local Goods Operating (v2, no dashboard, never a bank account, one per environment, `operating_accounts`, kept by Reset demo) from a button on Reconciliation. Sweeps: `OperatingSweeps` only. Only Stripe-earned money is swept in Stripe mode. Destination only from `OperatingSweeps::destination()` (refuses a merchant's account; `FraudGateTest` allows this one other `createTransfer` caller). With no fee earned, employer and reconciliation pages never say "fee" (`BuyCreditsFlowTest`): say "money Local Goods has earned".
- `BidProgramFees` is the only place a payment changes. Webhook branch on `lg_bid_fee_token`; amount, currency and metadata must match. Never refunded in the app; platform admin writes a note only.
- Charged in `CreditLedger::requestPurchase` after the employer lock: first purchase of the month, unique `employer_fee_key`; cancelling only through `CreditPurchase::cancelIfPending` (frees the key). Never refundable (refunds cap at credits). Participants = `App\Support\ParticipatingEmployees` only.
- Decisions: `CorrectionDecisions`, platform admin only (`decide-corrections`), always a reason the requester sees. Queue `/bid-admin/corrections` (BID admin and judges read-only). Stripe after commit in `CorrectionProcessor` (key per action/attempt, never throws). Approval: claim (requested only) + lock the item + re-check every counted correction. Employer refund: hold at approval, newest payment first, credits only.
- Partnerships: `PartnershipSettings` only (BID or platform admin, reason, reviewed change id, status forward only).
- `amount_cents` stays the total (subtotal + tax): the AI, ledger debit, merchant earning and Stripe transfer all use it as before. Rates only in `config/tax.php` (basis points, `effective_from` in DC time, sources, `verified_on`); a change is a new row. Tax is added on menu items only; a typed-in amount or Other amount is the shop's total. Screens read only the snapshot (`partials/tax-breakdown`). Never "tax-free", never tax advice: merchants file and remit. Items plus their tax (ADR 0027) always add up to the amount.
- _Cancel a held payment:_ held in-person only, by its own merchant login or a BID/platform admin, never the employee. Approve/deny stay admin only.
- _Operating account screens:_ never "ongoing income" with fees off.
- Append-only `redemption_decisions`, one per redemption (unique index), reason required, keeps the AI's original answer.

### One set of numbers (ADR 0060)

- A figure about credits or spending on a page, CSV or report comes only from `App\Services\Reports\Measures`, dated by its ledger line (a payment counts the day it clears). "Participating" is only for who the employer fee counts.
- `AddingUp` proves both sums; `reports:check` is read-only and must stay so. A new entry type that moves credits must keep both true (`MeasuresTest`, `DisputesTest`).
- Reports (`/employer/reports`, `/bid-admin/reports`, `/merchant/reports`): the page, the printout and the CSV all come from one `Report` object. Never say "new spending", "new customers" or "economic impact" in one (`ReadsReports::assertHonestWords`). Each prints on two pages or fewer (`reports.spec.mjs`), and opens with its title and one sentence. A demo report has one notice, `HonestyLabels::reportNotice()` ("Not affiliated with or endorsed by the … BID"); the printed header's and footer's go, on that page only. "Other" always holds at least two kinds of shop: only through `EmployerMetrics::categories()`, given the parts that also show on their own. The BID's report reads payments only through `DistrictSpending`: in a month with fewer than 3 employers it adds up only what each employer's own report may show. The sandbox's four earlier months (`SandboxEarlierMonthsSeeder`) never reach the demo seed or live.
- What an employer or the Impact page shows about spending goes through `SmallGroups` (at least 5 people, nobody over half, what is left out can't be subtracted). Say it is "designed to keep one person's spending private", never that it can't be worked out (Finn, 2026-12-29). `EmployerSpending` decides which payments an employer's figures may count: at most one update a day, after 5 more people, always one update behind (sandbox: right away). Anything an employer reads that depends on spending uses it, never `Measures::spending()` directly. Credit that came back from a payment not approved waits for the next update that covers it, or the 5th (`ReturnedCredit`, ADR 0062): everything an employer reads, gives or asks back uses `Employer::readyCents()`, never `balanceCents()`, and the list shows one total a month. Never show an employer a balance, a shop's name, the amount waiting, dollars by week, or categories of a month that isn't finished. A new employer page or file is swept by `NosyHrAdminTest`; one with a date range goes in its `look()`.

### AI (frozen prompts and inputs)

- _Fraud prompt:_ headline is `holdout_3` (50 cases, 26 suspicious, locked in `data/fraud_eval_lock.json` at labeling commit 5f594c1). Prompt frozen at `8d5e1e70`. Never edit locked holdout_3 rows (CI fails and `fraud:eval` refuses); a prompt change needs a fresh unseen split.
- The AI is a triage tool and only recommends; a person makes every decision (`MerchantReviewDecision` refuses anyone but a BID or platform admin). Prompt frozen at `458e8c2d` (`eligibility.frozen_prompt_version`, CI checks it). A prompt change needs Finn's say-so and a fresh unseen holdout.
- Input is only name, address, category and license business activity (`data/sources/merchant_candidate_activity.csv`, from `eligibility:fetch-activity`); never read the label file in it. Fails closed to undetermined + human review; undetermined or confidence < 0.7 always needs review. The AI has no web access: keep `KNOWLEDGE_NOTICE` next to any reasoning shown.
- Refuses if the label lock doesn't match. Change the prompt using dev only; holdout runs once per prompt version (refused after that). Dev and holdout never pooled. Always tell Finn the `--dry-run` call count before a real run. production never calls the API for it.
- Approving never creates a merchant or transaction. Real names: only for admins and named reviewers (`User::maySeeCandidateNames`); logged-out visitors and the Public judge account see totals only on `/eval/merchants` and the queue.
- The eligibility AI input must stay byte-identical (`MerchantEligibilityInputTest`, fixture `tests/Fixtures/eligibility/demo-application-ai-input.json`, recorded before step 9). The lookup is not stored on the application and never reaches the AI; `runCheck` reuses the cached lookup.
- Never pass `is_demo` to signals or the AI. Display only: never pass a group to signals or the AI; the stored category stays what fraud, tax defaults and eligibility read. Never pass district fields to signals or the AI (`FraudInputDistrictTest`). The AI only suggests (name, address, category, empty activity; never the answer or email). Never pass the fee to signals or the AI (`FraudInputMerchantFeeTest`). Never send corrections to the AI (`FraudInputCorrectionsTest`). Never add tax fields to the AI input (`FraudInputTaxTest`). never pass it to signals or the AI (`FraudInputByChannelTest`). Never pass items into signals or the AI (`RedemptionItemsTest` checks the input is identical).
- Honest limit: the planted collusion patterns look ordinary one redemption at a time; catching them needs new signals (new prompt version + fresh holdout, Finn's say-so).
- Never decides (no approve/deny/refund decision; a source scan checks). Never Jordan or the collusion pattern members (`demo_activity.excluded_employees`). `DayPlanner` is pure (same date, same plan); about every other day one slot is "planned as unusual" (recorded, never told to the AI). `StripeGateway::createTestPayment` (pm_card_visa, Checkout's metadata + `lg_demo_activity`), only from `StripeTestPayments`. normal services only (`requestPurchase` + `StripeTestPayments`, `allocateMany`, `redeem`, `PayCodes`, `CorrectionRequests` as the Farragut Grind login).
- Not eval labels: never read by the fraud eval, `/eval` or adjudication.
- `MerchantOutputPrivacyTest` scans every committed merchant output for named individuals: a new `merchant:eval` run that names someone must be redacted before committing.
- Professor Yoest's rule: "public business information only, with no owner names or personal details." `source_url` never asks for `ENTITYNAME`; the points file has no license numbers (`fetch-activity` reads them from `source_url`). The locked `merchant_labels.csv` keeps 8 links with Finn's own tracking IDs, on purpose (lock intact).
- Real candidates must never appear in synthetic data or seeds, and any page showing one must label it "Candidate — not a Local Goods participant." (`config('eligibility.candidate_label')`). Never store owner or agent names.
- Labels are Finn's alone: never fill in, suggest or hint at `my_label`, `fail_reason`, `evidence_url` or `my_note`. `fail_reason` is one of local_chain, franchise, national_chain, outside_control (part 1 of the rule). Never edit a locked row (CI fails via `MerchantLabelLockTest`); a deliberate change needs Finn's say-so and `merchant:lock --force`.
- summary in TRANSPARENCY.md "Merchant data: public business information only" (keep it true).
- Results (`AdjudicationResults`) on the admin page and `/eval#adjudication`; they never change labels or the headline.

### Organizations and memberships

- Account type for display/logs = `User::accountType()` / `accountTypeLabel()`.
- The district decides the world: `App\Services\Districts\DemoWorld`.
- No hard-coded "Golden Triangle" on a signed-in app page.
- New row or first district = takes the district's flag; any other mismatch is refused (`DemoWorld::MISMATCH`); a district's flag is fixed once anything belongs to it. Only the backfill and DemoResetter write around the hooks. Demo machinery uses `CurrentOrganization::demoDistrict()/demoEmployer()/demoEmployee()/demoMerchant()` (is_demo rows only). `CollusionExample::run(District)` demo only (controller 404s a real district first). `DemoResetter` refuses with `REAL_ORGANIZATIONS_EXIST` when any real row exists. `DatabaseSeeder` refuses a non-demo default district. A new demo-only feature must select `is_demo` rows.
- `App\Services\Districts\DistrictRules` is the one place for the rules. `districts`: the Golden Triangle row, copied from `data/sources/golden_triangle_bid.geojson`. Never fetched at runtime.
- BID code takes the district only from here; never `District::default()` or `Bid::first()` for a signed-in user. No `bids` row for a district = no BID partner (decision 15): starting a partnership there is refused.
- Employer code takes the employer only from here.
- Memberships come only from invites or an admin (and `DemoAccountSeeder` for the demo logins). `KNOWN_MEMBERSHIP_GAPS` is empty and must stay so. never deleted (Reset demo's query-builder delete of employer/merchant rows is the one exception). The unique index can't see a null `organization_id`: use `OrganizationMembership::ensure()` (idempotent, never revives a revoked row). Judges get `demoEmployer()` (by `demo.accounts.employer_admin.business`), never a membership. A new place that creates a login must create its membership.
- Revocation: `RevokeMembership` only (platform admin, and since step 6 an HR admin in their own employer; not your own last platform access, not a shared demo login). Removing access never clears `user_id`. `RevokeMembership`: a BID admin removes HR admin and merchant memberships in its district and its own BID access, never as the last one (`OWN_LAST_DISTRICT_ADMIN`).
- `LegacyColumnsScanTest::TEMPORARY` is empty and must stay so. Never write or read the three columns again. Never read `users.role` (`LegacyColumnsScanTest` since step 11; it was `ActingRoleScanTest`). The current membership decides access: `User::actingRole()` = role of `CurrentOrganization::current()`.
- Reviewers = `users.is_reviewer` (backfilled from `role = 'judge'`; set by `ReviewerLinks::invite` and the public judge seed). Never a membership.
- `SingleTenantShortcutsTest::KNOWN` is empty and must stay so.
- A query on an organization's or a person's table is plainly limited to them, or goes in `tests/Support/UnlimitedQueries.php` with a true reason (`UnlimitedQueryScanTest` fails on a new one). A new table is watched unless it goes in the test's `PLATFORM_TABLES`.
- A new leak fails, and a fixed leak still listed fails: steps 1–2 remove entries as they fix them. A moved line fails the scan: update its number.
- a new table with `employee_id` must be added there.
- A new `*_by_user_id` column must be classed in `MembershipRetention` (`MembershipRetentionTest`).
- Stopping, lowering or exiting always works (cancel, revoke, roster remove, remove access, `employer.correction.store`). A new `employer.*` write route must be classified in `EmployerTermsGateTest`.
- Never write a blanket "all … fictional" on a signed-in page without them (`HonestyLabelsWorldTest`). Honesty lines must never sit in anything hidden on phones (`PhoneHonestyTest`).
- `App\Services\Invitations\InvitationRules` decides who may invite (HR admin: employees and HR admins of the employer they act for now; platform admin: any employer; no one else; judges never; shared demo logins only inside a sandbox, `INVITES_LOCKED`). `Invitations` is the only writer of `invitations`: `Str::random(48)` token, only its SHA-256 stored (cleared on use or revoke). `/invite`, `/invite/accept` (`InvitationAcceptController`, before the old `/invite/{any}` catch-all): session keeps id + fingerprint, never the token. `ensure()` still never revives. No employer is created by an invite (employers come with self sign-up, step 8). Name an invite's organization with `Invitation::organization()/organizationName()`, never `->employer` (only right for employer invites). A BID admin acting for district D invites HR admins of D's employers (never employees).
- `EmployerApplications` (uses the shared `App\Services\Applications\ApplicationPipeline` trait, as `MerchantApplications` now does) is the only status changer. `MerchantApplications` is the only status changer. only found-and-outside refuses (`OUTSIDE`).
- A new merchant category must be added to `OF_CATEGORY`.
- Never paste arguments into a command string.
- A new artisan command goes on the list in `scripts/artisan-as-webapp.sh` (run by hand on live) or in `ArtisanAsWebappScriptTest::NOT_BY_HAND_ON_LIVE` with why.
- _Email confirmation:_ `EnsureEmailVerified` on the 13 routes in `EmailVerificationTest::GATED` (a new money/invite route may need it).

- Merchant application (ADR 0058): what the applicant signs is `SignedStatement`: never edit an old wording, add a version; a correction needs a new signature. `ApplicationChecks` writes the check lines (append-only; passed, failed or not checked with a reason code). DC's owner or legal names are compared in memory only: never saved, logged or shown. Neither the new answers nor the checks go to the AI. Every decision takes a `ReviewChecklist`; an address not confirmed inside, unsigned answers or a broken independence rule can never be approved.
- Only `ShopConfirmations` sets or clears `merchants.confirmation_needed_at` and calls `MerchantApplications::goLive` (platform admin, reason, password). Stripe alone never makes a shop live. While it is set, `MerchantPayouts::sendOne` sends nothing and the money stays owed. A shop from before these checks has neither time and is never asked.
- Suspending, pausing payouts and closing (ADR 0058): only `ShopStatus`, which never writes to the ledger; `MerchantPayouts::sendOne` asks `ShopStatus::payoutHold` before every transfer. Where employees may spend is `Merchant::takingSales()`, never `live_at` alone. `DistrictRules::lockStillRedeemable` (shared lock on the shop, last in the lock order) stays inside the transaction that saves a sale. An employee never reads the reason.
- A live shop's name, legal name, license number or address changes only through `ShopChanges` (a person approves, then `ShopConfirmations::askAgain`).
- A legal name can be a person's name: only the shop, its own district's BID admin and the platform admin see it, never a judge, alert, email, audit line or AI. A new file that reads `legal_name` goes in `LegalNamePrivacyTest`.

### Leaving, a person's own sign-in, and groups (ADR 0061)

- `EmployeeLeaving` is the only writer of `employees.left_at`; `employee_leaving_changes` only grows. Leaving stops gifts (`CreditLedger::mustReceive`, `Employee::receivingCredits`) and nothing else. HR never reads whether credits are left, or anything about a personal email or a moved sign-in, not even from an error.
- `SignInEmail::forLinks` is the only answer to where a link that opens an account may go. A new email with such a link goes in `EmailType::opensAccount()`. An email to someone who left has `$links = false`. "They're back" never trusts an address again.
- `SignInEmailChanges` is the only writer of a login's addresses and `sign_in_email_changes` (`admin:change-email` aside). An address in use gives the same page, words and row. A move by Local Goods needs HR, two payments (`PaymentProof`: never one that waited, its email is in the work mailbox), both notices and 14 days.
- An invite for a wallet that has a login works only for that login (`Invitations::ownerOf`), whatever address was typed. Someone who left without ever signing in can't be invited.
- `EmployeeGroups` is the only writer of groups, and in the app only HR reads their names. Say "Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it.", never that only HR sees them. Nothing that shows spending, participation or what is left may read one, and neither AI is sent one: a new file that names a group goes in `GroupsStayPrivateTest::MAY`, and a report never does. Never a group's name in the audit log or an email.
- Repeat last month: only `MonthlyGifts::approve` gives a month's list, all or nothing, and only if the list is still exactly what HR saw. Amounts never come from the form. Never schedule a gift or a charge.
- People from a file: never store the file, and never tell HR whether an address has an account. The rows travel in one encrypted field (`ListUpload`), and adding checks them all again. `employees.invite_email` goes when the invite is made, the person leaves, or after 30 days.
- Billing: totals only from `EmployerBilling` (the ledger). A receipt always says test mode and "not a tax invoice". Judges see no fees there.
- Say "Credits have no expiry date today. The rule for real money isn't decided.", never that credits don't expire. What needs a lawyer first is in `docs/before-real-money.md`; build none of it without Finn's say-so.

### Residential buildings (ADR 0062)

- A building is an `employers` row with `kind` = building: the same ledger, wallet, payments and payouts, never a second money system. Only `SandboxBuildingsSeeder` makes one, and only in a sandbox (`BuildingsOnlyInTheSandboxTest`). `kind` is never fillable.
- Words, occasions and the menu come from `OrganizationKind`. A page only one kind may open has the `kind:` middleware. Never "employee", "HR" or "staff" on a building's page (`BuildingPagesTest`).
- `BuildingGifts` is the only way a building gives, except Repeat Last Month: the list first, then exactly that list or nothing. The amount comes from the occasion, never the form. One move-in gift per person, ever; a second renewal or referral in a month needs the extra tick.
- A manager never sees a shop, a payment, a balance or one person's spending. `AllBuildings` adds up only what each building's own report shows, and names the one left out (`NosyBuildingManagerTest`). `PaidToShops`: finished months, fixed on the 5th, and only if the paid and the unpaid part are each enough people.
- A building keeps the group of 5 in a sandbox too (`EmployerSpending::$keepsGroups`); only the daily wait is skipped. "By occasion" is credits given, never spending.
- Never pass the kind, a building or an occasion to signals or the AI (`FraudInputBuildingTest`). `OrganizationKind::AI_NOTICE` stays on Building Home and both reports.
- Never ask for a unit number, rent, income or who lives with whom.
- Never say landlords gave feedback on this or shaped it: say `OrganizationKind::EARLY`. After `AI_NOTICE` comes `WHO_DECIDES`, never that a person decides only what the AI holds (`BuildingDisclosuresTest`). Proposed legal wording stays out of the repo (Finn, 2026-12-30).
- Moving out: password links keep going to an address the resident confirmed; an employer's "They've left" on the same sign-in still wins (`SignInEmail::movedOut`, `MovingOutTest`).
- A building's or resident's page never shows `/employer` or `/employee` in the address: a new shared page gets a neutral address in `EnsureOrganizationKind::INSTEAD` and `OrganizationKind::page()`. Their slogan is "Spend where you live." (`OrganizationKind::tagline()`).
- `Measures::ownSpending` is for the person themselves, through `ResidentMonth` only (`ResidentWalletTest`).
- A spending total that is hidden reads "Not shown", never $0.00. Building Home's first sentence comes only from `EmployerReport::latestMonth()`.
- The sandbox's buildings follow the day the template is built; the employer demo's rows never change for them (`SandboxBuildingsTest`). A finished month opens on the 1st there (`EmployerSpending::$opensOnDay`), on the 5th everywhere else. The two-minute path is `buildings.spec.mjs`.

### Payroll tax (ADR 0065)

- We estimate and explain; never collect, hold, file or pay anyone's tax. Every page and file with a tax figure says "Estimate, not tax advice". Payroll tax is never mixed with DC sales tax (`config/tax.php`).
- Rates only in `config/payroll_tax.php`, a new block each year, read from the IRS publication itself, never a search result; `App\Support\PayrollTax` is the only reader. Credits count as wages when given (one setting; say that no accountant has confirmed it). Each gift uses the rates of its own year in DC time, and the page shows those rates beside it (`ratesBetween`, `PayrollNewYearTest`).
- A new way to give credits says who covers the tax (`TaxCover`): one choice for each batch, nothing chosen in advance. Empty = "Not recorded". Buildings are never asked.
- `PayrollCorrections` is the only writer of `payroll_corrections`: only add, never edit; a cancellation is a new row. It never moves credits. Repayments that count never add up to more than the gift.
- The payroll file never changes for a past period and holds every row or isn't sent (`PayrollFile`). The year-end summary shows what is true today, and never calls the credits the W-2 amount.
- `PayrollNumbers` is the only writer of `employees.payroll_number`. Never log or print one. `payroll-numbers:purge` prints only a count.
- Never ask for a Social Security number, salary, tax form or bank detail, and never add a free-text note. No tax page shows spending (`NosyHrAdminTest`), and nothing here goes to signals or the AI (`FraudInputPayrollTaxTest`).
- What an employee reads (`PaycheckNote`) promises no amount or date. Never say the file works with a payroll service unless that service's own documents show it.
- Account deletion, when built, marks the person as left first. A 7-year purge deletes corrections before gifts.

### Explore, shop pages, Pay and Wallet (ADR 0066)

- Never record what someone searches for, which shop they look at, or where they are: no table, log, session, alert, email or request. Opening these pages writes nothing. A new page of this kind goes in `PrivatePages::PATHS` and both files in `.platform/nginx/conf.d` (`PrivatePagesTest`); after changing those files run `tests/webserver/private-pages.mjs`.
- `access_log` in our nginx location replaces the server's own, so each of our locations writes both logs, the health log in Beanstalk's exact format with `/index.php` as the address. Never `$uri` or `$request` there.
- Explore opens on shops: with a payment waiting and one decided, the search, the kinds and the first shop fit a 390 × 844 phone (`explore.spec.mjs`). What waited is one card of two lines at most (`PaymentsInShort`), every outcome named; details are in the Wallet.
- A link never carries a search, and a signed-out visitor's shop stays after `#` (`OldWalletLinks::throughSignIn`). `/employee` and every old link keep working for good (`OldWalletLinksTest`).
- The order is `PlacesToSpend::ORDER`, said on the page; a change to one changes the other. Nothing may move a shop up without saying so. "New to you" and "Pay again" come from the person's own payments only, and never reach a shop, HR, the BID or either AI.
- Directions only for a real shop, with no referring page (`noopener noreferrer` and `no-referrer`). Demo shops stay fictional, with no real photo.
- A shop someone can't use always gives the same "isn't available" page. A payment never takes more taps than before.

### Flags and Beanstalk settings

- One switch: `App\Support\EmailDelivery::active()` (`mail.default === 'ses'`, never in a sandbox). `MAIL_MAILER` only in Beanstalk, never in a deploy file, workflow or seeder (`EmailDeployFilesTest`). `ProductionConfig` refuses other real mailers, a From outside uselocalgoods.com, and `AWS_ACCESS_KEY_ID`/`SECRET` while on SES (instance role only).
- `/employers/apply` only when `EMPLOYER_SIGNUP_ENABLED` is exactly true (`config('employer_signup.enabled')`, Beanstalk only, never in a deploy file or seeder, `EmployerSignupFlagTest`).
- `SANDBOX_ENABLED` (Beanstalk only, default off) and an SQLite PDO driver (`Sandbox::enabled()`); off = no button, every `/sandbox*` 404. never in a web request. `SandboxUserProvider`: sandbox only, `@sandbox.invalid` only, no passwords.
- `SANDBOX_STRIPE_ENABLED` (exactly `true`) + `SANDBOX_STRIPE_SECRET` (`sk_test_` only, from a separate Stripe test account; Beanstalk only, never in a deploy file or seeder). Only `SandboxStripe` reads the key, only while `Sandbox::active()`; `SandboxStripeClient` = create/retrieve/expire Checkout only, through `StripeNotices::quietlyInSandbox`. Deploy check refuses the live key as the sandbox key. Never add a webhook in the sandbox Stripe account. Live `STRIPE_*` stay blanked in a sandbox. `SANDBOX_STRIPE_PUBLISHABLE` (`pk_test_` only, read only by `SandboxStripe::publishableKey()` inside a sandbox; deploy check refuses it = `STRIPE_KEY`).
- `BID_PROGRAM_FEE_ENABLED` must be exactly `true`; never set it in a deploy file or seeder and never turn it on without Finn's say-so. Charges only in Stripe test mode (`BidProgramFee::charges()`).
- `EMPLOYER_PLATFORM_FEE_ENABLED` must be exactly `true` (unset = off, everywhere); never set it in a deploy file or seeder and never turn it on without Finn's say-so. Refused together with `PLATFORM_FEE_PERCENT` (`EmployerPlatformFee::problem`, in `ProductionConfig`). The employer fee was switched on in Stripe test mode on live on Thursday evening, 2026-11-12 (Finn's time); keep 2026-11-12 everywhere.
- _Percent fee:_ Leave it at 0 unless Finn says otherwise.
- Only `MerchantFeeSettings::change`, platform admin (`change-merchant-fee`), reason, reviewed-against id. Never set a nonzero fee on live or in a seeder (`MerchantFeeSeedTest`); tests use `Tests\Concerns\SetsMerchantFee`.
- _Demo activity:_ Safety: `DEMO_ACTIVITY_ENABLED` (default false; never set it in a deploy file or seeder, a test checks). The hook must never fail a deploy (no `set -e`, ends `exit 0`; `DemoActivityScheduleTest`).
- `CSP_ENFORCE` (Beanstalk only, never in a deploy file or seeder; `SecurityHeadersTest`): unset = enforced; exactly `false` = the same policy report-only (kill switch, a configuration change, no redeploy). `CSP_STRICT_STYLES`: the same rules; `false` allows inline styles again and only reports them.
- `App\Support\PublicJudgeLink::url()` reads `PUBLIC_JUDGE_URL` (Beanstalk only; never ask for, print or commit it).
- APP_URL = `https://uselocalgoods.com` (Beanstalk only). Never redirect `/stripe/webhook` or `/up`; keep `SESSION_DOMAIN` unset. Judge links are path-based, so old ones still work: never press New link for this.
- Reset demo: the `reset-demo` gate also needs `config('demo.reset_enabled')` (true only when APP_ENV is local/testing, no env override) and refuses whenever `app()->isProduction()`. Never add a switch that turns it on live.

### Database connection (ADR 0063)

- In production MySQL is reached only with TLS, certificate and server name checked: one place, `config/database.php`. A new connection to it copies the default one's `options` (as `HealthController` does), never its own.
- `DB_TLS` (Beanstalk only, never in a deploy file or seeder): only exactly `false` switches it off, for an emergency. Admin Home, an alert and the daily summary say so until it is removed.
- `DatabaseEncryption::problem()` runs in the deploy check before migrating and never repeats an error's own words. `database:check-connection` is read-only and must stay so.
- `CreditLedger::allocateEach`, `RosterRows::rename/remove` and `SignInEmailChanges::finish` check whose record it is themselves, after the lock: keep that when changing them.

### Database logins (ADR 0064)

- The website and scheduler run as `lg_app`: SELECT, INSERT, UPDATE, DELETE, nothing else. App code never changes a table (`DatabaseLoginsTest`); a migration does, as `lg_migrate`, only in the deploy hook. `DatabaseRights` is the one list of rights: never give a login more without Finn's say-so.
- `lg_migrate` is locked except during a deploy with migrations. Its password is only in Parameter Store, never in Beanstalk's settings, a file, a log or chat. A new deploy step that changes tables goes inside `migrate_mysql`, after `database:can-migrate`.
- Finn types every database password (`scripts/database-logins.sh`, hidden): never ask for one, and never add one as an argument.
- `database:check-connection`, `database:pending-migrations` and `database:can-migrate` only read, and must stay so.

### Alerts (ADR 0055)

- A request only writes to the local file (`AlertFile`, never throws): no database write, email or outside call for an alert there. `alerts:check` does the rest; it never calls Stripe or the AI and never writes to the ledger.
- Never put an error's message, a name, address, amount, Stripe id or URL in an alert, the file or its tables: fixed sentences, counts, times, class/file/line and route name only (`AlertsTest`).
- Only repeated app errors count toward the 6 emails a day; money and outage emails are never held back. A new urgent problem = an `AlertKind` case (with what to do) + a look in `AlertProblems` + a case in `AlertsTest`. A look that fails means "not checked", never "fixed".
- `/health` stays outside the web group, with no session, and says only its three lines. `/up` never reads the database.
- Only `AlertAddress` reads `ALERT_EMAIL`. An `AlertEmail` to exactly that address skips Outbox's login rules (reviewer, shared demo, removed), never the format or `DemoMailGuard` checks; no other email or address does (`AlertAddressTest`). A new reason an alert isn't sent = an `AlertSend` status in `NOT_SENT` + words in `outcome()`, never the address.
- `ALERT_EMAIL` is Beanstalk only, never in a deploy file, workflow or seeder (`AlertsPageTest`); never show or log it.

### Staff security (ADR 0056)

- Two-step sign-in is required for platform, BID and HR admins: only `RequiredTwoStep` decides, `RequireTwoStepSignIn` checks every request, and no setting turns it off. Shared demo logins are exempt only while every access is to an `is_demo` organization and never platform; judges and sandboxes as in the ADR. A new way to sign in must leave the code stamp to `RequiredTwoStep` (`RequiredTwoStepTest`). A page that must open before setup goes in `OPEN_ROUTES`, and only if it shows and changes nothing of the account's.
- Timeout: `StaffTimeout` + `EndStaffSessions`, 30 minutes and 12 hours from `config/staff_session.php`, never from the environment. A background GET must ask for JSON, or it counts as activity. Never store or send an unsent form: the covered page keeps it. Tests run with it off (`TestCase::$staffTimeout`); only `StaffTimeoutTest` and `staff-timeout.spec.mjs` turn it on.
- A new risky action (moves money, changes a fee or limit, gives or removes staff access) uses `Confirmation::withPassword()` and `PasswordAgain::problem()`, never inside a transaction, and a line in `TestCase::PASSWORD_AGAIN`. New recovery codes and a move to a new phone need the password and a code.
- Audit log: only `AuditLog` writes `admin_audit_events`, and only it, the page and the purge read it (`AuditLogTest`). A new staff write route goes in `AuditedRoutesTest` (recorded, or why not); a new download is recorded before the file is sent. A new action = an `AuditAction` case + `fields()`: fixed words, numbers and dates only, never a name, email, code, link, Stripe id, IP address or typed text. Money, settings and access: recorded inside the change's own transaction. Sign-in lines never block anyone. Never delete or edit a line; `audit-log:purge` removes only `isShortLived()` ones.
- A one-time event worth an email is a notice (`AlertKind::notices()`): one email, no "Fixed" one.
- Held payments are reviewed by "the BID or Local Goods", never "the BID" alone. In the FAQ never just "a person decides", except `OrganizationKind::WHO_DECIDES` (Finn's words).

### Security, email and data

- `RateLimitsTest` fails a write route that can reach Claude without a throttle.
- ADR 0050 checks, each live over routes, views or files: a new file in `public/` goes in `SensitivePathsTest::PUBLIC_FILES`; a new `{!! !!}` goes in `XssNamesTest::RAW_OUTPUT` with why no one's text reaches it; every CSV row goes through `SpreadsheetCell::safe`; a public write route needs `throttle:N,M,<route name>` (`PublicWriteRateLimitsTest`); an area route needs `auth` and the area's `role:` (`RoleRouteCoverageTest`). Keep `config/filesystems.php` local `serve` off.
- `App\Services\Email\Outbox` is the only sender. Never inside a DB transaction (throws outside production), never to `DemoMailGuard` domains (now also `sandbox.invalid`, `retired.invalid`; a sandbox refuses all mail), shared demo logins, judges or removed logins (one exception: alerts to `ALERT_EMAIL`, see Alerts). A new email = a `LocalGoodsMail` subclass + `EmailType` case (+ `EmailCategory` if optional) + HTML and `-text` views, sent through Outbox after commit.
- From `no-reply@uselocalgoods.com` (`mail.from`), Reply-To `mail.local_goods_reply_to` (hello@), set by `App\Mail\LocalGoodsMail` (never Laravel's global `reply_to`).
- A typed email address: always the `email` rule with a `max`. `PlainEmailValidator` is behind that rule everywhere, Fortify's forms included, and `Outbox` asks `PlainEmail` again before sending. A new public form with an email field goes in `TypedEmailAddressTest::publicForms`.
- `EmailHash::of()` (HMAC with APP_KEY) for addresses in rows and links: no URL we make may contain an address (`NoEmailInUrlsTest`).
- `App\Support\DemoMailGuard` (listeners on `MessageSending` and `NotificationSending` in `AppServiceProvider`, every environment, no switch) refuses any mail with a recipient on an exact domain in `config('demo.mail_blocked_domains')`. Never add uselocalgoods.com, a reviewer's domain or a suffix match. Magic links are never emailed.
- Tests that send mail use a non-reserved fake domain such as `@inbox.test`.
- Never sends email; the page shows one address only, the mailto `config('localgoods.contact_email')` under the form. Judges see it read-only (`BlockJudgeWrites` refuses the POST).
- `App\Services\PayCodes` is the only place codes change. Never log a code, never put it in a URL or JSON; `pay_code` is in `dontFlash`.
- `scripts/scan-history-for-secrets.sh` (`SecretScanScriptTest`, CI `fetch-depth: 0`): never prints a value, fails on a shallow clone. Fake values in tests must say fake / not-a-real / example, or the scan fails. Demo logins come from `php artisan demo:seed-accounts` with `DEMO_PASSWORD_*` settings (local `.env` and Beanstalk environment properties; never commit or print them).
- Sessions (ADR 0049): `database` driver, encrypted, on live (`ProductionConfig` refuses anything else). The Beanstalk console sets `SESSION_DRIVER=database` and `SESSION_ENCRYPT=true` and wins over `.ebextensions`: never set another value there (removing them is fine now that the live version's `.ebextensions` matches). `SessionRecords` stores no IP address, browser string, or user id for a sandbox. A new way to change how an account signs in must call `UserSessions::endOthers` (this browser stays, new session id) or `endAll`. Logout ends one session only, never all: demo logins are shared. Test with `Tests\Concerns\RealSessions`.
- `TrustCloudFront` believes X-Forwarded-For only with the `X-Origin-Verify` secret (`CLOUDFRONT_ORIGIN_SECRET`). Never trust proxies with `*`.
- Key and codes encrypted by Fortify with `APP_KEY` (never rotate APP_KEY: it would also break these). `demo:seed-accounts` clears the columns on the four shared logins only; no deploy step may touch the platform admin's or any other account's two-factor columns (`TwoStepSignInTest`).
- Every password input goes through `<x-password-input id autocomplete …>` inside `<x-field>` (never a bare `type="password"`; `PasswordToggleTest` scans the views). Its button is named by its visible text ("Show"/"Hide" + sr-only " password"), has `aria-controls`, no `aria-pressed` and no `aria-label` (Finn's decision), and a polite status line `{id}-visibility`. Only `type` changes. Do not pass `@error` blocks inside the component tag: use `{{ }}`.
- The page never re-posts `Confirmation::NEVER_REPOSTED` or any field containing password, secret or token.
- Privacy: outside an employee's own wallet show `Employee::initials()` or `publicLabel()` ("H.M. · #014"), never `display_name`. Admin pages name a personal contact with `User::adminLabel()` / `adminEmail()` (initials, no email); never their name anywhere (`EmployeeNamePrivacyTest`).
- The Content-Security-Policy is enforced (ADR 0050 addendum, `SecurityHeaders`): scripts from `'self'`, Stripe, or the response's nonce only (`Vite::cspNonce()`, fresh per response; `<script>` tags use it, as in `components/brand-head`). Never an inline handler (`onclick=` …), `javascript:` URL or `eval`: use a `data-` attribute and `resources/js` (`ContentSecurityPolicyTest`). Inline styles are blocked too (ADR 0057): never `style=""` or a `<style>` tag in a web view (emails keep theirs); use a class, and put a size or color known only at run time in `app.css`'s `@source inline` list. `element.style` in a script is fine. HTML stays `private` (no shared caching of a nonce). A new outside origin (script, frame, API) goes into its policy. Browser specs import `test` from `tests/e2e/csp-guard.mjs` (fails on a blocked item). Never add "secure", "guarantee" or "bank-grade"; change the list with the protection.
- Rate limits: write routes use `throttle:N,1,<route name>` (plain `throttle:N,1` shares one counter per person).
- Each has `--dry-run` and prints counts only. A new retention rule = command + entry in `DAILY_PURGES` + test + row on /privacy. `reviewers:retire` (by hand only, dry run unless `--apply`; refuses before judging ends): revokes every judge via `ReviewerLinks::revoke`; `--anonymize` (refused before `retention.reviewers_anonymize_after`) sets name `Reviewer #id`, email `reviewer-id@retired.invalid`; never the Public account's name, never deletes (feedback and adjudication votes cascade). never the Public account's name, never deletes. Ask Finn before running it with `--apply` on live.
- Never rewrite history again without Finn's say-so. The old working copy holds the old history: never push from it or pull into it. Never print the names; the runbook's script prints counts only.
- `DemoLogins::passwordSetByDeploy()` (the four shared logins and the platform admin's own login): no reset email, `ResetUserPassword` refuses, same generic answer.
- link `/invite#<id>.<token>` posted by `form[data-invite-link]`; never log the token or put it in a URL.
- Finn's decisions: judges anonymized (never deleted) from 2027-01-31; applications rolling 12 months but everything sent in 2026 goes on 2027-01-01 (the date first promised); the scheduler always runs; CloudFront access logging is off; money and audit records "kept for 7 years for accounting and fraud prevention" (no delete code). `config/retention.php` holds every period (contact months stay in `localgoods.contact_retention_months`).
- `User::sendPasswordResetNotification` skips them too; `Merchant::stripeContactEmail` never hands one to Stripe (read only when an account is created).

### Demo logins and judges

- judges are read-only: `BlockJudgeWrites` (allowlist: judge-access.store, logout, feedback.store, feedback.update) plus gates and policies; `JudgeReadOnlyTest` sweeps every write route, so any new write route must pass it. Judges can GET the BID admin, employer, employee and merchant pages ("view as", `App\Support\ViewAs`) but never `/admin/*`, which holds real reviewers' names and emails. Framework 13.35+ routes the QUERY method, which is why `BlockJudgeWrites` allows a judge GET, HEAD and OPTIONS only (`BlockJudgeWritesMethodsTest`). Judges count as the public: no fee figures for them.
- Magic links (ADR 0010, supersedes 0008's invites): judges never create accounts or set passwords. `App\Services\ReviewerLinks` makes a reusable link `/judge-access#<id>.<token>` (token after `#`, so never in logs; the page posts it). Only its hash is stored, compared with `hash_equals`. Only ever opens a judge account; judges can't log in with a password. After a new public link, update README's "For judges" link.
- Public account is shared: it sends feedback but never sees or edits past feedback (`FeedbackPolicy::update`, `/account`); `auth-forms` counts it per IP.
- `App\Support\DemoLogins` = the four shared logins (BID admin, employer, employee, merchant; platform admin and judge excluded). They can't change or reset their password (`UpdateUserPassword`, `ResetUserPassword`; `/account` shows a note). Shared demo logins can't stop or start it on the live site (`DemoLogins::mayChangeCreditSetting`: shown with a note, POST refused with `CREDITS_SETTING_LOCKED`, nothing changes); always allowed inside a sandbox.
- `role:` middleware and `RedemptionPolicy` (only bid_admin and platform_admin approve or reject).
- Never write to the adjudication tables to close it. Never add the groups together.
- Seed: Meridian (120 staff, 40 enrolled). Jordan Rivera must stay the first employee with the same 12 redemptions (fraud eval signal test and wallet demo depend on it). Reset demo clears `DemoResetter::DEMO_TABLES` only. Seed: one completed partial refund (Cold brew + tax) and one rejected request at Farragut Grind, never Jordan; tables in `DEMO_TABLES` and `EMPTY_AFTER_SEED`. one real AI call, a seeded synthetic employee (never Jordan) at Farragut Grind.
- _Where the Money Is:_ judges see no operating or money-in-hand figures.
- Personal contacts reach only the routes in `KeepPersonalContactsToAdjudication::ALLOWED_ROUTES`; everything else is 403 (`PersonalContactAccessTest`). A new page needs no change; it's refused for them automatically.

### Wording and UI

- One toast markup: `<x-toast>`. One source: `config/projections.php` (each assumption: low/base/high, unit, `source_url` or exactly "Assumption: to validate in customer discovery", note, `verified_on`).
- "Projection, not results" on every screen. No fee, revenue or interchange figures on public pages or the README (tests check).
- Wording rule: say "independent shops and services" and give one non-food example (a coffee, a haircut, a birthday card); food stays where it is accurate. `TaglineAndWordingTest` fails on the old food-only phrases. "Order to go" is the feature name and stays.
- Employer/BID fee answers use no dollar figures and say the employer fee setting through `EmployerPlatformFee::status()` (`PublicClaimsTest` bans fee + number; never edit the test, reword). Fee/revenue/profit figures only there and in the README `## Business model` section (`PublicClaimsTest`). The 3x line only via `partials/recirculation-evidence` (label, rates and ratio from `config/impact.php`, pilot line, source); README carries the same label and source in its section. Never "Local Goods creates/delivers 3x", never "guaranteed", never a measured result. Recirculation: only as the boxed "Estimate from an outside study, not measured by Local Goods", Civic Economics Indie Impact national summary, 52.3% (config `impact.recirculation`). "Roughly 3x" / "local multiplier" only with that label and source (ADR 0024); never a measured result (tests check).
- README "Where it's going" gains residential property owners funding credits, Apple Pay/Google Pay for the card, and delivery partners for Order to go, credited to feedback from Mike Maggitti, Executive Director of Downtown Visions (named in the README and roadmap with his permission, 2026-11-15; shown as feedback, never as an endorsement or partnership).
- nothing may imply the Golden Triangle BID is a partner. It must say "We have not partnered with any delivery service." and never imply a partnership or endorsement; the page never names the director or the district (the README names him, with his permission, since 2026-11-15). Keep `$` figures away from fee/revenue words (`PublicClaimsTest`). Change both together; never imply the BID endorses or partners with us.
- General information only: no rates or figures; never say Local Goods qualifies or describe the district's income level.
- Customer funds and breakage are never revenue. After changing an assumption run `php artisan projections:docs` (rewrites the marked blocks in README and `docs/finance/MODEL.md`; `BusinessModelDocsTest` fails until you do). `unspent_estimate` is display only, never in revenue, EBITDA or break-even (`BusinessModelTest`). `App\Support\Projections\BusinessModel` (pure, 72 months, P&L 48; never reads MerchantFee/PlatformFee/ledger/Stripe, nothing in `app/Services` calls it).
- Each number on the page says how it's counted; keep the code and that text in step.
- Keys: `status` (✓), `notice` (still waiting) and `error` only; never add new flash keys. Approvals end with `App\Support\PayoutOutcome::sentence()` (by payout channel; "paid" only for a sent Stripe transfer). Display only, never sends. `resources/js/toast.js` (all toast wiring; `window.LocalGoods.toast({text})`, never moves focus).
- A new action that can't be undone uses this, never `confirm()` (`NoNativeConfirmTest`). In views:. the form gets `id="{{ $c->formId() }}"`; its submit button gets `data-confirm="{{ $c->dialogId() }}"`; `<x-confirm :confirmation="$c">` goes outside any menu panel; use `:id` and `:form` suffixes when one action appears twice on a page; use `:formaction` for Deny and Reject. `AccessibilityAudit` checks the markup on every page it sweeps.
- `<x-field>` sets `aria-invalid` and `aria-describedby` (`{id}-hint`, `{id}-error`) on its one control. Never hand-write them inside `<x-field>`; `:error="false"` skips the helper (employer allocation). List only that form's own fields.
- New pages are covered automatically and must pass. every POST form has `data-busy="…"` (a test checks; logout and magic link exempt). Spinner only when motion allowed.
- `docs/accessibility.md` lists only checks that actually ran (not tested with a screen reader or a real phone). Keep it true when adding pages.
- Every body cell needs `data-label="Column"`, `data-primary` (card title) or `data-label=""` (actions). Only a short table that fits 320px may be `data-rtable="fit"`.
- Never `break-all` (a test checks). Tests that look for an email must strip `<wbr>` (`EmployeeNamePrivacyTest` does).
- Light in `@theme`, dark in the two dark blocks (keep them identical). Never reintroduce forest, cream, paper, amber, sage or the awning. Motif only in: landing route line, `<x-eyebrow>`, `.merchant-rail` on participating merchants (never on candidates).
- `.card-link` + `.stretched-link` (app.css): a card/row with exactly ONE control, a real link stretched over it. Hover in `@media (hover: hover)` only; `:active` press; focus ring round the whole card; colours only; nothing in print. Put `stretched-link` last in the link's class list (two tests match the start). everything else `inert` except live regions (`[data-toasts]`, `[data-toast-live]`, `role=status`, `role=alert`, `aria-live`; new ones must match that list). Radio `name` must not start with `lg-theme` (`PrivacyAndTermsPagesTest` scans for storage keys).
- A new view that shows a pay code, link, recovery code or key gets `print-hide` (`PrintSecretsTest`); a new page needs nothing else. Update the date when the meaning changes, not for typos.
- A new admin page must be added to a group (`AdminMenuCoverageTest`); a menu page's `<title>` and `<h1>` equal its Title Case label (old heading goes in a line under it). `/bid-admin` stays Fraud Review. Cards read stored data only, never Stripe (`AdminHomeTest`); accounts table at `/admin/accounts`.
- _Sale alert:_ the endpoint reads `latest` first and caps the list at `id <= latest`, so every sale up to `latest` is listed or counted in `more`; the script moves its cursor only over listed sales (to `latest` only when `more` > 0), never to a bare `latest`. `OrderAlertCursor` (highest id seen, never a count, plus `scope`) and its `message()`: "J.R. just bought … (to go)" / "just paid $X (in person)" only when approved; "Waiting for a person: … (never "paid")"; "Cancelled: … not owed"; "Not approved: … not owed". "Waiting for a person: … (never "paid").
- Held payments, Fraud Review, corrections, applications are never folded; a pending purchase never is.
- The counter page (ADR 0059): `/merchant/counter` alone may use the camera (`SecurityHeaders`; `NoCameraByDefault` covers every page that middleware misses), and only `counter.js` asks for it, after a press. `CounterStage` works out each step from the saved pay code; "Hand over the order" comes only from `PaymentStatus` for a saved payment, never from a script. A scan uses the typed code's routes, limits and failure counter, and never confirms by itself. The QR code holds `LG:` + the code, never a web address (`CounterPageTest`, `counter.spec.mjs`). Only `qr-reader.js` imports the QR library (one maintainer: replace it there), loaded for a scan; typing must work without it.
- Waiting payments (ADR 0059): `ReviewTimes` is the only place for the usual time and who decides; `PaymentDecisions` for "Decided recently" and open pages. `payments:remind-reviewers` (`ReviewReminders`) only reads and sends, never decides; what is due comes from the last email that went, never from a count of missed ones (`ReviewRemindersTest`: a quiet night or weekend = one email). `PaymentDecidedEmail` never names a shop, amount, outcome or reason.
- What waits for a person comes only from `WaitingForAPerson::payments()`, `refunds()` and `changes()` (count, Fraud Review, Shops, reminders, daily summary). A queue never cuts off waiting items: page them, oldest first, apart from the recent ones (`WaitingPaymentsListTest`).
- _Wallet tabs:_ keep the attribute line layout that `PayInPersonWalletTest` matches.
- A new page a sandbox must open goes in `SandboxRoutes::ALLOWED`.
- `ActivityStatus::today()` stays an array (the demo activity page needs it).
- `<x-error-summary :fields="[key => label | [label, control id]]" bag prefix :others>` is the first child of every form that can show errors (`role="alert"`, `data-error-summary`, `data-flash`).
- `/security` (`SecurityController::GROUPS`): every claim cites a file, `SecurityPageTest` checks the files exist.
- Pages: `/projection` public, district numbers only; `/business-model` and `/business-model.csv` for judge, BID admin, platform admin (personal contacts refused by their middleware).
- Phones: every `x-button` size and select is 44px; standalone links use `tap-target`; summaries and checkbox/radio rows are 44px (rules in `app.css`).
- wide tables in `.scroll-region` with `role="region" tabindex="0" aria-label`. animations only `motion-safe:`.
- Error pages in `resources/views/errors` show detail only for our own 403 reasons.

### Test conventions

- No test contacts a real outside service (ADR 0057): `tests/bootstrap.php` and `tests/e2e/global-setup.mjs` send every outside call to a stand-in, and the test or run fails. Fake the service (`fakeDcAddresses()`, `UsesFakeStripe`, `FakeClaudeClient`); never loosen the guard. The Stripe card form test runs only with sandbox keys Finn puts in the shell, never read from `.env`.
- CI (ADR 0054) runs on pushes to `main` and on pull requests only; a newer push cancels the older run, and a cancelled job never counts as green.
- `$this->seed(DatabaseSeeder::class)` shares one loaded copy per date (`Tests\Concerns\LoadsDemoDataOnce`), undone after each test. A new test of the seed or Reset demo goes in its `ALWAYS_LOADS`. "A test changed the shared demo data for good" = a test committed outside its transaction: fix that test, never the check.
- A test file that uses `DatabaseMigrations` goes in both lists in `phpunit.xml` (`TestSuitesTest`). A MySQL-only test gets `#[OnlyOnMysql]`; the MySQL CI job fails on any skipped test.
- A test about something else that clears large payments calls `highPaymentLimits()` (`Tests\Concerns\SetsPaymentLimits`) itself.
- A test that looks for a short name or word anywhere in a page's HTML uses `Tests\Concerns\IgnoresRandomCodes`: a nonce or form key can contain any few letters by chance.
- `SandboxOutOfDateTest::makeItOld` names the newest migration: update it with each new one.
- Older `*MigrationSafetyTest`s list the new tables/columns as later ones; `SandboxOutOfDateTest::makeItOld` drops them.
- Migration safety tests must insert with the query builder after rolling back (the models write `is_demo`).
- Tests: the factory never writes `role`; `role(Role)` gives the membership or `is_reviewer` (`UserFactory::roleOf()`); `TestCase::roleOf()` / `loginFor(Role)` replace `users.role` lookups. the factory gives platform/BID/HR admin logins the step-1 membership (`withoutMembership()` to skip); `actingAs()` gives any login with no membership row its role's one (`actingAsWithoutMembership()` to skip). Tests: `TestCase::signIn()` gives one (HR admin → lowest-id employer). In tests, `actingAs($judge)` gives them a link-backed session (`tests/TestCase.php`); use `be()` for one without.
- Tests: pick a row with `orderBy('id')`, never a bare `first()`, and use real ids. To check by hand: MySQL with `auto_increment_increment=7`, `--order-by=random`, and SQLite with `PRAGMA reverse_unordered_selects=ON`.
- A MySQL test that commits a competing change from a hook must check the hook ran before it can fail on anything else, or it can fail on old code for the wrong reason.
- Tests that spend seeded balances seed on a fixed date (`Tests\Concerns\SeedsOnAFixedDate`, 2026-10-24): the seed's 8-week window gives one allowance fewer once its start crosses a month. Sandbox tests run on `UsesSandboxes`'s fixed template date (2026-10-24, the clock too).
- Tests of judges during judging use `Tests\Concerns\DuringJudging` (end date a year after the test's now); `ReviewerMagicLinkTest` proves the 410 on a fixed clock.
- `Tests\Concerns\TwoTenants` (`buildTwoTenants()` after the seed; not `setUpTwoTenants`, Laravel would call that before seeding).
- Test merchants for the seeded employee use `Tests\Concerns\PlacesMerchantsInTheDistrict`.
- Test posts to covered routes send `['confirmed' => Confirmations::KEY]`. `UsesSandboxes::startSandbox()` always does.
- Tests of the dormant voting code switch the setting off in `setUp`.
- _Sandbox template and seeder:_ bump it when the template's contents change without a migration. refuses outside the template build; only `SandboxTemplateBuilder` runs it (`LiveSeedOneDistrictTest`).
- Scratch trials against real Stripe use their own `APP_KEY`/`APP_ENV` (a different `lg_instance` from Finn's local app) and delete throwaway accounts afterwards. Local trial: `stripe listen` needs `--events`.
- A stale `php -S` on port 8765 (left by a killed Playwright run) makes every e2e login fail: `pkill -f "php -S 127.0.0.1:8765"`. Live-like e2e: `E2E_MYSQL_DATABASE=e2e_<name> E2E_MYSQL_PORT=… npm run test:e2e` (empty local MySQL database, cookie sessions; drop it before a MySQL phpunit run on the same server, or the `*MigrationSafetyTest`s see its tables and fail).
- Local trial runs: `php artisan serve` doesn't pass `DB_DATABASE` to its worker, so it uses `.env`'s database. Use `php -S` from `public/` with a scratchpad SQLite instead.
- Run `npm run build` after CSS changes (`test:e2e` rebuilds only for JS). Tailwind reads only `resources/views`, `resources/js` and `app/` (`app.css` `source(none)`): class names anywhere else need their own `@source`.

### Release notes

- One date for each page, `pages_updated.*` in `config/localgoods.php` (Finn, 2026-12-31: Privacy and Terms no longer share one). `.privacy` and `.faq` are 2027-01-02 (ADR 0066); `.terms` is 2026-12-30 (ADR 0061), `.eval` and `.coming-next` too (ADR 0062); `.security` is 2026-12-28 (ADR 0058); `.who-does-what` and `.business-model` are 2026-12-30 (ADR 0061); change `PrivacyAndTermsPagesTest` with them. Before building the zip, set a page's date to the deploy day (ask Finn) only for pages whose wording changed in that deploy; leave every other page's date as it is (Finn, 2026-12-23).
- `scripts/check-advisories.sh` (everything the CI Composer job checks: `composer validate --strict`, the PHP minimum, `check-platform-reqs`, both package audits; run it before each push) also runs in that job, and both test jobs `needs` it (never add an `if:` to them; a skipped job blocks a deploy). A new advisory fails the build: patch/minor within PHP 8.4.1, ask Finn before a major.
- Platform admin's real inbox: `admin:change-email <from> <to> [--apply]`. Then set `PLATFORM_ADMIN_EMAIL` to the same address at once, or the next deploy seeds a second platform admin at the old one.

## Notes for later

- Dependabot alerts and security updates are on (GitHub settings, Finn, 2026-12-21).
- Handle returned or failed bank payments (disputes are handled, ADR 0051), and show a clear pending or failed state for employers, before enabling any bank debit or other delayed payment method. Stripe payment methods are limited to cards, Apple Pay and Google Pay on purpose (a Dashboard setting, not code; the webhook credits only on `payment_intent.succeeded`).
- `TrustCloudFront` trusts X-Forwarded-For only (`$headers`; `BehindCloudFrontTest` checks Prefix/Host/Proto/Port are ignored): never widen it. Two audit ignores in `composer.json` `config.policy.advisories.ignore-id` Check monthly whether Packagist has fixed the ranges (`composer audit --locked` with the entries removed); remove the entries once it has. Never add another ignore without Finn's say-so.
- Update laravel/tinker (3.0.2 → 3.1.0, PR #2) after the contest: Re-run the full suite and the cached boot smoke after the tinker update.
- Parked (Finn, 2026-12-10): add a services category and a dry cleaner the next time the fraud prompt/eval is unfrozen and re-evaluated (after Research Day). Needs: a `category_ticket_ranges` entry and the prompt's category list (new prompt version, fresh holdout, Finn's say-so)
- Renew `/.well-known/security.txt` before 2027-11-10.
- When real Golden Triangle merchant names are seeded from public records, update the footer in `resources/views/layouts/app.blade.php` and `tests/Feature/LandingPageTest.php` together. Until then the footer must say all businesses are fictional, and the test checks that "public records" does not appear.
- Stripe Issuing card preview: not built (ADR 0036). Don't retry without Finn's say-so; the trial is `scripts/stripe-trial-issuing.php`.
- Open balance-safety gaps: `docs/money-safety-case.md`.

## Deploy checklist

Follow these in order for every deploy. **Whenever you build a deploy zip
for Finn, repeat this checklist in your final message**, and call out the
snapshot step by name when the build says the deploy includes migrations.

1. Commit and push. `scripts/build-deploy-zip.sh` zips exactly the committed HEAD (less `tests/`) and refuses on a dirty tree, an unpushed commit, or a committed `public/build` that a clean build doesn't reproduce (fix: `npm ci`, `npm run build`, commit).
2. All four CI jobs must be green for that commit; the script checks with `gh`. Emergency only, with Finn's say-so: `--skip-ci-check "reason"` (recorded in `.deploy-log`).
3. If this deploy includes any new migration, `scripts/build-deploy-zip.sh` stops before building and names an RDS snapshot (such as `before-add-payment-limits-1a2b3c4`). Take it (RDS → local-goods-db → Actions → Take snapshot), wait until it shows Available, then type the name. It also stops when it can't tell whether there are migrations. With no one at the keyboard it prints the name and stops; `--snapshot-available <name>` continues, and Claude uses it only after Finn says that snapshot is Available. `--skip-ci-check` doesn't skip this. The answer goes in `.deploy-log`; the script can't look inside AWS.
   **With migrations, also unlock `lg_migrate`** just before the upload in step 5 (`sudo /var/app/current/scripts/database-logins.sh unlock` in Session Manager), and lock it again once the deploy is green (`… lock`). Forgetting to unlock stops the deploy; forgetting to lock breaks nothing, but weakens the protection (ADR 0064).
4. Origin lock (ADR 0018): Beanstalk must have `CLOUDFRONT_ORIGIN_SECRET`, and the CloudFront origin must send the same value as its custom header `X-Origin-Verify`. The deploy stops ("CLOUDFRONT_ORIGIN_SECRET is empty") if the secret is missing while `ORIGIN_VERIFY_ENFORCE` is on (default), and also if `APP_DEBUG` is true, `APP_ENV` isn't production or `SESSION_SECURE_COOKIE` isn't true (`app:check-production-config`). **Kill switch:** if the live site returns a bare "Forbidden" through CloudFront, set the Beanstalk environment property `ORIGIN_VERIFY_ENFORCE` to `false` (a configuration change, no redeploy), fix the header, then set it back to `true`. **A newly required setting** (a new `ProductionConfig` check) must be set in the Beanstalk console before the deploy, and any older console value of it changed: the check runs against the environment's current values, and a console value wins over `.ebextensions` (ADR 0049's deploy, 2026-12-21).
5. Upload `deploy.zip` in Elastic Beanstalk with the next version label and wait for green. Then run `scripts/mark-deployed.sh` to record the commit inside that zip in `.last-deploy-commit` and `.deploy-log` (git-ignored). After redeploying an earlier version: `scripts/mark-deployed.sh --rollback <commit> "reason"`.
6. After deploy: open https://uselocalgoods.com and check that the raw `…elasticbeanstalk.com` address returns "Forbidden", www and the old cloudfront.net address 301 to uselocalgoods.com, and a POST to `/stripe/webhook` on the old address answers 400 (not 301). Log in as each demo role, check `/eval` and `/eval/merchants`. **Never press Reset demo on the live site:** it erases the real examples made there (the in-person payment, menu orders with tax, the completed correction and any other live demo state). Reset demo is for local use only. If any demo merchant shows "Not connected to Stripe" on `/admin/reconciliation`, press "Connect demo merchants to Stripe (test mode)" (Reset demo keeps existing accounts, so usually only once). On `/admin/alerts` press "Send a sample alert" (once `ALERT_EMAIL` is set) and check https://uselocalgoods.com/health shows three lines ending in "ok". On Admin Home, the Email card should say email is on (`MAIL_MAILER=ses` is set in Beanstalk; "Off (…)" means that setting is missing: tell Finn). Press "Send a test email to me" and check it arrives. Open `/bid-admin/demo-activity`: it should say "Off" unless Finn has switched the generator on (`DEMO_ACTIVITY_ENABLED`, Beanstalk only). Open `/where-the-money-is`: the deploy recorded a solvency check. If it says Fail, tell Finn the window, merchant and amount; never write a fix to the ledger without his say-so. On `/admin/reconciliation`, if Local Goods Operating says "Not set up yet", press "Create the Local Goods Operating account (test mode)" once. Then `/where-the-money-is` shows both accounts. Only Finn sweeps on live (Review → Confirm, his own reason); never sweep for him. After a sweep, reconciliation's Local Goods Operating row should say Matches. With Stripe keys set: the employer page shows "Stripe test mode", and `/admin/reconciliation` says everything matches. As the BID admin, press "Run a collusion example" once (one AI call) and check its path line.
7. Never click New link on the live public judge or named reviewer rows.
8. Emergency only, if a staff account lost both its phone and its recovery codes: `docs/runbooks/staff-lockout.md` (Session Manager, `auth:disable-two-step <email>`, a dry run first, then `--apply`). It turns off two-step for that one account and ends its sessions; they log in with their password and set it up again.

## Database restore

- Never run `migrate:rollback` on live. Rolling back is redeploying the older version: `docs/runbooks/rollback-stripe-changes.md`.
- How to restore: `docs/runbooks/database-restore.md`. Repeat the restore drill every 6 months and record it there. No endpoint or credentials in it.

## Contest

The contest is over (judging criteria: `docs/history/milestones.md`, "Contest"). Keep accessibility (labels, contrast, keyboard use) and ethical AI (explain AI decisions, let a human override, show confidence) in mind on every screen.
