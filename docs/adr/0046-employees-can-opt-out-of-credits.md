# 0046. Employees can stop receiving credits

**Status:** Accepted, implemented (2026-12-08). Not deployed.

## Context

A perk should be something an employee can say no to. Some people don't want
an employer-funded allowance (personal, tax or workplace reasons), and they
shouldn't have to explain why. HR still needs to know not to try, and the
server must make sure nobody gives credits to someone who said no, whatever
path the gift takes.

Every allocation in the code goes through `CreditLedger::allocate` (directly
from the seeders, or through `allocateMany` from the employer dashboard and the
live demo activity generator). Before this change, `allocate` locked the
employer row but not the employee row.

## Decision

- **Stored:** `employees.credits_opted_out_at` (nullable; empty = receives
  credits) and an append-only `credit_opt_out_changes` log (employee, which way,
  the login that made it, when). No reason column. Migration
  `2026_12_09_000001_add_credit_opt_out_to_employees`, additive only.
- **One place changes it:** `App\Services\CreditOptOut::stop()` / `start()`,
  in a transaction that locks the employee row; the same choice twice writes
  nothing.
- **Enforced in the ledger:** `allocateMany` locks the employer, then the chosen
  employees in id order, and refuses the whole gift if any of them opted out;
  `allocate` locks the employee after the employer and refuses too. The
  refusal is `App\Exceptions\EmployeeOptedOut` (an `InvalidArgumentException`),
  so nothing is written and the dashboard shows its message on the employee
  field. Lock order stays employer, employee, then everything else.
- **"Everyone enrolled"** means everyone who receives credits: opted-out
  employees are left out and the page says how many. Choosing one directly
  is refused (their option and checkbox are disabled; the server refuses a
  hand-made request).
- **The demo activity generator** leaves opted-out employees out of monthly
  allowances and recognition awards, so one opt-out never fails a batch or
  stops the day.
- **Screens:** `/account/credits` ("Receiving credits", routes
  `employee.credits` / `employee.credits.update`, in the employee's Account
  menu, linked from Your account and, while opted out, from the wallet).
  Stopping uses the shared confirmation (`Confirmations::stopReceivingCredits`);
  starting again doesn't ask. HR sees "Opted out" by initials and staff number
  only. Judges see the page read-only (`BlockJudgeWrites` refuses the POST).
  Allowed in sandboxes (`SandboxRoutes::ALLOWED`).
- **Unchanged:** existing balances and spending, the payroll report, the fraud
  AI's input, and the employer platform fee rule. `ParticipatingEmployees`
  counts employees who received credits in the previous month, so an
  opted-out employee who received nothing isn't counted; one who received
  credits earlier in a month and then opted out is counted for that month.

## Consequences

- The choice is demo data like the rest of `employees`: both tables are in
  `DemoResetter::DEMO_TABLES`, and the log is in `EMPTY_AFTER_SEED`.
- The shared demo employee login can't stop or start receiving credits on the
  live site, the same rule as its password (`DemoLogins::mayChangeCreditSetting`):
  the page shows the setting with "Not available on the shared demo account —
  try it in Try it yourself", and the server refuses the POST with nothing
  changed. Inside a sandbox it works fully, so visitors can still try it.
- Tests: `CreditOptOutTest`, `MysqlCreditOptOutLockTest`,
  `CreditOptOutDemoActivityTest`, `SandboxCreditOptOutTest`,
  `FraudInputCreditOptOutTest`, `CreditOptOutMigrationSafetyTest`.
