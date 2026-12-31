<?php

/*
 * Federal payroll tax rates for the employer's estimates (ADR 0065). For
 * estimates only: Local Goods never collects, holds, files or pays anyone's
 * payroll tax, and none of this is tax advice. DC sales tax, which shops
 * charge, is somewhere else entirely: config/tax.php.
 *
 * Rates are in basis points (hundredths of a percent: 6.2% is 620) and limits
 * in cents. One block for each calendar year, with the edition each number was
 * read from. A new year is a new block; never edit an old one, except to fix a
 * mistake. App\Support\PayrollTax is the only reader.
 *
 * Checked on 2026-12-31 in the publications themselves, downloaded from
 * irs.gov that day:
 * - Publication 15 (2027), section 9: "The social security wage base limit is
 *   $192,300. The tax rate for Medicare is 1.45% (amount withheld) each for
 *   the employee and employer"; section 7: "Withhold a flat 22% (no other
 *   percentage allowed)", one of two allowed methods; section 9: "There is no
 *   employer share of Additional Medicare Tax" (0.9% above $200,000).
 * - Publication 15 (2026), sections 7 and 9: the same rates, limit $184,500.
 * - Publication 15-A (2027), section 7: the gross-up method, dividing what
 *   the person should receive by 1 less the employee's rates.
 * - Publication 15-B: the 2026 edition was still the newest one that day.
 *
 * Not included, and said wherever an estimate is shown: federal and state
 * unemployment tax, DC Paid Family Leave, state income tax, and the 37% rate
 * above $1 million of extra pay in a year.
 */
return [
    /*
     * When credits count as wages. "given" is an assumption that no CPA has
     * confirmed. "spent" is refused (PayrollTax::wagesWhen): payroll would
     * need the days each person spent, and HR never sees those.
     */
    'wages_when' => 'given',

    // Admin Home says so when this many months have passed since checked_on.
    'recheck_after_months' => 6,

    'years' => [
        2026 => [
            'checked_on' => '2026-12-31',
            'social_security_bps' => 620,
            'social_security_limit_cents' => 184_500_00,
            'medicare_bps' => 145,
            'extra_medicare_bps' => 90,
            'extra_medicare_over_cents' => 200_000_00,
            'income_tax_bps' => 2200,
            'sources' => [
                ['name' => 'IRS Publication 15 (2026), Employer\'s Tax Guide', 'url' => 'https://www.irs.gov/pub/irs-prior/p15--2026.pdf'],
                ['name' => 'IRS Publication 15-A (2026), Employer\'s Supplemental Tax Guide', 'url' => 'https://www.irs.gov/pub/irs-prior/p15a--2026.pdf'],
                ['name' => 'IRS Publication 15-B (2026), Employer\'s Tax Guide to Fringe Benefits', 'url' => 'https://www.irs.gov/publications/p15b'],
            ],
        ],
        2027 => [
            'checked_on' => '2026-12-31',
            'social_security_bps' => 620,
            'social_security_limit_cents' => 192_300_00,
            'medicare_bps' => 145,
            'extra_medicare_bps' => 90,
            'extra_medicare_over_cents' => 200_000_00,
            'income_tax_bps' => 2200,
            'sources' => [
                ['name' => 'IRS Publication 15 (2027), Employer\'s Tax Guide', 'url' => 'https://www.irs.gov/publications/p15'],
                ['name' => 'IRS Publication 15-A (2027), Employer\'s Supplemental Tax Guide', 'url' => 'https://www.irs.gov/publications/p15a'],
                ['name' => 'IRS Publication 15-B (2026, the newest edition when checked), Employer\'s Tax Guide to Fringe Benefits', 'url' => 'https://www.irs.gov/publications/p15b'],
            ],
        ],
    ],
];
