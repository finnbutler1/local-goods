# 0061. Easier months for employers: leaving, a sign-in that is the person's own, and groups

**Status:** Accepted (Finn, 2026-12-30). Being built, one step at a time.

## Context

Two things went wrong when someone left a job. "Remove access" signed them out, so they couldn't spend credits we say are
theirs, and "Everyone enrolled" still gave them new ones. And there was a gap: after someone leaves, their old employer
controls their work mailbox. A password reset sent there would have opened the person's wallet to that employer.

## Decision

### One migration that only adds

`2027_01_02_000001_add_employer_months`: empty columns on `employees` and `users`, and three empty tables. No existing row
changes and older code reads none of it.

### Leaving

- HR presses "They've left" (`EmployeeLeaving`, the only writer of `employees.left_at`). New gifts stop, in
  `CreditLedger::allocate` and in "Everyone enrolled". The wallet, sign-in and history stay. "They're back" undoes it.
- `employee_leaving_changes` keeps who, when and which way. Never a reason.
- "Remove access" stays for mistakes. It warns that the person can't reach their credits. "Everyone enrolled" leaves out
  people whose access was removed.
- HR sees "Left on March 3" and past gifts. Never a balance, never whether one is left.
- "Employees who spent" is a share of the people ever given credits, as in the reports. Marking someone changes no
  spending figure.

### The work mailbox opens nothing

`SignInEmail` is the only place that decides where a link that can open an account goes: the confirmed personal address, or
else the sign-in address while it is trusted, or else nowhere.

- When someone is marked as left, or their employee access is removed, their sign-in address stops being trusted
  (`users.sign_in_email_untrusted_at`). Reset links already sent stop working and open invites for them are revoked. Their
  password still works.
- "They're back" doesn't trust it again. Only the person does, signed in, with their password.
- Notices may still go there, with no link. `Outbox` refuses any email whose link opens an account.
- "The payment you made on Dec 29 has been decided" no longer goes there either: it would tell the old employer that the
  person still spends. It goes to the personal email, or nowhere. The wallet shows the decision.
- An address the person moved to themselves is their own, so leaving a job doesn't distrust it.
- An invite for someone who already has a login can only be accepted by that login, whatever address HR types. So HR can't
  pick another one, and isn't told whether the person's address changed.
- Someone who left without ever signing in can't be invited: HR would choose the address.

### A personal email, and moving the sign-in

- Employees are asked once, from their first sign-in, to add a personal email ("Not now" is fine). It takes their password,
  a link to the new address opened while signed in, and a notice to the old one. From then on resets go only there.
- They can also move their sign-in to it.
- An address that already has an account gets the same page and the same words, and an email that says so without a link.
- HR never sees any of this.

### Moved by Local Goods

For someone who left, forgot their password and has no personal email. All of these, in any order, before a 14-day wait:

1. HR confirms the person worked there and left.
2. The person opens the link sent to the new address, and gives the shop, day and exact amount of two recent payments. HR
   never sees these, and neither do we: the page only says right or wrong. Three wrong tries stop it for 30 days.
3. A notice goes to the old address when it starts and when the wait starts. Signing in shows a button that stops it.

Then a platform admin finishes it, with their password. Every session of the person ends, and they choose a password from
the new address. "They're back" ends a move. Wrong tries add up over moves, so starting again gives no new ones.

**The proof can't come from the mailbox.** A payment that waited for a person sends "a payment you made on Dec 29 has been
decided" to it, so payments that waited never count as proof. **Fewer than two that count:** it can't start, nothing
moves, and the credits stay in the wallet. The current password still opens it.

### Groups

One group per person, or none (the employer's standard amount). Each has its own monthly amount. Archived, never deleted.
In the app, only that employer's HR admins see a group's name (a judge sees the demo employer's). Local Goods has no page for it, but can
read it in the database: only if the employer asks for help or the law requires it, as the Terms say. No report, file or spending figure reads a group, and neither AI is ever sent one
(`GroupsStayPrivateTest`). `NosyHrAdminTest` puts people in groups of 1 to 4 and moves them between looks.

A group gives nobody anything by itself.

### Billing

`/employer/billing` (`EmployerBilling`) lists every purchase, also the pending and cancelled ones, and every refund and
dispute. Its totals come from the ledger, and `EmployerBillingTest` checks that the rows add up to them after each kind of
refund and dispute. Each paid purchase has a one-page receipt that says "Test mode: no real money was charged" and that it
is not a tax invoice. Judges see no fee figures, as everywhere else.

### Many people from a file

`/employer/roster/upload`: check the file, add the people ticked, send their invites. Three presses.

- `ListFile` reads name, work email and group, up to 200 people and 256 KB, as UTF-8 CSV. Anything it can't read for certain
  (Excel, another alphabet setting, an open quote) is refused whole, with what to do. Other columns are not read.
- `ListUpload::check` saves nothing. A cell that starts like a formula, a hidden character, a bad address, an unknown group
  or an address this employer already used is a problem in its own row. A name that looks like someone else's (`NameMatch`)
  is shown unticked: two people can share a name, so HR decides.
- An address is compared only with what this employer typed before, never with accounts. HR can't learn from it who has one.
- The file is never stored. The rows that passed go back to the page in one encrypted field, for that person, employer and
  30 minutes. Adding checks everything again under the employer's lock: every ticked row, or nobody.
- The work email stays in `employees.invite_email` until the invite is made, the person leaves, or 30 days
  (`invite-emails:purge`). With email off it isn't kept. "Send the next 25" makes ordinary invites.

### Repeat last month

`/employer/monthly` (`MonthlyGifts`) lists who got a monthly gift last month, with today's amount for each. A changed amount
is marked. Someone new isn't ticked. Someone who left, opted out or has no access can't be ticked. It shows the total, the
credits ready, the budget left and what is missing; "Buy the missing" only fills in the Buy form.

- Nothing is stored, scheduled or charged. HR can look ahead, and approve from the 1st of that month (DC time).
- Approval is all or nothing, in one transaction. It locks the employer, then its people, works the list out again and
  gives only if it is exactly the list HR saw: the same people, amounts, credits and budget. Otherwise nobody gets anything.
- So two HR admins approving at once give the gifts once (`MysqlMonthlyGiftsRaceTest`, two processes).
- Amounts never come from the form.

### What is said in writing

Credits have no expiry date today, and the rule for real money isn't decided: every page and document says it that way, never
that credits don't expire. What needs a lawyer first (expiry, credits nobody uses, an employer or Local Goods closing) is in
`docs/before-real-money.md`.

The BID's Impact page still names employers, so it says "For BID staff only", on paper too, and points to the BID's report.

### Try it yourself

Template content version 4: two example groups, Interns ($75) and Front Desk ($200), never with Jordan in them, and four optional steps
in "Try This". A sandbox sends no email, so moving a sign-in is only explained there. The demo seed is unchanged and has no
groups. On live, the shared demo HR login can look at groups, the upload page and leaving, and changes nothing there.

### Neither AI changes

`FraudInputLeavingTest` proves the input is byte for byte the same.

## Known limits

- Name matching finds other spellings, not nicknames: Bob and Robert are two people to it.
- With email off, the work emails in a file are checked but not kept, so HR types them again to invite people.
- Until HR marks someone as left, the work mailbox can still reset the password, unless they added a personal email.
- A work computer that is still signed in stays signed in until the person logs out their other devices. We don't do it
  for them: they may have no other way in. The wallet shows the button.
- One sign-in holds one wallet, so a second Local Goods employer needs another email.
- HR types the address when it invites someone who never signed in and still works there.
