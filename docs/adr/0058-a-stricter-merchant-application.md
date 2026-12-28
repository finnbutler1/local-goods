# 0058. A stricter merchant application

**Status:** Accepted (Finn, 2026-12-28). Steps 1 to 4 of 7 are built. Not deployed, and not to be deployed before step 7,
which updates Privacy, Terms and the Security page.

## Context

An application asked for a name, an address, a category, an email and a free-text answer. One person decided from that.
Nothing checked a licence, the independence rule wasn't asked point by point, duplicates weren't shown, and a shop went
live as soon as Stripe could pay it.

## The Stripe trial

**Question:** after a shop fills in Stripe's own form, can Local Goods read the business name it registered there? We hoped
to compare it with the application automatically.

**Result (Finn, 2026-12-28, Stripe sandbox): no, for a company and for a sole trader.** Both throwaway accounts were
deleted. It fits Stripe's documentation: when Stripe collects an account's details, the platform can't read them.

**Setup note:** the sandbox first needed its Connect platform profile set to "separate charges and transfers". Without it
Stripe refuses to make accounts. The script (`scripts/stripe-trial-business-name.php`) says so.

**So:** no automatic comparison, no column for Stripe's name, and no watching for a change of name at Stripe. A person
checks instead.

## Decision

### The form

- It asks for the trading name, legal name, DC business licence number (or "I don't have it with me"), address, category,
  the applicant's name and role, business email and phone, and four questions from the independence rule.
- The applicant signs: "I may act for this business, and these answers are true." We save the name, role, time, wording
  version and exact answers. Old wordings are never edited, and a correction needs a new signature.
- It says not to enter Social Security numbers, tax IDs or bank details. A nine-digit licence number is refused, because
  it looks like one.
- Before a decision the shop can correct its answers. The application then goes back to the start of the checks. After a
  decline it can apply again with the form filled in, and the reviewer sees the earlier decision.

### Automatic checks

- Address, licence, the licence's address and name, independence answers, duplicates and email. Each says passed, failed or
  not checked, with a short reason code and the time.
- The licence comes from DC's public licence data. Only the number is sent. DC being down means "not checked", and the
  reviewer can run the checks again without another AI call.
- For a sole trader DC's legal name can be a person's name. It is compared in memory. It is never saved, logged or shown.
- Two thirds of active licences in the district have no trading name, so a missing name is "not checked", never "failed".

### The reviewer's checklist

- Approving or declining needs four ticks (licence, independence answers, duplicates, whether the shop is open) and a reason.
- **Never approved:** an address not confirmed inside the district, no signed statement, or answers that break the rule.
- **Approved only with a written explanation for each:** any other line that failed or wasn't checked.
- The ticks, the results as they were, and the explanations are saved with the decision.

### A person confirms the shop

- When Stripe says it can pay the shop, the shop waits. Only the platform admin confirms it, with a reason and the password
  again. Until then it is not live.
- The page shows the application's names, licence result and address, and says what to compare them with in Stripe.
- **What we could not find out:** Stripe's documentation doesn't say whether its Dashboard shows the platform a shop's legal
  name for this type of account. If it doesn't, the page says to call the shop on a number found independently, and ask
  the person to read out the legal name from their own Stripe page.
- The name and email at the top of the Stripe account came from Local Goods, so matching them proves nothing.
- If something doesn't fit, the admin writes what is missing. The shop sees it and stays not live.
- `ShopConfirmations::askAgain()` reopens the check for a live shop. It keeps taking payments, but its payouts wait, still
  owed, until it is confirmed. Step 6 calls it after an approved change of name or address.
- `MerchantPayouts::sendOne` reads the shop again just before every transfer and sends nothing while a check is open.
- A waiting shop is an alert (`ShopToConfirm`).

### What does not change

- Merchant Eligibility Matching gets exactly what it got before: name, address, category. Neither the new answers nor DC's
  licence data reach it. Redemption Fraud Detection gets nothing new.
- Shops from before these checks keep working and being paid. Nothing asks them to be confirmed.

## Consequences

- One additive migration, `2026_12_30_000001_add_merchant_checks`, so the deploy needs an RDS snapshot. Some of its columns
  and two of its tables are for steps 5 and 6 and stay empty until then.
- One person can still approve and confirm the same shop. Before real money that must be two: `docs/before-real-money.md`.
- "Not checked" is common: with email off, every application needs a sentence about the email.
