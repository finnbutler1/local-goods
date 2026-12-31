<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\MonthlyGifts;
use App\Services\Payroll\PayrollPeriod;
use App\Support\PayrollTax;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** The estimate where HR buys and gives, the choice of who covers the tax, and the Payroll & Tax page (ADR 0065). */
class PayrollTaxPageTest extends TestCase
{
    use DuringJudging, MakesBuildings, MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private function employerPage(): void
    {
        $this->travelTo($this->dcTime('2026-11-10 12:00'));
        $this->makePayrollEmployer();
        $this->actingAs($this->hr);
    }

    /** @return array<string, mixed> */
    private function gives(Employee $to, array $with = []): array
    {
        return $with + ['mode' => 'individual', 'occasion' => 'recognition', 'amount' => '50', 'employee_id' => $to->id];
    }

    public function test_giving_needs_a_choice_that_is_never_picked_for_hr(): void
    {
        $this->employerPage();
        $ana = $this->person('Ana Example');
        $html = $this->get(route('employer.dashboard'))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'name="tax_cover"'), 'Two for one person, two for several');
        $this->assertDoesNotMatchRegularExpression('/name="tax_cover"[^>]*checked/', $html);
        $this->assertStringContainsString('Estimate, not tax advice', $html);
        $this->assertStringContainsString('$53.83', $html);
        $this->assertStringContainsString('$76.51', $html);

        foreach ([[], ['tax_cover' => 'someone']] as $bad) {
            $this->post(route('employer.allocations.store'), $this->gives($ana, $bad))->assertSessionHasErrors(['tax_cover' => 'Choose who covers the payroll tax.']);
        }
        $this->assertSame(0, CreditAllocation::count());
        $this->post(route('employer.allocations.store'), $this->gives($ana, ['tax_cover' => 'employer']))->assertSessionHasNoErrors();
        $gift = CreditAllocation::sole();
        $this->assertSame([TaxCover::Employer, 5000], [$gift->tax_cover, $gift->amount_cents], 'The choice changes no credits');
        $this->assertSame(1000000 - 5000, $this->employer->balanceCents(), 'and nothing we charge');
    }

    public function test_repeat_last_month_shows_last_months_choice_and_picks_none_when_it_was_mixed(): void
    {
        foreach ([[TaxCover::Employer, TaxCover::Employer, 'employer'], [TaxCover::Employer, TaxCover::Employee, 'none'], [null, null, 'none']] as [$first, $second, $shown]) {
            $this->travelTo($this->dcTime('2026-10-10 12:00'));
            $this->makePayrollEmployer();
            foreach ([$first, $second] as $i => $cover) {
                $this->gift($this->person("Person{$i} Example"), 5000, $cover, occasion: Occasion::Monthly);
            }
            $this->travelTo($this->dcTime('2026-11-10 12:00'));
            $html = $this->actingAs($this->hr)->get(route('employer.monthly'))->assertOk()->assertSee('data-last-cover="'.$shown.'"', false)->getContent();
            preg_match_all('/<input[^>]*name="tax_cover" value="(\w+)"[^>]*\bchecked/', $html, $checked);
            $this->assertSame($shown === 'none' ? [] : [$shown], $checked[1]);

            $plan = app(MonthlyGifts::class)->plan($this->employer->fresh(), now());
            $form = ['month' => '2026-11', 'seen' => $plan['seen'], 'employee_ids' => $this->employer->employees()->pluck('id')->all()];
            $this->post(route('employer.monthly.store'), $form)->assertSessionHasErrors(['tax_cover']);
            $this->post(route('employer.monthly.store'), $form + ['tax_cover' => 'employee'])->assertSessionHas('status');
            $this->assertSame(2, CreditAllocation::where('employer_id', $this->employer->id)->where('allocated_at', '>=', $this->dcTime('2026-11-01 00:00'))->where('tax_cover', 'employee')->count());
        }
    }

    public function test_the_buy_card_shows_both_ways_and_asks_for_nothing(): void
    {
        $this->employerPage();
        $html = $this->get(route('employer.dashboard'))->getContent();
        preg_match('/data-tax-mode="buy".*?<\/form>/s', $html, $buy);
        $this->assertStringContainsString('Buying alone adds no payroll tax', $buy[0]);
        $this->assertStringNotContainsString('type="radio"', $buy[0]);
        $this->assertStringContainsString('It\'s less for anyone who has already earned over', html_entity_decode($buy[0], ENT_QUOTES));
        $this->assertStringContainsString('a little low for anyone paid over $200,000', $buy[0]);
    }

    public function test_the_old_gross_up_wording_is_gone_and_the_new_one_is_everywhere(): void
    {
        $this->assertSame('Add both the credits and the extra pay to taxable wages. The extra pay goes to the employee\'s taxes. Don\'t pay either one out in cash.', PayrollPeriod::GROSS_UP);
        $files = array_merge(...array_map(fn ($dir) => File::allFiles(base_path($dir)), ['app', 'config', 'resources', 'docs/adr']));
        foreach ([...array_map(fn ($f) => $f->getPathname(), $files), base_path('README.md')] as $file) {
            $this->assertDoesNotMatchRegularExpression('/adds?\s+only\s+the\s+extra|only\s+the\s+extra\s+(amount|pay)/i', (string) file_get_contents($file), $file);
        }
        $this->employerPage();
        $this->person('Ana Example');
        $html = html_entity_decode($this->get(route('employer.dashboard'))->getContent(), ENT_QUOTES);
        $this->assertSame(3, substr_count($html, 'In payroll, add both the credits and the extra pay to taxable wages. The extra pay goes to the employee\'s taxes. Don\'t pay either one out in cash.'), 'Buying, one person, several people');
        $this->assertSame(3, substr_count($html, '$0 in cash'));
    }

    public function test_the_page_adds_up_with_the_choices_as_they_are_now(): void
    {
        $this->employerPage();
        $this->gift($this->person('Ana Example'), 5000, TaxCover::Employee);
        $this->gift($this->person('Ben Example'), 5000, TaxCover::Employer);
        $this->gift($this->person('Cy Example'), 7000, null);

        $this->get(route('employer.payroll-tax'))->assertOk()
            ->assertSee(PayrollPeriod::DONT_PAY_AGAIN)
            ->assertSee('Don\'t pay either one out in cash.')->assertSee('$50.00 + $21.07 = $71.07')
            ->assertSee('3 people')->assertSee('$170.00')->assertSee('$21.07')->assertSee('$9.27')->assertSee('$130.34')
            ->assertSee('are left out of the estimate until you choose')
            ->assertSee('Excel may drop the zeros')->assertSee('Not made for or tested with any payroll service')
            ->assertSee('data-period-open', false);
        $this->get(route('employer.payroll-tax', ['from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->assertSee('No credits were given in these days')->assertDontSee('data-period-open', false);
        $this->get(route('employer.payroll-tax', ['from' => '2026-11-10', 'to' => '2026-11-09']))->assertOk()->assertSee('The last day must be on or after the first day. Showing this month.');
        $this->get('/employer/payroll-tax?from[]=x&page=99')->assertOk();
    }

    public function test_hrs_own_rates_are_theirs_only_and_change_only_the_estimate(): void
    {
        $this->employerPage();
        $this->post(route('employer.payroll-tax.rates'), ['other_employer' => '2.7', 'other_employee' => '6'])->assertSessionHasNoErrors();
        $this->assertSame([270, 600], [$this->employer->fresh()->other_employer_tax_bps, $this->employer->fresh()->other_employee_tax_bps]);
        $sum = PayrollTax::forEmployer($this->employer->fresh(), [5000], TaxCover::Employee);
        $this->assertSame([383 + 135, 5000 + 383 + 135], [$sum['employer_tax'], $sum['total']]);
        foreach (['20.01', '-1', 'x', '2,7', '1.234'] as $bad) {
            $this->post(route('employer.payroll-tax.rates'), ['other_employer' => $bad])->assertSessionHasErrors(['other_employer'], errorBag: 'rates');
        }
        $this->assertSame(0, Employer::whereKeyNot($this->employer->id)->whereNotNull('other_employer_tax_bps')->count());
        $this->post(route('employer.payroll-tax.rates'), ['other_employer' => '', 'other_employee' => '0'])->assertSessionHasNoErrors();
        $this->assertNull($this->employer->fresh()->other_employer_tax_bps);
    }

    public function test_an_out_of_date_rate_says_so_everywhere(): void
    {
        $this->employerPage();
        $this->get(route('employer.payroll-tax'))->assertDontSee('data-tax-out-of-date', false);
        $this->travelTo($this->dcTime('2028-02-10 12:00'));
        foreach ([route('employer.payroll-tax'), route('employer.dashboard')] as $page) {
            $this->get($page)->assertOk()->assertSee('data-tax-out-of-date', false);
        }
    }

    public function test_never_for_a_building_or_its_residents(): void
    {
        $this->employerPage();
        $manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $building = $this->makeBuilding('Example House', $this->employer->district_id, 2, $manager);
        app(CreditLedger::class)->purchase($building, 50000, 'TEST-BUILDING');
        $resident = $building->employees()->orderBy('id')->firstOrFail();
        app(CreditLedger::class)->allocate($building, $resident, 1000, null, Occasion::MoveIn);
        $this->assertNull(CreditAllocation::sole()->tax_cover);
        try {
            app(CreditLedger::class)->allocate($building, $resident, 1000, null, Occasion::MoveIn, taxCover: TaxCover::Employee);
            $this->fail('A building made a payroll choice');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, CreditAllocation::count());
        }

        $this->actingAsWithoutMembership($manager);
        foreach (['building.home', 'building.monthly', 'building.give'] as $page) {
            if (app('router')->has($page)) {
                $this->get(route($page))->assertOk()->assertDontSee('data-tax-estimate', false)->assertDontSee('Payroll');
            }
        }
        foreach ([route('employer.payroll-tax'), route('employer.payroll-tax.numbers'), route('employer.payroll.csv')] as $page) {
            $this->assertContains($this->get($page)->getStatusCode(), [302, 403, 404], $page);
        }
    }

    public function test_judges_look_and_change_nothing_and_nobody_else_gets_in(): void
    {
        $this->seed(DatabaseSeeder::class);
        $gift = CreditAllocation::orderBy('id')->firstOrFail();
        $this->actingAs($this->signIn(Role::Judge));
        foreach ([route('employer.payroll-tax'), route('employer.payroll-tax.gift', $gift), route('employer.payroll-tax.numbers')] as $page) {
            $this->get($page)->assertOk()->assertSee('Read-only view.');
        }
        $this->post(route('employer.payroll-tax.corrections.store', $gift), ['kind' => 'given_by_mistake'])->assertForbidden();
        foreach ([Role::Employee, Role::Merchant, Role::BidAdmin] as $role) {
            $this->actingAs($this->signIn($role))->get(route('employer.payroll-tax'))->assertForbidden();
        }
    }
}
