# Accessibility: what a screen-reader user hears

Written 2026-11-11. This page lists only checks that actually ran, who ran
them and when. Where something was not tested, it says so.

The first part is about the key pages as a screen-reader user meets them.
The second part ("Earlier checks") is the record of the 2026-10-19 to
2026-11-02 passes, kept as it was (those were HTML, axe and keyboard
checks, with no screen reader).

## What was tested

### Explore, shop pages, Pay and Wallet, automated (2027-01-01, local)

- **What ran.** `explore.spec.mjs` in Chromium: all four pages at 320px in light and dark (nothing wider than the screen, 44px to
  press); finding a shop and changing the way to pay with the keyboard alone; the number of places found is announced once typing
  stops; and the whole list, a shop's page and its forms without JavaScript. `AccessibilityAudit` checks the markup of each page.
- **Not tested** with a screen reader or on a real phone.
- Explore after its new layout (2027-01-02): at 390 × 844 the search, the kinds and the first shop show above the tab bar with a payment waiting and one decided, signed in and in the sandbox; nothing sideways at 320 px; the Map button is a native `summary`; a refused payment is said in words, in the same style as an approved one.

### Payroll & Tax, automated (2026-12-31, local)

- **What ran.** `npm run test:e2e` in Chromium: Payroll & Tax, the year-end summary, the tax sheet and the employee's wallet at 320px
  in light and dark (nothing wider than the screen). The two cost cards stack when they are too narrow for their labels. The tax
  sheet prints on one page. `AccessibilityAudit` checks the markup of the employer's pages.
- **Not tested** with a screen reader, on a real phone or on a real printer.

### Building and resident pages, automated (2026-12-30, local)

- **What ran.** `npm run test:e2e` in Chromium: the building's report at 320px in light and dark (nothing wider than the screen),
  and every month and quarter printed on two pages or fewer. `AccessibilityAudit` checks the markup of the building pages and the
  resident's wallet.
- **Not tested** with a screen reader, on a real phone or on a real printer.

### An HR admin's month, automated (2026-12-30, local)

- **What ran.** `npm run test:e2e` in Chromium: Repeat last month, Add People from a File, Billing, the receipt, People and Groups at
  320px in light and dark (nothing wider than the screen). Ticking a person, approving, checking a file and adding people were
  done from the keyboard. The receipt prints on one page. `AccessibilityAudit` checks the markup.
- **Not tested** with a screen reader, on a real phone or on a real printer.

### The three impact reports, automated (2026-12-29, local)

- **What ran.** `npm run test:e2e` in Chromium, for the employer, the BID and a shop: nothing wider than the screen at 320px in
  light and dark, and every month and quarter prints on two pages or fewer. In print every bar has an outline and its amount in
  figures, so it reads in black and white. `AccessibilityAudit` checks the markup.
- **Not tested** with a screen reader, on a real phone or on a real printer.

### The counter page and the pay code, automated (2026-12-29, local)

- **What ran.** `npm run test:e2e` in Chromium: both screens at 320px in light and dark, on every step (nothing wider than the
  screen, buttons and boxes at least 44px high, except the small copy icon); Escape turns the camera off; when scanning can't be
  used the cursor goes to the code box; news of a decision never moves the focus. `AccessibilityAudit` checks the markup.
- **Not tested** with a screen reader or on a real phone.

### Staff security screens, automated (2026-12-27, local)

- **What ran.** `npm run test:e2e` in Chromium: the two-step setup page, the
  timeout warning and the "You are logged out" cover at 320px (the warning at
  1280px too): nothing wider than the screen, buttons at least 44px high,
  Escape doesn't lift the cover, and nothing under it shows on screen or in
  print. `AccessibilityAudit` checks the markup of the pages.
- **Not tested** with a screen reader or on a real phone.

### VoiceOver, by Finn (2026-11-11)

- **Who and what.** Finn, by hand, with VoiceOver on macOS in Safari, on
  the live site (uselocalgoods.com), on 2026-11-11.
- **Which pages.** His notes don't list them page by page. He reported
  that everything worked well except the three problems below. This page
  does not claim more coverage than that.
- **Found:**
  1. "Request a demo" didn't say it opens an email.
  2. The balance was read as "available balance" without the amount.
  3. The map didn't read all of the merchants.

### axe-core, by Claude (2026-11-11, local, once)

- **Tool.** axe-core 4.14.0 in Google Chrome (Playwright, `playwright-core`),
  rules tagged WCAG 2.0, 2.1 and 2.2 A and AA. Run from a scratch folder:
  nothing was added to the repo, `package.json` or CI.
- **Setup.** `php -S` on a new SQLite file in a scratch folder, seeded
  with the demo data; Stripe and the Claude API switched off; throwaway
  passwords. The real `storage/database.sqlite` was not touched.
- **Pages.** `/`, `/security`, `/coming-next` and `/district` signed out;
  `/judge` and `/where-the-money-is` as the public judge; the employee
  wallet (`/employee`); the merchant dashboard (`/merchant`); BID admin
  Home (`/bid-admin/home`) and `/where-the-money-is` as the BID admin.
- **Widths.** 1280px and 390px, 20 page visits in all.
- **Result.** 0 violations on all 20, run after the fixes below. A run
  before the fixes was not made, so there is no before-and-after count.
  axe marked color contrast "needs review" (it could not decide) on all
  20 visits. It found no failures, and the color pairs are separately
  checked at 4.5:1 or more by `ColorContrastTest`.
- **What axe cannot tell you.** It checks that names and labels exist,
  not whether they make sense when spoken. That is why the three
  problems above were found by listening, not by axe.

## What a screen-reader user hears

The names below come from the browser's accessibility tree (Playwright
ARIA snapshot in Chrome on the scratch server). After the fixes were
deployed, Finn re-tested all three with VoiceOver on the live site (see
"Re-verified in VoiceOver").

| Where | Before | Now |
|---|---|---|
| Landing page, three "Request a demo" links | Link "Request a demo" | Link "Request a demo (opens your email)"; the third one near the team heading "Request a demo for your team (opens your email)". The visible words are unchanged and still start the name (WCAG label in name). |
| Employee wallet, balance | Heading "Available balance", then the amount as separate text | Heading "Available balance: $270.00" (demo data). The amount is also still read as its own text, so reading straight through says it twice. |
| `/district` map | A group, with each pin named only by an SVG `<title>`, which Safari/VoiceOver does not reliably read | Group "Map of the Golden Triangle BID boundary with 8 merchant pins. The same information is listed in text on this page.", then 8 links, each named "Merchant, address" (for example "Farragut Grind, 1600 block of K St NW"). Boundary and street shapes are hidden. Pins that aren't links (the checked address) are images with the same kind of name. |

Everything else on the key pages is as the earlier checks left it:
landmarks, one `<h1>`, labelled fields and named buttons are enforced by
`AccessibilityTest` on every page without a parameter.

## Found and fixed (2026-11-11)

- **Demo link purpose.** `aria-label` on the three links in
  `welcome.blade.php`. Test: `DemoRequestLinkTest`.
- **Balance amount.** `aria-label="Available balance: $X"` on the
  heading in `employee/wallet.blade.php`. Test: `EmployeeWalletTest`.
- **Map merchants.** `aria-label` on every pin and `aria-hidden` on the
  drawn boundary and streets in `components/district-map.blade.php`.
  Test: `DistrictMapPageTest` (every merchant has a named pin that matches
  the text list).
- No visible wording changed. The cause of "doesn't read the entirety of
  the merchants" is my reading of the markup (pins named only by `<title>`);
  it was not reproduced in VoiceOver before the fix.

### Re-verified in VoiceOver

After the fixes were deployed, Finn re-tested with VoiceOver on the live
site (uselocalgoods.com) and reported on 2026-11-11 that all three now read
correctly: the "Request a demo" links say they open an email, the balance
reads with its amount, and the map reads the merchants. This is Finn's own
report; the pages beyond those three items were not re-listened to, and the
re-test was one person, one screen reader (macOS, Safari).

## Still untested

- **Real phones.** No iPhone or Android device. Phone widths are 390px
  emulation in Chrome (axe) and earlier emulation and Playwright WebKit.
