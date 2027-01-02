# Changelog

What has shipped in Local Goods so far, newest first. Dates come from the
commit history.

## 2027-01-01: Explore home and shop pages (ADR 0066, Release A)

Not deployed yet (planned for January 2, 2027). No migration.

- **Signing in opens Explore:** every shop that takes your credits, with a search, the kinds of business, and shops you haven't tried. Each shop has its own page with both ways to pay.
- **Pay and Wallet are pages of their own,** and the balance is at the top of every page. Residents get the same, in their own words.
- **Nobody's browsing is recorded:** not searches, not shops looked at, not location. The web server's logs leave out which shop.
- **Explore opens on shops:** the search, the kinds and the first shop show without scrolling. A payment that waits or was decided is one small card, and one that wasn't approved is as plain as one that was. The Map button is beside the number of places, and the map follows the search.
- **The merchant dashboard prints inside the page:** a sentence about refunded tax ran 18 pixels past the edge.
- **The order is said on the page.** No shop can pay to be higher.
- **Old links, emails and bookmarks still work,** also for someone who has to sign in first.

## 2026-12-31: Tax tools for employers (ADR 0065)

Deployed in `5030a22` (`.deploy-log`). One migration that only adds.

- **What a gift really costs.** Beside Buy Credits, Give Credits and Repeat Last Month, HR sees an estimate with payroll tax, both ways: the tax comes out of the employee's pay, or the employer covers it.
- **Payroll & Tax** replaces the payroll report: a file that says what to do with each gift, corrections, optional payroll numbers, a year-end summary and a one-page tax sheet for the accountant.
- **Employees read** that credits usually count as pay, with no amount or date promised.
- **Estimate, not tax advice.** Local Goods never collects, holds, files or pays anyone's tax. No accountant has confirmed the open questions yet.

## 2026-12-30: Two database logins, one for the app and one for migrations (ADR 0064)

Deployed in `7f445f0` (2026-12-31). No migration.

- **The website's login only reads and writes rows.** Tables are changed by a second login, which a deploy uses only when there are new migrations, and which stays locked the rest of the time.
- **`scripts/database-logins.sh`** makes, tests, locks and unlocks the two. Passwords are typed at a hidden prompt.
- **`database:check-connection`** and the Alerts page say whether the app's login can change tables, and an alert says if the app ever goes back to one that can.
- **Every test on MySQL runs as the app's limited login**, so a feature that needs more rights fails before a deploy.

## 2026-12-30: An encrypted database connection, checked at every deploy (ADR 0063)

Deployed in `0fb83e2` (2026-12-31 UTC). No migration.

- **The app checks the database's certificate** and its name on every connection. A deploy with a wrong or missing certificate stops before it changes anything.
- **`database:check-connection`** shows how the app is connected (read-only), and the Alerts page has a line for the website itself.
- **The emergency switch can't be forgotten:** while it is off, Admin Home and an alert say so.
- **A test finds new code that reads an organization's or a person's table without a limit.** Gifts, roster changes and a moved sign-in also check, at the last step, whose record it is.

## 2026-12-30: Residential buildings, the resident's side and the demo (ADR 0062)

Not deployed yet, and only for the sandbox: no real building can join.

- **The resident's wallet** has a panel only they see: spent this month, and shops tried.
- **Two new roles in Try it yourself:** Building manager and Resident, with a two-minute path: give a move-in gift, spend some, open the report.
- **Building Home opens with last month in one sentence**, or says why there is no figure. A hidden total reads "Not shown", never $0.00.
- **"Spend where you live."** is the slogan on building and resident pages, and their addresses no longer say "employer".
- **Moving out:** password links keep going to an address the resident confirmed.
- **The landing page** has a section for residential buildings: an early concept. We're looking for feedback from landlords and property managers.
- **We say the AI was never tested on residential payments** there, in the resident's wallet, on the eval page, in the FAQ and in TRANSPARENCY.md.
- **For employees too:** on a wide screen, "Pay in person again" sits under the balance instead of at the bottom of the wallet.
- **For employers too:** a report's hidden spending total reads "Not shown" instead of $0.00.

## 2026-12-30: Residential buildings, first part (ADR 0062)

Not deployed yet, and only for the sandbox: no real building can join.

- **Building Home:** buy credits, see what was bought, given and left, and switch between buildings.
- **Give Credits:** for a move-in, a renewal, a referral or every month. One amount for everyone, and a list to check before anything is given. A second move-in gift to the same person is refused.
- **Building report and All Buildings:** what residents did, never who or where. A building where fewer than 5 people spent is left out, and the page says why.
- **The AI is told nothing about buildings**, and the pages say it was never tested on residential payments.
- **For employers too:** credit returned from a payment that wasn't approved waits for the next spending update.

## 2026-12-30: Repeat last month, people from a file, and billing (ADR 0061)

Deployed 2026-12-30. The rest of easier months for employers.

- **Repeat last month:** everyone who got a monthly gift last month, with today's amounts. It says what is missing, and nobody gets anything until HR approves. Two people approving at once give it once.
- **Add people from a CSV file:** up to 200. Every row is checked first, and the file is never kept.
- **Billing:** every purchase, refund and dispute, with a receipt to print. Test mode, and not a tax invoice.
- **"Credits have no expiry date today. The rule for real money isn't decided."** replaces "credits don't expire" everywhere.
- **The BID's Impact page** says "For BID staff only", because it names employers. The BID's report is the one to share.
- **`credits:count-locked-out`** counts people who still have credits but lost access. It prints one number.
- **Try it yourself** has two example groups and four optional steps for an HR admin's month.

## 2026-12-30: Leaving a job, a sign-in that is your own, and groups (ADR 0061)

Deployed 2026-12-30. The first part of easier months for employers.

- **"They've left"** on People stops new credits. The person keeps their wallet, their credits and their sign-in. "They're back" undoes it.
- **"Remove access" is for mistakes only,** and now warns that the person can't reach credits you already gave them. "Everyone enrolled" leaves them out.
- **A work mailbox opens nothing after someone leaves:** no password link goes there, and links already sent stop working.
- **A personal email:** employees can add one, or move their sign-in to it. HR never sees whether they did.
- **"Log out of all other devices"** is in the wallet of anyone who left.
- **If someone who left can't log in,** Local Goods can move their sign-in: HR confirms, they name two recent payments, the old address is told, and 14 days pass.
- **Groups** hold a different monthly amount for some people. Only HR sees them in the app, and no page shows spending by group.
- **"Employees who spent"** is now a share of the people given credits, as in the reports.

## 2026-12-29: Impact reports, one set of numbers, and small groups stay private (ADR 0060)

Deployed 2026-12-30.

- **Impact reports** for employers, the BID and shops, by month or quarter: print them, save them as a PDF or download them as a spreadsheet.
- **The same word is the same number** on every page and download, and past months no longer change.
- **Employers never see what one person spent.** Spending shows once 5 people have spent; wallet balances are gone from the page.
- **This month's spending isn't live, on purpose.** It updates at most once a day, after at least 5 more people have spent, and says so.
- **Returned credit shows only an amount and a date.**
- **New employer terms:** they say what an employer can see about spending. An employer accepts them again before buying or giving; the demo employers are never asked.
- **The BID's report hides as much as an employer's** while fewer than 3 employers take part, and "Other" always combines at least two kinds of shop.
- **`reports:check`** proves the numbers add up, and names the sum that doesn't and by how much.

## 2026-12-29: Faster checkout and clear payment status (ADR 0059)

Deployed 2026-12-29.

- **The shop scans the employee's phone.** A new Counter page scans or takes the typed code, one customer after another.
- **5 taps instead of 9,** with buttons to pay again at the last shops.
- **"Approved" means saved.** If the connection drops, the screen says so, and pressing Confirm again never charges twice.
- **Every waiting payment reads the same.** Why it waited is shown only to the people who decide.
- **A waiting payment shows** how long it has waited and the usual review time.
- **Reminders** go to the BID, then Local Goods, while a payment waits. Nothing is approved automatically.
- **When it is decided,** open pages say so, and an optional email says where to look.
- **Fraud Review lists every waiting payment** at the top, the longest wait first. Old ones used to drop off the end of the list.

## 2026-12-28: A stricter merchant application (ADR 0058)

Deployed 2026-12-29 (UTC).

- **The form asks more:** legal name, DC business license number, who is applying, a phone number, and each part of the independence rule. The applicant signs the answers.
- **A shop can correct its answers** before a decision, and apply again after a decline with the form filled in.
- **Automatic checks** look at the address, DC's license record, the independence answers, duplicates and the email. Each says passed, failed or not checked.
- **The BID ticks a checklist** and gives a reason. Anything that failed or wasn't checked needs a written explanation, and some things can't be approved at all.
- **A person at Local Goods confirms each shop** before it goes live. We can't read the business name a shop gives Stripe, so a person compares it.
- **A shop being checked again** can keep selling. Its payouts wait, and the money stays owed.
- **A shop can be suspended, reopened or closed.** New sales stop at once. What it already earned stays owed and is still paid, once.
- **A shop can ask for a new name or address.** The old details stay until a person approves, and then a person checks the shop again.
- **A legal name can be a person's name,** so only the shop, its BID and Local Goods see it.
- **Records of a shop that joined** are kept with the shop, then for 7 years after it leaves. Everything else goes 12 months after its last step, as before.

## 2026-12-28: Counting unfinished shops works on the live server

Deployed 2026-12-29 (UTC).

- **`applications:check-unfinished`** was refused on live because it was missing from the list of commands allowed there. It is on it now.
- **A test** fails when a command is neither on that list nor marked, with a reason, as one nobody runs there by hand.

## 2026-12-28: Package updates, and one rule for typed email addresses

Deployed 2026-12-28.

- **Three packages updated:** egulias/email-validator 4.0.7, league/commonmark 2.12.0 and nette/utils 4.1.7.
- **Every form takes a plain email address** like name@example.com, up to 254 characters. Letters from other alphabets still work.
- **The place that sends email** checks the address once more before anything goes out.

## 2026-12-28: A shop can finish joining after its application is deleted

Deployed 2026-12-28.

- **Applications sent in 2026 are still deleted** on January 1, 2027, as Privacy promises.
- **A shop still setting up Stripe payouts** keeps its shop and login, and goes live when Stripe confirms, even with no application left.
- **The status page** says how to get back in when a link has stopped working.
- **`applications:check-unfinished`** counts the shops this affects. It only reads.

## 2026-12-28: Money rules in more places, and no inline styles (ADR 0057)

Deployed 2026-12-28.

- **Messages from Stripe** count as handled only when they were saved. One that can't be saved is sent again by Stripe, and an alert email goes out at once.
- **A page waits for Stripe** at most 20 seconds a try.
- **The database refuses a second copy** of a ledger line that can only happen once, such as a payout or a gift.
- **Refunds of one sale** can't add up to more than the sale, in the ledger itself.
- **Two payments at the same moment** are tested with two real database connections.
- **The deploy check** accepts only the AI model that was tested.
- **Inline styles are blocked** on web pages. Nothing looks different.
- **Tests stop at the door:** one that tries to contact a real outside service fails.
- **What comes before real money** is listed in `docs/before-real-money.md`.

## 2026-12-27: Staff security (ADR 0056)

Deployed 2026-12-28.

- **Two-step sign-in is required for staff.** Those who don't have it yet get a setup page first. Shared demo logins, judge links and sandboxes work as before and reach only fictional organizations.
- **Staff are signed out** after 30 minutes without activity, and 12 hours after signing in. The page warns two minutes before and keeps a half-filled form.
- **The password again** before the riskiest actions, and approving a refund request now asks "are you sure?".
- **An Audit Log page** for the platform admin: who did what and when.
- **An alert email** when a platform admin's two-step sign-in is turned off, new recovery codes are made for one, or a platform admin is added.
- **New recovery codes** need the password and a code.
- **Held payments** are described everywhere as reviewed by "the BID or Local Goods".

## 2026-12-27: Alerts reach the owner's address (ADR 0055 addendum)

Not deployed yet.

- **Alert emails go to the address in `ALERT_EMAIL`** even when a reviewer, shared demo or removed login also uses it. Every other email to those logins is still refused.
- **The Alerts page says why** an alert was not sent: the app refused the address, or the email service did.
- **`/health` says "alert email ok"** only after an alert really went.

## 2026-12-26: Alerts when something is wrong (ADR 0055)

Deployed in `56111fe`.

- **One email when a money or outage problem starts, and one when it is fixed.** Everything else is in one summary a day.
- **An Alerts page** for the platform admin shows what is open, what to do, and the week's errors, with a sample button.
- **`/health`** lets an outside service see whether the site, the scheduler and alert emails work, even with the database down.
- **Alerts never include** a name, an address, an amount or an error's message.

## 2026-12-26: Faster CI with the same tests (ADR 0054)

Not pushed yet. Nothing on the site changes.

- **CI runs once per commit**, on pushes to `main` and on pull requests, and a newer push cancels the older run.
- **The demo data is loaded once per date** and each test's changes are undone, instead of loading it for every test.
- **Tests that rebuild the database run together, last**, and the CI MySQL keeps its data in memory.
- **Dependabot opens one grouped pull request a month** per ecosystem. Security updates still come at once.

## 2026-12-26: Package audits run first in CI

Nothing on the site changes, apart from two updated packages.

- **CI checks the PHP and JavaScript packages for known advisories before the tests start**, so a new one stops the run in
  about a minute. The test jobs are then skipped, and a skipped job still blocks a deploy.
- **`scripts/check-advisories.sh`** runs the same two audits locally, before a push.
- **`nesbot/carbon` 3.15.2 → 3.17.0** for two advisories (slow handling of long date text). Neither reached our code.

## 2026-12-26: The deploy build waits for the database snapshot

- **`scripts/build-deploy-zip.sh` stops when a deploy has a database migration**, names the snapshot to take, and builds
  only once that exact name is given. It also stops if it can't tell. Before, it only printed a reminder at the end.

## 2026-12-25: A dollar limit on automatic payments (ADR 0053)

Not deployed yet. One migration that only adds.

- **A payment over $50, or over $75 for one employee in 24 hours, waits for a person**, even if Redemption Fraud
  Detection cleared it. Both amounts include tax. The AI isn't told about the limit.
- **Payment Limits, a new page**, lets the platform admin change them, with a reason. Raising one asks for the password.
- **The pages say why a payment waits.** Fraud Review shows the limit apart from the AI's answer. Employees and shops
  read that larger payments wait for a person, with no fraud words. The FAQ, Terms, Privacy and Security pages say it too.
- **Shops no longer see the AI's risk score** on their dashboard. Only the review page shows it.
- **Demo activity makes at most one payment a day over a limit**, none while three or more payments wait, and counts those apart from what the AI held.

## 2026-12-25: Count of payments an automatic limit would hold (ADR 0053, step 1)

Deployed 2026-12-25. No migration, and no payment is treated differently.

- **`payments:limit-preview`**, a read-only command, counts the past payments the AI cleared that would have waited for a
  person at different dollar limits. It prints counts and totals only.

## 2026-12-25: A form sent twice does its work once (ADR 0052)

Deployed 2026-12-25. One migration that only adds a table.

- **A double tap, slow connection or reload no longer does things twice.** Orders, gifts, credit purchases, pay codes,
  applications, messages, invites, refund requests and sweeps each happen once, with one email. The second press shows
  what the first one did. Two separate orders, even identical ones, still both go through.
