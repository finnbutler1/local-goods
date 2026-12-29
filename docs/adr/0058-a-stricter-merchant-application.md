# 0058. A stricter merchant application

**Status:** Accepted (Finn, 2026-12-28). All 7 steps are built, with the new Privacy, Terms and Security page
wording. Deployed in `2d33738` (2026-12-29 UTC).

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

### Suspending, reopening, closing, and pausing payouts

- The BID admin of the shop's district, or the platform admin, suspends or reopens a shop, with a reason and the password.
  New sales and pay codes stop at once, and open pay codes are cancelled.
- A sale that is with the fraud check at that moment is checked again before it is saved. The sale takes a shared lock on
  the shop's row and a suspension takes the full one, so one always waits for the other. Two sales never wait for each other.
- **A suspension writes nothing to the ledger.** What the shop earned stays owed and is still paid. A held payment can still
  be approved or denied, and refunds and records keep working.
- Pausing payouts is separate, and only the platform admin does it. The money stays owed and is sent once after it ends.
- Only the platform admin closes a shop. That can't be undone here: a shop that comes back applies again.
- Employees read "This shop isn't taking Local Goods credits. Nothing was charged, and your credits are still yours." The
  shop reads the reason. Employees never do.

### A new name or address

- The shop asks from its own page, one request at a time. The old details stay in use until a person approves.
- The application's own checks run on the new details: license, duplicates and, for a move, the address and the district
  line. An address outside the district is refused at once. No AI is asked.
- After an approval a person at Local Goods checks the shop again, and its payouts wait until then.
- A new owner isn't a change. They apply as a new shop, and the old one is closed with what it is owed still paid.

### Who sees a legal name

- A sole trader's legal name can be a person's name. The shop itself, its district's BID admin and the platform admin see
  it, on four pages. Nobody else does: not employees, employers, judges, another district or the public.
- It is never in an alert, an email, the audit log or anything sent to the AI. `LegalNamePrivacyTest` opens every page as
  nine kinds of visitor and lists the files that read it.

### How long we keep it

- Declined or never finished: 12 months after the last step, as before.
- A shop that joined: its application, signed statement and checks stay with the shop, then 7 years after it leaves. Then
  its legal name, license number, requests and suspensions go too. The trading name stays on the money records.
- **Older promises win.** Applications sent in 2026 still go on January 1, 2027. One sent on the old form, with nothing
  signed, still goes after 12 months, even if the shop joined.

### What does not change

- Merchant Eligibility Matching gets exactly what it got before: name, address, category. Neither the new answers nor DC's
  licence data reach it. Redemption Fraud Detection gets nothing new.
- Shops from before these checks keep working and being paid. Nothing asks them to be confirmed.

## Consequences

- One additive migration, `2026_12_30_000001_add_merchant_checks`, so the deploy needs an RDS snapshot.
- One person can still approve and confirm the same shop. Before real money that must be two: `docs/before-real-money.md`.
- "Not checked" is common: with email off, every application needs a sentence about the email.