- **iOS VoiceOver, and Android TalkBack.**
- **Other screen readers:** NVDA, JAWS, and VoiceOver in browsers other
  than Safari.
- **Zoom and reflow.** 320px width was checked in the earlier pass (it
  stands in for 400% zoom); real browser zoom and larger-text settings
  were not.
- **Forced colors (Windows High Contrast).**
- **The other pages** (admin, employer, Stripe screens and so on) were
  never listened to; they have axe and HTML checks only, from the earlier
  passes. The 2026-11-11 axe run did not cover them.
- **The 2026-11-02 work** (account menu, pay-code dialog, wallet tabs,
  admin menu groups) has axe and test checks but no spoken check.

## Earlier checks (2026-10-19 to 2026-11-02)

The sections that follow are the earlier record, unchanged in content.
Their "Not tested" and "Known limits" lists are still the long list; where
this page's "Still untested" is shorter, the older list wins.

### How it was checked

There are two kinds of check: automated tests that run in CI on every
push, and a one-off browser audit run locally for this pass.

#### Automated tests (in the repo, run in CI)

| Test | What it checks |
|---|---|
| [`AccessibilityTest`](../tests/Feature/AccessibilityTest.php) | Opens every page whose address has no parameter, signed out and as each of the six roles, plus a judge viewing as each role, the reset-password page, the old invite link, an adjudication case and `/styleguide`. Each page goes through [`AccessibilityAudit`](../tests/Support/AccessibilityAudit.php): `<html lang>`, a `<title>`, exactly one `<main>` and one `<h1>`; every `<img>` has `alt`; every input, select and textarea has a label; every button, link and `<summary>` has a name; every `aria-describedby`/`aria-labelledby` points at an id that exists; no duplicate ids; no positive `tabindex`; every `<svg>` is either hidden or a named image; every table has a caption; radio groups sit in a `<fieldset>` with a `<legend>`; a field with a hint or error points at it; an invalid field points at its message; a box that scrolls sideways can be focused and has a name. |
| Same file, forms with errors | Sends ten forms with bad input (log in, buy credits, give credits to one person and to several, program setup, redeem, deny without a reason, feedback, change password, invite a reviewer), checks a field is marked invalid, and runs the same audit on the page that comes back. |
| Same file, other rules | `prefers-reduced-motion` turns off animations and transitions in `app.css`, and every animation in a view is `motion-safe:`; every form that posts has a "working…" label (`data-busy`); both charts keep their summary sentence and their table. |
| [`PasswordToggleTest`](../tests/Feature/PasswordToggleTest.php), plus a rule in `AccessibilityAudit` | Every password input (login, confirm password, reset password, change password) has one Show/Hide button that controls it, is a real `type="button"`, has no `aria-label` or `aria-pressed`, is named by its visible text ("Show password"), and has a polite status line; the input keeps its `name` and `autocomplete`; no view writes a bare password input; the button is hidden by CSS until `.js` is set. |
| [`ToastTest`](../tests/Feature/ToastTest.php), [`ActionConfirmationsTest`](../tests/Feature/ActionConfirmationsTest.php) | The confirmation toast (`x-flash`): status and notice are `role="status"` (polite), errors `role="alert"`; each has a "Dismiss message" button; only status and notice may fade; the error comes first so it gets focus; it appears once, before `<main>`. Every action (give credits, buy and pay, Checkout return, redeem approved or held, approve and deny, merchant decision, feedback, adjudication, Stripe onboarding) shows its toast with the amount and the employee's initials, never a full name. |
| [`EmptyStatesTest`](../tests/Feature/EmptyStatesTest.php) | With only the BID in the database (no employer, merchants or redemptions), every page as every role either opens or refuses politely (never a server error), and every page that opens passes the audit above. |
| [`ErrorPagesTest`](../tests/Feature/ErrorPagesTest.php) | 403, 404, 419, 429, 500 and 503 each get a plain-English page that passes the audit; our own reasons ("Your account is read-only.") are shown, framework messages are not. |
| [`ColorContrastTest`](../tests/Unit/ColorContrastTest.php) (already there) | Every text and background color pair the design allows is at least 4.5:1 (WCAG AA). |

No accessibility test is skipped or marked as a known failure.

#### Browser audit (run once, locally, not in CI)

- **Setup.** The app ran on `php -S` against a new SQLite file in a
  scratch folder, seeded with the demo data (the real
  `storage/database.sqlite` was not touched). Stripe and the Claude API
  were switched off, so payments were simulated and every new redemption
  was held for review (the AI check fails closed without a key).
- **Tool.** Google Chrome 155 (headless), driven by puppeteer-core 24.43,
  with axe-core 4.14 running the WCAG 2.0, 2.1 and 2.2 A and AA rules plus
  axe's best-practice rules. Every `<details>` was opened first so
  collapsed content was checked too.
- **Pages.** 33 pages (34 visits: `/account` as two roles): the landing page, `/eval`, `/eval/merchants`,
  log in, forgot password, the magic-link page, the old invite link, a
  404, and every signed-in page for the employee, employer admin,
  merchant, BID admin, platform admin and judge (including the judge
  viewing as each role), plus `/user/confirm-password` and
  `/styleguide`.
- **Widths.** 375px (iPhone) and 1280px (laptop), then 320px, the width
  WCAG's reflow rule uses (1280px at 400% zoom). Each page was checked
  for horizontal overflow, and full-page screenshots at 375px were looked
  at for cramped or cut-off content.
- **Keyboard.** A script walked eight flows with keys only (Tab,
  Shift+Tab, Enter, Space, arrow keys, typing; on a Mac, a dropdown is
  chosen by typing the start of an option). At every stop it recorded
  whether a focus outline was visible, whether something else covered the
  focused element, and whether it was on screen. It ran at 1280px and at
  375px.
  1. Log in (a wrong password, then the right one)
  2. Skip link (Enter on "Skip to content", then Tab)
  3. Buy credits (a bad amount, then a good one); then it was the two-step
     request and Pay now, since replaced by one step (see "Buying credits")
  4. Give credits to one person
  5. Redeem credits
  6. Fraud review: Deny with no reason (stopped by the browser), Approve
     with a reason, Deny with no denial reason picked (stopped by the
     server), then Deny properly
  7. Feedback widget: open, fill in, Escape, reopen, send
  8. Magic-link landing (with and without the part after `#`), and an
     adjudication vote (Start, then Save and next on several cases)
- **Reduced motion.** Chrome's `prefers-reduced-motion: reduce` was turned
  on, and the Feedback button's fade went from 0.15s to effectively none.
- **"Working…" state.** The redeem request was slowed down on purpose: the
  button read "Checking with Redemption Fraud Detection…", was marked
  `aria-disabled`, the status was announced in a live region, a second
  Enter was ignored, and exactly one redemption was saved.

### What was found and fixed