- **Decisions sent twice** show the first decision, and Stripe is not asked again.
- **Contact and application forms keep what you typed** if the page was open too long or your browser blocks cookies,
  and say what to do.

## 2026-12-24: The ledger follows money changed in Stripe (ADR 0051)

Deployed 2026-12-25. Two migrations that only add tables and columns.

- **Refunds and reversals made in Stripe, and card disputes, are recorded once each**, for exactly their amount.
- **Stripe Changes, a new page**, shows money still missing, merchants owed again, and anything Stripe has that the ledger
  doesn't. Only a platform admin can settle it.
- **A daily money check** compares the whole ledger with Stripe. Admin Home warns if none has finished for 24 hours.
- **Employers read in plain words** what happened to a refunded or disputed purchase, and why giving credits is paused.
- **No Stripe keys on the live site now means nobody can buy**, never free credits. The deploy check also needs the
  Connected accounts webhook's own secret.

## 2026-12-21: Sign-in security update (Laravel Fortify advisories)

Deployed 2026-12-21. No migration.

- **Sign-in tries are counted per account and per IP address**, and both limits apply: 5 wrong tries a minute for one account, from anywhere, and 10 a minute from one IP address. Writing the email another way (capitals, spaces, invisible characters) no longer gives a fresh count. An account is held up for a minute at most.
- **laravel/fortify 1.41.0 → 1.45.0** (and laravel/passkeys 0.2.1 → 0.3.1, which it needs) for two advisories; a failed sign-in now takes the same time whether or not the email has an account. Details in TRANSPARENCY.md.

## 2026-12-21: Security check of common attacks (ADR 0050)

Deployed 2026-12-21. No migration. Nothing changes for anyone using the site.

- **Eleven common attacks on AI-built apps are each tried by a test**, and all are blocked: reaching
  someone else's records by changing an id, opening admin pages by URL, secrets in the browser, code
  in names, formulas in CSV downloads, changed prices, negative or huge amounts, skipping payment,
  downloading project files, reaching the database, giving the AI orders, and flooding forms.
- **Small hardening:** one rule makes every CSV download safe to open in a spreadsheet; two unused
  file routes are switched off; the deploy package refuses backups and database dumps.
- **Next:** turn on the Content-Security-Policy (it only reports today).

## 2026-12-20: Logging out really ends a login (ADR 0049)

Deployed in `1dc19af` and checked on live (2026-12-21). No migration. Closes the internal audit's HIGH finding on old logins. Everyone is
signed out once when it goes live, except people who ticked "Keep me signed in".

- **Sessions are kept on our server**, encrypted, so a login cookie copied before logging out stops
  working.
- **Changing or resetting a password, or turning two-step sign-in on or off, ends the account's other
  logins.** So does a deploy that replaces a login's password.
- **New on Your account: "Log out of all other devices".** It asks for the password. Not on the shared
  demo logins or judge links.
- **No IP address or browser string is stored.** The Privacy Policy and What We Store About You say
  what is.

## 2026-12-19: Database restore tried and written down

No app change. Closes the internal audit's HIGH finding "restore never tried".

- **Drill passed:** a point-in-time restore to a new instance was available in about 7 minutes, its
  row counts matched live exactly, and the copy was then deleted.
- **Runbook:** [`docs/runbooks/database-restore.md`](docs/runbooks/database-restore.md). Repeat the
  drill every 6 months.

## 2026-12-19: A deploy needs green tests

Built. No migration, and no change to the app itself. Second fix from the internal audit.

- **The zip is the commit:** `deploy.zip` now holds exactly the committed code (less tests), never
  whatever is in the working folder.
- **Refused unless:** nothing is uncommitted, the commit is pushed, all four CI jobs passed, and the
  committed front-end files match a clean build.
- **Emergency:** `--skip-ci-check "reason"` skips only the CI check, and writes the reason down.
- **Record:** `mark-deployed.sh` records the commit inside the zip, and has a `--rollback` mode for
  versions that were live before.
- The stylesheet is now built only from the page templates, scripts and app code, so documents and
  temporary files can't change it. Unused styles they had added are gone.

## 2026-12-18: Money is never sent to Stripe twice (ADR 0048)

Deployed in `d151090` and checked on live (reconciliation and Where the Money Is are clean). No
migration. First fix from the internal audit of 2026-12-18.

- **An unclear answer from Stripe is no longer read as "refused".** Merchant payouts, sweeps to
  Local Goods Operating, card refunds and refund reversals now keep the same key and stay pending.
- **Local Goods asks Stripe what it already has before any retry.** If the payment is there, it is
  recorded. If Stripe can't be asked, nothing is sent.
- **A refund Stripe did make can't be closed as failed**, so its credits aren't released too.
- **The solvency check and reconciliation flag anything sent twice.** The ledger is never changed
  automatically.

## 2026-12-18: Retiring the old role and BID columns, part B (ADR 0047 step 11)

Deployed and checked on live, after part A.

- **The three old columns are dropped** (`users.role`, `employers.bid_id`, `merchants.bid_id`).
  The migration refuses, changing nothing, while any login other than a reviewer has no
  membership at all.
- **Rolling it back puts them back**, filled from memberships and each district's BID.
- **Privacy and What We Store About You** no longer list a role on the account itself: it is in
  your organizations. Privacy and Terms are dated December 18, 2026.

## 2026-12-17: Retiring the old role and BID columns, part A (ADR 0047 step 11)

Deployed and checked on live. Finn chose to do this now rather than wait a month, in two deploys.
This first one changes nothing anyone sees.

- **Nothing reads `users.role`, `employers.bid_id` or `merchants.bid_id` any more.** What a
  login can do already came from its memberships; now the account type shown on admin pages
  comes from them too, and a district's BID is found through the district.
- **Reviewers have their own marker** (`users.is_reviewer`), set for every existing judge by a
  small migration.
- **`users.role` is still written** for new logins, only so the previous version keeps working if
  this deploy is rolled back. This version also runs once the columns are dropped.
- **`memberships:audit`** now checks that every login except reviewers has a membership.
  `memberships:top-up` is gone.
- A new scan test fails if anything starts using the three columns again.

## 2026-12-17: Email through Amazon SES (ADR 0047 step 10)

Deployed, and off until `MAIL_MAILER=ses` is set in Beanstalk. With it off, every page reads
exactly as before.

- **Invite links are emailed too.** The copy link stays and says whether the email went. Opening
  the emailed link also confirms the address.
- **New accounts confirm their email** before buying or giving credits, inviting, accepting the
  employer terms or setting up payouts. A banner offers a new link. Demo logins, judges and older
  accounts are never asked.
- **Forgot password works by email**, with the same answer for every address and a 30-minute link.
- **Optional emails** (decisions on an application, employer terms changes) with a one-click
  unsubscribe and an "Email updates" section on Your account. No link we send contains an email
  address.
- **Reply from the contact inbox**, kept with the message.
- **Admin Home:** an Email card with "Send a test email to me".
- **Privacy, Terms and FAQ** say what is emailed, through Amazon SES, and how long the small send
  log is kept (90 days).
- **Never to a placeholder address:** the reserved example.com/.org/.net/.test domains are blocked
  like the demo domains, so a send can never bounce off one. A new `admin:change-email` command
  moves the platform admin's login to a real inbox.
- **The platform admin's password stays in Beanstalk:** no reset email for that login (or the
  shared demo logins), with the same answer as any other address; the login page says so.

## 2026-12-16: Security updates

