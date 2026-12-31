<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\EmployeeLeaving;
use App\Services\Payroll\PaycheckNote;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollPeriod;
use App\Services\Payroll\PayrollYear;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** The year-end summary, the tax sheet and what employees read about their pay (ADR 0065). */
class PayrollYearTest extends TestCase
{
    use DuringJudging, MakesBuildings, MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private Employee $ana;

    private PayrollCorrections $corrections;

    private function start(string $dc = '2026-06-10 12:00'): void
    {
        $this->travelTo($this->dcTime($dc));
        $this->makePayrollEmployer();
        $this->ana = $this->person('Ana Example');
        $this->corrections = app(PayrollCorrections::class);
        $this->actingAs($this->hr);
    }

    /** @return array<string, int> */
    private function sums(int $year = 2026, ?Employee $who = null): array
    {
        return (new PayrollYear($this->employer, $year))->people[($who ?? $this->ana)->id] ?? [];
    }

    public function test_credits_who_covers_the_tax_and_repayments_each_have_their_own_column(): void
    {
        $this->start();
        $this->gift($this->ana, 5000, TaxCover::Employee);
        $gross = $this->gift($this->ana, 7000, TaxCover::Employer);
        $this->gift($this->ana, 1100, null);
        $this->corrections->repaid($this->employer, $gross, 2000, '2026-06-10', $this->hr);
        $this->travelTo($this->dcTime('2027-02-03 12:00'));
        $this->corrections->repaid($this->employer, $gross, 500, '2027-02-02', $this->hr);

        $this->assertSame(['gifts' => 3, 'credits' => 13100, 'employee' => 5000, 'employer' => 7000, 'none' => 1100, 'repaid' => 2000, 'repaid_later' => 500], $this->sums());
        $this->assertSame([], $this->sums(2027), 'A repayment belongs to the year of its gift');

        $page = $this->get(route('employer.payroll-tax.year', ['year' => 2026]))->assertOk()->assertSee('This is not the W-2 amount')->assertSee('$131.00');
        foreach (['Credits given', 'Tax from their pay', 'Employer covers the tax', 'Not recorded', 'Repaid in 2026', 'Repaid later'] as $column) {
            $this->assertSame(1, substr_count($page->getContent(), 'data-label="'.$column.'"'), $column);
        }
        $lines = explode("\n", trim($this->get(route('employer.payroll-tax.year.csv', ['year' => 2026]))->assertOk()->streamedContent()));
        $this->assertSame(PayrollYear::HEADERS, str_getcsv($lines[0], escape: ''));
        $this->assertSame(['2026', '', 'A.E.', $this->ana->publicNumber(), '3', '131.00', '50.00', '70.00', '11.00', '20.00', '5.00', PayrollYear::NOT_THE_W2.' Estimate, not tax advice.'], str_getcsv($lines[1], escape: ''));
        $this->assertCount(2, $lines, 'No total row');
        $this->assertStringNotContainsString('Ana', implode($lines));
    }

    public function test_a_mistake_or_a_changed_choice_never_changes_the_credits_and_a_cancelled_correction_does_nothing(): void
    {
        $this->start();
        $gift = $this->gift($this->ana, 5000, TaxCover::Employee);
        $plain = $this->sums();
        $undo = [$this->corrections->givenByMistake($this->employer, $gift, $this->hr)];
        $this->assertSame($plain, $this->sums(), 'The employee keeps the credits');
        $undo[] = $this->corrections->changeCover($this->employer, $gift, TaxCover::Employer, $this->hr);
        $this->assertSame([5000, 0, 5000], [$this->sums()['credits'], $this->sums()['employee'], $this->sums()['employer']]);
        $undo[] = $this->corrections->repaid($this->employer, $gift, 1500, '2026-06-10', $this->hr);
        $this->assertSame([5000, 1500], [$this->sums()['credits'], $this->sums()['repaid']]);
        foreach ($undo as $correction) {
            $this->corrections->cancel($this->employer, $correction, $this->hr);
        }
        $this->assertSame($plain, $this->sums());
    }

    public function test_the_year_is_the_dc_year_and_people_who_left_are_in_it(): void
    {
        $this->start('2026-12-31 23:59');
        $this->gift($this->ana, 5000);
        app(EmployeeLeaving::class)->left($this->ana, $this->hr);
        $this->travelTo($this->dcTime('2027-01-01 00:00'));
        $ben = $this->person('Ben Example');
        $this->gift($ben, 3000);
        $this->assertSame(5000, $this->sums(2026)['credits']);
        $this->assertSame([[], 3000], [$this->sums(2027), $this->sums(2027, $ben)['credits']]);

        // In January it opens on last year, when W-2s are due; from February on this year.
        $this->get(route('employer.payroll-tax.year'))->assertOk()->assertSee('Everyone, 2026')->assertSee('(left)')->assertDontSee('data-year-open', false);
        $this->travelTo($this->dcTime('2027-02-01 09:00'));
        $this->get(route('employer.payroll-tax.year'))->assertOk()->assertSee('Everyone, 2027')->assertSee('data-year-open', false);
        foreach (['1999', 'x', '2028'] as $bad) {
            $this->get(route('employer.payroll-tax.year', ['year' => $bad]))->assertOk()->assertSee('Everyone, 2027');
            $this->get(route('employer.payroll-tax.year.csv', ['year' => $bad]))->assertRedirect(route('employer.payroll-tax.year'));
        }
        $this->get('/employer/payroll-tax/year?year[]=2026&page=99')->assertOk();
    }

