# Milestone history

Moved from `CLAUDE.md` on 2026-12-18, unchanged, newest first. These are notes as they were written: a later milestone can replace an earlier one, and "not deployed" means at the time of writing. Standing rules are in [CLAUDE.md](../../CLAUDE.md).

**Explore home and shop pages (ADR 0066, Release A, 2027-01-01) — on the branch `explore-home`, not merged, pushed or deployed.**
No migration. `PrivatePages`, `OldWalletLinks`, `PlacesToSpend`, `PayPage`, `PrivateStartSession`, `ExploreController`, `ShopPageController`, `PayController`,
`explore.js`, `old-links.js`, `.platform/nginx/conf.d/private-pages.conf` and `elasticbeanstalk/private-pages.conf`. Tests: `PrivatePagesTest`, `OldWalletLinksTest`,
`ExplorePagesTest`, `explore.spec.mjs`, `tests/webserver/private-pages.mjs`. 
Taps, before → after: in person at a recent shop 3 → 3, at any other shop 6 → 4, a menu order from the list 3 → 3 (from the form, or now Pay, 5 → 5), the live code and the balance 0 → 0.
Server time locally: 33 ms → 17 to 24 ms; page size zipped 17 KB → 10 to 12 KB.
Pitfalls: nginx logs a request in the location where it ends, so a rule on the page's own address does nothing once `try_files` has sent it to `index.php`;
nginx's error log names the whole request and can't be given a format, so it is off for these pages and the access log carries the status instead;
Laravel keeps the last page and the page asked for before signing in in the session.
Added before the merge (ADR 0066 addendum): shops first on Explore, the Map button beside the count, both server logs written in Beanstalk's own formats, the print width of the merchant dashboard.
With 100 shops: 18 → 32 ms on the server, 12 → 20 KB zipped, at most 17 ms a letter on a four times slower processor.
More pitfalls: a screen-reader-only (`sr-only`) text inside a row that slides sideways makes the whole page wider unless the row is `relative`; the print rule for `.tabular` keeps text on
one line, so that class goes on an amount, never on a sentence; `summary` has its own padding on phones, which utilities don't override.

**Tax tools for employers (ADR 0065, all 5 steps, 2026-12-31) — deployed in `5030a22` (`.deploy-log`).**
Branch `employer-tax-tools`. The full suite also passes with the clock at January 2, 2027. Migration `2027_01_04_000001_add_payroll_tax_records` (four columns, one table). `PayrollTax`,
`app/Services/Payroll/` (`PayrollPeriod`, `PayrollFile`, `PayrollYear`, `GiftTax`, `PayrollCorrections`, `PayrollNumbers`, `PaycheckNote`),
`payroll-numbers:purge`, template content version 6. Tests: `Payroll*Test`, `PurgePayrollNumbersTest`, `FraudInputPayrollTaxTest`,
`payroll-tax.spec.mjs`. Pitfalls: `space-y-*` adds a margin under each block, so a print rule has to set both sides; the sandbox line and footer
must print on the tax sheet (`data-one-notice` is for impact reports only, `PrintStylesheetTest`); on one MySQL server with several test databases the older `*MigrationSafetyTest`s see each other's tables and fail.

**Two database logins (ADR 0064, 2026-12-30) — deployed in `7f445f0` (2026-12-31, `.deploy-log`).**
No migration. `DatabaseRights`, `scripts/database-logins.sh`, `database:pending-migrations`, `database:can-migrate`,
`AlertKind::DatabaseLoginTooStrong`, `migrate_mysql` in the deploy hook. Tests: `DatabaseLoginsTest`, and the MySQL CI job runs as
`lg_app` through `Tests\Support\DatabaseLoginConnection`. Pitfall: `SHOW GRANTS` alone doesn't list what a role gives, so the
login's active role is named in the question (`USING`).

**Encrypted database connection (ADR 0063, 2026-12-30) — deployed in `0fb83e2` (2026-12-31 UTC, `.deploy-log`).**
No migration. `DatabaseEncryption`, `database:check-connection`, `AlertKind::DatabaseNotEncrypted`, `resources/certs/rds-us-east-1.crt`,
`UnlimitedQueryScanTest`. Tests: `DatabaseEncryptionTest`. Pitfall: a test that points `database.default` at another connection must put
it back before `RefreshDatabase` rolls back, or every later test in the run fails.

**Residential buildings (ADR 0062, all 8 steps, 2026-12-30) — deployed in `ba47ac5` (2026-12-30, `.deploy-log`).**
Branch `step-13-buildings`. Migration `2027_01_03_000001_add_buildings` (four columns on `employers`). `OrganizationKind`, `BuildingGifts`,
`ReturnedCredit`, `AllBuildings`, `PaidToShops`, `ResidentMonth`, `SandboxBuildingsSeeder` (template content version 5), sandbox roles
`building_manager` and `resident`. Tests: `BuildingPagesTest`, `BuildingReportTest`, `NosyBuildingManagerTest`, `ResidentWalletTest`,
`MovingOutTest`, `SandboxBuildingsTest`, `FraudInputBuildingTest`, `buildings.spec.mjs`. Pitfalls: a new section in the wallet must go inside
`.wallet-top`, or the wide-screen grid squashes it at the bottom ("Pay in person again" had been there since ADR 0059); a login written
through the `User` model gets its marker password hashed, so the seeder writes it with the query builder.

**Repeat last month, people from a file, Billing and the written answers (ADR 0061, steps 4 to 8, 2026-12-30) — deployed in `cd997fc` (2026-12-30, `.deploy-log`).**
Branch `easier-months`, no further migration. `MonthlyGifts`, `CreditLedger::allocateEach`, `app/Services/Roster/` (`ListFile`, `NameMatch`,
`ListUpload`, `ListInvites`), `invite-emails:purge`, `EmployerBilling`, `credits:count-locked-out`, sandbox template content version 4.
Tests: `MonthlyGiftsTest`, `MysqlMonthlyGiftsRaceTest` (two processes), `ListUploadTest`, `EmployerBillingTest`,
`CountLockedOutCreditsTest`, `SandboxEasierMonthsTest`, `easier-months.spec.mjs`. Pitfall: `Collection::map(intval(...))` passes the key
as the number base, so ids sent as text became 0.

**Leaving, a sign-in that is the person's own, and groups (ADR 0061, steps 1 to 3 of 8, 2026-12-30) — deployed in `cd997fc` (2026-12-30, `.deploy-log`).**
Branch `easier-months`. Migration `2027_01_02_000001_add_employer_months` (empty columns, three empty tables). `EmployeeLeaving`,
`EmployeeCantReceive`, `SignInEmail` (where a link may go), `ResetAccountProvider`, `SignInEmailChanges`, `PaymentProof`,
`EmployeeGroups`, `/account/sign-in-email`, `/sign-in-move`, `/admin/sign-in-moves`, `/employer/groups`, `sign-in-email-changes:purge`.
Tests: `EmployeeLeavingTest`, `OldWorkMailboxTest` (plays a former employer), `SignInEmailTest`, `SignInMoveByLocalGoodsTest`,
`EmployeeGroupsTest`, `GroupsStayPrivateTest`, `FraudInputLeavingTest`, `leaving-and-groups.spec.mjs`. Pitfall: an invite for a wallet
that already has a login used to compare addresses, which told HR whether the person had moved. Left: Repeat last month, CSV
upload, Billing, FAQ and Terms, the Impact label.

**Impact reports, after Finn read the samples (ADR 0060, 2026-12-29) — deployed in `cac0790` (2026-12-30 UTC, `.deploy-log`).**
`DistrictSpending` (the BID's report follows the employer's rules below 3 employers), "Other" always two kinds of shop, "Came back in
this period", titles and a summary sentence, one demo notice, the logo in print, a more realistic sandbox, employer terms version
2026-12-29. Pitfall: a quarter could leave one kind of shop alone in "Other" when another month had none of it. Tests: two more in
`NosyHrAdminTest` (the BID's report next to an employer's own; "Other"), `SandboxEarlierMonthsTest`, `EmployerTermsGateTest`.

**Impact reports, finished (ADR 0060, 2026-12-29) — deployed in `cac0790` (2026-12-30 UTC, `.deploy-log`).**
`EmployerSpending` (at most one update a day, after 5 more people, one behind), `Period`, `Report`, `EmployerReport`,
`DistrictReport`, `ShopReport`, `SendsReports`, `reports/show.blade.php`, `SandboxEarlierMonthsSeeder` (template content version 3).
Tests: `EmployerSpendingTest`, `EmployerReportTest`, `DistrictReportTest`, `ShopReportTest`, `reports.spec.mjs`; `NosyHrAdminTest` now
also reloads everything after each payment for a month. Pitfall: Carbon's `max()` returns the other date itself, so changing the
result changed the month (the solvency check caught it in the sandbox seed).

**Impact reports, commits 1 to 6 of 11 (ADR 0060, 2026-12-29) — deployed in `cac0790` (2026-12-30 UTC, `.deploy-log`).**
Branch `impact-reports`, no migration. `Measures`, `AddingUp`, `reports:check` (on the live list), `SmallGroups`. Today's pages
and CSVs moved onto `Measures`; employee balances left the employer page. Also: a line under the pay code's QR, waiting name and
address changes in their own section of Shops, and the FAQ on who decides held payments. Tests: `MeasuresTest`,
`OneSetOfNumbersTest`, `NosyHrAdminTest`. Left: the three reports, print styles, sandbox history, policy wording.

**Faster checkout and clear payment status (ADR 0059, 2026-12-29) — deployed in `1a9fe6f` (2026-12-29, `.deploy-log`).**
Branch `faster-checkout`. Migration `2026_12_31_000001_add_pay_code_timings` (three empty columns on `pay_codes`).
`PaymentStatus` (every status, never why it waited), `PayCodeQr`, `CounterStage` with `/merchant/counter`, `counter.js` and
`qr-reader.js` (the only file that knows the QR library), `NoCameraByDefault`, "Pay in person again at", `payments:timings`,
`ReviewTimes`, `PaymentDecisions` with `decisions.js`, `ReviewReminders` with `payments:remind-reviewers`, `DecisionEmails`.
Fraud Review's own list of waiting payments (`WaitingForAPerson::payments`, `WaitingPaymentsListTest`): old ones fell off the newest 25.
Tests: `CounterPageTest`, `WhyItWaitedIsHiddenTest`, `PaymentTimingsTest`, `PayCodeTimingsMigrationSafetyTest`, `ReviewTimesTest`,
`ReviewRemindersTest`, and `counter`, `counter-sandbox`, `payment-status` and `checkout-timing` (opt-in) in `tests/e2e`.

**A stricter merchant application, steps 5 to 7 (ADR 0058, 2026-12-28) — deployed in `2d33738` (2026-12-29 UTC).**
Same branch, no further migration. `ShopStatus` (suspend, reopen, close, pause payouts) and `ShopNotTakingSales`, with
`/bid-admin/shops`; `ShopChanges` with `/merchant/details`; `applications:purge` keeps a joined shop's application 7 years
after it leaves, and older promises win. Tests: `ShopStatusTest` (the worked example), `MysqlShopSuspendRaceTest`,
`ShopChangesTest`, `LegalNamePrivacyTest`, `NothingNewReachesTheAiTest`, `ApplicationToFirstSaleTest`, `PurgeApplicationsTest`.

**A stricter merchant application, steps 1 to 4 of 7 (ADR 0058, 2026-12-28) — deployed in `2d33738` (2026-12-29 UTC).**
Branch `merchant-application-checks`. Migration `2026_12_30_000001_add_merchant_checks` (additive). `ApplicantAnswers`,
`SignedStatement`, `ApplicationEmailConfirmation`; `App\Services\Districts\Checks\` (`ApplicationChecks`, `DcLicences`,
`Duplicates`, `ReviewChecklist`); `ShopConfirmations` with `/admin/shop-checks`, `AlertKind::ShopToConfirm` and the pause in
`MerchantPayouts::sendOne`. The Stripe trial said no twice: we can't read the business name a shop registers.
Tests: `ShopAnswersTest`, `ApplicationChecksTest`, `ShopChecksTest`, `merchant-application.spec.mjs`. Left: steps 5 to 7.

**`applications:check-unfinished` allowed on live (2026-12-28) — deployed in `2d33738` (2026-12-29 UTC).**
Live refused it: it was missing from `scripts/artisan-as-webapp.sh`. `ArtisanAsWebappScriptTest` now sorts every command of
ours into that list or `NOT_BY_HAND_ON_LIVE`, and runs each one our documents show through the script. No migration.

**Package updates and one rule for typed email addresses (2026-12-28) — deployed in `b208a1a` (2026-12-28).**
email-validator 4.0.5 → 4.0.7, commonmark 2.11.1 → 2.12.0, nette/utils 4.1.6 → 4.1.7. `PlainEmail`, `PlainEmailValidator`
(bound in `AppServiceProvider`), `SignInRequest` (a longest address on sign-in), and a check in `Outbox`.
Tests: `TypedEmailAddressTest`. No migration.

**A shop finishes joining after its application is deleted (ADR 0031 addendum, 2026-12-28) — deployed in `b208a1a` (2026-12-28).**
Branch `shops-finish-after-deletion`. `MerchantApplications::goLiveIfReady` goes by the merchant (`Merchant::isSettingUp()`),
not the application's row; the merchant page and `/apply/status` match. `applications:check-unfinished` (read-only counts).
Tests: `ShopFinishesAfterDeletionTest`. No migration.

**Money rules in more places, and no inline styles (ADR 0057, 2026-12-28) — deployed in `04566e2` (2026-12-28).**
`StripeWebhookHandler` (a clash that isn't the same event answers 503, `StripeMessageStuck` alert), Stripe limits 20 s / 5 s,
`once_ref` and three unique rules (migration `2026_12_29_000001`, adds only, stops if it finds a repeat), the refund cap in
`CreditLedger::refundRedemption`, the deploy check on `ANTHROPIC_MODEL`, strict styles (`CSP_STRICT_STYLES`). Tests:
`OneTimeLinesTest`, `OneTimeRulesMigrationSafetyTest`, `MysqlBalanceRaceTest`, `OutsideServicesTest`,
`ContentSecurityPolicyTest`. What waits for real money: `docs/before-real-money.md`.

**Staff security (ADR 0056, 2026-12-27) — deployed in `5edd24f` (2026-12-28).**
Branch `staff-security`. `RequiredTwoStep`/`RequireTwoStepSignIn` (staff need two-step; a stamp in the session says who
gave a code), `StaffTimeout`/`EndStaffSessions`/`staff-session.js` (30 minutes, 12 hours, warning, covered page),
`PasswordAgain` with `Confirmation::withPassword`, `AuditLog` with `AuditAction` (`admin_audit_events`, `/admin/audit-log`,
`audit-log:purge`), three notice kinds in `AlertKind`. Runbook: `docs/runbooks/staff-lockout.md`. Tests:
`RequiredTwoStepTest`, `StaffLockoutRecoveryTest`, `StaffTimeoutTest`, `PasswordAgainTest`, `AuditLogTest`,
`AuditedActionsTest`, `AuditedRoutesTest`, `AuditLogPageTest`, `AlertsTest`, and `tests/e2e/two-step-setup.spec.mjs` and
`staff-timeout.spec.mjs`. Migration `2026_12_28_000001`.

**Alerts reach the owner's address (ADR 0055 addendum, 2026-12-27) — deployed in `19d5bba` (2026-12-27).**
On live `ALERT_EMAIL` also belonged to an old reviewer login, so `Outbox` refused every alert. `AlertAddress` is the only
reader of the setting; `Outbox::isOwnersAlert` lets an `AlertEmail` to exactly that address skip the login rules. New
results on `alert_emails.status` (`refused`, `service_failed`; `AlertSend::NOT_SENT`). `/health` starts at "not sent yet".
Tests: `AlertAddressTest`. No migration.

**Alerts (ADR 0055, 2026-12-26) — deployed in `56111fe` (2026-12-26).**
Branch `alerts`. Requests only write to a size-limited local file (`AlertFile`); `alerts:check` every five minutes saves
the counts (`ErrorCounts`), looks for problems (`AlertProblems`, 11 kinds in `AlertKind`) and sends (`AlertSender`,
`AlertWriter`, `DailySummary`). `/health` for UptimeRobot, `/admin/alerts` with a sample button, `alerts:purge`. AWS and
UptimeRobot are set up by hand: `docs/runbooks/aws-alerts.md`. Tests: `AlertsTest`, `AlertFileTest`, `HealthPageTest`,
`AlertsPageTest`, `PurgeAlertsTest`, `AlertsMigrationSafetyTest`, `MysqlAlertSendRaceTest`. Migration `2026_12_27_000001`.

**A dollar limit on automatic payments (ADR 0053, 2026-12-26) — built, not deployed.**
Branch `automatic-payment-limit`. After the AI's answer, `AutomaticPaymentLimit` makes a payment over $50, or over $75
for one employee in 24 hours, wait for a person; `TransferGate` checks it again. `/admin/payment-limits` for the platform
admin. On live the count found 9 of 126 AI-cleared payments (7.1%), at most 2 in a day, all from demo spending. Demo
activity makes at most one over-limit payment a day, none while three or more wait. The deploy build now stops until the RDS snapshot is named.
Tests: `PaymentLimitTest`, `PaymentLimitSettingsTest`, `PaymentLimitWordingTest`, `FraudInputPaymentLimitTest`,
`MysqlPaymentLimitRaceTest`, `SqlitePaymentLimitRaceTest`. Migration `2026_12_26_000001`.

**Forms sent twice do their work once (ADR 0052, 2026-12-25) — deployed in `0f2355c` (2026-12-25).**
Branch `double-submit-protection`. One-time key per form (`FormKey`, `FormSubmissions::once`, table `form_submissions`),
27 forms; results in `FormResults` and `RecordResults`; decisions use the record itself (`isRepeat`/`isRepeatOf`);
`PublicForms` for visitors with no session; `purchases:check-references` (read-only) for older shared references.
Tests: `DoubleSubmitTest`, `DoubleSubmitRecordsTest`, `FormKeyTest`, `PublicFormsWithoutASessionTest`,
`SandboxDoubleSubmitTest`, `WriteRoutesDoneOnceTest`, `MysqlDoubleSubmitRaceTest`, `tests/e2e/form-sent-twice.spec.mjs`.
Parallel requests against a scratch MySQL server: five copies of one form at once made one order, gift or purchase; two
fresh identical forms made two, with two fraud checks for the two orders. Migration `2026_12_25_000001`.

**Money changed in the Stripe Dashboard (ADR 0051, 2026-12-24) — deployed in `ea86c3c` (2026-12-25).**
Branch `stripe-dashboard-changes`. Refunds, disputes and reversals not made by the app are booked once each by
Stripe's own movement id (`CardPaymentChanges`, `TransferReversals`); what can't be taken back is an open shortfall
(Collect or Cover). Pay again, blocked payments without test keys, `StripeCredits` for employers that also have
simulated credits. Step 6: reconciliation by name with `complete`, `money:daily-check` with a card and warning on
Admin Home, `/stripe-changes` with Record from Stripe, `PurchaseStory` for employers. Tests: `StripeDashboardChangesTest`
(the original gap tests), `StripeChangesPageTest`, `DailyMoneyCheckTest`, `PurchaseStoryTest`, `tests/e2e/stripe-changes.spec.mjs`.
Migrations `2026_12_23_000001`, `2026_12_24_000001`. Run against Stripe's test mode on 2026-12-24: all 14 cases passed.
The deploy check also requires `STRIPE_CONNECT_WEBHOOK_SECRET`.

**CSP enforced (ADR 0050 addendum, 2026-12-21) — deployed in `1f6586d` (2026-12-23).**
`SecurityHeaders` sends `Content-Security-Policy` (scripts: `'self'`, Stripe, a fresh nonce per response;
no `'unsafe-inline'` scripts; `upgrade-insecure-requests` over HTTPS) plus a report-only copy with no
inline styles. Stripe origins from Stripe's security guide (`*.js.stripe.com`, `checkout.stripe.com`
added). Three `onfocus` handlers moved to `data-select-on-focus` in `app.js`. Live HTML checked
uncached (`no-cache, private`, CloudFront miss). Kill switch `CSP_ENFORCE=false` (Beanstalk).
Tests: `ContentSecurityPolicyTest`, `SecurityHeadersTest`, `tests/e2e/csp-guard.mjs` on every browser
spec plus `csp.spec.mjs` (opt-in sandbox Stripe Checkout with `E2E_SANDBOX_STRIPE_*` test keys).
/security rows for ADR 0050's checks and the enforced policy. No migration.

**Laravel Fortify advisories (2026-12-21) — deployed in `f34be20` and checked on live (Finn).**
`composer audit --locked` failed on PKSA-xnd2-hds3-4npr (sign-in timing) and PKSA-z1cq-bhzt-f8td
(sign-in limit dodged by writing the email another way). laravel/fortify 1.41.0 → 1.45.0, laravel/passkeys
0.2.1 → 0.3.1 (required; passkeys stay off); `composer.json` and PHP 8.4.1 unchanged. Our own `login`
limiter now counts per matched account (5 a minute, clears within a minute) and per IP address (10 a
minute), both applying (`LoginThrottleTest`; the MySQL collation case runs in the MySQL CI job).
Fortify also limits password confirmation to 6 a minute. TRANSPARENCY.md has the entry. No migration.

**ADR 0050: security check of 11 common attacks on AI-built apps — code and tests done
(2026-12-21), deployed in `f34be20` (2026-12-21).** No migration, no snapshot needed. No fraud prompt or input, eligibility
prompt or input, eval data, holdout, lock or money-rule change. All 11 already blocked; each has a test
that tries it (`PersonalRecordIdorTest`, `RoleRouteCoverageTest`, `BrowserSecretsTest`,
`XssNamesTest`, `SpreadsheetCellTest`, `PriceTamperingTest`, `BadNumbersTest`, `SkipPaymentTest`,
`SensitivePathsTest`, `DatabaseExposureTest`, `PromptInjectionTest`, `PublicWriteRateLimitsTest`).

- Hardening: `App\Support\SpreadsheetCell` for every CSV export; local disk `serve` off (no
  `/storage/{path}` routes); the deploy zip also refuses backups, dumps, nested env files, `auth.json`.
- Next: enforce the CSP (exact policy in the ADR); AWS WAF rate rule on the pilot checklist (about
  $6–7 a month).

**ADR 0049 (readiness step 4, audit HIGH): logout and password changes end old logins — code done
(2026-12-20), deployed in `1dc19af` (2026-12-21) and checked on live (Finn, 2026-12-21: demo logins sign in and out, Try it yourself works, the email test arrived, and an old session cookie replayed after logout lands on the sign-in page).** No migration, no snapshot needed. Signs everyone out once (except "Keep me
signed in"). No fraud prompt or input, eligibility prompt or input, eval data, holdout, lock, money,
Stripe, fee or email change.

- `.ebextensions`: `SESSION_DRIVER: database`, `SESSION_ENCRYPT: "true"`; `ProductionConfig` refuses
  anything else. The Beanstalk console sets both too (it had `SESSION_DRIVER=file`, and the deploy
  check refused the old values until both were set there first); a console value wins over
  `.ebextensions`.
- `SessionRecords` (the driver: no IP address or browser string, no user id on sandbox rows) and
  `UserSessions` (`endOthers`, `endAll`), called from listeners in `AppServiceProvider`,
  `OtherDevicesController`, `auth:disable-two-step` and `DemoAccountSeeder` (changed password only).
- Not `Auth::login()` to renew the session: its Login listener counts a visit and forgets the chosen
  membership.
- Tests: `EndedSessionsTest` with `Tests\Concerns\RealSessions` and `Tests\Support\TestBrowser`
  (separate browsers with real cookies); `tests/e2e/ended-sessions.spec.mjs`.

**Audit HIGH "restore never tried": done (2026-12-19).** Docs only. Point-in-time restore of
`local-goods-db` to a new instance: available in about 7 minutes, connected from the app server over
TLS, row counts matched live exactly, copy deleted. Switching the app over was not part of the drill.
Runbook: `docs/runbooks/database-restore.md`. Next drill due 2027-06-19.

**ADR 0048: money is never sent to Stripe twice (audit fix step 1) — code done (2026-12-18),
deployed in `d151090` and checked on live (2026-12-19: reconciliation and Where the Money Is
clean).** No migration. No fraud prompt or input, eligibility prompt or input, eval data, holdout,
lock, fee or email change.

- One rule for payouts, sweeps, card refunds and reversals (`StripeSendKey`): only a clear refusal is
  refused, look at Stripe before any retry, new key only after a clear refusal and an empty lookup.
- `SolvencyCheck::sweepMismatches()` (quick and full) and second transfers (full); reconciliation
  names a second transfer, sweep, refund or reversal. `StripeEvent::DOUBLE` outcomes are read by the
  solvency check: don't reword them.
- Tests: `StripeSendOnceTest`, `StripeUnclearAnswerTest`, `StripeDoubleSendDetectionTest`,
  `MysqlStripeSendRaceTest`.
- ADR 0047 step 11 part B is live and checked (Finn, 2026-12-18).

**ADR 0047 step 11 part B: `users.role`, `employers.bid_id` and `merchants.bid_id` dropped — code done
(2026-12-18), not deployed; deploy only after part A is live.** One migration
(`2026_12_20_000001_drop_legacy_role_and_bid_columns`, snapshot `before-drop-legacy-columns`). Run
`memberships:audit` first (must say 0 with no membership at all). No fraud prompt or input,
eligibility prompt or input, eval data, holdout, lock, money rule, fee, Stripe or email change.

- The migration refuses before any change while `App\Support\LegacyColumns` exists (its
  `$legacyClass`) or a non-reviewer login has no membership row; `down()` re-adds the columns
  (nullable) and fills them (reviewer → judge, else lowest-id active membership, else most recently
  removed; `bid_id` from the district's BID). `DropLegacyColumnsMigrationSafetyTest`.
- `LegacyColumns`, its calls and `LegacyColumnsGoneTest` are gone; `LegacyColumnsScanTest::TEMPORARY`
  is empty and must stay so. **Never write or read the three columns again.**
- Privacy "Account details" and What We Store About You: no role on the account; `policies_updated`
  2026-12-18 (FAQ stays 2026-12-17). `SandboxOutOfDateTest::makeItOld` re-adds the three columns.
- Recovery if the app breaks after the drop: upload the part A zip (it runs without the columns).

**ADR 0047 step 11 part A: nothing reads `users.role`, `employers.bid_id` or `merchants.bid_id`
— code done (2026-12-17), not deployed.** Finn chose to do step 11 now (overriding the one-month
wait), in two deploys. One additive migration (`2026_12_19_000001_add_is_reviewer_to_users`,
snapshot `before-legacy-columns-a`). No fraud prompt or input, eligibility prompt or input, eval
data, holdout, lock, money rule, fee, Stripe or email change. Part B (drop) is a separate commit,
deployed only after A is live.

- **Reviewers = `users.is_reviewer`** (backfilled from `role = 'judge'`; set by
  `ReviewerLinks::invite` and the public judge seed). `User::isReadOnly()`, `User::reviewers()`,
  `notReviewers()`. Never a membership.
- **Account type for display/logs = `User::accountType()` / `accountTypeLabel()`** (Judge, else the
  default membership: lowest-id active, else most recently removed). `CurrentOrganization::current()`
  defaults to the lowest-id active membership. A district's BID = `district->bid`
  (`Employer::bid()`, `Merchant::bid()`, `Bid::employers()/merchants()` are gone).
- **`users.role` is still written, only for a rollback of deploy 1**, via
  `App\Support\LegacyColumns::rollbackRole()` at the five places that make logins (list and
  reasons in `LegacyColumns::ALLOWLIST`); it writes nothing once the column is gone, so this release
  runs after part B (`LegacyColumnsGoneTest`). `bid_id` is not written at all. Step 8/9 migrations'
  `down()` fill a missing `bid_id` from the district's BID first.
- **`LegacyColumnsScanTest`** (replaced `ActingRoleScanTest`): no read of `users.role` (other tables'
  `role` in `OTHER_ROLE_COLUMNS`), and every touch of the three columns must be in
  `LegacyColumns::ALLOWLIST` (temporary, part B empties it), `OTHER_BID_COLUMNS` (partnerships) or
  `HISTORICAL_SCHEMAS` (safety tests writing into an older schema).
- `memberships:audit`: fails only on a non-reviewer login with no membership row at all;
  removed-only logins are counted (Finn). `memberships:top-up` deleted (Finn).
- Tests: the factory never writes `role`; `role(Role)` gives the membership or `is_reviewer`
  (`UserFactory::roleOf()`); `TestCase::roleOf()` / `loginFor(Role)` replace `users.role` lookups.
  `ReviewerFlagMigrationSafetyTest`, `LegacyColumnsGoneTest`, `LegacyColumnsScanTest`;
  `SandboxOutOfDateTest::makeItOld` drops `is_reviewer`.

**ADR 0047 step 10: email through Amazon SES, copy links kept — code done (2026-12-17), not
deployed; off until `MAIL_MAILER=ses` is set in Beanstalk.** One additive migration
(`2026_12_18_000001_add_email_delivery`, snapshot `before-email`). New package `aws/aws-sdk-php`.
No fraud prompt or input, eligibility prompt or input, eval data, holdout, lock, money rule, fee or
Stripe change. `policies_updated` and `pages_updated.faq` are 2026-12-17 (the deploy day;
change both, and `PrivacyAndTermsPagesTest`, if it moves). `employer_signup.terms_version` was not
bumped: the one new Terms line (service emails) doesn't need HR admins to accept again.

- **One switch:** `App\Support\EmailDelivery::active()` (`mail.default === 'ses'`, never in a
  sandbox). Off = every page as before, nothing sent or logged (`EmailKillSwitchTest`).
  **`MAIL_MAILER` only in Beanstalk, never in a deploy file, workflow or seeder**
  (`EmailDeployFilesTest`). `ProductionConfig` refuses other real mailers, a From outside
  uselocalgoods.com, and `AWS_ACCESS_KEY_ID`/`SECRET` while on SES (instance role only). From
  `no-reply@uselocalgoods.com` (`mail.from`), Reply-To `mail.local_goods_reply_to` (hello@), set by
  `App\Mail\LocalGoodsMail` (never Laravel's global `reply_to`).
- **`App\Services\Email\Outbox` is the only sender.** Never inside a DB transaction (throws outside
  production), never to `DemoMailGuard` domains (now also `sandbox.invalid`, `retired.invalid`; a
  sandbox refuses all mail), shared demo logins, judges or removed logins; failures caught and
  logged with the AWS error code only. `email_sends` (no address, no body; 90 days,
  `email-sends:purge`). **A new email = a `LocalGoodsMail` subclass + `EmailType` case (+
  `EmailCategory` if optional) + HTML and `-text` views, sent through Outbox after commit.**
  `EmailHash::of()` (HMAC with APP_KEY) for addresses in rows and links: **no URL we make may
  contain an address** (`NoEmailInUrlsTest`).
- Invites: emailed by `MakesInvitations::showLinkOnce` and employer application approval
  (`InviteEmails`); the emailed link adds a proof (`invitations.email_proof_hash`, cleared with the
  token; `Invitations::proofMatches`, session keeps only `proved`). Copy link = no proof.
- Confirmation: `users.email_verification_required` (new invite or merchant-application accounts,
  live only) + `email_verified_at`; `EmailVerification::mustConfirm()`; `EnsureEmailVerified` on the
  13 routes in `EmailVerificationTest::GATED` (a new money/invite route may need it); routes
  `verification.verify` (signed, 60 min) and `verification.send` (3/10 min); banner partial in
  `app-shell`.
- Password reset: `PasswordResets::byEmail()` = switch; `GenericPasswordResetLinkResponse` for every
  address; `User::sendPasswordResetNotification` defers an Outbox send; links
  `/password/new#<token>` (`ChoosePasswordController`, paste field without JS), 30 minutes;
  `token`/`reset_link` in `dontFlash`; `password-resets:purge`.
