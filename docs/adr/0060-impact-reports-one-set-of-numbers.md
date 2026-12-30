# 0060. Impact reports, from one set of numbers that add up

**Status:** Accepted (Finn, 2026-12-29). Being built.

## Context

Employers, the BID and shops want a report for a month or a quarter. Before building one, we compared every figure on the
pages and CSV files. The totals agreed on plain demo data, but some words meant two things ("participating", "refunded"),
some counts left things out (payments waiting since last month), and a payment approved in February could change January's
total, because spending counted on the day of the sale.

## Decision

### One set of numbers

`App\Services\Reports\Measures` holds each figure's name, plain meaning and ledger query. Every page, CSV and report reads it.

- **Dates:** each figure counts on the date of its ledger line, in Washington, DC time. Spending counts when it clears, a
  refund when it completes. This replaces ADR 0017's rule. A shop's sales tax figures keep the date of the order.
- **"Participating"** is only for the employer fee (ADR 0042): received credits. Otherwise we say "employees who spent".

### They add up

At any moment, for each employer, each shop and everything together:

- **Sum 1:** Bought + Still missing + Covered by Local Goods = Spent + Waiting for a person + Still with employees + Not
  given out + Refunded to the employer + Refund on its way.
- **Sum 2:** Spent = Paid to shops + Owed to shops + any shop fee.

"Still missing" and "Covered" are shortfalls (ADR 0051): when money goes back to the employer's card for credits already
given out, someone has to make up the difference. What is later collected from the employer's unspent credits moves from
"Not given out" and closes that much of the gap.

`MeasuresTest` checks both sums after a hold, an approval, a denial, a full refund after spending, a dispute lost and won,
Collect, Cover, Pay again and refunds, and `DisputesTest` after every step of random orders of them. `reports:check` does the
same on live and names the sum that fails and by how much. It is read-only and must stay so.

### PDF

A print-ready page with a "Print or save as PDF" button, not a library: nothing new to patch, and one design for screen and
paper. dompdf, mPDF and TCPDF need a second design; Browsershot needs Chrome on our one server.

### Privacy: a minimum group of 5 people who spent

- A category with fewer than 5 people, or where one person is over half of the spending, joins "Other". If "Other" is still
  too small, the next smallest joins it, so subtraction can't reveal it. A quarter never shows a category one of its months
  had to hide.
- Under 5 people, an employer sees one line, "Given to employees", and nothing about what was spent.
- Employers never see shop names, or the amount waiting for a person.
- The same rules are on the employer page and the Impact page, and employee balances are no longer on the employer page:
  given minus balance is what one person spent.
- The employer page has categories for the last finished month only, and weeks count people, never dollars: two days, or a
  month and its weeks, could otherwise be subtracted. `SmallGroups` holds the rule; `EmployerMetrics` applies it before a page
  sees a figure.
- On the Impact page and its CSV, a week with too few people has no figures, and nor does an employer in the page's table.
  Neither has the next smallest, where the total would give the first away.
- `NosyHrAdminTest` opens every page and file HR can for six months and tries every amount, sum and difference of two.
- **Updates, not live (Finn, 2026-12-29).** `EmployerSpending` decides which payments an employer's figures may count. This
  month updates at most once a day, at midnight in DC, and only when at least 5 different people have spent since the last
  update. It stays one update behind: otherwise the complete month less the last update would be its last few payments,
  perhaps one person's. A finished month opens complete on the 5th if at least 5 people spent in it; with fewer it never shows.
- Everything that depends on spending follows the same update: totals, people, weeks, waiting payments, categories, what is
  still with employees, reports and CSVs. Credits bought, given out and not given out stay live: they are the employer's own
  actions.
- What moves "not given out": a payment not approved for suspected abuse comes back to it, so its amount and date can be seen.
  Changed 2026-12-30 (ADR 0062): it now shows only with the next spending update that covers it, or when its month opens on
  the 5th, as a total for the month (`ReturnedCredit`). Until then it is inside "not shown yet",
  and "ready to give", the gift and refund checks and Repeat Last Month leave it out too. A shop's refund goes to the employee's wallet, so it never shows there.
- A refund Stripe dates back counts from the day it was written, or an update already read would change by its amount.
- "Try it yourself" updates right away, with a note: its people are fictional.
- Participation is out of the employees given credits, not those with credits left: someone who dropped out of the second
  count would be known to have spent everything they were ever given.
- A test reloads every page and file after each payment for a month, and fails if one payment's amount can be worked out.

### The three reports

- A month or a quarter, as a page, a printout ("Print or save as PDF", the browser's own) and a CSV, all from one `Report`.
  A finished month or quarter opens on the 5th; until then "so far", with totals only.
- Employer: `EmployerReport`, everything about spending through `EmployerSpending`. A quarter leaves out a month with too few
  people and says so; a kind of shop one of its months had to hide goes to Other. A month with 1 to 4 people reads the same as one
  with nobody.
- "Other" always combines at least two kinds of shop, in a month, a quarter or a district, so nobody can name it by elimination.
- BID: `DistrictReport`, with new shops by name. No employer is named, and nothing says what Local Goods earned. It could
  reach an employer, who can take its own part away from every total. So a month in which fewer than 3 employers' people
  spent (`DistrictSpending`) adds up only what each employer's own report may show then: the group of 5 for each employer,
  the daily update, the 5th. With 3 or more it is live, once 5 people spent. Employers with a shared manager count as one
  (ADR 0062, 2026-12-30): one HR admin of two could take both parts away and read the third's. The BID's Impact page stays live: a BID admin
  sees each payment anyway, to decide on held ones.
- Shop: `ShopReport`. First-time, returning and "came back in this period" customers are counts, each shown only when it and
  everyone else are nobody or at least 5.
- Each opens with its title, one sentence and, in a demo, one notice: a fictional demonstration, not affiliated with or
  endorsed by the BID it names. The page is still called Reports, like its menu item.
- No percentage from a period under $100 or with fewer than 5 people.
- "Try it yourself" has four earlier months, from a seeder only the sandbox template runs: 70 to 85% take part, and some credits are left over. Ten people join in the demo seed's own first month and haven't spent yet: everyone else in that seed spends, and it can't change (the fraud evaluation reads it).
- The employer terms say what an employer can see about spending, so their version is now 2026-12-29 and employers accept again.

## Consequences

- A past month never changes because of a decision made today. A late Stripe message can still add a line dated some days
  back, so a finished period opens on the 5th.
- An employer with fewer than 5 people who spent learns less than before. That is the point.
