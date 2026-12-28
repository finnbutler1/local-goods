# Security

Local Goods is a **student prototype** built for a university contest. It runs
in Stripe **test mode**: no real money moves, and all people, businesses and
transactions are fictional.

- Plain-English version: https://uselocalgoods.com/security
- Detail: [docs/money-safety-case.md](docs/money-safety-case.md) and
  [docs/security-verification.md](docs/security-verification.md)

How to read this file: each control names **Where** it lives (a file) and
**Proved by** (a test). Where no test checks something, it says so.

## Reporting a problem

Email **security@uselocalgoods.com** (it forwards to me) and say what you found
and how to reproduce it. The same address is in
https://uselocalgoods.com/.well-known/security.txt. You can also use
**Report a vulnerability** on this repository's Security tab. Please don't open a
public issue for a security problem.
I'll reply within about **5 business days**. If you give me a
reasonable time to fix it before sharing it, I'll credit you if you'd like.

- Never include real personal data in a report, and don't access or change
  anyone else's data while testing.
- **Never include passwords, keys, session cookies or magic links** in a report.
  Demo passwords were shared privately and are never committed.
- **No bug bounty.** This is an unfunded prototype: thank-yous only.

## Scope

**In scope**

- The live site at https://uselocalgoods.com
- The code in this repository

**Out of scope**

- Stripe, AWS, CloudFront and other services we use (report those to them)
- Denial-of-service or volume testing
- Social engineering, phishing or physical attacks

## Controls

### Money