- **Symfony 8.2.2 / 8.1.15 and Guzzle 8.8.1** for 35 advisories reported 2026-12-16
  (session handlers, HttpCache, forwarded headers, routing, mailer, mime, serializer, and a
  Guzzle proxy-header issue). Only the packages that needed it moved, all patch or minor
  releases inside the same lines (guzzlehttp/psr7 3.7.0 came along because Guzzle needs it).
  PHP stays at 8.4.1 and `composer.json` is unchanged. We checked each one against our code: the
  two forwarded-header issues touch code we run, but we already trust only `X-Forwarded-For`
  from CloudFront; the rest are in parts we don't use. `composer audit` is clean again.
  Details in [TRANSPARENCY.md](TRANSPARENCY.md#symfony-and-guzzle-security-advisories-2026-12-16).

## 2026-12-16: Shops apply to the district they are in (ADR 0047 step 9)

- **Apply to join chooses its district:** the form offers the districts the platform admin has
  opened to shops. Today that is the Golden Triangle alone, so the page looks the same. With more
  than one open, the shop picks its district; with none open, the page says so and saves nothing.
- **The address is checked on sending:** an address DC's address service finds outside the chosen
  district is refused and nothing is saved. If the address isn't found or the service is down, the
  application is saved as before and the BID's eligibility check deals with it. The AI is asked
  the same thing as before, word for word.
- **Going live in the right place:** an approved shop joins its own district, with that district's
  BID (or no BID where the district has none). Where a district has no BID, only the platform admin
  reviews its applications.
- **Platform admin:** Employer Applications has a new "Which districts take merchant applications"
  section to open or close each district, with a reason kept in the log.
- **Try it yourself:** Apply as a new shop works in Larkspur Row too: approve it as Larkspur Row's
  BID admin and it appears in Larkspur Row's wallet only.

## 2026-12-12: Employer sign-up, the employer terms and honest labels for real organizations (ADR 0047 step 8)

- **Employer sign-up, switched off:** `/employers/apply` lets an employer with an office inside a
  participating district apply: organization, district, office address, headcount, the contact's
  name, job title and work email, and two boxes ("I understand this is a prototype in Stripe test
  mode with no real money", "I can act for this organization"). The form says the district's BID
  can see the organization's participation figures. The office address must be inside the
  district, or nothing is saved. No AI is asked anything. The applicant gets a private status link,
  shown once. The form is off unless `EMPLOYER_SIGNUP_ENABLED` is set, and then only districts the
  platform admin has opened are offered.
- **Review:** Employer Applications lets the district's BID admin (or the platform admin, and only
  the platform admin where a district has no BID) approve or decline with a reason, after an "Are
  you sure?". Approving creates the employer and an invite for its first HR admin. The applicant can
  set up the sign-in from the status link, so no email is needed.
- **The employer terms:** a new employer can look around but can't buy, give or invite until an HR
  admin accepts the employer terms with their full name and job title. Stopping always works:
  cancelling, revoking, removing access, asking for unspent credits back and lowering the program.
  If the terms change, an HR admin accepts the new version before buying or giving again. The demo
  employers are not asked.
- **Honest labels:** pages say "Demo: fictional data" only where that is true. Anyone signed in to a
  real organization sees "Prototype. Payments run in Stripe test mode: no real money is charged or
  paid out." instead, on screen and on paper. The landing page's demo totals count the demo only.
  `districts:add --real` can now run on the live site.
- **Retention and policies:** declined and undecided employer applications are deleted after 12
  months, and approved ones nobody signed in to 90 days after the invite expired. Privacy, Terms
  (a new For employers section), the FAQ and What We Store About You say what is kept and why.
- **Try it yourself:** a new optional step lets you sign up an employer, approve it as the BID
  admin, become its HR admin in the same browser, accept the terms and buy credits.

## 2026-12-12: BID invites, adding a district, a district picker (ADR 0047 step 7)

- **District People:** a BID admin opens District People to invite the HR admin of an employer
  in its district, or the login for one of its approved, live merchants. The link is shown once,
  as in step 6. The page lists pending invites (Revoke, New link) and everyone with access in the
  district, by initials, with their organization. Another district's employer, merchant, invite or
  person is not found.
- **One login per shop:** accepting a merchant invite makes that login the shop's one login. A
  shop whose login still has access can't be invited again until that access is removed. A login
  that already runs a shop can't take a second one.
- **Removing access:** a BID admin removes merchant logins and HR admins in its own district, with
  a reason. A BID admin can remove their own access too, but never as the district's last BID
  admin.
- **Platform admin:** Invitations can now invite a BID admin to any district and a merchant login
  for any live shop. Every pending invite shows its organization. On one-district pages
  (participation, impact and its CSV, partnership, program fee, eligibility, District People) a
  district picker shows "Viewing: …" and links to the other districts. BID admins never see it.
- **districts:add:** a server command that adds a district and its BID from a boundary file in
  `database/districts/`. It is a dry run unless `--apply`. It checks the shape, size, place and
  source of the boundary, and refuses an overlap with another district of the same world (demo or
  real). Real districts are refused on the live site until the "fictional" labels follow the
  world (step 8). It creates no employers, merchants or logins. Program Fee says "Set the number
  of member businesses first." until the count is set.
- **Landing page:** "For employers in DC's business improvement districts · demo set in the
  Golden Triangle". The meta description and the BID card are worded so nothing implies the
  Golden Triangle BID is a partner.
- **Try it yourself:** District People works in both sandbox districts.
- **Unchanged:** Redemption Fraud Detection, its inputs, money rules, fees, Stripe and Privacy/Terms
  wording. No migration. No employer is created here; employers join through self sign-up (step 8).

## 2026-12-11: Invite links for employers (ADR 0047 step 6)

- **Invite your team:** an HR admin opens People, adds someone to the roster, and makes an invite
  link for an employee or another HR admin. The link is shown once, to copy and send yourself
  (nothing is emailed). It works once, for that one email, for 7 days, and can be revoked or
  swapped for a new link.
- **Accepting:** someone new types their name, the invited email and a password, and lands on
  their wallet or dashboard. Someone with an account signs in first. A used, revoked, expired or
  wrong link always shows the same plain page. We can't check that the email belongs to the
  person yet, and the page says so.
- **Removing access:** an HR admin can remove an employee's or another HR admin's access in their
  own employer, with a reason. Wallets, credits and history stay. An employer is never left
  without an HR admin by one removing themselves. Inviting someone again restores their access,
  and each earlier removal stays on record.
- **Platform admin:** a new Invitations page for any employer, with every pending invite.
- **No more top-up on deploy:** memberships now come only from invites or an admin.
- **Privacy:** /privacy, /terms and What We Store About You cover invitations; an unused invite is
  deleted 30 days after it expires or is revoked.
- **Try it yourself:** invites work inside a sandbox too (made-up @sandbox.invalid addresses,
  accepted in the same browser).
- **Unchanged:** Redemption Fraud Detection, money rules, fees and Stripe. One small migration
  (the invitations table); the shared live demo logins can't invite.

## 2026-12-11: One sign-in, several organizations (ADR 0047 step 5)

- **Every role page needs a membership:** which organization a login belongs to (its membership)
  now decides what it can open, for every role. A login with none sees "You're not linked to an
  organization yet", never another organization's data. Judges are unchanged: they look around
  the demo organizations, read-only, with no membership.
- **Choose where to go:** a login that belongs to more than one organization (say, an HR admin
  who is also an employee) picks one after signing in. The Account menu then offers "Switch to …"
  for the others. Opening a page of the other one asks you to switch first. Live demo logins have
  one membership each, so they work exactly as before.
- **Removing access:** the platform admin can remove a login's membership from Accounts, with a
  short reason and an "are you sure?" step. It ends on that login's next page. The person sees
  the date and reason on What We Store About You.
- **How long it's kept:** a removed membership is deleted after 12 months, or after 7 years if it
  touched money (made or approved a purchase, payment, payout, correction or decision, or a wallet
  or shop that had money in it). A daily job does it and records counts only; /privacy says so.
- **No one locked out:** each deploy gives any login missing its membership the one it should
  have, and a new read-only check counts any that still lack one.
- **Unchanged:** Redemption Fraud Detection, money rules, fees and Stripe. One small migration
  (the removal reason).

## 2026-12-11: A second demo district in Try it yourself (ADR 0047 step 4)

- **Two districts in the sandbox only:** every "Try it yourself" sandbox now has a second,
  fictional district, Larkspur Row, with its own BID, an employer (Tallowbrook Partners) and
  three shops: a café, a paper goods shop and a barber. The live site keeps one district.
- **Choose a district:** a new District row in the sandbox bar switches to that district as the
  same role. Each district has its own HR, employee, merchant and BID admin, and Change merchant
  lists only that district's shops. A Larkspur Row employee can pay only Larkspur Row shops.
- **Each BID sees only its own:** try both BID admins to see that neither sees the other's
  payments, merchants or employers.
- **Wording from the data:** page headers, the wallet's "where you can spend" list and map, the
  employer dashboard and the impact note name the district a page is about, instead of always
  saying "Golden Triangle". The demo district's pages read exactly as before. Signed in, the
  district map shows your own district.
- **Where the Money Is for a BID admin:** only the money held for its own district (credits its
  employers haven't given out, its employees' credits, what its merchants are owed, payments held
  for review), and none of Local Goods' own accounts. The platform admin's page is unchanged.
- **Unchanged:** Redemption Fraud Detection sees exactly what it saw before, also for a payment
  in the second district. No money rule, Stripe, fee or migration change.

## 2026-12-11: The demo world and real organizations kept apart (ADR 0047 step 3)

- **A demo/real flag:** districts, BIDs, employers and merchants now carry a "demo" flag. The
  deploy marks everything that exists as demo, because everything on the live site is fictional,
  so nothing looks different.
- **The district decides:** a BID, employer or merchant always has its district's flag. It is set
  when the row is made, and any save that would mix them is refused.
- **Money stays in its world:** an employee can't pay a merchant of the other world, on either
  channel (order to go or pay code), and an employee whose employer runs no district program
  can't pay anywhere. The refusal says "Nothing was charged" and writes nothing. The wallet and
  both pickers list only the employee's own world.
- **Demo tools stay in the demo world:** the judges' "view as" pages, the demo activity
  generator, the collusion example, the sandbox template, the seeders and Demo Tools use demo
  rows only. Reset demo (local only) refuses once any real organization exists.
- **Unchanged:** Redemption Fraud Detection sees exactly what it saw before (checked against a
  recording made before the change), amounts, fees, holds, Stripe, payouts and reconciliation.
  The "fictional data" labels stay as they are for now; they must follow the world before a
  real organization can join (a tracked gap for employer sign-up). No new personal data, so
  /privacy is unchanged.

## 2026-12-10: Each BID admin sees only their own district (ADR 0047 step 2)

- **Each BID runs a district:** a new link from each BID to its district, filled in by the
  deploy. Live has one district, so a BID admin sees nothing different.
- **"My district" from the sign-in:** Fraud Review, the merchant applications queue, the
  corrections queue, Participation, Impact and its CSV, Partnership, Program Fee, Merchant
  Eligibility and the Home cards show only the BID admin's own district. Another district's held
  payment or application answers "not found" and nothing changes. A BID sign-in with no district
  sees the plain "You're not linked to an organization yet" page. Judges still look at the demo
  district, read-only.
- **Platform admin:** lists still cover every district. Pages about one district show the demo
  district, with "Viewing: Golden Triangle (demo)" under the title.
- **Smaller fixes:** "participating businesses" on the employer dashboard counts approved, live
  merchants in the employer's district, and an employer with no district lists no merchants in
  the wallet.
- **Unchanged:** Redemption Fraud Detection sees exactly what it saw before (tested with two
  districts), and no money rule, Stripe call or privacy detail changed.

## 2026-12-10: Each HR admin sees only their own employer (ADR 0047 step 1)

- **Memberships:** a new table records which organization each sign-in belongs to (the
  platform, a district, an employer or a shop), who added it and when. The deploy fills it from
  today's links. Live has one employer, so nothing looks different.
- **"My employer" from the sign-in:** the employer dashboard, payroll CSV and unspent-credit
  refund request use the HR admin's own employer instead of "the first employer". Another
  employer's purchase answers "not found" and nothing changes. An HR sign-in with no employer
  sees a plain "You're not linked to an organization yet" page; a removed membership signs the
  person out on their next click. Judges still look at the demo employer, read-only.
- **Sandboxes:** every sandbox login has its membership, and a sandbox started before a deploy
  that changed the database says "This sandbox is out of date" with Start over.
- **Privacy:** /privacy and What We Store About You list memberships and how long they are kept.

## 2026-12-10: Shops and services near the top of every merchant list

- **Four groups:** Food & drink, Shops, Services and Health & fitness are shown on the employee
  wallet (rows, both merchant pickers and the map's list), the district map and the sandbox's
  Change merchant list. The filter on the wallet uses the groups, and older `?category=` links
  still work. A count line tells screen readers what the filter shows. The groups are display
  only: the stored category, and what Redemption Fraud Detection sees, are unchanged.
- **Taking turns:** lists go food, shop, service, fitness, then round again, so the bookshop,
  the salon and the cycle studio sit near the top instead of after every café.
- **A mixed first impression:** the sandbox checklist suggests a coffee, a haircut or a birthday
  card. The landing phone shows those three. Judges' sample pay-code screen is a paperback.
- **Parked:** a dry cleaner and tailor with a new "services" category waits until the fraud
  prompt is next re-evaluated.

## 2026-12-10: Not just restaurants: a new tagline, an FAQ and Back to top

- **Tagline "Spend where you work."** It lives in one place, `config('localgoods.tagline')`,
  and fills the footer, sidebar, sign-in page and the meta description. "Reroute your lunch."
  is gone, and a test keeps food-only phrases out of the views, config and README.
- **Wording for every independent business.** The landing page, README and "Local Goods in one
  minute" now say shops and services and give a non-food example (a coffee, a haircut, a
  birthday card). Food stays where it is accurate (menus, the demo café, DC's prepared-food tax).
- **A public FAQ at /faq:** five groups of questions (employees, employers, businesses, BIDs,
  money and safety) as native expandable items that work without JavaScript. Linked from every
  footer, the landing page and a "Questions?" link on the employer, employee and merchant pages.
- **Back to top:** one link in every layout after about 1.5 screens of scrolling. It moves focus
  to the page content, smooth-scrolls only when motion is allowed, and is hidden in print and
  while a phone menu is open.

## 2026-12-10: Laravel 13.46.0

- **Laravel 13.46.0** for six advisories published 2026-12-09 (forwarded-prefix URL
  injection, an open-redirect check, Vite tag escaping, validation memory use, query
  operator injection). Only the framework moved. None reached us: we trust only
  X-Forwarded-For from CloudFront, now stated in the code and tested with forged headers.
- **Two advisories ignored on evidence:** Packagist's ranges for GHSA-5wcm-3v2w-8362 and
  GHSA-78fx-h6xr-vch4 match every release by mistake; GitHub's own ranges don't include
  13.x. Details in SECURITY.md.

## 2026-12-10: Theme choice and phone menus as dialogs

- **Light, Dark or Match my device:** the header's sun/moon button is now a small menu
  with three choices (a plain radio group). "Match my device" follows the Mac or phone
  setting and switches live, for example at sunset. A new visitor gets it by default;
  anyone who already picked light or dark keeps that choice. Same browser-storage key
  as before (`lg-theme`); blocked storage just means "Match my device".
- **Phone menus behave like dialogs:** the public Site menu and the app's Menu and More
  open as a sheet over a dimmed page. Focus moves in and stays in, the page behind can't
  be reached or scrolled, Escape, Close, a tap outside or choosing a link closes it, and
  focus returns to the button. Pop-up messages are still announced while it is open.

## 2026-12-09: Print-friendly pages and "Last updated" dates

- **Cmd+P gives a clean printout of any page:** black on white, no menus, buttons,
  forms or pop-ups, tables whose headings repeat on every page, and every folded
  "Show all" row and expandable section opened. The first line says "Local Goods ·
  uselocalgoods.com · Printed [date]" and "Demo: fictional data" with the money mode
  (Stripe test mode, Simulated payments, or Sandbox), so a printout never looks like
  real money.
- **Nothing secret prints:** pay codes, magic and status links, recovery codes and
  two-step keys are left off the paper (a test fails if a view loses that).
- **Pages that explain how Local Goods works say when they last changed:** Privacy,
  Terms, Security & Trust, Coming next, Who does what, the district page, the
  projection, the business model and the AI eval, each with its own date.

## 2026-12-09: A pop-up on every merchant page when an employee buys

- **The new-order banner is now the app's own toast,** on every page a merchant has open
  (dashboard, menu, account), not only the dashboard. It says who (initials), what they
  bought, the amount, and to go or in person: "J.R. just bought 1× Drip coffee · $4.13
  (to go)". A held sale says "Waiting for review: …", never "paid"; a cancelled or
  denied one says so, "not owed", as the Redemptions received list does.
- **One rule with the list.** The pop-up reads the same query as Redemptions received
  (`MerchantSales::received`), so a new row there is a pop-up, and only this merchant's.
- **Fixed: Try it yourself never popped up.** One visitor plays every role in one shared
  session, so while they were the employee buying, the merchant tab's check was refused
  and slowed to once a minute. Inside a sandbox the check now answers for the merchant
  being viewed (Change merchant moves it), whatever role the session has.
- **Fixed: moving between pages could lose a sale.** Each page started from the latest
  sale when it loaded; the tab now carries on from where it got to.
- The held pay-code confirmation now starts "Waiting for review: payment of …".
- A browser test (Playwright, local only: `npm run test:e2e`) runs both browsers against
  a scratch copy of the app: employee buys to go and with a pay code, merchant sees the
  toast within 15 seconds; on the demo logins and in Try it yourself.
- No migration. Fraud prompt, its inputs and its logic unchanged; no money, Stripe or
  lock change.

## 2026-12-08: New-order alert: both kinds of sale, and a fix for tabs that missed orders

- **Fixed: an open merchant tab could miss every new order.** The alert remembered the
  last order number it had seen, but order numbers only line up within one database. A
  dashboard opened on the live site keeps polling after a "Try it yourself" sandbox
  starts in another tab, and Start over gives the sandbox a fresh copy whose numbers
  begin lower; in both, the tab kept asking for "orders after 475", got none, and never
  alerted. Each tab now also remembers which database its number came from; from a
  different one it asks by time instead (at most an hour back).
- **Fixed: a tab stopped checking for good** if one check was refused, which happens in
  the sandbox while the shared session is another role. It now slows to once a minute
  and carries on when it is the merchant again; only a signed-out session stops it.
- **The banner says which kind of sale.** "New to-go order from J.R.: 2× Cold brew ·
  $12.40" or "Payment received: $8.50 from J.R."; a payment held by Redemption Fraud
  Detection says "Waiting for review: payment of $20.00 from J.R.", never "paid".
  Several at once say "3 new sales · latest: …".
- **No alert for your own payment.** The tab that pressed Confirm payment moves its own
  cursor past that sale (also when you come back to an older page with Back); other
  tabs and devices for the same merchant still get the alert.
- No migration. Fraud prompt, its inputs and its logic unchanged; no money, Stripe or
  lock change.

## 2026-12-08: New-order alert on the merchant dashboard

- **A banner when a new order arrives.** While the merchant's dashboard is open in a
  visible tab, it checks every 10 seconds for Order to go and pay-code payments newer
  than the last one it knew about. A banner at the top says "New order from J.R. ·
  $12.40" (initials only; several at once say "3 new orders · latest from …"; a held
  payment says "held for review") and links to the order. It can be dismissed, and
  screen readers hear it once, politely, without focus moving.
- **Optional sound.** "Play a short sound for new orders" is off by default and
  remembered in that browser. The beep is made in the browser; no sound file.
- **Light and safe.** One read-only endpoint (`merchant.orders.new`, 60 a minute) that
  returns only the signed-in merchant's own new orders (initials, amount, status,
  link), nothing for other roles. Polling pauses when the tab is hidden, backs off on
  errors and stops if the login no longer has access. No websockets, no new service.
- **Works in "Try it yourself"** (the route is on the sandbox list). Without
  JavaScript the dashboard is as before: refresh to see new orders.
- No migration. Nothing sent to the fraud check, no money, Stripe or lock change.

## 2026-12-08: Employees can stop receiving credits

- **"Receiving credits" in the employee's account** (Account menu, and a link on
  Your account). "Stop receiving credits" asks first, in the same "are you sure?"
  dialog as other actions; "Start receiving credits again" undoes it. No reason is
  asked for. Credits already in the wallet stay theirs and can still be spent: they
  never expire.
- **HR sees "Opted out"** next to that person's initials and staff number, with no
  reason. They can't be chosen in Give credits, and "Everyone enrolled" leaves them
  out (the page says how many).
- **The server refuses it too.** Every way credits are given (one person, several
  people, every occasion, the live demo activity, the "Try it yourself" sandbox)
  goes through one place in the ledger, which refuses an opted-out employee with
  "… has chosen not to receive credits, so nothing was given or charged." An opt-out
  and a gift at the same moment can't cross: one waits for the other.
- **Each stop and start is recorded** (who, when) in a log that is never edited.
- **Not on the shared demo employee login** on the live site, like its password:
  the setting is shown with "Not available on the shared demo account — try it in
  Try it yourself", and the server refuses it. In Try it yourself it works fully.
- The employer platform fee still counts only employees who actually received
  credits, so someone who opted out and got nothing isn't counted. The payroll
  report is unchanged for credits already given.

One additive migration (`2026_12_09_000001_add_credit_opt_out_to_employees`).
Nothing sent to the fraud check changed.

## 2026-12-08: Copy buttons that say "Copied"

- **One shared "Copy" button** for anything you would paste somewhere else. A screen
  reader hears "Copy purchase reference", and after you press it, "Copied." Everyone
  sees the button change to "Copied" for two seconds.
- **Where it is now:** purchase references on the employer page, the applicant's status
  link (with a note beside it: "Keep this link private. Anyone who has it can see your
  application."), the confirmation number on an employee's receipt, the references in
  the corrections queue, and the judge and reviewer links. The reviewer link used to
  copy silently; now it announces.
- **Not on** passwords, recovery codes or pay codes, on purpose: a copied secret can
  linger in a clipboard history.
- Without JavaScript the button is not shown and the text is still there to select.

Nothing about money, sign-in, the database or the fraud check changed.

## 2026-12-08: Show or hide a password

- **Every password box now has a Show / Hide button** (log in, confirm your
  password, choose a new password, change your password, and the password step
  before turning two-step sign-in on or off). Press it to check what you typed.
  A screen reader hears "Show password" or "Hide password", then "Your password
  is shown." or "Your password is hidden."
- **It hides itself again** after you send the form, and when you come back to
  the page with the Back button. Password managers work as before: the box keeps
  its name and its saved-password hint, and only its display changes.
- **Without JavaScript nothing changes**: the button is not shown and the box is
  a normal password box.
- One shared piece (`<x-password-input>`) does this. A test fails if a page uses
  a bare password box, and the accessibility sweep checks every password box
  has its button.

Nothing about money, sign-in rules, the database or the fraud check changed.

## 2026-12-07: Form errors are announced and linked

- **Every form that can say "this is wrong" now starts with a short summary**:
  "Please fix these 3 things", with a link to each field. The page still jumps to
  the first field with a problem, as before. Screen readers hear the summary and
  each field's own message.
- **Fields tell assistive technology they are wrong on their own.** The shared
  field component now marks a field invalid and ties it to its hint and error
  message, so about 80 hand-written copies of that wiring are gone and a new form
  gets it for free. If a field is built in a way it can't safely wire (two controls
  in one field, a mismatched id), it fails loudly in development and in tests
  instead of silently leaving the field unlabelled.
