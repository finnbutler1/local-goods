<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OrganizationMembership;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Districts\ShopConfirmations;
use App\Services\Districts\ShopStatus;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use App\Support\MerchantFee;
use App\Support\PasswordAgain;
use App\Support\PaymentLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * The password again before the riskiest actions (ADR 0056): every time, in
 * the same form, with nothing else typed twice. Payment Limits and the
 * two-step forms have their own tests (PaymentLimitSettingsTest, TwoStepSignInTest).
 */
class PasswordAgainTest extends TestCase
{
    use MakesCorrections, MakesStripeChanges, RefreshDatabase, SendsEmail, SetsPaymentLimits, UsesFakeStripe;

    protected bool $addPasswordAgain = false;

    private const WHY = 'Example reason (synthetic).';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->setPaymentLimits(20000, 30000);
        $this->admin = $this->signIn(Role::PlatformAdmin);
        $this->withoutMiddleware(ThrottleRequests::class);   // the shared limit on wrong passwords is checked on its own
    }

    /** @return array{string, array<string, mixed>} the address, and everything the form sends but the password */
    private function action(string $route): array
    {
        $member = fn (Role $role) => OrganizationMembership::ensure(User::factory()->role($role)->create(), $role, $role === Role::BidAdmin ? District::default() : Employer::orderBy('id')->first());

        return match ($route) {
            'admin.operating.sweep' => [route($route), ['amount_cents' => 5, 'reviewed_against_cents' => 5, 'reason' => self::WHY, 'confirm' => '1']],
            'admin.stripe-changes.collect', 'admin.stripe-changes.cover' => [route($route, $this->stripeChange()),
                ['open_cents' => 500, 'collect_cents' => 500, 'cover_cents' => 500, 'reason' => self::WHY, 'request_key' => (string) Str::uuid()]],
            'admin.stripe-changes.pay-again' => [route($route, $this->stripePayout()), ['owed_cents' => 500, 'reason' => self::WHY, 'request_key' => (string) Str::uuid()]],
            'bid-admin.corrections.approve' => [route($route, $this->refundRequest($this->cleared(1250))), ['amount' => '4.50', 'reason' => self::WHY]],
            'bid-admin.fees.store' => [route($route), ['bps' => 100, 'fixed_cents' => 0, 'reason' => self::WHY, 'reviewed_change_id' => MerchantFee::current()->changeId ?? 0, 'confirm' => '1']],
            'admin.invitations.store' => [route($route), ['kind' => 'bid_admin', 'district_id' => District::default()->id, 'email' => 'wren.new@inbox.test']],
            'admin.invitations.renew' => [route($route, app(Invitations::class)->create($this->admin, District::default(), Role::BidAdmin, 'wren.new@inbox.test')['invitation']), []],
            'admin.memberships.revoke', 'bid-admin.memberships.revoke' => [route($route, $member(Role::EmployerAdmin)), ['reason' => self::WHY]],
            'admin.shop-checks.confirm' => [route($route, $shop = $this->waitingShop()), ['reason' => self::WHY, 'compared' => '1', 'shown' => ShopConfirmations::shown($shop)]],
            'bid-admin.shops.suspend', 'bid-admin.shops.pause-payouts', 'bid-admin.shops.close' => [route($route, $this->farragut()), ['reason' => self::WHY]],
            'bid-admin.shops.reopen' => [route($route, $this->stopped('suspend')), ['reason' => self::WHY]],
            'bid-admin.shops.resume-payouts' => [route($route, $this->stopped('pausePayouts')), ['reason' => self::WHY]],
            'admin.sign-in-moves.complete' => [route($route, $this->readyMove()), []],
            'admin.reviewers.link' => [route($route, User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::Public])), []],
        };
    }

    private function waitingShop(): Merchant
    {
        $this->fakeStripe();
        $this->onboard();
        app(ShopConfirmations::class)->askAgain($this->farragut(), $this->admin, 'Its address changed.');

        return $this->farragut();
    }

    private function stopped(string $how): Merchant
    {
        app(ShopStatus::class)->$how($this->farragut(), $this->admin, 'Example: we are checking.');

        return $this->farragut();
    }

    private function stripePayout(): MerchantPayout
    {
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(50000);

        return $this->cleared(500)->stripePayout;
    }

    /** @return array<string, array{string, string}> */
    public static function actions(): array
    {
        return collect(self::PASSWORD_AGAIN)->map(fn ($key, $route) => [$route, $key])->all();
    }

    /** A move of a sign-in with everything in and the wait over (ADR 0061). */
    private function readyMove(): SignInEmailChange
    {
        $wallet = Employee::orderBy('id')->firstOrFail();
        $login = User::factory()->role(Role::Employee)->create();
        $wallet->forceFill(['user_id' => $login->id, 'left_at' => now()->subMonth()])->save();

        return SignInEmailChange::create(['user_id' => $wallet->user_id, 'open_user_id' => $wallet->user_id, 'kind' => SignInEmailChange::BY_LOCAL_GOODS, 'new_email' => 'own.address@inbox.test',
            'token_hash' => hash('sha256', 'fake-ready-token'), 'expires_at' => now()->addDay(), 'hr_confirmed_at' => now()->subDays(15), 'proved_at' => now()->subDays(15), 'notified_at' => now()->subDays(15), 'waits_until' => now()->subDay()]);
    }

    #[DataProvider('actions')]
    public function test_it_is_asked_every_time_and_nothing_else_is_typed_again(string $route, string $key): void
    {
        [$url, $data] = $this->action($route);
        $data += ['confirmed' => $key];
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);   // given elsewhere a moment ago: doesn't count
        $rows = fn () => collect(['admin_audit_events', 'credit_ledger_entries', 'operating_sweeps', 'merchant_fee_changes', 'invitations', 'stripe_shortfall_settlements', 'payout_repayments'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all() + ['active' => OrganizationMembership::active()->count(), 'links' => User::pluck('invite_token_hash', 'id')->all()];
        $before = $rows();

        foreach ([[], ['password_again' => 'password'], ['password_again' => [$key => '']], ['password_again' => [$key => 'wrong-example']], ['password_again' => ['another-action' => 'password']], ['password' => 'password']] as $typed) {
            $page = $this->post($url, $data + $typed)->assertStatus(422)->assertSee('Your password')->assertSee(PasswordAgain::WRONG)
                ->assertSee('name="password_again['.$key.']"', false)->assertDontSee('wrong-example')->assertDontSee('value="password"', false);
            if (isset($data['reason'])) {
                $page->assertSee('name="reason" value="'.self::WHY.'"', false);
            }
        }
        $this->assertSame($before, $rows());

        // The right one gets past the question (what the action then does has its own tests).
        $this->assertNotSame(422, $this->post($url, $data + ['password_again' => [$key => 'password']])->getStatusCode());
    }

    public function test_the_page_that_asks_does_the_whole_thing(): void
    {
        [$url, $data] = $this->action('admin.memberships.revoke');
        $html = $this->post($url, $data)->assertOk()->assertSee('Nothing has changed yet.')->getContent();
        $this->assertStringContainsString('autocomplete="current-password"', $html);
        $this->post($url, $data + ['confirmed' => Confirmations::REMOVE_MEMBERSHIP, 'password_again' => [Confirmations::REMOVE_MEMBERSHIP => 'password']])->assertSessionHas('status');
        $this->assertStringNotContainsString('password', json_encode(AdminAuditEvent::latest('id')->first()->details));
    }

    public function test_wrong_passwords_share_one_limit_and_empty_ones_do_not_count(): void
    {
        [$url, $data] = $this->action('admin.memberships.revoke');
        $key = Confirmations::REMOVE_MEMBERSHIP;
        $data += ['confirmed' => $key];
        $limits = ['payment_cents' => PaymentLimits::current()->paymentCents + 1, 'daily_cents' => PaymentLimits::current()->dailyCents, 'reason' => self::WHY, 'reviewed_change_id' => DB::table('payment_limit_changes')->max('id'), 'confirm' => '1'];

        for ($i = 0; $i < 8; $i++) {
            $this->post($url, $data)->assertSee(PasswordAgain::WRONG);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->post($url, $data + ['password_again' => [$key => 'wrong-example']])->assertSee(PasswordAgain::WRONG);
        }
        $this->assertSame(PasswordAgain::WRONG, PasswordAgain::problem($this->admin, 'wrong-example'));
        $this->post(route('admin.payment-limits.store'), ['limits_password' => 'wrong-example'] + $limits)->assertStatus(422);
        $this->post($url, $data + ['password_again' => [$key => 'password']])->assertStatus(422)->assertSee(PasswordAgain::TOO_MANY);

        $this->travel(61)->seconds();
        $this->post($url, $data + ['password_again' => [$key => 'password']])->assertSessionHas('status');
    }

    /** Not a merchant's or employee's login, a named reviewer's link or an employer's invite, nor an HR admin's own removals. */
    public function test_nothing_else_asks(): void
    {
        $merchant = OrganizationMembership::ensure(User::factory()->role(Role::Merchant)->create(), Role::Merchant, Merchant::orderBy('id')->first());
        $this->assertFalse(Confirmations::newReviewerLink(User::factory()->role(Role::Judge)->create())->askPassword);
        $this->post(route('admin.memberships.revoke', $merchant), ['reason' => self::WHY, 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('admin.invitations.store'), ['kind' => 'employer', 'employer_id' => Employer::orderBy('id')->value('id'), 'role' => 'employer_admin', 'email' => 'wren.hr@inbox.test'])->assertSessionHasNoErrors()->assertRedirect();

        $hr = OrganizationMembership::ensure(User::factory()->role(Role::EmployerAdmin)->create(), Role::EmployerAdmin, Employer::orderBy('id')->first());
        $this->actingAs(User::factory()->role(Role::BidAdmin)->create());
        $this->post(route('bid-admin.memberships.revoke', $hr), ['reason' => self::WHY, 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertSessionHas('status');
    }

    /** A new action that asks must be in TestCase::PASSWORD_AGAIN, and so in the tests above. */
    public function test_every_action_that_asks_is_checked_here(): void
    {
        $source = file_get_contents(app_path('Support/Confirmations.php'));
        $asks = 0;
        foreach (preg_split('/\n    (?=(public|private) static function )/', $source) as $method) {
            if (str_contains($method, '->withPassword(')) {
                $asks++;
                preg_match_all('/self::([A-Z_]+),/', $method, $m);
                foreach (array_diff($m[1], ['CANT_UNDO']) as $constant) {
                    $this->assertContains(constant(Confirmations::class.'::'.$constant), self::PASSWORD_AGAIN, $constant);
                }
            }
        }
        $this->assertSame(17, $asks);
    }
}