- **Append-only ledger.** Entries can't be edited or deleted. Where: `app/Models/CreditLedgerEntry.php`. Proved by: `LedgerTest`.
- **Solvency guard** on every money operation we decide. Where: `app/Services/Solvency/SolvencyGuard.php`. Proved by: `SolvencyGuardTest`, `SolvencyRuleTest`.
- **No overspend**, including sales tax, two purchases at once, and credits held for review. Where: `app/Services/RedemptionService.php`. Proved by: `EmployeeBalanceSafetyTest`, `MoneyGuardsTest`, `MysqlBalanceRaceTest` (two MySQL connections: orders and pay codes).
- **One-time ledger lines are written once.** The database refuses a second sale, payout, purchase, fee or gift line for the same record (ADR 0057). Where: the `once_ref` column of `credit_ledger_entries`. Proved by: `OneTimeLinesTest`, `OneTimeRulesMigrationSafetyTest`.
- **Fraud check fails closed.** An AI error or unusable reply holds the payment. Where: `app/Services/RedemptionService.php`. Proved by: `FraudGateTest` (`test_an_ai_failure_or_invalid_reply_is_a_hold_and_never_transfers`).
- **A person decides held payments.** Only a BID or platform admin, with a reason that is kept. Where: `app/Services/RedemptionReviewService.php`. Proved by: `FraudGateTest`, `RedemptionReviewTest`.
- **Payouts only after the fraud gate.** Where: `app/Services/Payments/TransferGate.php`. Proved by: `FraudGateTest` (gate shut, source scan for other transfer callers).
- **Refunds capped at the sale**, in the request and again in the ledger (ADR 0057). Where: `app/Services/Corrections/CorrectionLimits.php`, `app/Services/CreditLedger.php`. Proved by: `RedemptionRefundTest`, `EmployerRefundTest`.
- **Webhooks are signature-verified**; live-mode events and mismatched amounts are refused. Where: `app/Http/Controllers/Stripe/StripeWebhookController.php`, `app/Services/Payments/StripeWebhookHandler.php`. Proved by: `StripeWebhookTest`.
- **Credits added only on `payment_intent.succeeded`.** Where: `StripeWebhookHandler.php`. Proved by: `StripeWebhookTest`, `StripeCheckoutTest` (pending credits can't be allocated).
- **Stripe test keys only.** Live keys are refused; with no keys the app simulates. Where: `app/Support/StripeMode.php`. Proved by: `StripeFallbackTest`.
- **Fees kept apart from customer funds**, and Local Goods' own money moves to the operating account only through recorded sweeps. Where: `app/Services/Solvency/LedgerTranches.php`, `app/Services/Payments/OperatingSweeps.php`. Proved by: `LedgerTranchesTest`, `OperatingSweepTest`.
- **Card disputes and Stripe Dashboard refunds are recorded automatically**, once each, from Stripe's own records (ADR 0051, live since 2026-12-25). What can't be taken back shows as an open shortfall for the platform admin to settle. A person still answers the dispute itself in Stripe. Where: `app/Services/Payments/CardPaymentChanges.php`, `app/Services/Payments/OpenShortfalls.php`. Proved by: `DisputesTest`, `StripeDashboardChangesTest`.
- **Reconciliation with Stripe.** Where: `app/Http/Controllers/Admin/ReconciliationController.php`. Proved by: `ReconciliationTest`, `OperatingSweepReconciliationTest`.
- **BID program fee: price from the tier only, one payment per district per program year** (ADR 0044). The server sets the amount from the district's member-business count, which only the platform admin sets (every change logged with who, when, old → new and why); a unique key per district and program year means double clicks, retries and two tabs reuse one payment; the webhook records it only on a verified success whose amount, currency and details match, once. Off unless `BID_PROGRAM_FEE_ENABLED` is exactly true, Stripe test mode only; judges can't pay. Where: `app/Support/BidProgramFee.php`, `app/Services/Payments/BidProgramFees.php`, `app/Services/Districts/DistrictProgramSettings.php`. Proved by: `BidProgramFeeTest`, `BidProgramFeeChargeTest`, `DistrictProgramSettingsTest`, `MysqlBidProgramFeeLockTest`, `BidProgramFeeBooksTest`.
- **The BID program fee isn't refunded in the app; never refund it from the Stripe dashboard.** A platform admin can only write a note; reconciliation flags a dashboard refund and nothing is recorded automatically. Where: `app/Services/Payments/StripeReconciliation.php`. Proved by: `BidProgramFeeBooksTest` (`test_reconciliation_flags_a_refund_made_in_the_stripe_dashboard`), `BidProgramFeeChargeTest`.
- **Mass assignment is declared** (`$fillable` or `$guarded`) on the main money models. Where: `CreditLedgerEntry`, `CreditPurchase`, `Redemption`, `MerchantPayout`, `Correction` in `app/Models/`. Proved by: no test (checked by reading the files).

### Accounts and access

- **Role checks.** Each role opens only its own pages. Where: `app/Http/Middleware/EnsureUserHasRole.php`, `routes/web.php`. Proved by: `DemoAccountsTest` (`test_role_middleware_lets_only_listed_roles_in`).
- **Judges are read-only.** Only GET, HEAD and OPTIONS pass; QUERY and TRACE are blocked. Where: `app/Http/Middleware/BlockJudgeWrites.php`. Proved by: `BlockJudgeWritesMethodsTest`, `JudgeReadOnlyTest`.
- **Magic links are stored hashed** and end at `JUDGING_ENDS_AT`. Where: `app/Services/ReviewerLinks.php`, `app/Http/Middleware/EndReviewerSessions.php`. Proved by: `ReviewerMagicLinkTest`.
- **A new account confirms its email address** before it can buy or give credits, invite people, accept the employer terms or set up shop payouts. Stopping and removing always work. Where: `app/Http/Middleware/EnsureEmailVerified.php`. Proved by: `EmailVerificationTest`.
- **Two-step sign-in is required for staff** (platform, BID and HR admins; ADR 0056). Until it is set up only the setup page opens, and every staff session must have given a code. Optional for employees and merchants. New recovery codes and a move to a new phone need the password and a code; recovery codes are shown once; wrong codes are rate limited. No setting turns the rule off. Where: `app/Support/RequiredTwoStep.php`, `app/Http/Middleware/RequireTwoStepSignIn.php`, `app/Http/Middleware/GuardTwoStepSignIn.php`. Proved by: `RequiredTwoStepTest`, `TwoStepSignInTest`, `StaffLockoutRecoveryTest`.
- **Staff are signed out** after 30 minutes without activity and 12 hours after signing in. A half-filled form stays in the browser's page, never on the server. Where: `app/Support/StaffTimeout.php`, `app/Http/Middleware/EndStaffSessions.php`, `resources/js/staff-session.js`. Proved by: `StaffTimeoutTest`, `tests/e2e/staff-timeout.spec.mjs`.
- **The password again before the riskiest actions** (moving money, approving a correction, fees and limits, admin access, the public judge link), 5 wrong tries a minute per account. Where: `app/Support/PasswordAgain.php`. Proved by: `PasswordAgainTest`.
- **An audit log of what staff do** (ADR 0056): money, settings, access, sign-ins and downloads. Lines are never edited, and only Local Goods can read it. No password, code, key, link, card detail, name, email, IP address or typed text. Sign-ins and downloads are deleted after 12 months; the rest is kept 7 years. Where: `app/Services/Audit/AuditLog.php`, `app/Enums/AuditAction.php`. Proved by: `AuditLogTest`, `AuditedActionsTest`, `AuditedRoutesTest`, `AuditLogPageTest`.
- **Two-step secrets are encrypted** (with `APP_KEY`). Where: Fortify's storage of `two_factor_secret` and recovery codes. Proved by: `TwoStepSignInTest` (checks the stored value is not the key itself).
- **Emergency off for one account**, only through the server allowlist script. Where: `scripts/artisan-as-webapp.sh`. Proved by: `DisableTwoStepCommandTest`, `ArtisanAsWebappScriptTest`.
- **Shared demo logins** can't change their password or turn on two-step, and can't be used for a real organization or a platform admin page. Where: `app/Support/DemoLogins.php`, `app/Support/RequiredTwoStep.php`. Proved by: `AccountPasswordTest`, `TwoStepSignInTest`, `RequiredTwoStepTest`.
- **Reset demo is blocked in production**, whatever the setting. Where: `app/Providers/AppServiceProvider.php`, `config/demo.php`. Proved by: `ResetDemoTest`.
- **The demo employer's purchases are capped** per purchase. Where: `config/demo.php`. Proved by: `DemoPurchaseCapTest`.
- **Rate limits** on sign-in (5 a minute), other auth forms, redemptions, feedback and magic links. Where: `app/Providers/FortifyServiceProvider.php`, `app/Providers/AppServiceProvider.php`. Proved by: `RateLimitsTest`.

### "Try it yourself" sandboxes (ADR 0045)

Off unless `SANDBOX_ENABLED` is true (and PHP has SQLite). Each visitor gets a private copy of the demo as its own SQLite file; money moves through the real ledger, solvency and fraud code inside it only.

- **Never writes the live database.** A sandbox request runs with the default connection pointed at its own file; the session and the main cache stay on the live connection by name; nothing about sandboxes is stored in the live database (the folder is the list). Where: `app/Services/Sandbox/Sandbox.php`, `app/Http/Middleware/UseSandbox.php`. Proved by: `SandboxWalkthroughTest` (the whole checklist with a listener that fails on any write to the live connection, plus a control write that it catches).
- **Never calls the live Stripe account.** The Stripe keys are blanked for the request, so every caller takes its simulated path, and `StripeNotices::quietly` (every Stripe call passes through it) refuses while a sandbox is active. Where: `Sandbox.php`, `app/Services/Payments/StripeNotices.php`. Proved by: `SandboxWalkthroughTest` (Stripe keys set, fake gateway: zero calls).
- **Optional: real Stripe Checkout for Buy credits, on a separate Stripe test account** (ADR 0045 addendum, off by default). Only with `SANDBOX_STRIPE_ENABLED` true and an `sk_test_` `SANDBOX_STRIPE_SECRET`; only `SandboxStripe` reads that key, only inside a sandbox, and its client can only create, read back and expire a Checkout. The live site never uses it; a sandbox never uses the live keys. No webhook: the purchase is recorded in the sandbox's own file only when the saved Checkout Session says paid, with the expected amount, currency and metadata, and only once. The deploy check refuses the live key as the sandbox key. Where: `app/Services/Sandbox/SandboxStripe.php`, `app/Services/Sandbox/SandboxCheckout.php`. Proved by: `SandboxStripeCheckoutTest`, `PublicClaimsSandboxStripeOnTest`.
- **The role bar can't work on the live site.** It needs a live sandbox (404 otherwise); the sandbox guard finds users only inside a sandbox, only from its file, only with a `@sandbox.invalid` email, never by password; a forged, unsigned or ended cookie opens nothing. Sandbox pages use their own session cookie, so a live login (a judge's included) is never read there. Where: `app/Services/Sandbox/SandboxUserProvider.php`, `app/Http/Middleware/RequireSandbox.php`. Proved by: `SandboxIsolationTest`.
- **Only the money loop opens** inside a sandbox; every `/admin` page, Your account, sign-in, feedback and the evals are 404. Platform figures (fees, money in hand, Local Goods Operating, sweeps, Stripe balances) are hidden, as for judges; each role's own balances, payments, sales, payouts and impact totals are shown (`SandboxFiguresVisibleTest`). Where: `app/Services/Sandbox/SandboxRoutes.php`, `app/Support/MerchantFee.php`. Proved by: `SandboxIsolationTest`, `PublicClaimsSandboxOnTest`.
- **Live pages, commands and the scheduler never open a sandbox file**; cleanup only lists and deletes files. Proved by: `SandboxIsolationTest` (`test_live_pages_and_commands_never_open_a_sandbox_file`).
- **The template build makes no query on the live connection** and leaves Reset demo blocked in production. Where: `app/Services/Sandbox/SandboxTemplateBuilder.php`. Proved by: `SandboxTemplateTest`.
- **Limits:** 10 new sandboxes per IP per hour, 1 per browser, 50 at once, 24 hours, $5,000 per purchase; Redemption Fraud Detection 10 calls per sandbox and 100 a day across all sandboxes, after which payments are held by the existing fail-closed path (prompt and input unchanged). Where: `config/sandbox.php`, `app/Services/Sandbox/CappedClaudeClient.php`. Proved by: `SandboxLimitsTest`, `SandboxWalkthroughTest` (the AI input equals what the live signal code computes).

