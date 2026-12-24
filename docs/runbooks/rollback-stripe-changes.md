# Rolling back after the Stripe changes release (ADR 0051)

Use this if the live site must go back to the version before ADR 0051.

**Rolling back means redeploying the older version. The database stays as it is.**

## Never

- **Never run `migrate:rollback` on live** (or `migrate:fresh`, `migrate:reset`,
  `migrate:refresh` or `db:wipe`). It would delete the new tables and the record
  of which Stripe movements are already booked.
- Never delete rows from the new tables or the ledger.

The older code ignores the new tables and its new ledger lines leave the new
columns empty, so they are safe to leave.

## While rolled back

Keep it short: hours, not weeks.

- **No refunds, dispute replies or transfer reversals in the Stripe Dashboard.**
  The older code ignores refunds and disputes, and books a partial reversal as
  the whole transfer. If a dispute has a deadline, redeploy the new code first.
- **"Not balanced" on Where the Money Is is expected** if the new code had
  booked anything. The older code doesn't know the new kinds of ledger line.
  That difference can also hide a real shortfall, so don't rely on the check.
- **Employers with an open shortfall are no longer paused.** Don't approve
  their refunds.
- The daily money check doesn't run.
- **A Pay again that wasn't sent yet stays owed.** The older code finds no sale on
  that payout, so it refuses to send it and may show it as "Not sent yet, still
  owed". The merchant's page may count the amount as owed twice until then; that is
  only the page. Don't pay it by hand in Stripe: once the new version is back, Retry owed
  transfers on Reconciliation sends that same payment, once. A payout reversed in
  Stripe can't be paid again until then.
- **Sales made while payments were blocked stay unsent.** The older code never sends
  them, and shows them as "simulated" on the merchant's page. They are still owed.
- **The older code gives free, simulated credits if a Stripe key is missing.** Check
  before rolling back that all three Stripe settings are in the Beanstalk console.

## Steps

1. Write down the time, and anything listed on Stripe Changes.
2. In Elastic Beanstalk, deploy the earlier application version.
3. Run `scripts/mark-deployed.sh --rollback <commit> "reason"`.
4. Check the site as in the deploy checklist in `CLAUDE.md`, step 6.

## Going forward again

1. Deploy the new version. Its migration has already run, so it won't run again.
2. On Stripe Changes, under "Not in our records yet", look for refunds, disputes and reversals made meanwhile.
3. Press **Record from Stripe** for each one missed. Each Stripe movement is
   booked once, so pressing it for one already booked changes nothing.
4. A reversal the older code booked is not booked again. If its amount was
   wrong, it is flagged. Run `stripe:check-reversals` (read-only) to see each
   difference and the correcting line it proposes. `stripe:check-refunds` does
   the same for refunds the older code ignored, and
   `stripe:check-app-refunds` for the app's own refunds that failed late. Decide what to do; never
   edit the ledger.
5. Run the solvency check on Where the Money Is, and check Admin Home the next
   day for a finished daily check.

If data itself is damaged, this is not the right page: see
[database-restore.md](database-restore.md).
