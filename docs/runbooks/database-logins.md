# The two database logins

Why there are two: [ADR 0064](../adr/0064-two-database-logins.md). No password, endpoint or master login name belongs in this file.

On the server, all four are `sudo /var/app/current/scripts/database-logins.sh` and one word:

| Word | What it does | Asks for |
|---|---|---|
| `create` | Makes `lg_app` and `lg_migrate`, or gives them a new password. Never changes the password of the login the website is using. | The master login, two new passwords (each twice) |
| `test` | Tries what each login may and may not do. Changes nothing. | `lg_app`'s password |
| `lock` | Locks `lg_migrate`, then checks that it is refused. | The master login |
| `unlock` | Unlocks `lg_migrate`, then checks that it signs in. | The master login |

A password is 24 to 64 letters, digits, `-` or `_`: other signs can be changed on the way through a console.

## A deploy with migrations

1. Take the snapshot `scripts/build-deploy-zip.sh` names.
2. On the server, run `unlock`. It says "lg_migrate is unlocked and signs in."
3. Upload the new version and wait for green.
4. On the server, run `lock`. It says "lg_migrate is locked."

If you forget step 2, the deploy stops before it migrates, and the site stays as it is. Unlock, then deploy again.
If you forget step 4, nothing breaks, but the protection is weaker until you lock it.

## Going back to the old login

In Beanstalk, set `DB_USERNAME` and `DB_PASSWORD` to the earlier login, in one change. An alert email says that the app
is using a login that can change tables: that is expected.

## After restoring a snapshot

The logins come back as they were at that moment.

- **From before the logins were made:** they aren't there. In the change that sets `DB_HOST`, also set `DB_USERNAME` and
  `DB_PASSWORD` to the master login. Then run `create`, `test` and `lock`, and set the two settings to `lg_app`.
- **From before a password changed:** the old password is the right one. Do the same.