- **Fixes along the way:** approving or declining a merchant application now shows
  a missing reason on the form you sent and marks that field, and the "Other
  amount" box's focus ring matches the rest of the site.
- Nothing about money, sign-in, fraud checks or the database changed. The
  accessibility tests now check all of this on every page they sweep.

## 2026-12-07: "Are you sure?" before actions that can't be undone

- **One confirmation dialog** for every action that can't be undone, instead of
  a single click or the browser's own `confirm()`. It names the details ("Cancel
  purchase MPG-1042 for $250.00? … This can't be undone."). The button names
  the action, the other says "Keep it" and has focus first, and Escape closes
  it. Focus then returns to the button you pressed. Works with a keyboard and a
  screen reader, and on phones.
- **The server checks it too.** Each covered action needs its own confirmation
  in the request. Without it (JavaScript off, or a stray request) you get a page
  with the same words and nothing changes. That page never repeats a password,
  code, token or secret.
- **Covered:**
  - Cancel a purchase (employer), cancel a held payment (merchant).
  - Deny a held payment, decline a merchant application, reject or close a
    correction.
  - Turn off two-step sign-in, make new recovery codes.
  - Reset demo; remove an adjudication case, publish a case set, close voting.
  - New, restore, switch-off and revoke on reviewer links.
  - Start over and Exit in a "Try it yourself" sandbox.
- **Existing safety steps are unchanged:** reasons on decisions, password
  confirmation for two-step sign-in, Review → Confirm for fees and sweeps.
  "Cancel setup" for an unfinished two-step setup stays one click.
- **Not covered, on purpose:**
  - Approving a held payment or a correction (it moves money, but asking every
    time would slow review).
  - Declining a pay code at the counter (the customer makes a new one).
  - Giving credits to employees, merchant eligibility decisions, approving an
    application, and setting up the Operating account or demo merchants in
    Stripe.
  - Fee changes and sweeps, which already have Review → Confirm.
  - Reversible actions (log out, mark as read, menu edits, switching role).
- No migration, money, Stripe, fraud prompt, AI input, eval data or lock
  change.

## 2026-12-07: Contact page

- **`/contact`**, linked in the header and footer of every public page (and
  the footer of signed-in pages): name, email, organisation (optional), "I'm
  a…" and a message. Stored in a new `contact_messages` table with any UTM
  values from the page's URL; never emailed. Honeypot, a timing check, 5
  messages per visitor per 10 minutes and validation keep spam out. Errors
  show by each field and in a summary at the top.
- **Contact Messages inbox** for the platform admin only (newest first,
  read/unread), with an unread count on admin Home.
- Inside a "Try it yourself" sandbox, Contact explains it isn't available
  there and offers the way back to the live site.
- **`php artisan contact:purge`** deletes messages older than 12 months.
  Migration `2026_12_08_000001_create_contact_messages_table` (additive).

## 2026-12-07: Passkey libraries patched

- **spomky-labs/cbor-php 3.4.3 and spomky-labs/pki-framework 1.6.4** (patch
  releases, nothing else moved) for 13 advisories reported 2026-12-05 in the
  libraries under Fortify's passkey code. The app doesn't offer passkeys, so
  they weren't reachable. Removing passkeys wasn't possible without changing
  sign-in: every Fortify release since 1.37.0 requires them. Two-step sign-in
  and the rest of sign-in are unchanged; `composer audit` is clean again.
  Details in SECURITY.md.

## 2026-12-06: Security updates

- **Laravel 13.45.0 and Symfony 8.1.12/8.1.13** for advisories published
  2026-12-03/04 (validation, Blade escaping, TrustProxies, Symfony routing,
  mailer and serializer). Only the packages that needed it moved, all patch
  releases. The TrustProxies issue doesn't reach us: our CloudFront
  middleware replaces Laravel's. Details in SECURITY.md.
- **web-auth/webauthn-lib 5.3.18** for six advisories in the passkey library
  Fortify pulls in. The app doesn't offer passkeys, so it wasn't reachable;
  `composer audit` is clean again.
- **npm `ws` 8.23.1** for a high advisory (memory exhaustion). Used only by a
  terminal tool, not the site's own JavaScript; assets rebuilt. `npm audit`
  is clean.
- **Tests no longer depend on today's date.** After judging ended
  (2026-11-30), tests of what judges see started failing because their
  links had ended; they now run as if judging is open
  (`Tests\Concerns\DuringJudging`), and `ReviewerMagicLinkTest` still proves
  links end on the end date. Sandbox tests now seed their template on a
  fixed date.
- **"Try it yourself" start page:** once judging has ended (or with no
  public judge link), the "For judges" box no longer shows an "Explore the
  live demo (read-only)" button that only led to the home page. It matches
  the landing page, which already hid its link.

## 2026-11-14: Payroll report, Taxes and a note for banks on the Community Reinvestment Act

- **Payroll report.** On the employer dashboard, pick two dates and download a
  CSV of the credits given to each employee (initials and staff number, date
  given in DC time, occasion, amount), with a total for each employee and a
  grand total. Only credits actually given count, never credits bought and not
  yet given; the totals match the ledger. Reads only, rate-limited; judges can
  download it, and in a "Try it yourself" sandbox it reads only that sandbox.
- **Taxes, for employers** (employer dashboard and /business-model): credits
  given are generally taxable wages (IRS Publication 15-B), buying them is
  generally a business expense, use the payroll report, and Local Goods
  doesn't give tax advice. No rates or figures.
- **For banks: the Community Reinvestment Act** (folded on the employer
  dashboard, and on /business-model): what the CRA encourages, what may and
  generally wouldn't support a bank's community development goals, that the
  regulator decides and the rules are being revised (Federal Register notice),
  and "Check with your CRA officer." It never says Local Goods qualifies.
- No migration; no money, fee, ledger, Stripe, fraud prompt, AI input, eval
  data or lock change.

## 2026-11-14: In a sandbox, a new shop can join (switched off); judges see Merchant Applications

- **Optional step 8, "A new shop joins".** In a "Try it yourself" sandbox, the
  BID admin's Merchant Applications page has **Apply as a new shop**: make up
  an independent shop, run the eligibility check (one DC address lookup and
  one AI suggestion), approve it, pay there as Jordan and see the sale as that
  shop with Change merchant. In the sandbox an approved shop goes live at once;
  on the live site it would create its own login and finish Stripe onboarding.
  An address outside the district is declined the normal way.
- **Capped and contained.** The AI suggestion shares the sandbox's 10 AI
  checks; address lookups stop at 5 per sandbox and 50 a day. When DC's
  address service is slow, down or over the cap, the check says "The address
  couldn't be checked right now" and the BID admin can decline. Nothing is
  emailed, no contact email is asked for, and everything stays in the sandbox
  file. The eligibility prompt and its inputs are unchanged.
- **Live judge Home.** The tour now points to Merchant Applications (read-only),
  and the Employer dashboard step says employers are set up by Local Goods
  today, with self sign-up planned. README "What's next" says the same.
- No migration; no money, fraud prompt, eligibility prompt, AI input, eval
  data or lock change.

## 2026-11-14: One starting point for judges: Try it yourself, then the live demo

- **Landing page and judge Home.** With sandboxes on, the landing page has one
  primary button, "Try it yourself", and a small link under it: "Prefer to just
  look? Explore the live demo (read-only)". Judge Home opens with a "Try it
  yourself" card, then "Or explore the live demo" with what only the live demo
  has. With sandboxes off, nothing changes.
- **"For judges" box** on the sandbox start page and home, with "Exit to the
  live demo". Feedback asked for from inside a sandbox now explains that it is
  left from the live demo and offers Exit.
- **Clearer checklist.** The pay step says any participating merchant and how to
  see the sale as the merchant. Giving credits is described as an Employer (HR)
  step that links straight to the Give credits form; the employer page marks
  Jordan "The employee you'll pay" and lists him first, and his wallet says
  where credits come from when the balance is under $5.
- **Tidier role bar.** Just the five role buttons; the merchant list moved to
  "Viewing as <merchant> · Change merchant" in the merchant page header. The
  role-switch message sits below the sandbox bar instead of covering it.
- Views and wording only: no access rule, gate, magic link or money change; no
  migration.

## 2026-11-14: In a sandbox, the Merchant role follows where the money went (switched off)

- **Merchant opens where you last paid.** In a "Try it yourself" sandbox, the
  Merchant button opens the merchant where the sandbox's employee most
  recently paid (Farragut Grind until they've paid somewhere).
- **Pick any merchant** from a small list beside the Merchant button.
- **"See this as the merchant"** on the payment confirmation switches straight
  to that merchant, where the sale shows. Each merchant sees only its own sales.
- Sandbox only: it moves the sandbox's own merchant login between merchants in
  the sandbox's file, and never touches the live site's merchant logins. No
  migration ([ADR 0045 addendum](docs/adr/0045-try-it-yourself-sandboxes.md)).

## 2026-11-14: The sandbox's Buy credits uses the same card form as the live site (switched off)

- **Embedded Checkout in a sandbox.** With the sandbox Stripe account's
  publishable key set (`SANDBOX_STRIPE_PUBLISHABLE`, `pk_test_` only), Buy
  credits shows Stripe's card form inside our page, the same one the live
  purchase uses, on the separate sandbox test account. Recording on return is
  unchanged: once, only when paid with the expected amount, currency and
  details; no webhook.
- **Falls back** to Stripe's own page when that key is missing or wrong, or
  the card form can't load, and to simulated after that.
- **One test-card sentence:** "Use card 4242 4242 4242 4242 with any future
  expiry date (e.g. 12/34), any 3-digit CVC, any ZIP code and any name. No real money."
  Stripe's email field is filled in with a made-up address
  (employer@example.com), so nobody types their own.
- **The sandbox's Buy credits button says which it is:** "Buy credits (Stripe
  test mode, no real money)" when sandbox Stripe is on, "Buy credits
  (simulated, no real money)" when it's off or the sandbox has used its 10
  Checkouts.
- The live page keeps the live key, a sandbox page only ever gets the sandbox
  one, and the deploy check refuses the live key as the sandbox key. No
  migration ([ADR 0045 addendum](docs/adr/0045-try-it-yourself-sandboxes.md)).

## 2026-11-14: Stripe Checkout inside a sandbox, on a separate test account (switched off)

- **Buy credits can open real Stripe Checkout in a sandbox.** With
  `SANDBOX_STRIPE_ENABLED` on and a test key from a separate Stripe test
  account, the sandbox employer pays on Stripe's page with test card 4242
  4242 4242 4242. The same lines as the live purchase, including the employer
  platform fee line when it applies. No real money, and nothing reaches the
  live site's Stripe balance, reconciliation, solvency or sweeps.
- **No webhook.** Back from Stripe, the purchase is recorded in that sandbox
  only if Stripe says it is paid, for exactly the expected amount and
  currency, with this sandbox's and this purchase's details; once only.
  Anything else records nothing and says why.
- **Falls back to simulated** when it is off, the key is wrong, Stripe can't
  be reached or the sandbox has opened its 10 Checkouts. Refunds inside a
  sandbox stay simulated. No migration
  ([ADR 0045 addendum](docs/adr/0045-try-it-yourself-sandboxes.md)).

## 2026-11-14: "Try it yourself" sandboxes (switched off)

- **A private copy of the demo per visitor.** "Try it yourself" on the
  landing page and the judge Home (only while `SANDBOX_ENABLED` is on) makes
  an SQLite copy of the demo. A role bar switches between Employer (HR),
  Employee, Merchant, BID admin and Local Goods reviewer with one click, and a
  "Try this" checklist walks through buying, giving, paying, the payout, the
  impact and a held payment decided by a person.
- **Nothing touches the live site.** The live database is never written (a
  test watches it through the whole walkthrough), Stripe is never called,
  and live pages and commands never open a sandbox. Payments use the
  simulated path; credits still go through the real ledger, solvency and
  fraud code.
- **Limits:** 10 new per IP per hour, 1 per browser, 50 at once, 24 hours,
  $5,000 per purchase, 10 AI checks per sandbox and 100 a day (then held
  for review). Cleanup runs hourly. No migration
  ([ADR 0045](docs/adr/0045-try-it-yourself-sandboxes.md)).

## 2026-11-13: BID annual program fee, charged in Stripe test mode (switched off)

- **No free pilot year.** Every district, the Golden Triangle included, pays
  its tier fee from its program start date. Break-even is unchanged
  (DC-wide month 54); the Golden Triangle's first-year revenue in the base
  case goes from $25,886 to $30,886. Projection, not results.
- **Program Fee page** for the BID admin (`/bid-admin/program-fee`): the
  district's tier, the annual amount, this program year (paid, due, not
  started or not set) and the payment history. With
  `BID_PROGRAM_FEE_ENABLED` on in Stripe test mode, "Pay this year's program
  fee" opens Stripe Checkout at the tier's price; one payment per district
  per program year. Off by default: no button, no charge.
- The platform admin sets the district's member businesses and program
  start date, with a reason; every change is logged (who, when, old → new).
  The fee is never refunded in the app; a refund made in the Stripe
  dashboard is flagged by reconciliation.
- The fee is Local Goods' own money on the ledger's platform account:
  solvency, the operating sweep, reconciliation and Where the Money Is count
  it; customer funds are unchanged. One additive migration
  ([ADR 0044](docs/adr/0044-bid-program-fee-charged-no-pilot-year.md)).

## 2026-11-13: Laravel framework security update

- `laravel/framework` 13.33.0 → 13.42.0, with `laravel/prompts` 0.3.24 →
  0.3.27 (required by Composer; nothing else changed), for advisory
  PKSA-yxbx-3c9s-cjt9 / CVE-2026-128083 (low), "Task Output Injection -
  Concurrency Process". Local Goods doesn't use Laravel's Concurrency
  feature, so it was not exposed; the update clears the CI security audit.
  Tinker stays where it is until after judging. No code change.

## 2026-11-13: Revenue model update (projection and wording only)

- **Districts:** the one-time $2,500 start-up fee in the projection is
  replaced by an annual BID program fee by district size (Small $1,000,
  Medium $2,500, Large $5,000 a year). The Golden Triangle is Large and is
  free for its first year; other districts use Medium from their launch
  month. Planned, not charged in the app.
- **Merchants:** still no fee during the pilot; the page now says why a
  later fee waits until the program shows it brings them new sales.
- **Unspent credits:** a new line, "Unspent credits (estimate, not counted
  as revenue)", about 8% of credits issued, shown by year next to revenue
  and never counted in revenue, profit or the break-even month. The pages
  now say exactly what the product does with unspent credits (they don't
  expire; credits not yet given out can be refunded if the employer asks)
  and that Local Goods charges no dormancy fees.
