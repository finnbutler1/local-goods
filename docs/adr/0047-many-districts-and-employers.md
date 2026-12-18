# 0047. Many districts and many employers: memberships, explicit scoping, employer sign-up and invite links

**Status:** Proposed (2026-12-10). Steps 0 to 10 built; steps 1 to 4 deployed and checked on live; steps 5 to 10 not deployed. Would supersede ADR 0002 once accepted.

## Context: what exists today

### Districts and BIDs: two singletons
- `bids` (`name`, `city`; `2026_10_10_000001_create_local_goods_tables.php:11`) is the
  organization. `districts` (`2026_10_30_000001_add_districts.php:48`) is the boundary
  (`boundary_geojson`, `boundary_sha256`, source, dates), plus `member_businesses` and
  `program_starts_on` (`2026_11_15_000001_add_bid_program_fee.php:28`).
  **Nothing links a BID to a district directly.** Only `partnerships` carries both
  `bid_id` and `district_id`.
- Employers and merchants carry both `bid_id` and `district_id`.
- The fee tier comes from `district.member_businesses` (`BidProgramFee::tierFor`,
  `app/Support/BidProgramFee.php:77`). The program fee's key is `district_id:year`.
  `BidProgramFees::request(District, User)` and `DistrictProgramSettings::change` already
  take the district as a parameter. `config/projections.php:117` names the pilot "Golden Triangle".
- One-district assumptions:
  - `District::default()` (`app/Models/District.php:46`, from `config('districts.default_slug')`),
    called from:
    - `DistrictMapController:27`, `ApplyController:40` and `SandboxApplyController:35,45,59`
    - `PartnershipController:41,57,134` and `ProgramFeeController:33,63,82`
    - `MerchantApplications:76` (every application goes to the default district)
    - `routes/console.php:45` and `DatabaseSeeder:178`
  - `DistrictDiagram.php:45` reads the geojson from config instead of the database.
- One-BID assumptions: `Bid::first()`/`firstOrFail()` in:
  - `BidAdminController:21`, `MerchantEligibilityController:32`, `ImpactController:20`,
    `ParticipationController:49` and `PartnershipController:72`
  - `MerchantApplications:217,250` (new merchants get the first BID)
  - `StripeReconciliation:70` (its "since" date)
- No BID-admin route has a district in it. Views hard-code "Golden Triangle" in about
  20 places (app-shell default, bid-admin headers, wallet, landing, one-minute summary)
  and say "the district" 45 times in 18 views.

### Employers: one, and no login is tied to it
- The seed creates one employer, Meridian Policy Group (`DatabaseSeeder.php:181`), with 40
  employees (`DemoHistorySeeder`).
- These tables point at an employer by `employer_id`: `employees`, `credit_purchases`,
  `credit_allocations`, `credit_ledger_entries` (employer account), `corrections`,
  plus the platform fee columns on `credit_purchases` (key `employer_id:month`).
  `CreditLedger`, `EmployerProgram`, `ParticipatingEmployees` and `EmployerMetrics`
  already take an `Employer` and scope correctly.
- **The employer login has no link to an employer.** Every HR admin gets
  `Employer::orderBy('id')->first()`:
  - `EmployerDashboardController:55` (every action: show, program, purchase, pay, cancel, allocate)
  - `PayrollReportController:62`
  - `CorrectionRequestController:62`
  - `ActivityGenerator:89`
- Today this is harmless because there is one employer. With a second one it is the
  biggest leak in the app.

### Users, roles and sign-in
- One `users.role` column (six roles, `App\Enums\Role`; "each user has exactly one role").
  No pivot tables.
- Links to organizations:
  - Employee: `employees.user_id` (unique).
  - Merchant: `merchants.user_id` (not unique).
  - BID admin and employer admin: none.
- Sign-in: one Fortify `/login` with passwords for everyone, no registration, and
  password reset only when a real mailer is set (`PasswordResets`).
  - Optional two-step sign-in for staff (`GuardTwoStepSignIn`).
  - Judges use magic links (`ReviewerLinks`, `/judge-access#id.token`, hash only,
    `EndReviewerSessions`). They have ended; links answer 410.
  - Demo logins: `DemoLogins`, `config/demo.php`.
  - The sandbox has its own guard (`SandboxUserProvider`, `@sandbox.invalid`).
  - The only invite concept is the retired reviewer invite.
- Mail: `MAIL_MAILER=log`. An SES stub exists in `config/mail.php` but is unused.
  `DemoMailGuard` blocks demo domains.

### Merchant joining (reusable pattern)
`/apply` → `MerchantApplications` → BID queue → Stripe onboarding → live.

Reusable as they are:
- The status link (`statusLink`, `forKey`, `hashToken`: fragment token, sha256, `hash_equals`).
- Conditional-update transitions (`claim`/`move`/`log`) with an append-only event model.
- `ensureStaff` and `reason`, the controller's `attempt()` and `Confirmations`.
- The honeypot, and Contact's encrypted timing token (`ContactController:94`).
- `applications:purge`.

Merchant-only: `runCheck` (`MerchantEligibilityMatcher`), the categories,
`startOnboarding`/`goLiveIfReady`. One gap: the new merchant login gets a random
password and can only get back in through the status link.

### Data isolation today
- No global scopes, and every gate and policy checks role only.
- Employee and merchant data is scoped explicitly and tested. Examples:
  - `CorrectionRequestTest` (another employee's or merchant's item answers 404)
  - `MerchantNewOrdersTest` and `PayCodeTest`
  - `DistrictRulesTest`
- Places that rely on "there is only one":

| Where | Shows | Today | Risk with many |
|---|---|---|---|
| `EmployerDashboardController:55` (all actions) | roster, balances, purchases, allocations, opted-out list | first employer | **High**: every HR admin sees and acts on employer #1 |
| `PayrollReportController:62` | payroll CSV | first employer | **High** |
| `CorrectionRequestController:62` + `CorrectionRequests::forEmployer` | unspent-credit refund | first employer, role check only | **High** |
| `BidAdminController:14` + `RedemptionPolicy::review` | Fraud Review queue, approve/deny | unscoped, role only | **High**: decide another district's payments |
| `ApplicationController` (bid-admin) | merchant applications | unscoped, binding unchecked | **High** |
| `ParticipationController:30` | roster, counts, totals | unscoped + `Bid::first` | **High** |
| `ImpactController`, `ImpactExportController`, `BidImpactMetrics:44` | impact page and CSV, per-employer metrics | unscoped (file name "golden-triangle-…") | **High** |
| `PartnershipController`, `ProgramFeeController` | partnership, program fee | `District::default()` | **High** |
| `MerchantEligibilityController` + `MerchantReviewQueue` | candidates | one CSV, `Bid::first` | High |
| `CorrectionsController:37` | corrections queue (read) | unscoped | High for BID admins |
| `RedemptionDecision::mayCancel` | cancel a held sale | any, for BID/platform admin | Medium |
| `EmployerMetrics:70` | "participating businesses" | `bid_id`, not district/approved/live | Medium |
| `Merchant::redeemableFor` | wallet list | district-scoped, but **unfiltered when the employer has no district** | Medium |
| `WaitingForAPerson`, `RecentActivity`, Admin Home cards, `ActivityStatus` | counts, recent events | unscoped | Medium |
| `WhereTheMoneyIsController` / `SolvencyCheck` | solvency by employer/merchant name | platform-wide | Medium–High for BID admins |
| `ResolvesEmployee:30`, `ResolvesMerchant:15` | judge fallback | first row | Low (demo only) |
| `StripeReconciliation`, `/admin/accounts`, merchant fee | platform pages | global | by design (platform admin) |
| `LandingController` → `BidImpactMetrics::totals()` | public totals | global | Low (aggregate) |