| Found | Fix | Commit |
|---|---|---|
| `/admin/reviewers` was 714px wide on a 375px phone: a screen-reader-only label inside the scrolling table escaped its box | Wide tables now scroll inside a `.scroll-region` (`position: relative`) | 120c9ca |
| Tables that scroll sideways could not be reached by keyboard (axe `scrollable-region-focusable`, 6 pages, plus the false positive under Known limits) | Each one is a named, focusable region (`role="region"`, `tabindex="0"`, `aria-label`) | 120c9ca |
| Button names that didn't start with their visible text (axe `label-content-name-mismatch`): "Needs research" on the merchant queue, "New link" on reviewers | Names now begin with the visible words | 120c9ca |
| At 375px, keyboard focus landed on fields hidden behind the bottom tab bar or Feedback button (14 tab stops, some repeated, in 5 of the 8 flows) | `scroll-padding` keeps focus clear of the top bar and, on phones, the tab bar | 120c9ca |
| No reduced-motion handling beyond the wallet's pulsing dots | `prefers-reduced-motion: reduce` turns off all animations and transitions | 120c9ca |
| After a form error, focus went back to the top of the page | Focus starts on the first field with an error | 5c5394e |
| After an action, the result ("Paid", "Approved", "Denied") wasn't announced: messages were rendered six different ways, some not in a live region, and a live region doesn't speak on a new page anyway | One `x-flash` component; focus moves to the message (or to the redemption confirmation), so screen readers read it and Tab continues from there | 5c5394e |
| Errors not tied to their fields: give credits, deny reason, feedback, change password, adjudication answers, reviewer type | `aria-invalid` plus `aria-describedby` on each field or radio group | 5c5394e |
| No loading state on slow submits (redeem and "Run a collusion example" wait for the AI); a double press could send twice | Every form that posts shows what it is doing and ignores a second press (what is sent is unchanged) | 5c5394e |
| Adjudication: each "Save and next" sent keyboard users back past 32 case-number links | Focus moves to the new case's heading: 3 Tab presses per vote instead of about 40 | 5c5394e |
| Error pages were the framework's bare defaults | Plain-English 403, 404, 419, 429, 500 and 503 pages with a way back; the 500 page says to check before retrying a payment | b65c76c |
| `/user/confirm-password` was a server error for any signed-in user (a login-library page that had no design) | A simple page in the login style | 2d4866a |
| `/admin/reviewers` crashed in a browser that had opened a judge link before logging in as platform admin (two things shared one session key) | Separate key; regression test | 5159052 |
| BID admin "Recent redemptions" showed nothing at all when empty | "No redemptions yet." with what will appear | 2d4866a |
| The BID impact chart had no text summary (the employer chart did) | One-line summary (this week, and the peak week) next to the table | 65bea6e |
| `/bid-admin/participation` called measured spending "Dollars recirculated"; ADR 0017 keeps "recirculation" for the outside estimate | "Spent at independent merchants" | 65bea6e |
| Wallet: merchant names cut off ("Connecticut Noo…") next to a Denied badge at 375px | Names wrap | f8c0ff3 |
| Impact: the employer table squeezed to one word per line at 375px | Readable column widths; the table scrolls sideways | f8c0ff3 |
| Deny-reason radio buttons were the browser's tiny default | Same size as every other radio | f8c0ff3 |
| The 404 page showed the framework's message ("The route … could not be found") | Extra detail only for our own 403 reasons | f8c0ff3 |
| `/bid-admin/merchants` was 30px too wide at 320px (a long badge that couldn't wrap) | `x-badge :wrap="true"` | 8a80cae |
| Every new pattern needed a home | `/styleguide` has a States section: result messages, busy button, empty state, errors | f8c0ff3 |

The `/admin` accounts table also got its missing caption (1fb4507).

### Results after the fixes

- **axe:** no violations on any of the 33 pages at 320px, 375px or
  1280px, except one false positive (see Known limits). This was the
  last run, on the final code.
- **Overflow:** no page is wider than the screen at 320px or 375px.
- **Keyboard:** all eight flows completed with keys only at 1280px and
  375px, with a visible focus outline at every stop and nothing covering
  the focused element.
- **Tests:** all pass (`php artisan test`).

### Pages checked

Signed out: `/`, `/eval`, `/eval/merchants`, `/login`,
`/forgot-password`, `/reset-password/{token}` (tests only),
`/judge-access`, `/invite/{token}`, error pages.

Employee: `/employee`, `/account`. Employer admin: `/employer`,
`/account`. Merchant: `/merchant`, `/merchant/stripe/refresh`,
`/merchant/stripe/return`. BID admin: `/bid-admin`, `/bid-admin/eval`,
`/bid-admin/participation`, `/bid-admin/impact`, `/bid-admin/merchants`.
Platform admin: `/admin`, `/admin/reviewers`, `/admin/reconciliation`,
`/admin/feedback`, `/admin/changelog`, `/admin/adjudication`,
`/user/confirm-password`, `/styleguide`. Judge: `/judge`, `/adjudicate`
(start, cases, submit), view as employee, employer admin, merchant and BID
admin. Every signed-in page: the Feedback button and its dialog.

### Confirmation toasts

After every action, one toast at the top of the screen says what happened
(see `/styleguide` → States). Checked in headless Chrome (a script, on a
scratch SQLite database, simulated payments, no AI key) at 1280px and
375px, with and without emulated `prefers-reduced-motion: reduce`:

- It sits 12px from the top, centered, 16px from each edge at 375px, and
  the page doesn't scroll sideways, even when the redirect jumps to an
  `#anchor` far down the page.
- It takes focus after the page loads. This needed a fix: Chrome clears
  focus when it jumps to an `#anchor` after load, so on those redirects
  focus now moves once the jump is done.
- Escape and × remove it, and focus moves to the page's own answer (the
  redemption card on the wallet) or the `#anchor` section, never `<body>`.
- Without reduced motion, a status toast was gone 9 seconds later and focus
  had moved to the `#anchor` section. With reduced motion it was still
  there after 9.5 seconds.
- A form sent with a bad amount still put focus on that field, not the toast.

Not checked: hovering to pause the fade, and how a screen reader actually
reads it (see Not tested).

### Buying credits

One-step Buy credits with Stripe's embedded Checkout (ADR 0021). Checked in
headless Chrome (a script, on a scratch SQLite database, Stripe test keys,
`stripe listen` forwarding the webhook) on 2026-10-21:

- **Paying state:** Stripe's form mounted inside the Buy credits card, and
  the "didn't start" panel stayed hidden. At 375px the page didn't scroll
  sideways (page width 375) and the form fit the card.
- **Paying with the test card** returned to the page; the webhook had
  already arrived, so the green toast showed straight away. "Confirming with
  Stripe…" was **not seen in the browser** (the webhook was faster); its
  markup is checked by the tests.
- **Cancel payment:** the amber toast took focus, and the form came back
  with the amount filled in and its button reading "Try again".
- With `PLATFORM_FEE_PERCENT=2.5`, the "Credits … + platform fee … = total
  …" line updated as the amount was typed and showed again above Stripe's
  form.
- The paying, confirming and cancelled states pass `AccessibilityAudit` in
  `BuyCreditsFlowTest`. The status panel is `role="status"`, takes focus
  after the return like a toast, and its spinner only turns with
  `motion-safe:`.

Not checked: moving through Stripe's own form with the keyboard or a
screen reader (it is Stripe's, inside their frames), and the 2-minute
"still waiting" text.

### Loading states

Every page is rendered on the server, so nothing loads in pieces after the
page appears, except Stripe's card form while buying credits ("Loading
Stripe's payment form…" until it appears). The only waits are after pressing a button that posts a
form, and each of those now has a "working…" state (see above). There is
no separate loading screen.

### Redeeming from a menu

The two-step redeem (choose a merchant, then pick from its menu) and
Priya's `/merchant/menu`. Checked in headless Chrome (a script, on a
scratch SQLite database, simulated payments, no AI key) at 375px:

- No sideways scroll on the wallet (both steps and the confirmation),
  `/merchant`, `/merchant/menu` and `/bid-admin`.
- Tab from "Change merchant" went − , quantity, + for each product in
  menu order. Enter on "One more Latte" twice set it to 2, and the total
  read $15.75 with one croissant. The total is an `aria-live="polite"`
  region.
- The confirmation card, the toast, the merchant dashboard and Fraud
  review all listed "2× Latte, 1× Croissant".

Each quantity field has its own label ("Latte") and the − / + buttons say
which product ("One more Latte"). They are hidden without JavaScript,
where the quantity fields still work and the server adds up the total.
The static checks (`AccessibilityTest`) cover the menu step, the
suspicious example, and both forms' error states. Not checked: 320px, axe,
and how a screen reader reads the running total (see Not tested).

### Mission rewrite (2026-10-23)

