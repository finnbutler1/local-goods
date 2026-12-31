# Before real money

What Local Goods will add before it handles real money. Today it runs in Stripe **test mode** with fictional people, so none of this holds up the prototype. Agreed with the owner on 2026-12-28 (ADR 0057).

| What will be added | What it gives us | Size | Migration |
|---|---|---|---|
| Balance rules in the database itself: never below zero, one account per ledger line, lines never edited | A second check behind the app's own. It needs a database trigger, and a setting on the live database first, so it gets its own deploy | Medium | Yes |
| Encryption on every internal connection (CloudFront to the server, the server to the database), checked at each deploy | The same protection inside our network as outside it | Medium, mostly AWS settings | No |
| Two-step sign-in for merchants | The rule staff already have | Medium | Probably not |
| A background worker for payments and the AI check | A payment finishes even if the visitor's page closes | Large | Maybe |
| Faster balance checks, and reconciliation that reads any number of payments | Checks that keep up as the ledger grows | Medium | Maybe |
| A trial of repeated sends against Stripe's own test mode | Proof with Stripe's real timing, not only our fake Stripe | Small | No |
| Passing CI required before a change reaches `main`, with the browser tests in CI | Every change is checked the same way | Small | No |
| A second person confirms each shop, not the one who approved it, and a problem with its license always goes to Local Goods too (ADR 0058) | No one person can let a made-up shop in | Small | Maybe |
| A test by outside security professionals | Fresh eyes | Outside work, paid | No |
| Handling of returned bank payments | Needed before any bank debit is switched on | Large | Likely |

## Needs a lawyer's view first

Proposals and open questions. **Nothing here is built.** Until a lawyer has looked, credits stay where they are.

### Credits of someone who left and never signed in (proposed 2026-12-30, ADR 0061)

Today these credits stay in that person's wallet, and nobody can use them. The proposal covers only this case: marked as left, and never had a login.

1. HR marks the person as left. A 60-day wait starts. We email the address they were invited at, if there is one, and HR confirms it told them.
2. During the wait they can claim the credits through one invite, sent to a personal address.
3. If nobody claims them, the whole amount goes back to the employer's balance, to give again. It is not a card refund, and it never becomes Local Goods' money.

In the ledger, the first gift stays as it was: employer -$50, employee +$50. Two new lines, "Unclaimed gift returned", take it back: employee -$50, employer +$50. They add up to zero, so the total owed doesn't change.

It would need one more additive migration.

**For the lawyer:** does unclaimed-property law apply to a gift nobody ever signed in to use? Is 60 days enough, and is the notice enough? May it go back to the employer at all?

### Open questions

The FAQ and the Terms list these as "not decided yet", and promise nothing about them. Each needs a lawyer's review before real money.

- **Do credits ever expire?** Credits have no expiry date today. The rule for real money isn't decided.
- **What do unclaimed-property laws ask of us** for credits nobody uses, the case above included?
- **What happens to credits if an employer or Local Goods closes?**
- **Are the tax sentences right?** We say credits are generally taxable wages, and that this isn't tax advice.
- **May a payroll number stay** until its normal date (December 31 of the year after the person left) once they ask for their account to be deleted? (ADR 0065)

## Needs an accountant's view first

The tax tools (ADR 0065) are built, and say that no accountant has confirmed them. The eight questions are in
[ADR 0065](adr/0065-tax-tools-for-employers.md) and on the tax sheet. The first matters most: are credits wages when they are
given, as we count them, or when they are spent?

## Fine for now, looked at again when something changes

- **One server** holds the rate limits, the cache and the sandboxes. Look again before adding a second.
- **No web application firewall.** Look again with real traffic.
- **The audit log is protected by the app.** Look again when a second person has database access.
- **The fraud AI is measured, not perfect.** The dollar limits (ADR 0053) and a person's review stand behind it.
- **Console, DNS and email settings** can't be seen by a test, so they stay on the manual checklist.