The existing "second employer" tests (`EmployerDashboardTest:160`, `PayrollReportTest:141`,
`ConfirmActionsTest:89`, `MoneyGuardsTest:207`) pass only because the other employer
has a higher id. None signs in a second HR admin.

## Decision (proposed)

### 1. Data model
- **The district is the tenant root.** It holds the boundary, which every money rule
  already enforces (`DistrictRules`). `bids` stays the organization that runs a
  district: add `bids.district_id` (nullable, unique; backfilled to Golden Triangle).
  New code reads an employer's or merchant's district through `district_id`, never
  `bid_id`. `bid_id` stays (no drop) until a later cleanup.
- **`organization_memberships`** (new, additive): `user_id`, `organization_type`
  (`platform` | `district` | `employer` | `merchant`), `organization_id` (null for platform),
  `role` (the existing `Role` values), `created_by_user_id`, `invitation_id` (nullable),
  `revoked_at`, `revoked_by_user_id`, timestamps. Unique
  `(user_id, organization_type, organization_id, role)`.
  - The backfill in the same migration writes one row per existing user:
    - platform_admin → platform
    - bid_admin → Golden Triangle district
    - employer_admin → Meridian
    - employee → `employees.user_id`'s employer
    - merchant → `merchants.user_id`'s merchant
  - Judges get no row; they keep "view as" on the demo organizations.
  - `employees.user_id` and `merchants.user_id` stay the link for the wallet and the
    merchant record. A membership says what a login may manage.
- **`users.role`** stays for now as the role of the user's *default* membership.
  Nothing new reads it; it is removed in a later cleanup.
- **`is_demo`** boolean on `districts`, `bids`, `employers`, `merchants` (default false;
  backfill **true** for every existing row, because everything on live is fictional).
- **`employers.status`** (`active` | `suspended`; existing rows `active`), and the
  terms acceptance: `terms_accepted_at`, `terms_version`, `terms_accepted_by_user_id`,
  `terms_accepted_by_name`, `terms_accepted_by_title` (the attesting person and job title).
- **Cleanup later:** `users.role`, `employers.bid_id` and `merchants.bid_id` are dropped
  only after the new model has run on live for at least a month with tests green.
- **Zero downtime, no data loss:** every migration is additive (new tables, nullable
  columns or columns with defaults), and every backfill runs inside the migration on
  small tables (a few hundred rows). Code reads the new columns only in the step after
  the backfill ships. Nothing is dropped or renamed. Each step takes an RDS snapshot
  first. MySQL adds these columns as online DDL on tables this size.

### 2. Tenancy rule: explicit scoping, never global scopes
- **Why not global scopes:** the money services (`CreditLedger`, `SolvencyCheck`,
  reconciliation, the webhook, the scheduler, the sandbox template build) must see every
  row. Global scopes would quietly hide rows there and are easy to bypass by accident.
- **Instead:**
  1. A `CurrentOrganization` service, set per request by `ResolveMembership` middleware
     from the session's chosen membership. It checks the membership is still active on
     every request, as `EndReviewerSessions` does.
  2. Controllers get "my employer" or "my district" only from it. The judge fallback
     goes to the `is_demo` organizations.
  3. Each scoped model gets named scopes: `Employer::inDistrict($d)`,
     `Redemption::inDistrict($d)` (through the merchant), `MerchantApplication::inDistrict`.
     BID pages use them explicitly.
  4. Route-model bindings for `{purchase}`, `{redemption}`, `{application}`,
     `{correction}` and `{payment}` are checked by policies that compare
     `organization_id`. **Any mismatch answers 404, not 403**, matching
     `CorrectionRequestTest`.
  5. The platform admin stays global by design. Solvency and reconciliation stay
     platform-wide (one Stripe customer-funds balance); BID admins get a district view
     with no other district's names.
- **Proof in tests:**
  - `TenantIsolationTest`: a fixture with two of everything (districts A/B, BIDs,
    employers, HR admins, employees, merchants), each with unique marker strings. It
    reuses `SweepsPages` to open every parameterless GET page as each tenant's roles and
    asserts the other tenant's markers never appear. Same approach as
    `EmployeeNamePrivacyTest`.
  - A write sweep, like `JudgeReadOnlyTest`: every write route with a bound model
    belonging to tenant B, posted as tenant A, answers 404 and changes nothing.
  - CSV exports are checked the same way (payroll, impact, merchant redemptions).
  - A source scan (`SingleTenantShortcutsTest`) fails on `Employer::orderBy('id')->first`,
    `Bid::first`, `Bid::firstOrFail`, `District::default()` outside an allowlist (seeders,
    console, the public landing).
  - Fraud input stays identical with two districts (extends `FraudInputDistrictTest`).
    **No district, employer or membership field ever reaches signals or the AI.**

### 3. Employer self sign-up
- **Form** `/employers/apply`, behind `EMPLOYER_SIGNUP_ENABLED` (exactly `true`; default
  off; Beanstalk only). Fields:
  - organization name, district (only those open to sign-up), office address (where its
    employees work; must be inside the district)
  - contact name, work email, approximate headcount
  - **attestation:** the attesting person's full name and job title, plus a checkbox "I
    can act for this organization". The application stores the name, title, time
    (`attested_at`) and `terms_version`.
  - a checkbox "I understand this is a pilot in Stripe test mode with no real money"
  - a plain note, repeated in the employer terms: "The district's BID can see your
    organization's participation figures."
  - the terms version shown

  Spam guards: the honeypot, Contact's timing token, and `throttle:3,10`. Address check:
  `CappedGeocoder` → `DistrictCheck` (outside the district = the form says so and saves
  nothing). Answer: a status link `/employers/apply/status#id.token` (hash only).
- **Pipeline:** `employer_applications` + append-only `employer_application_events`.
  Statuses: applied → address_checked → approved | declined → admin_invited → active.
  The conditional-update and event helpers are lifted from `MerchantApplications` into
  a shared `ApplicationPipeline` trait (`claim`, `move`, `log`, `reason`, `ensureStaff`),
  so merchant behavior is unchanged (its tests stay green).
- **No AI at first.** The address check is rule-based. A later suggestion, for example
  "does this look like a real employer?", would only suggest, never decide, and send
  name and address only.
- **Review:** the queue `/bid-admin/employer-applications`, scoped to the BID admin's
  district. The platform admin sees all and may decide any. In a district with no BID
  partner (no `bids` row for it), only the platform admin decides. Approve and decline use `Confirmations`, a
  reason, and named error bags.
- **Approval** creates the `Employer` (`is_demo=false`, `status=active`, `district_id`)
  and the first employer-admin invitation in one transaction. The invite link is shown
  once to the BID admin, and the applicant's status page offers "Set up your sign-in"
  (the status token proves they own the application). That covers both copy-paste and
  "come back later" without email.
- **Unapproved:** no `Employer` row exists, so there is nothing to sign in to, buy, give
  or charge. The status page shows the step only.
- **Approved but terms not accepted:** the dashboard opens read-only with a
  terms-acceptance step. `storePurchase`, allocation and invites are refused until
  `terms_accepted_at` is set. **No charge of any kind happens before approval and
  accepted terms.** The employer platform fee keeps its own switch and first-purchase rule.

### 4. Invite links
- **Table `invitations`:** `id`, `token_hash` (sha256, unique), `organization_type`/`_id`,
  `role`, `email` (lower-cased; the invite is for this address), `invited_by_user_id`,
  `expires_at` (7 days), `accepted_at`, `accepted_by_user_id`, `revoked_at`,
  `revoked_by_user_id`, timestamps. **The token is never stored, logged or put in a query
  string**: the link is `/invite#<id>.<token>` and a small form posts it, as judge links
  and status links do.
