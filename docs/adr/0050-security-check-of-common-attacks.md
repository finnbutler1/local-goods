# 0050. Security check of eleven common attacks on AI-built apps

**Status:** Accepted, implemented (2026-12-21). Not deployed. No migration. No fraud or eligibility
prompt, input, eval data, holdout, lock or money-rule change.

## Context

Apps built with AI help often share the same holes. For each one we found the code involved, wrote a
test that tries the attack, and fixed what the test showed. All eleven were already blocked; three
changes harden things further (marked FIXED below). The tests read the route list, views and files
as they are, so a page, form, export or file added later is covered without editing them.

## Results

1. **Changing an id reaches someone else's record (IDOR): SAFE.** `PersonalRecordIdorTest` covers
   people side by side in the same district, where only the per-record check stands between them:
   coworkers' pay codes, receipts and corrections; another merchant's menu, codes, held payments and
   payouts; another employer's purchases, Checkout returns, roster, people, invitations and
   allocations; feedback; invitation and application status links (id plus token). Every attempt is
   refused and the database is unchanged. Organizations in different districts were already covered
   by `TenantIsolationTest` and `TenantWriteIsolationTest` (ADR 0047 step 0). Contact replies are
   platform-admin pages (item 2).
2. **Opening an admin area by URL: SAFE.** `RoleRouteCoverageTest` reads every route under `/admin`,
   `/bid-admin`, `/employer`, `/merchant` and `/employee` and fails if one lacks a login and the
   area's role. One listed exception, `/merchant/orders/new`, checks in its controller (a sandbox
   shares one session across roles) and has its own test. Each route is then tried signed out and as
   every other role, including the shared demo logins: all refused, nothing changed. Removed
   memberships: `MembershipEnforcementTest`. Judges' writes: `JudgeReadOnlyTest`.
3. **Secrets in the browser: SAFE.** `BrowserSecretsTest` gives every secret setting a fake value in
   its real shape and finds none of them, and nothing shaped like a Stripe, Anthropic, AWS or Laravel
   key, on any page as anyone or in `public/build`. Only the Stripe publishable test key may appear.
4. **Code in names (XSS): SAFE, CSV guard shared (FIXED).**
   - `XssNamesTest` types code into every name, address, note and message and sweeps every page as
     everyone: it appears only escaped. Each `{!! !!}` in the views is listed with the reason no one's
     text reaches it; the scripts never write HTML from data.
   - CSV: the merchant, payroll and business-model exports already turned formulas into text. The rule
     is now one helper, `App\Support\SpreadsheetCell::safe`, used by all four exports (the impact
     export holds only numbers and dates, and now goes through it too). `SpreadsheetCellTest`.
   - Content-Security-Policy: proposal below; shipped as a separate step.
5. **Price tampering: SAFE.** `PriceTamperingTest` adds cheaper prices, smaller totals, no tax, no
   fee and "paid" to orders, pay codes, the merchant's confirm and buying credits; stored amounts come
   from the menu, the tax table, the fee setting and the code. Typed amounts (Other amount, pay in
   person, buy credits) are the one number people choose: dollars with at most 4 digits (6 for an
   employer), never more than the balance (or the demo cap), and every redemption goes through
   Redemption Fraud Detection. The BID program fee: `BidProgramFeeChargeTest`.
6. **Negative or absurd numbers: SAFE.** `BadNumbersTest` sends −5, 0, 1.555, 1.5 (quantities),
   1e9, huge numbers and text to every amount and quantity field people type, including refund
   amounts above what was paid. Each is refused and changes nothing; a good value is accepted.
7. **Skipping payment: SAFE.** `SkipPaymentTest`: in Stripe test mode, the Checkout return pages
   opened directly (with or without a made-up session id), Continue paying, the status poll and an
   unsigned or wrongly signed webhook leave the purchase pending, with no credits and no success
   message. The same for the BID program fee return and merchant onboarding. A sandbox's own return
   with a forged id: `SandboxStripeCheckoutTest`.
