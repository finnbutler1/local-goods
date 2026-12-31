# Restoring the production database

The live database is the Amazon RDS MySQL instance `local-goods-db` (database
`local_goods`). This is how to get it back from a backup.

No endpoint, username or password belongs in this file. Read them in the AWS
console when you need them.

## The database's settings

Checked in the RDS console on 2026-12-18/19.

- Not publicly accessible.
- Deletion protection: enabled.
- Automated backups: kept **7 days** (raised from 1 after the AWS account moved to the paid plan).
- Point-in-time restore: available.
- Multi-AZ: off.

So point in time reaches back 7 days at most. A new instance should match the
first three; check them when you restore.

## Before you start

- **A restore never overwrites.** RDS builds a new instance next to the old one.
  Nothing changes for the live site until you change `DB_HOST`.
- **Keep the old instance** until the new one has been live and checked. Don't
  delete or edit it.
- **Everything after the restore time is lost.** See
  [What is lost](#what-is-lost).
- **Write down the time the problem started** (console times can be local or
  UTC: check which). You restore to just before it.
- If the demo activity generator is on (`DEMO_ACTIVITY_ENABLED` in Beanstalk),
  switch it off until the checks pass.
- The site has no maintenance switch. Until `DB_HOST` changes it keeps writing
  to the old database, and those writes won't be in the new one.

## 1. Restore to a new instance

Use point in time when you know when things went wrong. Use a snapshot when you
want a named moment, such as `before-<feature>` taken before a deploy.

**Point in time:** RDS → Databases → `local-goods-db` → Actions → **Restore to
point in time**. Pick a custom time just before the problem (or the latest
restorable time). It reaches back as far as the backups are kept (7 days).

**From a snapshot:** RDS → Snapshots → choose the snapshot → Actions →
**Restore snapshot**.

Either way:

- Give it a new name, for example `local-goods-db-restored-<date>`.
- Make these match the old instance (open its pages in another tab; don't trust
  the console's defaults): VPC, subnet group, **security group** (without it the
  app server can't connect), public access, instance class, parameter group,
  backup retention and deletion protection.
- Wait until it shows **Available**.

The sign-in comes with the data: the username and password are the source's. If
the password has changed since that moment and sign-in fails, set it on the new
instance with Modify.

## 2. Verify the copy, before switching

From the app server (Session Manager), connect to the **new** instance with a
MySQL client, with TLS on, and let it prompt for the password (never type it
into the command). Then:

```sql
SELECT COUNT(*) FROM users;
SELECT COUNT(*) FROM redemptions;
SELECT COUNT(*) FROM credit_ledger_entries;
SELECT COUNT(*) FROM organization_memberships;
SELECT MAX(created_at) FROM credit_ledger_entries;
```

Run the same on the old instance if it still answers, and compare. After a real
incident the two can differ: the copy should hold what existed at the restore
time, no more. An empty or far too small result means **stop**: don't switch.
(An empty database would be filled with demo data by the next step.)

The drill's results, for reference (they change as the site is used):

| Check | 2026-12-19 |
|---|---|
| `users` | 10 |
| `redemptions` | 579 |
| `credit_ledger_entries` | 1708 |
| `organization_memberships` | 5 |
| latest ledger entry | 2026-12-11 23:27:13 |

**Empty the old sign-in sessions on the copy**, before switching. They come back
with the data, so a login that was ended since (a logout, a changed password)
could work again (ADR 0049). On the **new** instance only:

```sql
DELETE FROM sessions;
```

Everyone signs in again. "Keep me signed in" also goes back to how it was at the
restore time: if an account was at risk, change its password again.

## 3. Point the app at the restored instance

If the copy is from before the app's own database logins were made, or before their
passwords changed, read [After restoring a snapshot](database-logins.md#after-restoring-a-snapshot) first.

1. In the new instance's page, copy its endpoint.
2. Elastic Beanstalk → the environment → Configuration → environment properties:
   change **`DB_HOST`** to it and apply. Change nothing else. Don't put the
   endpoint in any file in this repository.
3. Wait for green. A configuration change runs the deploy hook against the new
   database: it checks the settings, applies any migrations newer than the
   restore point, and updates the demo logins. If it fails, the site stays on the
   old database.

To go back, set `DB_HOST` to the old endpoint again. Anything written to the new
instance in between stays only there.

## 4. Check the live site

**Don't approve, pay out, sweep or refund anything yet** (see the next section).

1. Do the after-deploy checks: step 6 of the
   [deploy checklist](../../CLAUDE.md#deploy-checklist) (the site and redirects,
   each demo role, `/eval`, Where the Money Is, reconciliation). Never press
   Reset demo. Leave "Run a collusion example" until reconciliation is clean: it
   writes to the database.
2. Look at `/admin/reconciliation` and Stripe's Dashboard for anything dated
   after the restore time.
3. Run the counts above once more against the new instance.

## What is lost

Every database change after the restore time: purchases, allocations,
redemptions, decisions, payouts, accounts, invitations, applications, settings.
Sandboxes are not in this database.

**Outside systems don't roll back.** Stripe still has every payment, transfer and
refund, and emails already sent stay sent. So the ledger can be behind Stripe:

- **A payout or refund can be sent twice.** If the database forgot that one was
  made, approving or requesting it again creates a new record, and Local Goods
  may not recognise the earlier one (ADR 0048 protects a record that still
  exists). Compare with Stripe before anything that sends money.
- **A payment can be missing its credits.** For a purchase that is pending in the
  restored data but paid in Stripe, resend its `payment_intent.succeeded` event
  from the Stripe Dashboard. A purchase made wholly after the restore time has no
  record to match.
- A removal of access, a credit opt-out or a two-step sign-in change made after
  the restore time is undone. Check for these.

Don't write fixes into the ledger by hand. Record what differs and decide then.

## Drill

| Date | What was done | Result |
|---|---|---|
| 2026-12-19 | Point-in-time restore of `local-goods-db` to a new instance, `local-goods-restore-drill`; connected from the app server over TLS; compared row counts | Passed: every count above matched live exactly. The copy was deleted afterwards. |

**Time:** about **7 minutes** for the new instance to become available. A real
restore also needs the checks, the `DB_HOST` change and the after-switch checks;
the drill didn't switch the app over, so that part is not measured.

**Repeat the drill every 6 months. Next due: 2027-06-19.** Delete the drill copy
afterwards (it costs money while it runs) and add a row above. A drill never
changes `DB_HOST`.
