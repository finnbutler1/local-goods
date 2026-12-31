<?php

namespace Tests\Feature;

use App\Models\CreditAllocation;
use App\Models\CreditOptOutChange;
use App\Models\Employee;
use App\Models\User;
use App\Support\Confirmations;
use App\Support\DemoLogins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * "Try it yourself" (ADR 0045): Jordan can stop receiving credits inside a
 * sandbox (ADR 0046), and HR's Give credits then refuses, all in the
 * sandbox's own file. Starting again lets HR give credits again.
 */
class SandboxCreditOptOutTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    public function test_jordan_opts_out_in_a_sandbox_and_give_credits_refuses(): void
    {
        $this->startSandbox();
        $jordan = $this->insideSandbox(fn () => Employee::whereHas('user', fn ($q) => $q->where('email', 'employee@sandbox.invalid'))->firstOrFail());
        $this->assertStringStartsWith('Jordan Rivera', $jordan->display_name);

        $this->switchRole('employee');
        $this->sandboxGet(route('employee.wallet'))->assertOk()->assertSee(route('employee.credits'), false);
        $this->sandboxGet(route('employee.credits'))->assertOk()->assertSee('Stop receiving credits')
            ->assertDontSee('data-shared-login-note', false);
        $this->sandboxPost(route('employee.credits.update'), ['receive' => '0', 'confirmed' => Confirmations::STOP_RECEIVING_CREDITS])
            ->assertRedirect(route('employee.credits'));
        $this->assertTrue($this->insideSandbox(fn () => $jordan->fresh()->hasOptedOutOfCredits()));
        $this->assertSame(1, $this->insideSandbox(fn () => CreditOptOutChange::count()));
        $this->assertSame(0, CreditOptOutChange::count(), 'Nothing on the live database');

        $this->switchRole('employer');
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertSee('· Opted out');
        $allocations = $this->insideSandbox(fn () => CreditAllocation::count());
        $balance = $this->insideSandbox(fn () => $jordan->balanceCents());
        $this->sandboxPost(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '100', 'employee_id' => $jordan->id])
            ->assertSessionHasErrors(['employee_id' => $jordan->publicLabel().' has chosen not to receive credits, so nothing was given or charged.']);
        $this->assertSame($allocations, $this->insideSandbox(fn () => CreditAllocation::count()));
        $this->assertSame($balance, $this->insideSandbox(fn () => $jordan->balanceCents()));

        // Start again, and HR can give credits.
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.credits.update'), ['receive' => '1'])->assertRedirect(route('employee.credits'));
        $this->switchRole('employer');
        $this->sandboxPost(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '100', 'employee_id' => $jordan->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($balance + 10000, $this->insideSandbox(fn () => $jordan->balanceCents()));
    }

    public function test_the_shared_login_rule_never_applies_inside_a_sandbox(): void
    {
        $shared = new User(['email' => config('demo.accounts.employee.email')]);
        $this->assertFalse(DemoLogins::mayChangeCreditSetting($shared), 'Live site: refused');

        $this->startSandbox();
        $this->assertTrue($this->insideSandbox(fn () => DemoLogins::mayChangeCreditSetting($shared)), 'Inside a sandbox: allowed');
        $this->assertFalse(DemoLogins::mayChangeCreditSetting($shared), 'Live again once the sandbox request ends');
    }
}