8. **`.env` and other files: SAFE, two hardenings (FIXED).** `SensitivePathsTest`: 40 sensitive paths
   answer 404; the web root is `public/`; nginx serves only real files there; `public/` holds only
   listed files; nothing links `storage/`. Hardening: the framework's `/storage/{path}` download and
   upload routes (signed links, unused) are switched off (`config/filesystems.php`), and the deploy
   zip's forbidden-files check also refuses backups, database dumps, nested env files, `auth.json` and
   a stray `deploy.zip`. (nginx serves `public/.htaccess`, the standard Laravel file, as text; it holds
   nothing private.)
9. **Database exposure: SAFE; row-level security NOT APPLICABLE.** `DatabaseExposureTest`: a database
   error shows no query, table or connection detail; `/version` and the front end say nothing about
   the database; a user as JSON never carries a password or two-step secret; JSON answers are built
   field by field. Row-level security is a Postgres/Supabase feature for browsers that query the
   database directly. Here the browser never does: every query runs in Laravel, behind middleware,
   policies and `CurrentOrganization`. Not testable from the code: the RDS instance's "Publicly
   accessible" setting is No (Finn checked it in the RDS console on 2026-12-18).
10. **Prompt injection: SAFE.** `PromptInjectionTest`. Merchant Eligibility Matching gets an
    application's business name and address (free text) and category (fixed list) as values in a JSON
    object. An application telling the AI to approve it, with an AI that obeys, is still only a
    suggestion: only a BID or platform admin approves, no code acts on the suggestion, and answers that
    break the rules fall back to human review. Redemption Fraud Detection gets no free text at all
    (numbers, flags, server-chosen words and a fixed category) and holds on anything but a valid
    clear. Recommendation, nothing changed: the future Guide chatbot needs a fixed rule layer outside
    the model: an allowlist of read-only tools, no action that writes, and answers that never decide
    an approval or a payment.
11. **Flooding: SAFE.** `PublicWriteRateLimitsTest` fails if any write route that works without a
    login has no throttle with its own counter (or a named limiter proved in `RateLimitsTest`). One
    listed exception: `/demo/{any?}`, a redirect that reads and writes nothing. Each numbered limit is
    proved by one request too many.

## Content-Security-Policy: proposal to enforce

Today the policy is report-only (`SecurityHeaders`), so it blocks nothing. Proposed enforced policy:

```
default-src 'self';
script-src 'self' 'nonce-{random per response}' https://js.stripe.com;
style-src 'self' 'unsafe-inline';
img-src 'self' data: https://*.stripe.com;
font-src 'self' data:;
connect-src 'self' https://api.stripe.com https://m.stripe.network https://r.stripe.com;
frame-src https://js.stripe.com https://hooks.stripe.com https://checkout.stripe.com;
frame-ancestors 'none';
base-uri 'self';
form-action 'self' https://checkout.stripe.com;
object-src 'none';
upgrade-insecure-requests
```

What changes:

- **`'unsafe-inline'` leaves `script-src`.** That is the protection that matters: an injected
  `<script>` would no longer run even if escaping ever failed. The one inline script (the theme setup
  in `components/brand-head.blade.php`) gets the response's nonce, and so do the Vite tags
  (`Vite::useCspNonce()`). There are no inline event handlers, `javascript:` links or `eval` in our
  code today.
- **`frame-ancestors 'none'` starts working** (browsers ignore it in report-only), alongside
  `X-Frame-Options: DENY`.
- **`style-src` keeps `'unsafe-inline'` for now.** 45 `style=""` attributes remain, mostly in emails
  (which this header doesn't cover) and the styleguide. Removing them is a later step; the report-only
  header can carry the stricter style rule meanwhile.
- **Locally**, the Vite dev server's origins are still added, as today.

What could break, and how to check before switching:

- Anything inline we missed: run the new policy report-only first, then open every page as every role
  (the existing page sweeps and `npm run test:e2e`) with the browser console open.
- Stripe: Buy credits (embedded Checkout), a sandbox's hosted Checkout and the BID program fee, end
  to end in test mode. Check Stripe's current CSP list when shipping; Stripe sometimes adds origins.
- Kill switch: a Beanstalk setting `CSP_ENFORCE` (default on) that falls back to report-only without a
  redeploy.

Shipping it also updates `SecurityHeadersTest`, the CLAUDE.md line and the `/security` page (its
date changes with its meaning).

## Recommendation for the pilot checklist: AWS WAF

Not now. The app's own limits (item 11) stop one visitor hammering a form, but every request still
reaches the server. An AWS WAF web ACL on the CloudFront distribution with one rate-based rule (for
example, 300 requests per 5 minutes per IP address, then block) would stop a flood before it reaches
Elastic Beanstalk.

Cost at the published prices (check AWS's pricing page before turning it on): $5 a month for the web
ACL, $1 a month for the rule, and $0.60 per million requests inspected. At today's traffic (well under
a million requests a month) that is about $6–7 a month. AWS's managed rule groups (known bad inputs,
IP reputation) would add about $1 a month each. Put it on the pilot checklist, before real employers
and employees use the site.

