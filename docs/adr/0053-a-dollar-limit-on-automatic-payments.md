# 0053. A dollar limit on payments no person looked at

**Status:** Accepted (Finn, 2026-12-25). Built. Step 1, the count, is deployed (`2440d07`, 2026-12-25); the rest
is not deployed.

## Context

Redemption Fraud Detection can clear a payment by itself, and the money then goes to the merchant through Stripe. No
dollar amount stopped it: the most one wrong answer could cost was everything the employee had. The AI judges how a
payment looks, and collusion can look ordinary (the planted patterns do, one payment at a time).

Only one place clears a payment without a person: `RedemptionService::redeem`. Orders to go, pay in person, the
collusion example and demo activity all go through it.

### What it would have changed on live

`payments:limit-preview` (read-only, step 1), run on live by Finn before the amounts were final:

| | |
|---|---|
| Payments the AI cleared | 126 |
| Would have waited at $50 and $75 | 9 (7.1%) |
| Most on one day | 2 |

**These come from demo spending**, made by the demo activity generator and by people trying the site. They say how the
rule would treat that, not how often real employees would wait.

## Decision

After the AI answers, code checks two limits. Both include tax.

- **One payment:** more than **$50.00** waits for a person. Exactly $50.00 can clear.
- **One employee in any 24 hours:** more than **$75.00** waits. Exactly $75.00 can clear.

The 24 hours are rolling, not a calendar day. The total is this payment plus what the same employee paid without a
person looking, at every shop and for both ways of paying. So two shops, or one order to go and one payment in person,
share one total. A refund frees no room. A payment a person decided, or one still waiting, uses none.

**It only makes things stricter.** It never clears a payment the AI held. A missing or invalid limit makes every
payment wait.

**The AI isn't told.** Its prompt, inputs, signals and eval data are unchanged (`FraudInputPaymentLimitTest`). Its own
answer is stored as it gave it, next to the limits, the 24-hour total and why the payment waits.

**Checked under the employee's lock**, in the transaction that records the payment. Of two payments at the same moment,
the second sees the first (`MysqlPaymentLimitRaceTest`, `SqlitePaymentLimitRaceTest`).

**Checked again before Stripe.** `TransferGate` compares the amount and total with the limits saved on the payment. Over
either one, only a person's Approve opens it.

**A waiting payment's credits stay set aside.** They can't be spent elsewhere. Only a person's No gives them back.

**Payment Limits page, platform admin only.** Review, then confirm, always with a reason. Raising either limit asks for
the password every time; lowering doesn't. With no valid limit, setting one is a raise. Each limit is at most $500, so a
typing slip can't switch the rule off. Every change is a new row in `payment_limit_changes`, never edited or deleted, and
Reset demo keeps them. BID admins see the current limits on Fraud Review.

**New payments only.** Payments cleared before this keep their clearance, and any still owed are still sent.

**What each person reads.** The people who decide see the limit apart from the AI's own answer: "AI cleared (risk 12) →
over the $50.00 automatic limit". The employee and the shop read that larger payments wait for a person, with no fraud
words and no dollar limit, so neither screen shows how to stay under it. The employee is told before paying too.
Judges see the reason without the figures (`PaymentLimitWordingTest`).

**A merchant never sees the AI's score.** Its path starts "Cleared by the automatic check" or "Held by the automatic
check" (`Redemption::merchantTrail`). Before this, the merchant dashboard showed it.

**Demo activity** makes at most one payment a day over a limit, and none while three or more payments wait, and skips the rest with a reason, so waiting payments
don't pile up. The payment planned as unusual keeps that place if it is over the limit itself. The page counts payments
only the limit stopped apart from those the AI held, so the AI gets no credit for them. Demo activity still stops while
more than five payments wait for a person. The collusion example says which of the two stopped it.

## What it doesn't do

- It doesn't catch collusion. It caps what one employee can move without a person looking.
- Several employees together each have their own $75.
- Someone can stay just under the limits, day after day.

## Migration

`2026_12_26_000001_add_payment_limits` only adds: one table with its first row ($50 and $75), and four empty columns on
`redemptions`. It needs an RDS snapshot first.

## Rules

- Only `RedemptionService` records a payment, and only through `AutomaticPaymentLimit` (`PaymentLimitTest` scans `app/`).
- Only `PaymentLimitSettings::change` changes a limit.
- Never pass a limit, the 24-hour total or why a payment waits to signals or the AI.
- A test about something else that clears large payments calls `highPaymentLimits()` itself.