### Data and privacy

- **Merchants see initials only; the BID sees totals only.** Where: views and `Employee::initials()`. Proved by: `EmployeeNamePrivacyTest` (opens every page as every role).
- **Public-judge feedback** can be sent but not read or edited by other visitors. Where: `app/Policies/FeedbackPolicy.php`. Proved by: `PublicJudgeLinkTest` (`test_the_public_account_can_send_feedback_but_not_see_or_edit_it`).
- **Demo addresses can't receive mail.** Where: `app/Support/DemoMailGuard.php`. Proved by: `DemoMailGuardTest`.
- **Email goes out through Amazon SES** (ADR 0047), using the server's own AWS role, so the app holds no mail password or AWS key. Only through one sender, and only after the change it reports is saved: invites, email confirmation, password resets, replies to contact messages, application decisions and changes to the employer terms. No tracking, and no link we make contains an email address. The send log keeps the kind of email, a scrambled address and whether it went, for 90 days. Shared demo logins, judges and sandboxes never get mail, with one exception: an alert about the site goes to the one address the site owner set on the server, even if a login also uses it (ADR 0055). Where: `app/Services/Email/Outbox.php`, `app/Support/EmailDelivery.php`. Proved by: `OutboxTest`, `AlertAddressTest`, `EmailKillSwitchTest`, `EmailDeployFilesTest`, `NoEmailInUrlsTest`.
- **Sign-in sessions are kept on our server, encrypted** (ADR 0049). The browser's cookie holds only a reference number. Logging out deletes the record, so a copied cookie stops working; changing or resetting a password, or turning two-step sign-in on or off, ends the account's other logins. No IP address or browser details are stored. The deploy stops if sessions aren't in the database and encrypted. Where: `app/Services/Auth/UserSessions.php`, `app/Support/ProductionConfig.php`. Proved by: `EndedSessionsTest`, `ProductionConfigTest`.
- **Merchant records are public business information only.** Proved by: `MerchantOutputPrivacyTest`.
- **Contact page messages (new stored data).** `/contact` stores what a visitor types: name, email, organisation (optional), "I'm a…" (BID, employer, merchant, other), the message, and any `utm_source`/`utm_medium`/`utm_campaign` from the page's URL, in `contact_messages`. Why: so Local Goods can reply. No IP address or browser details are stored, the message itself is never emailed on (a reply the platform admin writes is emailed to the sender), and only the platform admin can read them (`/admin/contact`; judges, the public judge link and every other role are refused; not reachable in a sandbox). Spam guards: honeypot, a timing check, 5 messages per visitor per 10 minutes, validation. Deleted automatically after 12 months by `contact:purge` (daily, from the scheduler; prints a count only). Where: `app/Http/Controllers/ContactController.php`, `app/Console/Commands/PurgeContactMessages.php`. Proved by: `ContactPageTest`, `ContactInboxTest`, `PurgeContactMessagesTest`.
- **Employees' choice to stop receiving credits (new stored data, ADR 0046).** `employees.credits_opted_out_at` (when they stopped; empty means they receive credits) and an append-only log, `credit_opt_out_changes`: each stop or start, when, and the login that made it. No reason is asked for or stored. HR sees only "Opted out" next to initials and a staff number; the choice is never sent to Redemption Fraud Detection. Only the employee can change it (judges are refused, and so is the shared demo employee login on the live site; it works inside a sandbox); every credit allocation to an opted-out employee is refused inside the ledger's locked transaction, with nothing given or charged. Kept like the rest of the demo data (Reset demo, local only, clears it). Where: `app/Services/CreditOptOut.php`, `app/Services/CreditLedger.php`. Proved by: `CreditOptOutTest`, `MysqlCreditOptOutLockTest`, `FraudInputCreditOptOutTest`, `SandboxCreditOptOutTest`.
- **Retention runs by itself.** Every day at 03:30 DC time the scheduler deletes expired sessions and cache entries kept on the server (database or file; the cache includes IP-based rate-limit counters; the live site keeps sessions in the database), address lookups older than 30 days, contact messages and feedback older than 12 months, and merchant applications 12 months after their last step (all sent in 2026 go on 2027-01-01, as first promised). Each command has `--dry-run` and prints counts only; `retention:preview` runs them all as a dry run. Reviewer accounts are disabled and later anonymized by hand (`reviewers:retire`, never scheduled, never deletes). Money records and audit logs are not deleted (kept 7 years, stated on `/privacy`). Where: `routes/console.php`, `config/retention.php`, `app/Console/Commands/Purge*.php`, `scripts/run-scheduler.sh`. Proved by: `RetentionPurgeTest`, `PurgeApplicationsTest`, `PurgeContactMessagesTest`, `RetentionScheduleTest`, `ReviewersRetireTest`, `NoTodoOnPublicPagesTest`.
- **No file uploads.** A search of `app/`, `resources/` and `routes/` found no upload handling. Proved by: no test.
- **Logs:** Stripe failures log the call, error type and code, not payloads (`StripeSdkGateway.php`); the pay code is never flashed back to a form (`bootstrap/app.php`). Proved by: no test. Not verified beyond these two places.

