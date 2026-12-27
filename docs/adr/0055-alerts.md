# 0055. Alerts when something is wrong

**Status:** Accepted (Finn, 2026-12-26). Deployed in `56111fe` (2026-12-26). The addendum below is built, not deployed.

## Context

Finn learned that something was wrong only by opening a page. Most problems were already saved (`money_checks`,
`email_sends`, `redemptions.scored_by`, payouts, corrections). Three left nothing in the database: app errors, a
scheduler that stopped, and Stripe webhooks refused for a bad signature or because Stripe couldn't be read. `/up` never
reads the database, so it says "fine" while the database is down.

## Decision

**A request only writes a line to a local file.** App errors, refused webhooks and "a person must check" log lines each
add one short line. No database write, email or outside call happens there, and every failure is swallowed, so an alert
can't break a payment or a page. The file has a size limit.

**The scheduler does the rest.** `alerts:check` runs every five minutes. It reads that file and what is already saved. It
never calls Stripe or the AI and never writes to the ledger.

**One row per problem, two emails at most:** one when it starts, one when it has stayed clear for 30 minutes. Between
them it is only in the daily summary.

**The limit of 6 emails a day counts repeated app errors only.** An email about money or an outage is never held back.

**One summary a day,** from 8:00 AM in DC, whatever the clock change does. If that run is missed, it goes at the next
chance the same day. Its date is a unique key in the database, so it goes once.

**No false alarm after a deploy or restart.** The time the scheduler has been running without a gap is saved. "Daily Check
missing" waits until it has had time to catch up, and `/health` allows for a deploy or a server that has just started.

**Outside checks,** because the app can't report its own outage: UptimeRobot (free) reads `/health` every five minutes for
`site ok`, `scheduler ok` and `alert email ok`, and CloudWatch alarms email through SNS about the server and database.

**Error tracking stays in the app.** Sentry would cost nothing at first, but error messages, page addresses and possibly
database values would leave our systems.

**What an alert says:** a fixed sentence, a count, times and a link to an admin page. For an app error, also its type, file
and line, and route name. Never its message, which can hold database values, and never a name, address, amount, Stripe
id, key or card detail.

**How long it is kept.** Fixed problems and alert email records: one year. Error counts: 90 days. `alerts:purge` runs daily
and never removes an open problem, or its email's record (without that the problem would be emailed again).

**The database alarms** use limits from two weeks of the live database's graphs (free memory never under 140 MB). They
watch `CPUSurplusCreditBalance` (credits borrowed) instead of `CPUCreditBalance`: AWS clears the saved credits when a
database stops, so "under 100" would alarm for hours after every stop and start. Missing data keeps an alarm as it is, so
a restart alone doesn't alarm. Steps and numbers: `docs/runbooks/aws-alerts.md`.

**`/health` while the database is down** answers 503 within a few seconds: it has no session, uses its own connection and
gives up after 2 seconds. `/up` stays as it was, so a database problem never makes Beanstalk replace the server.

## What it doesn't do

- If Amazon accepts an email that never arrives, only the missing daily summary shows it.
- A difference with Stripe is confirmed fixed only by the next Daily Check.
- A crash while an urgent email is being sent can send it twice. That is better than losing it.

## Rules

- No fraud or eligibility AI prompt, input or code changes.
- An alert to exactly the address in `ALERT_EMAIL` skips the login rules below; nothing else does.
- Alerts are on only with `ALERT_EMAIL` set (Beanstalk only) and email on. Never in a sandbox.

## Addendum (Finn, 2026-12-27): the owner's address may also be a login

On live the address in `ALERT_EMAIL` also belonged to an old reviewer login. `Outbox` refuses reviewers, so no alert went,
and the Alerts page blamed the email service.

- **Alerts to exactly that address skip the reviewer, shared demo and removed-login rules,** because the site owner set it
  on the server. The format and blocked-domain checks stay. It is for alert emails only (urgent, fixed, summary, sample);
  every other email to such a login is still refused, and the login itself gains nothing.
- **The Alerts page gives the real reason:** the app refused the address (and why), or the email service refused it or
  didn't answer. Never the address. Rows from before this say only that something went wrong in the app.
- **`/health` says `alert email ok` only when the last alert really went.** Before the first one: `alert email not sent yet`.
- No migration: the new results (`refused`, `service_failed`) fit the existing column.
