# 0057. Money rules checked in more places

**Status:** Accepted (Finn, 2026-12-28). Built, not deployed.

## Context

The money rules were checked in the app's main paths. This decision adds a second check in places where one stood alone.

## Decision

### A message from Stripe is "already handled" only if that message was saved

- `StripeWebhookHandler` answers "already handled" only when the event's own id is in `stripe_events`.
- If anything else in the message clashes with a saved record, nothing is saved. It is tried once more at once, which
  settles two requests that met by chance. If it still clashes, Stripe gets a 503 and sends the message again later.
- **It doesn't hold up other messages.** Stripe sends each one separately, and each has its own transaction.
- **It is an urgent alert from the first time** (`StripeMessageStuck`), not after Stripe has given up. Each stuck message
  is its own problem with its own email: another message arriving never marks it fixed. It is fixed when that message is
  recorded, or when a later Daily Check has read everything in Stripe and found nothing wrong.
- The alert names the message by a scrambled code, never by Stripe's id.

### A page waits for Stripe for a limited time

- One try takes at most 20 seconds, 5 of them to connect, with one more try as before. The library's own limits were 80
  and 30.
- Running out of time means "unknown", never "refused", so ADR 0048 applies: the row keeps its key, and Stripe is asked
  what it has before anything is sent again.

### The database takes a one-time line only once

- Some ledger lines can only ever be written once for their record: a sale, what it earned, its fee, a decision on it, a
  payout, a purchase and its fees, a gift, a sweep, a program fee. A unique rule on the type and that record
  (`once_ref`, a worked-out column) makes the database refuse a second one.
- The same for a payout's Stripe transfer id and its send key.
- Lines that may properly repeat (refunds, reversals, refund holds, money Stripe took back) are not on the list. Two
  partial refunds of one sale still work.
- **Every place that writes a type on the list was checked first.** Each writes it in the transaction that creates the
  record, or after changing a row that can only change once (pending to paid, held to decided, owed to sent). A gift to
  many employees makes one gift record each. A payout that failed writes no line until it is sent. A payment made again
  after a reversal has a payout row of its own.
- The migration only adds. It looks for repeats first and stops, changing nothing, if it finds one; a person decides.
- **Rolling back** is redeploying the version before: it never reads or writes the new column, and writes each of these
  lines once, so the rules can stay. A new one-time type needs its own migration.

### Refunds of one sale never add up to more than the sale, in the ledger itself

- `CreditLedger::refundRedemption` adds up the refunds already written for the sale and refuses one that would go past
  it. `CorrectionLimits` still says so first, with a clearer sentence.
- When Stripe has already moved the money, the line is written as it happened and a person gets an urgent alert.

### The deploy check only accepts the AI model that was tested

- The published results of both AI functions are for one model, `fraud.evaluated_model`. The deploy check passes when
  `ANTHROPIC_MODEL` is missing (the default is that model) and refuses any other value, including a blank one.
- Another model needs its own test on unseen cases first.

### Two payments at the same moment are tested with two real connections

- `MysqlBalanceRaceTest`: two orders, or an order and a pay code, with credits for one. One goes through, the other is
  refused, and the balance never goes below zero. With the lock removed in a scratch copy, half of the cases fail.

### No test contacts a real outside service

- The main suite and the browser tests send every outside call to a small stand-in on the same computer. It refuses the
  call and names the service, and the test fails, even when the app handled the refusal quietly.
- The one exception is a browser test of Stripe's card form that a person starts with their own sandbox test keys.

### No inline styles on web pages

The enforced content policy no longer allows inline styles. A style comes from our own CSS files, or from a `<style>` tag with the page's one-time code (none is used today). A script may still change `element.style`, as the feedback button does.

- **What moved:** the logo's colors, the bars in the charts (employer, impact, projection, business model), the height of the card form's loading skeleton, and the styleguide's color squares are classes now. The bar sizes (2% to 100%) and the colors are listed in `app.css`, because a page picks them only when it is made.
- **Emails keep theirs:** mail apps ignore CSS files.
- **Off switch:** `CSP_STRICT_STYLES=false` in Beanstalk allows inline styles again and only reports them; everything else stays enforced. `CSP_ENFORCE=false` still switches the whole policy to report-only. Beanstalk only, never in a deploy file or seeder.
- **Tests:** `ContentSecurityPolicyTest` opens every page as every role and reads every view; `SecurityHeadersTest` covers the header and both switches; every browser test fails if the policy blocks anything.

## Consequences

- A new one-time ledger type needs its own migration (`once_ref`).
- A new page can't use `style=""`; a size known only at run time goes in `app.css`'s list.
- What waits until real money is in [before-real-money.md](../before-real-money.md).