### AI

- **Redemption Fraud Detection receives anonymous signals only:** no names, items, tax, fees, districts or corrections. Where: `app/Services/RedemptionService.php`, `app/Support/SignalPresenter.php`. Proved by: `FraudInputTaxTest`, `FraudInputMerchantFeeTest`, `FraudInputCorrectionsTest`, `FraudInputDistrictTest`, `FraudInputByChannelTest`.
- **Merchant Eligibility Matching receives public business information only** (name, address, category, license activity). Where: `app/Services/Eligibility/MerchantEligibilityMatcher.php`. Proved by: `MerchantEligibilityMatcherTest`.
- **Prompts frozen, evaluation data locked.** Fraud prompt `8d5e1e70`, eligibility prompt `458e8c2d`. Where: `config/eligibility.php`, `data/fraud_eval_lock.json`, `data/merchant_labels_lock.json`. Proved by: `FraudEvalTest`, `FraudCatchCountsMatchLockTest`, `MerchantLabelLockTest`, `MerchantEligibilityMatcherTest`.
- **The AI never makes the final call on a held payment.** A held payment moves only on a person's approval. Where: `TransferGate.php`, `RedemptionReviewService.php`. Proved by: `FraudGateTest`.

### Infrastructure

- **Only CloudFront can reach the server** (origin lock). Where: `app/Http/Middleware/RequireCloudFrontOrigin.php`. Proved by: `BehindCloudFrontTest`.
- **HTTPS with HSTS**, and the login cookie is Secure, HTTP-only and SameSite=Lax. Where: `app/Http/Middleware/SecurityHeaders.php`, `config/session.php`, `app/Support/ProductionConfig.php`. Proved by: `SecurityHeadersTest`, `BehindCloudFrontTest`, `ProductionConfigTest`. `config/session.php` sets `http_only` to true and `same_site` to `lax` by default, and `.ebextensions/laravel.config` sets `SESSION_SECURE_COOKIE` to true and doesn't override the other two; the deploy stops if secure isn't true (`ProductionConfig`). No test pins HTTP-only or SameSite.
- **Security headers on web pages**, and the Content-Security-Policy is **enforced** (live since 2026-12-23): the browser runs only scripts from our own site and Stripe, or ones carrying a one-time code made for that page. Styles come only from our own files; inline styles are blocked (ADR 0057). Where: `SecurityHeaders.php`. Proved by: `SecurityHeadersTest`, `ContentSecurityPolicyTest`.
- **Production forces debug off and shows generic error pages.** The deploy stops if debug is on. Where: `app/Support/ProductionConfig.php`, `resources/views/errors/`. Proved by: `ProductionConfigTest`, `ErrorPagesTest`.
- **Errors also go to the system log**, outside the app folder. Where: `config/logging.php`. Proved by: `LoggingChannelConfigTest`. The exact file on the host isn't confirmed.
- **security.txt and `/version`.** `/version` shows the deployed commit and build time only. Where: `public/.well-known/security.txt`, `app/Http/Controllers/VersionController.php`. Proved by: `SecurityTxtTest`, `VersionEndpointTest`.

