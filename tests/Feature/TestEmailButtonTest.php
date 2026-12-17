<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\TestEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/** "Send a test email to me" on the platform admin's Home (ADR 0047 step 10). */
class TestEmailButtonTest extends TestCase
{
    use RefreshDatabase, SendsEmail;

    public function test_on_it_sends_one_email_to_the_admin_only(): void
    {
        $this->emailOn();
        $admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'the-admin@inbox.test']);

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-home-card="email"', false)->assertSee('Send a test email to me')->assertDontSee('Unavailable while email is off');
        $this->actingAs($admin)->post(route('admin.email.test'))
            ->assertRedirect(route('admin.dashboard').'#home-email-heading')->assertSessionHas('status');

        Mail::assertSent(TestEmail::class, fn (TestEmail $m) => $m->hasTo('the-admin@inbox.test'));
        Mail::assertSentCount(1);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSee('Last 7 days: 1 sent.');
    }

    public function test_off_the_button_is_disabled_and_nothing_is_sent(): void
    {
        $this->emailOff();
        $admin = User::factory()->role(Role::PlatformAdmin)->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Off (log)')->assertSee('Unavailable while email is off');
        $this->actingAs($admin)->post(route('admin.email.test'))->assertSessionHas('error', 'Test email not sent. Not sent: email is off.');
        Mail::assertNothingSent();
    }

    public function test_other_roles_cannot_send_it(): void
    {
        $this->emailOn();
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Merchant, Role::Employee] as $role) {
            $this->signIn($role);
            $this->post(route('admin.email.test'))->assertForbidden();
        }
        Mail::assertNothingSent();
    }

    public function test_it_is_throttled(): void
    {
        $this->emailOn();
        $admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'throttled.admin@inbox.test']);
        foreach (range(1, 3) as $i) {
            $this->actingAs($admin)->post(route('admin.email.test'))->assertRedirect();
        }
        $this->actingAs($admin)->post(route('admin.email.test'))->assertTooManyRequests();
    }
}
