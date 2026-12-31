<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\TaxCover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** January 2, 2027 in Washington, DC (ADR 0065): new gifts use the new year's rates, and December's keep the old year's. */
class PayrollNewYearTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dcTime('2026-12-01 09:00'));
        $this->makePayrollEmployer();
        // The real rates are the same in both years, so a made-up 2027 rate shows which year was used.
        config(['payroll_tax.years.2027.social_security_bps' => 700]);
        $ana = $this->person('Ana Example');
        $this->gift($ana, 5000, TaxCover::Employee, occasion: Occasion::Monthly);
        $this->travelTo($this->dcTime('2026-12-31 23:30'));   // already January 1 in UTC
        $this->gift($ana, 5000, TaxCover::Employee);
        $this->travelTo($this->dcTime('2027-01-01 00:10'));
        $this->gift($ana, 5000, TaxCover::Employee);
        $this->travelTo($this->dcTime('2027-01-02 10:00'));
        $this->actingAs($this->hr);
    }

    public function test_estimates_for_new_gifts_use_the_new_years_rates_and_limit(): void
    {
        foreach ([route('employer.dashboard'), route('employer.monthly')] as $page) {
            $this->get($page)->assertOk()->assertSee('$192,300')->assertDontSee('$184,500')->assertSee('&quot;social&quot;:700', false);
        }
        $this->get(route('employer.payroll-tax'))->assertOk()->assertSee('data-rates-year="2027"', false)->assertDontSee('data-rates-year="2026"', false)
            ->assertSee('January 1, 2027 to')->assertSee('$54.23');   // 7% and 1.45% of $50
    }

    public function test_last_month_is_december_with_the_old_years_rates_beside_its_figures(): void
    {
        $page = $this->get(route('employer.payroll-tax'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<a href="([^"]+)"[^>]*>Last month<\/a>/', $page, $link));
        $this->get(html_entity_decode($link[1]))->assertOk()->assertSee('December 1, 2026 to December 31, 2026')
            ->assertSee('$107.66')   // two gifts at $53.83, the one late on December 31 included
            ->assertSee('data-rates-year="2026"', false)->assertSee('$184,500')->assertDontSee('data-rates-year="2027"', false)->assertDontSee('$192,300');
        $this->get(route('employer.monthly'))->assertOk()->assertSee('December');
    }

    public function test_days_across_new_year_show_both_years_rates(): void
    {
        $this->get(route('employer.payroll-tax', ['from' => '2026-12-31', 'to' => '2027-01-02']))->assertOk()
            ->assertSeeInOrder(['$108.06', 'data-rates-year="2026"', 'Used for gifts given in 2026.', '$184,500', 'data-rates-year="2027"', 'Used for gifts given in 2027.', '$192,300'], false);
    }

    public function test_the_year_end_summary_opens_on_the_finished_year_with_every_gift(): void
    {
        $this->get(route('employer.payroll-tax.year'))->assertOk()->assertSee('Everyone, 2026')->assertSee('$100.00')->assertDontSee('over yet');
        $rows = $this->csvRows($this->get(route('employer.payroll-tax.year.csv', ['year' => 2026]))->assertOk()->streamedContent());
        $this->assertSame(['2026', '2', '100.00'], [$rows[1][0], $rows[1][4], $rows[1][5]]);
    }

    /** @return list<list<string>> */
    private function csvRows(string $csv): array
    {
        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_filter(explode("\n", trim($csv))));
    }
}