### Repository and supply chain

- **The repository is public again (2026-12-26).** It was private for part of December 2026. Checked on GitHub that day (no test checks these settings): secret scanning with push protection, Dependabot alerts, private vulnerability reporting and the "Protect Main" ruleset (blocks force pushes and deletion on `main`) are on. CodeQL's default setup covers JavaScript and workflows, not PHP: it is switched on, and its newest scan was 2026-12-07. Our own workflow also scans every commit for secrets and runs `composer audit` and `npm audit`.
- **CodeQL's first scan (2026-11-11, while the repository was public) found 5 alerts**, all fixed in `1635c34` (CI permissions made read-only; a design mockup no longer builds HTML from strings). **Confirmed closed on GitHub on 2026-11-12** (checked by hand).
- **`composer audit` and `npm audit` in CI.** A new PHP advisory fails the build; the npm check covers production packages at "high" and is skipped with a warning if npm's audit endpoint doesn't answer. Both run in the Composer job, and the test jobs wait for it (since 2026-12-26). Where: `scripts/check-advisories.sh`, `.github/workflows/ci.yml`. Proved by: `CheckAdvisoriesScriptTest` and the CI run itself.
- **Every commit is scanned for secrets** on every push to `main` and every pull request. Where: `scripts/scan-history-for-secrets.sh`. Proved by: `SecretScanScriptTest`.
- **Dependabot updates are monthly.** The Nov 16 freeze has ended; security updates were applied on 2026-12-06 (below). Where: `.github/dependabot.yml`. Proved by: `DependabotConfigTest` (the config only). It still opens pull requests (checked 2026-12-26).

## Set outside the code

These live in consoles, not in this repository, so no test can check them. Names only; values are never written here.