- Optional: shop decisions, employer declines (`ApplicationEmails`), `employer-terms:notify` (by hand,
  `--apply`, on `artisan-as-webapp.sh`). Unsubscribe `email.unsubscribe` (signed, GET asks, POST acts,
  CSRF-exempt), Your account "Email updates" (`account.email-preferences`), `EmailOptOuts` only.
- Contact inbox Reply: `admin.contact.reply` (`Confirmations::replyToContact`, 10/10 min),
  `contact_replies` (deleted with the message). Admin Home Email card, `admin.email.test` (3/10 min).
- Bounces: SES account-level suppression only (no SNS webhook yet).
- `DemoMailGuard` also blocks the reserved `example.com/.org/.net/.test` (exact domains): the
  platform admin's fallback, the public judge and old demo addresses use them. **Tests that send
  mail use a non-reserved fake domain such as `@inbox.test`.**
- Platform admin's real inbox: `admin:change-email <from> <to> [--apply]` (dry run; platform-admin
  login matched by exact address; email only, clears `email_verified_at` and reset links; refuses
  blocked, shared-login and taken addresses; prints no address; on `artisan-as-webapp.sh`). Then
  set `PLATFORM_ADMIN_EMAIL` to the same address at once, or the next deploy seeds a second platform
  admin at the old one.