- **Who may invite whom (one table in code, `InvitationRules`):**

  | Inviter | May invite |
  |---|---|
  | platform admin | BID admins (any district), anyone |
  | BID admin | employer admins of employers in its district; merchant logins for approved merchants in its district |
  | employer admin | employees and other employer admins of its own employer |
  | merchant | none at first |

  Demo logins and judges can't invite on live (like `DemoLogins::mayChangeCreditSetting`).
- **Single use:** acceptance is a conditional UPDATE
  `WHERE accepted_at IS NULL AND revoked_at IS NULL AND expires_at > now`. A second use,
  revoked or expired link gets the same "This invite link isn't valid" page (no detail),
  like `PayCodes::NOT_VALID`.
  - Revoke: from a "Pending invites" list on the inviter's page (`Confirmations`).
  - New link: revokes the old one.
- **Rate limits:**
  - Create: `throttle:30,60,invitations.store` per user.
  - At most 200 open invites per organization.
  - Accept: `throttle:10,1` per IP plus `auth-forms`.
- **Invitee setup:**
  - **New email:** the page asks for a name and password (Fortify's
    `CreateNewUser`-style rules, not registration) and confirms the email the invite
    names. It creates the user and the membership, links `employees.user_id` for an
    employee invite (the employer admin picks the roster row when inviting), and signs
    them in.
  - **Existing account:** "Sign in to accept". After sign-in the membership is added to
    that account.
  - Two-step sign-in can be turned on from Your account afterwards, as today.
- **Now (no email):** the link is shown **once** to the inviter, with a Copy button and
  `print-hide`, to pass on themselves. After that only Revoke or New link.
- **Later (SES):** the same link is emailed through Laravel's SES mailer from
  `uselocalgoods.com` (SPF/DMARC already set), after `DemoMailGuard`. The copy option
  stays. Email verification, password reset and the employee roster upload come with
  it. **Not yet:** SES is decided when the first real pilot organization is about to
  join.

### 5. One sign-in, several memberships
- `/login` stays the only sign-in for every role. Judges' magic links have ended, and
  the sandbox stays separate.
- After sign-in:
  - **One active membership:** go to its dashboard.
  - **More than one:** a "Choose where to go" page (`/choose`). The choice is stored in
    the session as `membership_id`. A switcher appears in the Account menu
    ("Switch to: Meridian (HR) / your wallet").
- The `role:` middleware reads the current membership's role, not `users.role`.
  Switching re-renders the shell. No session regeneration is needed, but the
  membership is re-checked each request.
- Typical multi-membership users: an HR admin who is also an employee of the same
  employer, or a BID admin who also runs a merchant.

### 6. Privacy, Terms and retention

| Step | New data | Privacy/Terms change |
|---|---|---|
| Memberships | which organizations a login belongs to, who added it | Privacy "What we collect" + retention row |
| Invitations | invitee email, inviter, times | Privacy row; Terms: "only invite people you're allowed to" |
| Employer sign-up | org name, contact name, work email, office address, headcount, terms acceptance | Privacy section like merchant applications; Terms: employer program terms, prototype, test mode, no real money, who may accept for an organization |
| SES | email delivery logs at AWS | Privacy "Third parties" adds Amazon SES |

Retention (`config/retention.php`, new purge commands in `RetentionPreview::DAILY_PURGES`
with `--dry-run`, tests, and a /privacy row each):
- Invitations: unaccepted are deleted 30 days after expiry or revocation. On accepted
  ones the token hash is cleared at once, and the row is kept while the membership exists
  (it shows who added whom).
- Employer applications:
  - declined: 12 months after the decision (as merchants)
  - abandoned (approved but no admin set up): invite expired + 90 days
  - finished: kept with the employer record
- Revoked memberships: the row is kept for 7 years if it touched money (audit), else
  12 months.

### 7. Demo world vs real organizations
- The `is_demo` flag splits the worlds.
  - `DistrictRules::ensureRedeemable` refuses a demo employee at a real merchant and the
    reverse, and the wallet lists only the same world.
  - Demo activity, demo logins, the collusion example, the sandbox template and the
    seeders touch `is_demo` rows only.
  - `DemoResetter` refuses outright if any non-demo organization exists. It is already
    off in production.
- **The current Golden Triangle row stays the demo district.** A real Golden Triangle
  program would be a separate row with the same boundary and `is_demo=false`.
- Real organizations still run in Stripe test mode with no real money until live mode
  is a separate, later decision. Every screen keeps the test-mode labels.
- Sandboxes stay demo-only and never see a real organization (the template is built from
  demo rows only).

## Order of small, shippable steps

Each step deploys on its own and keeps the live site looking the same unless noted.
Timing (Finn): **steps 0–1 now; steps 2–5 in January; steps 6–10 only once a pilot BID
or employer is lined up; step 11 at least a month after the new model is live.**

0. **Isolation tests first (tests only, no deploy needed).**
   - Adds the two-tenant fixture (`Tests\Concerns\TwoTenants`), `TenantIsolationTest`
     (pages, CSVs, JSON), the write sweep (`TenantWriteIsolationTest`) and
     `SingleTenantShortcutsTest`, with today's offenders listed as known leaks (each with
     the step that fixes it). A new leak fails; a fixed leak still listed fails too.
   - No migration.
   - Lowest-cost, highest-value step: it makes every later leak visible.