- **`SANDBOX_STRIPE_ENABLED` and `SANDBOX_STRIPE_SECRET`** (Beanstalk only): unset = sandbox payments simulated. The key must come from a separate Stripe test account (Stripe Dashboard → Sandboxes), never the live site's; that account has no webhook endpoint. Check: the account ID shown in that sandbox differs from the live one.
- **`SANDBOX_ENABLED`** (Beanstalk only): unset = no sandboxes. Before setting it, confirm SQLite on the instance: `php -r 'var_dump(in_array("sqlite", PDO::getAvailableDrivers()));'` should print `bool(true)`.
- **Beanstalk environment properties:** `EMPLOYER_PLATFORM_FEE_ENABLED` on, `PLATFORM_FEE_PERCENT` unset, `PUBLIC_JUDGE_URL` set, `LOG_CHANNEL`, `CLOUDFRONT_ORIGIN_SECRET` set. Checked by Finn on 2026-11-12. Check: Elastic Beanstalk → Configuration → Software, then `/where-the-money-is` and the employer page.
- **CloudFront origin sends the `X-Origin-Verify` header.** Checked by Finn on 2026-11-12. Check: `scripts/security-probes.sh <raw-host>` says the raw address is 403 and the site itself loads.
- **Stripe Dashboard:** payment methods limited to card, Apple Pay and Google Pay; verified domain. Checked by Finn on 2026-11-12. Check: Stripe Dashboard → Settings → Payment methods and Payment method domains.
- **Email routing, SPF and DMARC** on the domain (DNS only; no test or probe checks them). Cloudflare Email Routing forwards `security@uselocalgoods.com`, so the domain has MX records and Cloudflare's SPF record, `v=spf1 include:_spf.mx.cloudflare.net ~all` (it was `v=spf1 -all` before). DMARC is unchanged at `p=reject`. The app's own email goes through Amazon SES, signed with DKIM; demo addresses are blocked (`DemoMailGuard`). Check: `dig +short MX uselocalgoods.com`, `dig +short TXT uselocalgoods.com` and `dig +short TXT _dmarc.uselocalgoods.com`. Pass = MX records from Cloudflare, SPF equal to the record above, DMARC with `p=reject`. MX, SPF and DMARC re-checked with these commands on 2026-12-26: they match.
- **GitHub settings** listed above. Checked by Finn on 2026-11-12, before the repository went private. Check: repository Settings → Code security, and Settings → Rules.

## Keys that must never change

**`APP_KEY` must never be rotated.** Changing it signs everyone out and makes the stored two-step secrets and recovery codes unreadable. If someone is locked out, confirm who they are outside the app first, then run `auth:disable-two-step <email>` through `scripts/artisan-as-webapp.sh` (a dry run first, then `--apply`). It clears that one account only; staff set two-step up again at their next sign-in. Every step: `docs/runbooks/staff-lockout.md`.

## Check it yourself

| Command | A pass looks like |
|---|---|
| `scripts/security-probes.sh` | `PASS` lines for the headers, `/.env` and `/.git/config` (404) and the old-host webhook (400); exit code 0. |
| `scripts/security-probes.sh <raw-host>` | Also `PASS raw Beanstalk address is 403`. Ask me for the address; it isn't published. |
| `composer audit --locked` | "No security vulnerability advisories found". |
| `scripts/check-advisories.sh` | "Both audits passed." (the PHP and the JavaScript packages). |
| `php -d memory_limit=2G vendor/bin/phpunit --filter 'SecurityTxtTest\|SecurityHeadersTest\|StripeWebhookTest\|FraudGateTest\|TwoStepSignInTest\|JudgeReadOnlyTest\|BlockJudgeWritesMethodsTest\|RateLimitsTest'` | All tests pass. |
| GitHub → Settings → Rules → "Protect Main" | Active, with force pushes and deletion blocked (checked 2026-12-26). |
| `dig +short MX uselocalgoods.com` | Cloudflare mail servers (the security address forwards through them). |

## Decided: not now

- ~~Two-step sign-in stays optional.~~ Replaced by ADR 0056 (2026-12-27): required for staff; shared demo logins stay without it and can reach only fictional demo organizations.
- **No web application firewall (WAF).** Disproportionate for a test-mode prototype.
- **Disputes aren't answered automatically.** The money side is recorded by the app; a person sends the reply in Stripe.
- **Merchant fee set to 0 during the pilot.** Fee logic is built and tested but unused (`MerchantFeeSeedTest`).

**`laravel/tinker` updated (2026-12-07),** 3.0.2 → 3.2.0. It had been held back during judging.

**Laravel framework security update (2026-11-13).** `laravel/framework` 13.33.0 → 13.42.0 (and `laravel/prompts` 0.3.24 → 0.3.27, which Composer required; nothing else) for advisory PKSA-yxbx-3c9s-cjt9 / CVE-2026-128083 (low), "Task Output Injection - Concurrency Process", affecting 13.0.0 up to 13.40.0. The app doesn't use Laravel's Concurrency feature (no `Concurrency` facade, no `config/concurrency.php`), so it was not exposed, but the CI audit (`composer audit --locked`) fails on any advisory. Full suite, `JudgeReadOnlyTest` (judges allowed GET, HEAD and OPTIONS only, `BlockJudgeWritesMethodsTest`) and the PHP-minimum checks passed.

**Security updates (2026-12-06).** Advisories published 2026-12-03/04, fixed on 2026-12-06, one commit per group:

