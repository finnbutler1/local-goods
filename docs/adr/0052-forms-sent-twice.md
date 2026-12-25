# 0052. A form sent twice does its work once

**Status:** Accepted (Finn, 2026-12-25). Being built, not deployed: orders, pay codes, gifts and credit
purchases are done; the other forms follow. It extends the one-time key of
[0051](0051-money-changed-in-the-stripe-dashboard.md) (`request_key`) to the forms people use every day.

## Context

A double tap, a slow connection or a reload can send the same form twice. The button is disabled after
the first press, but only in the browser. `DoubleSubmitTest`, run before this change, showed:

- a $6.50 order made two orders, charged $13.00 and asked Redemption Fraud Detection twice;
- a $25 gift gave $50, and a $5 gift to 40 people gave it twice;
- a $100 credit purchase made two purchases;
- a second pay code cancelled the one already on the phone;
- a merchant's second press on Confirm said "Code not valid" about a payment that had worked.

Purchase references were also worked out before the employer was locked, so two purchases at the same
moment could share one.

## Decision

**A one-time key in each form** (`<x-request-key>`), new every time the form is shown and signed with
`APP_KEY` for one action and one login. A missing, made-up or someone else's key is refused with one
general message, and the answers are kept.

**One row per key in `form_submissions`, enforced by a unique index.** The row is added and committed
before any work starts, so of two requests at the same moment only one does the work.

- **Repeat, first one done:** the first one's result, worked out from its record by the same code
  (`FormResults`). A held order still says held; once decided, it says what was decided.
- **Same key, other details:** refused. The details are compared by an HMAC made with `APP_KEY`, since a
  plain hash of a merchant and an amount could be guessed.
- **First one refused or failed:** its row is removed, so the same form can be sent again.
- **Two freshly opened forms:** two keys, so two identical orders on purpose both go through.

**"Done" is saved in the same transaction as the record**, as its last step. There is never one without
the other, and every form locks in the same order: employer, employee, purchases, then this row.

**A repeat never waits.** While the first is still working, a repeat goes at once to a "still being
checked" page that looks again every 3 seconds. No transaction is open during the fraud check.

**After 2 minutes the first attempt counts as dead** (the slowest fraud check takes about 41 seconds), and
a repeat takes over. If the first was only slow, its "done" no longer fits, so its transaction saves
nothing. It can't have made anything at Stripe: every Stripe call comes after that transaction. If the
server dies after saving but before paying the merchant, the payout stays owed and is sent by the normal
retry ([0048](0048-unclear-stripe-answers.md)).

**Rows are kept 30 days; an unused key works for 24 hours.** So a page whose row has been purged is long
past its last use, even if its owner never signed out.

**A merchant's Confirm needs no key:** the pay code is the key. The code and its payment are now tied
together in one transaction, and a second press shows the payment it made.

**Purchases are numbered under the employer lock.** `purchases:check-references` (read-only) lists any older
purchases that share a reference.

## What is stored

The key's SHA-256, whose form it was (account number), which form, the scrambled details, and the number of
the record it made. No names, amounts, codes or links.

## Rules this adds

- A form that creates or moves money gets `<x-request-key>`, a line in `FormSubmissions::ROUTES`, and
  `FormSubmissions::once()` in its controller. `finish()` goes last inside the transaction that saves the
  record, and every Stripe call after it.
- `FormKeyTest` reads each form from its real page. The key that `tests/TestCase.php` adds to other tests
  proves nothing about a form.
- `retention.form_submission_days` must stay far longer than `FormKey::MAX_AGE_SECONDS`.
