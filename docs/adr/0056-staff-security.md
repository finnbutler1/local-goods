# 0056. Staff security: required two-step sign-in, an audit log, timeouts and the password again

**Status:** Accepted (Finn, 2026-12-27). Built, not deployed. One additive migration.

## Context

Staff accounts (platform admin, BID admin, HR admin) can move money, change limits and fees, and give access. Two-step
sign-in was optional. A staff sign-in lasted as long as anyone else's. Decisions about money were saved with their own
records, but invites, sign-ins, two-step changes and downloads left little or nothing, and no page showed them together.

## Decision

### Two-step sign-in is required for staff

- **Platform admin, BID admin and HR admin.** Employees and merchants may use it and needn't: they can't change money or
  access for anyone else. `RequiredTwoStep` decides, `RequireTwoStepSignIn` checks every request.
- **Every staff session must have given a code.** The session keeps a stamp of who gave it. No stamp: sign in again.
- **New and existing staff who haven't set it up see one setup page.** Nothing else opens until it is done, except help,
  Privacy, Terms, Contact and log out. Nobody is locked out.
- **"Move to a new phone"** replaces "turn it off" for staff. It needs the password and a code, then goes back to setup.
- **New recovery codes need the password and a current code or an unused recovery code,** for everyone who uses two-step.
  They cancel the old ones.
- **There is no switch.** A switch would itself be a way around it.

**Who doesn't need it, and why that is no way around it:**

| Who | Only while |
|---|---|
| Shared demo logins | every access they have is to a fictional demo organization, and never as platform admin. Otherwise they are signed out and refused |
| Judge links | they open a read-only reviewer, which can hold no membership |
| Sandboxes | inside the sandbox's own sign-in and database file |

### Signed out after 30 minutes, and 12 hours at most

- **30 minutes without activity, for all staff,** shared demo logins too. **12 hours after signing in, however active.**
  The times are in `config/staff_session.php` and no environment setting changes them.
- Opening a page, typing, clicking and scrolling are activity. What a page asks for in the background isn't. The page
  tells the server at most once a minute that someone is there, never what they do.
- **A warning two minutes before.** For the 30 minutes it offers "Stay logged in"; for the 12 hours it can't.
- **A half-filled form is never lost and never stored.** The page is covered and stays open. After signing in again in
  another tab the same person, for the same organization, carries on. Anyone else leaves it covered.
- **The server decides,** whatever the page does. Without JavaScript, a form sent too late changes nothing and the
  sign-in page says so.
- "Keep me logged in" doesn't work for staff: it would start a new 12 hours by itself.
- Employees, merchants, judges and sandboxes are unchanged.

### The password again before the riskiest actions

Sweep, Collect, Cover, Pay again, approving a correction, changing the merchant fee, inviting a BID admin, a platform
admin removing a staff member's access, a new public judge link, and raising a payment limit (as before). It is asked in
the same box as the last "are you sure?". Wrong passwords share one limit of 5 a minute per account. Sandbox logins have
no password and aren't asked.

### The audit log

- **One table, `admin_audit_events`, and one page, `/admin/audit-log`,** for the platform admin only. BID admins don't
  see it: the shared demo BID login would make it public. Each line stores its district, so a view could come later.
- **It holds** the time, account number and role, the action, which record, and a few fixed details. **Never** a password,
  code, key, link, card or bank detail, name, email, IP address or typed text. `AuditAction::fields()` lists the only
  details each action may carry, and `AuditLog` refuses the rest. Reasons stay with the decision.
- **Money, settings and access:** the line is saved in the same transaction. No line, no change.
  **Passwords, two-step and sign-ins:** a line that can't be saved is reported and the person carries on, so the log can't
  lock anyone out.
- **It only grows.** The model refuses edits and deletes, and a test reads the code for any other way. The one delete is
  `audit-log:purge`: staff sign-ins, failed tries and downloads after 12 months. Everything else is kept 7 years.
- It starts empty. No old lines are made up.

### Alerts (adds to ADR 0055)

One email, never limited, when a platform admin's two-step sign-in is turned off, when new recovery codes are made for
one, and when a platform admin is added. They are events, not faults, so no "Fixed" email. They are read from the audit
log. Platform admin access that appears in the table with no line in the log (not given by the app) is told too. Each says
what to do if it wasn't you, and gives an audit log line or account number, never a name or address.

## If a phone is lost

`docs/runbooks/staff-lockout.md`, tested end to end by `StaffLockoutRecoveryTest`.

## What it doesn't do

- Someone with direct access to the database can change the audit log.
- Someone for whom two-step is optional can turn it off with the password alone.
- A page left open shows what was on it until its timer covers it.
- A sign-out by the timer has a line only if the browser came back or its page was still open.

## At the deploy

- Staff who already use two-step sign in once more, because older sessions have no stamp.
- Staff who don't use it yet land on the setup page.
- Rolling back is redeploying the older version. It ignores the new table. Two-step that was set up keeps working.
