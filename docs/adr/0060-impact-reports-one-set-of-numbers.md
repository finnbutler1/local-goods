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
- **Known limit:** this month's total goes up as payments clear. Someone who reloads the page all day can see one payment's
  amount, never whose it is.

## Consequences

- A past month never changes because of a decision made today. A late Stripe message can still add a line dated some days
  back, so a finished period opens on the 5th.
- An employer with fewer than 5 people who spent learns less than before. That is the point.
