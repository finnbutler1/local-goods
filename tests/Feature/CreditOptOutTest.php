<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Exceptions\EmployeeOptedOut;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\CreditOptOutChange;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\CreditOptOut;
use App\Support\Confirmations;
use App\Support\DemoLogins;
use App\Support\ParticipatingEmployees;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Employees can stop receiving credits and start again (ADR 0046). While they
 * are opted out every allocation to them is refused on the server, with
 * nothing given or charged; credits already in their wallet stay theirs and
 * can still be spent. Each change is logged (who, when), never with a reason.
 */
class CreditOptOutTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate;

    private Employer $employer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::orderBy('id')->firstOrFail();
        // Plenty of paid credits, so only the opt-out can refuse a gift.
        app(CreditLedger::class)->purchase($this->employer, 1_000_000, 'OPT-OUT-TEST');
    }

    /** Signs in as the employee login (linked to the first employee, Jordan) and returns that employee. */
    private function signInAsEmployee(): Employee
    {
        $user = $this->signIn(Role::Employee);

        return $user->employee()->firstOrFail();
    }

    private function optOut(Employee $employee): void
    {
        app(CreditOptOut::class)->stop($employee, $employee->user ?? User::factory()->role(Role::Employee)->create());
    }

    /** @return array{0: int, 1: int, 2: int} allocations, ledger lines, employer balance */
    private function money(): array
    {
        return [CreditAllocation::count(), CreditLedgerEntry::count(), $this->employer->fresh()->balanceCents()];
    }

    public function test_an_employee_stops_and_starts_receiving_credits_and_each_change_is_logged(): void
    {
        $employee = $this->signInAsEmployee();
        $user = $employee->user;

        $this->get(route('employee.credits'))->assertOk()
            ->assertSee('You receive credits')
            ->assertSee('Stop receiving credits')
            ->assertSee('data-confirm="'.Confirmations::stopReceivingCredits()->dialogId().'"', false)
            ->assertSee('Credits already in your wallet stay yours either way, and you can still spend them. Credits have no expiry date today. The rule for real money isn\'t decided.', false);

        // Without the confirmation: the "are you sure?" page, and nothing changes.
        $this->post(route('employee.credits.update'), ['receive' => '0'])->assertOk()
            ->assertSee('Stop receiving credits?')
            ->assertSee('Credits already in your wallet stay yours and you can still spend them. Credits have no expiry date today. The rule for real money isn\'t decided.');
        $this->assertFalse($employee->fresh()->hasOptedOutOfCredits());
        $this->assertSame(0, CreditOptOutChange::count());

        $this->post(route('employee.credits.update'), ['receive' => '0', 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])
            ->assertRedirect(route('employee.credits'))
            ->assertSessionHas('status', 'You have stopped receiving credits. The credits in your wallet are still yours to spend.');
        $this->assertTrue($employee->fresh()->hasOptedOutOfCredits());

        // Twice changes nothing and logs nothing.
        $this->post(route('employee.credits.update'), ['receive' => '0', 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])
            ->assertSessionHas('status', 'You had already stopped receiving credits. Nothing changed.');
        $this->assertSame(1, CreditOptOutChange::count());

        $this->get(route('employee.credits'))->assertOk()->assertSee('You have stopped receiving credits')->assertSee('Start receiving credits again');
        $this->get(route('employee.wallet'))->assertOk()->assertSee('data-opted-out-notice', false);

        // Start again: no question asked.
        $this->post(route('employee.credits.update'), ['receive' => '1'])
            ->assertSessionHas('status', 'You will receive credits again. Your employer can give you credits from now on.');
        $this->assertFalse($employee->fresh()->hasOptedOutOfCredits());
        $this->get(route('employee.wallet'))->assertOk()->assertDontSee('data-opted-out-notice', false);

        $log = CreditOptOutChange::orderBy('id')->get();
        $this->assertSame([true, false], $log->pluck('opted_out')->all());
        $this->assertSame([$user->id, $user->id], $log->pluck('changed_by_user_id')->all());
        $this->assertSame([$employee->id, $employee->id], $log->pluck('employee_id')->all());
        $this->assertNotNull($log[0]->created_at);
        $this->assertNotContains('reason', Schema::getColumnListing('credit_opt_out_changes'));
    }

    public function test_the_log_is_append_only(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->optOut($employee);
        $row = CreditOptOutChange::firstOrFail();

        $this->assertThrows(fn () => $row->update(['opted_out' => false]), LogicException::class);
        $this->assertThrows(fn () => $row->delete(), LogicException::class);
        $this->assertSame(1, CreditOptOutChange::count());
    }

    public function test_the_account_page_and_menu_link_to_the_setting_for_employees_only(): void
    {
        $this->signInAsEmployee();
        $this->get(route('account'))->assertOk()->assertSee('Change whether you receive credits')->assertSee(route('employee.credits'), false);

        $this->signIn(Role::EmployerAdmin);
        $this->get(route('account'))->assertOk()->assertDontSee('Change whether you receive credits');
        $this->get(route('employee.credits'))->assertForbidden();
        $this->post(route('employee.credits.update'), ['receive' => '0', 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])->assertForbidden();
    }

    public function test_hr_cannot_give_credits_to_an_opted_out_employee_one_by_one_or_by_ticking_them(): void
    {
        $employee = $this->signInAsEmployee();
        $this->optOut($employee);
        $before = $this->money();
        $this->signIn(Role::EmployerAdmin);
        $message = $employee->publicLabel().' has chosen not to receive credits, so nothing was given or charged.';

        foreach ($this->employer->organizationKind()->occasions() as $occasion) {
            $this->post(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => $occasion->value, 'amount' => '25', 'employee_id' => $employee->id])
                ->assertRedirect(route('employer.dashboard').'#allocate')
                ->assertSessionHasErrors(['employee_id' => $message]);
        }

        // Ticked along with others: the whole gift is refused, nobody gets anything.
        $others = $this->employer->employees()->where('id', '!=', $employee->id)->orderBy('id')->take(3)->pluck('id')->all();
        $this->post(route('employer.allocations.store'), ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'selected', 'occasion' => 'monthly', 'amount' => '25', 'employee_ids' => [...$others, $employee->id]])
            ->assertSessionHasErrors(['employee_ids' => $message]);

        $this->assertSame($before, $this->money());
    }

    public function test_the_ledger_refuses_every_direct_allocation_and_writes_nothing(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->optOut($employee);
        $before = $this->money();
        $ledger = app(CreditLedger::class);

        $this->assertThrows(fn () => $ledger->allocate($this->employer, $employee, 500), EmployeeOptedOut::class);
        $this->assertThrows(fn () => $ledger->allocate($this->employer, $employee, 500, now(), Occasion::Birthday), EmployeeOptedOut::class);
        $this->assertThrows(fn () => $ledger->allocateMany($this->employer, [$employee], 500, Occasion::Monthly), EmployeeOptedOut::class);
        $everyone = $this->employer->employees()->orderBy('id')->get();
        $this->assertThrows(fn () => $ledger->allocateMany($this->employer, $everyone, 500, Occasion::Recognition), EmployeeOptedOut::class);

        $this->assertSame($before, $this->money());
    }

    /** Refused before anything about that person is looked at: not even that they opted out. */
    public function test_a_gift_to_another_employers_person_says_only_that(): void
    {
        $mine = $this->employer->employees()->orderBy('id')->firstOrFail();
        $other = Employer::forceCreate(['name' => 'Other Example Employer', 'monthly_allowance_cents' => 5000, 'staff_count' => 10, 'is_demo' => true]);
        $theirs = Employee::forceCreate(['employer_id' => $other->id, 'display_name' => 'Someone Else', 'credits_opted_out_at' => now()]);
        $lines = CreditLedgerEntry::count();

        // Also when the row in hand claims to be ours: the locked one decides.
        foreach ([$theirs, (clone $theirs)->forceFill(['employer_id' => $this->employer->id])] as $given) {
            $this->assertThrows(fn () => app(CreditLedger::class)->allocateMany($this->employer, [$mine, $given], 100, Occasion::Monthly), InvalidArgumentException::class, CreditLedger::NOT_THIS_EMPLOYERS);
        }
        $this->assertSame($lines, CreditLedgerEntry::count());
    }

    public function test_everyone_enrolled_leaves_out_people_who_opted_out(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->optOut($employee);
        $receiving = $this->employer->employees()->count() - 1;
        $this->signIn(Role::EmployerAdmin);

        $this->get(route('employer.dashboard'))->assertOk()
            ->assertSee("Everyone enrolled ({$receiving} people)")
            ->assertSee("1 person has opted out and won't be included.", false);

        $before = CreditAllocation::count();
        // Ids, not the count: on MySQL a rolled-back test never resets AUTO_INCREMENT, so ids run ahead of the count.
        $lastId = (int) CreditAllocation::max('id');
        $this->post(route('employer.allocations.store'), ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'all', 'occasion' => 'recognition', 'amount' => '5'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn (string $s) => str_contains($s, "sent to each of {$receiving} employees"));

        $this->assertSame($before + $receiving, CreditAllocation::count());
        $this->assertSame(0, CreditAllocation::where('employee_id', $employee->id)->where('id', '>', $lastId)->count());
    }

    public function test_an_opt_out_that_lands_between_choosing_and_giving_refuses_the_gift(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->signIn(Role::EmployerAdmin);
        $before = $this->money();

        // A second request opts the employee out just before the gift locks the employee row:
        // after the controller has chosen them (RefreshDatabase's own transaction, level 1) and
        // inside the ledger's transaction (level 2), whichever way the driver quotes the table.
        // The hook runs on the same connection; MysqlCreditOptOutLockTest checks real locking.
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done, $employee) {
            if (! $done && preg_match('/from [`"]employees[`"]/', $sql) && DB::transactionLevel() > 1) {
                $done = true;
                DB::table('employees')->where('id', $employee->id)->update(['credits_opted_out_at' => now()]);
            }
        });

        $this->post(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'monthly', 'amount' => '25', 'employee_id' => $employee->id])
            ->assertSessionHasErrors('employee_id');

        $this->assertTrue($done, 'The competing opt-out ran');
        DB::table('employees')->where('id', $employee->id)->update(['credits_opted_out_at' => null]);
        $this->assertSame($before, $this->money());
    }

    public function test_after_opting_back_in_hr_can_give_credits_again(): void
    {
        $employee = $this->signInAsEmployee();
        $service = app(CreditOptOut::class);
        $service->stop($employee, $employee->user);
        $service->start($employee, $employee->user);

        $this->signIn(Role::EmployerAdmin);
        $balance = $employee->balanceCents();
        $this->post(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '25', 'employee_id' => $employee->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($balance + 2500, $employee->balanceCents());
    }

    public function test_credits_already_in_the_wallet_can_still_be_spent(): void
    {
        $employee = $this->signInAsEmployee();
        $balance = $employee->balanceCents();
        $this->assertGreaterThan(650, $balance);
        $this->optOut($employee);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(6, 'clear', 'A $6.50 coffee is typical.'));

        $this->signInAsEmployee();
        $this->post(route('employee.redeem'), ['merchant_id' => Merchant::where('name', 'Farragut Grind')->value('id'), 'amount' => '6.50'])
            ->assertSessionHasNoErrors();

        $this->assertSame($balance - 650, $employee->fresh()->balanceCents());
        $this->assertTrue($employee->fresh()->hasOptedOutOfCredits());
    }

    public function test_hr_sees_opted_out_with_no_reason_and_cannot_choose_them(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->signIn(Role::EmployerAdmin);
        $this->get(route('employer.dashboard'))->assertOk()->assertDontSee('data-opted-out', false)->assertDontSee('Opted out');

        $this->optOut($employee);
        $html = $this->get(route('employer.dashboard'))->assertOk()
            ->assertSee('data-opted-out-note', false)
            ->assertSee('means the employee has chosen not to receive credits, so you can\'t give them any. Credits they already have stay theirs.', false)
            ->getContent();

        // The one-person list: their option is disabled and says Opted out, by initials and staff number only.
        $this->assertMatchesRegularExpression('/<option value="'.$employee->id.'"[^>]*disabled[^>]*data-opted-out\s*>\s*'.preg_quote(e($employee->publicLabel()), '/').'[^<]*· Opted out/', $html);
        // The tick list: their checkbox is disabled and labelled.
        $this->assertMatchesRegularExpression('/name="employee_ids\[\]" value="'.$employee->id.'"[^>]*disabled[^>]*data-opted-out/', $html);
        $this->assertStringNotContainsString($employee->display_name, $html);
        $this->assertSame(2, preg_match_all('/data-opted-out(?![-\w])/', $html), 'Only this employee, in both lists');
    }

    public function test_judges_cannot_change_anyones_setting(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->signInAsEmployee();
        $this->signIn(Role::Judge);

        $this->get(route('judge.view-as', 'employee'))->assertRedirect();
        $this->get(route('employee.credits'))->assertOk()
            ->assertSee('Read-only: judges can\'t change anyone\'s setting.', false)
            ->assertSee('disabled', false);

        foreach (['0', '1'] as $receive) {
            $this->post(route('employee.credits.update'), ['receive' => $receive, 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])->assertForbidden();
        }

        $this->assertFalse($employee->fresh()->hasOptedOutOfCredits());
        $this->assertSame(0, CreditOptOutChange::count());
    }

    public function test_the_shared_demo_employee_login_sees_the_setting_but_cannot_change_it_on_the_live_site(): void
    {
        $shared = User::factory()->role(Role::Employee)->create(['email' => config('demo.accounts.employee.email')]);
        $employee = Employee::orderBy('id')->firstOrFail();
        $employee->update(['user_id' => $shared->id]);
        $this->assertTrue(DemoLogins::isSharedLogin($shared));
        $this->actingAs($shared);

        $this->get(route('employee.credits'))->assertOk()
            ->assertSee('Stop receiving credits')
            ->assertSee('data-shared-login-note', false)
            ->assertSee('Not available on the shared demo account — try it in', false)
            ->assertSee('aria-describedby="shared-login-note"', false)
            ->assertSee('disabled', false);

        $this->post(route('employee.credits.update'), ['receive' => '0', 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])
            ->assertRedirect(route('employee.credits'))
            ->assertSessionHas('error', DemoLogins::CREDITS_SETTING_LOCKED);
        $this->assertFalse($employee->fresh()->hasOptedOutOfCredits());

        // Starting again is refused too (opted out some other way, e.g. by an earlier build).
        app(CreditOptOut::class)->stop($employee, User::factory()->create());
        $this->post(route('employee.credits.update'), ['receive' => '1'])
            ->assertSessionHas('error', DemoLogins::CREDITS_SETTING_LOCKED);
        $this->assertTrue($employee->fresh()->hasOptedOutOfCredits());
        $this->assertSame(1, CreditOptOutChange::count(), 'Only the change made outside the shared login');
    }

    public function test_other_employee_logins_see_no_shared_login_note(): void
    {
        $this->signInAsEmployee();
        $this->get(route('employee.credits'))->assertOk()->assertDontSee('data-shared-login-note', false)->assertDontSee('shared-login-note', false);
    }

    public function test_the_payroll_report_still_lists_credits_given_before_the_opt_out(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $this->signIn(Role::EmployerAdmin);
        $range = ['from' => '2026-08-01', 'to' => '2026-10-31'];
        $before = $this->get(route('employer.payroll.csv', $range))->assertOk()->streamedContent();
        $this->assertStringContainsString($employee->publicNumber(), $before);

        $this->optOut($employee);
        $this->assertSame($before, $this->get(route('employer.payroll.csv', $range))->assertOk()->streamedContent());
    }

    public function test_an_opted_out_employee_who_received_nothing_is_not_counted_for_the_employer_fee(): void
    {
        [$a, $b, $c] = $this->employer->employees()->orderBy('id')->take(3)->get()->all();
        $ledger = app(CreditLedger::class);
        $at = fn (string $dc) => Carbon::parse($dc, 'America/New_York')->utc();

        // February: B opts out before anything is given; A and C get credits; B's gift is refused.
        $this->optOut($b);
        $ledger->allocate($this->employer, $a, 100, $at('2027-02-02 09:00'));
        $ledger->allocate($this->employer, $c, 100, $at('2027-02-02 09:00'));
        $this->assertThrows(fn () => $ledger->allocate($this->employer, $b, 100, $at('2027-02-02 09:00')), EmployeeOptedOut::class);

        $this->assertSame(2, ParticipatingEmployees::lastMonth($this->employer, Carbon::parse('2027-03-10 12:00', 'America/New_York')));

        // March: C received credits on the 2nd and opted out on the 20th. C did receive credits in March, so C counts for March.
        $ledger->allocate($this->employer, $a, 100, $at('2027-03-02 09:00'));
        $ledger->allocate($this->employer, $c, 100, $at('2027-03-02 09:00'));
        $this->optOut($c);

        $this->assertSame(2, ParticipatingEmployees::lastMonth($this->employer, Carbon::parse('2027-04-10 12:00', 'America/New_York')));
        $this->assertSame(0, CreditAllocation::where('employee_id', $b->id)->where('allocated_at', '>=', $at('2027-02-01 00:00'))->count());
    }
}