The new landing page (hero, "The commute-desk-commute loop", "Why it
matters" and the labelled 3x box) and the 3x line in the estimate box on
`/bid-admin/impact`. Checked in headless Chrome (puppeteer-core 24.43,
axe-core 4.14, WCAG 2.0/2.1/2.2 A and AA plus best practice, every
`<details>` opened) on a scratch SQLite database with simulated payments
and no AI key, at 320px, 375px and 1280px:

- axe: no violations on `/` signed out or on `/bid-admin/impact` as the
  BID admin, at any of the three widths.
- No sideways scroll on either page at any width.
- Heading order: one `h1` per page and no skipped levels (landing: h1, then
  h2 for each section and h3 for each card; impact: h1 then h2s).
- New text uses only token pairs already checked by `ColorContrastTest`
  (ink, muted and forest on forest-tint and cream-deep; amber-ink on cream).
- The 375px full-page screenshot of the landing page was looked at: the
  cards stack in order (district, employers, merchants, employees, BID)
  with the dashed estimate box after them.

Not checked this time: keyboard-only walk-through (no new controls were
added) and `/judge` in the browser (judges sign in by magic link; the page
is covered by `AccessibilityTest`).

### Transit lines brand (2026-10-23)

The new brand (ADR 0025): light and dark tokens, the theme toggle, button
states and the new menus. Checked in headless Chrome 155 over the DevTools
protocol (a script, axe-core 4.10.2 with WCAG 2.0/2.1 A and AA plus best
practice) on a scratch SQLite database with simulated payments and no AI
key, with dark mode set through the system setting:

- **No sideways scroll and no axe violations** at 375px and 1280px, light
  and dark, on `/`, `/employee`, `/merchant`, `/bid-admin`,
  `/bid-admin/impact` and `/judge` (24 page checks), and on every other
  role page at one width and theme each. The one note left then was axe's
  best-practice `landmark-complementary-is-top-level` on the landing page's
  labelled 3x box, an `<aside>` inside a section; it became a labelled
  `<section>` in the phone-first pass (see there).
- **Contrast:** every approved pair passes in both modes
  (`ColorContrastTest`, 84 checks).
- **Menus by keyboard** (script pressing keys): on the BID admin's phone
  tab bar, ArrowDown opened More on its first item, arrows moved and
  wrapped, Escape closed it and put focus back on More, Enter opened it,
  Tab out closed it. On the platform admin's Account menu: Enter opened it,
  Escape closed it, ArrowUp opened it on "Log out". Clicking elsewhere and
  opening another menu closed it. axe found nothing with menus open.
- **No double submit:** three clicks on "Save program" sent one request.
  30ms after the click the button showed the spinner and "Saving…", with
  `aria-busy` and `disabled`.
- **Theme toggle:** pressing it gave dark with `aria-pressed="true"`, and a
  reload kept it.
- **Digits:** the 375px light and dark screenshots of the wallet were
  looked at; Overpass digits in Atkinson text read as one font, with plain
  zeros and aligned amounts.

Not checked this time: the menus in Safari (it does not focus clicked
links; app.js has a guard for that, untested), 320px, and the adjudication
voting page in the browser (covered by `AccessibilityTest`).

### Pay in person (2026-10-23)

The wallet's two tabs, the code screen and the merchant's Take a payment
card ([ADR 0026](adr/0026-pay-in-person-with-pay-codes.md)). Checked in
headless Chrome (a script driving it over the DevTools protocol, on a
scratch SQLite database, simulated payments, no AI key, so the payment was
held) at 375px:

- No sideways scroll on the wallet (both tabs, the menu step and the code
  screen), the merchant dashboard, the review card and the held result.
- The code "MPY 4ZF" fit inside its card at 375px, and the countdown went
  from 9:58 to 9:56 two seconds later.
- Keyboard, by key events in the script: with focus on "Order to go",
  ArrowRight moved focus to "Pay in person", set `aria-selected="true"`,
  showed its panel, hid the other and changed the address to
  `?tab=in-person`; Home went back. End was pressed but not checked.
- "One more Latte" pressed twice made the in-person total $11.50; the
  review card read "Amount $11.50 Items 2× Latte Customer J.R.".
- Screenshots of the code screen in light and dark, and of the merchant's
  held result, were looked at.

Static checks (`AccessibilityTest`): the in-person menu step, the code
screen, the judges' sample screen, the cashier's review card, the error
states of both new forms, and (in `HeldPaymentCancelTest`) the held
screens with Cancel this payment. Tests check that the code is given to
screen readers one character at a time, that the countdown is hidden from
them with a fixed "Expires at" time instead, and that the script speaks
only twice (one minute left, expired). Not checked: how a screen reader
actually reads the tabs, the code or the announcements, 320px, and axe on
these screens.

### Phone-first pass (2026-10-24)

Every page made to work on a phone first, desktop unchanged.

**How it was checked.** A Playwright script (installed in a scratch
folder, not in `package.json`) drove headless Chrome against `php -S` on
a scratch SQLite database with the demo data, simulated payments and no
AI key. Every page with no parameter in its address was opened signed out
and as each of the six roles, at 320px, 375px and 414px wide, and
screenshotted in light and dark. Extra states: the wallet's menu step and
a live pay code, the cashier's Take a payment card before and after
looking up that code, reviewers (three fictional ones added to the
scratch database) and reconciliation. Playwright's WebKit (the engine
inside Safari) ran the public pages, the wallet, the merchant dashboard,
the judge pages, both eval pages and the same states at 375px.

For each page the script measured:

- sideways scroll (page wider than the screen);
- tables wider than their box;
- words split across two lines (a run of five or more letters or digits,
  not at a hyphen or slash, whose letters sit on two lines);
- controls under 44 × 44px (links inside a sentence don't count, as in
  WCAG 2.5.8; a checkbox or radio is measured with its label);
- the last content ending less than 34px above the tab bar (a simulated
  iPhone home indicator; content scrolled inside its own box doesn't
  count);
- fields under 16px (iOS zooms in on them);
- things shown only on hover.

**Results** (counts of page, role and width combinations; distinct words
or controls for "split" and "under 44px"):

| | Chrome before | Chrome after | WebKit before | WebKit after |
|---|---|---|---|---|
| Sideways scroll | 21 | 0 | 0 | 0 |
| Tables cut off | 70 | 0 | 35 | 0 |
| Words split mid-word | 10 | 0 | 1 | 0 |
| Controls under 44px | 484 | 0 | 73 | 0 |
| Content behind the tab bar | 0 | 0 | 0 | 0 |
| Hover-only | 5 | 0 | 0 | 0 |
| Fields under 16px | 0 | 0 | 0 | 0 |

The sideways scroll was the public header at 320px; most small controls
were the 32px "sm" buttons (about 240 on the merchant candidate queue)
and the employer's employee checkboxes. Nothing was hidden behind the tab
bar before either, but the padding didn't allow for the home indicator; it
does now (`env(safe-area-inset-bottom)`). WebKit drew dropdowns at 28px
whatever their padding, so on phones they are now drawn by us.

**Desktop.** Every page as every role at 1280px was screenshotted on the
commit before this pass and after it, and compared pixel by pixel. Public
pages match exactly. On signed-in pages the only differences are
sub-pixel letter spacing in emails (around the `<wbr>` breaks) and, in
full-page screenshots only, the Feedback button fading as the window is
resized; a normal 1280 × 900 screenshot of `/employer` matched exactly.

**Tests added:** `ResponsiveTablesTest` (every table on every page, as
every role, uses the card pattern with a label on each cell),
`PhoneLayoutTest` (no `break-all`; emails break only between their parts;
safe-area padding; 44px rules; 16px fields and the right keyboard for
money, email, quantity and pay code fields; nothing hover-only; titles
scale) and `PhoneHonestyTest` (demo-data, not-affiliated, 3x evidence,
money-mode, read-only and Stripe test-mode lines are never hidden on
phones). `AccessibilityTest` still passes on every page.

**Screen readers and the card tables.** Below 640px a table's rows are
drawn as cards, but it stays a real `<table>` with its header row (visually
hidden), and `app.js` adds table roles because Safari otherwise stops
treating it as a table. Not checked: how VoiceOver actually reads the
cards (whether it reads the column name twice, from the header and the
on-screen label).

**axe re-run (axe-core 4.10.2, WCAG 2.0/2.1/2.2 A and AA plus best
practice)** on `/`, `/eval`, `/eval/merchants`, the wallet's two tabs,
`/merchant`, admin Accounts (`/admin`), `/bid-admin/impact` and `/judge`,
at 375px and 1280px, light and dark (36 page checks), same scratch setup.
First run: two violations. `landmark-complementary-is-top-level` on the
landing page's 3x box (an `<aside>` inside `<main>`), now a labelled
`<section>`, as is the same box on BID impact; and `target-size` (WCAG
2.5.8) on the wallet's "Redeem here" links at 1280px (20px tall), now at
least 24px on desktop and 44px on phones. Second run: no violations. axe
still lists some text as "needs review" for contrast (up to 10 items, on
the merchant dashboard), where the Feedback button, the tab bar or a
decorative element overlaps it; every text colour comes from a pair
`ColorContrastTest` checks.