- Base case: DC-wide break-even moves from month 56 to month 54. No fee
  code, ledger, Stripe or database change
  ([ADR 0043](docs/adr/0043-bid-program-fee-and-unspent-credit-estimate.md)).

## 2026-11-12: Employer platform fee switched on in Stripe test mode

- **Switched on on the live demo, in Stripe test mode: no real money**
  (`EMPLOYER_PLATFORM_FEE_ENABLED=true` in Beanstalk; unset it to switch
  off). The default stays off everywhere else.
- Every page that says whether the fee is on now reads the setting, so it
  is never out of date: the business model page and Where the Money Is
  say "switched on in Stripe test mode: no real money" when it is on and
  "built and tested; switched off during the pilot" when it is off. On
  the employer dashboard each fee amount says which money mode it is in.
- The demo activity generator's automatic credit purchase was tested with
  the fee on: right amount, one ledger line, reconciliation matches, and a
  refused payment passes the fee to the next purchase. No money code
  changed.

## 2026-11-12: Employer platform fee, built and tested but switched off

- **A monthly fee per participating employee**, the business model's
  $6.00 base figure, added once a month to an employer's first credit
  purchase as its own Checkout line and its own ledger line. Participating
  means the employee received credits the month before. Built and tested;
  switched off during the pilot (`EMPLOYER_PLATFORM_FEE_ENABLED`, unset =
  off), so nothing changes for anyone. It is Local Goods' revenue, never
  credits, and can't be refunded in this version
  ([ADR 0042](docs/adr/0042-employer-platform-fee-switched-off.md)).
- While it is off, the employer dashboard shows a "Planned platform fee
  (not charged during the pilot)" box, labelled "Projection, not results".
- One migration (five columns on credit purchases, all 0 or empty; nothing
  existing changes).

## 2026-11-11: What is deployed right now

- **`/version`** shows the commit (short and full) and build time of the
  running copy as JSON, or "unknown". Nothing else, never cached. The deploy
  zip now carries the two marker files it reads. Linked from the README and
  JUDGES.md.
