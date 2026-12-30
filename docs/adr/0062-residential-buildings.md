# 0062. Residential buildings: the employer's engine with a building's words

**Status:** Accepted (Finn, 2026-12-30). In the sandbox only: no real building can join.

## Context

A landlord could fund credits for residents, as employers do for employees. The idea came up in a BID director's
feedback (README), not from landlords. We are looking for landlords' feedback, and want a working version to show one in January.
The risk was building a second money system beside the first.

## Decision

### One engine, two kinds of organization

A building is an `employers` row with `kind` = building. It uses the same ledger, wallet, payment check, payouts, invites and
terms. `OrganizationKind` holds what differs: words, occasions, the menu, addresses and the slogan ("Spend where you live.").
The role codes stay `employer_admin` and `employee`, shown as Building manager and Resident, so every existing permission
check applies.

`2027_01_03_000001_add_buildings` adds four columns to `employers`: `kind` (default `employer`) and three amounts. Nothing
else about an employer changes.

Only `SandboxBuildingsSeeder` makes a building, and only while a sandbox template is built (`BuildingsOnlyInTheSandboxTest`).

### Giving

- Four occasions: move-in, renewal, referral and monthly. Each has one amount for everyone, so nobody is favored.
- The list comes first. Giving then gives exactly that list, or nothing.
- One move-in gift per person, ever. A second renewal or referral in a month needs an extra tick.
- "By occasion" is credits given. All credits sit in one wallet, so nobody can say which gift paid for what.
- No employee fee on a building's purchase.

### What a manager sees

Initials and a number, invite status, gifts and dates. Never a shop, a payment, a balance or one person's spending. Spending
follows ADR 0060: at least 5 people, finished months, one update behind. "Paid to shops" is fixed on the 5th. All Buildings
adds up only what each building's own report shows, and names the one it leaves out. A hidden total reads "Not shown", never $0.00.

Building Home opens with one sentence about the latest finished month, from the report itself (`EmployerReport::latestMonth`),
or says why there is no figure.

**Known limit:** a manager who adds pretend residents and spends as them could work out others' spending. Employers have the same limit.

### What a resident sees

The employee's wallet in a resident's words, with a panel only they see: spent this month, and shops tried. It reads
`Measures::ownSpending`, which nothing else may call (`ResidentWalletTest`).

### Moving out

New credits stop; the wallet and the sign-in stay. A resident signs in with their own email, not one their landlord controls,
so password links keep going there, with two exceptions (`SignInEmail::movedOut`):

1. **The resident never confirmed the address.** Then it may only be what the building typed, and links stop.
2. **An employer marked the same sign-in as left.** The employer's rule wins, whichever came first.

### Addresses

A landlord never sees `/employer/` at the top of a page. Building pages are under `/building`, a resident's wallet is `/wallet`,
and an old address goes to the new one (`EnsureOrganizationKind`). The forms still send to the shared `/employer/…` and
`/employee/…` routes, which answer by going to a neutral page.

### The demo

Larkspur Row, the sandbox's fictional district, has five more fictional shops and two buildings with one manager. In The Alderwick
enough residents spend to show figures. In Fennimore House fewer than 5 do, so its figures stay hidden and the page says why.
The group of 5 stays on. Two things differ from live, so a visitor doesn't wait: figures aren't held for the daily update, and
last month opens on the 1st instead of the 5th.

Its dates follow the day the sandbox is made: the newest gifts are from this month and the report covers last month. The employer
demo's rows are unchanged.

### The AI

Nothing changed. Redemption Fraud Detection gets the same 14 fields, and never the kind, the building or the occasion
(`FraudInputBuildingTest`). It was never tested on residential payments, and we say so wherever a building or resident reads about it.

## Not built

Announcements, separate staff per building, invoices, special events, new notifications, pricing settings, a directions link,
sign-up for real buildings, residents adding their own money (legal review first), and one sign-in with several wallets. Today a
resident who also has an employer's wallet needs a second email address.

Before a real building joins, an attorney has to review the terms and privacy wording, and the money, tax, lease and
fair-housing questions. The live Terms and Privacy pages say nothing about buildings.

## Rolling back

Redeploy the older version. It ignores the new columns, and live has no buildings.