### Demo activity page (2026-10-29)

**How it was checked.** Only the static checks ran. `AccessibilityTest`,
`ResponsiveTablesTest`, `EmployeeNamePrivacyTest`, `JudgeReadOnlyTest` and
`PhoneHonestyTest` sweep `/bid-admin/demo-activity` as every role, and
`DemoActivityPageTest` runs `AccessibilityAudit` on the page with a day of
activity in it. No browser, axe or screen-reader pass was done for this page
or the new "Demo activity" marker and "Waiting for a person" box.

- Both tables use `<x-rtable>` with `data-label` on every cell, so they
  stack into cards on phones.
- The marker has visible text ("Demo activity") and screen-reader text
  saying it was generated, not made by a person; it does not rely on colour.
- The waiting box is a labelled section. Overdue items are said in words,
  not only by the border colour.

### Where the money is (2026-10-30)

**How it was checked.** Only the static checks ran. `AccessibilityTest`,
`EmptyStatesTest`, `ResponsiveTablesTest`, `EmployeeNamePrivacyTest`,
`PublicClaimsTest`, `JudgeReadOnlyTest` and `PhoneHonestyTest` sweep
`/where-the-money-is` as every role, and `WhereTheMoneyIsPageTest` checks
its pass, fail and not-run states. No browser, axe or screen-reader pass
was done for this page.

- Both tables use `<x-rtable>` with a screen-reader caption and
  `data-label` on every cell, so they stack into cards on phones (the
  sweep first failed on the missing captions; they were added).
- Pass and fail are said in words ("Pass", "Fail") as well as by colour,
  and a failed check is a `role="alert"` section listing each window.
- "Run the check now" is the shared button with `data-busy`; its result is
  a toast (`<x-flash>`).

### Two accounts and sweeps (2026-11-01)

**How it was checked.** Only the static checks ran. `AccessibilityTest`,
`EmptyStatesTest`, `ResponsiveTablesTest`, `EmployeeNamePrivacyTest`,
`PublicClaimsTest`, `JudgeReadOnlyTest` and `PhoneHonestyTest` sweep
`/where-the-money-is`, `/admin/reconciliation`, `/employer` and `/merchant`
as every role. Those sweeps see the seeded demo, where there is nothing
to sweep and no history, so `WhereTheMoneyIsAccountsTest` also runs the
same audit (`AccessibilityAudit`) on the states they never see: the sweep
form, its review step, the sweep history (as staff and as a judge) and
reconciliation with a sweep. `OperatingSweepTest` and
`CustomerFundsNoticeTest` check the other states. No browser, axe or
screen-reader pass was done for these sections.

- The sweep history is an `<x-rtable>` with a screen-reader caption and
  `data-label` on every cell.
- The sweep form uses `<x-field>` (hint and error tied to each field) and
  `data-busy`; Confirm needs a labelled tick box; its result is a toast.
- How a sweep was sent is said in words ("Stripe test-mode transfer",
  "Refused by Stripe, nothing moved"), not only by colour.

### Admin menu groups (2026-11-04)

Checks that ran: `AccessibilityTest` (one h1, ids, aria-controls targets) over
every admin page; `DropdownMenuTest` (each group heading is a real button with
aria-expanded and aria-controls, the group holding the current page starts
open); `AdminMenuCoverageTest`. Not run: a browser or screen reader on the
collapsing groups or the phone Menu sheet.

### Theme choice and phone menu sheets (2026-12-10)

Checked in Chromium by `tests/e2e/theme.spec.mjs` and `tests/e2e/mobile-menu.spec.mjs`
(local only), plus the node script test for the theme logic:

- Theme control: a button named "Theme: <choice>" with `aria-expanded`/`aria-controls`,
  opening a native radio group (`fieldset` with a hidden "Theme" legend). Arrow keys pick,
  Enter closes, Escape closes and returns focus, a click outside closes. A polite status
  line says "Theme: Dark" once per change. 44px targets, panel inside the screen at 320px,
  both themes. "Match my device" switches live when the emulated device setting changes.
- Phone menus: `role="dialog" aria-modal="true"` with a visible title and Close button;
  focus goes to the first link; 40 Tab and 40 Shift+Tab presses never leave the sheet;
  everything else is `inert` (not `aria-hidden`) except live regions, which still announce
  (a test makes a toast while a sheet is open); the page doesn't scroll and returns to the
  same place; closing by Escape, Close, backdrop, a link or growing to 1280px leaves nothing
  inert, dimmed or locked; no slide animation under reduced motion.
- Not tested: VoiceOver, Safari/iOS, and the "More" sheet in a browser (only judges get it).

### FAQ and Back to top (2026-12-10)

Checked by `FaqPageTest`, `BackToTopTest`, the page sweeps and `tests/e2e/back-to-top.spec.mjs`
(local only, 390px wide):

- FAQ: one `h1`, five `h2` group headings, each question a native `<details>` whose `<summary>`
  is the whole question. Enter and Space open and close it with no JavaScript; print opens them all
  through the existing print handler.
- Back to top: a real link named "Back to top", 44px, hidden until the page has been scrolled about
  1.5 screens. Enter on it scrolls to the top and puts focus on `<main>` (the skip link's target).
  It never overlaps the tab bar, the Feedback button or a toast at 390px, is not printed, and is
  hidden (and inert) while a phone menu sheet is open. Smooth scrolling only when motion is allowed.
- Not tested: VoiceOver on either, Safari/iOS, a real phone.

### Not tested

- **Not tested with a screen reader (when these earlier checks ran).** No
  VoiceOver, NVDA or JAWS session was run then; Finn's VoiceOver session
  on 2026-11-11 is recorded at the top of this page. Names, labels and announcements were checked from the HTML and
  with axe, which is not the same as listening to the pages.
- **Not tested on a real phone.** Phone widths were Chrome's emulation of
  a touch screen at 320px, 375px and 414px, and Playwright's WebKit (the
  engine inside Safari) at 375px, not an iPhone or Android device. The
  home indicator and notch were not seen: `env(safe-area-inset-*)` is 0
  in both, so the safe-area padding was checked in the HTML and with a
  simulated 34px indicator, not on a device.
- **Not tested by a person with a keyboard.** The keyboard walkthrough was
  a script pressing keys in headless Chrome.
- **Not tested with browser zoom or larger text settings**, other than the
  320px width check that WCAG's reflow rule treats as equal to 400% zoom.
- **Not tested in Windows High Contrast (forced colors) mode, or in
  real Safari, Firefox or Edge.** WebKit was run headless through
  Playwright for the phone-first pass only.
- **Stripe mode was only partly audited.** The 9B browser audit ran in
  simulated mode. Buying credits in Stripe test mode was checked later (see
  "Buying credits"), but the onboarding buttons and the reconciliation page
  with real Stripe data were not. Stripe's own Checkout form and Express
  onboarding pages are Stripe's and were not checked.
- **The pulsing dots on an approved redemption** were not seen in the
  browser (without the AI key every new redemption is held). They use
  `motion-safe:`, and a test checks that every animation in the views
  does.

### Known limits

- **axe false positive on the read-only employee list.** When a judge views
  the employer page, the "Choose people" list sits in a disabled form, so
  its checkboxes can't take focus. The list itself has `tabindex="0"` so it
  can still be scrolled by keyboard, and the script confirmed Tab reaches
  it. axe still reports `scrollable-region-focusable` because it treats
  everything inside a disabled `<fieldset>` as unfocusable.
- **axe could not decide on some contrast.** On most pages axe marked a few
  text elements (up to 31 on the busiest page, the employer dashboard) as "needs review", because
  the Feedback button, the tab bar or a decorative element overlaps them in
  the screenshot, or the element holds only a symbol such as an arrow. It
  found no contrast failures. All text colors come from token pairs that
  `ColorContrastTest` checks at 4.5:1 or more.
- **Chart bars are for mouse and touch.** The bars are hidden from screen
  readers and show their week's numbers on hover or tap, not on keyboard
  focus. Everyone gets a one-line summary under each chart and every
  number in "Show as a table".