- **Laravel and Symfony.** `laravel/framework` 13.42.0 → 13.45.0; `symfony/http-kernel` 8.1.11 → 8.1.13, `symfony/http-foundation` 8.1.11 → 8.1.13 (required by the new http-kernel), `symfony/routing` 8.1.11 → 8.1.12, `symfony/serializer` 8.1.11 → 8.1.13, `symfony/mailer` 8.1.7 → 8.1.12. Nothing else moved; Symfony was held on 8.1.x (Composer would otherwise have taken http-foundation 8.2.0). Laravel: 13 advisories (fixed in 13.43.0, and 13.44.1 for the high one), among them numeric-validation resource exhaustion (CVE-2026-142610, high), decimal-rule regex backtracking, `exists` rule bypass with integer/boolean input on MySQL, `Rule::exists()/unique()` where() values read as predicates, nested `sometimes` rules skipped, empty-array-key validation bypass, file validation bypass in `Request::all()`, email validation DoS, JSON Schema `$ref` DoS, two Blade attribute XSS issues, Markdown encoding with cached views, a mass-assignment guard bypass, and "IP Spoofing via Host Header in TrustProxies Middleware Forge/Vapor Auto-Detection". Symfony: forwarded headers in inline fragments (CVE-2026-133743), UrlGenerator host issues (CVE-2026-133746, CVE-2026-133754), Mailer `require_tls` and STARTTLS injection (CVE-2026-133751, CVE-2026-133755), Serializer CsvEncoder DoS and `#[Ignore]` with discriminator maps (CVE-2026-133761, CVE-2026-133752).
- **TrustProxies: not affected, no config change.** The flaw is in Laravel's own `TrustProxies::handle()`: a Host ending in `.on-forge.com` or `.on-vapor.com` made it trust every proxy. We replace that middleware with `TrustCloudFront` (`bootstrap/app.php`), whose `handle()` never calls the parent: it trusts only the connecting IP, and only when the `X-Origin-Verify` secret matches, and production pins the host to APP_URL (`UseAppUrl`). `BehindCloudFrontTest` and `CustomDomainTest` pass.
- **WebAuthn library.** `web-auth/webauthn-lib` 5.3.9 → 5.3.18 (nothing else moved) for six advisories fixed in 5.3.13: CBOR length allocation DoS, fake-credential decoys telling usernames apart, metadata status ignoring REVOKED, PEM attestation certificates allowing forged packed/TPM attestations, trust path skipped under the null AAGUID, and a metadata BLOB not chained to a trust anchor. It comes in through `laravel/passkeys` (required by Fortify); the app doesn't offer passkeys (`config/fortify.php`), so it was not reachable. `composer audit --locked`: no advisories.
- **npm `ws`.** `ws` 8.22.0 → 8.23.1 (GHSA-37g9-w4hg-h9qr, high: memory exhaustion through unbounded automatic pong replies). It comes in only through `@laravel/multiplex` → `ink`, a terminal tool, not the browser bundle (the rebuild after the fix gave the same asset files as a build made before it). Nothing else in `package-lock.json` changed. `npm audit --omit=dev --audit-level=high`: 0 vulnerabilities.
- **Checks.** `composer validate --strict`, `composer why-not --locked php 8.4.1` (nothing blocks) and `composer check-platform-reqs --lock` pass. Full suite: everything that passed on the old versions still passes. Tests that failed on both old and new versions only because of the date (past the judging end date, 2026-11-30, and six sandbox tests) were made date-independent the same day; the full suite then passed with no date override.

**Passkey libraries patched, not removed (2026-12-07).** On 2026-12-05 `composer audit --locked` began failing on 13 advisories in two libraries under the passkey code: `spomky-labs/cbor-php` (1, fixed in 3.4.3: multi-dimensional array tags 40/1040 exhausting memory) and `spomky-labs/pki-framework` (12, fixed in 1.6.4: distinguished-name comparison and name-constraint evasion, path building and certificate-policy work without a cap, super-linear ASN.1 number and PEM parsing, unsigned outer certificate fields, BER end-of-contents confusion, a TypeError on a negative RC2 version, and weak EC curves/RSA exponent 1 not refusable). Both come in through `laravel/fortify` → `laravel/passkeys` → `web-auth/webauthn-lib`.

- **Why not removed.** The app doesn't use passkeys: no code, route, view, migration or test does, no passkey table exists, and `Features::passkeys()` is not in `config/fortify.php`, so Fortify registers no passkey routes. But every Fortify release since 1.37.0 (up to 1.44.0) requires `laravel/passkeys`, and Fortify's service provider calls it on every boot, so it can't be removed without going back to Fortify 1.36.2 and changing sign-in. We patched instead.
- **What moved.** `spomky-labs/cbor-php` 3.4.2 → 3.4.3 and `spomky-labs/pki-framework` 1.6.3 → 1.6.4, patch releases only (Composer would have taken cbor-php 3.5.0; held on 3.4.x). Nothing else moved; Fortify, two-step sign-in and every other sign-in package are unchanged. The advisories were not reachable while passkeys are off.
- **Checks.** `composer audit --locked`: no advisories. `npm audit --omit=dev --audit-level=high`: 0 vulnerabilities. `composer validate --strict`, `composer why-not --locked php 8.4.1` (nothing blocks) and `composer check-platform-reqs --lock` pass. Full suite: 2,166 tests, 2,143 passed, 23 skipped, none failed; the two-step sign-in, sign-in, password and judge tests (251) all passed with none skipped.

