<?php

namespace Tests\Unit;

use App\Enums\TaxCover;
use App\Support\PayrollTax;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** The federal payroll tax estimate (ADR 0065): rates by year, Finn's example, and the edges. */
class PayrollTaxTest extends TestCase
{
    private function dc(string $time): Carbon
    {
        return Carbon::parse($time, 'America/New_York');
    }

    public function test_a_fifty_dollar_gift_costs_what_the_owner_worked_out(): void
    {
        foreach (['2026-12-31', '2027-01-01'] as $day) {
            $this->assertSame(
                ['credits' => 5000, 'wages' => 5000, 'employee_tax' => 1483, 'employer_tax' => 383, 'extra' => 0, 'total' => 5383],
                PayrollTax::estimate(5000, TaxCover::Employee, at: $this->dc($day)),
            );
            $this->assertSame(
                ['credits' => 5000, 'wages' => 7107, 'employee_tax' => 0, 'employer_tax' => 544, 'extra' => 2107, 'total' => 7651],
                PayrollTax::estimate(5000, TaxCover::Employer, at: $this->dc($day)),
            );
        }
    }

    public function test_someone_over_the_social_security_limit_costs_less_and_a_high_earner_a_little_more_than_that(): void
    {
        $at = $this->dc('2027-06-01');
        $this->assertSame(5073, PayrollTax::estimate(5000, TaxCover::Employee, at: $at, overLimit: true)['total']);
        $this->assertSame(6627, PayrollTax::estimate(5000, TaxCover::Employer, at: $at, overLimit: true)['total']);
        $this->assertSame(6705, PayrollTax::estimate(5000, TaxCover::Employer, at: $at, overLimit: true, highEarner: true)['total']);
        // The employer has no share of the extra Medicare tax.
        $this->assertSame(5073, PayrollTax::estimate(5000, TaxCover::Employee, at: $at, overLimit: true, highEarner: true)['total']);
    }

    public function test_it_adds_up_for_many_people_and_any_amount(): void
    {
        foreach ([0, 1, 99, 5000, 12345, 100_000_00] as $cents) {
            foreach (TaxCover::cases() as $cover) {
                $one = PayrollTax::estimate($cents, $cover, otherEmployerBps: 75, otherEmployeeBps: 850);
                $this->assertSame($one['total'], $one['credits'] + $one['extra'] + $one['employer_tax']);
                $this->assertSame($one['wages'], $one['credits'] + $one['extra']);
                $this->assertSame(array_map(fn ($c) => $c * 40, $one), PayrollTax::estimate($cents, $cover, 40, otherEmployerBps: 75, otherEmployeeBps: 850));
            }
        }
    }

    public function test_hrs_own_rates_change_only_what_they_should(): void
    {
        $at = $this->dc('2027-03-01');
        $this->assertSame(5383 + 38, PayrollTax::estimate(5000, TaxCover::Employee, at: $at, otherEmployerBps: 75)['total']);
        // Taken from the employee's pay, another withholding costs the employer nothing.
        $this->assertSame(5383, PayrollTax::estimate(5000, TaxCover::Employee, at: $at, otherEmployeeBps: 850)['total']);
        $this->assertGreaterThan(7651, PayrollTax::estimate(5000, TaxCover::Employer, at: $at, otherEmployeeBps: 850)['total']);

        $this->expectException(InvalidArgumentException::class);
        PayrollTax::estimate(5000, TaxCover::Employer, otherEmployeeBps: PayrollTax::MAX_OTHER_BPS + 1);
    }

    public function test_the_year_changes_at_midnight_in_dc(): void
    {
        $this->assertSame(184_500_00, PayrollTax::rates($this->dc('2026-12-31 23:59:59'))['social_security_limit_cents']);
        $this->assertSame(192_300_00, PayrollTax::rates($this->dc('2027-01-01 00:00:00'))['social_security_limit_cents']);
        // 04:59 UTC on January 1 is still December 31 in DC.
        $this->assertSame(2026, PayrollTax::rates(Carbon::parse('2027-01-01 04:59:00', 'UTC'))['year']);
    }

    public function test_it_says_when_the_rates_are_out_of_date(): void
    {
        $this->assertNull(PayrollTax::outOfDate($this->dc('2026-12-31')));
        $this->assertNull(PayrollTax::outOfDate($this->dc('2027-06-29')));
        $this->assertSame('The 2027 payroll tax rates were last checked on December 31, 2026.', PayrollTax::outOfDate($this->dc('2027-07-01')));

        $this->assertSame('There are no 2028 payroll tax rates yet. Estimates use 2027\'s.', PayrollTax::outOfDate($this->dc('2028-01-01')));
        $this->assertSame([2027, false], [($r = PayrollTax::rates($this->dc('2028-01-01')))['year'], $r['current']]);
        $this->assertSame([2026, false], [($r = PayrollTax::rates($this->dc('2025-05-01')))['year'], $r['current']]);
    }

    public function test_every_year_names_its_sources_at_the_irs_and_the_day_it_was_checked(): void
    {
        foreach (config('payroll_tax.years') as $year => $rates) {
            $this->assertIsInt($year);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $rates['checked_on']);
            $this->assertStringContainsString("Publication 15 ({$year})", $rates['sources'][0]['name']);
            foreach ($rates['sources'] as $source) {
                $this->assertStringStartsWith('https://www.irs.gov/', $source['url']);
            }
        }
    }

    public function test_when_spent_is_refused_not_half_built(): void
    {
        $this->assertSame('given', PayrollTax::wagesWhen());
        config(['payroll_tax.wages_when' => 'spent']);
        $this->expectException(LogicException::class);
        PayrollTax::estimate(5000, TaxCover::Employee);
    }

    /** One reader, so an estimate can't use a rate of its own. */
    public function test_only_payroll_tax_reads_the_rate_file(): void
    {
        foreach (Finder::create()->files()->in([app_path(), resource_path('views'), base_path('routes'), database_path()])->name('*.php') as $file) {
            if ($file->getFilename() !== 'PayrollTax.php') {
                $this->assertDoesNotMatchRegularExpression('/config\(\s*[\'"]payroll_tax/', $file->getContents(), $file->getRelativePathname());
            }
        }
    }
}