1. **Memberships + "my employer" from the login (one employer, no visible change).**
   - Migration `organization_memberships` + backfill. Snapshot `before-memberships`.
   - Adds `CurrentOrganization` and `ResolveMembership`.
   - Replaces `Employer::orderBy('id')->first()` in the employer dashboard, payroll and
     correction controllers. Adds 404 policies on `{purchase}`.
   - Removes those entries from the step-0 allowlist.
   - Tests: a second HR admin sees only their own employer.
   - Removes the largest risk.
   - **Built (2026-12-10); deployed and checked on live.** Migration
     `2026_12_11_000001_create_organization_memberships` (stops before changing anything if an
     HR admin can't be linked to exactly one employer). `CurrentOrganization` + `ResolveMembership`;
     only employer pages require a membership so far (`ResolveMembership::ENFORCED_ROLES`).
     `CreditPurchasePolicy` (404). Sandbox templates carry a schema key; a sandbox from an older
     template says "out of date" with Start over and Exit. Judges view the demo employer named in
     `demo.accounts.employer_admin.business` (step 3 replaces this with `is_demo`). Open gaps are
     listed in `TenantIsolationTest::KNOWN_MEMBERSHIP_GAPS`.
2. **District scoping of BID pages (one district, no visible change).**
   - BID pages require an active district membership (`ResolveMembership::ENFORCED_ROLES` gains
     the BID admin; remove its `KNOWN_MEMBERSHIP_GAPS` entry).
   - Migration `bids.district_id` + backfill. Snapshot `before-bid-district`.
   - Covers Fraud Review, review decisions, applications, participation, impact (page +
     CSV, file name from the district slug), partnership, program fee, eligibility,
     corrections queue, `WaitingForAPerson`, `RecentActivity` and the Admin Home cards.
   - `RedemptionPolicy::review` checks the district.
   - `Merchant::redeemableFor` stops being unrestricted for an employer with no district.
   - **Built (2026-12-10); deployed and checked on live.** Migration `2026_12_12_000001_add_district_to_bids`
     (nullable, unique; links the one BID to the default district, does nothing on an empty
     database, stops before changing anything with more than one BID). `CurrentOrganization`
     gains `district()`, `listDistrict()` (null = every district, platform admin only),
     `pageDistrict()` (the platform admin sees the demo district on one-district pages, with
     "Viewing: Golden Triangle (demo)"), `bid()`, `managesDistrict()` and `demoDistrict()`;
     named `inDistrict` scopes on Employer, Merchant, MerchantApplication, Redemption and
     Correction. `RedemptionPolicy::review`, the new `MerchantApplicationPolicy` and
     `RedemptionDecision::mayCancel` check the district (404). The candidate list belongs to
     `eligibility.candidates_district`. Every step-2 entry is off the step-0 lists. Left open on
     purpose, each checked in `TenantIsolationTest::KNOWN_DISTRICT_GAPS`:
     - the platform admin's district picker on one-district pages (step 7);
     - what a BID admin sees on Where the Money Is with more than one district (step 4; today the
       platform-wide totals, with no names);
     - "Golden Triangle" wording on another district's BID pages (step 4);
     - `DistrictRules::ensureRedeemable` still lets an employee of an employer with no district pay
       anywhere (step 3; a money rule, unchanged here).
3. **Demo/real flag.**
   - Migration: `is_demo` on four tables, backfilled true. Snapshot `before-is-demo`.
   - Same-world rule in `DistrictRules`; `DemoResetter` refusal; generator, seed and
     sandbox restricted to demo rows.
   - Tests: a demo employee can't pay a real merchant; fraud input unchanged.
   - **Built (2026-12-11); deployed and checked on live.** Migration `2026_12_13_000001_add_is_demo_to_organizations`
     (snapshot `before-is-demo`): not-null `is_demo` (default false) on the four tables; every row
     that exists when the column arrives is marked true; a table that already has it is skipped,
     so a second run changes nothing. Choices made:
     - **The district decides the world, enforced by a model hook** (`DemoWorld::sync` on Bid,
       Employer and Merchant saving; `DemoWorld::guardDistrict` on District) rather than in each
       service, because about fifteen places create these rows (seeders, merchant applications
       live and in a sandbox, the sandbox template, tests) and there are no model factories. A new
       row, or one getting its first district, takes the district's flag; any other save where they
       differ is refused; a district's flag can't change once anything belongs to it. A row with no
       district keeps what it was given (default real). Merchant applications also pass the
       district when they create the shop.
     - **Same-world money rule:** `DistrictRules::mayRedeem` needs the employer's district (none =
       spends nowhere, new `NO_PROGRAM` message) and the same `is_demo` on employer and merchant;
       `Merchant::redeemableFor` filters by it. Since the district decides the world, the flag check
       is a second line for rows written around the hooks.
     - **Demo machinery:** `CurrentOrganization::demoDistrict/demoEmployer/demoEmployee/demoMerchant`
       select `is_demo` rows (judges' fallbacks, the generator, the sandbox template, demo logins);
       the collusion example runs only in a demo district (404 for a real district's BID admin);
       `DemoResetter` refuses when any real organization exists; the seed refuses a non-demo default
       district; Demo Tools and the demo activity page follow the world.
     - **Tests:** the two-tenant fixture's tenant B is a real organization, so the isolation sweeps
       cover both worlds. The step-3 entries are off the step-0 lists. New known gap for step 8 in
       `TenantIsolationTest::KNOWN_DISTRICT_GAPS`: the honesty labels ("Demo: fictional data", "All
       people and transactions are fictional") must follow the world before a real organization
       exists.
     - **Fraud:** the AI input for a demo merchant equals a recording made before the change, and is
       the same with the world flipped to real (`FraudInputDistrictTest`). No prompt, input, eval
       or lock change.
     - **Privacy:** the flag describes organizations, not people; nothing new is collected, so
       /privacy and /account/data are unchanged.
4. **Second demo district in the sandbox only.**
   - No live migration.
   - The sandbox template gains a second fictional district, BID, employer and merchant.
   - "Golden Triangle" view strings come from the district.
   - Exercises the scoping in a real browser with no live risk.
   - **Built (2026-12-11); deployed and checked on live.** No migration. Choices made:
     - **Sandbox only:** `Database\Seeders\SandboxSecondDistrictSeeder` refuses unless the default
       connection is the template being built, and only `SandboxTemplateBuilder` runs it
       (`LiveSeedOneDistrictTest`: a live-style seed has exactly one district). The template's file
       name now includes `SandboxTemplateBuilder::CONTENT_VERSION` (2), so a deploy without a
       migration still gets a new template within five minutes; older sandboxes keep one district
       and show no choice.
     - **Contents, all fictional:** Larkspur Row BID (`larkspur-row`, a rectangle around 14th and M
       St NW, east of the Golden Triangle), its BID, Tallowbrook Partners with four employees, and
       three merchants in existing categories (Kettlewhistle Café, Mapleknot Paper Goods,
       Bramblecut Barbers; food, shops, services) with 4–5 item menus at their default tax
       category. History: one simulated purchase and one $50 allowance each through `CreditLedger`,
       no sales; the build checks `SolvencyCheck::history()` again. Four more sandbox logins
       (`{key}-larkspur-row@sandbox.invalid`) with their memberships; the reviewer is one login.
     - **Choosing a district:** `SandboxDistricts` (session key `sandbox_district`) and
       `POST /sandbox/district` sign in as the same role in the chosen district. The bar gets a
       "District" row of buttons like the role buttons; Change merchant, the sale pop-up and
       "See this as the merchant" follow the district's employee and merchant logins. The checklist's
       impact step says once: "choose Larkspur Row under District…". The sandbox's Apply to join still
       places shops in the demo district (step 9), so the other BID admin is told so instead of
       offered the button. The collusion example is offered only in the demo district.
     - **Wording:** `District::shortName()/contextLine()` and `CurrentOrganization::homeDistrict()/
       contextLine()` give the app-shell default and the employer, merchant, menu, wallet and BID
       headers; the employer lede, the wallet's list and map (`DistrictDiagram` takes a district; only
       the Golden Triangle has street labels), the impact page's recirculation note and `/district`
       (signed in: the login's own district). Kept on purpose: the landing page, the one-minute
       summary, the business model and projection pages, Who Does What's disclaimer, the merchant
       eval page, the judges' page, the "Not affiliated with the Golden Triangle BID." footer and the
       README. `seesDemoActivity()` also needs the demo district.
     - **Where the Money Is:** a BID admin sees `money.district`: `DistrictFunds` (display only)
       counts its employers', employees' and merchants' positive balances and the payments held at its
       merchants, like `SolvencyCheck::now()`; no Operating, money in hand, Stripe balances, sweeps,
       earned money or check. The platform admin's and the judges' pages are unchanged.
     - **Tests:** both step-4 entries are off `KNOWN_DISTRICT_GAPS` (the wording check now sweeps
       every signed-in page of tenant B) and `DistrictMapController` is off the shortcut list.
       `SandboxSecondDistrictTest`, `SandboxDistrictSwitchTest`, `DistrictWordingTest`,
       `WhereTheMoneyIsDistrictTest`, `FraudInputSandboxDistrictTest`, `LiveSeedOneDistrictTest` and
       the local browser spec `tests/e2e/sandbox-second-district.spec.mjs`. No fraud prompt, AI input,
       eval data, lock, money rule or Stripe change.
5. **Membership switcher.**
   - Every role page requires an active membership (remove the `KNOWN_MEMBERSHIP_GAPS` entries).
   - `memberships:purge` (`--dry-run`, `DAILY_PURGES`, tests) ships with revocation: removed
     memberships kept 7 years if they touched money, otherwise 12 months (§6).
   - No migration planned (built with one: the removal reason, see below).
   - Adds `/choose`, the Account-menu switcher and the `role:` middleware on the current
     membership.
   - Tests: two memberships, switching, a revoked membership ends access next request.
   - **Built (2026-12-11, not deployed).** One additive migration after all (Finn: the removal reason
     is kept), `2026_12_14_000001_add_revoke_reason_to_organization_memberships`, snapshot
     `before-membership-enforcement`. Choices made:
     - **The acting role:** `User::actingRole()` is the role of `CurrentOrganization::current()`
       (the session's chosen membership if it is still the login's own and active; else the only
       one; else the one `users.role` names, as the default). `hasRole()`, the `role:` middleware and
       every gate read it; `users.role` is still written but decides nothing
       (`ActingRoleScanTest` lists the reads left, none an access decision). Judges stay known by
       `users.role` and keep their read-only view-as with no membership.
     - **Enforcement:** `ResolveMembership::ENFORCED_ROLES` is every role but the judge's. On a role
       page: no active membership = not linked; several and none chosen = `/choose`, then back to
       the page; a page of another membership = "Switch to open this page". A stale or forged
       `membership_id` is dropped; a new sign-in starts with none. A merchant login with no shop now
       sees "not linked" instead of an empty dashboard. The sandbox's role and district switchers set
       the session's membership (every sandbox login has exactly one).
     - **No one locked out:** `memberships:top-up` (dry run unless `--apply`; changes nothing when any
       login can't be decided) runs from the predeploy hook with `|| true`, so it never blocks a deploy
       or the origin kill switch. It is a bridge: a known gap (step 6) says to remove it from the hook
       once invites create memberships. `memberships:audit` (read-only, counts only) stays. Both are
       on `artisan-as-webapp.sh`'s allowlist.
     - **Revocation:** platform admin only, from Accounts (`RevokeMembership`, `Confirmations`,
       reason 3–500 characters with "Short and factual. Don't include sensitive personal details.").
       Refuses your own last platform access and the shared demo logins. Employer admins removing
       employees and BID admins removing staff come with invites (steps 6–7).
     - **Retention:** `memberships:purge` (`DAILY_PURGES`) deletes removed rows after 12 months, or 7
       years if they touched money (`MembershipRetention`: a money actor column names the login, or
       the employee's wallet, the HR admin's employer or the merchant had money records; any date).
       The reason is personal data: on /privacy, on /account/data, purged with the row.
     - **Tests:** `MembershipTopUpTest`, `MembershipEnforcementTest`, `MembershipSwitchTest` (two
       tenants), `RevokeMembershipTest`, `MembershipRetentionTest`,
       `MembershipRevokeReasonMigrationSafetyTest`, `ActingRoleScanTest`, local e2e
       `tests/e2e/choose-membership.spec.mjs`. The step-5 entries are off `KNOWN_MEMBERSHIP_GAPS`; new
       known gaps: the top-up bridge (step 6) and the landing page's "employers in the Golden Triangle"
       (step 7). No fraud prompt, AI input, eval data, lock, money rule, fee or Stripe change.
6. **Invitations, employer admin → employees and admins (copyable links).**
   - Migration `invitations`. Snapshot `before-invitations`.
   - Adds the accept page, the pending list, revoke, rate limits and the purge command.
   - Updates Privacy and Terms.
   - Live demo logins can't invite (sandbox can).
   - **Built 2026-12-11, not deployed.** One additive migration
     (`2026_12_15_000001_create_invitations`, snapshot `before-invitations`).
     - **Rules:** `InvitationRules`: an employer admin invites employees and other HR admins of the
       employer they act for now; the platform admin the same for any employer; nobody else yet.
       Judges never; shared demo logins not on live (`INVITES_LOCKED`), yes in a sandbox. Another
       employer's invite, roster row or membership is a 404.
     - **Links:** `Invitations` is the only writer. 48-character token, only its SHA-256 stored and
       cleared on use or revoke, `hash_equals`, `/invite#<id>.<token>` posted by the page
       (`form[data-invite-link]`), never in a log or query string. 7 days, one email, at most 200
       open per employer, one open per roster row and per email. Shown once
       (`new_invitation_link`, copy button, `print-hide`), then Revoke or New link (`Confirmations`).
       Create `throttle:30,60` per user, open and accept `throttle:10,1`.
     - **Accept:** single use by a conditional `UPDATE … WHERE accepted_at IS NULL AND revoked_at IS
       NULL AND expires_at > now`; every miss is the same "This invite link isn't valid" page (404).
       New email: name, the email typed again, password (`PasswordValidationRules`); not open sign-up.
       An existing account signs in first and comes back; signed in as someone else: log out offered.
       Employee invites link `employees.user_id` (one wallet per login). We never say the email is
       verified (risk above).
     - **Removed, then invited again** (Finn): accepting revives the one membership row; the removal
       it reverses (when, by whom, reason) is copied onto the invitation (`previous_*`,
       `restored_membership_id`) first, so every removal survives; /account/data shows each.
     - **Roster and removing access:** People page (`employer.people`): add someone to the roster
       (name only; staff number = id); rename or remove a row only with no login, no open invite and
       no money history (`RosterRows::HISTORY_TABLES`). `RevokeMembership` also lets an HR admin
       remove employee and HR admin access in their own employer, never their own when they are the
       last HR admin (`OWN_LAST_EMPLOYER_ADMIN`); removing an HR admin revokes their open invites.
       Wallets, credits and history stay; Give credits marks "No access" (display only).
     - Platform admin: `/admin/invitations` (People & Access).
     - **Bridge removed:** `memberships:top-up` is out of the predeploy hook (kept by hand, dry run
       unless `--apply`); `memberships:audit` stays. `KNOWN_MEMBERSHIP_GAPS` is empty.
     - **Retention:** `invitations:purge` (`DAILY_PURGES`, after `memberships:purge`): unused invites
       30 days after expiry or revocation; used ones once their membership is gone. /privacy,
       /terms ("Only invite people you're allowed to add to your organization.") and /account/data.
     - **Sandbox:** invites to `@sandbox.invalid` only; accepting in the same browser asks for a
       name only and signs the shared session in as the new login (sandbox file only).
     - **Tests:** `InvitationRulesTest`, `InvitationAcceptTest`, `MysqlInvitationAcceptRaceTest`,
       `InvitationReviveTest`, `EmployerRemoveAccessTest`, `RosterRowsTest`, `PurgeInvitationsTest`,
       `SandboxInvitationTest`, `InvitationsMigrationSafetyTest`, local e2e
       `tests/e2e/invitations.spec.mjs`. No fraud prompt, AI input, eval data, lock, money rule, fee
       or Stripe change.
7. **BID → employer admin and BID → merchant invites; platform admin adds a district.**
   - No migration beyond step 6.
   - `districts:add` command (boundary file + hash, dry run, `artisan-as-webapp.sh`
     allowlist).
   - **Built 2026-12-12, not deployed.** No migration: `invitations.organization_type` already holds
     `district` and `merchant`.
     - **Rules (`InvitationRules`, one table):** an employer's HR admin invites its employees and HR
       admins. A BID admin acting for district D invites HR admins of D's employers (never their
       employees) and the login for D's approved, live merchants. The platform admin invites all of
       these, plus BID admins for any district. Judges never invite; shared demo logins not on live
       (`INVITES_LOCKED`), yes in a sandbox. Another district's anything is a 404 on the pages.
     - **No employer is created in this step.** BID invites are for employers that already exist;
       adding employers comes with self sign-up (step 8).
     - **Merchant invites:** accepting makes the login the shop's `merchants.user_id`, as
       `MerchantApplications::startOnboarding` does, with its merchant membership. One login per
       shop is kept:
       - a shop whose login still has access is refused (`SHOP_HAS_LOGIN`), and it has at most one
         open invite;
       - a login that already runs another shop can't accept (`ALREADY_RUNS_A_SHOP`, because
         `User::merchant` is one shop);
       - when a removed login's shop is invited again, the link moves to the new login, and the old
         login keeps its revoked membership;
       - removing access doesn't clear `user_id`: the membership check already stops that login.
     - **Removing access (`RevokeMembership`):** a BID admin of D removes HR admin and merchant
       memberships in D, and their own BID access unless they are D's last BID admin
       (`OWN_LAST_DISTRICT_ADMIN`). Never employees or other BID admins; only the platform admin
       removes those. Removing an HR or BID admin revokes the open invites they made with that
       access.
     - **Pages:**
       - District People (`bid-admin.people`): invite, pending invites (HR admin and merchant only),
         people with access (initials and organization), remove access.
       - `/admin/invitations` gains BID admin and merchant forms and shows every open invite with
         its organization.
     - **District picker:** the platform admin's one-district pages take `?district=<slug>` and
       remember it in the session (`RememberPlatformDistrict`,
       `CurrentOrganization::PLATFORM_DISTRICT_KEY`); the demo district is the default.
       `<x-viewing-district>` shows "Viewing: … (demo|real)" and plain links. For BID admins and
       judges `?district=` does nothing.
     - **`districts:add`:**
       - dry run unless `--apply`; `--demo` or `--real`;
       - the boundary is `database/districts/<slug>.geojson`, with provenance in the Feature's
         properties (`DistrictBoundaryFile`: one closed Polygon ring inside DC, no crossing edges,
         0.02 to 15 km²; https source; a demo description says fictional);
       - the stored bytes and SHA-256 are the file's, as for the Golden Triangle;
       - it refuses a taken slug or name, and an overlap of more than 1% with a district of the same
         world (decision 3: the other world may share a boundary);
       - `--real` is refused in production while the honesty labels still say "fictional"
         (`HonestyLabels::FOLLOW_THE_WORLD`, step 8); never in a sandbox;
       - it creates the district and its BID only; `member_businesses` stays empty until set on
         Program Fee ("Set the number of member businesses first." refuses a checkout);
       - `artisan-as-webapp.sh` checks each argument and now passes arguments as an array (quoted
         with `%q` for `su`).
     - **Landing copy (Finn's wording):** "For employers in DC's business improvement districts ·
       demo set in the Golden Triangle", a matching meta description, and "For business improvement
       districts" on the BID card. The footer, one-minute summary and README are unchanged.
     - Both step-7 entries are off `KNOWN_DISTRICT_GAPS` (only the step-8 honesty-label gap is
       left). Privacy and Terms already say "the role and organization", so their wording and date
       are unchanged; /account/data names the invite's organization.
     - **Tests:** `BidInvitationRulesTest`, `MerchantInvitationTest`, `BidRemoveAccessTest`,
       `BidPeoplePageTest`, `AdminBidInvitationsTest`, `AddDistrictTest`,
       `ArtisanAsWebappScriptTest`, `PlatformDistrictPickerTest`, `SandboxBidInvitationTest`,
       `LandingPageTest`, local e2e `tests/e2e/bid-invitations.spec.mjs`. No fraud prompt, AI input,
       eval data, lock, money rule, fee or Stripe change.
8. **Employer self sign-up**, behind `EMPLOYER_SIGNUP_ENABLED` (off).
   - Migration `employer_applications` + events + employer status/terms columns.
     Snapshot `before-employer-signup`.
   - Adds the shared `ApplicationPipeline` trait, queue, status page, terms acceptance
     gate, purge, and Privacy/Terms/FAQ updates.
   - **Built (2026-12-12); not deployed.** One migration
     (`2026_12_16_000001_add_employer_signup`, snapshot `before-employer-signup`). No fraud prompt,
     AI input, eval data, lock, money rule, fee, fee flag or Stripe change. Choices made:
     - **Data:** `employer_applications` and append-only `employer_application_events` (same shape as
       the merchant ones). Terms acceptances go in their own append-only
       `employer_terms_acceptances` (employer, version, login, full name, job title, time), not on
       `employers`, so a new terms version never overwrites an earlier attestation. **No
       `employers.status`:** no state needs it (unapproved = no row; "terms pending" is worked out).
       `employers.bid_id` becomes nullable, so an employer can be approved in a district with no BID
       row (rolling back refuses before any change once one exists). Nothing in `app/` read it.
     - **Open districts (Finn's choice):** an explicit switch, `districts.employer_signup_opened_at`,
       set or cleared by the platform admin with a reason on Employer Applications
       (`DistrictSignupSettings`, append-only `district_signup_changes`). Real districts only; a new
       real district from `districts:add` starts closed.
     - **Statuses:** applied → approved → active, or applied → declined. The office address is
       checked before anything is saved (outside, not found or not checked = no row), so
       `address_checked` is never a separate step. Active = the first HR admin used the invite
       (`EmployerApplications::adminSetUp`, called inside `Invitations::accept`).
     - **Shared pipeline:** `App\Services\Applications\ApplicationPipeline` (claim, move, log,
       ensureStaff, reason, hashToken, the status-key lookup). Every merchant application test
       passed unedited; only `SingleTenantShortcutsTest`'s pinned line numbers moved.
     - **The form** `/employers/apply` (`EMPLOYER_SIGNUP_ENABLED` exactly true; off = 404 and no
       link): organization, open district, office address, headcount, contact name, job title, work
       email, the two checkboxes, the terms version and "The district's BID can see your
       organization's participation figures." Honeypot, the Contact page's timing token (now
       `App\Support\FormTimingToken`), 3 per 10 minutes. No AI. Status link
       `/employers/apply/status#id.token`, shown once.
     - **Review:** `/bid-admin/employer-applications` (menu after Merchant Applications). A BID admin
       sees and decides its own district's only when it has a BID row; the platform admin sees all
       (district filter links) and decides any; anything else is 404. Approve and decline use
       `Confirmations`, a reason and the `approve`/`decline` bags. Approval makes the employer and
       the first HR admin invite (the reviewer is the inviter) in one transaction; the link is
       shown once. The status page's "Set up your sign-in" revokes it and makes a fresh one
       (`Invitations::reissueForApplication`: the status token is the authority, `InvitationRules`
       is not asked again, every email check still runs), handed to `/invite/accept` through the
       session.
     - **Terms gate:** `EmployerTerms` and `EnsureEmployerTermsAccepted`. Required for a real
       employer or any employer that came through sign-up; the seeded demo employers are **exempt,
       not backfilled** (a backfilled attestation would be a fake record by a fictional person, and
       the shared demo HR login must keep working after a version bump with no deploy step). Gated:
       buy, pay, Checkout, sandbox return, give, invite, new link, roster add and rename.
       **Anything that stops, lowers or exits always works (Finn):** cancel, revoke, remove from the
       roster, remove access, and the unspent-credit refund request. The program form saves
       lowering, switching an occasion off and adding or lowering a budget cap; raising or starting
       anything is refused whole. A new `employer_signup.terms_version` shuts the gate until an HR
       admin accepts again; earlier acceptances stay.
     - **Honesty labels follow the world:** "Demo: fictional data" and "All people and transactions
       are fictional" only signed out, in a sandbox, to judges, and to anyone whose every
       organization is demo (`HonestyLabels::demoFor`; one-district pages follow the district; the
       platform admin gets the real wording once any real district exists). Real world: "Prototype.
       Payments run in Stripe test mode: no real money is charged or paid out." (or "are
       simulated"), and the print header "Prototype · <money mode>". The landing totals count demo
       merchants only. Privacy, Terms, FAQ and Security scope "fictional" to the public demo.
       `FOLLOW_THE_WORLD` is true, so `districts:add --real` runs on live. `KNOWN_DISTRICT_GAPS` is
       empty.
     - **Retention:** `employer-applications:purge` (daily): declined 12 months after the decision,
       never decided 12 months after sending, approved with no sign-in 90 days after the invite
       expired; active kept with the employer; the employer always stays. Terms acceptances are
       kept with the employer (7 years if money moved). /privacy, /terms (`#employers`), FAQ and
       /account/data updated.
     - **Sandbox:** `/sandbox/employers/apply`, always on inside Try it yourself, into the current
       demo district with a made-up `@sandbox.invalid` email; approve as that district's BID admin;
       "Set up your sign-in" signs the same browser in as the HR admin; then the terms gate.
       Optional checklist step 8.
     - **Tests:** `EmployerSignupMigrationSafetyTest`, `EmployerApplyFormTest`,
       `EmployerSignupFlagTest`, `EmployerApplicationStatusLinkTest`, `EmployerApplicationReviewTest`,
       `EmployerApplicationPipelineTest`, `EmployerTermsGateTest`, `PurgeEmployerApplicationsTest`,
       `HonestyLabelsWorldTest`, `PublicClaimsRealWorldTest`, `SandboxEmployerSignupTest`, local e2e
       `tests/e2e/employer-signup.spec.mjs`.
9. **Merchant applications choose a district** (`MerchantApplications:76`, `:217`, `:250`
   stop using the defaults). No migration.
   - **Built (2026-12-16); not deployed.** One small additive migration after all
     (`2026_12_17_000001_add_merchant_application_districts`, snapshot `before-merchant-districts`):
     the open switch needs a column, and a district with no BID row needs `merchants.bid_id`
     nullable. No fraud prompt or input, eligibility prompt or input, eval data, holdout, lock,
     money rule, fee or Stripe change. Choices made:
     - **Which districts take applications:** an explicit switch like step 8's,
       `districts.merchant_applications_opened_at`, set or cleared by the platform admin with a
       reason on the Employer Applications page ("Which districts take merchant applications"),
       real or demo. The log is the same append-only `district_signup_changes` with a new `kind`
       column (`employer` default, `merchant`): same shape, same service
       (`DistrictSignupSettings::set(..., $kind)`), and its `changed_by_user_id` is already classed
       in `MembershipRetention`. The migration opens every demo district that exists (on live, the
       Golden Triangle) with one log row each and no person named, so `/apply` works as before; a
       district made later (Larkspur Row in the template, `districts:add`) starts closed.
     - **The form:** `/apply` offers the open districts. One open (live today) = no choice shown and
       the page looks as before (a hidden `district_id`; a form posted without it lands there); two
       or more = a District select and a neutral heading; none = "No district is taking
       applications from shops right now." and nothing saved. A closed or made-up district is a
       validation error. Guards unchanged (honeypot, 3 per 10 minutes; it never had a timing
       token).
     - **Address on submit (Finn's choice):** the address is looked up through `DistrictCheck`
       (the sandbox's `CappedGeocoder`). Only "found and outside the chosen district" refuses, with
       nothing saved. Not found, DC down or a sandbox over its lookups = saved as before, and the
       BID admin's eligibility check says so. The answer is not stored on the application and never
       reaches the AI; `runCheck` is unchanged and reuses the cached lookup, so a shop costs one DC
       call (and one of a sandbox's five) as before.
     - **Pipeline:** `MerchantApplications::submit($data, $district)` stores the district;
       `applyFromForm($data, $district, $anyDistrict)` adds the two checks. `startOnboarding` and
       `goLiveInSandbox` give the merchant `district->bid?->id` (null with no BID row; nothing in
       `app/` reads `merchants.bid_id`); `is_demo` comes from the district through `DemoWorld`.
     - **Review:** unchanged scoping from step 2, plus decision 15 as for employers: a BID admin
       reviews its district's applications only when the district has a BID row; otherwise only the
       platform admin (the queue says so). The platform admin's queue names each application's
       district.
     - **Merchant Eligibility Matching:** the input was recorded before any change
       (`tests/Fixtures/eligibility/demo-application-ai-input.json`) and stays byte-identical, also
       for an application in a second district. The boundary check uses the chosen district's. The
       candidate CSV still belongs to the demo district.
     - **Sandbox:** Apply as a new shop goes into the sandbox's current district (Golden Triangle or
       Larkspur Row), whatever the switch says; the "new shops join Golden Triangle BID only" line
       is gone. Approving as that district's BID admin puts the shop live there, in its wallet only.
     - **Privacy:** "the district you apply to" added to the merchant applications line (the row
       always recorded it, so the date is unchanged). The Apply form's DC lookup was already listed.
     - **Tests:** every step-9 entry is off `SingleTenantShortcutsTest::KNOWN`, which is now empty
       and must stay so. `MerchantEligibilityInputTest`, `MerchantApplyDistrictTest`,
       `MerchantApplicationDistrictPipelineTest`, `MerchantApplicationOpenSwitchTest`,
       `MerchantDistrictsMigrationSafetyTest`, `SandboxMerchantApplicationTest` (Larkspur Row), local
       e2e `tests/e2e/sandbox-merchant-districts.spec.mjs`; the older migration safety tests list
       the new columns as later ones.
10. **Email delivery through SES (paid).** Decided when the first real pilot
    organization is about to join. Invites, then password reset, email verification and
    the employee roster upload.
   - **Built (2026-12-17); not deployed; off until `MAIL_MAILER=ses` is set in Beanstalk.**
     One additive migration (`2026_12_18_000001_add_email_delivery`, snapshot `before-email`):
     `users.email_verification_required`, `invitations.email_proof_hash`, `email_sends`,
     `email_opt_outs`, `contact_replies`. New package `aws/aws-sdk-php` (Laravel's SES transport).
     No fraud prompt or input, eligibility prompt or input, eval data, holdout, lock, money rule,
     fee or Stripe change. The employee roster upload is not part of it. Choices made:
     - **One switch:** `EmailDelivery::active()` = `mail.default` is exactly `ses` and not a
       sandbox. Off (unset, `log`, anything else), every page reads as before and nothing is sent
       or logged (`EmailKillSwitchTest`). `MAIL_MAILER` is set only in Beanstalk
       (`EmailDeployFilesTest`); `ProductionConfig` refuses another real mailer, a From outside
       uselocalgoods.com and AWS keys while on SES (the instance role is used). From
       `Local Goods <no-reply@uselocalgoods.com>`, Reply-To `hello@uselocalgoods.com`
       (`mail.local_goods_reply_to`, set per email). SES client timeouts 3 s / 5 s.
     - **One sender:** `App\Services\Email\Outbox` only. Never inside a database transaction
       (throws outside production; refuses and reports in production), never to a demo or
       sandbox address (`DemoMailGuard` adds `sandbox.invalid` and `retired.invalid` and refuses
       everything inside a sandbox), a shared demo login, a judge or a removed login. A failure is
       caught and logged with the AWS error code only (SES messages can name the address), and the
       page keeps its copy-link fallback. One `email_sends` row per attempt (type, user id or an
       HMAC of the address, reference, status; never the address or the body), 90 days
       (`email-sends:purge`). Plain text plus simple HTML (`LocalGoodsMail`), no images,
       pixels or tracked links.
     - **Invites (essential):** every place a link is made emails it after commit; the copy link
       stays and says whether it went. The emailed link adds a proof (`#id.token.proof`; only its
       SHA-256 kept, cleared with the token): accepting from it sets `email_verified_at`; the copy
       link doesn't. The application status page's "Set up your sign-in" isn't emailed.
     - **Email confirmation:** only accounts made by an invite or a merchant application from now
       on (`email_verification_required`, live world only); demo logins, judges, sandbox logins and
       every older account never. `EnsureEmailVerified` on buy, pay, checkout, sandbox return,
       give, invite (employer, BID, platform admin), new link, accept the terms and Stripe
       onboarding start; stopping, lowering, revoking and removing never. Signed one-hour link with
       the login id and an HMAC of the address; Resend 3 per 10 minutes; banner in `app-shell`.
     - **Password reset:** only while on. Same answer for every address
       (`GenericPasswordResetLinkResponse`), sent after the response (`defer`) so timing doesn't
       tell either; 30-minute links to `/password/new#<token>` (`ChoosePasswordController`), with a
       paste field that works without JavaScript; a mistake re-shows the token in the hidden field
       only (`token`, `reset_link` never flashed). Resetting confirms the address. Demo logins,
       judges and removed logins get nothing and can't reset. `password-resets:purge` daily.
     - **Optional (`EmailCategory`):** shop decisions (approve or decline), employer declines
       (an approval sends the invite), and terms changes (`employer-terms:notify`, by hand, dry run
       unless `--apply`, once per version). Decision only, never the reason or a token. One-click
       unsubscribe (signed, HMAC of the address in `e=`, never the address; GET asks, POST acts,
       CSRF-exempt for RFC 8058) and "Email updates" on Your account. `NoEmailInUrlsTest`.
     - **Contact inbox Reply:** platform admin, confirmation, 10–5,000 characters, 10 per 10
       minutes; saved in `contact_replies` (who, when, text, status) and deleted with the message.
     - **Bounces and complaints:** SES's account-level suppression list only. SES accepts a call
       to a suppressed address and drops it, so the app records `sent`; the copy link is the
       fallback. An SNS webhook is left for later, once real volume shows it is needed.
     - **Placeholder addresses and the platform admin:** `DemoMailGuard` also blocks the reserved
       example.com/.org/.net/.test domains (the platform admin's fallback, the public judge and old
       demo addresses use them). `admin:change-email` moves the platform admin's login to a real
       inbox (then `PLATFORM_ADMIN_EMAIL` must match). Logins whose password the deploy sets from
       Beanstalk (`DemoLogins::passwordSetByDeploy`: the shared logins and the platform admin's)
       get no reset email and can't reset; the pages say the platform admin password lives in
       Beanstalk.
     - **Privacy, Terms, FAQ, What We Store About You:** Amazon SES, what is emailed, essential vs
       optional, opt-outs, four retention rows. `policies_updated` and `pages_updated.faq` are set
       to the deploy day before the zip is built.
11. **Cleanup.** Migration dropping `users.role`, `employers.bid_id` and
    `merchants.bid_id`, only after at least a month of the new model on live with tests
    green. Snapshot `before-role-cleanup`. Tests: migration safety, and a source scan for
    the removed columns.

    **Finn chose (2026-12-17) to do this now, overriding the one-month wait (decision 13),
    in two separately deployable parts with extra safeguards.**

    - **Part A (built 2026-12-17): stop using the columns, no drop.** Migration
      `2026_12_19_000001_add_is_reviewer_to_users` (snapshot `before-legacy-columns-a`):
      `users.is_reviewer` (default false), backfilled true for every `role = 'judge'` row.
      Reviewers are known by it (`User::isReadOnly()`, `User::reviewers()`); they still have no
      membership. Every read of the three columns is gone: access was already the current
      membership's role; the default membership with several and no choice is now the
      lowest-id active one (was the one `users.role` named); account types shown to admins
      and in logs come from `User::accountType()` (Judge, else the default membership's role:
      lowest-id active, else the most recently removed). A district's BID is `district->bid`;
      `Employer::bid()`, `Merchant::bid()` and `Bid::employers()/merchants()` are gone.
      `memberships:audit` no longer reads roles: it fails only on a non-reviewer login with no
      membership row at all (logins whose memberships were all removed are counted, not
      failed; Finn's choice). `memberships:top-up` is deleted (Finn's choice).
    - **Writes kept for a rollback of deploy 1:** `users.role` is still written where a login
      is made (`ReviewerLinks::invite`, `Invitations::accept`, a shop's login at go-live,
      the sandbox template, `DemoAccountSeeder`), through
      `App\Support\LegacyColumns::rollbackRole()`, because the previous release knows judges
      only by `role = 'judge'` and picks the default membership and the sandbox merchant login
      by it. It writes nothing once the column is gone, so this release also runs after part
      B's drop (`LegacyColumnsGoneTest`). `bid_id` is no longer written at all: the previous
      release reads it nowhere. The step 8 and 9 migrations' `down()` now fill a missing
      `bid_id` from the district's BID before making it required again (they still refuse a
      row whose district has no BID row).
    - **Scan:** `LegacyColumnsScanTest` (replaces `ActingRoleScanTest`) fails on any read of
      `users.role` and on any touch of the three columns outside `LegacyColumns::ALLOWLIST`
      (temporary, emptied by part B) and two permanent lists (other tables' columns of the
      same name; migration safety tests that write into an older schema).
    - **Part B (built 2026-12-18; deploy only after A is live):** migration
      `2026_12_20_000001_drop_legacy_role_and_bid_columns` (snapshot
      `before-drop-legacy-columns`) refuses, before any change ("Nothing was changed."),
      while `App\Support\LegacyColumns` exists or any non-reviewer login has no membership
      row at all (the same check as `memberships:audit`), then drops the three columns (and
      the two foreign keys). Its `down()` puts them back (nullable) and fills them: role
      `judge` for reviewers, else the lowest-id active membership's role, else the most
      recently removed membership's role; `bid_id` from the district's BID row (null
      without one). `LegacyColumns`, its five calls and `LegacyColumnsGoneTest` are gone; the
      scan's temporary allowlist is empty. Privacy's "Account details" and What We Store
      About You no longer list a role on the account (it is in the memberships);
      `policies_updated` 2026-12-18. If the app breaks after the drop, the part A zip runs
      without the columns.

## Risks
- A missed unscoped query leaks one organization's data to another. The step-0 sweeps
  and source scan are the defense, and must stay green.
- Backfill mistakes on live: covered by snapshots plus `*MigrationSafetyTest`s for each
  migration (SQLite and MySQL).
- Copy-paste invite links can be forwarded. They are single use, tied to an email,
  expire in 7 days and can be revoked, but the email isn't verified without SES.
- Real organizations next to fictional ones on one site could confuse people or mix
  money worlds. The `is_demo` rule and labels address this.
- Solvency and reconciliation stay one pool; a per-district view is display only.
- The frozen fraud prompt has one set of category ranges for all districts. That is
  fine as long as no district field is ever sent.

## Decisions from Finn (2026-12-10)

Status stays Proposed; these answer the open questions and are folded into the
sections and steps above. Items 15–16 were added later the same day.

1. **Bids and districts stay separate**, linked by `bids.district_id` (one BID per district).
2. **Real employers: yes, but only for a fictional-money pilot** in Stripe test mode,
   behind `EMPLOYER_SIGNUP_ENABLED` (off until a pilot BID agrees). No live money
   without a separate decision.
3. **Golden Triangle:** the current row stays the demo district; a real program is a
   separate row.
4. **Who approves an employer:** the district's BID admin, or the platform admin. In a
   district with no BID partner, only the platform admin.
5. **Location:** the employer's office (where its employees work) must be inside the district.
6. **BID visibility:** a BID admin may see per-employer figures for employers in its
   district. This is stated plainly in the employer terms and on the sign-up form.
7. **Invites:** 7 days, tied to one email, 200 open per organization.
8. **Employees:** one invite each for now; a roster upload comes later, after SES.
9. **Multiple memberships:** one login may hold memberships in different
   organizations, using the switcher.
10. **SES:** built in step 10 (2026-12-17), switched on by `MAIL_MAILER=ses` in Beanstalk only.
11. **Retention periods** in section 6 are accepted.
12. **Attestation:** a named person, with their job title, attests they can act for the
    organization. Store name, title, time and terms version.
13. **Cleanup:** drop `users.role` and `bid_id` only after the new model has run on live
    for at least a month with tests green. *Overridden by Finn on 2026-12-17: done now, in
    two deploys (step 11 parts A and B).*
14. **Timing:** steps 0–1 now; steps 2–5 in January; steps 6–10 only once a pilot BID
    or employer is lined up.
15. **"No BID partner"** means the district has no `bids` row (no BID with that
    `district_id`), not "no active partnership".
16. **A BID admin's per-employer view** shows the same figures the impact page shows today
    (no new figures, no names).

### Still open
None.