## Rules this adds

- A new file in `public/` must be added to `SensitivePathsTest::PUBLIC_FILES`.
- A new `{!! !!}` must be listed, with its reason, in `XssNamesTest::RAW_OUTPUT`.
- Every CSV row goes through `SpreadsheetCell::safe`.
- A new public write route needs `throttle:N,M,<route name>`.
- A new route in an area needs `auth` and the area's `role:` (or a listed, tested exception).

## Addendum (2026-12-21): enforcing the Content-Security-Policy

Inventory before switching, checked in the code (views, `resources/js`, `app/`), not from memory:

- **Inline `<script>`:** one, the theme setup in `components/brand-head.blade.php` (every layout and
  error page uses it). It gets the response's nonce.
- **Inline event handlers:** three, which the proposal above missed: `onfocus="this.select()"` on the
  copy-a-link boxes in `admin/reviewers`, `dashboards/admin-home` and `invitations/partials/new-link`.
  An enforced policy would block them (the box would stop selecting its text). They move to
  `app.js` as a `data-select-on-focus` attribute.
- **None found:** `eval`, `new Function`, string `setTimeout`, `javascript:` links, Alpine, `<style>`
  blocks, outside fonts (all served from `public/build`), outside images other than Stripe's.
- **`style=""` attributes and JS that sets `.style`:** 13 attributes outside emails (logo, skeleton,
  projection bars, impact, employer, styleguide); `theme.js`, `app.js`, `back-to-top.js` set styles.
  Allowed: `style-src` keeps `'unsafe-inline'`. The report-only header carries `style-src 'self'`
  so the remaining ones stay visible in the console.
- **Vite assets:** `@vite` tags get the nonce (`Vite::useCspNonce`); locally the dev server's
  origins are added as today.
- **Images:** `data:` and the two-step QR code (inline SVG markup, not an image URL) are allowed.
- **Same-origin fetches:** the sale pop-up, pay code status, purchase status and Checkout secret
  calls go to `'self'`.
- **Stripe** (Stripe's security guide, read 2026-12-21): Stripe.js needs `https://js.stripe.com` and
  `https://*.js.stripe.com` (script, frame), `https://api.stripe.com` (connect), `https://hooks.stripe.com`
  (frame, 3-D Secure); Checkout needs `https://checkout.stripe.com` (script, frame, connect) and
  `https://*.stripe.com` images. Added: `*.js.stripe.com` and `checkout.stripe.com` to script-src,
  `*.js.stripe.com` to frame-src, `checkout.stripe.com` to connect-src. A sandbox's hosted Checkout
  is a form post (form-action, already allowed) and a redirect. Google Maps (address autocomplete
  with our own key) and Link's own origins are not needed: we use neither on our pages.
- **Error pages:** the same layout, so the same nonce. A page rendered outside the web group (an
  unmatched route) gets no CSP header; its nonce attribute is harmless.
- **Emails:** the header doesn't apply to mail, and there is no web view of an email.

Caching (a reused nonce would let an attacker's script reuse it): HTML responses carry
`Cache-Control: no-cache, private` (Laravel's default). On the live site, three fetches of the home
page in a row on 2026-12-21 each answered `X-Cache: Miss from cloudfront` with no `Age` header, so
CloudFront does not cache pages. Finn confirmed in the console on 2026-12-23: the default behavior's
cache policy is CachingDisabled (origin request policy AllViewerExceptHostHeader). A test keeps
`private` on every swept page.

Switch: `CSP_ENFORCE` (Beanstalk only). Unset or anything but exactly `false` = enforced. `false` =
the whole policy goes back to report-only at once, with no redeploy (a configuration change).