- **The "working…" state needs JavaScript.** Without it, forms still work
  but the button doesn't change while the next page loads, and the menus
  show their lists open in the page.
- **The Feedback button steps aside** (fades out) while it would cover a
  field or while someone is typing. That is on purpose, but on a phone it
  can be out of sight while a form is in use.

### Sales tax at checkout (2026-10-24)

**How it was checked.** A Playwright script (in a scratch folder, not in
`package.json`) drove headless Chrome against `php -S` on a scratch SQLite
database with the demo data, simulated payments and no AI key (so every
new redemption was held, which the screens handle). At 320px, light and
dark: the wallet's menu with one Latte, then Latte, Croissant and a $3
Other amount; the cycle studio with one item in each tax category; a real
order to go and its confirmation card; a pay code; the cashier's review of
that code; the merchant dashboard's Tax collected card and redemption
list; the menu editor; the employer dashboard in dark mode. The CSV was
downloaded and read.

- The live summaries read "Subtotal $5.75 DC meals tax 10% $0.58 Total
  $6.33", "Subtotal $13.00 DC meals tax 10% on $10.00 $1.00 Total $14.00"
  and "Subtotal $44.00 DC meals tax 10% on $9.00 $0.90 DC sales tax 6% on
  $32.00 $1.92 Not taxed on $3.00 $0.00 Total $46.82", the same as the
  server's totals.
- axe-core 4.10 (WCAG 2.0, 2.1 and 2.2 A and AA, plus best practice): no
  violations on the wallet menu, the wallet after an order, the cashier's
  review, the merchant dashboard, the menu editor and the employer
  dashboard (dark).
- No sideways scroll on any of them, after one fix: a held order's
  "Waiting for review, not owed yet" badge didn't wrap and pushed the
  merchant's list 21px wider than a 320px screen. It now wraps.
- Tax lines are a `<dl>` (term and amount pairs) with tabular figures;
  the live summary is a polite live region, as the total was before.
- Screenshots of the summary (dark), the cashier's review and Tax
  collected were looked at.

Static checks (`AccessibilityTest`, `ResponsiveTablesTest`) sweep the
changed pages automatically. Not checked: a screen reader, a real phone,
WebKit, 375px and 414px.

### Refunds and corrections (2026-10-24)

**How it was checked.** puppeteer-core with axe-core 4.14 (in a scratch
folder, not in `package.json`) drove headless Chrome against `php -S` on a
scratch SQLite database with the demo data, simulated payments and no AI
key. It sent a real "Request a correction" as the employee and "Refund
unspent credits" as HR, then approved both from the Corrections queue as
the platform admin. At 320px, 375px and 1280px: the wallet (before and
after), the employer dashboard's refund card, the queue with open requests
(light and dark), the queue after the decisions, the queue as the BID
admin (read-only), the merchant dashboard (Tax collected with the seeded
refund) and the reconciliation page.

