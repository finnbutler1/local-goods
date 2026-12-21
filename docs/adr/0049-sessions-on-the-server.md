# 0049. Sessions are records on the server, so old logins can be ended

**Status:** Accepted, implemented (2026-12-20). Deployed in `1dc19af` (2026-12-21) and checked on live (Finn, 2026-12-21: demo logins sign in and out, Try it yourself works, the email test arrived, and an old session cookie replayed after logout lands on the sign-in page). No migration.

Replaces "in production sessions are cookies" in [0045](0045-try-it-yourself-sandboxes.md), and the
earlier rejection of "sign out of other devices" (2026-11-02).

## Context

The live site kept the whole session in an encrypted cookie. The server had nothing to delete, so a
copied cookie kept working after logout and after a password change (internal audit, HIGH).

## Decision

`SESSION_DRIVER=database` and `SESSION_ENCRYPT=true` on the live site. The `sessions` table was
already there. The deploy check refuses anything else.

Both are also set in the Beanstalk console (since 2026-12-21), which wins over `.ebextensions`. The
first deploy needed that: the console had `SESSION_DRIVER=file`, and the deploy check ran against
the old values, so it refused them before the new `.ebextensions` could apply.

- **Logout** deletes that one session's record. Other people on a shared demo login stay signed in.
- **Password change, two-step sign-in turned on or off, "Log out of all other devices"**
  (`App\Services\Auth\UserSessions::endOthers`): every record of that login goes, "Keep me signed
  in" cookies stop working, and this browser carries on under a new session id. The new id matters:
  a copied cookie names the same session as the browser it came from.
- **Password reset, `auth:disable-two-step --apply`, and a deploy that replaces a login's password**
  (`endAll`): every session ends.
- **"Log out of all other devices"** asks for the password each time, five tries a minute, and is
  refused for the shared demo logins and judges.
- **The record** (`App\Services\Auth\SessionRecords`) holds no IP address or browser string: nothing
  uses them. Its contents are encrypted, because new invite and judge links pass through the session
  for one page and would otherwise be readable in the database and its backups.
- **Sandbox sessions** are in the same table, with no user id. Sandbox logins have their own ids,
  which overlap the live ones.

## Alternative not chosen

A version number on each user, checked on every request and raised on logout. Cheaper per page, but
logout would end every session of that account, so one visitor leaving a shared demo login would sign
out all the others. It also needs a migration, which puts every open sandbox out of date.

## Consequences

- One read and one write to the database per page, signed out or not. Public pages now need the
  database too.
- Everyone is signed out once at the deploy, and once more after a rollback, except people with
  "Keep me signed in".
- After a database restore, empty the `sessions` table, or logins ended since could work again
  (`docs/runbooks/database-restore.md`).
- A background check (the merchant sale pop-up in another tab) that is being answered at the very
  moment the session id changes can put the old id back in the browser. That person has to sign in
  again. The old id stays dead.
- Proved by `EndedSessionsTest` (replays copied cookies; the replay tests fail with cookie sessions)
  and `tests/e2e/ended-sessions.spec.mjs`.
