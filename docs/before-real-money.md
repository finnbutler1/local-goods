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

## Fine for now, looked at again when something changes

- **One server** holds the rate limits, the cache and the sandboxes. Look again before adding a second.
- **No web application firewall.** Look again with real traffic.
- **The audit log is protected by the app.** Look again when a second person has database access.
- **The fraud AI is measured, not perfect.** The dollar limits (ADR 0053) and a person's review stand behind it.
- **Console, DNS and email settings** can't be seen by a test, so they stay on the manual checklist.