- axe-core (WCAG 2.0, 2.1 and 2.2 A and AA, plus best practice): no
  violations on any of them. Two reports did not hold up: on one first
  load at 320px, submit buttons measured mid colour-transition (gone on
  every reload), and at 1280px scrolled to Tax collected, axe measured the
  floating Feedback button's label against the page behind it; its real
  colours are dark text on orange (#0d1216 on #ff8a63).
- No sideways scroll on any page at any of the three widths; headings
  never skip a level.
- The request form is a `<details>` disclosure with a labelled reason
  select and note (hint "Don't include names or card details."); errors
  show only on the form that was sent. Judges see the same fields disabled
  with no form around them. Every decision form has `data-busy`, and the
  decided list is an `x-rtable` (cards on phones).
- The 375px screenshot of the queue was looked at.

Static checks (`AccessibilityTest`, `ResponsiveTablesTest`,
`EmployeeNamePrivacyTest`) sweep the new page and the changed ones
automatically. Not checked: a screen reader, a real phone, WebKit.

### Business model and impact projection (2026-10-28)

**How it was checked.** puppeteer-core 24.43.1 with axe-core 4.14.0 (in a
scratch folder, not in `package.json`) drove headless Chrome against `php -S`
on a scratch SQLite database with the demo data. Pages checked:
- `/projection` signed out (Golden Triangle base, and National high);
- the landing page;
- `/business-model` as the BID admin (DC-wide base, Golden Triangle low,
  National high);
- `/bid-admin/impact`;
- `/admin` and `/business-model` as the platform admin.

Each at 320px, 375px and 1280px, in light and dark mode (the admin pages at
375px and 1280px, light).

- **axe** (WCAG 2.0, 2.1 and 2.2 A and AA, plus best practice): no
  violations on any of them, with every `<details>` opened.
- **Layout:** no sideways scroll at any width, and headings never skip a
  level.
- **Charts:** the bars are hidden from screen readers. Every number is in a
  text table next to them (`x-rtable`, cards on phones), and each bar's
  value is also printed under it.
- **Keyboard:** the scenario and case pickers are plain links in two
  labelled `nav`s, with `aria-current` on the chosen one, and work without
  JavaScript.
  - Tab reached the first one after the skip link, header and menu (6 stops
    on `/projection` at 375px), with a visible 3px outline.
  - Enter on "DC-wide" opened `?scenario=b&case=base`.
- **Phones:** "Projection, not results" is visible at every width.
- **Screenshots looked at:** sections of the 375px screenshots of both
  pages, light and dark, and the 1280px P&L.
  - This found "100 BIDS" (`Str::plural`) and margins shown to two decimals,
    both fixed.
- **Access:** the employee got 403 on `/business-model`, and a signed-out
  visit went to Log in. The CSV came back as `text/csv` with "Projection,
  not results" on its first line.

Static checks (`AccessibilityTest`, `ResponsiveTablesTest`, `EmptyStatesTest`,
`EmployeeNamePrivacyTest`, `PhoneLayoutTest`, `PublicClaimsTest`) sweep both
pages automatically. Not checked: a screen reader, a real phone, WebKit, the
judge's own login in a browser (covered by the feature tests).

### Districts, partnerships and joining (2026-10-28)

**How it was checked.** puppeteer-core 24.43.1 with axe-core 4.14.0 (in a
scratch folder, not in `package.json`) drove headless Chrome against
`php -S` on a scratch SQLite database with the demo data. The AI key was
empty, so the eligibility check failed closed. Address lookups went to
DC's real address service.

Pages checked at 320px, 375px and 1280px, in light and dark:

- `/district`, plus checks of an address inside, one outside and one with
  no quadrant;
- `/apply` and `/apply/status`;
- `/who-does-what`, and with `?step=reconcile`;
- the landing page.

Also checked:

- the queue and each application, as the BID admin, at 375px and 1280px;
- the partnership page, as the BID admin and as the platform admin;
- the partnership review step, as the platform admin, at 375px;
- `/bid-admin/impact`.

Results:

- **axe** (WCAG 2.0, 2.1 and 2.2 A and AA, plus best practice):
  - One finding, now fixed. The map was a `role="img"` holding links
    (nested-interactive); with linked pins it is now a labelled
    `role="group"`.
  - After the fix, no violations on any page checked, with every
    `<details>` opened.
- **Layout:** no sideways scroll at any width, and no skipped heading
  levels.
- **Keyboard:**
  - On `/district` at 375px, Tab reached the first map pin after 7 stops.
    Enter jumped to that merchant in the text list.
  - On `/who-does-what`, ArrowRight twice from "Apply" selected "Approve"
    and showed its panel.
  - The steps are plain `?step=` links without JavaScript.
- **Flow:**
  - Filling in and sending `/apply` showed the link once.
  - Opening that link moved the token from the `#` into the form and
    showed "Step 2 of 5: waiting for the eligibility check."
  - As the BID admin, Run the check found "1700 K STREET NW" inside the
    district. With no AI key, the suggestion was "Undetermined".
- **Screenshots looked at:** the map with an address checked (375px,
  light), Who does what (375px, dark) and the checked application
  (375px, dark). This changed "Open the Apply to join" to "Open Apply to
  join".

Static checks (`AccessibilityTest`, `ResponsiveTablesTest`,
`PhoneHonestyTest`, `EmployeeNamePrivacyTest`, `PublicClaimsTest`,
`JudgeReadOnlyTest`) sweep every new page automatically. The prototype
notice is checked to be visible on phones. The static audit now accepts a
named `role="group"` SVG, but only when it holds links.

Not checked:

- a screen reader, a real phone or WebKit;
- signing in after approval and Stripe onboarding in a browser (covered by
  `MerchantJoinOnboardingTest` with fake Stripe);
- a judge's login in a browser.

### Account menu, pay-code dialog and wallet tabs (2026-11-02)

Checks that ran: automated tests only (`AccountMenuTest`, `PayCodeNotValidDialogTest`,
`WalletTabsTest`, plus the page sweeps in `AccessibilityTest`). **Not tried in a real
browser, with a screen reader or on a phone yet.**

- Pay-code dialog: native `<dialog>` opened with `showModal()`, so the browser traps
  focus and Escape closes it. "Try again" and Escape both return focus to the code field
  with its text selected (`dialog[data-return-to]` in `app.js`). Without JavaScript the
  dialog stays closed and the inline message under the field is the fallback. The
  rate-limit message stays inline with `role="alert"`.
- Wallet tabs: same tab roles and arrow keys. The selected tab has a check mark, an
  underlined label and a heavy bar, not only a colour change.


### Log out of all other devices (2026-12-20)

Checks that ran: automated tests (the page sweeps in `AccessibilityTest`) and headless Chrome
(`ended-sessions.spec.mjs`: the form, its error and its answer). **Not tried with a screen reader or on
a real phone.** The password field has a visible label and the usual Show/Hide button, a wrong password
is linked to the field, and the answer is a toast that takes focus.

### Two-step sign-in (2026-11-12)

Checks that ran: automated tests (`TwoStepSignInTest`, plus the page sweeps in
`AccessibilityTest`), and the setup page, recovery codes, `/account` card and sign-in code
page opened on a scratch server in headless Chrome at 1440px and inside a 390px frame
(`scrollWidth` 390 on all four, no sideways scrolling). **Not tried with a screen reader
or on a real phone yet.**

- Every code field has a visible label and a hint linked with `aria-describedby`; the app
  code uses `inputmode="numeric"` and `autocomplete="one-time-code"`, so phones can offer
  the code. Errors set `aria-invalid` and are linked the same way.
- The QR code is `role="img"` with a label, and the setup key is shown as text next to it
  for anyone who can't scan.
- "Use a recovery code instead" is a native `<details>`, opened automatically when the
  recovery code was the one that failed.
- Buttons are `x-button` (44px); forms have `data-busy`.

### Confirmation dialogs (2026-12-07)

Checks that ran: automated tests only (`ConfirmActionsTest`, `SandboxConfirmTest`,
`ConfirmationTest`, `NoNativeConfirmTest`, the confirmation checks in
`CorrectionQueueTest`, `ApplicationQueueTest`, `TwoStepSignInTest` and
`AdjudicationAdminTest`, plus the page sweeps in `AccessibilityTest`, whose audit now
checks every `<x-confirm>` it finds). **Not tried in a real browser, with a screen reader
or on a phone yet.**

- One component, `<x-confirm>`, for every action that can't be undone. The browser's
  `confirm()` is gone, and `NoNativeConfirmTest` fails if it comes back.
- Native `<dialog>` opened with `showModal()`, so the browser traps focus and Escape
  closes it. `aria-labelledby` points at the title and `aria-describedby` at the one
  sentence that says what will happen.
- Focus starts on "Keep it" (`autofocus`), the safe choice. Escape and "Keep it" close it
  and focus goes back to the button that opened it. When that button was in a menu that
  has closed, focus goes to the menu's button.
- The confirm button names the action ("Cancel purchase", "Deny payment"). It sends the
  form with `data-busy`, so it shows the spinner and busy text and can't be pressed twice.
- On phones the two buttons stack full width with "Keep it" on top. Both are `x-button`
  (44px).
- Without JavaScript the button sends the form as it is, and the server answers with a
  page (`confirm.blade.php`) that has the same title, sentence and buttons. The server
  refuses the action without the confirmation either way.
- The audit checks every page it sweeps:
  - each `data-confirm` points at a dialog that exists;
  - the dialog is named and described;
  - it starts on a "Keep it" button;
  - its confirm button sends that same form (with `data-busy`);
  - it is never inside a menu panel, which hides it.

### Form errors at the source (2026-12-07)

Checks that ran: automated tests only (`FieldControlTest`, `AccessibilityTest` with the
new audit rules and 23 forms sent with bad input, `ApplicationQueueTest`,
`ContactPageTest`, and the page sweeps in `AccessibilityTest`). **Not tried in a real
browser, with a screen reader or on a phone yet.** In particular nobody has listened to
the new summary, or checked that its links and the move of focus feel right.

- `<x-field>` now wires its control itself (`App\Support\FieldControl`): with an error it
  sets `aria-invalid="true"`, and it sets `aria-describedby` to the hint id and the error
  id. Forms no longer write these by hand inside `<x-field>`. It changes only those two
  attributes of the one control in the slot, escapes what it writes, and fails loudly
  (an exception outside production) if the slot has more than one control, the control's
  id is not the field's id, or the tag can't be read. `FieldControlTest` checks each of
  these, including that nothing else in the tag changes.
- `<x-error-summary>` is the first thing in every form that can come back with
  validation errors: "Please fix this" or "Please fix these N things", then one link per
  field to its control. It has `role="alert"`. Each form lists only its own fields, so a
  page with several forms on one error bag does not show one form's error in another.
- Focus is unchanged: after a failed post the page still focuses the first
  `aria-invalid` field (the summary is where focus falls back to when no field is
  marked).
- Checked by the audit on every page it sweeps and every form it sends with errors:
  - each `aria-invalid` field points at ids that exist, and at least one is an error
    message, not only a hint;
  - each form that shows an error message has an error summary, with `role="alert"`;
  - each link in a summary lands on an element on the page.
- The two fixes from the audit: the approve and decline forms on a merchant application
  now have their own error bags, so an error shows on the form that was sent and
  marks its field invalid; the "Other amount" field's focus ring (drawn on its
  wrapper) now uses the same colour as the site's focus ring instead of the coral
  accent. The quantity inputs already used the site's focus ring; nothing removes it.
- Left as they were, because they are not `<x-field>`: radio groups, the amount field
  in the menu basket, and the retired adjudication voting pages (a single message at the
  top of the page).

### Password show/hide (2026-12-08)

Checks that ran: `PasswordToggleTest`, the new `AccessibilityAudit` rule (every page, every
role), `FieldControlTest` with the button inside a field, and a rebuilt-assets run of the
existing suite. Not tried in a real browser, with a screen reader, a password manager or on
a real phone, and the reset-on-submit and Back-button behaviour is JavaScript that no test
runs.

- One button per password field, a real `<button type="button">` with `aria-controls`
  pointing at the input. Its name is its visible text: "Show" or "Hide" plus a visually
  hidden " password". There is no separate `aria-label` and no `aria-pressed`, so the
  name always matches what a sighted person reads and a screen reader does not say
  "pressed" on top of "Hide password".
- A visually hidden polite status line in each field says "Your password is shown." or
  "Your password is hidden." when the button is pressed.
- 44px high and wide (`min-h-11 min-w-11`); the input's right padding leaves room for it.
- Only the input's `type` changes. Name, value and `autocomplete` are untouched. It goes
  back to hidden one tick after a submit, when the page is left, and when the browser
  restores it from the back/forward cache.
- Without JavaScript the button is not shown (`.js` is set on `<html>` by `brand-head`) and
  the field is an ordinary password field.

### Copy buttons (2026-12-08)

Checks that ran: `CopyButtonTest` (the component's markup, the new `AccessibilityAudit`
rule on every page the sweeps visit, the reviewer-link page, the status-link page, a scan
that recovery-code, pay-code and sign-in views have no copy button, and a list of the only
views allowed to use one), the existing `AccessibilityTest` sweep and the full suite. Also tried
once in headless Chrome against a scratch SQLite (2026-12-08): employer Purchases rows,
the wallet confirmation and the reviewer-link row, in light and dark at 1280px and 375px,
with a script that checks each 44px tap area overlaps no other link, button or field (none
did). Not tried with a screen reader or on a real phone; the copying itself and the
announcement are JavaScript that no test runs.

