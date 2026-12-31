<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PaymentLimitChange;
use App\Models\User;
use App\Services\DemoResetter;
use App\Services\PaymentLimitPasswordNeeded;
use App\Services\PaymentLimitSettings;
use App\Support\PaymentLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SetsPaymentLimits;
use Tests\TestCase;

/**
 * Payment Limits (ADR 0053): only the platform admin changes them, in two
 * steps, with a reason. Raising one asks for the password again, lowering
 * doesn't. Every change is an audit row.
 */
class PaymentLimitSettingsTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SetsPaymentLimits;

    private const PASSWORD = 'example-admin-password';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create(['name' => 'Pat Admin', 'password' => Hash::make(self::PASSWORD)]);
        $this->actingAs($this->admin);
    }

    /** @return array<string, mixed> what the confirm form sends */
    private function confirm(int $payment, int $daily, array $with = []): array
    {
        return $with + ['payment_cents' => $payment, 'daily_cents' => $daily, 'reason' => 'Example reason.',
            'reviewed_change_id' => PaymentLimitChange::max('id'), 'confirm' => '1'];
    }

    public function test_it_starts_at_50_and_75_and_says_who_set_it(): void
    {
        $this->get(route('admin.payment-limits'))->assertOk()
            ->assertSeeInOrder(['Current limits', '$50.00', '$75.00', 'Every change', 'Local Goods', 'None → $50.00 / $75.00', 'Set when the limit was introduced.']);
    }

    public function test_lowering_needs_a_review_and_a_reason_but_no_password(): void
    {
        $this->post(route('admin.payment-limits.review'), ['payment' => '40', 'daily' => '60.50', 'reason' => 'Fewer surprises.'])->assertOk()
            ->assertSee('Check the change')->assertSee('$40.00 for one payment, $60.50 in 24 hours')->assertDontSee('limits_password', false);
        $this->assertSame(1, PaymentLimitChange::count(), 'The review writes nothing');

        $this->post(route('admin.payment-limits.store'), $this->confirm(4000, 6050, ['confirm' => null]))->assertSessionHasErrors('confirm');
        $this->post(route('admin.payment-limits.store'), $this->confirm(4000, 6050, ['reason' => '']))->assertSessionHasErrors('reason');
        $this->assertSame(1, PaymentLimitChange::count());

        $this->post(route('admin.payment-limits.store'), $this->confirm(4000, 6050, ['reason' => 'Fewer surprises.']))
            ->assertRedirect(route('admin.payment-limits'))->assertSessionHas('status');

        $row = PaymentLimitChange::orderByDesc('id')->first();
        $this->assertSame([4000, 6050, 5000, 7500, 'Fewer surprises.', $this->admin->id],
            [$row->payment_cents, $row->daily_cents, $row->previous_payment_cents, $row->previous_daily_cents, $row->reason, $row->changed_by_user_id]);
        $this->get(route('admin.payment-limits'))->assertSee('$50.00 / $75.00 → $40.00 / $60.50')->assertSee('P.A.')->assertDontSee('Pat Admin</td>', false);
    }

    /** Raising either one, even while the other goes down. */
    public function test_raising_either_limit_asks_for_the_password_every_time(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // more tries than a minute allows

        foreach ([[5001, 7500], [5000, 7501], [4000, 8000], [6000, 6000]] as [$payment, $daily]) {
            $this->post(route('admin.payment-limits.review'), ['payment' => number_format($payment / 100, 2, '.', ''), 'daily' => number_format($daily / 100, 2, '.', ''), 'reason' => 'Example reason.'])
                ->assertOk()->assertSee('name="limits_password"', false);

            foreach ([[], ['limits_password' => ''], ['limits_password' => 'wrong-example']] as $typed) {
                // The review again with the error on the field, nothing saved, and what was typed not shown.
                $this->post(route('admin.payment-limits.store'), $this->confirm($payment, $daily, $typed))->assertStatus(422)
                    ->assertSee('Check the change')->assertSee(PaymentLimitSettings::WRONG_PASSWORD)->assertDontSee('wrong-example');
            }
        }
        $this->assertSame(1, PaymentLimitChange::count());

        // A recently confirmed password elsewhere doesn't count.
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post(route('admin.payment-limits.store'), $this->confirm(6000, 9000))->assertStatus(422);

        $this->post(route('admin.payment-limits.store'), $this->confirm(6000, 9000, ['limits_password' => self::PASSWORD]))->assertSessionHas('status');
        $this->assertSame([6000, 9000], [PaymentLimits::current()->paymentCents, PaymentLimits::current()->dailyCents]);
        $this->post(route('admin.payment-limits.store'), $this->confirm(7000, 9000))->assertStatus(422);
    }

    public function test_password_guesses_are_slowed_down(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('admin.payment-limits.store'), $this->confirm(6000, 9000, ['limits_password' => 'wrong-example']))->assertStatus(422);
        }
        $this->post(route('admin.payment-limits.store'), $this->confirm(6000, 9000, ['limits_password' => self::PASSWORD]))->assertStatus(429);
        $this->assertSame(1, PaymentLimitChange::count());
    }

    public function test_the_service_itself_refuses_a_raise_without_the_password(): void
    {
        $this->expectException(PaymentLimitPasswordNeeded::class);
        app(PaymentLimitSettings::class)->change($this->admin, new PaymentLimits(6000, 9000), 'Example reason.', (int) PaymentLimitChange::max('id'));
    }

    public function test_with_no_valid_limit_the_page_says_so_and_setting_one_is_a_raise(): void
    {
        $this->setPaymentLimits(5000, 100);

        $this->get(route('admin.payment-limits'))->assertOk()->assertSee('No valid limit is set, so every payment waits for a person.');
        $this->post(route('admin.payment-limits.store'), $this->confirm(100, 100))->assertStatus(422);
        $this->post(route('admin.payment-limits.store'), $this->confirm(5000, 7500, ['limits_password' => self::PASSWORD]))->assertSessionHas('status');
        $this->assertNotNull(PaymentLimits::current());
    }

    public function test_bad_amounts_are_refused_at_the_review(): void
    {
        foreach ([['501', '501', 'payment'], ['50', '500.01', 'daily'], ['50', '49.99', 'daily'], ['-1', '50', 'payment'], ['abc', '75', 'payment'], ['50', '', 'daily'], ['5.555', '75', 'payment']] as [$payment, $daily, $field]) {
            $this->post(route('admin.payment-limits.review'), ['payment' => $payment, 'daily' => $daily, 'reason' => 'Example reason.'])->assertSessionHasErrors($field);
        }
    }

    public function test_a_change_reviewed_before_someone_elses_or_sent_twice_saves_nothing(): void
    {
        $form = $this->confirm(4000, 6000);
        $this->post(route('admin.payment-limits.store'), $form)->assertSessionHas('status');
        $this->post(route('admin.payment-limits.store'), $form)->assertSessionHas('error', 'Those are already the limits, so nothing was saved.');
        $this->post(route('admin.payment-limits.store'), ['payment_cents' => 3000] + $form)
            ->assertSessionHas('error', 'The limits were changed since you reviewed this, so nothing was saved. Review the change again.');
        $this->assertSame(2, PaymentLimitChange::count());
    }

    public function test_nobody_else_may_open_or_change_them(): void
    {
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Employee, Role::Merchant, Role::Judge] as $role) {
            $user = $this->signIn($role);
            $this->get(route('admin.payment-limits'))->assertForbidden();
            foreach (['admin.payment-limits.review', 'admin.payment-limits.store'] as $route) {
                $this->post(route($route), $this->confirm(0, 0))->assertForbidden();
            }
            try {
                app(PaymentLimitSettings::class)->change($user, new PaymentLimits(0, 0), 'Example reason.', 1);
                $this->fail($role->value.' changed the limits.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(1, PaymentLimitChange::count());
    }

    public function test_only_people_who_decide_see_the_limits_on_fraud_review(): void
    {
        $says = 'one payment over $50.00, or over $75.00 for one employee in 24 hours, waits for a person';
        $this->get(route('bid-admin.dashboard'))->assertOk()->assertSee($says);
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.dashboard'))->assertOk()->assertSee($says);
        $this->signIn(Role::Judge);
        $this->get(route('bid-admin.dashboard'))->assertOk()->assertDontSee('data-payment-limits', false);
    }

    public function test_the_history_cannot_be_edited_or_deleted_and_reset_demo_keeps_it(): void
    {
        $this->assertNotContains('payment_limit_changes', DemoResetter::DEMO_TABLES);
        $row = PaymentLimitChange::orderBy('id')->first();
        foreach ([fn () => $row->update(['payment_cents' => 1]), fn () => $row->delete()] as $try) {
            try {
                $try();
                $this->fail('The audit log was changed.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(5000, $row->fresh()->payment_cents);
        $this->expectException(InvalidArgumentException::class);
        app(PaymentLimitSettings::class)->change($this->admin, new PaymentLimits(9000, 100), 'Example reason.', $row->id, self::PASSWORD);
    }
}
