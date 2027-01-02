<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Enums\Role;
use App\Exceptions\EmployeeCantReceive;
use App\Mail\LeftEmployerEmail;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\EmployeeLeavingChange;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\EmployeeLeaving;
use App\Services\EmployerMetrics;
use App\Services\Memberships\RevokeMembership;
use App\Services\RedemptionService;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Someone leaves their job (ADR 0061): new gifts stop, and nothing else does.
 * The wallet, its credits, the sign-in and the history stay theirs, and HR
 * never learns whether any credits are left. OldWorkMailboxTest covers the
 * mailbox their old employer now controls.
 */
class EmployeeLeavingTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SeedsOnAFixedDate, SendsEmail;

    private Employer $employer;

    private User $hr;

    private Employee $person;

    private User $login;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::orderBy('id')->firstOrFail();
        app(CreditLedger::class)->purchase($this->employer, 1_000_000, 'LEAVING-TEST');
        $this->person = $this->employer->employees()->whereNull('user_id')->orderByDesc('id')->firstOrFail();
        $this->login = User::factory()->role(Role::Employee)->create(['email' => 'pat.worker@oldjob.test', 'name' => 'Pat Worker']);
        $this->person->update(['user_id' => $this->login->id]);
        OrganizationMembership::ensure($this->login, Role::Employee, $this->employer);
        $this->hr = $this->hrAdmin();
    }

    private function markLeft(?Employee $who = null)
    {
        return $this->actingAs($this->hr)->post(route('employer.roster.left', $who ?? $this->person), ['confirmed' => Confirmations::EMPLOYEE_LEFT]);
    }

    public function test_new_gifts_stop_everywhere_and_nothing_else_changes(): void
    {
        $balance = $this->person->balanceCents();
        $lines = DB::table('credit_ledger_entries')->count();
        $this->travelTo('2027-03-03 17:00:00');

        $this->post(route('employer.roster.left', $this->person))->assertOk()->assertSee('Mark '.$this->person->publicLabel().' as left?')->assertSee('Nothing has changed yet');
        $this->assertFalse($this->person->fresh()->hasLeft());
        $this->markLeft()->assertRedirect(route('employer.people').'#roster')->assertSessionHas('status');

        $this->assertTrue($this->person->refresh()->hasLeft());
        $this->assertSame([[$this->person->id, true, $this->hr->id]], EmployeeLeavingChange::all()->map(fn ($c) => [$c->employee_id, $c->left, $c->changed_by_user_id])->all());
        $this->assertAudited(AuditAction::EmployeeLeavingChanged, $this->hr, $this->person, ['left' => true]);
        $this->assertSame([$balance, $lines], [$this->person->balanceCents(), DB::table('credit_ledger_entries')->count()], 'No money line is written');
        $this->assertTrue($this->login->memberships()->sole()->isActive());
        $this->get(route('employer.people'))->assertSee('Left on March 3, 2027')->assertSee("They're back");

        // Refused one by one, in a list, straight through the ledger, and left out of "Everyone enrolled".
        $gift = ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'monthly', 'amount' => '5'];
        $this->post(route('employer.allocations.store'), $gift + ['employee_id' => $this->person->id])->assertSessionHasErrors(['employee_id' => $this->person->publicLabel().' has left, so nothing was given or charged.']);
        $this->post(route('employer.allocations.store'), ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'selected', 'employee_ids' => $this->employer->employees()->pluck('id')->all()] + $gift)->assertSessionHasErrors('employee_ids');
        $this->assertSame($lines, DB::table('credit_ledger_entries')->count(), 'Nobody in the list got any');
        try {
            app(CreditLedger::class)->allocate($this->employer, $this->person, 500);
            $this->fail('The ledger gave credits to someone who left.');
        } catch (EmployeeCantReceive) {
        }
        $given = CreditAllocation::max('id');
        $this->post(route('employer.allocations.store'), ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'all'] + $gift)->assertSessionHasNoErrors();
        $got = CreditAllocation::where('id', '>', $given)->pluck('employee_id');
        $this->assertCount($this->employer->employees()->count() - 1, $got);
        $this->assertNotContains($this->person->id, $got);
        $this->get(route('employer.dashboard'))->assertOk()->assertDontSee($this->person->publicLabel().' ·');

        // Back: gifts work again. Pressing either twice changes nothing.
        $this->post(route('employer.roster.back', $this->person))->assertSessionHas('status');
        $this->post(route('employer.roster.back', $this->person))->assertSessionHas('status', $this->person->publicLabel()." wasn't marked as left.");
        $this->assertSame([true, false], EmployeeLeavingChange::orderBy('id')->pluck('left')->all());
        app(CreditLedger::class)->allocate($this->employer, $this->person->fresh(), 500);
        $this->assertSame($balance + 500, $this->person->balanceCents());
    }

    public function test_they_can_still_sign_in_see_their_wallet_and_spend(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->markLeft();
        $this->app['auth']->forgetGuards();

        $this->post('/login', ['email' => 'pat.worker@oldjob.test', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get(route('wallet'))->assertOk()->assertSee('You left '.$this->employer->name)->assertSee('The credits here are still yours to spend')
            ->assertSee('Log out of all other devices')->assertDontSee('added each month by');
        $before = $this->person->balanceCents();
        $paid = app(RedemptionService::class)->redeem($this->person->fresh(), Merchant::where('name', 'Farragut Grind')->firstOrFail(), 650);
        $this->assertSame(Redemption::STATUS_APPROVED, $paid->status);
        $this->assertSame($before - 650, $this->person->balanceCents());
    }

    /** From the wallet, not only the email: the work laptop may still be signed in. */
    public function test_the_wallet_logs_out_other_devices_and_nobody_else_sees_the_button(): void
    {
        $this->actingAs($this->login)->get(route('wallet'))->assertOk()->assertDontSee('Log out of all other devices');
        $this->markLeft();
        $this->actingAs($this->login);
        $page = route('explore');
        $this->get(route('explore'))->assertOk()->assertSee('Log out of all other devices');
        $this->get(route('wallet'))->assertOk()->assertSee('Log out of all other devices');
        $this->from($page)->post(route('account.other-devices'), ['other_devices_password' => 'wrong', 'from' => 'wallet'])->assertRedirect($page)->assertSessionHasErrors('other_devices_password', null, 'otherDevices');
        $this->from($page)->post(route('account.other-devices'), ['other_devices_password' => 'password', 'from' => 'wallet'])->assertRedirect($page)->assertSessionHas('status', 'Logged out of all other devices. You are still logged in here.');
    }

    /** HR reads the same words whether the wallet is empty or full, and no spending figure moves. */
    public function test_hr_never_learns_whether_credits_are_left_and_no_spending_figure_moves(): void
    {
        $empty = $this->employer->employees()->whereNull('user_id')->orderBy('id')->firstOrFail();
        DB::table('credit_ledger_entries')->where('employee_id', $empty->id)->delete();
        app(CreditLedger::class)->allocate($this->employer, $this->person, 12_345);
        $figures = fn () => array_diff_key(app(EmployerMetrics::class)->for($this->employer->fresh()), ['enrolled' => 1]);
        $before = $figures();

        $replies = collect([$empty, $this->person])->map(function (Employee $e) {
            $this->markLeft($e);

            return str_replace($e->publicLabel(), 'WHO', (string) session('status'));
        });
        $this->assertSame($replies[0], $replies[1]);
        $page = $this->get(route('employer.people'))->assertOk()->getContent();
        foreach ([$this->person->balanceCents(), 12_345] as $cents) {
            $this->assertStringNotContainsString(Money::format($cents), $page);
        }
        $this->assertEquals($before, $figures());
    }

    public function test_they_are_emailed_what_stays_theirs_with_no_link(): void
    {
        $this->emailOn();
        $this->markLeft();

        Mail::assertSent(LeftEmployerEmail::class, 1);
        Mail::assertSent(LeftEmployerEmail::class, function (LeftEmployerEmail $mail) {
            $html = $mail->render();
            $mail->assertSeeInText($this->employer->name.' told us you no longer work there')->assertSeeInText('Log out of all other devices')->assertSeeInText('move your sign-in');
            foreach ([$html, view('mail.left-employer-text', ['employerName' => 'X', 'building' => false, 'canReset' => false, 'links' => false, 'subjectLine' => 'S', 'footerLine' => 'F', 'unsubscribeUrl' => null, 'category' => null])->render()] as $body) {
                $this->assertDoesNotMatchRegularExpression('/https?:|href=|www\.|uselocalgoods/i', $body);
            }

            return $mail->hasTo('pat.worker@oldjob.test');
        });
        // Someone who never signed in has no address we know.
        $this->markLeft($this->rosterRow());
        Mail::assertSent(LeftEmployerEmail::class, 1);
    }

    public function test_removing_access_warns_points_to_theyve_left_and_stops_gifts(): void
    {
        $membership = $this->login->memberships()->sole();
        $this->get(route('employer.memberships.edit', $membership))->assertOk()
            ->assertSee("They won't be able to reach credits you already gave them")->assertSee('Did they leave their job?');
        app(RevokeMembership::class)->revoke($membership, $this->hr, 'Added by mistake');

        $this->assertNotContains($this->person->id, $this->employer->employees()->receivingCredits()->pluck('id'));
        $this->get(route('employer.dashboard'))->assertOk()->assertSee('no access to their wallet and won\'t be included', false);
        $this->expectException(EmployeeCantReceive::class);
        app(CreditLedger::class)->allocateMany($this->employer, [$this->person->fresh()], 500, Occasion::Monthly);
    }

    public function test_only_their_own_hr_admin_and_never_themselves(): void
    {
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 5, 'district_id' => $this->employer->district_id]);
        $theirs = $this->rosterRow($other);
        $this->actingAs($this->hr)->post(route('employer.roster.left', $theirs), ['confirmed' => Confirmations::EMPLOYEE_LEFT])->assertNotFound();
        $this->post(route('employer.roster.back', $theirs))->assertNotFound();

        // An HR admin with a wallet of their own can't, and another HR admin can.
        $mine = $this->rosterRow();
        $mine->update(['user_id' => $this->hr->id]);
        OrganizationMembership::ensure($this->hr, Role::Employee, $this->employer);
        $this->withSession([CurrentOrganization::SESSION_KEY => $this->hr->memberships()->where('role', Role::EmployerAdmin)->value('id')]);
        $this->markLeft($mine)->assertSessionHas('error', EmployeeLeaving::NOT_YOURSELF);
        $second = User::factory()->role(Role::EmployerAdmin)->create();
        $this->actingAs($second)->post(route('employer.roster.left', $mine), ['confirmed' => Confirmations::EMPLOYEE_LEFT])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'They still have HR admin access'));

        // The shared demo login may look on live, never change it. Employees and judges can't either.
        config(['demo.accounts.employer_admin.email' => $this->hr->email]);
        $this->assertTrue(DemoLogins::isSharedLogin($this->hr));
        $this->withSession([CurrentOrganization::SESSION_KEY => $this->hr->memberships()->where('role', Role::EmployerAdmin)->value('id')]);
        $this->markLeft()->assertForbidden();
        $this->actingAs($this->login)->post(route('employer.roster.left', $this->person))->assertForbidden();
        $this->assertFalse($this->person->fresh()->hasLeft());
    }

    public function test_the_log_only_grows(): void
    {
        $this->markLeft();
        $line = EmployeeLeavingChange::sole();
        foreach ([fn () => $line->update(['left' => false]), fn () => $line->delete()] as $change) {
            try {
                $change();
                $this->fail('Changed');
            } catch (LogicException) {
            }
        }
        $this->assertTrue(EmployeeLeavingChange::sole()->left);
    }
}
