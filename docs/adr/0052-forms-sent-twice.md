# 0052. A form sent twice does its work once

**Status:** Accepted (Finn, 2026-12-25). Built and deployed (`0f2355c`, 2026-12-25). It extends the one-time key of
[0051](0051-money-changed-in-the-stripe-dashboard.md) (`request_key`) to the forms people use every day.

## Context

A double tap, a slow connection or a reload can send the same form twice. The button is disabled after
the first press, but only in the browser. `DoubleSubmitTest`, run before this change, showed:

- a $6.50 order made two orders, charged $13.00 and asked Redemption Fraud Detection twice;
- a $25 gift gave $50, and a $5 gift to 40 people gave it twice;
- a $100 credit purchase made two purchases;
- a second pay code cancelled the one already on the phone;
- a merchant's second press on Confirm said "Code not valid" about a payment that had worked.

`DoubleSubmitRecordsTest` showed the same for the rest: two applications, two emails for one contact reply,
two fraud checks for one collusion example, and an error in place of the decision that had just worked.

Purchase references were also worked out before the employer was locked, so two purchases at the same
moment could share one.

## Decision

**A one-time key in each form** (`<x-request-key>`), new every time the form is shown and signed with
`APP_KEY` for one action and one login (on a public form, one browser session). A missing, made-up or someone else's key is refused with one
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

**27 forms have a key** (`FormSubmissions::ROUTES`): the money ones, applications, contact messages and
replies, invites and New link, refund requests, sweeps, the collusion example, candidate decisions, menu
items, the roster, feedback and the changelog.

- **Emails** go out after the record is saved, and only from the request that saved it, so a repeat never
  sends a second one. A contact reply is saved as "not sent" first and marked sent afterwards.
- **An invite's link is shown once** and only its hash is kept. A repeat says "Invite already made; press
  New link if you didn't get the link."
- **An application's private link** is worked out from the form's key and `APP_KEY`, so a repeat shows the
  same link.

**A decision needs no key: the record is the key.** Held payments, refund requests and applications can be
decided once. The same person sending the same decision again, word for word, sees the first outcome; no
email is sent and Stripe is not asked anything. Anyone else, or any change, is told it was already decided.
Collect, Cover and Pay again (0051) keep their own key, which now also refuses changed details, and a
repeated Pay again never reaches Stripe.

**Public forms work without a session.** A visitor whose session expired, or whose browser blocks cookies,
gets the form back in the same response with everything they typed and a sentence saying why (`PublicForms`).
The second time it says cookies are blocked and gives our email address. If the first one had arrived, it
says so.

**`WriteRoutesDoneOnceTest` lists every address that writes.** Each has a key or a written reason why
sending it twice does no harm. A new one fails the build until someone decides.

## Limits

- A visitor who sends a form, loses the session and then sends the form shown again makes a second one:
  that is a new form, and the page says the first arrived.
- If the server stops after saving a contact reply and before emailing it, the inbox says "not sent" and the
  repeat does not email it. The admin writes it again.
- Two people deciding the same thing at once: the second is told it was already decided.

## What is stored

The key's SHA-256, whose form it was (account number, or a hash of a random value in the visitor's session), which form, the scrambled details, and the number of
the record it made. No names, amounts, codes or links. If an application is repeated while the first is still
being checked, its key is in an encrypted cookie for 10 minutes, so the waiting page can show the link.

## Rules this adds

- A form that creates a record or moves money gets `<x-request-key>`, a line in `FormSubmissions::ROUTES`, and
  `FormSubmissions::once()` in its controller. `finish()` goes last inside the transaction that saves the
  record, and every Stripe call after it.
- A new write route goes in `FormSubmissions::ROUTES` or, with its reason, in `WriteRoutesDoneOnceTest`; a new
  form with a key also goes in `Tests\Concerns\FillsRealForms`.
- A public form calls `PublicForms::lost()` before it validates.
- `FormKeyTest` reads each form from its real page. The key that `tests/TestCase.php` adds to other tests
  proves nothing about a form.
- `retention.form_submission_days` must stay far longer than `FormKey::MAX_AGE_SECONDS`.
