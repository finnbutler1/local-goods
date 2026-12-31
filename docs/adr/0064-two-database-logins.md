# 0064. Two database logins: one for the app, one for migrations

**Status:** Accepted (Finn, 2026-12-30).

## Context

The website and the scheduler only read and write rows. Changing tables is a job for migrations, which run only in a
deploy. One login for both gives the website rights it never needs.

## Decision

| Login | May do, on the app's database only | Used by |
|---|---|---|
| `lg_app` | SELECT, INSERT, UPDATE, DELETE | The website, the scheduler, the seeding step of a deploy |
| `lg_migrate` | The same, plus CREATE, ALTER, DROP, INDEX, REFERENCES | A deploy, only if there are new migrations |

1. Both must use TLS. `DatabaseRights::APP` and `MIGRATE` are the one list of their rights.
2. **The deploy** first asks, as the app's login, whether there are new migrations. Only then it reads `lg_migrate`'s
   password from Parameter Store and gives it to two commands: one checks that the login works and may change tables, the
   other migrates. MySQL can't undo half a migration, so the question comes first. With no stored password, the app's
   login migrates if it may.
3. **`lg_migrate` stays locked** except during a deploy with migrations. The server can read Parameter Store, so a stored
   password alone would not keep the two apart.
4. **`scripts/database-logins.sh`** makes, tests, locks and unlocks them, by hand on the server. Passwords are typed at a
   hidden prompt.
5. **`database:check-connection`** and the Alerts page say whether the app's login can change tables.
6. **An alert** opens if the app, having used the limited login, runs on one that can change tables.
7. **The MySQL CI job runs every test as `lg_app`.** Migrations, and tests that change a table themselves, go through
   `lg_migrate` (`Tests\Support\DatabaseLoginConnection`). A feature that needs more rights fails there.

## What it doesn't do

It limits what a mistake or an attack in the app can do to the database. `lg_app` can still read and change every row,
and someone who takes over the whole server, while `lg_migrate` is unlocked, can use both.

## Consequences

- A deploy with migrations has two more steps: unlock, and lock again.
- A restored snapshot has the logins and passwords of its own moment (`docs/runbooks/database-logins.md`).