    public function test_only_this_employers_people_and_never_a_building(): void
    {
        $this->start();
        $this->gift($this->ana, 5000);
        $mine = $this->employer;
        $other = $this->makePayrollEmployer('Other Example');
        $this->gift($this->person('Zed Outsider', $other), 9900);
        $this->assertSame([$this->ana->id], array_keys((new PayrollYear($mine, 2026))->people));

        $manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->makeBuilding('Example House', $mine->district_id, 2, $manager);
        $this->actingAsWithoutMembership($manager);
        foreach (['year', 'year.csv', 'sheet'] as $page) {
            $this->assertContains($this->get(route('employer.payroll-tax.'.$page))->getStatusCode(), [302, 403, 404], $page);
        }
    }

    public function test_the_tax_sheet_says_what_payroll_does_and_what_nobody_has_confirmed(): void
    {
        $this->start();
        $this->gift($this->ana, 4321, TaxCover::Employer);
        $html = html_entity_decode($this->get(route('employer.payroll-tax.sheet'))->assertOk()->getContent(), ENT_QUOTES);
        foreach ([PayrollPeriod::DONT_PAY_AGAIN, lcfirst(PayrollPeriod::GROSS_UP), 'Estimate, not tax advice', '$53.83', '$76.51', '$71.07', '$21.07', 'no accountant has confirmed these yet', 'We count them when given.',
            'How should payroll enter credits already given, and the extra pay in a gross-up?'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
        $sheet = str($html)->after('data-tax-sheet')->before('</article>')->toString();
        $this->assertStringNotContainsString('43.21', $sheet);
        $this->assertStringNotContainsString('A.E.', $sheet);
        $this->assertSame(8, substr_count(str($sheet)->after('data-questions')->toString(), '<li>'));
    }

    public function test_employees_read_the_choice_as_it_is_now_and_never_an_amount_or_a_date(): void
    {
        $this->start();
        $login = User::factory()->withoutMembership()->role(Role::Employee)->create();
        $this->ana->forceFill(['user_id' => $login->id])->save();
        OrganizationMembership::ensure($login, Role::Employee, $this->employer);
        $old = $this->gift($this->ana, 5000, null);
        $wallet = fn () => html_entity_decode($this->actingAs($login)->get(route('employee.wallet'))->assertOk()->getContent(), ENT_QUOTES);

        // "Not recorded": the general words only.
        $this->assertStringContainsString(PaycheckNote::GENERAL, $wallet());
        $this->assertStringNotContainsString('data-pay-note', $wallet());

        $change = $this->corrections->changeCover($this->employer, $old, TaxCover::Employer, $this->hr);
        $this->assertStringContainsString(PaycheckNote::for(TaxCover::Employer), $wallet());
        $this->corrections->changeCover($this->employer, $old, TaxCover::Employee, $this->hr);
        $this->assertStringContainsString(PaycheckNote::for(TaxCover::Employee), $wallet());
        $this->assertStringNotContainsString(PaycheckNote::for(TaxCover::Employer), $wallet());
        $this->corrections->givenByMistake($this->employer, $old, $this->hr);
        $this->assertStringNotContainsString('mistake', $wallet(), 'What HR recorded for payroll stays with HR');
        $this->assertNotNull($change);

        foreach ([PaycheckNote::GENERAL, ...array_map(PaycheckNote::for(...), TaxCover::cases())] as $words) {
            $this->assertDoesNotMatchRegularExpression('/\d|\$|%|next pay|will (cover|pay|come|be)|(January|December|month|week)/i', $words);
            $this->assertStringContainsStringIgnoringCase('employer', $words);
        }
    }

    public function test_residents_read_nothing_about_a_paycheck(): void
    {
        $this->start();
        $login = User::factory()->withoutMembership()->role(Role::Employee)->create();
        $building = $this->makeBuilding('Example House', $this->employer->district_id, 1);
        app(CreditLedger::class)->purchase($building, 50000, 'TEST-BUILDING');
        $resident = $building->employees()->orderBy('id')->firstOrFail();
        $resident->forceFill(['user_id' => $login->id])->save();
        OrganizationMembership::ensure($login, Role::Employee, Employer::findOrFail($building->id));
        app(CreditLedger::class)->allocate($building, $resident, 1000, null, Occasion::MoveIn);
        $html = $this->actingAs($login)->followingRedirects()->get(route('employee.wallet'))->assertOk()->getContent();
        foreach (['paycheck', 'pay stub', 'data-pay-note', 'Payroll'] as $words) {
            $this->assertStringNotContainsString($words, $html);
        }
    }

    public function test_a_judge_opens_all_three_and_nobody_else_does(): void
    {
        $this->seed(DatabaseSeeder::class);
        foreach ([[Role::Judge, 200], [Role::EmployerAdmin, 200], [Role::Employee, 403], [Role::Merchant, 403], [Role::BidAdmin, 403]] as [$role, $status]) {
            $this->actingAs($this->signIn($role));
            foreach (['year', 'year.csv', 'sheet'] as $page) {
                $this->get(route('employer.payroll-tax.'.$page))->assertStatus($status);
            }
        }
    }
}