**Laravel 13.46.0 and two wrong advisory ranges (2026-12-10).** On 2026-12-09 `composer audit --locked` began failing on six `laravel/framework` advisories, all fixed in 13.46.0: an open-redirect bypass in `RedirectResponse::enforceSameOrigin()` (GHSA-fm9p-5jp3-v552), unescaped Vite asset-tag attributes with a trusted X-Forwarded-Prefix (GHSA-ghf7-h74p-xxrm), unvalidated X-Forwarded-Prefix in generated URLs and password-reset mail (GHSA-584h-q53v-xhgf), non-path X-Forwarded-Prefix values accepted by TrustProxies (GHSA-mgcq-m6gm-6rf9), memory exhaustion in validation messages for wildcard array keys (GHSA-95r9-r7qm-3h5q), and operator injection in two-argument `whereRelation()`, `wherePivot()` and `whereNot()` (GHSA-4829-mfp9-g3rr).

- **What moved.** `laravel/framework` 13.45.0 → 13.46.0, nothing else (Composer resolved it alone; `--with-dependencies` would have moved 39 packages).
- **Our exposure.** None of the six reached us. `TrustCloudFront` trusts only X-Forwarded-For, so X-Forwarded-Prefix, -Host, -Proto and -Port are ignored even from CloudFront; it now says so in its `$headers` property, and `BehindCloudFrontTest` sends forged ones and checks nothing changes. Production also pins every URL to APP_URL (`UseAppUrl`). CloudFront's origin request policy (`AllViewerExceptHostHeader`, docs/STRIPE.md) likely forwards a visitor's X-Forwarded-Prefix, which is why it must stay untrusted. The app never calls `enforceSameOrigin()`, `whereRelation()`, `wherePivot()` or `whereNot()`, and no redirect takes its address from request input.
- **Two ignored advisories, with evidence.** PKSA-4hy6-m98j-dz9f ("Unauthorized Data Destruction", CVE-2026-114508) and PKSA-8qx3-n5y5-vvnd ("File Validation Bypass", CVE-2025-27515) also showed. Their GitHub advisories give `>=12.45.0, <13.27.0` (GHSA-5wcm-3v2w-8362, fixed in 13.27.0) and `<11.44.1` / `>=12, <12.1.1` (GHSA-78fx-h6xr-vch4), so no 13.x release from 13.27.0 on is affected. Packagist's copies join the bounds with `|` (or) instead of `,` (and), so they match every release and Composer even refused to install 13.46.0. Both IDs are ignored in `composer.json` (`config.policy.advisories.ignore-id`) with that reason, approved by Finn; we check monthly and remove them once Packagist fixes the ranges.
- **Checks.** `composer audit --locked`: no advisories apart from the two ignored. `composer validate --strict`, `composer why-not --locked php 8.4.1` and `composer check-platform-reqs --lock` pass; PHP minimum unchanged.

## Still open

What will be added before real money: [docs/before-real-money.md](docs/before-real-money.md).

| Gap | Why | What would trigger a fix | Cost |
|---|---|---|---|
| No independent penetration test | Nobody outside the project has tried to break it | Before real money or real users | Cost not checked |
| Returned bank payments not handled | Bank debits are switched off; test mode only | Before any delayed payment method | No added cost |
| Rate limits count per server | One server, cache-based; counts restart on deploy | A second server | No added cost |
| Sandboxes live on one server's disk | One instance; a redeploy deletes them | A second server | No added cost |
| No database-level guard on negative balances | The check is in application code, inside the locked transaction | Before live money | No added cost |
| Two-step is optional for employees and merchants | They can't change money or access for anyone else | Before live money, for merchants | No added cost |
| The audit log can be changed by someone with direct database access | The app itself never edits a line | More than one person with database access | Not checked |
| No edge firewall (WAF) | See "Decided" | Real traffic or abuse | Cost not checked; AWS lists WAF pricing at https://aws.amazon.com/waf/pricing/ |
| Changes go straight to `main`; CI passing isn't a required check in the ruleset | One-person project | More contributors, or before live money | Free (a ruleset setting) |
| Not probed | Email routing, SPF, DMARC and GitHub settings rest on manual checks | Any DNS or settings change | Free |

## Last updated

2026-12-28 (money rules in more places, inline styles blocked, ADR 0057)

2026-12-27 (staff security, ADR 0056)

2026-12-26 (content policy enforced, card disputes recorded, repository public; email, sessions and `laravel/tinker` brought up to date)