- One component, `<x-copy-button target="id" what="…">`: a real `<button type="button">`
  that shows only a copy icon (two overlapping squares, drawn inline, `aria-hidden`). Its
  name is visually hidden text, "Copy purchase reference" (or "magic link", "status link",
  "confirmation number", "redemption reference"). No `aria-label` and no `title`. It sits
  right after the text it copies; the old " · " after it in the Purchases rows is gone (the
  date is on its own line).
- A small tooltip ("Copy", then "Copied") appears on hover and keyboard focus. It is
  `aria-hidden`, so the name and the live region are what a screen reader uses. A visually
  hidden polite status line sits beside the button. Pressing it swaps the icon to a check
  mark for 2 seconds and the line says "Copied." If the browser refuses the clipboard, the
  text is selected and the tooltip and status line say to press Ctrl+C or ⌘C.
- Tap area: the icon is 18px inside a 24px button, with a 44px tap area made by a
  pseudo-element, so lines do not grow. Beside an input (`class="copy-wrap-field"`) it is a
  real 44px bordered box. A visible focus ring comes from the site-wide `:focus-visible`
  rule; colors are theme tokens, so light and dark both work. Hidden without JavaScript
  (`.js` on `<html>`), where the value is still on the page to select.
- Where: purchase references (employer Purchases and "Paying for"), the applicant's status
  link (with "Keep this link private. Anyone who has it can see your application." beside
  it), the employee's confirmation number, redemption and purchase references in the
  corrections queue, and the judge and reviewer links.
- Never on passwords, recovery codes or pay codes (a test checks the views).

### Merchant sale pop-up (2026-12-09, replaces the new-order banner below)

Checks that ran: a real browser (Playwright, Chromium, `tests/e2e/merchant-sale-toast.spec.mjs`):
the toast appears within 15 seconds on the merchant's dashboard and menu pages for a to-go
order and a pay-code payment, on the live demo logins and in Try it yourself;
`MerchantNewOrdersTest` (every merchant page carries the toast area with its polite line
before any sale, no other role carries the alert), `SaleAlertScriptTest` (node, fake page)
and the existing `AccessibilityTest` sweep. Not tried with a screen reader or on a phone.

- It is the app's own toast (`<x-toast>`, the same markup as every action's answer, from
  a `<template>` in the toast area), so it looks and dismisses the same: × (44px, "Dismiss
  message") or Escape; it fades after 8 seconds, pauses under the pointer or while × has
  focus, and stays until dismissed with reduced motion.
- It never takes focus (no `data-flash`, no `tabindex`, no `role` on the new element).
  Screen readers hear it through one visually hidden `role="status"` `aria-live="polite"`
  line (`[data-toast-live]`) that is on the page before any text arrives, set once per
  batch.
- The text says who (initials), what (items), how much, to go or in person, and the
  status in plain words: "just bought" only once it cleared; "Waiting for review" for a
  held sale (never "paid"); "Cancelled" or "Denied … not owed" as the list says.
- The sound setting is a labelled 44px checkbox on the dashboard, off by default, shown
  only with JavaScript; it applies on every merchant page.

### New-order alert (2026-12-08)

Checks that ran: `MerchantNewOrdersTest` (the endpoint returns only this merchant's
orders as initials and amount, nothing for other roles, the limit, the dashboard's alert
markup with a polite status line), `SandboxMerchantSwitchTest` (a sandbox payment shows
up for the sandbox merchant, no live write), and the existing `AccessibilityTest` sweep.
Not tried in a real browser, with a screen reader or on a phone: the polling, the
announcement, the pause when the tab is hidden and the beep are JavaScript that no test
runs.

- The banner is not a toast: it has no `data-flash` and no `tabindex`, so focus never
  moves. A separate visually hidden `role="status"` line (`aria-live="polite"`) is set
  once per batch of orders.
- The Dismiss button is a real button, 44px, named "Dismiss new order alert". The
  link inside says who and how much, so it makes sense out of context.
- The sound checkbox is a labelled 44px row, off by default. Only shown with
  JavaScript; without it nothing is added to the page.
- The banner's fade-in is only under `prefers-reduced-motion: no-preference`.
- Colours are existing tokens (`border-accent`, `bg-surface`, `text-primary`).

Update (2026-12-08, both kinds of sale): the banner and the polite line now say which
kind of sale it was ("New to-go order from J.R.: 2× Cold brew · $12.40", "Payment
received: $8.50 from J.R.", "Waiting for review: payment of $20.00 from J.R."; several
say "3 new sales · latest: …"). The wording is built on the server, so the link and the
announcement say the same thing. The script now has a test: `OrderAlertScriptTest` runs
the real `order-alert.js` with node against a fake page, fetch and clock (banner text,
polite line, cursor, a refused poll, the tab's own payment). Still not tried in a real
browser, with a screen reader or on a phone.

### Printing and "Last updated" (2026-12-09)

Checked in Chromium with print media emulated at paper width (`npm run test:e2e`,
`tests/e2e/print.spec.mjs`): menus, buttons, forms, toasts and the sandbox role
switcher don't print; the print header and the footer's "fictional" line do; text is
black on white in either theme; no live pay code prints; the merchant page has no
horizontal overflow. Not checked on a physical printer or in Safari or Firefox.
"Last updated" is a plain paragraph with a `<time datetime>`, not a live region.

## Loading skeletons, hover effects, sticky headers (2026-12-10)

Checked in Chromium only (`tests/e2e/loading-hover-sticky.spec.mjs`, local):

- **Skeleton** (the embedded Stripe Checkout, the only thing that fills in after
  load): the shapes are `aria-hidden`, the box is `aria-busy` with one polite
  "Loading…" line, and both go when the form mounts. After 15 seconds it says
  "This is taking longer than usual. Reload the page." and offers Reload / Try
  again; it never starts a second Checkout by itself (the test counts the
  requests). Static grey with reduced motion, a gentle sweep otherwise; not
  printed; not shown without JavaScript.
- **Busy buttons** already existed (`form[data-busy]`); the test checks one
  slow AI form can't be sent twice.
- **Clickable cards and rows**: one real link per card, stretched over it. The
  focus ring goes round the whole card. Hover only where a pointer can hover.
  A new audit rule fails any `.card-link` with a second control.
- **Sticky headers** from 40rem up, below the top bar; phone cards unchanged.
  The column names stay `<th scope="col">`, so the reading order is the same.

Not checked: Safari (sticky with `overflow-x: clip`, `position: relative` on a
table row, `:has()`), VoiceOver reading the stretched links and the loading
line, a real phone's touch states.

## Merchant groups in the wallet (2026-12-10)

Checked with feature tests only (`MerchantGroupsTest`, `EmployeeWalletTest`,
`EmployeeWalletMapTest`, `DistrictMapPageTest`), plus the existing sweeps:

- The wallet filter is a list of plain links ("Filter by kind of business":
  All, Food & drink, Shops, Services, Health & fitness). The selected one has
  `aria-current="true"`, and the filter works without JavaScript because each
  link reloads the page.
- A polite `role="status"` line above the list gives the count, for example
  "2 merchants in Shops". After a reload a screen reader meets it in reading
  order, just before the list. "No merchants match … in Services" names the
  group.
- The group label is plain text next to each merchant: on the wallet rows,
  in both merchant pickers ("K Street Cuts (Services)"), in the map's text
  list, in the `/district` pin labels and list, and in the sandbox's Change
  merchant list.

Not checked: VoiceOver reading the status line after a filter link.

## Stripe Changes, the daily check and paused giving (2026-12-24)

Checked in Chromium by `tests/e2e/stripe-changes.spec.mjs`: at 320 px wide nothing on
Stripe Changes or the employer page scrolls sideways, and every button on Stripe
Changes is at least 44 px high; the "are you sure?" dialog starts on "Keep it", and
Escape closes it and returns to the button; the content policy blocks nothing. By
`StripeChangesPageTest`, `PurchaseStoryTest` and the page sweeps: labels, headings,
dialogs and table cells, for the platform admin, the BID admin and a judge. Greyed-out
buttons point to the line that says why.

Not checked: a screen reader, a real phone, and Pay again and Record from Stripe in a
browser (they need Stripe; feature tests cover them).
