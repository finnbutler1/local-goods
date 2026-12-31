# 0065. Tax tools for employers: we estimate and explain, never handle the tax

**Status:** Accepted (Finn, 2026-12-31). No accountant has confirmed the questions at the end.

## Context

Employers hesitated because credits are generally taxable wages. HR couldn't see what a gift would really cost, and payroll
got a list of gifts with nothing to say that the money was already given.

## Decision

An HR admin can see what a gift costs before giving it, and can hand payroll exactly what it needs. **Local Goods never
collects, holds, files or pays anyone's tax**, and no estimate changes what we charge. The ledger, Stripe and both AIs are
unchanged. Payroll tax is kept apart from the DC sales tax that shops charge (ADR 0027, `config/tax.php`).

### The estimate

- `config/payroll_tax.php` holds the federal rates, one block a year, read from IRS Publications 15, 15-A and 15-B themselves,
  with links and the day they were checked. `App\Support\PayrollTax` is the only reader. Admin Home says when a check is due.
- A $50 gift costs about $53.83 if the tax comes out of the employee's pay, or about $76.51 if the employer covers it
  (gross-up). HR can type its own state or other rate.
- Every estimate says "Estimate, not tax advice", and what it leaves out: unemployment tax, DC Paid Family Leave, state tax,
  the Social Security limit, and the extra 0.9% Medicare tax above $200,000.
- Credits count as wages **when given**. That is one setting, and unconfirmed. "Spent" is refused: payroll would need the days
  each person spent, and HR never sees those.

### Who covers the tax

One required choice for each batch, nothing chosen in advance. It is recorded for payroll only.

| How credits are given | The choice |
|---|---|
| Give Credits | HR chooses |
| Repeat Last Month | Last month's choice, for HR to confirm; none if it was mixed or not recorded |
| Demo activity, and Try it yourself's sample gifts | The employee |
| The live demo's seeded gifts, and gifts from before this | Empty: "Not recorded" |
| Buildings | Never asked, always empty |

### What payroll gets

- **The payroll file** has a column that says what to do: "Already given as credits. Add to taxable wages; don't pay this
  amount again in cash." For a gross-up: "Add both the credits and the extra pay to taxable wages. The extra pay goes to the
  employee's taxes. Don't pay either one out in cash."
- **Corrections** only grow (`payroll_corrections`): a changed choice, a gift given by mistake, a repayment made outside Local
  Goods, or a cancellation of one of these. Each is dated the DC day it is recorded, so a file already handed over never
  changes. None of them moves credits.
- **The year-end summary** shows what is true today: credits given, who covers the tax, and repayments, each in its own column.
  It says that it is not the W-2 amount.
- **The tax sheet** is one page for the accountant, with the open questions.
- We don't say the file works with any payroll service, because none of their own documents show that it does.

### Payroll numbers

Optional, typed by HR, unique among an employer's current people and checked under a lock. If a former employee holds the
number, HR confirms. Nine digits are refused: that looks like a Social Security number. The number is cleared after December 31
of the year after the person left or lost access, by `payroll-numbers:purge` (daily, prints a count, has a dry run) or sooner by HR.

### Someone who leaves, or asks to be deleted

Gifts, choices, corrections and the year-end row stay for 7 years, because the employer still needs that year's totals. HR can
still record corrections. Account deletion isn't built. When it is, it must mark the person as left first, and show the gifts as
"Former employee · #014". When a 7-year purge is built, corrections go before gifts.

### Privacy

Only the employer's HR admins see any of this, in initials and staff numbers. No tax page shows spending, a balance or a shop.
There is nowhere to type a note, so nobody can put a salary or a Social Security number in one. Residents and building managers
never see these pages. Employees read that tax may come out of their pay, with no amount and no date.

### One migration that only adds

`2027_01_04_000001_add_payroll_tax_records`: four empty columns and one empty table. No existing row changes and older code
reads none of it.

## Questions nobody has answered yet

For an accountant (they are on the tax sheet too):

1. Are credits wages when they are given, or when they are spent?
2. Are they a cash equivalent? Publication 15-B names gift cards, not credits like these.
3. How should payroll enter credits already given, and the extra pay in a gross-up?
4. A gift in late December that goes through payroll in January: which year's W-2?
5. What if there isn't enough regular pay to take the tax from, or the person has left?
6. What if credits come back after a payment isn't approved, or are never spent?
7. When can the employer deduct the cost?
8. Which DC, Maryland and Virginia taxes apply?

For a lawyer: may a payroll number stay until its normal date after someone asks for their account to be deleted?