- `DemoLogins::passwordSetByDeploy()` (the four shared logins and the platform admin's own login):
  no reset email, `ResetUserPassword` refuses, same generic answer; the login and Forgot password
  pages say the platform admin password is set in Beanstalk (only while email is on); Your account
  says a change there lasts only until the next deploy.
- Tests: `OutboxTest`, `TestEmailButtonTest`, `InviteEmailTest`, `EmailVerificationTest`,
  `PasswordResetEmailTest`, `EmailOptOutTest`, `ApplicationDecisionEmailTest`,
  `EmployerTermsNotifyTest`, `ContactReplyTest`, `NoEmailInUrlsTest`, `EmailKillSwitchTest`,
  `PurgeEmailSendsTest`, `EmailDeployFilesTest`, `EmailDeliveryMigrationSafetyTest`; helper
  `Tests\Concerns\SendsEmail` (`emailOn()` = `ses` + `Mail::fake()`). Older `*MigrationSafetyTest`s
  list the new tables/columns as later ones; `SandboxOutOfDateTest::makeItOld` drops them.

**ADR 0047 step 9: merchant applications choose their district — code done (2026-12-16), not
deployed.** One additive migration (`2026_12_17_000001_add_merchant_application_districts`,
snapshot `before-merchant-districts`). No fraud prompt or input, eligibility prompt or input, eval
data, holdout, lock, money rule, fee or Stripe change.

- `districts.merchant_applications_opened_at` (`District::openToMerchantApplications()`), set by
  the platform admin on Employer Applications "Which districts take merchant applications"
  (`bid-admin.merchant-signup`, bag `merchant-signup`), real or demo. Log: the same append-only
  `district_signup_changes`, new `kind` (`employer` default | `merchant`;
  `DistrictSignupSettings::set(..., $kind)`). The migration opened every existing demo district
  (live: Golden Triangle) with a log row and no actor; later districts start closed.
- `/apply`: one open district = no choice (hidden `district_id`, looks as before); 2+ = a select;
  none = `ApplyController::NONE_OPEN`, nothing saved. Closed/made-up id = validation error.
  `MerchantApplications::applyFromForm($data, $district, $anyDistrict)` = open check + address
  lookup (`DistrictCheck`): **only found-and-outside refuses** (`OUTSIDE`); not found, DC down or
  the sandbox cap = saved as before. The lookup is not stored on the application and never reaches
  the AI; `runCheck` reuses the cached lookup. `submit($data, District $district, $isSample)` stores
  only (seeds, tests).
- Go-live: `bid_id = district->bid?->id` (`merchants.bid_id` nullable; nothing in `app/` reads it).
  `MerchantApplicationPolicy`: a BID admin only for its district **with a BID row**; platform admin
  all (queue names each district); no-BID queue says `data-no-bid-partner`.
- Sandbox: `SandboxApplyController` uses `SandboxDistricts::current()` (`anyDistrict`), hint from
  `SandboxDistricts::exampleAddress()`; the "new shops join … only" line is gone.
- **The eligibility AI input must stay byte-identical** (`MerchantEligibilityInputTest`, fixture
  `tests/Fixtures/eligibility/demo-application-ai-input.json`, recorded before step 9).
  `SingleTenantShortcutsTest::KNOWN` is empty and must stay so.
- Tests: `MerchantApplyDistrictTest`, `MerchantApplicationDistrictPipelineTest`,
  `MerchantApplicationOpenSwitchTest`, `MerchantDistrictsMigrationSafetyTest`,
  `SandboxMerchantApplicationTest`, `ApplyFormTest` (one DC request, no AI); `FakesDcAddresses` has
  `1400 M St NW` (Larkspur Row); local e2e `tests/e2e/sandbox-merchant-districts.spec.mjs`. Older
  `*MigrationSafetyTest`s list the two new columns as later ones; `SandboxOutOfDateTest::makeItOld`
  drops them.

**ADR 0047 step 8: employer self sign-up (off), BID review, employer terms gate, honesty labels
that follow the world — code done (2026-12-12), not deployed.** One additive migration
(`2026_12_16_000001_add_employer_signup`, snapshot `before-employer-signup`). No fraud prompt, AI
input, eval data, lock, money rule, fee, fee flag or Stripe change. `policies_updated` and
`pages_updated.faq` must be set to the deploy day (ask Finn) before building the zip.

- `/employers/apply` only when `EMPLOYER_SIGNUP_ENABLED` is exactly true (`config('employer_signup.enabled')`,
  Beanstalk only, **never in a deploy file or seeder**, `EmployerSignupFlagTest`); off = 404 and no
  link. Only real districts the platform admin opened (`districts.employer_signup_opened_at`,
  `DistrictSignupSettings`, append-only `district_signup_changes`, on Employer Applications).
  Honeypot, `App\Support\FormTimingToken` (shared with Contact), `throttle:3,10`, address check
  through `DistrictCheck` before anything is saved. **No AI.** Status link
  `/employers/apply/status#id.token` (hash only).
- `EmployerApplications` (uses the shared `App\Services\Applications\ApplicationPipeline` trait, as
  `MerchantApplications` now does) is the only status changer: applied → approved → active, applied
  → declined. Approval = Employer (`bid_id` nullable now: no BID row = null) + first HR admin invite
  (`Invitations::create`, reviewer is inviter) in one transaction. "Set up your sign-in":
  `Invitations::reissueForApplication` (status token is the authority) → `/invite/accept` via the
  session. `Invitations::accept` calls `EmployerApplications::adminSetUp` (→ active).
- Queue `/bid-admin/employer-applications` (`EmployerApplicationPolicy`: BID admin of the district
  **only if it has a BID row**; platform admin all; else 404), gate `decide-employer-applications`,
  `Confirmations::approveEmployerApplication/declineEmployerApplication`, bags `approve`/`decline`.
- Terms gate: `EmployerTerms` (`required`: real or signed-up employer; seeded demo employers exempt,
  never backfilled), append-only `employer_terms_acceptances`, version
  `config('employer_signup.terms_version')` (bump = everyone accepts again).
  `EnsureEmployerTermsAccepted` on buy/pay/checkout/sandbox-return/give/invite/new link/roster
  add+rename; `program.update` refuses only raises (`EmployerTerms::raises`). **Stopping, lowering
  or exiting always works** (cancel, revoke, roster remove, remove access, `employer.correction.store`).
  **A new `employer.*` write route must be classified in `EmployerTermsGateTest`.**
- Honesty labels: `HonestyLabels::demoFor($user)` / `demoForDistrict($d)`; real world says
  `HonestyLabels::realLine()` ("Prototype. Payments run in Stripe test mode: no real money is charged
  or paid out."), print header "Prototype · …". **Never write a blanket "all … fictional" on a
  signed-in page without them** (`HonestyLabelsWorldTest`). Landing totals: `totals(demoWorldOnly: true)`.
  `FOLLOW_THE_WORLD` is true: `districts:add --real` runs on live. `KNOWN_DISTRICT_GAPS` is empty.
- `employer-applications:purge` (`DAILY_PURGES`): declined 12 months after the decision, undecided
  12 months after sending, approved with no sign-in `retention.employer_application_abandoned_days`
  (90) after the invite expired; active kept; the employer always stays.
- Sandbox: `/sandbox/employers/apply` (always on in a sandbox, current demo district,
  `new-employer-…@sandbox.invalid`), checklist `EMPLOYER_JOIN_STEP` (8); queue and
  `employer.terms.accept` in `SandboxRoutes::ALLOWED`.
- Tests: `EmployerSignupMigrationSafetyTest`, `EmployerApplyFormTest`, `EmployerSignupFlagTest`,
  `EmployerApplicationStatusLinkTest`, `EmployerApplicationReviewTest`, `EmployerApplicationPipelineTest`,
  `EmployerTermsGateTest`, `PurgeEmployerApplicationsTest`, `HonestyLabelsWorldTest`,
  `PublicClaimsRealWorldTest`, `SandboxEmployerSignupTest`; helpers `MakesEmployerApplications`,
  `AcceptsEmployerTerms`; local e2e `tests/e2e/employer-signup.spec.mjs` (pre-caches the address
  in the scratch template). Older `*MigrationSafetyTest`s list the four new tables as later ones.

**ADR 0047 step 7: BID invites, platform admin invites BID admins, `districts:add`, the platform
admin's district picker, district-neutral landing copy — code done (2026-12-12), not deployed.**
No migration (so no snapshot). No fraud prompt, AI input, eval data, lock, money rule, fee,
Stripe or Privacy/Terms wording change. No district is added on live by this step.

- `InvitationRules` takes an Employer, Merchant or District (`ROLES_FOR`). A BID admin acting for
  district D invites HR admins of D's employers (never employees) and logins for D's
  `approvedAndLive()` merchants; the platform admin also invites BID admins (district invites).
  **No employer is created by an invite** (employers come with self sign-up, step 8).
- Merchant invite accept sets `merchants.user_id` (one login per shop: `SHOP_HAS_LOGIN`,
  `ALREADY_PENDING_SHOP`, `ALREADY_RUNS_A_SHOP`; `Merchant::hasActiveLogin()`). Removing access never
  clears `user_id`. Name an invite's organization with `Invitation::organization()/organizationName()`,
  **never `->employer`** (only right for employer invites).
- `RevokeMembership`: a BID admin removes HR admin and merchant memberships in its district and its
  own BID access, never as the last one (`OWN_LAST_DISTRICT_ADMIN`); removing an HR or BID admin
  revokes their open invites (`revokeAllMadeBy($user, $membership, $by)`).
- District People `bid-admin.people` (`BidAdmin\PeopleController`, menu "District People"; also in
  the platform admin's People & Access), routes `bid-admin.invitations.*`, `bid-admin.memberships.*`
  (other district = 404). `/admin/invitations`: BID admin and merchant forms (error bags
  `invite-bid`, `invite-shop`), every open invite with its organization.
- Picker: `RememberPlatformDistrict` on the `bid-admin.` group stores `?district=<slug>` for the
  platform admin only (`CurrentOrganization::PLATFORM_DISTRICT_KEY`, `platformDistrict()`, default
  demo); `<x-viewing-district>` shows "Viewing: … (demo|real)" + links. `viewingDemoAsPlatform()` is
  now `viewingAsPlatform()`.
- `districts:add` (`AddDistrict`, `DistrictBoundaryFile`): boundary `database/districts/<slug>.geojson`
  with properties description/source_name/source_url/source_edited_on (see the folder's README),
  dry run unless `--apply`, same-world overlap refused, `--real` was refused in production while
  `HonestyLabels::FOLLOW_THE_WORLD` was false (flipped in step 8), never in a sandbox, district + BID
  only. Tests read boundaries from `config('districts.boundary_dir')`. Program Fee:
  `BidProgramFee::MEMBERS_NOT_SET` until the member count is set.
- `artisan-as-webapp.sh` allows `districts:add` (each argument checked) and passes arguments as an
  array (`printf %q` for su). **Never paste arguments into a command string.**
- Landing (Finn's wording): "For employers in DC's business improvement districts · demo set in
  the Golden Triangle", meta "(the demo is set in the Golden Triangle)", BID card "For business
  improvement districts"; nothing may imply the Golden Triangle BID is a partner. Both step-7 gaps
  are off `KNOWN_DISTRICT_GAPS` (the step-8 honesty-label gap was closed in step 8).
- Sandbox: `bid-admin.people`, `bid-admin.invitations.*`, `bid-admin.memberships.*` in
  `SandboxRoutes::ALLOWED`; both districts.
- Tests: `BidInvitationRulesTest`, `MerchantInvitationTest`, `BidRemoveAccessTest`,
  `BidPeoplePageTest`, `AdminBidInvitationsTest`, `AddDistrictTest`, `ArtisanAsWebappScriptTest`,
  `PlatformDistrictPickerTest`, `SandboxBidInvitationTest`, `LandingPageTest`, local e2e
  `tests/e2e/bid-invitations.spec.mjs`.

**ADR 0047 step 6: invite links for employers; HR admins remove access; no more top-up — code
done (2026-12-11), not deployed.** One additive migration (`2026_12_15_000001_create_invitations`,
snapshot `before-invitations`). No fraud prompt, AI input, eval data, lock, money rule, fee or
Stripe change. The shared live demo logins can't invite.

- **Memberships come only from invites or an admin** (and `DemoAccountSeeder` for the demo
  logins). `memberships:top-up` is out of the predeploy hook (by hand only); `memberships:audit`
  stays. `KNOWN_MEMBERSHIP_GAPS` is empty and must stay so.
- `App\Services\Invitations\InvitationRules` decides who may invite (HR admin: employees and HR
  admins of the employer they act for now; platform admin: any employer; no one else; judges
  never; shared demo logins only inside a sandbox, `INVITES_LOCKED`). **`Invitations` is the only
  writer of `invitations`:** `Str::random(48)` token, only its SHA-256 stored (cleared on use or
  revoke), `hash_equals`, link `/invite#<id>.<token>` posted by `form[data-invite-link]`; **never
  log the token or put it in a URL.** 7 days (`config/invitations.php`), one email, 200 open per
  employer, one open per roster row and per email. Shown once via flash `new_invitation_link`
  (`invitations/partials/new-link`, `print-hide`, copy button). Accept is a conditional UPDATE
  (single use); every miss = `invite/not-valid` (404, `InvitationNotValid::MESSAGE`).
- `/invite`, `/invite/accept` (`InvitationAcceptController`, before the old `/invite/{any}`
  catch-all): session keeps id + fingerprint, never the token. New email: name, typed email,
  password; existing account: sign in, `url.intended` back; signed in as someone else: log out.
  Re-invite after removal **revives the one membership row** and copies the removal onto the
  invitation (`previous_*`, `restored_membership_id`); `ensure()` still never revives.
- People page `employer.people` (`Employer\PeopleController`): invites, pending list (Revoke /
  New link via `Confirmations`), people with access (initials only), roster (`RosterRows`: add;
  rename/remove only with no login, no open invite, no row in `HISTORY_TABLES`; **a new table with
  `employee_id` must be added there**, `RosterRowsTest`). Remove access: `RevokeMembership` now
  allows an HR admin for employee/HR rows of their current employer, refuses
  `OWN_LAST_EMPLOYER_ADMIN`, revokes a removed HR admin's open invites. Give credits shows "No
  access" (display only). Platform admin: `/admin/invitations`.
- `invitations:purge` (`DAILY_PURGES`, after `memberships:purge`): unused 30 days after expiry or
  revocation (`retention.invitation_days`), used ones once their membership is gone. /privacy,
  /terms, /account/data (how you joined, restored removals, invites you sent). `policies_updated`
  2026-12-12 (the deploy day; `PrivacyAndTermsPagesTest` checks it).
- Sandbox: routes in `SandboxRoutes::ALLOWED`; invites to `@sandbox.invalid` only; accept asks a
  name only and signs the shared session in as the new login; `guest-shell` shows the sandbox bar.
- Older `*MigrationSafetyTest`s list `invitations` as a later table. Tests: `InvitationRulesTest`,
  `InvitationAcceptTest`, `MysqlInvitationAcceptRaceTest`, `InvitationReviveTest`,
  `EmployerRemoveAccessTest`, `RosterRowsTest`, `PurgeInvitationsTest`, `SandboxInvitationTest`,
  `InvitationsMigrationSafetyTest`, local e2e `tests/e2e/invitations.spec.mjs` (scratch HR admin
  `e2e.hr@example.com` from global-setup). Helper `Tests\Concerns\MakesInvitations`.

**ADR 0047 step 5: one sign-in, several memberships; every role page needs one — code done
(2026-12-11), not deployed.** One additive migration
(`2026_12_14_000001_add_revoke_reason_to_organization_memberships`, snapshot
`before-membership-enforcement`). No fraud prompt, AI input, eval data, lock, money rule, fee or
Stripe change. Live demo logins have one membership each and look the same.

- **The current membership decides access:** `User::actingRole()` = role of
  `CurrentOrganization::current()` (session `membership_id` if still the login's own active one;
  else the only one; else the one `users.role` names). `hasRole()`, `role:`, gates and
  `forRole()` (current only) read it. **Never read `users.role`**
  (`LegacyColumnsScanTest` since step 11; it was `ActingRoleScanTest`). Judges: still `users.role`, no
  membership, read-only view-as.
- `ResolveMembership::ENFORCED_ROLES` = every role but judge. Role page: none → `auth/not-linked`;
  several, none chosen → `/choose` (intended URL kept); another membership's page →
  `auth/switch-needed`; stale/forged choice dropped; Login clears it. A merchant login with no shop
  = not linked.
- `/choose` + `POST /choose` (`ChooseMembershipController`, own active memberships only, else 404),
  `/dashboard` goes there with several. Account menu "Switch to …" (`data-switch-membership`).
  Sandbox `signInAs` sets `membership_id`.
- `memberships:top-up` (dry run unless `--apply`; all or nothing, "Nothing was changed.") was in
  the predeploy hook as a bridge; removed in step 6 (by hand only now). `memberships:audit`
  (read-only, counts) stays; both on `artisan-as-webapp.sh`.
- Revocation: `RevokeMembership` only (platform admin, and since step 6 an HR admin in their own
  employer; not your own last platform access, not a shared demo login), from Accounts → `admin.memberships.edit` → `Confirmations::removeMembership`,
  reason 3–500 (personal data: /privacy, /account/data, purged with the row).
- `memberships:purge` (`DAILY_PURGES`): removed rows after `retention.membership_removed_months`
  (12) or, if they touched money (`MembershipRetention`), `financial_record_years` (7). **A new
  `*_by_user_id` column must be classed in `MembershipRetention`** (`MembershipRetentionTest`).
  `policies_updated` 2026-12-11.
- Tests: the factory gives platform/BID/HR admin logins the step-1 membership (`withoutMembership()`
  to skip); `actingAs()` gives any login with no membership row its role's one
  (`actingAsWithoutMembership()` to skip). `MembershipTopUpTest`, `MembershipEnforcementTest`,
  `MembershipSwitchTest`, `RevokeMembershipTest`, `MembershipRetentionTest`,
  `MembershipRevokeReasonMigrationSafetyTest`, `ActingRoleScanTest`, local e2e
  `tests/e2e/choose-membership.spec.mjs` (scratch platform admin gets a district membership in
  global-setup). New known gaps: the top-up bridge (step 6, closed), landing "employers in the Golden
  Triangle" (step 7).

**ADR 0047 step 4: a second demo district in Try it yourself only — code done (2026-12-11),
deployed and checked on live.** No migration, fraud prompt, AI input, eval data, lock, money rule, fee or Stripe change.
One visible change on live: the BID admin's Where the Money Is is the district view.

- `Database\Seeders\SandboxSecondDistrictSeeder` (Larkspur Row BID, `larkspur-row`; Tallowbrook
  Partners, 4 employees; Kettlewhistle Café, Mapleknot Paper Goods, Bramblecut Barbers): **refuses
  outside the template build; only `SandboxTemplateBuilder` runs it** (`LiveSeedOneDistrictTest`).
  One simulated purchase + $50 each, no sales. Its merchants may have menus (`mayHaveProducts`).
  Logins `{key}-larkspur-row@sandbox.invalid` (`SandboxRoutes::email($key, $slug)`, `DISTRICT_ROLES`)
  with memberships; one reviewer. `SandboxTemplateBuilder::CONTENT_VERSION` is in the template file
  name: **bump it when the template's contents change without a migration.**
- `SandboxDistricts` (session `sandbox_district`, `current()`, `email()`), `POST /sandbox/district`
  (same role, that district's login); the bar's "Sandbox districts" nav only with 2+ demo districts.
  `SandboxMerchant::employee()/merchantUser()` follow it. Checklist impact step:
  `SECOND_DISTRICT_HINT`. Sandbox Apply to join stayed in the demo district until step 9; the collusion
  example only in `demoDistrict()` (`CollusionExample::availableIn`), and so does demo activity.
- Wording: `District::shortName()/contextLine()`, `CurrentOrganization::homeDistrict()/contextLine()`
  (app-shell default; platform admin and judges get the demo district). **No hard-coded "Golden
  Triangle" on a signed-in app page** (`TenantIsolationTest::test_no_signed_in_page_of_another_district_says_golden_triangle`;
  kept pages in `KEPT_GOLDEN_TRIANGLE_PAGES`). `DistrictDiagram` takes `?District` (streets only for
  the demo district); `/district` signed in = the login's district.
- Where the Money Is: a BID admin gets `money/district` from `App\Services\Solvency\DistrictFunds`
  (display only); platform admin and judges unchanged.
- Tests: `SandboxSecondDistrictTest`, `SandboxDistrictSwitchTest`, `DistrictWordingTest`,
  `WhereTheMoneyIsDistrictTest`, `FraudInputSandboxDistrictTest`, `LiveSeedOneDistrictTest`, local
  e2e `tests/e2e/sandbox-second-district.spec.mjs`. Both step-4 gaps are off `KNOWN_DISTRICT_GAPS`.

**ADR 0047 step 3: the demo/real flag — code done (2026-12-11), deployed and checked on live.** One additive
migration (`2026_12_13_000001_add_is_demo_to_organizations`, snapshot `before-is-demo`). No
fraud prompt, AI input, eval data, lock, fee, Stripe or privacy change; nothing visible changes on
live (every existing row is marked demo). ADR 0047 stays Proposed.

- `is_demo` (not null, default false) on districts, bids, employers, merchants. **The district
  decides the world:** `App\Services\Districts\DemoWorld` (saving hook on Bid, Employer,
  Merchant; `guardDistrict` on District). New row or first district = takes the district's flag;
  any other mismatch is refused (`DemoWorld::MISMATCH`); a district's flag is fixed once anything
  belongs to it. No district = what it was given (default real). Only the backfill and
  DemoResetter write around the hooks. **Never pass `is_demo` to signals or the AI.**
- `DistrictRules::mayRedeem`: employer needs a district (`NO_PROGRAM`) and employer and merchant
  share `is_demo`; `Merchant::redeemableFor` filters by it. Both channels, refused before scoring.
- Demo machinery uses `CurrentOrganization::demoDistrict()/demoEmployer()/demoEmployee()/demoMerchant()`
  (is_demo rows only): judges' fallbacks, `ActivityGenerator`, `SandboxTemplateBuilder` (refuses a
  real row), `DemoAccountSeeder`, `demo:seed-if-empty`. `CollusionExample::run(District)` demo
  only (controller 404s a real district first). `DemoResetter` refuses with
  `REAL_ORGANIZATIONS_EXIST` when any real row exists. `DatabaseSeeder` refuses a non-demo default
  district. Demo Tools (`seesDemoTools()`) and the demo activity page (`seesDemoActivity()`) follow
  the world. **A new demo-only feature must select `is_demo` rows.**
- `TwoTenants`' tenant B is real (district default false). Step-3 entries are off the step-0 lists;
  new known gap (step 8) in `KNOWN_DISTRICT_GAPS`: honesty labels must follow the world.
- Migration safety tests must insert with the query builder after rolling back (the models write
  `is_demo`). `SandboxOutOfDateTest::makeItOld` drops the four columns.
- Tests: `IsDemoMigrationSafetyTest`, `DemoWorldConsistencyTest`, `SameWorldRedemptionTest`,
  `DemoMachineryWorldTest`, `FraudInputDistrictTest` (fixture
  `tests/Fixtures/fraud/demo-merchant-ai-input.json`, recorded before the change).

**ADR 0047 step 2: every BID page scoped to the BID admin's district — code done (2026-12-10),
deployed and checked on live.** One additive migration (`2026_12_12_000001_add_district_to_bids`, snapshot
`before-bid-district`). No money rule, Stripe, fraud prompt, AI input, eval data or lock change;
`users.role` unchanged. ADR 0047 stays Proposed.

- `bids.district_id` (nullable, unique; `Bid::district()`, `District::bid()`). The backfill links
  the one BID to the default district, does nothing on an empty database (the seed links it) and
  **throws before any DDL** with more than one BID or no default district. No `bids` row for a
  district = no BID partner (decision 15): starting a partnership there is refused.
- `ResolveMembership::ENFORCED_ROLES` = HR admin + BID admin. `CurrentOrganization`:
  `district()` (membership; judges `demoDistrict()`), `listDistrict()` (lists; **null = every
  district, platform admin only**), `pageDistrict()` (one-district pages; the platform admin gets
  the demo district and `<x-viewing-district>` "Viewing: Golden Triangle (demo)"), `bid()`,
  `managesDistrict()` (DB check, safe in model hooks), `seesDemoActivity()`. **BID code takes the
  district only from here; never `District::default()` or `Bid::first()` for a signed-in user.**
- Scopes `inDistrict` on Employer, Merchant, MerchantApplication, Redemption (merchant's district)
  and Correction (merchant or employer). 404 checks: `RedemptionPolicy::review`,
  `MerchantApplicationPolicy::view` (show/check/approve/decline), `RedemptionDecision::mayCancel`.
- Scoped: Fraud Review, applications, corrections queue, participation, impact + CSV
  (`{slug}-impact-…`), partnership, program fee, eligibility (`eligibility.candidates_district`;
  other districts get an empty queue and 404 on decide), Home (`WaitingForAPerson::summary(?District)`,
  `RecentActivity::for(…, ?District)`; the demo activity card/page only for the demo district).
  `BidImpactMetrics::for/totals/refundedCents` and `CompletedRefunds::rows` take an optional
  district (none = every district: the landing page). `EmployerMetrics` participating = approved
  + live in the employer's district. `Merchant::redeemableFor`: no district = no merchants.
- `TenantIsolationTest::KNOWN_DISTRICT_GAPS` (each checked for real, fails once closed): platform
  admin district picker (step 7); Where the Money Is and the "Golden Triangle" wording were closed in
  step 4; the no-district `ensureRedeemable` gap and the collusion example write leak were
  closed in step 3. `KNOWN_READ_LEAKS` and `KNOWN_WRITE_LEAKS` are empty.
- `SandboxOutOfDateTest::makeItOld` names the newest migration: update it with each new one.
- Tests: `BidTenantIsolationTest`, `BidDistrictMigrationSafetyTest`, `CurrentOrganizationTest`
  (BID cases), `FraudInputDistrictTest` (two districts), `EmployerMetricsTest`,
  `SandboxMembershipsTest`, `DemoLoginMembershipsTest`, the step-0 tests. (Since step 5 the
  factory gives admin logins a membership; `withoutMembership()` for the not-linked page.)

**ADR 0047 step 1: memberships + "my employer" from the login — code done (2026-12-10),
deployed and checked on live.** One additive migration (`2026_12_11_000001_create_organization_memberships`, snapshot
`before-memberships`). No money, Stripe, fraud prompt, AI input, eval data or lock change;
`users.role`, `employees.user_id` and `merchants.user_id` unchanged. ADR 0047 stays Proposed.

- `organization_memberships` (`OrganizationMembership`, `User::memberships()`): type
  platform|district|employer|merchant, role, who added it, `revoked_at`; never deleted (Reset
  demo's query-builder delete of employer/merchant rows is the one exception). The migration
  backfills from today's links and **throws before creating anything** if an HR admin exists and
  the employer count isn't 1. The unique index can't see a null `organization_id`: use
  `OrganizationMembership::ensure()` (idempotent, never revives a revoked row).
- `App\Support\CurrentOrganization` (`employer()`, `forRole()`, session key `membership_id`, set
  by nothing until `/choose` in step 5). Judges get `demoEmployer()` (by
  `demo.accounts.employer_admin.business`), never a membership. **Employer code takes the
  employer only from here.**
- `ResolveMembership` (web group after `EndReviewerSessions`): all memberships revoked → signed
  out, `auth/membership-ended` (403); `ENFORCED_ROLES` (EmployerAdmin only) page without an active
  membership → `auth/not-linked` (403). Step 2 adds BID admin, step 5 every role.
- `CreditPurchasePolicy` (`view`/`manage`): another employer's purchase is 404 before the judge
  403. `CorrectionRequests::forEmployer` checks the membership.
- Who makes memberships: the backfill, `DemoAccountSeeder` (`linkDemoStaff`, `linkDemoEmployee`,
  `linkDemoMerchant`, every deploy), `SandboxTemplateBuilder` (all five sandbox logins),
  `SandboxMerchant::linkTo` (moves it), `MerchantApplications::startOnboarding`. **A new place
  that creates a login must create its membership.** Tests: `TestCase::signIn()` gives one
  (HR admin → lowest-id employer). Since step 5: see the step-5 milestone for the factory and
  `actingAs()` defaults.
- Sandbox templates are `template-<DC date>-<schemaKey>.sqlite` (newest migration), so a deploy
  with a migration makes the scheduler rebuild within 5 min (or `scripts/build-sandbox-template.sh`).
  A sandbox from an older template shows `sandbox/out-of-date` (Start over and Exit only;
  `Sandbox::isOutOfDate`, `UseSandbox::OUT_OF_DATE_ROUTES`).
- /privacy and /account/data list memberships (`policies_updated` 2026-12-10).
- Step-0 lists lost every step-1 entry. `TenantIsolationTest::KNOWN_MEMBERSHIP_GAPS` (BID pages,
  step 2; employee/merchant/admin pages and `memberships:purge`, step 5) fails once a gap closes.
- Tests: `MembershipsMigrationSafetyTest`, `CurrentOrganizationTest`,
  `EmployerTenantMembershipTest`, `DemoLoginMembershipsTest`, `SandboxMembershipsTest`,
  `SandboxOutOfDateTest`, plus the step-0 tests, `AccountMenuTest`, `PrivacyAndTermsPagesTest`.

**ADR 0047 step 0: tenant isolation tests — done (2026-12-10), tests only, nothing to deploy.**
No app code, migration, money, Stripe, fraud prompt, AI input, eval data or lock change. ADR
0047 stays Proposed (two more answers recorded: "no BID partner" = no `bids` row; a BID admin's
per-employer view = today's impact figures).

- `Tests\Concerns\TwoTenants` (`buildTwoTenants()` after the seed; **not** `setUpTwoTenants`,
  Laravel would call that before seeding): tenant A = the seeded world plus `ZZTENANTA` rows,
  tenant B = a second district/BID/employer/merchant with `ZZTENANTB` everywhere, amounts
  $43.21 (A) and $37.19 (B). HR and BID admins of B are plain role users (no link exists yet).
  Stray HTTP fails; Claude and Stripe are fakes.
- `TenantIsolationTest` (every parameterless GET + CSV/JSON + other-tenant ids, both
  directions; platform admin and judges excluded), `TenantWriteIsolationTest` (every write
  route with a bound model, plus first-employer/default-district writes; leak = the other
  tenant's rows change or a 2xx), `SingleTenantShortcutsTest` (source scan for
  `Employer::…first`, `Bid::first`, `District::default()`, judge fallbacks).
- Each has a known list (file:line, ADR step, why). **A new leak fails, and a fixed leak still
  listed fails**: steps 1–2 remove entries as they fix them. A moved line fails the scan:
  update its number.

**Merchant groups, shops and services first — code done (2026-12-10), not deployed.**
Views, one support class, one sandbox sentence and tests: no migration, money, Stripe, fraud
prompt or config, AI input, tax config, seed data, eval data or lock change.

- `App\Support\MerchantGroups`: display groups `food` (Food & drink), `shops`, `services`,
  `fitness` (Health & fitness) over the stored `merchants.category` (cafe/restaurant → food,
  retail → shops, salon → services, fitness → fitness). `Merchant::groupLabel()`. **Display
  only: never pass a group to signals or the AI**; the stored category stays what fraud, tax
  defaults and eligibility read. A new merchant category must be added to `OF_CATEGORY`.
- `MerchantGroups::ordered()` takes turns through the groups (name, id within each): wallet
  (both pickers, map list, browse list), `/district` list, `SandboxMerchant::pickable()`.
- Wallet filter `?group=`, legacy `?category=` mapped to its group, search matches the group
  label, polite `role="status"` count `[data-merchant-count]`. `/district` pin labels are
  "name, Group, address".
- First impression: `SandboxRoutes::PAY_STEP` suggests Farragut Grind (coffee), K Street Cuts
  (haircut), Triangle Stems (birthday card); landing phone mock shows the same three; the judges'
  sample pay code is 1× Paperback at Page & Quill Books. Merchant demo login stays Farragut Grind.
- Tests: `MerchantGroupsTest` (order, filter, labels, fraud input unchanged, sandbox picker, a
  salon to-go order and a florist pay code in a sandbox), `EmployeeWalletTest`,
  `EmployeeWalletMapTest`, `DistrictMapPageTest`, `SalesTaxDisplayTest`,
  `SandboxOneStartingPointTest`.

**Not just restaurants: tagline, FAQ and Back to top — code done (2026-12-10), not
deployed.** Views, config, CSS, JS and tests only: no migration, money, Stripe, auth, fraud
prompt, AI input, eval data or lock change; no new package.

- Tagline = `config('localgoods.tagline')` ("Spend where you work."), used by the three layouts
  and the meta description (no og/twitter tags). **Wording rule:** say "independent shops and
  services" and give one non-food example (a coffee, a haircut, a birthday card); food stays
  where it is accurate. `TaglineAndWordingTest` fails on the old food-only phrases. American
  spelling in user-facing text. "Order to go" is the feature name and stays.
- `/faq` (`faq`, `Route::view`, `resources/views/faq.blade.php`): five groups of native
  `<details>`, `<x-last-updated page="faq">`. Employer/BID fee answers use no dollar figures and
  say the employer fee setting through `EmployerPlatformFee::status()`
  (`PublicClaimsTest` bans fee + number; never edit the test, reword). Linked from
  `layouts/app` (footer + nav), `partials/legal-links` (signed-in and sign-in footers), the
  landing page and a "Questions?" link on the employer, employee and merchant pages. In
  `SandboxRoutes::ALLOWED` and `KeepPersonalContactsToAdjudication::ALLOWED_ROUTES` (the two
  pinned allowlist tests were updated).
- `<x-back-to-top>` (once per layout, direct child of `<body>`, `hidden` until
  `resources/js/back-to-top.js` shows it after 1.5 screens): focuses `<main>`, smooth only under
  `prefers-reduced-motion: no-preference`, `.print-hide`, hidden while `body` is position-fixed
  (a menu sheet) and inert via `modal-menu.js`. CSS `.back-to-top` sits above the Feedback button.
- Tests: `TaglineAndWordingTest`, `FaqPageTest`, `BackToTopTest`, and the local browser spec
  `tests/e2e/back-to-top.spec.mjs`. Run `npm run build` after CSS/JS changes.

**Loading skeletons, hover on clickable cards, sticky table headers — code done
(2026-12-10), not deployed.** Views, CSS, JS and tests only: no migration, money,
Stripe, auth, fraud prompt, AI input, eval data or lock change; no new package.

- `<x-skeleton lines height>` (grey bars, `aria-hidden`, only with `.js`, shimmer only
  under `prefers-reduced-motion: no-preference`, hidden in print) and
  `resources/js/skeleton.js` (`startLoading`: `aria-busy`, one "Loading…" status line,
  15 s timeout). Used only for the embedded Stripe Checkout (`checkout.js`). On the
  timeout: message + Reload / Try again (+ hosted page in a sandbox), the request is
  aborted, **never a new Checkout by itself**. A late answer is ignored. Everything
  else that waits already has `form[data-busy]`; the district map and the other polls
  need nothing. No page measured over 60 ms locally.
- `.card-link` + `.stretched-link` (app.css): a card/row with exactly ONE control, a
  real link stretched over it. Only Admin Home cards (not the public-judge-link card),
  applications queue rows, wallet merchant stops and judge tour steps.
  `AccessibilityAudit` fails a `.card-link` with any second control, and a
  `.stretched-link` outside one. Hover in `@media (hover: hover)` only; `:active` press;
  focus ring round the whole card; colours only; nothing in print. Put
  `stretched-link` last in the link's class list (two tests match the start).
- `<x-rtable sticky>` on 17 long tables: from 40rem up the header sticks below the top
  bar (`--app-header-h`, 4.125rem = `min-h-16` + 2px rule; also the anchor
  `scroll-padding-top`). `app.js` sets `data-overflows` when the table is wider than its
  box: then the box keeps its sideways scroll with a height limit and the header sticks
  inside it; otherwise the box only clips (`overflow-x: clip`). Phone cards and print
  are unchanged. The contact and feedback inboxes are card lists, and there is no
  "tax collected" table, so nothing to make sticky there.
- Tests: `SkeletonComponentTest`, `ClickableCardsTest`, `StickyTableHeadersTest`, and the
  local browser spec `tests/e2e/loading-hover-sticky.spec.mjs` (the Checkout cases use
  a route-intercepted fixture page that mirrors the employer markup with Stripe.js
  stubbed: change the markup in both places).

**Theme choice and phone menu dialogs — code done (2026-12-10), not deployed.**
Views, CSS, JS and tests only: no migration, money, Stripe, auth, fraud prompt, AI
input, eval data or lock change; no new storage key.

- `lg-theme` is `light`, `dark` or `system` ("Match my device", the default; anything
  else saved, empty or blocked storage = system). `system` removes `<html data-theme>`,
  so the existing `prefers-color-scheme` CSS follows the device live. The `<head>` script
  in `brand-head` sets `data-theme` (light/dark) and `data-theme-choice` before paint.
  Logic: `resources/js/theme-core.js` (node-testable), wiring `theme.js`.
- `<x-theme-toggle>` = button (`aria-expanded`, `aria-controls`, name "Theme: <choice>")
  + `fieldset` of three native radios. **Radio `name` must not start with `lg-theme`**
  (`PrivacyAndTermsPagesTest` scans for storage keys). Not repeated inside menus.
- `<x-menu :modal="true" title="…">` makes a phone menu a dialog sheet
  (`resources/js/modal-menu.js`): panel moved to `<body>`, backdrop, everything else
  `inert` **except live regions** (`[data-toasts]`, `[data-toast-live]`, `role=status`,
  `role=alert`, `aria-live`; new ones must match that list), Tab trap, body scroll lock,
  focus back to the button. Only Site menu, tab-bar Menu and More use it.
- Tests: `ThemeToggleTest`, `ThemeScriptTest` (node, `tests/js/theme-harness.mjs`),
  `PhoneMenuSheetTest`, and the local browser specs `tests/e2e/theme.spec.mjs` and
  `tests/e2e/mobile-menu.spec.mjs`. A stale `php -S` on port 8765 (left by a killed
  Playwright run) makes every e2e login fail: `pkill -f "php -S 127.0.0.1:8765"`.

**Print stylesheet and per-page "Last updated" dates — code done (2026-12-09), not
deployed.** Views, CSS, one small JS handler and tests only: no migration, money, Stripe,
auth, fraud prompt, AI input, eval data or lock change.

- One `@media print` block at the end of `resources/css/app.css` (Letter, 0.6in margins,
  black on white by resetting the colour tokens, links as plain text, external URLs
  after the link). Markers: `.print-hide` (off the paper: every `<x-button>`, copy
  button and every secret) and `.print-only` (`<x-print-header>`, "Showing N of M" when
  the server capped a list). `<x-print-header>` is in all three layouts: "Local Goods ·
  uselocalgoods.com · Printed [DC date]" plus "Demo: fictional data · Stripe test mode /
  Simulated payments / Sandbox". **A new view that shows a pay code, link, recovery code
  or key gets `print-hide`** (`PrintSecretsTest`); a new page needs nothing else.
- `app.js` (`beforeprint`/`afterprint`) opens `<details>` and unfolds "Show all" rows for
  the print only. Run `npm run build` after CSS changes (`test:e2e` rebuilds only for JS).
- `<x-last-updated page="…">` reads `config('localgoods.pages_updated')` (privacy/terms:
  `policies_updated`). Update the date when the meaning changes, not for typos. The
  Guide and FAQ pages get an entry when they exist (none exist yet).
- Tests: `PrintStylesheetTest`, `PrintSecretsTest`, `LastUpdatedPagesTest`, and the
  local browser spec `tests/e2e/print.spec.mjs` (PDFs go to `E2E_PDF_DIR`, never committed).

**Automatic retention and a finished Privacy table — code done (2026-12-09),
not deployed.** No migration, money rule, Stripe, fraud prompt, AI input,
eval data or lock change. Finn's decisions: judges anonymized (never
deleted) from 2027-01-31; applications rolling 12 months but everything sent
in 2026 goes on 2027-01-01 (the date first promised); the scheduler always
runs; CloudFront access logging is off; money and audit records "kept for 7
years for accounting and fraud prevention" (no delete code).

- `config/retention.php` holds every period (contact months stay in
  `localgoods.contact_retention_months`); `applications.retain_until` and
  `checker_lookup_days` are gone. `/privacy` reads them all.
- Daily at 03:30–03:35 DC (`RetentionPreview::DAILY_PURGES`, output to
  `storage/logs/retention.log`): `sessions:purge`, `cache:purge-expired`
  (database rows + locks, or files by their stored expiry; incl. IP rate-limit
  keys), `address-lookups:purge`
  (both origins, 30 days), `contact:purge`, `feedback:purge` (12 months),
  `applications:purge` (no `--before` any more). Each has `--dry-run` and
  prints counts only. **A new retention rule = command + entry in
  `DAILY_PURGES` + test + row on /privacy.**
- `retention:preview` = every purge as a dry run + `reviewers:retire` (dry).
  Server: `sudo /var/app/current/scripts/artisan-as-webapp.sh retention:preview`.
- `reviewers:retire` (by hand only, dry run unless `--apply`; refuses before
  judging ends): revokes every judge via `ReviewerLinks::revoke`;
  `--anonymize` (refused before `retention.reviewers_anonymize_after`) sets
  name `Reviewer #id`, email `reviewer-id@retired.invalid`; never the Public
  account's name, **never deletes** (feedback and adjudication votes cascade).
  **Ask Finn before running it with `--apply` on live.**
- `.ebextensions/laravel.config` sets `SESSION_DRIVER: cookie` and
  `CACHE_STORE: file`: `sessions:purge` handles database and file, says
  "not kept on the server" otherwise; `/privacy` and `/account/data` word the
  session line by `session.driver` (only database stores IP + browser string).
- `run-scheduler.sh` exits quietly only when it can't read the properties;
  `demo-activity:tick` and `sandbox:build-template` carry `->when()` on their
  switches. `NoTodoOnPublicPagesTest` sweeps every signed-out page for TODO/FIXME.
- Terms: fees can't be refunded through the app; email us and we'll review.
- Tests: `RetentionPurgeTest`, `PurgeApplicationsTest`,
  `PurgeContactMessagesTest`, `RetentionScheduleTest`, `ReviewersRetireTest`,
  `NoTodoOnPublicPagesTest`, `PrivacyAndTermsPagesTest`,
  `ArtisanAsWebappScriptTest`, `DemoActivityScheduleTest`,
  `SandboxScheduleScriptsTest`.

**Merchant sale pop-up on every merchant page — code done (2026-12-09), not
deployed.** Replaces the dashboard new-order banner. No migration, money, Stripe,
fraud prompt, AI input, eval data or lock change.

- Same query as Redemptions received: `App\Support\MerchantSales::received` (every
  status, both kinds of sale). `merchant.orders.new` (`Merchant\NewOrdersController`,
  GET JSON, `throttle:60,1`, in `SandboxRoutes::ALLOWED`) is **outside
  `role:merchant`**: `App\Support\SaleAlert::merchantFor` decides. Live: the
  signed-in merchant only (judges and other roles 403). In a sandbox: the merchant
  being viewed (`SandboxMerchant::viewed`, moved by Change merchant), whatever role
  the shared session has. Answers carry `merchant` (name).
- `OrderAlertCursor` (highest id seen, **never a count**, plus `scope`) and its
  `message()`: "J.R. just bought … (to go)" / "just paid $X (in person)" only when
  approved; "Waiting for review: … (never "paid")"; "Cancelled: … not owed";
  "Denied: … not owed".
- `x-app-shell` renders `<x-flash host>` on every page (toast area + `<template
  data-toast-template>` + polite `[data-toast-live]`) and, for a merchant
  (`SaleAlert::forPage`), `[data-sale-alert]`. `resources/js/toast.js` (all toast
  wiring; `window.LocalGoods.toast({text})`, never moves focus) and
  `resources/js/sale-alert.js` (10 s while visible; per-tab cursor
  `lg-sale-alert-cursor`; own pay-code sale skipped by id `lg-sale-alert-own`; a
  submit pauses 10 s; sound `lg-order-sound` set on the dashboard). One toast markup:
  `<x-toast>`.
- Held pay-code confirm toast starts "Waiting for review: payment of …".
- Fix (2026-12-10, live bug: after=1962 answered latest 1963, no orders, sale skipped):
  the endpoint reads `latest` **first** and caps the list at `id <= latest`, so every sale
  up to `latest` is listed or counted in `more`; the script moves its cursor only over
  listed sales (to `latest` only when `more` > 0), never to a bare `latest`. Tests:
  `MerchantNewOrdersTest` (sale landing mid-poll), `MysqlSaleAlertRaceTest` (real commit on
  a second connection), `SaleAlertScriptTest`. Live-like e2e:
  `E2E_MYSQL_DATABASE=e2e_<name> E2E_MYSQL_PORT=… npm run test:e2e` (empty local MySQL
  database, cookie sessions; drop it before a MySQL phpunit run on the same server, or the
  `*MigrationSafetyTest`s see its tables and fail). Still open: two sales at one merchant committing out of id
  order (a lower id committing after a higher one was shown) can still be skipped.
- Tests: `MerchantNewOrdersTest`, `SandboxMerchantSwitchTest`, `SaleAlertScriptTest`
  (node, `tests/js/sale-alert-harness.mjs`), and the browser test
  `tests/e2e/merchant-sale-toast.spec.mjs` (`npm run test:e2e`, Playwright 1.56.1,
  local only: scratch SQLite + sandbox folder in the OS temp dir, every key and DB
  setting set explicitly, random demo passwords; never .env's database).

**Employees can stop receiving credits — code done (2026-12-08, ADR 0046), not
deployed.** One additive migration
(`2026_12_09_000001_add_credit_opt_out_to_employees`, snapshot
`before-credit-opt-out`). No money rule, Stripe, fraud prompt, AI input, eval
data or fee rule change. One lock change: `CreditLedger::allocate` and
`allocateMany` now lock the employee row(s) after the employer.

- `employees.credits_opted_out_at` + append-only `credit_opt_out_changes`
  (who, when, which way; **never a reason**). Only `CreditOptOut::stop/start`
  change them (employee row lock).
- **Every allocation goes through `CreditLedger::allocate`**, which refuses an
  opted-out employee (`EmployeeOptedOut`, an `InvalidArgumentException`);
  `allocateMany` checks all of them first. A new allocation path must use the
  ledger. "Everyone enrolled" and the demo activity generator leave opted-out
  employees out (`Employee::receivingCredits()`).
- `/account/credits` (`employee.credits`, `employee.credits.update`, in
  `SandboxRoutes::ALLOWED`), Account menu "Receiving Credits"; stopping uses
  `Confirmations::stopReceivingCredits`. HR: "Opted out" by initials only,
  option/checkbox disabled. Both tables in `DEMO_TABLES`; the log in
  `EMPTY_AFTER_SEED`.
- Shared demo logins can't stop or start it on the live site
  (`DemoLogins::mayChangeCreditSetting`: shown with a note, POST refused with
  `CREDITS_SETTING_LOCKED`, nothing changes); always allowed inside a sandbox.
- Tests: `CreditOptOutTest`, `MysqlCreditOptOutLockTest`,
  `CreditOptOutDemoActivityTest`, `SandboxCreditOptOutTest`,
  `FraudInputCreditOptOutTest`, `CreditOptOutMigrationSafetyTest`.

**Password show/hide — code done (2026-12-08), not deployed.** Views, JS, CSS and
tests only: no migration, money, Stripe, fraud prompt, AI input, eval data or lock
change.

- **Every password input goes through `<x-password-input id autocomplete …>`**
  inside `<x-field>` (never a bare `type="password"`; `PasswordToggleTest` scans
  the views). Its button is named by its visible text ("Show"/"Hide" + sr-only
  " password"), has `aria-controls`, **no `aria-pressed` and no `aria-label`**
  (Finn's decision), and a polite status line `{id}-visibility`. Hidden without
  JS (`.js` on `<html>`); `app.js` resets it on submit, `pagehide` and bfcache
  restore. Only `type` changes. Do not pass `@error` blocks inside the component
  tag: use `{{ }}`.
- Tests: `PasswordToggleTest`, a rule in `AccessibilityAudit`, `FieldControlTest`.

**Form errors announced and linked — code done (2026-12-07), not deployed.**
Views, one helper and tests only: no migration, money, Stripe, fraud prompt, AI
input, eval data or lock change. The approve/decline application forms now use
named error bags (`approve`, `decline`).

- `<x-field>` sets `aria-invalid` and `aria-describedby` (`{id}-hint`,
  `{id}-error`) on its one control through `App\Support\FieldControl`: it
  writes only those two attributes, escapes with `e()`, and throws outside
  production (reports in production) for more than one control, an id that is
  not the field's, or an unreadable tag. **Never hand-write them inside
  `<x-field>`**; `:error="false"` skips the helper (employer allocation).
- `<x-error-summary :fields="[key => label | [label, control id]]" bag prefix
  :others>` is the first child of every form that can show errors (`role="alert"`,
  `data-error-summary`, `data-flash`). List only that form's own fields.
  `AccessibilityAudit` fails a form with an `-error` message and no summary.
- Tests: `FieldControlTest`, `AccessibilityTest` (error forms), `ApplicationQueueTest`.

**"Are you sure?" before actions that can't be undone — code done
(2026-12-07), not deployed.** No migration, money, Stripe, fraud prompt, AI
input, eval data or lock change.

- `App\Support\Confirmations` holds one factory per action (title, one
  sentence with the specifics, confirm label, key). The same object feeds
  `<x-confirm>` and the controller check: `if ($ask =
  Confirmations::x(...)->unconfirmed($request)) return $ask;`. The check runs
  after validation and authorization and before any change. Without
  `confirmed=<exact key>` the request gets `confirm.blade.php`, and nothing
  changes.
- The page never re-posts `Confirmation::NEVER_REPOSTED` or any field
  containing password, secret or token.
- Two-step sign-in is checked in `GuardTwoStepSignIn` (new codes; turning it
  off once it is confirmed). Sandbox Start over is asked only when a sandbox
  exists.
- **A new action that can't be undone uses this, never `confirm()`**
  (`NoNativeConfirmTest`). In views:
  - the form gets `id="{{ $c->formId() }}"`;
  - its submit button gets `data-confirm="{{ $c->dialogId() }}"`;
  - `<x-confirm :confirmation="$c">` goes outside any menu panel;
  - use `:id` and `:form` suffixes when one action appears twice on a page;
  - use `:formaction` for Deny and Reject.

  `AccessibilityAudit` checks the markup on every page it sweeps.
- Tests: `ConfirmActionsTest`, `SandboxConfirmTest`, `ConfirmationTest`,
  `NoNativeConfirmTest`, plus confirmation tests in `CorrectionQueueTest`,
  `ApplicationQueueTest`, `TwoStepSignInTest` and `AdjudicationAdminTest`.
  Test posts to covered routes send `['confirmed' => Confirmations::KEY]`.
  `UsesSandboxes::startSandbox()` always does.

**Contact page and inbox — code done (2026-12-07), not deployed.** One
additive migration (`2026_12_08_000001_create_contact_messages_table`,
snapshot `before-contact-messages`). No money, Stripe, fraud prompt, AI
input, eval data, lock or mail change.

- `/contact` (`ContactController`, `contact` / `contact.store`,
  `throttle:5,10,contact.store`): name, email, organisation (optional),
  `ContactSenderType`, message; UTM values from the page URL (pattern-checked,
  else dropped). Honeypot `website` and a too-fast timing token (under
  `MIN_SECONDS`) answer with the same success and store nothing; a missing,
  tampered or 2-hour-old token is a `form` error. **Never sends email**; the
  page shows one address only, the mailto `config('localgoods.contact_email')`
  under the form. Judges see it read-only (`BlockJudgeWrites` refuses the POST).
  Linked from `layouts/app` header + footer, `guest-shell` and `app-shell`
  footers.
- Inbox `/admin/contact` (`admin.contact.*`, gate `manage-contact-messages`,
  platform admin only; People & Access menu), unread count card on admin Home.
  `contact_messages` is **not** a demo table (Reset demo keeps it), stores no
  IP or browser details. Sandbox: `UseSandbox` shows `sandbox.contact-here`.
- `contact:purge [--dry-run]` deletes messages older than 12 months
  (`localgoods.contact_retention_months`), counts only; daily from the
  scheduler (retention milestone).
- Tests: `ContactPageTest`, `ContactInboxTest`, `PurgeContactMessagesTest`,
  `ContactMessagesMigrationSafetyTest`.

**Payroll report, Taxes and a CRA note for banks — code done (2026-11-14),
not deployed.** Reads and wording only: no migration, money, fee, ledger,
Stripe, fraud prompt, AI input, eval data or lock change.

- `employer.payroll.csv` (`Employer\PayrollReportController`, GET,
  `throttle:30,1`): credit allocations only (one `allowance` entry each) for
  the dashboard's employer, `from`/`to` whole days in DC time (default this DC
  month), rows per employee (`initials()`, `publicNumber()`), a total per
  employee and a grand total; bad dates go back to `#payroll` (error bag
  `payroll`). Rows are built before streaming, so a sandbox reads its own
  file. Judges can download it; in `SandboxRoutes::ALLOWED`.
- `partials/employer-taxes` (employer dashboard after the report, and
  /business-model) and `partials/cra-for-banks` (employer dashboard in a
  collapsed `<details data-cra-details>`, and /business-model). General
  information only: no rates or figures; never say Local Goods qualifies or
  describe the district's income level. The old `data-tax-note` line is
  unchanged. README Business model has one bullet on each.
- Tests: `PayrollReportTest`, `EmployerTaxesAndCraTest`.

**Sandbox: a new shop joins (optional step 8) — code done (2026-11-14, ADR
0045 addendum), not deployed; switched off with the sandbox.** No migration.
Fraud and eligibility prompts (`8d5e1e70`, `458e8c2d`), AI inputs, eval data,
locks and money rules unchanged.

- `sandbox.apply` / `sandbox.apply.store` (`SandboxApplyController`, sandbox
  file only, fixed `new-shop@example.com`, no email, no status link). Public
  `apply.*` stay closed in a sandbox (`apply.status.sign-in` signs in on the
  live guard). `SandboxRoutes::ALLOWED` + the five `bid-admin.applications*`
  routes; checklist `JOIN_STEP` (7).
- Approve inside a sandbox: `MerchantApplications::goLiveInSandbox` in the
  same transaction (refuses outside a sandbox): live at once, merchant with no
  login and no Stripe, so Change merchant can open it. Flash ends with
  `MerchantApplications::SANDBOX_STEPS_SIMULATED`. Live approve unchanged.
- Caps: the AI check shares `CappedClaudeClient`; DC lookups through
  `CappedGeocoder` (`SandboxAddressBudget`, `sandbox.address_lookups_per_sandbox`
  5, `_per_day` 50). Over a cap or DC down: `ADDRESS_NOT_CHECKED`, nothing
  changes, decline still works.
- Live: judge tour step "Merchant Applications" (9 links) and "Employers are
  set up by Local Goods today; self sign-up is planned." (tour + README).
- Test: `SandboxMerchantApplicationTest`.

**Sandbox Stripe Checkout on a separate test account — code done
(2026-11-14, ADR 0045 addendum), not deployed; switched off.** No migration.

- `SANDBOX_STRIPE_ENABLED` (exactly `true`) + `SANDBOX_STRIPE_SECRET`
  (`sk_test_` only, from a **separate** Stripe test account; Beanstalk only,
  never in a deploy file or seeder). Only `SandboxStripe` reads the key, only
  while `Sandbox::active()`; `SandboxStripeClient` = create/retrieve/expire
  Checkout only, through `StripeNotices::quietlyInSandbox`. Live `STRIPE_*`
  stay blanked in a sandbox, so everything else is simulated as before.
  Deploy check refuses the live key as the sandbox key.
- Embedded Checkout first (2026-11-14 update): `SANDBOX_STRIPE_PUBLISHABLE`
  (`pk_test_` only, read only by `SandboxStripe::publishableKey()` inside a
  sandbox; deploy check refuses it = `STRIPE_KEY`); same view and
  `checkout.js` as live; `employer.purchases.checkout` only reads the saved
  session's client secret. Fallback embedded → hosted (no/bad pk, or Stripe.js
  fails: `hosted=1` form) → simulated. Wording only via
  `SandboxStripe::TEST_CARD_HINT`; `customer_email` = `employer@example.com`
  on sandbox sessions only. Tests: `SandboxStripeEmbeddedCheckoutTest`,
  `PublicClaimsSandboxStripeEmbeddedOnTest`.
- Hosted Checkout (the fallback), lines from `StripeCheckout::lineItems`; no webhook:
  `employer.purchases.sandbox-return` → `SandboxCheckout::confirm` (saved
  session only; paid + amount + currency + `lg_sandbox`/token/reference) →
  `markPurchasePaidByStripe` (once). Fallback to simulated: off, bad key,
  Stripe down, 10 Checkouts used (`sandbox.stripe.checkouts_per_sandbox`).
  Employer refunds inside a sandbox are simulated (`CorrectionDecisions`).
  **Never add a webhook in the sandbox Stripe account.**
- Tests: `SandboxStripeCheckoutTest`, `PublicClaimsSandboxStripeOnTest`.
- Merchant role follows the money (2026-11-14, ADR 0045 addendum): the
  Merchant button opens where the sandbox employee last paid since the
  sandbox started (else Farragut Grind); picker beside it; "See this as the
  merchant" on the wallet confirmation. `SandboxMerchant::linkTo` re-links the
  one sandbox merchant login (`merchants.user_id`, sandbox file only); same
  `sandbox.role` POST with `merchant_id`. Test: `SandboxMerchantSwitchTest`.

**"Try it yourself" sandboxes — code done (2026-11-14, ADR 0045), not
deployed; switched off.** No migration. Fraud prompt, signals, AI input, eval
data, locks, judge read-only rules (`BlockJudgeWrites` allowlist) and money
rules unchanged.

- `SANDBOX_ENABLED` (Beanstalk only, default off) and an SQLite PDO driver
  (`Sandbox::enabled()`); off = no button, every `/sandbox*` 404. Check the
  driver on the instance first: `php -r 'var_dump(in_array("sqlite",
  PDO::getAvailableDrivers()));'`.
- `storage/app/sandboxes/`: `template-<DC date>.sqlite` (built by
  `sandbox:build-template`, about 0.5 s and 0.8 MB, scheduler every 5 min and
  by hand `scripts/build-sandbox-template.sh`; **no postdeploy hook** (Finn,
  2026-11-14: `DemoActivityScheduleTest` stays as it is); **never in a web
  request**) and
  `sb-<sha256(token)>.sqlite` + `.json`. The folder is the registry: no
  live-database table. `sandbox:prune` hourly and on every Start.
- `UseSandbox` (web group, between EncryptCookies and StartSession) +
  `Sandbox::activate/deactivate`: default connection `sandbox`, session and
  main cache pinned to the live connection, own cache store in the file,
  session cookie `lg_sandbox_session`, guard `sandbox`
  (`SandboxUserProvider`: sandbox only, `@sandbox.invalid` only, no
  passwords), Stripe keys blanked (`StripeNotices::quietly` refuses in a
  sandbox), `CappedClaudeClient` (10 per sandbox, 100/day; over = existing
  fallback hold). `SandboxRoutes::ALLOWED` = money loop only; everything else
  404 (`sandbox.not-here`). In a sandbox `MerchantFee::showsFiguresTo` is
  false, as for judges: platform figures only (fees, money in hand,
  Operating, sweeps, Stripe balances); each role's own money stays visible
  (`SandboxFiguresVisibleTest`). **A new page a sandbox must open goes in
  `SandboxRoutes::ALLOWED`.**
- `scripts/run-scheduler.sh` always runs the scheduler (since the retention
  milestone); the template build and the demo tick are skipped by the
  schedule while their switch is off. Limits: 10 new per IP per hour (live cache
  store), 1 per browser, 50 at once, 24 h, $5,000 purchase cap.
- Tests: `SandboxWalkthroughTest` (no live writes, no Stripe),
  `SandboxIsolationTest`, `SandboxLimitsTest`, `SandboxTemplateTest`,
  `SandboxScheduleScriptsTest`, `SandboxFiguresVisibleTest`,
  `PublicClaimsSandboxOnTest`; helper
  `Tests\Concerns\UsesSandboxes`.

**BID annual program fee: no free pilot year, charged in Stripe test mode —
code done (2026-11-13, ADR 0044), not deployed; switched off.** One additive
migration (`2026_11_15_000001_add_bid_program_fee`, snapshot
`before-bid-program-fee`). Fraud gate, AI input, eval data, locks, merchant
fee and employer fee unchanged.

- Projection: `bid_program_free_months` removed; every district pays from
  launch. `bid_fee_tiers` has numeric `min_businesses` (the live price).
- `BID_PROGRAM_FEE_ENABLED` must be exactly `true`; **never set it in a
  deploy file or seeder** and never turn it on without Finn's say-so.
  Charges only in Stripe test mode (`BidProgramFee::charges()`).
- `districts.member_businesses` / `program_starts_on`: empty until the
  platform admin sets them (`DistrictProgramSettings`, reason, append-only
  `district_program_changes`); start date fixed once a year is paid.
- `/bid-admin/program-fee` (menu Program group). `BidProgramFees` is the only
  place a payment changes: district lock, unique `fee_key`
  (`district:year`), row reused for every Checkout (hosted). Webhook branch on
  `lg_bid_fee_token`; amount, currency and metadata must match.
- Ledger `bid_program_fee` (platform, `bid_program_fee_payment_id`), counted
  in solvency in-hand/Stripe-in, `recordsAgree`, `stripeEarnedUnswept`,
  reconciliation (own compare, expected balance, dashboard refunds flagged).
  Never refunded in the app; platform admin writes a note only. Demo BID
  admin cap `demo.bid_program_fee_cap_cents` ($5,000).
- Tests: `BidProgramFeeTest`, `BidProgramFeeChargeTest`,
  `DistrictProgramSettingsTest`, `BidProgramFeeBooksTest`,
  `MysqlBidProgramFeeLockTest`, `BidProgramFeeMigrationSafetyTest`.

**Revenue model update — projection and wording only (2026-11-13, ADR
0043), not deployed.** No fee code, ledger, Stripe, migration or database
change; no BID or merchant fee is charged in the app.

- `config/projections.php`: `bid_initiation_fee` removed; `bid_program_fee_pilot`
  ($5,000, Large: Golden Triangle), `bid_program_fee_other` ($2,500, Medium:
  the model has no size for other districts), `bid_program_free_months` (12,
  pilot district only; others pay from launch), `bid_fee_tiers` (display),
  `unspent_never_spent_share` (0.08, capped at `1 − utilization`).
- `BusinessModel`: `bid_fees` a twelfth a month; `unspent_estimate` is display
  only, **never in revenue, EBITDA or break-even** (`BusinessModelTest`). P&L
  row `[data-unspent-estimate]`, note `[data-unspent-estimate-note]`.
- Box, README Business model, MODEL.md, TRANSPARENCY, JUDGES.md say what the
  product does with unspent credits (no expiry; employer's not-yet-given
  credits refunded if asked; employee wallets keep theirs), the state-law
  line and "Local Goods charges no dormancy fees." Base DC-wide break-even
  month 54 (was 56). Tests: `BusinessModelTest`, `BusinessModelPageTest`.

**Plain "How Local Goods makes money" summary — wording and docs only
(2026-11-12), not deployed.** No code, migration, model number or money
change. The employer fee was switched on in Stripe test mode on live on
Thursday evening, 2026-11-12 (Finn's time); keep 2026-11-12 everywhere.

- `/business-model` top box (`projections/partials/how-it-makes-money`,
  `[data-how-it-makes-money]`) and the README "## Business model" opening say
  the same six things; the fee sentence comes from
  `EmployerPlatformFee::status()`, figures from `config/projections.php` and
  the model, always next to "Projection, not results" and `#assumptions`.
  The BID "would receive" a share (planned); the district and unspent-credit
  items were rewritten on 2026-11-13 (ADR 0043, milestone above); ACH is on the roadmap (cards, Apple Pay,
  Google Pay today). README "How it works" item 5 names the employer fee as
  the main revenue line. Test: `BusinessModelPageTest`.

**Employer platform fee: wording follows the setting, ready to switch on
(2026-11-12).** Finn switches it on in Stripe test mode on live after this
deploy (Beanstalk only). No migration or money code change.

- Every "is it on?" sentence comes from `EmployerPlatformFee::status()`
  (/business-model `[data-employer-fee-status]`, Where the Money Is). On, the
  employer dashboard's fee lines carry `data-employer-fee-live` and their
  money mode (`moneyLabel()`, `formLabel()`: "… no real money");
  `PublicClaimsTest` skips only those labelled lines, and
  `PublicClaimsEmployerFeeOnTest` reruns the sweep with the fee on.
  `/security` names no fee either way (`SecurityPageTest` checks both).
- Docs (README, ADR 0042 "Switched on", MODEL.md, STRIPE.md) say switched on
  in test mode on 2026-11-12; switch off by unsetting the variable.
- Demo activity purchase with the fee on: `DemoActivityEmployerFeeTest`.

**Employer platform fee per participating employee — code done (2026-11-12,
ADR 0042), merged to main, not deployed; switched off.**
One additive migration (`2026_11_14_000001_add_employer_platform_fee_to_credit_purchases`,
snapshot `before-employer-fee`). Fraud gate, AI input, eval data, locks,
merchant fee and the percent fee's own code unchanged.

- `EMPLOYER_PLATFORM_FEE_ENABLED` must be exactly `true` (unset = off,
  everywhere); **never set it in a deploy file or seeder** and never turn
  it on without Finn's say-so. Refused together with `PLATFORM_FEE_PERCENT`
  (`EmployerPlatformFee::problem`, in `ProductionConfig`).
- Price = base `projections.assumptions.employer_platform_fee` ($6.00),
  copied onto the purchase. Participants = `App\Support\ParticipatingEmployees`
  only (different employees who got credits in the previous calendar month,
  DC time).
- Charged in `CreditLedger::requestPurchase` after the employer lock: first
  purchase of the month, unique `employer_fee_key`; cancelling only through
  `CreditPurchase::cancelIfPending` (frees the key). Ledger type
  `employer_platform_fee` (platform account) only on payment;
  `CreditLedgerEntry::PURCHASE_FEE_TYPES` where purchase fees are summed.
  Never refundable (refunds cap at credits).
- Off: `[data-planned-fee-preview]` on the employer dashboard, labelled
  "Projection, not results"; link to `/business-model#assumptions` only for
  roles that can open it. `PublicClaimsTest` and `BuyCreditsFlowTest`
  skip only that element.
- Tests: `EmployerPlatformFeeTest`, `ParticipatingEmployeesTest`,
  `EmployerPlatformFeeChargeTest`, `EmployerPlatformFeeDisplayTest`,
  `MysqlEmployerFeeLockTest`, `EmployerFeeMigrationSafetyTest`.

**"Show all (N)" on long lists — code done (2026-11-12), not deployed.** Views, one
component and presentation JS only: no migration, money, route, fraud prompt,
AI input, eval data or lock change.

- `App\Support\ShowMore` (`CAP` 50 rows per list; first rows shown: payouts 3,
  recent redemptions 3, received/history/purchases/recently given/admin Recent
  Activity 5). `<x-show-more>` + `[data-show-more]` in `app.js`: every row is in
  the page, rows past the limit carry `data-more`; without JS nothing is hidden.
  Over 50 the old reload link stays (`?all=1`, `?history=1`; new `all_payouts`,
  `all_recent`, `all_purchases`, `all_given`). Held payments, Fraud Review,
  corrections, applications are never folded; a pending purchase never is.
- Test: `ShowMoreListsTest`.

**Optional two-step sign-in for staff accounts — code done (2026-11-12), not
deployed.** One additive migration
(`2026_11_13_000001_add_two_factor_columns_to_users_table`: Fortify's three
nullable `users` columns, nothing else; snapshot `before-two-step-sign-in`).
No money, Stripe, AI, eval data, lock, password rule, mail guard or origin
lock change.

- Fortify `twoFactorAuthentication(['confirm' => true, 'confirmPassword' =>
  true])`: on only after a code is confirmed; turning on/off and new recovery
  codes need the password. Key and codes encrypted by Fortify with `APP_KEY`
  (**never rotate APP_KEY**: it would also break these). `User::mayUseTwoStepSignIn()`:
  not a judge, not revoked, not one of `DemoLogins` (the platform admin may).
- `GuardTwoStepSignIn` (in Fortify's middleware list) refuses the manage
  routes (403) for anyone else, and Fortify's read-back JSON GETs (QR code,
  secret key, recovery codes) always 404: our page `/account/two-step-sign-in`
  (`account.two-step`, `password.confirm`) shows the QR code/key only while
  setup is unfinished and recovery codes only once, right after they are made.
- Challenge `auth/two-factor-challenge` (code or recovery code); limiter
  `two-factor` 5/min per pending sign-in, plus `auth-forms`. Magic links don't
  go through Fortify's login, so judges are never challenged.
- `demo:seed-accounts` clears the columns on the four shared logins only;
  **no deploy step may touch the platform admin's or any other account's
  two-factor columns** (`TwoStepSignInTest`).
- Emergency: `auth:disable-two-step <email>` (dry run; `--apply`) clears only
  those three columns on one account; refuses unknown emails, demo logins,
  judges and accounts without it; logs user id and role only. In
  `artisan-as-webapp.sh` (exactly one plain email, optional `--apply`).
- Rolling back the code, not the migration, was checked against `2218ec4` on a
  scratch database: a user with it on signs in with the password alone.
- Tests: `TwoStepSignInTest`, `DisableTwoStepCommandTest`,
  `TwoStepSignInMigrationSafetyTest`, `ArtisanAsWebappScriptTest`,
  `SecurityPageTest`.

**Safety guards for the shared demo logins — code done (2026-11-12), not
deployed.** No migration, money rule, Stripe flow, fraud prompt, AI input,
eval data or lock change.

- Reset demo: the `reset-demo` gate also needs `config('demo.reset_enabled')`
  (true only when APP_ENV is local/testing, **no env override**) and refuses
  whenever `app()->isProduction()`. Never add a switch that turns it on live.
- `App\Support\DemoLogins` = the four shared logins (BID admin, employer,
  employee, merchant; platform admin and judge excluded). They can't change
  or reset their password (`UpdateUserPassword`, `ResetUserPassword`;
  `/account` shows a note). `demo:seed-accounts` restores the env password
  anyway on every deploy/config change.
- The demo employer login buys at most `demo.employer_purchase_cap_cents`
  ($5,000) per purchase (validation in `storePurchase` only).
- Tests: `ResetDemoTest`, `AccountPasswordTest`, `DemoPurchaseCapTest`.

**README screenshots, "Run it yourself" and an architecture diagram — docs
only (2026-11-12), not deployed.** No code, migration, money or test change.

- Four PNGs in `docs/screenshots/` (landing map, phone wallet, Fraud Review
  with a held payment, Where the Money Is), taken from a fresh clone in the
  scratchpad with a scratch SQLite and no keys. README "Run it yourself" was
  run from that clone; the full suite needs
  `php -d memory_limit=2G vendor/bin/phpunit` (about 7 minutes) and the
  default `APP_URL`. Mermaid diagram and file list under "Architecture".
  Tests: `PublicClaimsTest`, `OneMinuteSummaryTest` still green.

**Screen-reader names and an axe pass — done (2026-11-11), not deployed.**
Accessible names only; no visible wording, route, money or data change.

- From Finn's VoiceOver notes: the three landing "Request a demo" links say
  "(opens your email)", the wallet balance heading says the amount, and every
  `<x-district-map>` pin has its own `aria-label` (shapes `aria-hidden`).
  axe 4.14 run once locally (20 visits, 0 violations); not in CI. Finn re-tested
  all three fixes in VoiceOver on the live site (2026-11-11). `docs/accessibility.md` is now written around
  what a screen-reader user hears. Tests: `DemoRequestLinkTest`,
  `EmployeeWalletTest`, `DistrictMapPageTest`.

**Apple Pay / Google Pay wording and the dispute gap — docs and copy only
(2026-11-11), not deployed.** No code logic, migration, money or Stripe change.

- Employers can pay for credits by card, Apple Pay or Google Pay through
  Stripe Checkout (enabled in the Stripe Dashboard); bank debits and other
  delayed methods stay off on purpose. README bullet, a `/security` Money
  item (`SecurityController::GROUPS` paths may now be a list), a
  `/coming-next` wallet-card sentence and a "What's not done yet" line:
  card disputes and returned payments aren't handled yet (test mode only).
  Tests: `SecurityPageTest`, `ComingNextPageTest`.

**"Coming next" concept page — code done (2026-11-11), not deployed.** View
and a `Route::view` only: no migration, money, sign-in, fraud prompt, AI
input, eval data or lock change.

- `/coming-next` (`coming-next`): four drawn cards (wallet card, delivery for
  Order to go, residents, AI merchant suggestions), each "Concept, not built"
  at the top and in its `aria-label`. HTML/CSS only; Apple Pay, Google Pay,
  DoorDash Drive and Uber Direct appear as plain text. It must say "We have
  not partnered with any delivery service." and never imply a partnership or
  endorsement; the page never names the director or the district (the README
  names him, with his permission, since 2026-11-15). Keep `$` figures
  away from fee/revenue words (`PublicClaimsTest`). Linked from `/judge` and
  the README. Test: `ComingNextPageTest`.

**Security headers, reporting and a Security & Trust page — code done
(2026-11-10), not deployed.** No migration, money, sign-in, fraud prompt, AI
input, eval data or lock change.

- `SecurityHeaders` (web group only; `/up` and `/stripe/webhook` get none).
  The Content-Security-Policy is **report-only and must stay that way
  before the freeze**; enforcing it needs Finn's say-so. A new outside
  origin (script, frame, API) goes into its policy. HSTS has no preload.
- `/.well-known/security.txt` expires **2027-11-10** (`SecurityTxtTest`
  fails when it lapses); `SECURITY.md` at the root.
- `/security` (`SecurityController::GROUPS`): every claim cites a file,
  `SecurityPageTest` checks the files exist; the SPF/DMARC line rests on
  DNS (Finn checked: SPF `-all`, DMARC `p=reject`). Never add "secure",
  "guarantee" or "bank-grade"; change the list with the protection.
- `.github/dependabot.yml` (weekly; composer patch/minor only). **Dependabot
  PRs are not merged before the Nov 16 freeze.** CI audits production npm
  packages at "high".
- Tests: `SecurityHeadersTest`, `SecurityTxtTest`, `SecurityPageTest`,
  `DependabotConfigTest`.

**Blind adjudication retired — code done (2026-11-09, ADR 0041), not
deployed.** No migration, money, fraud prompt, AI input, eval data, sign-in or
lock change; no adjudication row is written.

- `config('reviewers.adjudication_retired')` is true and has no env override.
  `AdjudicationSet::retired()`; `isOpen()`/`isClosed()` read it, so the stored
  `published` set behaves as closed. **Never write to the adjudication tables
  to close it.**
- `/adjudicate` shows `adjudicate/closed` (200). Voting POSTs redirect there
  after the gate; `/admin/adjudication` is read-only and its POSTs refuse.
  Removed from `/judge`, the tour (8 steps) and the eval pages. Personal
  contacts land on the closed page; links unchanged.
- The notes below on adjudication describe the retired feature. Tests of the
  dormant voting code switch the setting off in `setUp`. Test:
  `AdjudicationRetiredTest`.

**Landing copy no longer rules out a card; roadmap additions — done
(2026-11-10).** Copy only: no migration, money, fraud prompt, AI input, eval
data or lock change.

- "No cards to issue" and "The phone is the card" removed from the landing
  page and the judge tour (a reusable employer-funded prepaid card is on the
  roadmap). README "Where it's going" gains residential property owners
  funding credits, Apple Pay/Google Pay for the card, and delivery partners
  for Order to go, credited to feedback from Mike Maggitti, Executive Director
  of Downtown Visions (named in the README and roadmap with his permission,
  2026-11-15; shown as feedback, never as an endorsement or partnership).
  Test: `LandingPageTest`.

**Request a demo opens an email — code done (2026-11-09), not deployed.**
Front end only: no migration, money, mail setting, mail guard, sign-in,
fraud prompt, AI input, eval data or lock change.

- All three landing "Request a demo" buttons use `App\Support\DemoRequestLink::url()`
  (mailto to `config('localgoods.demo_email')`, default butlerf@cua.edu,
  encoded subject and body). The final section also shows the address as
  plain text. Nothing is sent from the server. Test: `DemoRequestLinkTest`.

**Platform admin Home with live data, errors outside the app folder — code
done (2026-11-09), not deployed.** No migration, money, fraud prompt, AI
input, eval data or lock change.

- `admin-home` read the generator's stored reconciliation (an array) as a
  `?bool`: a `TypeError` once it had run that day. The view now takes
  `['matches']`; **`ActivityStatus::today()` stays an array** (the demo
  activity page needs it). Present since 73aafa1 (Nov 4), not from 8001410.
- `PublicJudgeLink::url()` reports a bad end date or unknown enum on the row
  and returns null, so the card says "Not set".
- Production logs through `with_system_log`: `LOG_CHANNEL` plus ERROR and
  above via PHP's `errorlog`. Exact file on the host not yet confirmed.
- Tests: `AdminHomeLiveDataTest`, `LoggingChannelConfigTest`,
  `CachedBootSmokeScriptTest`. CI job "Cached boot smoke (general
  protection)" runs `scripts/ci-cached-boot-smoke.sh` (CI only).

**Public judge link on the landing page — done (2026-11-09).** No migration,
money, fraud prompt, AI input, eval data, sign-in or lock change.

- `App\Support\PublicJudgeLink::url()` reads `PUBLIC_JUDGE_URL` (Beanstalk
  only; **never ask for, print or commit it**). Not set unless it is exactly
  `https://uselocalgoods.com/judge-access#<id>.<token>` and that token opens
  the public account, so it hides itself after `JUDGING_ENDS_AT` (Finn chose
  to keep that end date for this link too).
- Shown on the platform admin Home and, logged out only, as the landing
  button `rel="nofollow"`. `brand-head` adds noindex on `judge-access.*` and
  for every read-only user.
- Signed in as the public judge, the landing button reads "Continue looking
  around" and goes to `judge.dashboard` (no token; shown even if the link is
  unset). Other signed-in users get no button.
- Public account is shared: it sends feedback but never sees or edits past
  feedback (`FeedbackPolicy::update`, `/account`); `auth-forms` counts it per IP.
- Tests: `PublicJudgeLinkTest`.

**Demo logins' new addresses — code done (2026-11-08, ADR 0040); Finn runs
the update on live.** No migration, money, fraud prompt, AI input, eval data
or lock change.

- `config('demo.previous_emails')` (role → old address, four roles).
  `demo:update-emails` (dry run; `--apply`) writes `email` only, matched by
  role and exact previous address; judges and the platform admin are excluded
  in the query. Link check before and after (8-hex check, never the hash);
  a difference rolls back and exits 1.
- Until it has run, `demo:seed-accounts` skips that role and warns
  (`needs_email_update`), so a deploy makes no duplicates. Old addresses work
  until `--apply`.
- Live, after deploy: RDS snapshot `before-demo-emails`, then
  `sudo /var/app/current/scripts/artisan-as-webapp.sh demo:update-emails`,
  then the same with `--apply`.
- Tests: `UpdateDemoEmailsTest`.

**Demo mail guard — done (2026-11-08).** No
migration, money, fraud prompt, AI input, eval data or lock change.

- `App\Support\DemoMailGuard` (listeners on `MessageSending` and
  `NotificationSending` in `AppServiceProvider`, every environment, no
  switch) refuses any mail with a recipient on an exact domain in
  `config('demo.mail_blocked_domains')`. **Never add uselocalgoods.com, a
  reviewer's domain or a suffix match.** `User::sendPasswordResetNotification`
  skips them too; `Merchant::stripeContactEmail` never hands one to Stripe
  (read only when an account is created). Magic links are never emailed.
- Live check: `sudo /var/app/current/scripts/artisan-as-webapp.sh
  demo:check-mail-guard` (the script only allows the commands it lists).
- Tests: `DemoMailGuardTest`, `ArtisanAsWebappScriptTest`.

**Names removed from git history — done (2026-11-07, ADR 0039).** One
partial history rewrite with Finn's approval; no migration, money, fraud
prompt, AI input, eval data or holdout change. One lock change: the merchant
label lock re-locked at the new labeling commit `37cc902` (rows unchanged).

- Partial `git filter-repo` from `2d585fb` on (old hash `6b68968`, before
  the 2026-11-07 rewrite): 321 of 440 commits got new hashes; the 119
  before it (fraud lock `5f594c1`, the 3 GitHub-signed commits) are
  unchanged. HEAD's tree and the labels blob are
  identical. Old→new table in ADR 0039; the runbook keeps old hashes.
- **Never rewrite history again without Finn's say-so.** The old working
  copy holds the old history: never push from it or pull into it.
- Still open: GitHub Support purge (runbook step 8), old-URL check (step
  10), deleting the backup and scratch files (step 9), feedback SHAs (Finn,
  in `/admin/feedback`).

**Custom domain uselocalgoods.com — code done (2026-11-06, ADR 0037);
switch made by Finn in the consoles.** No migration, money, fraud prompt, AI
input, eval data or lock change.

- APP_URL = `https://uselocalgoods.com` (Beanstalk only). CloudFront can't
  tell Laravel the visitor's host, and the session cookie is host-only, so a
  second address breaks forms: every other host gets a 301 from the
  CloudFront Function `infra/cloudfront/canonical-host.js` (viewer request;
  `CanonicalHostFunctionTest` runs it with node). **Never redirect
  `/stripe/webhook` or `/up`**; keep `SESSION_DOMAIN` unset.
- External return URLs via `AppUrl::route` (Checkout, onboarding). Old
  address in `config('app.previous_urls')` (feedback links).
  `ProductionConfig` refuses a non-https APP_URL. Judge links are
  path-based, so old ones still work: never press New link for this.
- Stripe webhook destinations: edit the URL in place (keeps the secret).
- Tests: `CustomDomainTest`, `CanonicalHostFunctionTest`.

**Prof. Yoest's asks — done (2026-11-06).** No migration, money, fraud
prompt, AI input, eval data, holdout or lock change.

- PHP: `^8.4.1` with `config.platform.php` 8.4.1 (20 locked Symfony 8.1
  packages need it); CI job "Composer (declared PHP minimum)" runs
  `validate --strict`, `why-not --locked php <min>` and
  `check-platform-reqs --lock`. Live Beanstalk platform not pinned in the
  repo: confirm in the console.
- "Local Goods in one minute": `partials/one-minute-summary` on `/judge`, same
  text as the README's first section (`OneMinuteSummaryTest`). Change both
  together; never imply the BID endorses or partners with us.
- History: `docs/history-rewrite-runbook.md` was carried out on 2026-11-07
  (ADR 0039, milestone above). Never print the names; the runbook's script
  prints counts only.
- Security: 5 Symfony 8.1 packages patched for 10 advisories (patch
  releases only; table in TRANSPARENCY.md "Symfony security advisories
  (2026-11-06)"). The CI Composer job runs `composer audit --locked`, so a
  new advisory fails the build: patch/minor within PHP 8.4.1, ask Finn
  before a major.

**Grouped admin menu and admin Home pages — done (2026-11-04, ADR 0035).**
Front end and routes only; no migration, money, fraud prompt, AI input, eval
data or lock change.

- `Role::navigationGroups()` (BID admin, platform admin; judges viewing as BID
  admin get the BID subset) rendered by `<x-nav-groups>` in the sidebar and the
  phone Menu sheet; `navigation()` is the flat list. **A new admin page must be
  added to a group** (`AdminMenuCoverageTest`); a menu page's `<title>` and
  `<h1>` equal its Title Case label (old heading goes in a line under it).
- Homes: `/admin` (platform) and `/bid-admin/home` (`bid-admin.home`, role
  `bid_admin`; landing for BID admin and judges viewing as one). `/bid-admin`
  stays Fraud Review. Cards read stored data only, never Stripe
  (`AdminHomeTest`); accounts table at `/admin/accounts`.
- Menu says "Fee Settings" on every platform-admin page, so `mentionsFees` in
  `BuyCreditsFlowTest` reads the page body only.
- Not yet tried in a real browser or with a screen reader.

**Redemption refund lock order and MySQL-only test assumptions — done
(2026-11-02).** No migration; fraud prompt, AI input, eval data, holdouts and
locks unchanged. One money change: `approveRedemptionRefund` locks the
redemption, payout and (simulated only) merchant before `claim()`, as
`approveEmployerRefund` does. Without it, two simulated refunds at one merchant
at the same moment could leave it below zero, and `SolvencyGuard` can't see
that because it reads the same snapshot. Test: `MysqlRedemptionRefundSnapshotTest`.

- `StripeFunding::claim` had the same shape and could claim one purchase
  twice; fixed 2026-11-04. **Lock order everywhere: employer, employee,
  purchases, then everything else** (a redemption refund, which never touches
  the employer or purchases: employee, redemption, payout, merchant). A new
  transaction that locks these rows must follow it. `lockEmployer` and
  `lockPurchases` in `StripeFunding` come first in `redeem` (cleared only) and
  in `decide` (approve only), with Stripe on; `requestPurchase` and
  `markPurchasePaidByStripe` lock the employer first. Never put the AI call or
  Stripe inside these transactions. Test: `MysqlStripeFundingSnapshotTest`.
  Deadlock runs and their limits: TRANSPARENCY.md and ADR 0028. Say "no
  deadlocks in these runs", never "deadlock-free".
- A MySQL test that commits a competing change from a hook must check the hook
  ran before it can fail on anything else, or it can fail on old code for the
  wrong reason. `MysqlRedemptionRefundSnapshotTest` fires at the first lock.
- A locking read sees the latest commit; a plain read after it doesn't. In a
  money transaction take every lock a check depends on before the first plain
  read.
- Tests: pick a row with `orderBy('id')`, never a bare `first()`, and use real
  ids. To check by hand: MySQL with `auto_increment_increment=7`,
  `--order-by=random`, and SQLite with `PRAGMA reverse_unordered_selects=ON`.

**Account menu, pay-code dialog and wallet tabs — done (2026-11-02).**
Front end and copy only; no migration, money, fraud prompt, AI input, eval
data or lock change.

- Account menu: everyone gets Your account, What we store about you
  (`/account/data`, `account.data`, GET only, also on the personal-contact
  allowlist), Help and feedback (`/account#feedback`), public site, Log out;
  employees add Your receipts (`wallet#history`), merchants Payout history
  (`#payout-history`). Judges see the same menu. **Rejected (decisions
  table):** sign out of other devices (needs `AuthenticateSession` in the
  web group, which changes every session including judges' magic links, for
  a fictional-account demo), two-factor sign-in (later built as optional
  two-step sign-in, 2026-11-12), change name/email, device
  list or login history, download/delete my data, notification preferences.
- Pay-code dialog: `partials/pay-code-not-valid-dialog` has no variables, so
  it is identical for every refusal; shown only for `PayCodes::NOT_VALID`.
  The rate-limit message stays inline (`role="alert"`). Inline message kept
  as the no-JS fallback. Tests: `PayCodeNotValidDialogTest`.
- Wallet tabs: icon, label, one-line description, check mark on the
  selected tab (`WalletTabsTest`); keep the attribute line layout that
  `PayInPersonWalletTest` matches.
- Not yet tried in a real browser or with a screen reader.

**Two separate Stripe balances: customer funds and Local Goods Operating
— done (2026-11-01, ADR 0034).** One additive migration
(`2026_11_02_000001_add_operating_account`, snapshot
`before-operating-account`). Fraud prompt, signals, AI input, eval data,
holdouts, locks and adjudication unchanged; merchant payouts and employer
refunds unchanged.

- Platform balance = customer funds account. `OperatingAccountSetup`
  makes Local Goods Operating (v2, no dashboard, **never a bank account**,
  one per environment, `operating_accounts`, kept by Reset demo) from a
  button on Reconciliation. Gateway: `createOperatingAccount`,
  `retrieveAccountBalance` (v1 `/balance` + `Stripe-Account`).
- Sweeps: `OperatingSweeps` only (`sweep-operating-funds`, platform admin,
  reason, Review → Confirm against `reviewed_against_cents`). Reserve
  (row + `operating_sweep` line inside `SolvencyGuard::transaction`), then
  transfer after commit; refusal → `operating_sweep_returned`; lost answer
  stays pending (unique `open_key`), "Retry owed transfers" resends. Only
  Stripe-earned money is swept in Stripe mode. **Destination only from
  `OperatingSweeps::destination()`** (refuses a merchant's account;
  `FraudGateTest` allows this one other `createTransfer` caller).
- Solvency: money in hand = customer funds account; `sweptCents`; both
  types in `ACCOUNT_OF_TYPE` (platform), `MONEY_IN_HAND_TYPES`,
  `SWEEP_TYPES`. `operating_sweeps` in `DEMO_TABLES`/`EMPTY_AFTER_SEED`.
- Reconciliation: expected platform balance net of sweeps; sweeps matched
  both ways (`lg_sweep_key`); Operating balance = sweeps sent (note if a
  Reset since it was made).
- Screens: Where the money is (two accounts, real balances via
  `AccountBalances`, staff only, cached 60s; `EarnedMoney` from ledger and
  fee audit log, never "ongoing income" with fees off; sweep history;
  judges words/counts only). Employer Buy credits/receipt
  (`partials/customer-funds-note`), Checkout `custom_text`
  (`StripeCheckout::CUSTOMER_FUNDS_MESSAGE`), merchant payout rows.
  **With no fee earned, employer and reconciliation pages never say "fee"**
  (`BuyCreditsFlowTest`): say "money Local Goods has earned".
- Live: the only earned money is $0.16 from the three-minute fee test
  (Oct 28, redemption #1841), kept as earned (decisions table) and swept
  by Finn after deploy. Trials: `scripts/stripe-trial-operating-account.php`,
  `scripts/stripe-trial-small-sweep.php`.
- Tests: `OperatingAccountMigrationSafetyTest`, `OperatingAccountSetupTest`,
  `SolvencySweepTest`, `OperatingSweepTest`, `OperatingSweepReconciliationTest`,
  `WhereTheMoneyIsAccountsTest`, `CustomerFundsNoticeTest`.

**Customer funds, operating funds and the solvency rule — done
(2026-10-30, ADR 0033).** One additive migration
(`2026_11_01_000001_add_solvency_checks`, snapshot `before-solvency`).
Fraud prompt, signals, AI input, eval data, holdouts, locks and
adjudication unchanged.

- Tranches: `App\Services\Solvency\LedgerTranches` (a line's tranche is
  its account; platform = operating, everything else = customer funds).
  **A new entry type must be added to `ACCOUNT_OF_TYPE`**
  (`LedgerTranchesTest`).
- Rule: money in hand (paid purchases + platform fees − payouts +
  reversals/refund reversals − employer refunds) ≥ promised (each
  employee/employer/merchant account above zero only + held redemptions +
  open refund holds + operating), at every moment; we expect exactly 0
  (more = "not balanced"). Stripe floor: Stripe out ≤ Stripe in.
  `SolvencyCheck::now()` (cheap), `history()` (replays by `created_at, id`,
  one moment per timestamp), `recordsAgree()`.
- Guard: `SolvencyGuard::transaction($what, fn)` around every money
  operation we decide (CreditLedger purchase/payPurchase/allocate(Many)/
  payout, `RedemptionService::redeem`, `RedemptionReviewService::decide`,
  `CorrectionDecisions` refunds and close). It reads once, at the end,
  inside the transaction (**never before the operation's locks**: MySQL
  snapshot). It refuses a shortfall bigger than `SolvencyGuard::known()`
  (the last stored run). `beforeTransfer` in `MerchantPayouts::sendOne`;
  `afterRecorded` for Stripe-reported money (never refuses). The seed runs
  `paused()` and must pass `history()`. Kill switch
  `SOLVENCY_GUARD_ENABLED`; `config/solvency.php` `tick_check` (history
  every tick, default, or current plus daily history).
- `ledger:check-solvency [--trigger=deploy] [--no-record]` stores on
  `solvency_checks` (in `DEMO_TABLES`/`EMPTY_AFTER_SEED`), exits 1 on
  failure; the deploy hook runs it with `|| true`. The demo tick checks
  before and after and halts the day on failure.
- Simulated refund of a paid-out sale (supersedes part of ADR 0028):
  covered by `owedSimulatedCents` first, the rest a simulated pull-back
  (`refund_reversal` on the latest simulated payout, "simulated, no real
  money"); never below zero, never from Stripe-owed money.
- Seed: Pattern B $70 → $60 when it would overdraw (fixed-date seed
  byte-identical; `DemoSeedSolvencyTest` covers known-bad dates).
- Page `/where-the-money-is` (`money`; judges, BID admin, platform admin;
  judges see no operating or money-in-hand figures), POST
  `admin.solvency.run` (`run-solvency-check`, platform admin).
- Tests: `LedgerTranchesTest`, `SolvencyRuleTest`, `SolvencyHistoryTest`,
  `SolvencyGuardTest`, `SolvencySimulatedModeTest`,
  `DemoActivitySolvencyTest`, `DemoSeedSolvencyTest`,
  `WhereTheMoneyIsPageTest`, `SolvencyMigrationSafetyTest`.

**Live demo activity in Stripe test mode — done (2026-10-29, ADR 0032),
off until Finn switches it on.** One additive migration
(`2026_10_31_000001_add_demo_activity`, snapshot `before-demo-activity`).
Fraud prompt, signals, AI input, eval data, locks and adjudication
unchanged; money logic unchanged apart from one gateway method.

- `App\Services\DemoActivity\ActivityGenerator` (tick every 5 min, weekdays
  07:00–19:00 DC): normal services only (`requestPurchase` +
  `StripeTestPayments`, `allocateMany`, `redeem`, `PayCodes`,
  `CorrectionRequests` as the Farragut Grind login). **Never decides**
  (no approve/deny/refund decision; a source scan checks). Never Jordan or
  the collusion pattern members (`demo_activity.excluded_employees`).
- `DayPlanner` is pure (same date, same plan); about every other day one
  slot is "planned as unusual" (recorded, never told to the AI).
- `StripeGateway::createTestPayment` (pm_card_visa, Checkout's metadata +
  `lg_demo_activity`), only from `StripeTestPayments`; the webhook marks
  the purchase paid. Restricted keys need PaymentIntents: Write.
- Safety: `DEMO_ACTIVITY_ENABLED` (default false; **never set it in a
  deploy file or seeder**, a test checks), `DEMO_ACTIVITY_ENDS_ON`
  (2026-11-30), test mode only, caps in `config/demo_activity.php`, queue
  caps (>5 held / >3 open refunds), day stops after 3 failures or two
  reconciliation mismatches (a mismatch that is only webhooks on their way,
  `only_awaiting_webhooks_since` in the report, isn't counted for
  `webhook_grace_minutes`; re-checked after a tick sends transfers), unique
  (day, slot) claims, tick always exits 0.
- Marked: `isGeneratedDemoActivity()` on `Redemption`/`CreditPurchase`
  (eager-load `demoActivity`), `<x-demo-activity-badge>`; allowances aren't
  marked. `partials/waiting-for-a-person` (`WaitingForAPerson`) on the
  admin home, fraud review, corrections queue and the status page.
- Status: `/bid-admin/demo-activity` (read-only, judges via View as),
  `demo-activity:status`, `demo-activity:tick --dry-run`.
- Scheduling: `.platform/hooks/predeploy/02_scheduler.sh` (+ confighook)
  writes `/etc/cron.d/local-goods-scheduler` → `scripts/run-scheduler.sh`
  (reads Beanstalk properties each minute, no PHP unless the switch is
  true, `schedule:run` as webapp; the user switcher only by full path,
  runuser → su → sudo, exit 1 + "FAILED" line if none: cron's PATH has no
  /usr/sbin). **The hook must never fail a deploy**
  (no `set -e`, ends `exit 0`; `DemoActivityScheduleTest`). Logs:
  `storage/logs/scheduler.log`, `storage/logs/demo-activity.log`.
- Tables in `DEMO_TABLES` (front) and `EMPTY_AFTER_SEED`.
- Tests: `DemoActivityPlanTest`, `DemoActivityPurchaseTest`,
  `DemoActivityTickTest`, `DemoActivitySafetyTest`,
  `DemoActivityFraudInputTest`, `DemoActivityPageTest`,
  `DemoActivityBadgeTest`, `DemoActivityScheduleTest`,
  `DemoActivityMigrationSafetyTest`; helper `Tests\Concerns\RunsDemoActivity`.

**Districts, partnerships and merchant joining — done (2026-10-28, ADR
0031).** Three additive migrations (`2026_10_30_000001…000003`, snapshot
`before-districts`). Fraud prompt (`8d5e1e70`), eligibility prompt
(`458e8c2d`), signals, AI inputs, eval data and locks unchanged.

- `districts`: the Golden Triangle row, copied from
  `data/sources/golden_triangle_bid.geojson` (hash, source, dates;
  `config/districts.php`). Never fetched at runtime. Merchants have
  `district_id`, `latitude`/`longitude`, `district_approved_at`, `live_at`;
  employers have `district_id` (program district). Demo points:
  `DatabaseSeeder::DEMO_COORDINATES` (all inside; two demo addresses moved).
- `App\Services\Districts\DistrictRules` is the one place for the rules:
  approve only inside (`approveMerchant` + `Merchant` saving hook);
  `ensureRedeemable` is the one line at the top of `RedemptionService::redeem`
  (refuses before scoring; employers with no district are unrestricted);
  `PayCodes` checks before issue and before the claim; wallet lists
  `Merchant::redeemableFor`. Never pass district fields to signals or the
  AI (`FraudInputDistrictTest`). Test merchants for the seeded employee use
  `Tests\Concerns\PlacesMerchantsInTheDistrict`.
- Partnerships: `PartnershipSettings` only (BID or platform admin, reason,
  reviewed change id, status forward only), append-only
  `partnership_changes`; unique `exclusive_active_key` (set by the model)
  = one active exclusive per district. `PartnershipRevenueShare` reads
  platform ledger lines, display only. `/bid-admin/partnership`: judges see
  words, no figures.
- Addresses: `DcMarGeocoder` (MAR address points layer on DC GIS, keyless;
  citizenatlas is retired, MAR 2 needs a key) → `AddressLookup`
  (`address_lookups`; checker rows keep no typed text) → `DistrictCheck`
  (same `isInside` as approval). Tests: `Tests\Concerns\FakesDcAddresses`
  (prevents stray HTTP).
- Joining: `/apply` (prototype notice first, "I understand this is a
  prototype", privacy note, honeypot `website`, 3 per 10 min per IP; no
  AI or email on sending; since ADR 0047 step 9, one DC address lookup). `MerchantApplications` is the only status changer
  (applied → eligibility_checked → bid_approved | declined →
  stripe_onboarding → live; conditional UPDATE + append-only event). Status
  link `/apply/status#<id>.<token>` (hash only; JS `form[data-status-link]`).
  The AI only suggests (name, address, category, empty activity; never the
  answer or email). Queue `/bid-admin/applications` (`decide-merchant-applications`;
  judges: masked email, disabled). Go live: one line in
  `StripeOnboarding::apply` → `goLiveIfReady`. `applications:purge`
  and `address-lookups:purge` run daily (retention milestone). Test helper `Tests\Concerns\MakesApplications`.
- Demo: one demo partnership and two `is_sample` applications, all
  labelled; partnership and application tables are in `DEMO_TABLES` and
  `DemoResetter::DISTRICT_TABLES` (seed-if-empty adds just them).
- Pages: `/district` (SVG from the stored polygon, `<x-district-map>`,
  group with linked pins, text alternative, checker), `/who-does-what`
  (8 steps, `[data-tabs]`), `/bid-admin/impact.csv` (aggregates only).
- Tests: `DistrictBoundaryTest`, `DistrictRulesTest`, `FraudInputDistrictTest`,
  `DistrictCheckTest`, `DistrictMapPageTest`, `PartnershipTest`,
  `PartnershipPageTest`, `PartnershipRevenueShareTest`,
  `MerchantApplicationPipelineTest`, `ApplicationEligibilitySuggestionTest`,
  `ApplyFormTest`, `ApplicationStatusLinkTest`, `ApplicationQueueTest`,
  `PurgeApplicationsTest`, `MerchantJoinOnboardingTest`, `DistrictsDemoTest`,
  `WhoDoesWhatPageTest`, `ImpactExportTest`, `DistrictsMigrationSafetyTest`.

**Business model and projections — done (2026-10-28, ADR 0030).** No
migration; money logic, ledger, Stripe, fee settings, fraud prompt, AI
input, eval data and locks unchanged.

- One source: `config/projections.php` (each assumption: low/base/high,
  unit, `source_url` or exactly "Assumption: to validate in customer
  discovery", note, `verified_on`). Only `demand`/`revenue` groups vary
  by case. Scenarios a/b/c (`bids_by_year_end`); card issuing off.
  Go-to-market keys under review: `account_manager_bids_per_manager`,
  `sales_cost_per_new_employer`, `bid_launch_cost`.
- `App\Support\Projections\BusinessModel` (pure, 72 months, P&L 48;
  never reads MerchantFee/PlatformFee/ledger/Stripe, nothing in
  `app/Services` calls it), `Projection`, `WhatItTakes` (scenario A, one
  BID at full ramp, searched), `Figures`, `ProjectionDocs`. Customer funds
  and breakage are never revenue.
- Pages: `/projection` public, district numbers only; `/business-model` and
  `/business-model.csv` for judge, BID admin, platform admin (personal
  contacts refused by their middleware). "Projection, not results" on
  every screen. Fee/revenue/profit figures only there and in the README
  `## Business model` section (`PublicClaimsTest`).
- **After changing an assumption run `php artisan projections:docs`**
  (rewrites the marked blocks in README and `docs/finance/MODEL.md`;
  `BusinessModelDocsTest` fails until you do).
- Tests: `BusinessModelTest`, `ProjectionsConfigTest`,
  `ProjectionFiguresTest`, `ProjectionPageTest`, `BusinessModelPageTest`,
  `BusinessModelDocsTest`.
- Tests that spend seeded balances seed on a fixed date
  (`Tests\Concerns\SeedsOnAFixedDate`, 2026-10-24): the seed's 8-week
  window gives one allowance fewer once its start crosses a month.

**Merchant fee, ready but at 0 — done (2026-10-24, ADR 0029).** One
migration (additive: `merchant_fee_changes`, redemption fee snapshot
columns, `merchant_payouts.fee_cents`, `corrections.fee_cents`, all 0).
Fraud prompt (`8d5e1e70`), signals, AI input, eval data, locks,
adjudication, `TransferGate` and the employer `PlatformFee` unchanged.

- Setting: `App\Support\MerchantFee` (bps ≤ 1000, fixed ≤ 100¢; fee =
  min(total, half-up(total × bps) + fixed), on the total incl. tax). The
  newest `merchant_fee_changes` row is the fee, no row = none (append-only
  audit log, not a demo table). Only `MerchantFeeSettings::change`,
  platform admin (`change-merchant-fee`), reason, reviewed-against id.
  `/bid-admin/fees`: Review (writes nothing) → Confirm (checkbox).
  **Never set a nonzero fee on live or in a seeder** (`MerchantFeeSeedTest`);
  tests use `Tests\Concerns\SetsMerchantFee`.
- Snapshot on the redemption in `RedemptionService::redeem` (`?MerchantFee
  $fee`; pay code confirm passes the one shown, `fee_change`, else
  `PayCodeController::FEE_CHANGED`). **Never pass the fee to signals or the
  AI** (`FraudInputMerchantFeeTest`).
- Ledger: `creditMerchant` adds `merchant_fee` (−) / `platform_merchant_fee`
  (+, platform) when the fee > 0. Stripe row = total − fee (`fee_cents`),
  no row when that is 0; `unclaimedCents` counts amount + fee. Refunds:
  `CorrectionLimits::feeShare` (cumulative, stored on the correction),
  `merchant_fee_returned` / `platform_merchant_fee_returned`, reversal =
  refund − share, `fee_only` action when that is 0. Invariant unchanged.
- Reconciliation: transfer + fee = redemption total; platform fee lines =
  cleared fees − completed refund shares; "includes $X fees kept".
- Screens: merchant fee sentence, Sale / Local Goods fee / You receive
  (`partials/merchant-fee`) on cleared rows, Stripe payouts, pay code
  review; CSV `Local Goods fee`, `You receive` after `Total`. **Judges
  count as the public: no fee figures for them** (`MerchantFee::showsFiguresTo`,
  `PublicClaimsTest` sweeps judge pages). README/TRANSPARENCY words only.
- Merchant "Cleared sales this month" net of completed refunds (Sales,
  Refunds, Net), `CompletedRefunds` timing.
- Tests: `MerchantFeeTest`, `MerchantFeeSettingsTest`, `MerchantFeeSaleTest`,
  `MerchantFeeRefundTest`, `MerchantFeeReconciliationTest`,
  `MerchantFeeDisplayTest`, `FraudInputMerchantFeeTest`, `MerchantFeeSeedTest`,
  `MerchantFeeMigrationSafetyTest`, `MerchantClearedNetOfRefundsTest`.

**Refunds and corrections — done (2026-10-24, ADR 0028).** One
migration (additive: `corrections`, `correction_items`,
`correction_actions`, nullable `credit_ledger_entries.correction_id`).
Fraud prompt (`8d5e1e70`), signals, eval data, locks, adjudication,
`TransferGate`, `RedemptionService` and `MerchantPayouts` unchanged.

- Requests: `CorrectionRequests` (employee/merchant on a cleared
  redemption, merchant on a Stripe payout, HR on unspent credits); own
  items only (404), `throttle:5,1,<name>`, one open per item via the unique
  `corrections.open_key`. Shared `partials/correction-request` (judges get
  disabled fields, no form). Asking moves no money.
- Decisions: `CorrectionDecisions`, **platform admin only**
  (`decide-corrections`), always a reason the requester sees. Queue
  `/bid-admin/corrections` (BID admin and judges read-only). Statuses
  requested → approved → processing → completed/failed, rejected, closed
  (Close releases employer holds; refused while a step is unknown).
- Approval: claim (requested only) + lock the item + re-check every
  counted correction (`CorrectionLimits`: amounts, item quantities,
  cumulative snapshot tax, each payment's `refundableCents`). Stripe after
  commit in `CorrectionProcessor` (key per action/attempt, never throws).
- Redemption refund: sent transfer → `reverseTransfer`, ledger on
  `transfer.reversed` (`refund`, `merchant_refunded`, `refund_reversal`);
  simulated → at once, netted from the merchant; not-yet-sent or
  dashboard-reversed payout → refused (`NOT_SENT_YET`,
  `REVERSED_IN_DASHBOARD`). Employer refund: hold at approval, newest
  payment first, credits only, `createRefund`, `refund.created/updated/failed`.
  Merchant adjustment reuses `MerchantPayouts::send` on the owed row.
  `CreditPurchase::unclaimedCents` subtracts refunds.
- Webhook: `transfer.reversed` records our reversals first; the old
  "owed again" path only for unexplained reversed money. Reconciliation
  matches reversals and refunds; Tax collected is net of refunds
  (`net_tax_cents`, by `completed_at`); CSV has refund rows.
- Never send corrections to the AI (`FraudInputCorrectionsTest`).
  Seed: one completed partial refund (Cold brew + tax) and one rejected
  request at Farragut Grind, never Jordan; tables in `DEMO_TABLES` and
  `EMPTY_AFTER_SEED`. Tour step 8. Stripe trial fixtures in
  `tests/Fixtures/stripe/corrections/` (scrubbed; `StripeTrialFixturesTest`).
  Tests: `CorrectionRequestTest`, `RedemptionRefundTest`,
  `EmployerRefundTest`, `MerchantAdjustmentTest`, `CorrectionRetryTest`,
  `CorrectionWebhookTest`, `CorrectionReconciliationTest`,
  `CorrectionTaxTest`, `CorrectionQueueTest`, `CorrectionPrivacyTest`,
  `CorrectionsDemoTest`, `CorrectionsMigrationSafetyTest`,
  `MysqlCorrectionLockTest`. Test helper `Tests\Concerns\MakesCorrections`.
- Spending figures (BID impact, participation, employer, landing totals,
  recirculation input) are net of completed refunds via
  `CompletedRefunds` (ledger `merchant_refunded`, dated when completed),
  labelled "net of refunds"; visits unchanged (`SpendingNetOfRefundsTest`).

**DC sales tax at redemption — done (2026-10-24, ADR 0027).** One
migration (additive: `merchant_products.tax_category` backfilled from the
merchant; item category/rate; `tax_basis`, `subtotal_cents`, `tax_cents`,
`tax_lines` on redemptions and pay codes). Fraud prompt (`8d5e1e70`),
signals, eval data, ledger rules, webhook, `TransferGate` and
reconciliation unchanged.

- `amount_cents` stays the total (subtotal + tax): the AI, ledger debit,
  merchant earning and Stripe transfer all use it as before. **Never add
  tax fields to the AI input** (`FraudInputTaxTest`).
- Rates only in `config/tax.php` (basis points, `effective_from` in DC
  time, sources, `verified_on`); a change is a new row. Prepared food 10%,
  general 6% then 7% from 2027-10-01 (OTR's own notice conflicts: body says
  2026, banner/FAQ say 2027; we follow the banner), exempt 0%.
  `App\Support\SalesTax` (per category on its subtotal, half up) and
  `TaxBreakdown` (snapshot; `added`, `included`, null = before tax display).
- Tax is added on menu items only; a typed-in amount or Other amount is
  the shop's total, "Amount includes any tax charged by the shop."
  `RedemptionBasket::build` returns `tax`; `redeem(..., ?TaxBreakdown $tax)`
  (default included) checks items + tax = amount and writes the columns.
  Pay codes fix tax at issue and confirm with it.
- Screens read only the snapshot (`partials/tax-breakdown`). Merchant:
  Tax collected (`MerchantTaxSummary`, cleared `added` orders, this and
  last month), `merchant.redemptions.csv` (initials, formula guard), menu
  tax category with "Confirm this with your accountant." Employer: one
  note, no numbers (`EmployerTaxNoteTest`). Never "tax-free", never tax
  advice: merchants file and remit.
- Demo: `DEMO_MENUS` optional 4th value overrides the default category;
  seeded typed-in rows are `included`; `DemoHistorySeeder::TAXED_ORDERS`
  adds three taxed Farragut Grind orders (never Jordan). Tour step "See tax
  at checkout".
- Tests: `SalesTaxTest`, `SalesTaxRedemptionTest`, `SalesTaxDisplayTest`,
  `MerchantTaxTest`, `EmployerTaxNoteTest`, `FraudInputTaxTest`,
  `SalesTaxDemoTest`, `SalesTaxMigrationSafetyTest`.

**Phone-first pass — done (2026-10-24).** Front end only: no route,
controller logic, money, Stripe, prompt, eval, lock or migration change.
Checks that ran: `docs/accessibility.md` "Phone-first pass".

- Tables: one pattern. `<x-rtable label="…">` around
  `<table data-rtable="stack">`; below 640px each row is a card. Every
  body cell needs `data-label="Column"`, `data-primary` (card title) or
  `data-label=""` (actions). Only a short table that fits 320px may be
  `data-rtable="fit"`. `ResponsiveTablesTest` sweeps every page.
- Long emails/links: `<x-breakable :value>` (`<wbr>` after @ . / _ -);
  ids: `wrap-anywhere-safe`. Never `break-all` (a test checks). Tests
  that look for an email must strip `<wbr>` (`EmployeeNamePrivacyTest`
  does).
- Phones: every `x-button` size and select is 44px; standalone links use
  `tap-target`; summaries and checkbox/radio rows are 44px (rules in
  `app.css`). Fields are at least 16px. Page titles use `text-title`
  (clamp). Hover tooltips also open on tap (`data-bar`).
- Safe areas: the app-shell footer (demo notice, now shown on phones
  too) carries `pb-[calc(10rem+env(safe-area-inset-bottom))]`; tab bar,
  toast and Feedback button use the insets. Honesty lines must never sit
  in anything hidden on phones (`PhoneHonestyTest`).
- Desktop (1280px) unchanged: before/after screenshots match apart from
  sub-pixel kerning around `<wbr>`.

**Pay in person with pay codes — done (2026-10-23, ADR 0026).** One
migration (`pay_codes`, `redemptions.channel` default `to_go`, additive).
Fraud prompt (`8d5e1e70`), signals, model, eval data, ledger rules,
webhook, reconciliation logic and `TransferGate` unchanged.

- Wallet tabs: Order to go (old flow, default; `?merchant=`, `?q=` land
  there) and Pay in person (`?tab=in-person`, `pay_merchant=`, own error
  bag `payCode`, ids prefixed `pay-`; shared `employee/partials/basket-fields`).
  Real tabs (`[data-tabs]` in `app.js`, arrow keys); links without JS.
- `App\Services\PayCodes` is the only place codes change: 6 chars from
  `PayCodes::ALPHABET`, 10 min, one live per employee, single use (atomic
  claim), HMAC `code_hash` + encrypted `code`; `NOT_VALID` for every miss,
  5 misses/min per merchant (`failureKey`). Never log a code, never put it
  in a URL or JSON; `pay_code` is in `dontFlash`. Expiry is lazy
  (`expireStale`).
- Confirm = `RedemptionService::redeem(..., $items, Redemption::CHANNEL_IN_PERSON)`.
  The channel is display only (`channelLabel()`); **never pass it to
  signals or the AI** (`FraudInputByChannelTest`).
- Merchant: "Take a payment" on `/merchant`; the session keeps only the
  looked-up id (`Merchant\PayCodeController::SESSION_KEY`). Initials only.
  Held wording neutral, no fraud words.
- Cancel this payment: held in-person only, by its own merchant login or
  a BID/platform admin, never the employee (`RedemptionDecision::mayCancel`;
  the employee only cancels an unused pay code), via
  `RedemptionReviewService::cancel` (same `decide()` path, `review_rejected`
  back to the employee, decision `cancel`). Approve/deny stay admin only.
  Not eval or adjudication data.
- Seed: one in-person $10.00 at Farragut Grind (`DemoHistorySeeder::IN_PERSON_*`,
  never Jordan). `pay_codes` in `DEMO_TABLES` and `EMPTY_AFTER_SEED`.
- Tests: `PayCodeTest`, `PayInPersonWalletTest`, `MerchantPayInPersonTest`,
  `HeldPaymentCancelTest`, `ChannelDisplayTest`, `FraudInputByChannelTest`,
  `PayCodesMigrationSafetyTest`; FraudGateTest covers in-person flows.

**Transit lines brand, button states and menus — done (2026-10-23, ADR
0025).** Front end only: no route, controller logic, money, Stripe, prompt,
eval or migration change. Source of truth: `docs/brand/` (Transit, Logo A).

- Tokens by role in `resources/css/app.css` (`page`, `surface`, `band`,
  `ink`, `muted`, `line`, `edge`, `primary*`, `accent*`, `ok`, `hold`,
  `danger`, `focus`, `disabled-*`, `night*`). Light in `@theme`, dark in
  the two dark blocks (keep them identical). Never reintroduce forest,
  cream, paper, amber, sage or the awning. New pairs go in
  `ColorContrast::PAIRS` (checked light and dark).
- Fonts Overpass + Atkinson Hyperlegible Next (`@fontsource-variable`);
  digits come from Overpass via a `unicode-range` face (plain zero).
- `<x-brand-head>` (icons, manifest, theme script) in all three layouts;
  `<x-theme-toggle>`; `<x-logo>` (`on-dark`, `mark-only`). Footer tagline
  "Reroute your lunch."; hero "You work here. Spend here.".
- Motif only in: landing route line, `<x-eyebrow>`, `.merchant-rail` on
  participating merchants (never on candidates).
- Buttons: `unavailable:` variant (disabled/aria-disabled, not busy);
  `form[data-busy]` adds a spinner + `aria-busy`, cancels a second submit,
  disables submit buttons one tick later. Spinner only when motion allowed.
- `<x-menu>` disclosure (Account, More, View as, public Menu); sidebar max
  5, tab bar max 4, rest in More by the priority list in `app-shell`
  (Feedback visible for platform admin, Merchants for BID admin).
  `Role::navigation()` unchanged. Tests: `BrandLayoutTest`,
  `ThemeToggleTest`, `ButtonFeedbackTest`, `DropdownMenuTest`.

**Mission-first messaging — done (2026-10-23, ADR 0024).** No migration,
no money, Stripe, prompt or eval change.

- Landing: "You work here. Spend here.", "The commute-desk-commute loop",
  "Why it matters" (district first). Judge home: "Why Local Goods exists"
  (the old "What Local Goods is" heading fails `PublicClaimsTest`). README
  opens with the same mission.
- The 3x line only via `partials/recirculation-evidence` (label, rates and
  ratio from `config/impact.php`, pilot line, source); README carries the
  same label and source in its section. Never "Local Goods creates/delivers
  3x", never "guaranteed", never a measured result. No fee, revenue or
  interchange figures on public pages or the README (tests check).

**Product menus at the demo merchants — done (2026-10-22, ADR 0023).** One
migration (`merchant_products`, `redemption_items`, additive). Money rules,
fraud prompt (`8d5e1e70`), signals, model and eval data unchanged.

- Menus: `DatabaseSeeder::DEMO_MENUS` (keyed like `DEMO_MERCHANTS`, 4–8
  each). `Merchant::mayHaveProducts()` (demo names, never a candidate) is
  enforced on save. Reset demo restores them (both tables in DEMO_TABLES;
  `redemption_items` in EMPTY_AFTER_SEED); `demo:seed-if-empty` adds only
  the menus to a demo seeded before them.
- Redeem: GET `?merchant=` shows the menu (no auto-submit), POST
  `items[product_id]=qty` (0–20) plus `amount` = Other amount.
  `RedemptionBasket::build` computes the total from the menu prices;
  `RedemptionService::redeem(..., $items)` scores the amount as before,
  then stores items (name and price copied). Items plus their tax (ADR
  0027) always add up to the amount; a bare amount has no items. **Never pass items into signals or
  the AI** (`RedemptionItemsTest` checks the input is identical).
- Shown via `Redemption::itemsSummary()` (load `items`): wallet, merchant
  dashboard, Fraud review ("not sent to Redemption Fraud Detection"),
  employer returned-credit rows.
- `/merchant/menu` (`Merchant\MenuController`): edit name, price,
  description, on/off, add (max 12); own products only, throttled, judges
  read-only.

**Every demo merchant can receive Stripe test transfers — done
(2026-10-22, ADR 0022).** One migration
(`merchants.stripe_set_up_by_platform`, additive, kept by Reset demo).

- `/admin/reconciliation` → "Connect demo merchants to Stripe (test mode)"
  (`admin.stripe.demo-merchants`, `DemoMerchantStripeSetup`): v2 accounts
  with **no Stripe dashboard** (Stripe refuses ToS on behalf for Express:
  `tos_acceptance_on_behalf_not_allowed`), Stripe test identity values plus
  `btok_us_verified`. Only `DatabaseSeeder::DEMO_MERCHANTS` with no login,
  never a name in `merchant_candidates.csv`. Idempotent, test mode only.
- One merchant per request (`DemoMerchantStripeSetup::step`, about 7s; the
  CloudFront origin limit is 30s). The id is saved right after create, then
  the bank account is added and the status read once, with no waiting and
  no transfers in the step. The page auto-continues (`form[data-auto-submit]`,
  `?connecting=<round>`, stops at 2× merchants); without JS, "Continue
  connecting". Throttle 30/min. A cut-off press is resumed with the same
  idempotency keys.
- Label "Demo account set up by Local Goods in test mode"
  (`Merchant::PLATFORM_SETUP_LABEL`). Never use this path for anyone with a
  login or any real business; they self-onboard on Express pages.
- Scratch trials against real Stripe use their own `APP_KEY`/`APP_ENV`
  (a different `lg_instance` from Finn's local app) and delete throwaway
  accounts afterwards.

**Buy credits in one step, platform fee ready but off — done (2026-10-21,
ADR 0021).** One migration (`platform_fee_cents` default 0, nullable
`credit_ledger_entries.platform`). Money rules unchanged.

- Flow: `employer.purchases.store` → `/employer?pay=<ref>#buy` (Stripe's
  embedded Checkout, `ui_mode: embedded_page`, Stripe.js `endive`,
  `createEmbeddedCheckoutPage`; `initEmbeddedCheckout` throws in that
  version) → `employer.purchases.checkout` (JSON client secret) → return
  `?checkout=returned` → "Confirming with Stripe…" polls
  `employer.purchases.status`. Simulated: one press, paid at once. GETs
  never create anything. `return_url` via `AppUrl::route` (APP_URL in
  production).
- Cancel/Try again: `StripeCheckout::close()` (expire if open; complete =
  never cancel) before `cancelled` or a new token (`restart()`). Webhook
  refuses payments for cancelled purchases.
- Fee: `PLATFORM_FEE_PERCENT` (`App\Support\PlatformFee`), unset = 0 = no
  fee text anywhere (tests check). Fixed on the purchase; own
  `platform_fee` line on the platform account (4th account kind); Stripe
  must receive credits + fee; reconciliation counts fees and checks the
  fee lines. Invariant: paid credits + fees − payouts − held = sum of
  entries. Leave it at 0 unless Finn says otherwise.
- `BuyCreditsFlowTest` is the end-to-end check (fake Stripe, fee off and on,
  reconciliation matching). Local trial: `stripe listen` needs `--events`.

**Merchant data: public business information only — done (2026-10-21).**
Professor Yoest's rule: "public business information only, with no owner
names or personal details." No migration, no prompt, label or lock change;
summary in TRANSPARENCY.md "Merchant data: public business information
only" (keep it true).

- AI reasoning that named people is redacted to "[name removed]" with a
  `redacted` note (shown next to the reasoning). `MerchantOutputPrivacyTest`
  scans every committed merchant output for named individuals: a new
  `merchant:eval` run that names someone must be redacted before committing.
- Candidates: 219 (5 person-named removed; a rebuild skips
  `eligibility.excluded_candidates`, hashes of `MerchantCandidateBuilder::key`).
  `source_url` never asks for `ENTITYNAME`; the points file has no license
  numbers (`fetch-activity` reads them from `source_url`).
- Evidence links: `EvidenceUrl::withoutTracking` wherever they are shown or
  copied into eval outputs. The locked `merchant_labels.csv` keeps 8 links
  with Finn's own tracking IDs, on purpose (lock intact).
- History was rewritten once, on 2026-11-07, to remove the names (ADR
  0039; the label lock was re-locked, the fraud lock commit is unchanged).
  Never rewrite it again without Finn's explicit say-so (both locks name
  commits).

**Confirmation toast after every action — done (2026-10-21).** Display
only; no migration, money, ledger, prompt or eval change.

- `<x-flash />` is a toast rendered once by `app-shell` and `layouts/app`
  (not per page). Keys: `status` (✓), `notice` (still waiting) and `error`
  only; never add new flash keys. Wording says the amount, the place and the
  employee by `initials()`. `ActionConfirmationsTest` covers each action.
- Approvals end with `App\Support\PayoutOutcome::sentence()` (by payout
  channel; "paid" only for a sent Stripe transfer). Display only, never
  sends.
- `app.js` focuses the toast after an `#anchor` jump (Chrome clears focus
  then); field errors still win. Checks that ran: `docs/accessibility.md`
  "Confirmation toasts".

**Blind adjudication in batches of 10 — done (ADR 0020).** One migration
(`adjudication_assignments`, additive). Case set, blind view, opening
question and existing votes unchanged.

- `AdjudicationAssigner::nextBatch`: 7 disputed + 3 controls, no repeats,
  fewest votes first within the person's group (headline and personal
  contacts balanced separately), per-person order. `adjudication.more` /
  `adjudication.finish` are on both allowlists.
- A vote counts once its batch is submitted; participants with no
  assignments and `submitted_at` set pressed Submit all before batches and
  all their votes count. `submitted_at` now means finished.
- Results: `vote_count` per case, `*_votes` per figure, fewer than
  `AdjudicationResults::MIN_VOTES` (3) = `too_few`, per group.

**Personal contacts vote in blind adjudication — done (ADR 0019).** No
migration, no money/AI/eval changes; published case set and votes untouched.

- `ReviewerType::PersonalContact` ("Personal contact (knows Finn)"):
  `mayAdjudicate()` (BID, contest judge, personal contact) drives
  `canAdjudicate`; `countsInAdjudicationHeadline()` (BID, contest judge)
  says whose votes make the result. Friend and Public still can't vote.
- `KeepPersonalContactsToAdjudication::ALLOWED_ROUTES`: voting, feedback,
  account, logout, magic link only; `/judge` and `/` redirect to
  `/adjudicate`, everything else 403 (`PersonalContactAccessTest`). A new
  page needs no change; it's refused for them automatically.
- `AdjudicationResults::for()`: `all`/`unseen` = headline only; `personal`
  is separate, numbered on its own. Never add the groups together.
  `AdjudicationSet::submittedCount()` is headline only.
- Admin pages name a personal contact with `User::adminLabel()` /
  `adminEmail()` (initials, no email); never their name anywhere
  (`EmployeeNamePrivacyTest`).

**Security audit and test gaps — done (Prompt 9C, ADR 0018).** No
migration, no money/AI/eval changes. Summary in TRANSPARENCY.md "Security";
keep it true.

- `scripts/scan-history-for-secrets.sh` (`SecretScanScriptTest`, CI
  `fetch-depth: 0`): never prints a value, fails on a shallow clone. Fake
  values in tests must say fake / not-a-real / example, or the scan fails.
- Origin lock: `RequireCloudFrontOrigin` 403s production requests without
  `X-Origin-Verify` (except `/up`); kill switch `ORIGIN_VERIFY_ENFORCE=false`.
  `app:check-production-config` (`ProductionConfig`) runs in the predeploy
  hook before anything else; production forces debug off at boot.
- Rate limits: write routes use `throttle:N,1,<route name>` (plain
  `throttle:N,1` shares one counter per person). Named limiters `redeem`,
  `feedback`, `login`, `auth-forms` (all Fortify posts, via
  `config/fortify.php`). `RateLimitsTest` fails a write route that can reach
  Claude without a throttle.
- `EmployeeNamePrivacyTest` also sweeps as the public judge (names,
  candidates, reviewer names, emails). `MoneyGuardsTest` covers the money
  refusals.

**Accessibility and UX pass — done (Prompt 9B, `docs/accessibility.md`).**
No migration, no money/AI/eval changes.

- `docs/accessibility.md` lists only checks that actually ran (not tested
  with a screen reader or a real phone). Keep it true when adding pages.
- Tests: `AccessibilityTest` (+ `Tests\Support\AccessibilityAudit`) and
  `EmptyStatesTest` sweep every parameterless GET page as every role via
  `Tests\Concerns\SweepsPages` (also used by `EmployeeNamePrivacyTest`);
  `ErrorPagesTest`. New pages are covered automatically and must pass.
- Patterns (all on `/styleguide` → States): `<x-flash />` for every
  status/error message (focus moves to `[data-flash]` after reload; first
  `aria-invalid` field wins); every POST form has `data-busy="…"` (a test
  checks; logout and magic link exempt); wide tables in
  `.scroll-region` with `role="region" tabindex="0" aria-label`; fields
  with a hint/error point at `{id}-hint`/`{id}-error`; animations only
  `motion-safe:`; `x-badge :wrap="true"` for long text.
- Error pages in `resources/views/errors` show detail only for our own 403
  reasons. The admin's new-link flash is `new_reviewer_link`
  (`ReviewerLinks::SESSION_KEY` is the judge fingerprint).

**BID impact dashboard — built (Prompt 9A, ADR 0017).** No migration.

- `App\Services\BidImpactMetrics`: spending = `merchant_earned` ledger
  entries, dated by the redemption's `created_at` in DC time (like
  `EmployerMetrics`). Merchants reached, employees participating (count
  only), employers participating; this month and since launch; 8 Monday
  weeks. Employer rollup = `EmployerMetrics::for()` unchanged. New
  engagement numbers go into `EmployerMetrics` first.
  `BidImpactMetricsTest` checks totals = ledger and BID = sum of HR.
- `/bid-admin/impact` (`bid-admin.impact`, BID admin nav; platform admin
  links from `/admin`, its tab bar is full at 6). Every number has "How we
  count this". Empty state when nothing has cleared (Reset demo reseeds
  history, so it shows only with an empty ledger).
- Recirculation: only as the boxed "Estimate from an outside study, not
  measured by Local Goods", Civic Economics Indie Impact national summary,
  52.3% (config `impact.recirculation`). "Roughly 3x" / "local multiplier"
  only with that label and source (ADR 0024); never a measured result
  (tests check).
- Landing strip: `BidImpactMetrics::totals()`, labelled "Demo data: all
  people and transactions are fictional.", no names.
- Fraud review label "Round amount (a multiple of $10, and at least $20)"
  is built from `fraud.round_number_*` config (`SignalPresenter`); display
  only.

**Fraud gate on Stripe transfers — built (Prompt 8, ADR 0016).** Built only
around the AI: the fraud prompt (`8d5e1e70`), signals, model and eval data
are unchanged.

- `TransferGate::allows` re-reads the row: approved + merchant earning in
  the ledger + (AI cleared itself via `Redemption::wasClearedByAi`, or a
  `redemption_decisions` Approve). Held, denied, unreviewed, seed: never.
  `MerchantPayouts::sendOne` is the only `createTransfer` caller and asks
  the gate first; `FraudGateTest` checks this (source scan + gate shut).
- Decisions: `RedemptionReviewService::approve($r, $user, $reason)` /
  `deny($r, $user, $reason, DenialReason)`. Append-only
  `redemption_decisions`, one per redemption (unique index), reason
  required, keeps the AI's original answer. Deny: `SuspectedAbuse` →
  employer pool (`review_denied_to_employer`), `NoPurchase` → employee
  (`review_rejected`). Stored status stays `rejected`; the UI says
  "Denied". Not eval labels: never read by the fraud eval, `/eval` or
  adjudication. In DEMO_TABLES; `demo:seed-if-empty` ignores it
  (`DemoResetter::EMPTY_AFTER_SEED`).
- Idempotency: `MerchantPayouts::idempotencyKey` (instance, redemption,
  row created, `attempts`); attempts only go up after a definite refusal.
- Audit trail: `Redemption::auditTrail()` on `/bid-admin` and `/merchant`
  (load `decision` and `stripePayout`). Staff by `User::initialsOf`.
- "Run a collusion example" (`bid-admin.collusion-example`,
  `run-collusion-example` gate, throttled): one real AI call, a seeded
  synthetic employee (never Jordan) at Farragut Grind. Hidden from judges.
- Honest limit: the planted collusion patterns look ordinary one
  redemption at a time; catching them needs new signals (new prompt
  version + fresh holdout, Finn's say-so).

**Stripe Connect, test mode — built (ADR 0015, `docs/STRIPE.md`).** Separate
charges and transfers.

- Mode: `App\Support\StripeMode::active()` only with `STRIPE_KEY`,
  `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` all set and test keys; otherwise
  simulated (CI, tests, missing/live keys). Never print, log or commit keys.
  All Stripe calls go through `App\Services\Payments\StripeGateway`; tests
  use `Tests\Concerns\UsesFakeStripe` / `Tests\Fakes\FakeStripeGateway`.
- Purchases: pending until a signed `payment_intent.succeeded`
  (`CreditLedger::markPurchasePaidByStripe`, status `paid`, once). Simulated
  mode keeps `payPurchase` (status `simulated`). Never label one as the other.
- Payouts: two channels that never mix. `StripeFunding::claim` (inside the
  clearing transaction) makes a Stripe payout row only for a cleared
  redemption in Stripe mode covered by a Stripe-paid purchase (oldest first);
  everything else, including all seeded history, stays simulated and is
  never sent to Stripe. `MerchantPayouts::send` runs after commit, only once
  the merchant is onboarded. `TransferGate::allows` is the fraud gate
  (ADR 0016). Ledger payout entries only for `sent`/`simulated` rows.
- Webhook `/stripe/webhook` in `routes/stripe.php`, outside the web group (no
  session/CSRF/user); signature is the only auth; `stripe_events` dedupes
  (not a demo table). The judge sweep skips only `stripe.webhook`.
- Onboarding: Express dashboard on **Accounts v2** (Stripe refuses new v1
  Express accounts here; v2 needs `contact_email`), demo merchants only; GET
  return/refresh pages never create anything; Reset demo keeps
  `stripe_account_id`. `StripeOnboarding::apply` reads v2 accounts and v1
  `account.updated` snapshots. Transfers stay on v1.
- Reconciliation: `/admin/reconciliation`, Stripe-funded activity only,
  this environment only. Every Stripe object we create carries
  `StripeEnvironment::tag()` (`lg_env` + `lg_instance` from `APP_KEY`);
  other-environment and unknown untagged objects go in "From another
  environment, not counted", and the webhook ignores other-env events
  before writing anything. Never suggest refunds without "check before".
- Every Stripe call is wrapped in `NoticeSafeStripeGateway`: stripe-php
  raises Stripe-Notice headers as PHP warnings (a 500 otherwise), and it
  ignores `STRIPE_SUPPRESS_NOTICES` when an AI agent env var (CLAUDECODE) is
  set. Don't bind the SDK gateway unwrapped.

**Money loop screens — built (ADR 0014).** Employer/HR dashboard
(`/employer`, `Employer\EmployerDashboardController`), extended wallet,
merchant dashboard (`/merchant`) and BID participation
(`/bid-admin/participation`).

- Purchases: `CreditLedger::requestPurchase` writes only a `pending`
  `credit_purchases` row, **no ledger entry**; only a paid purchase
  (`simulated` or Stripe `paid`) is in the ledger, once.
  Pending credits can't be allocated or spent. Seeded purchases are
  `simulated` (paid). Ledger invariant counts paid purchases only.
- Allocation from the dashboard: `CreditLedger::allocateMany` (all or
  nothing, checks paid balance and `EmployerProgram::remainingBudgetCents`).
  Occasions: `App\Enums\Occasion` (monthly plus optional welcome, birthday,
  recognition; amounts on `employers`, empty = off).
- Metrics: `App\Services\EmployerMetrics`, cleared redemptions only, calendar
  month in DC time, 8 Monday weeks. Each number on the page says how it's
  counted; keep the code and that text in step.
- Privacy: outside an employee's own wallet show `Employee::initials()` or
  `publicLabel()` ("H.M. · #014"), never `display_name`.
  `EmployeeNamePrivacyTest` sweeps every page as every role.
- Merchant login: `merchants.user_id`, linked to Farragut Grind
  (`demo.accounts.merchant.business`) by `DemoAccountSeeder::linkDemoMerchant`.
- Local trial runs: `php artisan serve` doesn't pass `DB_DATABASE` to its
  worker, so it uses `.env`'s database. Use `php -S` from `public/` with a
  scratchpad SQLite instead.

**Merchant Eligibility Matching — built and measured (ADR 0013).** The AI is
a triage tool and only recommends; a person makes every decision
(`MerchantReviewDecision` refuses anyone but a BID or platform admin). Prompt
frozen at `458e8c2d` (`eligibility.frozen_prompt_version`, CI checks it); the
holdout has been run once with it (0 of 17 chains called eligible, 0 of 3
independents found). A prompt change needs Finn's say-so and a fresh unseen
holdout. Web search is future work.

- Matcher: `App\Services\Eligibility\MerchantEligibilityMatcher`, prompt
  `resources/prompts/merchant-eligibility.md` (rule verbatim; version = first
  8 hex of its SHA-256). Input is only name, address, category and license
  business activity (`data/sources/merchant_candidate_activity.csv`, from
  `eligibility:fetch-activity`); never read the label file in it. Fails
  closed to undetermined + human review; undetermined or confidence < 0.7
  always needs review. The AI has no web access: keep
  `KNOWLEDGE_NOTICE` next to any reasoning shown.
- Eval: `php artisan merchant:eval [--split=dev|holdout] [--dry-run]`.
  Refuses if the label lock doesn't match. Change the prompt using dev only;
  holdout runs once per prompt version (refused after that). Dev and holdout
  never pooled. Always tell Finn the `--dry-run` call count before a real run.
  Writes `docs/evals/merchant-*` and `data/merchant_assessments.json`
  (AI output only, read by the queue; production never calls the API for it).
- Queue: `/bid-admin/merchants`, append-only `merchant_review_decisions`
  (not in DEMO_TABLES). Approving never creates a merchant or transaction.
- Real names: only for admins and named reviewers
  (`User::maySeeCandidateNames`); logged-out visitors and the Public judge
  account see totals only on `/eval/merchants` and the queue.

Done: Prompts 0, S, R, DB, E, 1, 2 and 3, magic links (ADR 0010), blind
adjudication (ADR 0011), the three-account ledger (ADR 0012), Merchant
Eligibility Matching (ADR 0013), the money loop screens (ADR 0014),
Stripe Connect test mode (ADR 0015), the fraud gate on transfers
(ADR 0016, Prompt 8), the BID impact dashboard (ADR 0017, Prompt 9A), the accessibility and UX
pass (Prompt 9B), the security audit (ADR 0018, Prompt 9C) and personal
contacts in adjudication (ADR 0019), one-step Buy credits with the
platform fee ready but off (ADR 0021) and platform-set-up Stripe test
accounts for the demo merchants (ADR 0022), display-only product menus
(ADR 0023), mission-first messaging (ADR 0024), the Transit lines
brand with button states and menus (ADR 0025), paying in person with
pay codes (ADR 0026), the phone-first pass, DC sales tax at
redemption (ADR 0027), refunds and corrections (ADR 0028), the
merchant fee, ready but at 0 (ADR 0029), the business model with
impact projections (ADR 0030), districts, partnerships and merchant
joining (ADR 0031), live demo activity in Stripe test mode (ADR 0032),
customer funds with the solvency rule (ADR 0033), two separate Stripe
balances with recorded sweeps (ADR 0034) and names removed from the git
history (ADR 0039).
- Ledger (ADR 0012): one append-only ledger, each entry on exactly one
  account (employee, employer or merchant). `App\Services\CreditLedger` does
  purchases, allocations, merchant earnings and payouts. A merchant earns a
  redemption only once it clears, never while held. Invariant: purchases −
  payouts (sent or simulated) − amounts under review = sum of all entries.
  With corrections (ADR 0028): payouts are net of `refund_reversal` lines,
  and employer refunds held or done come off too
  (`MakesCorrections::assertLedgerInvariant`). Seeded payouts are `simulated`.
- Seed: Meridian (120 staff, 40 enrolled). Jordan Rivera must stay the first
  employee with the same 12 redemptions (fraud eval signal test and wallet
  demo depend on it). `DemoHistorySeeder` adds 39 employees, 8 weeks of
  deterministic history at the fictional merchants and two planted collusion
  patterns (documented there). Reset demo clears `DemoResetter::DEMO_TABLES`
  only.
- Real merchant candidates: `data/merchant_candidates.csv` from
  `php artisan eligibility:build-candidates` (DC Open Data licenses + DC GIS
  boundary; kept only if the spatial query, the license's BID field and our
  point-in-polygon check agree). Real candidates must never appear in
  synthetic data or seeds, and any page showing one must label it
  "Candidate — not a Local Goods participant." (`config('eligibility.candidate_label')`).
  Never store owner or agent names.
- Labels: `data/merchant_labels.csv`, 60 rows (40 dev, 20 holdout). Labels
  are Finn's alone: never fill in, suggest or hint at `my_label`,
  `fail_reason`, `evidence_url` or `my_note`. `fail_reason` is one of
  local_chain, franchise, national_chain, outside_control (part 1 of the
  rule). Checked by `App\Services\Eligibility\MerchantLabels`.
- Label lock: `data/merchant_labels_lock.json` (written by `merchant:lock`)
  holds a SHA-256 of every labeled row and labeling commit 37cc902. Never
  edit a locked row (CI fails via `MerchantLabelLockTest`); a deliberate
  change needs Finn's say-so and `merchant:lock --force`.
- Blind adjudication (ADR 0011): `/admin/adjudication` builds a set from the
  latest eval run (every disagreement plus as many random agreed cases as
  blind controls; locked once published, new version to change). Only judges
  with reviewer type BID, contest judge or personal contact (ADR 0019,
  reported separately) vote (`adjudicate` gate, `User::canAdjudicate`) at
  `/adjudicate`; `adjudication.start/vote/submit`
  are on the judge write allowlist. Results (`AdjudicationResults`) on the
  admin page and `/eval#adjudication`; they never change labels or the
  headline. Judges who can't vote get an "Independent check of the AI" card
  on `/judge`; the voting end date it shows is `reviewers.adjudication_ends_at`
  (display only: voting ends when the admin presses Close voting).
- Magic links (ADR 0010, supersedes 0008's invites): judges never create
  accounts or set passwords. `App\Services\ReviewerLinks` makes a reusable
  link `/judge-access#<id>.<token>` (token after `#`, so never in logs; the
  page posts it). Only its hash is stored, compared with `hash_equals`; valid
  until `JUDGING_ENDS_AT` (`config/reviewers.php`, default 2026-11-30 23:59
  America/New_York). Only ever opens a judge account; judges can't log in
  with a password. `EndReviewerSessions` ends a judge session on its next
  request after revoke, New link (session fingerprint mismatch) or the end
  date. In tests, `actingAs($judge)` gives them a link-backed session
  (`tests/TestCase.php`); use `be()` for one without. One shared "Public
  judge access" reviewer (`ReviewerType::Public`, made by
  `demo:seed-accounts`, no password) for the README link; tighter feedback
  limits (`throttle:feedback`). After a new public link, update README's
  "For judges" link.
- 3 (reviewers and feedback): judges are read-only: `BlockJudgeWrites`
  (allowlist: judge-access.store, logout, feedback.store, feedback.update)
  plus gates and policies; `JudgeReadOnlyTest` sweeps every write route, so
  **any new write route must pass it**. Judges can GET the BID admin,
  employer, employee and merchant pages ("view as", `App\Support\ViewAs`)
  but never `/admin/*`, which holds real reviewers' names and emails.
  Feedback button on every signed-in page (`feedback` table), inbox at
  `/admin/feedback`, changelog for reviewers at `/admin/changelog`, "What's
  new" on `/judge`. ADR 0008.
- HTTPS (ADR 0009, address ADR 0037): CloudFront (`uselocalgoods.com`; www
  and the old `cloudfront.net` address redirect there) in front of
  Beanstalk, talking to it over http without the Host header. In production
  `UseAppUrl` pins URLs and the request itself to APP_URL (magic links use
  it too); `TrustCloudFront` believes X-Forwarded-For only with the
  `X-Origin-Verify` secret (`CLOUDFRONT_ORIGIN_SECRET`); session cookie is
  Secure. `BehindCloudFrontTest` covers it. Never trust proxies with `*`.
- 2 (logins and roles): Laravel Fortify login (no registration, 5 tries a
  minute, "contact the admin" instead of reset emails while there is no mail
  service). Six roles in `users.role` (`App\Enums\Role`), each with its own
  dashboard and menu; `role:` middleware and `RedemptionPolicy` (only
  bid_admin and platform_admin approve or reject). Wallet at `/employee`,
  BID admin at `/bid-admin`, both behind login; `/eval` stays public; old
  `/demo` URLs redirect to `/login`. Demo logins come from
  `php artisan demo:seed-accounts` with `DEMO_PASSWORD_*` settings (local
  `.env` and Beanstalk environment properties; never commit or print them).
  The deploy hook runs it after migrating.
- S (October working slice): employee wallet and BID admin view, Claude API fraud check that fails closed (any AI
  failure holds the redemption), append-only credit ledger, deployed to
  Elastic Beanstalk.
- R (repo trophy case): README with live link, stack and rubric table, CI
  badge, `TRANSPARENCY.md`, `CHANGELOG.md`, decision records in `docs/adr/`.
- Production runs on Amazon RDS MySQL.
- Redemption Fraud Detection eval: headline is `holdout_3` (50 cases, 26
  suspicious, locked in `data/fraud_eval_lock.json` at labeling commit
  5f594c1): caught 17 of 26 suspicious; 17 of 19 holds were suspicious.
  Prompt frozen at `8d5e1e70`. Never edit locked holdout_3 rows (CI fails and
  `fraud:eval` refuses); a prompt change needs a fresh unseen split.
- Brand redesign: theme tokens, self-hosted fonts, employer-first landing
  page, app shell, local-only `/styleguide`. Replaced by the Transit lines
  brand (ADR 0025).

Update this section whenever the milestone changes.

### Notes for later

**Dec 1 reminders (after judging closes):**

- Turn on Dependabot security updates (GitHub settings) after the freeze.
- Handle `charge.dispute.*` and returned or failed payments, and show a clear
  pending or failed state for employers, before enabling any bank debit or
  other delayed payment method. Stripe payment methods are limited to cards,
  Apple Pay and Google Pay on purpose (a Dashboard setting, not code; the
  webhook credits only on `payment_intent.succeeded`).

- **Judging ended 2026-11-30** (`JUDGING_ENDS_AT` default): links answer
  410. Tests of judges during judging use `Tests\Concerns\DuringJudging`
  (end date a year after the test's now); `ReviewerMagicLinkTest` proves the
  410 on a fixed clock. Sandbox tests run on `UsesSandboxes`'s fixed
  template date (2026-10-24, the clock too). The /sandbox "For judges" box
  shows its live-demo button only while `PublicJudgeLink::url()` is set.
- **laravel/framework is on 13.46.0** (2026-12-10, 6 advisories incl. three
  X-Forwarded-Prefix URL injections; only the framework moved). Before that
  13.45.0 (2026-12-06, 13 advisories incl. TrustProxies Forge/Vapor host
  spoofing, which `TrustCloudFront` bypasses; SECURITY.md). Dependabot PR #4
  is superseded. `TrustCloudFront` trusts **X-Forwarded-For only**
  (`$headers`; `BehindCloudFrontTest` checks Prefix/Host/Proto/Port are
  ignored): never widen it.
  **Two audit ignores** in `composer.json` `config.policy.advisories.ignore-id`:
  PKSA-4hy6-m98j-dz9f (GHSA-5wcm-3v2w-8362, really `>=12.45.0,<13.27.0`) and
  PKSA-8qx3-n5y5-vvnd (GHSA-78fx-h6xr-vch4, really `<11.44.1` and
  `>=12,<12.1.1`). Packagist wrote both ranges with `|` instead of `,`, so they
  match every release and even block `composer update`. Check monthly whether
  Packagist has fixed the ranges (`composer audit --locked` with the entries
  removed); remove the entries once it has. Never add another ignore without
  Finn's say-so.
  **Update laravel/tinker (3.0.2 → 3.1.0, PR #2) after the contest:** it
  pulls about 30 other packages (Symfony 8.1.x, Guzzle). Framework 13.35+
  routes the QUERY method, which is why `BlockJudgeWrites` allows a judge GET,
  HEAD and OPTIONS only (`BlockJudgeWritesMethodsTest`). Re-run the full suite
  and the cached boot smoke after the tinker update.
- **Parked (Finn, 2026-12-10): add a services category and a dry cleaner the next time the
  fraud prompt/eval is unfrozen and re-evaluated (after Research Day).** A new stored category
  reaches Redemption Fraud Detection as `merchant_category` with no typical range ("unknown"),
  and the frozen prompt lists only cafe/restaurant/retail/salon/fitness, so it waits.
  - Proposal: "Eighteenth Street Cleaners & Tailor", 1100 block of 18th St NW, 38.9044,
    −77.0415 (checked inside the BID polygon; no candidate name matches). Category `services`
    (group Services).
  - Menu, all `general` (6%, 7% from 2027-10-01): Shirts laundered and pressed (5) $12.50, Suit
    dry cleaned $18.00, Dress dry cleaned $16.00, Pants hemmed $15.00, Jacket sleeves
    shortened $35.00, Button replaced $5.00.
  - Tax: D.C. Code § 47-2001(n)(1)(K) ("laundering, dry cleaning, or pressing of any kind of
    tangible personal property"; the self-service coin-operated exception doesn't apply) and
    (n)(1)(I) ("repairing, altering, mending, or fitting tangible personal property"),
    https://code.dccouncil.gov/us/dc/council/code/sections/47-2001. OTR's taxable-services
    and FAQ pages don't list these services; add the citation to `config/tax.php`.
  - Needs: a `category_ticket_ranges` entry and the prompt's category list (new prompt
    version, fresh holdout, Finn's say-so), `MerchantGroups::OF_CATEGORY`, an idempotent
    `demo:add-merchants` command (`--dry-run`, transaction, on the `artisan-as-webapp.sh`
    allowlist) because `demo:seed-if-empty` never adds merchants to live, left out of
    `DemoHistorySeeder` picks (adding it would shift every seeded random pick), tests that
    count 8 merchants changed to count the seeded list, and Finn pressing "Connect demo
    merchants to Stripe (test mode)" on `/admin/reconciliation` afterwards.
- Renew `/.well-known/security.txt` before 2027-11-10.
- Balance-safety gaps left open after `EmployeeBalanceSafetyTest` (tests
  only, no app change was made):
  - A real two-connection race test on MySQL for pay-code issue/confirm and
    `redeem` (two connections, both reaching the balance check at once). The
    existing `MysqlRedemptionLockTest` only shows a redemption waits for a
    held employee lock; the two-codes race in the new test is simulated.
  - A database-level guard against negative employee balances. Today the
    check is in application code only (inside the locked transaction); the
    database would accept an entry that overdraws.
  - `CreditLedger::refundRedemption` only requires a positive amount; the
    "no more than was spent" cap is in `CorrectionLimits`, called by
    `CorrectionDecisions`. Consider a check at the ledger layer too.

- When real Golden Triangle merchant names are seeded from public records,
  update the footer in `resources/views/layouts/app.blade.php` and
  `tests/Feature/LandingPageTest.php` together. Until then the footer must say
  all businesses are fictional, and the test checks that "public records" does
  not appear.
- Stripe Issuing card preview: not built (ADR 0036). Issuing switches on
  in test mode, but funding cards needs a business account behind an identity
  check (test SSN refused); we chose not to fill it with invented details.
  Don't retry without Finn's say-so; the trial is `scripts/stripe-trial-issuing.php`.

## Contest

CUA Busch School AI Vibe Coding Contest, judged the **week of Nov 23, 2026**.

| Criterion | Weight |
|---|---|
| Functionality & technical execution | 25% |
| Problem identification & relevance | 20% |
| AI integration & innovation | 20% |
| Code quality & GitHub transparency | 15% |
| UX & design | 10% |
| Business impact & presentation | 10% |
| Bonus: accessibility and ethical AI | up to +5 |

Keep accessibility (labels, contrast, keyboard use) and ethical AI (explain
AI decisions, let a human override, show confidence) in mind on every screen.

## Customers, in priority order

1. **Major employers in the BID** (banks, law firms, agencies), through their
   HR departments. They are the buyer and fund the program. Their pitch: a
   perk employees actually use, and a reason for staff to get out of the
   office into the neighborhood.
2. **The Golden Triangle BID.** The channel that introduces us to employers.
3. **Merchants** (restaurants, retail, salons, gyms). They gain incremental
   sales and have almost no barrier to joining.

**The employer/HR experience gets the most polish.**
