<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\CreditOptOut;
use App\Services\EmployeeGroups;
use App\Services\EmployeeLeaving;
use App\Services\MonthlyGifts;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/**
 * "Repeat last month" (ADR 0061): the list, the approval, and every reason
 * nobody gets anything. MysqlMonthlyGiftsRaceTest has two HR admins approve at
 * the same moment, in two processes.
 */
class MonthlyGiftsTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase;

    private Employer $employer;

    private User $hr;

    /** @var array<string, Employee> */
    private array $people = [];

    /**
     * The worked example. December: Ana, Ben, Cam, Dee and Eli got $150 each. Then Ben's group
     * went from $150 to $200, Cam left, Dee opted out, and Fay is new. $300 is left to give.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dc('2026-12-02 10:00'));
        $this->employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 10, 'district_id' => $this->inTheDistrict()['district_id']]);
        $this->hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($this->hr, Role::EmployerAdmin, $this->employer);
        foreach (['Ana Test', 'Ben Test', 'Cam Test', 'Dee Test', 'Eli Test'] as $name) {
            $this->people[substr($name, 0, 3)] = Employee::create(['employer_id' => $this->employer->id, 'display_name' => $name]);
        }
        $groups = app(EmployeeGroups::class);
        $managers = $groups->add($this->employer, 'Managers', 15000, $this->hr);
        $groups->move($this->employer, [$this->people['Ben']->id], $managers, $this->hr);
        app(CreditLedger::class)->purchase($this->employer, 105000, 'EXAMPLE-1');
        app(CreditLedger::class)->allocateMany($this->employer, $this->people, 15000, Occasion::Monthly);

        $this->travelTo($this->dc('2026-12-20 10:00'));
        $groups->change($managers, 'Managers', 20000, $this->hr);
        app(EmployeeLeaving::class)->left($this->people['Cam'], $this->hr);
        app(CreditOptOut::class)->stop($this->people['Dee'], $this->hr);
        $this->people['Fay'] = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Fay Test']);
        $this->travelTo($this->dc('2027-01-04 10:00'));
        $this->actingAs($this->hr);
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function plan(string $at = 'now'): array
    {
        return app(MonthlyGifts::class)->plan($this->employer->fresh(), $at === 'now' ? now() : $this->dc($at));
    }

    /** @return array<string, array{string, int, ?int}> */
    private function rows(array $plan): array
    {
        return collect($plan['rows'])->mapWithKeys(fn ($r) => [substr($r['employee']->display_name, 0, 3) => [$r['status'], $r['cents'], $r['last_cents']]])->all();
    }

    /** @param  list<string>  $who */
    private function approve(array $who, ?array $plan = null, array $with = [])
    {
        $plan ??= $this->plan();

        return $this->post(route('employer.monthly.store'), $with + ['tax_cover' => 'employee', 'month' => $plan['month']->format('Y-m'), 'seen' => $plan['seen'], 'employee_ids' => array_map(fn ($n) => (string) $this->people[$n]->id, $who)]);
    }

    /** @return array{int, int, int} */
    private function counts(): array
    {
        return [CreditAllocation::count(), CreditLedgerEntry::count(), CreditPurchase::count()];
    }

    private function assertNothingGiven(callable $do, string $why): void
    {
        $before = $this->counts();
        $do()->assertRedirect(route('employer.monthly'))->assertSessionHas('error', $why);
        $this->assertSame($before, $this->counts(), 'Not one line was written');
    }

    public function test_the_worked_example_from_the_list_to_the_ledger_lines(): void
    {
        $plan = $this->plan();
        $this->assertSame([
            'Ana' => [MonthlyGifts::REPEAT, 15000, 15000],
            'Ben' => [MonthlyGifts::REPEAT, 20000, 15000],
            'Cam' => [MonthlyGifts::LEFT, 15000, 15000],
            'Dee' => [MonthlyGifts::OPTED_OUT, 15000, 15000],
            'Eli' => [MonthlyGifts::REPEAT, 15000, 15000],
            'Fay' => [MonthlyGifts::NEW, 15000, null],
        ], $this->rows($plan));
        $this->assertSame([30000, true], [$plan['balance'], $plan['open']]);

        // $500 is ticked and $300 is there: the page says $200 is missing, and the link only fills in the form.
        $page = $this->get(route('employer.monthly'))->assertOk()->assertSee('Buy the missing')->assertSee('$200.00')->assertSee('Amount changed')
            ->assertSee('New: tick to include')->assertSee('Left: gets nothing')->assertSee('Opted out: gets nothing')->assertDontSee('Managers')->assertDontSee('Ana Test');
        $this->assertSame(3, preg_match_all('/name="employee_ids\[\]"[^>]* checked/', $page->getContent()), 'The new person isn\'t ticked');
        $this->get(route('employer.dashboard', ['buy' => '200.00']))->assertOk()->assertSee('value="200.00"', false);
        $this->get(route('employer.dashboard', ['buy' => '1"><b>']))->assertOk()->assertDontSee('value="1&quot;', false);

        $this->assertNothingGiven(fn () => $this->approve(['Ana', 'Ben', 'Eli']), 'That needs $500.00 but only $300.00 of paid credits is available. Buy more credits first.');

        // HR buys $350 and ticks Fay too. The list it had open is out of date now.
        app(CreditLedger::class)->purchase($this->employer, 35000, 'EXAMPLE-2');
        $this->assertNothingGiven(fn () => $this->approve(['Ana', 'Ben', 'Eli', 'Fay'], $plan), MonthlyGifts::CHANGED);

        $last = (int) CreditLedgerEntry::max('id');
        $this->approve(['Ana', 'Ben', 'Eli', 'Fay'])->assertRedirect(route('employer.monthly'))
            ->assertSessionHas('status', "Done: January's credits went to 4 people, $650.00 in all. They can spend them now.");
        $lines = CreditLedgerEntry::where('id', '>', $last)->orderBy('id')->get()
            ->map(fn ($l) => [$l->employer_id ? 'employer' : substr(Employee::find($l->employee_id)->display_name, 0, 3), $l->type, $l->amount_cents, $l->description])->all();
        $this->assertSame([
            ['employer', 'allocation_out', -15000, 'Credits given to an employee'], ['Ana', 'allowance', 15000, 'Allowance from Example Employer (January)'],
            ['employer', 'allocation_out', -20000, 'Credits given to an employee'], ['Ben', 'allowance', 20000, 'Allowance from Example Employer (January)'],
            ['employer', 'allocation_out', -15000, 'Credits given to an employee'], ['Eli', 'allowance', 15000, 'Allowance from Example Employer (January)'],
            ['employer', 'allocation_out', -15000, 'Credits given to an employee'], ['Fay', 'allowance', 15000, 'Allowance from Example Employer (January)'],
        ], $lines);
        $this->assertSame([0, 30000, 35000, 15000, 15000, 30000, 15000], [$this->employer->balanceCents(), ...array_map(fn ($p) => $p->balanceCents(), array_values($this->people))]);
        $this->assertAudited(AuditAction::CreditsGiven, $this->hr, $this->employer, ['employees' => 4, 'total_cents' => 65000, 'occasion' => 'monthly']);
        $this->assertTrue(app(SolvencyCheck::class)->now()->isBalanced());

        // Once only: nobody is left to tick, and January is done.
        $this->get(route('employer.monthly'))->assertOk()->assertSee('January 2027 is done.')->assertDontSee('Approve and give');
        $this->assertNothingGiven(fn () => $this->approve(['Ana']), MonthlyGifts::CHANGED);
    }

    public function test_anything_that_changed_since_hr_looked_gives_nobody_anything(): void
    {
        app(CreditLedger::class)->purchase($this->employer, 100000, 'EXAMPLE-2');
        $groups = app(EmployeeGroups::class);
        $changes = [
            'someone left' => fn () => app(EmployeeLeaving::class)->left($this->people['Eli'], $this->hr),
            'someone is back' => fn () => app(EmployeeLeaving::class)->back($this->people['Cam'], $this->hr),
            'someone not ticked opted out' => fn () => app(CreditOptOut::class)->stop($this->people['Fay'], $this->hr),
            'a group\'s amount' => fn () => $groups->change($this->people['Ben']->fresh()->group, 'Managers', 21000, $this->hr),
            'someone moved' => fn () => $groups->move($this->employer, [$this->people['Ana']->id], $this->people['Ben']->fresh()->group, $this->hr),
            'the standard amount' => fn () => $this->employer->update(['monthly_allowance_cents' => 16000]),
            'the budget' => fn () => $this->employer->update(['monthly_budget_cents' => 900000]),
            'a gift by hand' => fn () => app(CreditLedger::class)->allocateMany($this->employer, [$this->people['Ana']], 15000, Occasion::Monthly),
            'credits given for a birthday' => fn () => app(CreditLedger::class)->allocateMany($this->employer, [$this->people['Ben']], 500, Occasion::Birthday),
            'a new person' => fn () => Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Gil Test']),
        ];
        foreach ($changes as $what => $change) {
            $plan = $this->plan();
            $change();
            $this->assertNotSame($plan['seen'], $this->plan()['seen'], $what);
            $this->assertNothingGiven(fn () => $this->approve(['Ben'], $plan), MonthlyGifts::CHANGED);
        }
        // Someone who got this month's gift by hand isn't given another.
        $this->assertSame(MonthlyGifts::DONE, $this->rows($this->plan())['Ana'][0]);
    }

    public function test_who_may_be_ticked_is_never_taken_from_the_form(): void
    {
        app(CreditLedger::class)->purchase($this->employer, 100000, 'EXAMPLE-2');
        foreach (['Cam', 'Dee'] as $cant) {
            $this->assertNothingGiven(fn () => $this->approve(['Ana', $cant]), MonthlyGifts::CHANGED);
        }
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 100, 'staff_count' => 1, 'district_id' => $this->employer->district_id]);
        $this->people['Zed'] = Employee::create(['employer_id' => $other->id, 'display_name' => 'Zed Test']);
        $this->assertNothingGiven(fn () => $this->approve(['Ana', 'Zed']), MonthlyGifts::CHANGED);
        $this->assertNothingGiven(fn () => $this->approve(['Ana'], app(MonthlyGifts::class)->plan($other, now())), MonthlyGifts::CHANGED);
        $this->post(route('employer.monthly.store'), ['tax_cover' => 'employee', 'month' => '2027-01', 'seen' => $this->plan()['seen']])->assertSessionHasErrors(['employee_ids' => MonthlyGifts::NOBODY]);
        // An amount sent along changes nothing.
        $this->approve(['Ana'], null, ['amount' => '9999', 'cents' => [$this->people['Ana']->id => 999999]])->assertSessionHas('status');
        $this->assertSame(15000, CreditAllocation::latest('id')->first()->amount_cents);
    }

    public function test_it_looks_ahead_and_opens_on_the_first_in_dc(): void
    {
        app(CreditLedger::class)->purchase($this->employer, 100000, 'EXAMPLE-2');
        $this->approve(['Ana', 'Ben', 'Eli'])->assertSessionHas('status');
        // 11:30 pm on Jan 31 in DC is already February in UTC.
        $this->travelTo($this->dc('2027-01-31 23:30'));
        $this->get(route('employer.monthly', ['month' => 'next']))->assertOk()->assertSee('Only a look ahead.')->assertSee('You can approve it from February 1')->assertDontSee('Approve and give');
        $ahead = $this->plan('2027-02-01 00:00');
        $this->assertFalse($ahead['open']);
        $this->assertNothingGiven(fn () => $this->approve(['Ana'], $ahead), MonthlyGifts::NOT_YET);

        // The same list, opened early and approved a minute after midnight.
        $this->travelTo($this->dc('2027-02-01 00:01'));
        $this->approve(['Ana'], $ahead)->assertSessionHas('status', "Done: February's credits went to 1 person, $150.00 in all. They can spend them now.");
        // And a January list can't be approved in February.
        $this->assertNothingGiven(fn () => $this->approve(['Fay'], $this->plan('2027-01-15 12:00')), MonthlyGifts::CHANGED);

        // Someone who missed a month isn't ticked, and isn't called new. Someone who left before last month is gone.
        $rows = $this->rows($this->plan('2027-03-01 12:00'));
        $this->assertSame([MonthlyGifts::REPEAT, MonthlyGifts::SKIPPED, MonthlyGifts::NEW], [$rows['Ana'][0], $rows['Ben'][0], $rows['Fay'][0]]);
        $this->assertArrayNotHasKey('Cam', $rows);
    }

    public function test_over_the_budget_gives_nobody_anything(): void
    {
        app(CreditLedger::class)->purchase($this->employer, 100000, 'EXAMPLE-2');
        $this->employer->update(['monthly_budget_cents' => 40000]);
        $this->get(route('employer.monthly'))->assertOk()->assertSee("over this month's budget", false)->assertSee('$100.00');
        $this->assertNothingGiven(fn () => $this->approve(['Ana', 'Ben', 'Eli']), 'That needs $500.00 but only $400.00 is left in this month\'s budget.');
        $this->approve(['Ana', 'Ben'])->assertSessionHas('status');
    }

    public function test_someone_whose_access_was_removed_gets_nothing_and_an_old_gift_without_an_occasion_counts(): void
    {
        $login = User::factory()->role(Role::Employee)->withoutMembership()->create();
        $this->people['Ana']->forceFill(['user_id' => $login->id])->save();
        CreditAllocation::where('employee_id', $this->people['Eli']->id)->update(['occasion' => null]);
        $rows = $this->rows($this->plan());
        $this->assertSame([MonthlyGifts::NO_ACCESS, MonthlyGifts::REPEAT], [$rows['Ana'][0], $rows['Eli'][0]]);
        $this->assertNothingGiven(fn () => $this->approve(['Ana']), MonthlyGifts::CHANGED);
    }

    public function test_looking_writes_nothing_and_judges_only_look(): void
    {
        $before = $this->counts();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^(insert|update|delete)/i', $q->sql) && ! str_contains($q->sql, 'sessions') && ! str_contains($q->sql, 'last_seen_at')) {
                $writes[] = $q->sql;
            }
        });
        $this->get(route('employer.monthly'))->assertOk();
        $this->get(route('employer.monthly', ['month' => 'next']))->assertOk();
        $this->assertSame([[], $before], [$writes, $this->counts()]);
        $this->assertStringNotContainsString('monthly', file_get_contents(base_path('routes/console.php')), 'Nothing is scheduled');
    }
}