- The security probe script reports a failed connection once ("could not
  connect") and its doc says why the raw check uses http.

## 2026-11-11: A "Coming next" page

- **`/coming-next`** draws four roadmap ideas as sketches: a Local Goods
  card in a phone wallet, delivery for Order to go, credits for residents, and
  AI suggesting merchants for delivery. Every card says "Concept, not built"
  and what it would take. It says plainly that we have not partnered with any
  delivery service. Linked from `/judge` and the README.

## 2026-11-10: Security headers and a Security & Trust page

- **Browser security headers** on every page (not the health check or the
  Stripe webhook): no content sniffing, no framing, a strict referrer policy,
  HTTPS-only for a year, and a Content Security Policy in report-only mode
  (it reports, blocks nothing).
- **`/security`** explains the real protections in plain language, with the
  file behind each one and a list of what is not done yet. Linked from the
  footer.
- **security.txt and SECURITY.md** say how to report a problem.
- **Dependabot** opens weekly update PRs, and CI now audits production
  JavaScript packages for high-severity problems.

## 2026-11-10: Demo Tools

- **"Try a suspicious redemption" moved off the wallet** to a new Demo Tools
  page in the employee's account menu. It does exactly what it did before.

## 2026-11-09: Blind adjudication retired

- **"Help check the AI" is gone from the judge home, the tour and the eval
  pages.** Nobody had voted, and every disagreement is now visible to everyone.
- **Old voting links show a calm "Voting has closed" page.** Personal contacts
  land there; their links are unchanged.
- **Nothing stored changed.** The platform admin can still read it all on a
  read-only page ([ADR 0041](docs/adr/0041-blind-adjudication-retired.md)).

## 2026-11-09: Platform admin Home survives live data

- **Home no longer crashes once demo activity has run that day.** The
  reconciliation card couldn't read the stored result.
- **A bad public judge link setting can't take Home down.** The card says
  "Not set" and the error is logged.
- **Production errors also go to the server's own log**, outside the app
  folder, so a deploy or rollback can't remove them.
- **New CI check:** signs in as the platform admin and loads Home with
  everything cached, as general protection.

## 2026-11-09: A public judge link people can find

- **"Look around (read-only)" on the landing page.** Logged-out visitors get
  a button to the public judge link, and the platform admin gets it on Home
  with a Copy button. It comes from `PUBLIC_JUDGE_URL` and is hidden unless
  that is a working uselocalgoods.com link to the public account. It ends
  with judging, like every reviewer link.
- **Safer now the link is public.** Reviewer pages tell search engines to
  stay out. Everyone on the link shares one account, so it can still send
  feedback but can no longer see or edit past feedback. Its greeting is now
  just "Welcome".

## 2026-11-08: Demo logins get realistic fictional addresses

- **The four demo logins move off `@example.com`.** The BID admin, employer
  admin, employee and merchant logins now use addresses at their fictional
  organisations; names don't change. `php artisan demo:update-emails` shows
  what it would do, and `--apply` makes the change: the email column on those
  four rows only. Judges, reviewers and the platform admin are never touched,
  and if any reviewer link differs afterwards the whole change is undone.
  Until it has run, deploys skip those logins instead of creating duplicates.

## 2026-11-08: No email ever goes to a demo account

- **A hard mail guard, before the demo logins get realistic addresses.**
  The demo accounts are moving to fictional organisations' .com addresses
  that someone else could own, so the mail layer now refuses any message to
  `meridianpolicygroup.com`, `farragutgrind.com` or
  `goldentriangle.uselocalgoods.com`, in every environment, production
  included. Only those exact domains: reviewers' own addresses and
  uselocalgoods.com itself are never blocked, and magic links (never
  emailed) work as before. `php artisan demo:check-mail-guard` shows it is on
  without sending anything.

## 2026-11-07: Names removed from the git history

- **The names removed from the code in October are now gone from every
  earlier commit too.** The four people the AI named and the five
  person-named candidates read "[name removed]" throughout the history.
  The current code didn't change (same tree hash), the merchant labels are
  byte-for-byte the same and were re-locked at their new commit, and the
  fraud eval lock didn't change at all. Commit hashes from Oct 14 on are new;
  [ADR 0039](docs/adr/0039-history-rewrite.md) maps old to new.

## 2026-11-06: A new address, uselocalgoods.com

- **Local Goods now lives at https://uselocalgoods.com.** The old address
  and www send you there, keeping the page you asked for, so old bookmarks
  and judge links keep working. Stripe's messages to us are never
  redirected ([ADR 0037](docs/adr/0037-custom-domain.md)).

## 2026-11-06: PHP requirement, Local Goods in one minute, and a history plan

- **Security patches for five Symfony packages** (10 advisories published
  Oct 28 to Nov 4). Patch releases only, nothing else changed. Our code
  doesn't use the affected parts, apart from one that production already
  guards against; [TRANSPARENCY.md](TRANSPARENCY.md#symfony-security-advisories-2026-11-06)
  lists each advisory and why. CI now fails on any known advisory.

- **The PHP requirement is now honest: 8.4.1 or later.** composer.json said
  8.3, but the locked Symfony packages need 8.4.1, so installing on 8.3
  failed. The requirement and the lock now agree, and CI checks that they
  stay that way. Judges don't need to install anything: the live site and
  the judge link are the way to review.
- **"Local Goods in one minute"** opens the README and the reviewer home
  page: what it is, who it's for and why to trust it, checked against the
  code.
- **Corrected:** the AI had named four real people in its merchant reasoning
  in October, not three as TRANSPARENCY said. All four were already removed.
- **A plan, not yet run,** for removing the redacted names from the git
  history ([runbook](docs/history-rewrite-runbook.md)).

## 2026-11-04: A grouped admin menu and a Home page for each admin

- **One menu, in groups that open and close.** The BID admin and platform admin
  sidebars now have Home, Reviews & Decisions, Money, Program, AI & Evaluation
  and (platform admin) People & Access. The row of shortcut links on the admin
  pages is gone; everything is in the menu.
- **A real Home.** The platform admin's Home shows what is waiting for a person,
  the solvency check, reconciliation, the demo activity generator and recent
  activity, each linking to its page. The BID admin has a smaller Home (signing
  in lands there; /bid-admin is still Fraud Review). Accounts moved to /admin/accounts.
- **Phones:** Home, two pages and a Menu button that opens the same groups.
- **Title Case** for menu items, and each page's title now matches its menu label.

## 2026-11-04: One Stripe purchase can't be claimed twice, and fewer lock clashes

- **Two redemptions at once can no longer claim the same Stripe-paid money.**
  The second could read how much of a purchase was left from before the first
  had claimed it, which left a payment stuck. Cleared redemptions and approvals
  now take their locks first.
- **One lock order everywhere** (employer, employee, purchases, then the rest),
  so a redemption, giving out credits and buying credits at the same moment
  queue the same way. In 60-second test runs on a local MySQL, deadlocks went
  from 14 and 365 to 0; those runs are evidence, not a guarantee, and TRANSPARENCY.md lists
  their limits. The AI check still happens before any lock.

## 2026-11-02: Refund approvals see a refund that just finished

- **A merchant can no longer be pushed below zero by two simulated refunds at
  once.** Approving a refund read what the shop was owed from a snapshot taken
  before it had waited for its locks, so it could miss another refund that had
  just finished. It now takes its locks first, the same fix employer refunds
  got. Simulated money only. New test on MySQL.

## 2026-11-02: Demo activity scheduler fix

- **The scheduler now actually runs on the live site.** Cron couldn't find
  `runuser` (it isn't on cron's PATH on Amazon Linux), so every
  minute failed and no demo activity happened. The wrapper now finds the
  user-switching command by its full path, falls back to `su` or `sudo`,
  and writes a clear "FAILED" line to `scheduler.log` (exit 1) if it can't
  switch user, so this can't fail silently again.

## 2026-11-01: Two separate Stripe accounts, customer funds and Local Goods Operating (ADR 0034)

- **Two real balances.** Employer money is held in the customer funds
  account (the Stripe platform balance), which may only pay merchants and
  refund employers. Local Goods' own money goes to a separate Stripe
  test-mode account, Local Goods Operating, which the platform admin
  creates once on Reconciliation. It has no bank account, so Stripe never
  pays it out.
- **Sweeps.** Money Local Goods has earned leaves customer funds only by a
  sweep: platform admin, a reason, Review then Confirm, recorded and never
  edited. It is reserved under the solvency guard before Stripe is asked,
  so a sweep of more than was earned is refused. Only money earned on
  Stripe-paid activity is swept with real test-mode money.
- **Reconciliation** matches every sweep to its Stripe transfer and checks
  Local Goods Operating's balance against the sweeps sent to it.
- **Shown where money moves.** Where the money is shows both accounts and
  their real Stripe balances side by side (staff only), where earned money
  came from, and the sweep history. The employer's Buy credits screen, its
  receipt rows and Stripe Checkout say the money is held in the customer
  funds account and never used for Local Goods' own expenses; merchant
  payout rows say which account paid them.
- **Checked against Stripe first.** Two one-off scripts in test mode
  confirmed an account with no bank account takes transfers (down to 1
  cent), its balance can be read, and Checkout shows our sentence.
- **Honest about what it isn't.** Still not a bank FBO or trust account;
  both accounts are controlled by Local Goods; legal advice not yet had.
- **A three-minute fee test, recorded.** On Oct 28 the merchant fee was on
  for three minutes on live to check it worked, and one sale was charged.
  We kept it as earned rather than build a new money path to return it,
  and say so in "What we chose not to build".

## 2026-10-30: Where the money is, and the solvency rule (ADR 0033)

- **Two kinds of money, never mixed.** Every ledger line is either customer
  funds held (a promise to pay: unspent employer credits, employee
  balances, money owed to merchants, anything held for a person) or
  operating funds (only what Local Goods has earned, nothing today).
  Unspent credits always remain the employer's money.
- **The solvency rule.** Money paid in, less what has been paid out and
  refunded, must cover every open promise, each account counted on its own;
  Stripe money out never above Stripe money in.
  `php artisan ledger:check-solvency` checks it at every moment of the
  ledger's history.
- **Enforced.** Every money operation we decide is checked at its end, and
  every Stripe transfer before it is sent; anything that would leave less
  money than promised is refused. The demo activity generator checks every
  tick and stops the day on a failure. The deploy records a check.
- **Two gaps it found, fixed first.**
  - A refund on a simulated sale that was already paid out now pulls the
    paid part back (simulated), instead of leaving the merchant below zero
    (reverses part of ADR 0028).
  - The seeded collusion ring no longer overdraws on some seed dates.
- **See it.** `/where-the-money-is` for reviewers and admins (judges see no
  operating funds figure), linked from reconciliation and the admin homes.

## 2026-10-29: Live demo activity in Stripe test mode (ADR 0032)

- **A generator for real, dated history.** Each weekday until judging it
  makes a small slice of lunch-weighted activity through the normal
  services: credits paid with Stripe's test card and confirmed by the
  webhook, allowances, orders to go and pay-in-person payments with menu
  items and tax, the real fraud check on each, Stripe test transfers, and
  about one refund request a week. Nothing is backdated.
- **A person still decides.** It never approves, denies or decides a refund.
  The admin homes, the corrections queue and the new page show what is
  waiting for a person and how long the oldest has waited.
- **Marked and limited.** A "Demo activity" marker on everything it made;
  test mode only; off by default (`DEMO_ACTIVITY_ENABLED`); daily caps;
  stops the day on repeated failures or reconciliation mismatches (a
  webhook up to 30 minutes late is not one); ends after judging.
- **Scheduling.** Cron on the instance runs Laravel's scheduler; the hook
  that installs it can never fail a deploy.
- **See it.** `/bid-admin/demo-activity` (read-only, judges too) and
  `php artisan demo-activity:status`.

## 2026-10-29: Never reset the live demo

- **Deploy checklist corrected.** It used to say to press Reset demo after
  a deploy. On the live site that would erase real examples made there (the
  in-person payment, menu orders with tax, the completed correction and any
  other live demo state), and in practice we always skipped it. The checklist
  in `CLAUDE.md` now says never to press Reset demo on live; it is for local
  use only.
- "We don't reset the live demo for convenience" is a new row in "What we
  chose not to build, and why" (README and Who does what).

## 2026-10-29: Judge feedback (Prof. Yoest)

- **Exact catch counts.** The README now says 17 of the 26 suspicious
  redemptions were caught and 17 of the 19 holds were truly suspicious.
  `FraudCatchCountsMatchLockTest` checks the README and `/eval` against the
  locked results.
- **Missed-fraud cap, proved.** The README's promise is stated more
  precisely and links to `MissedFraudLossCapTest`, which covers every way
  credits are spent and runs a concurrency case on MySQL in CI.
- **How the name check works.** New TRANSPARENCY.md section on what
  `MerchantOutputPrivacyTest` catches and misses.

## 2026-10-29: What we chose not to build, who we built for, and what keeps it safe

Words only: no money, prompt, eval, lock or migration change.

- **Three README sections** gather decisions already in the record:
  "What we chose not to build, and why", "Designed for the people in the
  transaction" and "Safety and privacy from the start", each linking to the
  decision record, test or code. The first table is also on the public
  Who does what page, linked from the landing page's Trust and AI section,
  which gains three short lines (initials only, neutral held wording,
  honesty labels on phones).
- **A decision recorded now:** we will not build a BID or employer
  initiation fee into the product. It is already a lever in the projection
  model, and a new money path adds risk before judging.

## 2026-10-28: Districts, partnerships and joining

- **The district boundary is a rule now.** The Golden Triangle BID
  boundary DC publishes is stored with its source and dates. A merchant is
  approved only if its address is inside it, and the employer's credits
  can be spent only at merchants approved and live in the district
  ([ADR 0031](docs/adr/0031-districts-partnerships-merchant-joining.md)).
- **District map** (public): the boundary drawn from that data with the
  demo merchants, and "Check an address", which asks DC's Master Address
  Repository and runs the same check as approval. The typed address is
  not stored.
- **BID partnership page**: exclusive or not, dates, revenue share (0 for
  now, display only), data terms and every change. A BID admin or
  the platform admin changes it in two steps. A district can have only one active exclusive
  partnership; the database refuses a second. The demo one is labelled
  as not an actual agreement.
- **Apply to join** (public, no account): independent shops apply and
  follow a private status link ("Step 3 of 5: waiting for BID approval").
  The BID admin's Applications queue shows where the shop is on the map
  and an AI suggestion; a person approves or declines with a reason.
  Approved shops sign in, set up Stripe payouts (test mode) and go live.
  The form says clearly it is a student prototype and what happens to the
  information; `applications:purge` deletes it.
- **Who does what** (public, linked from the landing page): the eight
  steps from applying to the BID's report, who handles each and what the
  BID does. The BID can download its district's aggregate data as a CSV.
- Two fictional demo merchants moved to blocks inside the boundary. The
  fraud and eligibility prompts, AI inputs, eval data and locks are
  unchanged.

## 2026-10-28: A business model, and what it could mean for the district

- **How Local Goods could pay for itself.** A month-by-month model for
  three ways to grow: the Golden Triangle only, DC-wide and a national
  rollout, each in a low, base and high case. Every number comes from an
  assumption with a source, or one labelled as something to check with
  customers ([ADR 0030](docs/adr/0030-business-model-projections.md)).
  Always labelled "Projection, not results".
- **Business model page** (reviewers and admins): the projected P&L,
  break-even and peak cash, "What it takes" for one district to break
  even, customer funds (never revenue), the assumptions with their
  sources, lessons from a 2013 prepaid-card model, and a CSV.
- **Impact projection page** (public): spending at independent merchants,
  visits and the average per merchant by scenario, with no fee or revenue
  figures. Linked from the landing page and the BID impact page.
- **Docs:** [docs/finance/MODEL.md](docs/finance/MODEL.md) explains the
  method and what customer discovery must check. The README has a short
  Business model section.
- Nothing about money changed: no ledger, Stripe, fee setting or AI
  change.

## 2026-10-24: A merchant fee, ready but at 0

- **How Local Goods would earn money.** A fee on each merchant sale is now
  a real setting: a percent plus an optional fixed amount, capped, set on
  the new **Fee settings** page. It charges nothing by default, and live
  and the demo stay that way
  ([ADR 0029](docs/adr/0029-merchant-fee-ready-but-at-zero.md)).
- **Careful changes.** Only the platform admin changes it, in two steps
  (review, then confirm), with a reason. Every change is logged with who
  and when, and applies to new redemptions only. The BID admin can look.
- **Built like a payments company.** Each redemption keeps the fee it was
  made with. The merchant's Stripe transfer is the sale less the fee, and
  the fee stays with the platform on its own ledger lines. A refund gives
  back its share of the fee, never more in total. Reconciliation checks it.
- **Merchants see it.** "Local Goods fee: none right now", and Sale / Local
  Goods fee / You receive on cleared sales, payouts, the pay code review
  and the CSV. Judges see no fee figures.
- **Cleared sales this month** on the merchant dashboard are now net of
  completed refunds (Sales, Refunds, Net), counted in the month the refund
  completed.
- The fraud AI never sees the fee.

## 2026-10-24: Refunds and corrections

- **Ask for a fix.** Employees can ask for a correction on a cleared
  redemption, merchants on a redemption ("Customer was charged wrongly") or
  a Stripe payout ("I wasn't paid"), and HR for unspent credits back
  ([ADR 0028](docs/adr/0028-refunds-and-corrections.md)). The answer, and
  the reason for it, shows on the item.
- **A person decides.** The new **Corrections** page lists every request
  with what is left and how it would be paid. The platform admin approves
  (by menu item, by amount, or the employer's amount) or rejects, always
  with a reason; the BID admin and judges can look. Failed Stripe steps are
  retried safely or closed.
- **Real Stripe actions.** A refund reverses that part of the merchant's
  Stripe transfer; unspent credits go back to the employer's card as Stripe
  refunds, newest payment first; a missed payout is sent through the
  existing payout path. The ledger lines are new append-only entries,
  written when Stripe's webhook confirms. Simulated money is corrected as
  simulated.
- **Never more than was paid,** across every refund, checked with the item
  locked; never more tax than was charged; idempotency keys on every call.
- **Reconciliation** matches every reversal and refund against Stripe and
  still says everything matches. **Tax collected** goes down in the month a
  taxed refund completes, and the merchant's CSV shows refund rows.
- **Spending is net of refunds.** The BID impact, participation, employer
  and landing pages take a completed refund off the dollars spent in the
  week and month it completed, and say "net of refunds" where one did.
- **Demo:** a completed partial refund (a cold brew and its tax) and a
  rejected request at Farragut Grind; the judge tour has a ninth step, "See
  how mistakes get fixed: open Corrections".

## 2026-10-24: DC sales tax shown at checkout

- **See the tax before you pay.** Ordering from a menu, each item shows its
  DC tax ("+ DC meals tax 10%" or "not taxed"), and the total reads
  subtotal, each tax line and the total, for example $5.75 + $0.58 =
  $6.33, in both Order to go and Pay in person
  ([ADR 0027](docs/adr/0027-dc-sales-tax-shown-at-redemption.md)). The
  confirmation, recent redemptions and the pay code show it too.
- **Typed-in amounts stay as typed.** An amount you type is the shop's own
  total, "Amount includes any tax charged by the shop."; no tax is added.
- **Merchants:** every redemption shows its subtotal and tax, the cashier's
  pay code check shows subtotal, tax and total before Confirm, a **Tax
  collected** card shows this month and last ("For your records. Your
  business files and remits DC sales tax; Local Goods does not."), and
  **Download all redemptions** gives a CSV with subtotal, tax and total.
  Each menu product has a tax category, with "Confirm this with your
  accountant."
- **Employers** see one line: "Credits that work like cash are generally
  taxable wages for employees. Confirm the treatment with your tax
  adviser."
- **Honest about the source.** Rates come from DC's Office of Tax and
  Revenue, checked on 2026-10-24, kept by date in `config/tax.php`, and
  saved on each redemption so a later change never rewrites a receipt.
  Older redemptions say "Tax not itemized (before tax display)". The AI,
  ledger rules, Stripe transfers and reconciliation are unchanged: they
  all use the total, as before.
- Smaller fixes: a held order's "Waiting for review" badge no longer
  pushes the merchant's list sideways on a phone, and the judges' sample
  of a checked pay code adds up.

## 2026-10-24: Built for phones first

- **Tables become cards on phones.** Below 640px every table (admin
  Accounts, reviewers, adjudication, reconciliation, participation, BID
  impact, both eval pages) shows one card per row: each value next to its
  column name, the row's name as the card's title. No more swiping
  sideways to find a column. Desktop keeps the same tables.
- **No more split words.** Emails and links break only after @ . / _ or
  -, never in the middle of a word ("butle / rf@c" is gone).
- **Easy to tap.** On phones every button, link on its own, dropdown,
  checkbox row and "Show as a table" is at least 44px tall, and Approve
  and Deny are two equal buttons with space between them.
- **iPhone-ready.** Nothing hides behind the bottom tab bar or the home
  indicator, the toast keeps clear of the notch, and no field is under
  16px, so iOS never zooms in while you type.
- **Charts work on touch.** Tapping a weekly bar on BID impact or the HR
  dashboard shows its week, like hovering does with a mouse.
- **The demo notice shows on phones too.** "Demonstration project. All
  businesses, people and transactions are fictional." was desktop-only in
  the signed-in pages; it is now at the bottom of every page at every
  width.
- Smaller fixes: the public header fits a 320px screen (logo mark on
  phones), titles and the landing headline scale smoothly, and the judge
  tour's descriptions use the card's full width.

## 2026-10-23: Pay in person with a pay code

- **Two ways to pay.** The wallet now has two tabs: **Order to go** (the
  same flow as before) and **Pay in person**
  ([ADR 0026](docs/adr/0026-pay-in-person-with-pay-codes.md)).
- **Pay in person:** pick the shop, type the amount or pick from its menu,
  and get a 6-character code (no 0/O or 1/I/L) with the amount and a
  10-minute countdown. The cashier types it on the merchant dashboard,
  sees the amount, the items and your initials, and presses **Confirm
  payment** or **Decline**. Your phone updates by itself within a few
  seconds.
- **Same checks as always:** confirming is an ordinary redemption: the
  balance is checked again, Redemption Fraud Detection scores it with
  exactly the same information, and only a cleared one becomes a Stripe
  test transfer. Nothing moves until the merchant confirms.
- **Safe codes:** one use, one shop, one amount; the same "Code not
  valid." for every wrong code; 5 wrong tries a minute and the shop waits;
  never logged or stored in plain text.
- **Cancel this payment:** if a held in-person payment is paid another
  way, the shop can cancel it on its dashboard (the employee's screen says
  so; they can't cancel it themselves). The credits come back, no money
  moves, and it shows as "Cancelled by merchant", not as a fraud denial.
- **To go or In person** is shown on receipts, both histories, Fraud
  review and reconciliation. The AI never sees it.
- The demo has one completed in-person payment, and the judge tour says
  how to try it.

## 2026-10-23: The Transit lines brand, everywhere

- **New look, light and dark.** Teal route lines, coral local stops and
  dark "night" panels replace the forest-and-cream Storefront look on every
  page. Pages follow the device's light/dark setting, and a small toggle
  in the header remembers a choice
  ([ADR 0025](docs/adr/0025-transit-lines-brand.md)).
- **Logo A, "The daily loop"** in every header and footer, plus a new
  favicon (simplified for 16px), app icons and a web app manifest. Footer
  tagline: "Reroute your lunch."
- **Fonts:** Overpass for headings, Atkinson Hyperlegible Next for text,
  with plain zeros in every number.
- **The route motif, sparingly:** a "Home, Desk, local stop, Home" line in
  the landing hero, a small route stop before section labels and a teal
  rail on the wallet's merchant cards.
- **Buttons show what they're doing:** pressed, loading (a spinner, still
  for anyone who asks for less motion, plus "Paying…" or "Saving…") and
  unavailable (grey, not see-through). Pressing twice sends once.
- **Less clutter:** an Account menu replaces the scattered account and
  log-out buttons; pages past five in the sidebar (four on the phone tab
  bar) go into More; judges get a real View as menu; phones get a Menu for
  the public site's section links.
- All honesty labels (demo data, Stripe test mode, not affiliated, the
  labelled 3x estimate, read-only notices, initials only) keep their exact
  wording.

## 2026-10-23: Brand directions to choose from (options only)

- **Three brand directions, nothing applied yet.** `docs/brand/directions.html`
  shows "Golden Triangle", "Transit lines" and "Storefront" side by side, each
  with two logo concepts (logo, favicon, app icon), light and dark palettes
  with every contrast ratio checked by `php docs/brand/check-contrast.php`,
  open-license fonts, and sample hero, buttons, merchant card, wallet,
  dropdown and demo label. The app's pages and styles are unchanged.

## 2026-10-23: Leading with the buy-local mission

- **New landing page story.** "You work here. Spend here." At 6 p.m.,
  downtown's workers head home and their spending goes with them; Local
  Goods gives employees credits that only work at independent local
  businesses. A short "commute-desk-commute loop" block names the problem
  without blaming anyone, and "Why it matters" puts the district first,
  then employers, merchants, employees and the BID.
- **The 3x line is back, labelled.** "Money spent at independent local
  businesses tends to recirculate roughly 3x more in the local economy than
  money spent at chains, an effect often called the local multiplier."
  It appears only in a dashed box with "Estimate from an outside study, not
  measured by Local Goods", the study's 52.3% and 15.8%, "Real results will
  be measured in a pilot" and the Civic Economics source: below the
  landing page cards, on the BID impact page and in the README. It is
  never in the hero and never says Local Goods creates it
  ([ADR 0024](docs/adr/0024-mission-framing-and-the-labelled-3x-line.md),
  replacing ADR 0017's no-3x rule).
- **Judge home** says "Why Local Goods exists" instead of "What Local Goods
  is", and the README opens with the same mission. Both say the AI
  functions assist human decisions and don't make them. Prototype, Stripe
  test mode and demo-data labels are unchanged.
- **Tests** now fail if "3x", "three times" or "multiplier" appears on a
  public page (signed out or as the public judge) or in a README or
  TRANSPARENCY section without the label and source; on "Local Goods
  delivers/creates 3x" or "guaranteed"; on fee, revenue or interchange
  figures; and if the old "What Local Goods is" heading comes back.
- No migration; no change to money, Stripe, the fraud prompt or eval data.

## 2026-10-22: Product menus at the demo merchants

- **Pick from a menu.** Each of the 8 fictional demo merchants has a short
  menu (4 to 8 products, downtown DC prices). On the wallet, an employee
  chooses a merchant, presses **Show menu**, picks quantities with − and +
  and sees the running total, then confirms. **Other amount** is still
  there for anything not listed, and works alone exactly as before.
- **Shown wherever the redemption appears**: the wallet, the merchant
  dashboard ("2× Latte, 1× Croissant"), Fraud review and the employer's
  returned-credit rows, employees by initials as before.
- **Priya can change her menu** at `/merchant/menu`: name, price,
  description, take a product off the menu or put it back, add one (up to
  12). Past redemptions keep the name and price they had. Judges see it
  read-only. Reset demo puts the original menus back.
- **Display only.** The amount is the total, and the money logic is
  unchanged. Redemption Fraud Detection sees exactly what it saw before;
  products are never sent to it (a test checks the AI's input is
  identical) ([ADR 0023](docs/adr/0023-product-menus-are-display-only.md)).
- **One migration** (two new tables, additive). Real DC businesses never
  get products.

## 2026-10-22: Every demo merchant can receive Stripe test transfers

- **Connect demo merchants to Stripe (test mode).** A new platform-admin
  button on `/admin/reconciliation`. It gives each fictional demo merchant
  that has no login a Stripe test account, so a cleared, Stripe-funded
  redemption at any of them becomes a test transfer to that merchant's own
  account, not only at Farragut Grind. Pressing it again creates nothing
  new. It refuses with live keys, and judges can't run it.
- **Honest about who set it up.** Stripe won't let a platform accept its
  terms for an Express account, so these are test accounts with no Stripe
  dashboard, filled in by Local Goods with Stripe's test values. Each one
  reads "Demo account set up by Local Goods in test mode". Real merchants,
  and any merchant with a login, still onboard themselves through Stripe's
  Express pages. Real DC businesses never get a Stripe account
  ([ADR 0022](docs/adr/0022-platform-set-up-stripe-accounts-for-demo-merchants.md)).
- **One migration** (`merchants.stripe_set_up_by_platform`, additive).
  Reset demo keeps these accounts, like Farragut Grind's.
- **No more timeouts.** The first version did all seven merchants in one
  request, about 49 seconds. That timed out on the live site (CloudFront
  waits 30 seconds) and locally. Now each press connects one merchant
  (about 7 seconds), and the page continues by itself, showing "3 of 7
  demo merchants connected, continuing…". Without JavaScript, press
  **Continue connecting**. A press cut off midway is finished by the next
  one with the same Stripe account, never a second one.

## 2026-10-21: Buy credits in one step

- **One step for HR.** Enter an amount and press **Buy credits**. In Stripe
  test mode, Stripe's card form opens right there in the Buy credits card
  (embedded Checkout); there is no separate "Request purchase", and no
  hunting for the purchase in the list. Without Stripe keys, the same press
  adds the credits at once (simulated, no real money).
- **Clear states.** While paying: the amount, the test card and Stripe's
  form. After paying: "Confirming with Stripe…", which updates by itself
  and turns into the green "$400.00 in credits added (Stripe test mode,
  MPG-…). Ready to give." **Cancel payment** says nothing was charged and
  offers **Try again** with the amount filled in. If the form can't start,
  it says why, also with Try again.
- **Money rules unchanged.** The ledger is still written only by Stripe's
  verified webhook, once; Stripe objects keep their environment labels;
  credits stay locked until paid; reconciliation still matches (checked
  against real Stripe test mode on 2026-10-21). A purchase is only
  cancelled once Stripe confirms its Checkout can't take a payment any
  more.
- **Platform fee, ready but off.** A `PLATFORM_FEE_PERCENT` setting,
  unset = no fee, and then nothing mentions fees. When it is set, HR sees
  "Credits $X + platform fee $Y = total $Z" before paying, the fee gets its
  own ledger line on a new platform account, and reconciliation includes
  it ([ADR 0021](docs/adr/0021-one-step-buy-credits-and-a-platform-fee-account.md)).
  It stays off.
- One migration (adds a fee column, default 0, and an empty platform marker
  on ledger lines; nothing existing changes).

## 2026-10-21: Clear confirmation after every action

- **One message at the top of the screen after every action**, so nobody
  has to open a history list to see whether it worked. Green with a ✓ when
  it worked, amber when something is still waiting (held for review,
  purchase still pending), and the warning color when nothing happened. It
  can be dismissed with × or Escape. Green and amber ones fade out after 8
  seconds, unless the device asks for reduced motion; errors stay.
- **Specific wording.** "$50.00 sent to J.R. They can spend it now.",
  "$500.00 in credits added (simulated, no real money). Ready to give.",
  "$8.00 at Farragut Grind held for a quick review: no money moves until a
  BID admin decides." Employees appear by initials only.
- **Approvals say where the money went.** "Stripe test transfer sent.", or
  that it's owed through Stripe because the merchant hasn't finished
  onboarding or the transfer couldn't be made yet, or "Now owed to the
  merchant (simulated, no money moved)." It never says "paid" unless a
  Stripe test transfer was sent.
- **Fixed:** after a redirect to a section further down a page (buying
  credits, giving credits), the message didn't get keyboard and screen
  reader focus in Chrome. Now it does.
- Display only: no change to money, the ledger, AI prompts or eval data.

## 2026-10-21: Merchant data is public business information only

- **No real people in the AI's reasoning.** Merchant Eligibility Matching had
  named a restaurateur and two chefs from memory, and described one café's
  founders. Those words are now "[name removed]" (or "local founders") in
  the review queue, the eval page and every eval file, each with a
  "redacted" note. Classifications, confidence and every result are
  unchanged. A new test fails if a merchant output names a person again.
- **No owner names anywhere.** The "DC license record" link no longer asks
  DC for the legal owner's name, and the map points file no longer lists
  license numbers.
- **219 candidates instead of 224.** Five whose names are a person's were
  removed. None was labeled, so the labels, the lock and the results are
  unchanged. Ordinary shop names like "Henry's Salon" stay.
- **Evidence links without tracking IDs.** Eight of Finn's evidence links had
  Finn's own Google ad-click IDs; they are stripped wherever the links are
  shown. The locked label file keeps them so the lock stays intact.
- Earlier versions remain in the public git history (see TRANSPARENCY.md).

## 2026-10-19: Shorter blind adjudication, in batches of 10

- **About 5 minutes instead of 15.** Each reviewer gets 10 cases (about 7
  disputed, 3 controls) in an order of their own. After submitting:
  "Thanks! Want to do 10 more?" It's optional, never repeats a case, and
  stops once they've seen all 32.
- **Balanced.** Each batch takes the cases with the fewest votes so far in
  the reviewer's group, so every case ends up with a similar number of
  votes. BID staff and contest judges are balanced separately from
  personal contacts.
- **Every batch counts,** even if the reviewer stops after one.
- **Results show their votes.** Each case and each figure says how many
  votes are behind it, and a case with fewer than 3 votes is marked "too
  few votes to call" ([ADR 0020](docs/adr/0020-adjudication-in-balanced-batches-of-10.md)).
- The published case set, what reviewers see, the opening question and
  every existing vote are unchanged. One new table (a migration).

## 2026-10-19: Personal contacts can help check the AI

- **A new reviewer type, "Personal contact (knows Finn)",** for friends,
  family and classmates. Each gets their own magic link on
  `/admin/reviewers` and votes blind on the same adjudication cases (one
  vote per case), after the same "seen the eval page before?" question.
- **Their votes are reported on their own.** The adjudication result on
  `/eval` and the admin page still counts only BID staff and contest
  judges. Personal contacts get a separate section, "Personal contacts
  (know Finn): not counted in the result above", with their own numbers.
  The two are never added together
  ([ADR 0019](docs/adr/0019-personal-contacts-vote-separately.md)).
- **Their link opens only the voting page** and the feedback button: no
  reviewer tour, no "view as", no eval or admin pages. Their names never
  appear on public or reviewer pages; admin pages show initials only.
- The published case set and existing votes are unchanged. The public
  judge link still can't vote.

## 2026-10-19: Security audit and test gaps

- **No secrets in the history.** Every commit on every branch was searched
  for keys and passwords; nothing real was found and no key needed
  rotating. The scan is a script that never prints what it finds, and CI
  now runs it on the full history.
- **Only CloudFront reaches the server.** Requests that skip CloudFront get
  "Forbidden" ([ADR 0018](docs/adr/0018-only-cloudfront-reaches-beanstalk.md)),
  with a Beanstalk setting to switch that off without a redeploy.
- **A deploy with unsafe settings stops** (debug on, not production,
  cookie not HTTPS-only, CloudFront secret missing), and production never
  shows a debug page.
- **Rate limits** on redeeming (each one is an AI call), the sign-in forms,
  Reset demo and the review buttons; each limit now counts on its own.
- **Tests:** the public judge account's view of every page, and the
  refusals in the money and AI code. They found no bugs there.

## 2026-10-19: Honest claims about Stripe and impact

- **Stripe:** the landing page and judge home no longer say payouts "come
  in a later build". They say what is true: payments and merchant payouts
  run on Stripe in test mode, real Stripe transactions, no real money.
- **No "3x" claim in the README.** The study figure is now the same
  labelled outside estimate as the impact page: Civic Economics / American
  Booksellers Association Indie Impact study, 52.3% against 15.8%
  recirculated locally, 2011–2012, 134 businesses in 10 U.S. communities,
  none in DC, not measured by Local Goods.
- **Tests** check every public page and the README for "3x", "three times"
  and "multiplier" claims, and that no public page calls Stripe missing or
  live. The fraud check's own "3x or more the usual amount" signal (one
  employee's spend against their usual) is not an economic claim and stays.

## 2026-10-19: Accessibility and UX pass

- **Checked every page** with keyboard only, at phone width (375px and
  320px) and with the axe accessibility checker; what ran, what was fixed
  and what wasn't tested (including: not tested with a screen reader) is
  in [docs/accessibility.md](docs/accessibility.md).
- **Forms:** every error is tied to its field, and after a form comes back
  focus starts on the first error or on the message saying what happened,
  so screen readers announce it. Buttons say what is happening while the
  next page loads ("Checking with Redemption Fraud Detection…") and can't
  be pressed twice.
- **Friendly error pages** for 403, 404, "page expired", "too many tries",
  500 and 503, each with a way back.
- **Phones:** wide tables scroll inside a box keyboard users can reach;
  nothing is wider than a 320px screen; focus no longer hides behind the
  bottom tab bar; merchant names no longer get cut off.
- **Less motion** for people who ask their system for it.
- **Empty states** everywhere, checked by a test that opens every page on
  an empty database.
- **Fixed:** `/admin/reviewers` crashed in a browser that had used a judge
  link; `/user/confirm-password` was a server error.
- **Wording:** the participation page says "Spent at independent
  merchants" instead of "Dollars recirculated" (ADR 0017 keeps
  "recirculation" for the outside estimate).
- **New tests** check labels, alt text, names, error wiring, scroll boxes,
  table captions and more on every page for every role.

## 2026-10-18: BID impact dashboard

- **BID impact page** (`/bid-admin/impact`, BID and platform admins;
  judges can look): dollars spent at independent merchants, merchants
  reached, employees participating (a count, never names), employers
  participating, and a weekly trend. All of it is read from the credit
  ledger, and every number has a "How we count this" note
  ([ADR 0017](docs/adr/0017-bid-impact-from-the-ledger.md)).
- **Agrees with HR.** Employer engagement is rolled up from each employer
  dashboard with the same definitions, so the BID and HR see the same
  numbers. Tests check the totals against the ledger.
- **No "3x" claim.** One boxed estimate, labelled "Estimate from an outside
  study, not measured by Local Goods", using Civic Economics' Indie Impact
  national summary (52.3% of independents' revenue recirculated locally,
  2011–2012, none of it in DC), with the source linked.
- **Landing page:** a strip of the demo's real ledger totals, labelled
  "Demo data: all people and transactions are fictional." No merchant
  names.
- **Clearer fraud signal label:** "Round number" now reads "Round amount (a
  multiple of $10, and at least $20)", exactly what the check does. The
  check itself, the AI prompt and the eval are unchanged.

## 2026-10-17: Redemption Fraud Detection gates Stripe transfers

- **One gate for all money.** A merchant is paid only for a redemption the
  AI cleared, or one a BID admin approved after the AI held it. Held,
  denied or unreviewed: no transfer, ever. If the AI check fails, the
  redemption is held and only a person can release it
  ([ADR 0016](docs/adr/0016-fraud-detection-gates-stripe-transfers.md)).
- **Approve or Deny with a reason.** Every decision on the fraud review
  page needs a short reason and records who, when and what the AI said.
  Deny asks why: suspected abuse sends the credit back to the employer;
  "no purchase happened" gives it back to the employee. "Rejected" is now
  "Denied" everywhere.
- **Never two transfers.** One Stripe idempotency key per redemption, one
  decision per redemption; double clicks and retries change nothing.
- **Audit trail on screen:** each redemption shows its path, e.g. "AI held
  (risk 88) → approved by BID admin S.T. → transferred tr_…", on the review
  page and on the merchant dashboard.
- **Run a collusion example** (BID and platform admins only): a fresh
  synthetic credit-to-cash redemption at Farragut Grind, checked by the
  real AI, result shown as it is. Judges don't see it.
- **Returned credit on the employer's Credits page.** Under "Ready to give":
  "Includes $X returned from N denied redemptions", and a "Returned credit"
  row for each suspected-abuse denial (redemption number, who decided,
  employee initials). Returned credit stays covered by the Stripe payment
  that funded it, so when it's given out and spent again it still
  transfers through Stripe.
- Reviewer decisions are stored apart from the eval and never change the
  `/eval` numbers. The fraud prompt, signals and eval data are unchanged.

## 2026-10-16: Stripe Connect in test mode

- **Employers pay through Stripe Checkout (test mode).** "Pay with Stripe
  (test mode)" replaces "Pay now" when Stripe keys are set, with the test
  card hint on the page (4000 0000 0000 0077). The purchase stays pending
  until Stripe's signed webhook confirms the payment; only then is the
  ledger entry written, once ([ADR 0015](docs/adr/0015-stripe-connect-test-mode-separate-charges-and-transfers.md)).
- **Merchants onboard with Stripe Express.** Priya can connect Farragut
  Grind from the merchant dashboard; status shows there and on the BID
  roster.
- **Cleared redemptions become Stripe transfers**, with the purchase's
  `transfer_group` and charge, but only Stripe-funded ones. Seeded and
  simulated money owed stays simulated and is never sent to Stripe; the
  merchant dashboard shows "Owed via Stripe test mode" and "Owed,
  simulated" separately. Held or rejected redemptions never transfer; a
  merchant who hasn't finished onboarding stays owed until they do.
- **Webhook** at `/stripe/webhook`: signature required, every event handled
  once, no session or CSRF, works behind CloudFront.
- **Reconciliation** for the platform admin: the ledger next to Stripe,
  every mismatch in plain English.
- **Each environment reconciles only its own Stripe objects.** Payments,
  transfers and connected accounts are tagged with the environment that
  made them, so local testing in a shared Stripe sandbox no longer shows up
  as production mismatches. Others are listed as "From another
  environment, not counted", and the webhook ignores their events.
- **Badges everywhere money moves:** "Stripe test mode" or "Simulated". With
  no keys the demo works exactly as before, labeled simulated. Judges see
  the badges and Stripe ids, never a button that pays or onboards.
- How and why: [docs/STRIPE.md](docs/STRIPE.md).

## 2026-10-15: The money loop on screen

- **Employer/HR dashboard** at `/employer`: "Your team got out into the
  neighborhood." This month's share of employees who redeemed, visits out of
  the office, local businesses visited and first-time visits, dollars spent
  locally, top categories and an eight-week trend (with a table view). Every
  number says how it is counted, and only cleared redemptions count.
- **Buying credits is locked until paid.** A purchase starts pending and
  writes nothing to the ledger; "Pay now (simulated, no real money)" marks it
  paid and is the only thing that adds the credits. Test-mode payments come
  in a later build ([ADR 0014](docs/adr/0014-employer-program-pending-purchases-and-initials.md)).
- **Giving credits** to one person or many at once, for the monthly allowance
  or an occasion (new-hire welcome, birthday, recognition award), all or
  nothing and within the monthly budget set in **Program setup**.
- **Wallet:** search and category filters over the participating merchants,
  a fuller confirmation screen (Approved or Under review, with a confirmation
  number), and full transaction history from the ledger. The fraud check and
  "Try a suspicious redemption" work exactly as before.
- **Merchant dashboard** at `/merchant`: owed now (cleared redemptions only),
  held ones shown as "waiting for review, not owed yet", redemptions received
  and payout history, marked "simulated until Stripe test mode".
- **BID participation** at `/bid-admin/participation`: employers, employees
  active, merchants, dollars recirculated and a merchant roster.
- **Initials only:** outside an employee's own wallet, people are shown as
  "H.M." (plus a staff number for HR), including on the fraud review. A test
  opens every page as every role and fails on any full name.
- **Judges:** the employer and merchant steps of the tour are live, read-only,
  with every write button switched off.

## 2026-10-15: Merchant eligibility prompt frozen, holdout measured

- **The AI is a triage tool: it screens out obvious chains and franchises, routes anything it can't verify to a person, and never approves a merchant on its own.** An AI "eligible" shows as "AI recommends eligible —
  confirm before approving". A decision can only be saved by a BID or
  platform admin, and a test proves no other code path writes one.
- **Prompt frozen as `458e8c2d`** after one dev-only change: answer
  independent only when sure of local ownership and five or fewer locations.
- **Holdout, run once:** 0 of 17 chains and franchises wrongly called eligible,
  15 of 17 called not eligible, 14 of 20 cases sent to a person. Agreement
  (17 of 20) equals the always-"not eligible" baseline, and it found 0 of 3
  independents. On dev it found 2 of 11 without web access. Web search is
  future work.
- **New triage measures and a category-disagreement note** in every merchant
  eval report.

## 2026-10-15: Merchant Eligibility Matching

- **The second AI function is built.** For a real candidate business, Claude
  sees only its name, address, category and license business activity, plus
  the independence rule word for word, and returns eligible yes/no, a
  classification, a 0–1 confidence and its reasoning. It has no web access,
  and every page that shows its reasoning says so. A failed or invalid answer
  becomes "undetermined" for a person, never a guess
  ([ADR 0013](docs/adr/0013-merchant-eligibility-matching.md)).
- **BID review queue** at `/bid-admin/merchants`: the BID admin approves,
  rejects or marks "needs research", with an optional note. Every decision is
  a new row in an append-only log with who and when. Approving never creates
  a merchant or a transaction. Judges see it read-only.
- **`php artisan merchant:eval`** measures it against the 60 locked labels.
  Dev and holdout are scored separately, and the holdout once per prompt
  version. It refuses to run if a label changed. Agreement is shown next to
  the always-"not eligible" baseline, with how many independent businesses
  the AI found and how many of its "eligible" calls were right. Results are at
  `/eval/merchants`, linked from `/eval` and the judge tour.
- **No real names on public pages:** logged-out visitors and the shared public
  judge account see totals only.
- **License business activity** for every candidate, from DC Open Data
  (`php artisan eligibility:fetch-activity`).

## 2026-10-15: Merchant labels locked

- **60 hand-labeled merchants** (40 dev, 20 holdout) in
  `data/merchant_labels.csv`: 14 independent, 46 not independent.
- **Locked before any AI run** in `data/merchant_labels_lock.json`: a
  SHA-256 per row and the labeling commit. `php artisan merchant:lock`
  writes it; CI fails if a labeled row changes, disappears or is added.

## 2026-10-14: Groundwork for Merchant Eligibility Matching

- **40 synthetic Meridian employees** (of 120 staff) and eight weeks of
  synthetic history at the fictional merchants, with monthly credit purchases,
  allowances on the 1st and simulated Friday payouts. Two collusion patterns
  are planted for a future check. Reset demo restores exactly this state.
- **Real merchant candidates:** 224 consumer-facing businesses (219 since
  2026-10-21, when 5 named after a person were removed) inside the
  Golden Triangle BID, from DC Open Data business licenses and the DC GIS
  boundary, each checked three ways to be inside it
  (`php artisan eligibility:build-candidates`). They are candidates only, not
  Local Goods participants, and never appear in the demo.
- **Label file** `data/merchant_labels.csv`: 60 candidates (40 dev, 20
  holdout) for Finn to label by hand before any AI run.

## 2026-10-14: Purchases, allocations and merchant payouts in the ledger

- **The employer side and the merchant side** are now in the same
  append-only ledger as the employee wallet: the employer buys credits, hands
  them to employees, and merchants are owed each redemption once it clears
  ([ADR 0012](docs/adr/0012-one-ledger-three-account-kinds.md)).
- **The fraud gate shows in the books:** a held redemption earns the merchant
  nothing until a person approves it.
- **Merchant payouts** can never exceed what the merchant is owed. Demo
  payouts are marked simulated, since Stripe Connect is not built yet.
- **Safe for live data:** the migration only adds columns, and a test proves
  every existing employee's balance is unchanged.

## 2026-10-14: Blind adjudication of the fraud eval

- **BID staff and contest judges check the disagreements.** Where Finn's label
  and the AI disagree, named BID and contest-judge reviewers vote, blind, on
  who was right ([ADR 0011](docs/adr/0011-blind-adjudication-of-eval-disagreements.md)).
- **Admin setup** at `/admin/adjudication`: the draft starts with every
  disputed case (all splits, grouped by split) plus as many random agreed cases
  as blind controls. Publishing locks it; changes need a new version.
- **"Help check the AI, about 15 minutes"** on the reviewer home page: one
  opening question ("Have you looked at the eval results page before today?"),
  then one case at a time with only the facts, a required reason, progress
  like "7 of 32", and Submit all.
- Voting is the only new write a reviewer can make. The public judge account,
  friends and other reviewer types can look but get 403 on voting.
- **"Independent check of the AI"** card for reviewers who can't vote (the
  public judge link, friends): what the blind check is, how many adjudicators
  have submitted so far, voting closes Nov 13, and a link to the adjudication
  section of `/eval`. A new guided-tour step points to it.
- **Results** on the admin page and in a separate section of `/eval`: per-case
  votes and majority, "sided with the AI in X, with Finn in Y, split in Z" for
  all adjudicators and for those who hadn't seen the eval page, agreement on
  control cases, and breakdowns by split and pattern. The headline and labels
  are unchanged.

## 2026-10-14: A bigger, locked fraud eval

- **50 new hand-labeled cases** (`holdout_3`, FE-41 to FE-90, 26 labeled
  suspicious), labeled one at a time before the AI saw any of them.
- **Locked:** [`data/fraud_eval_lock.json`](data/fraud_eval_lock.json) stores a
  SHA-256 of every holdout_3 row and the labeling commit. `fraud:eval` refuses
  to run if a locked row changes, and CI fails.
- The eval now reports **catch rate** and **hold precision** with 95% Wilson
  confidence intervals, and groups misses and false alarms by pattern tags
  computed from the facts only.
- **New headline**, same frozen prompt `8d5e1e70`: caught 17 of 26 suspicious
  cases; 17 of 19 holds were suspicious. The old "0 suspicious cases missed"
  was measured on only 4 suspicious cases and is no longer claimed.

## 2026-10-14: Magic links for reviewers

- **Reviewers never set a password.** Each one gets a personal magic link from
  `/admin/reviewers` that signs them straight into their read-only reviewer
  view. It works as often as needed until judging ends (`JUDGING_ENDS_AT`,
  default November 30, 2026, 11:59 PM Eastern); after that, or after Revoke or
  New link, it shows "This link has ended"
  ([ADR 0010](docs/adr/0010-magic-links-for-reviewers.md)).
- The token in the link sits after `#`, so it never appears in server logs.
  Only its hash is stored. The sign-in is rate-limited, can only ever open a
  reviewer (judge) account, and New link or Revoke ends open sessions on their
  next click.
- **Public judge access:** one shared, generic read-only reviewer for the
  README's "For judges" link. It is its own type in the feedback inbox, has
  tighter feedback limits, and can't approve or reject anything. The demo judge
  login it replaces no longer uses a password.
- Removed the "choose a password" page, the password section of `/account` for
  reviewers, and password logins for reviewers. Old invite links show the
  ended page.
- The platform admin's Accounts table has a Status column (Active / Revoked)
  and hides revoked accounts unless "Show revoked" is on.
- The old "Casey Brooks" demo judge is removed once: deleted if nothing points
  at it, otherwise left revoked. `demo:seed-accounts` never recreates it.

## 2026-10-13: HTTPS through CloudFront

- The live site is served over HTTPS by CloudFront
  ([ADR 0009](docs/adr/0009-https-through-cloudfront.md)). Every link,
  redirect and invite link uses the CloudFront address; the login cookie is
  only sent over HTTPS.
- Invite links are signed by path, so they still validate behind CloudFront.
  Links issued before this change need a "New link".
- Login rate limits count each real visitor, using the IP CloudFront reports,
  and only believe it from requests carrying CloudFront's secret header.

## 2026-10-12: Reviewer logins and in-app feedback

- **Invite reviewers** (platform admin, `/admin/reviewers`): enter a name,
  email and reviewer type to create a read-only login and get a link to copy.
  The link is signed, works once and expires in 7 days; the reviewer chooses
  their own password ([ADR 0008](docs/adr/0008-read-only-reviewers-with-single-use-invite-links.md)).
  New link, Revoke, and invited / first login / last seen times.
- **Read-only judges**, enforced by middleware and by policies. A test sends
  every write route as a judge and checks it gets 403 and nothing changes.
- **View as**: judges can look at the app as a BID admin, employer admin,
  employee or merchant, with a "This is read-only" banner and no Approve,
  Reject, Reset demo or Confirm redemption.
- **Judge landing page**: what Local Goods is, a numbered guided tour, and
  "What's new since your last visit" (changelog entries from
  `/admin/changelog` plus the reviewer's own feedback marked fixed).
- **Feedback button** on every signed-in page: rubric category, 1–5 rating,
  severity and comment, with the page address recorded automatically.
  Reviewers edit their own items at `/account`, where everyone can also change
  their password.
- **Feedback inbox** (`/admin/feedback`): filters, status, the commit that
  fixed it, average rating per rubric category, unread count in the sidebar.
- BID admin cards now label the AI's call and the person's call separately:
  "AI decision: hold (risk 82)" and "Final decision: approved by Sam Taylor
  on …".

## 2026-10-12: Logins and roles

- Log in with Laravel Fortify ([ADR 0007](docs/adr/0007-fortify-for-login-and-a-role-column.md)).
  There is no public sign-up: accounts are created by an admin. Logins are
  limited to five tries a minute. Without a mail service, the login page says
  to contact the admin to reset a password.
- Six roles, each with its own dashboard and menu: platform admin, BID admin,
  employer admin, employee, merchant and judge. The demo logins come from
  `php artisan demo:seed-accounts`, with passwords from `DEMO_PASSWORD_*`
  settings (never in the repo).
- The employee wallet moved to `/employee` and the BID admin view to
  `/bid-admin`, both behind login. Old `/demo` links go to Log in. The eval
  results stay public at `/eval`.
- Approve and Reject now record the signed-in BID admin, and only BID admins
  and the platform admin can use them; judges and other roles get 403.

## 2026-10-12: BID review of held redemptions

- Held redemptions on `/demo/bid-admin` now have **Approve** and **Reject**
  buttons. Approve spends the reserved credits; reject returns them to the
  employee. Each decision adds a ledger entry with who decided and when, and a
  redemption can't be decided twice.
- Landing page: the "person makes the final call" bullet now says held
  redemptions wait for BID review; the sample stats are replaced by one worked,
  labeled scenario (2,000 × $50 × 12 = $1.2M a year); the how-it-works
  connector runs exactly from step 1 to step 3.

## 2026-10-12: Brand system, landing page and app shell

- New visual identity: Fraunces headings and Public Sans body text, both
  self-hosted from npm (no font CDN), and forest/cream/amber theme tokens in
  `resources/css/app.css`. `ColorContrastTest` checks every approved
  text/background pair passes WCAG AA.
- Landing page rebuilt for employers: hero with Request a demo and Log in,
  how it works, audience cards (employers first), a Trust and AI section that
  quotes the saved eval headline, and impact figures clearly labeled as samples.
- Shared app shell (sidebar on desktop, bottom tab bar on mobile, signed-in
  name and role). The demo pages now use it; their behavior is unchanged.
- Empty employer `/dashboard` and a local-only `/styleguide`.

## 2026-10-11: Redemption Fraud Detection eval

- 30 synthetic redemptions, each labeled *normal* or *suspicious* by a person
  before the AI saw them ([`data/fraud_eval_cases.csv`](data/fraud_eval_cases.csv)).
- `php artisan fraud:eval` runs them through the production fraud check and
  reports agreement separately for dev and holdout cases. Replies are cached,
  so re-running an unchanged eval costs nothing.
- First run (`claude-opus-5-5`, prompt `e5bcf207`): **80% holdout, 85% dev**.
  See [the results](docs/evals/fraud-eval-results.md) and the
  `/demo/bid-admin/eval` page.
- Prompt change 1, based on dev case FE-18: hold a full-balance redemption at
  a merchant not visited in 30 days. Second run (prompt `8d5e1e70`): 90%
  holdout, 90% dev. The headline stays at 80% because the holdout results had
  already been seen when the prompt was changed.
- Ten new hand-labeled cases (`holdout_2`, FE-31 to FE-40), never seen while
  changing the prompt: 80% agreement with prompt `8d5e1e70`.
- **New headline:** 80% agreement on 10 unseen cases with the current prompt,
  and 0 suspicious cases missed. Every disagreement is a false alarm on the
  same pattern, which goes to human review. Runs 1 and 2 stay listed with
  their notes.

## 2026-10-11: Production database moves to Amazon RDS MySQL

- Production reads its MySQL connection from Beanstalk environment
  properties; local development and tests stay on SQLite.
- **Deploys no longer wipe data.** The deploy hook runs `migrate --force` and
  seeds the demo only if its tables are empty.
- Redemptions lock the employee's row so simultaneous redemptions can't
  overspend on MySQL.
- CI runs every push on both SQLite and MySQL.
- The database hook runs before PHP restarts and checks the DB_ settings
  first, so a mistyped setting stops the change instead of breaking the site.
- Decision record: [ADR 0006](docs/adr/0006-amazon-rds-mysql-in-production.md).

## 2026-10-11: CI and project documentation

- GitHub Actions CI runs the full test suite and front-end build on every push
  and pull request.
- [TRANSPARENCY.md](TRANSPARENCY.md) explains how AI is used in the product and
  how the app was built with Claude Code.
- Architecture decision records in [docs/adr/](docs/adr/).
- This changelog, and a README rewritten around the judging rubric.

## 2026-10-10: First working slice, live on Elastic Beanstalk

- **Redemption Fraud Detection.**
  - PHP calculates anonymous signals and sends them to Claude with a prompt
    file.
  - Claude returns a risk score, a clear/hold decision and a plain-English
    explanation.
  - A score of 70 or higher is always held.
  - Fails closed on any error.
- **Employee wallet** (`/demo/employee`): balance, history, a redeem form,
  and a one-click "suspicious redemption" demo that the AI holds.
- **BID admin view** (`/demo/bid-admin`): every redemption with its AI score,
  decision and explanation, plus a count of held redemptions.
- **Data model:** BID, employer, employees, merchants and an append-only
  credit ledger. Held redemptions keep their credits reserved.
- **Reset demo** button on the BID admin view, and in-page navigation between
  the demo views.
- Brand layout and landing page. The footer notes that all businesses are
  fictional.
- **Deployment fixes:**
  - a postdeploy hook that reseeds the demo database
  - SQLite moved into `storage/`
  - a fix for "database is locked" during redemptions
  - a fix for a 500 error on first deploy
  - nginx routing for Laravel
  - Laravel error logs included in Beanstalk log downloads
- `CLAUDE.md` project brief and a deploy-zip script.

## 2026-10-09: Deployment prep

- Week 2 deployment preparation and the live URL added to the README.

## 2026-10-02: Security housekeeping

- `.pem` and `.key` files ignored repo-wide.

## 2026-09-26: Week 1 skeleton

- Laravel application skeleton.
- Contest attribution in the README.

## 2026-09-21: Project start

- Project thesis: the problem, the two AI functions, the target users and the
  success criteria.
- `.gitignore` to keep secrets out of the repo.
