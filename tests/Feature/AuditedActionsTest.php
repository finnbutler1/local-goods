<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\CreditPurchase;
use App\Models\DistrictSignupChange;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantReviewDecision;
use App\Models\OperatingAccount;
use App\Models\OrganizationMembership;
use App\Models\PaymentLimitChange;
use App\Models\PayrollCorrection;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\DistrictProgramSettings;
use App\Services\Districts\MerchantApplications;
use App\Services\Districts\ShopChanges;
use App\Services\Districts\ShopConfirmations;
use App\Services\Districts\ShopStatus;
use App\Services\Employers\DistrictSignupSettings;
use App\Services\Employers\EmployerApplications;
use App\Services\Invitations\Invitations;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\ReviewerLinks;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\FillsRealForms;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\MakesShopChanges;
use Tests\Concerns\PaysBidProgramFee;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Each thing the audit log records, done for real, then its line read back
 * (ADR 0056). Corrections, sweeps, Stripe Changes, retries, the merchant fee
 * and partnerships are checked in their own tests with the same assertion;
 * AuditedRoutesTest checks no action is left without one.
 */
class AuditedActionsTest extends TestCase
{
    use FakesDcAddresses;
    use FillsRealForms;
    use MakesApplications;
    use MakesCorrections;
    use MakesEmployerApplications;
    use MakesInvitations;
    use MakesShopChanges;
    use PaysBidProgramFee;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SendsEmail;
    use SubmitsRealForms;
    use UsesFakeStripe;

    private const PASSWORD = 'fake-example-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->fakeDcAddresses();
    }

    private function newStaff(Role $role = Role::PlatformAdmin): User
    {
        return User::factory()->role($role)->create(['password' => self::PASSWORD]);
    }

    public function test_the_demo_seed_writes_nothing(): void
    {
        $this->assertSame(0, AdminAuditEvent::count());
    }

    // Money

    public function test_a_held_payment_approved_denied_and_cancelled(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(91, 'hold', 'Round number.'));
        $deli = Merchant::where('name', 'Press Room Deli')->firstOrFail();
        [$yes, $no, $off] = array_map(fn (int $cents) => app(RedemptionService::class)->redeem($this->shopper(), $deli, $cents), [300, 400, 500]);
        $bid = $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.approve', $yes), ['reason' => 'Example reason.'])->assertSessionHasNoErrors();
        $line = $this->assertAudited(AuditAction::PaymentApproved, $bid, $yes, ['amount_cents' => $yes->amount_cents]);
        $this->assertSame([Role::BidAdmin, $yes->merchant->district_id], [$line->actor_role, $line->district_id]);

        $this->post(route('bid-admin.deny', $no), ['reason' => 'Example reason.', 'denial' => DenialReason::SuspectedAbuse->value, 'confirmed' => Confirmations::DENY_HELD_PAYMENT])->assertSessionHasNoErrors();
        $this->assertAudited(AuditAction::PaymentDenied, $bid, $no, ['returned_to' => 'employer']);

        $off->forceFill(['channel' => Redemption::CHANNEL_IN_PERSON])->save();   // only those can be cancelled at the counter
        app(RedemptionReviewService::class)->cancel($off, $bid);
        $this->assertAudited(AuditAction::PaymentCancelled, $bid, $off, ['returned_to' => 'employee']);
        $this->assertStringNotContainsString('Example reason', json_encode(DB::table('admin_audit_events')->get()));
    }

    public function test_credits_bought_paid_for_again_cancelled_and_given(): void
    {
        [$to, $form] = $this->realForm('employer.purchases.store');
        $hr = auth()->user();
        $this->post($to, $form)->assertSessionHasNoErrors();
        $this->post($to, $form);   // a double click
        $this->assertAudited(AuditAction::CreditsBought, $hr, CreditPurchase::latest('id')->first(), ['amount_cents' => 10000]);

        $employer = Employer::orderBy('id')->firstOrFail();
        [$pay, $cancel] = [app(CreditLedger::class)->requestPurchase($employer, 2000), app(CreditLedger::class)->requestPurchase($employer, 3000)];
        $this->post(route('employer.purchases.pay', $pay));
        $this->assertAudited(AuditAction::PurchasePaymentStarted, $hr, $pay, ['amount_cents' => 2000]);
        $this->post(route('employer.purchases.cancel', $cancel))->assertOk();   // only asks
        $this->assertNotAudited(AuditAction::PurchaseCancelled);
        $this->post(route('employer.purchases.cancel', $cancel), ['confirmed' => Confirmations::CANCEL_PURCHASE]);
        $this->assertAudited(AuditAction::PurchaseCancelled, $hr, $cancel, ['amount_cents' => 3000]);

        [$to, $form] = $this->realForm('employer.allocations.store');
        $this->post($to, $form)->assertSessionHasNoErrors();
        $this->post($to, $form);
        $this->assertAudited(AuditAction::CreditsGiven, $hr, $employer, ['employees' => 1, 'each_cents' => 2500, 'total_cents' => 2500, 'occasion' => 'recognition', 'tax_cover' => 'employee']);
    }

    /** Payroll (ADR 0065): the kind and an amount, never a payroll number. */
    public function test_payroll_corrections_numbers_and_rates(): void
    {
        [$to, $form] = $this->realForm('employer.payroll-tax.corrections.store');
        $hr = auth()->user();
        $this->post($to, $form)->assertSessionHasNoErrors();
        $this->post($to, $form);
        $correction = PayrollCorrection::sole();
        $this->assertAudited(AuditAction::PayrollCorrected, $hr, $correction, ['kind' => 'repaid', 'amount_cents' => 500]);

        $person = Employee::where('employer_id', $correction->employer_id)->orderBy('id')->firstOrFail();
        $this->post(route('employer.payroll-tax.number.update', $person), ['payroll_number' => 'ZQ-777'])->assertSessionHasNoErrors();
        $this->post(route('employer.payroll-tax.number.update', $person), ['payroll_number' => 'ZQ-777']);   // the same again changes nothing
        $this->assertAudited(AuditAction::PayrollNumberChanged, $hr, $person, ['change' => 'added']);
        $this->assertStringNotContainsString('ZQ-777', json_encode(DB::table('admin_audit_events')->get()));

        $this->post(route('employer.payroll-tax.rates'), ['other_employer' => '2.7'])->assertSessionHasNoErrors();
        $this->post(route('employer.payroll-tax.rates'), ['other_employer' => '2.7']);
        $this->assertAudited(AuditAction::PayrollRatesChanged, $hr, $person->employer,
            ['other_employer_bps' => 270, 'other_employee_bps' => null, 'previous_other_employer_bps' => null, 'previous_other_employee_bps' => null]);
    }

    public function test_the_program_fee_started_and_a_note_on_it(): void
    {
        $this->fakeStripe();
        $this->switchOnBidFee();
        $district = $this->setUpDistrict();
        $bid = $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.program-fee.pay'))->assertRedirect();
        $payment = $district->programFeePayments()->sole();
        $this->assertAudited(AuditAction::ProgramFeeRequested, $bid, $payment, ['amount_cents' => $payment->amount_cents, 'program_year' => $payment->program_year]);

        $admin = $this->signIn(Role::PlatformAdmin);
        $this->post(route('bid-admin.program-fee.note', $payment), ['note' => 'Example note.'])->assertSessionHas('status');
        $this->assertAudited(AuditAction::ProgramFeeNoted, $admin, $payment);
    }

    // Settings

    public function test_the_programs_amounts_only_when_something_changed(): void
    {
        $hr = $this->signIn(Role::EmployerAdmin);
        $employer = Employer::orderBy('id')->firstOrFail();
        $before = $employer->monthly_allowance_cents;
        $form = ['monthly_budget' => '900', 'monthly_allowance' => '45'];
        $this->post(route('employer.program.update'), $form)->assertSessionHas('status');
        $this->post(route('employer.program.update'), $form)->assertSessionHas('status');
        $this->assertAudited(AuditAction::EmployerProgramChanged, $hr, $employer,
            ['monthly_budget_cents' => 90000, 'monthly_allowance_cents' => 4500, 'previous_monthly_allowance_cents' => $before]);
    }

    public function test_the_payment_limits(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $this->post(route('admin.payment-limits.store'), ['payment_cents' => 4000, 'daily_cents' => 6000, 'reason' => 'Example reason.', 'reviewed_change_id' => PaymentLimitChange::max('id'), 'confirm' => '1'])
            ->assertSessionHas('status');
        $this->assertAudited(AuditAction::PaymentLimitsChanged, $admin, PaymentLimitChange::latest('id')->first(),
            ['payment_cents' => 4000, 'daily_cents' => 6000, 'previous_payment_cents' => 5000, 'previous_daily_cents' => 7500]);
    }

    public function test_a_districts_program_details_and_its_two_sign_up_switches(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $district = $this->realDistrict(open: false);
        app(DistrictProgramSettings::class)->change($admin, $district, 700, '2027-01-04', 'Example reason.');
        $line = $this->assertAudited(AuditAction::DistrictProgramChanged, $admin, $district, ['member_businesses' => 700, 'program_starts_on' => '2027-01-04']);
        $this->assertSame($district->id, $line->district_id);

        app(DistrictSignupSettings::class)->set($admin, $district, true, 'Example reason.');
        $this->assertAudited(AuditAction::DistrictSignupChanged, $admin, $district, ['kind' => DistrictSignupChange::KIND_EMPLOYER, 'change' => 'opened']);
    }

    public function test_applications_approved_and_declined(): void
    {
        $bid = $this->staff();
        $approved = $this->approved();
        $this->assertAudited(AuditAction::ApplicationApproved, $bid, $approved);

        $declined = $this->checked(['business_name' => 'Second Example Shop', 'contact_email' => 'second@inbox.test']);
        app(MerchantApplications::class)->decline($declined, $bid, 'Example reason.', $this->reviewed($declined));
        $this->assertAudited(AuditAction::ApplicationDeclined, $bid, $declined);
    }

    public function test_a_shop_told_what_is_missing_and_confirmed(): void
    {
        $shop = Merchant::orderBy('id')->firstOrFail();
        $shop->forceFill(['confirmation_needed_at' => now(), 'stripe_account_id' => 'acct_test_example', 'stripe_transfers_active' => true])->save();
        $admin = $this->staff(Role::PlatformAdmin);
        app(ShopConfirmations::class)->tellShop($shop, $admin, 'The name is different.');
        $this->assertAudited(AuditAction::ShopCheckNoted, $admin, $shop);
        $this->confirmShop($shop);
        $this->assertAudited(AuditAction::ShopConfirmed, $admin, $shop);
    }

    public function test_suspending_pausing_and_closing_a_shop(): void
    {
        $shop = Merchant::where('name', 'Farragut Grind')->sole();
        $admin = $this->staff(Role::PlatformAdmin);
        app(ShopStatus::class)->suspend($shop, $admin, 'Example reason.');
        $this->assertAudited(AuditAction::ShopSuspended, $admin, $shop);
        app(ShopStatus::class)->reopen($shop, $admin, 'Example reason.');
        $this->assertAudited(AuditAction::ShopReopened, $admin, $shop);
        app(ShopStatus::class)->pausePayouts($shop, $admin, 'Example reason.');
        $this->assertAudited(AuditAction::PayoutsPaused, $admin, $shop);
        app(ShopStatus::class)->resumePayouts($shop, $admin, 'Example reason.');
        $this->assertAudited(AuditAction::PayoutsResumed, $admin, $shop);
        app(ShopStatus::class)->close($shop, $admin, 'Example reason.');
        $this->assertAudited(AuditAction::ShopClosed, $admin, $shop);
    }

    public function test_a_shops_new_name_approved_or_not(): void
    {
        $shop = $this->farragut();
        $admin = $this->staff(Role::PlatformAdmin);
        app(ShopChanges::class)->decline($this->askForChange(), $admin, 'Example reason.');
        $this->assertAudited(AuditAction::ShopChangeDeclined, $admin, $shop);
        $this->approveChange($this->askForChange());
        $this->assertAudited(AuditAction::ShopChangeApproved, $admin, $shop);
    }

    public function test_an_employer_application_approved_is_an_approval_and_an_invite(): void
    {
        $district = $this->realDistrict();
        $bid = $this->bidAdminOf($district);
        [$application] = array_values($this->submitEmployerApplication($district));
        $made = app(EmployerApplications::class)->approve($application, $bid, 'Example reason.');
        $this->assertAudited(AuditAction::ApplicationApproved, $bid, $application);
        $this->assertAudited(AuditAction::InviteMade, $bid, $made['invitation'], ['role' => 'employer_admin', 'organization_id' => $made['employer']->id]);

        // The applicant asks for a fresh one from their status page, not signed in.
        $again = app(EmployerApplications::class)->setUpSignIn($application->fresh());
        $this->assertAudited(AuditAction::InviteMade, AdminAuditEvent::VISITOR, $again, ['replaces_invite' => $made['invitation']->id]);
    }

    public function test_a_merchant_candidate(): void
    {
        [$to, $form] = $this->realForm('bid-admin.merchants.decide');
        $this->post($to, $form)->assertSessionHasNoErrors();
        $this->post($to, $form);
        $this->assertAudited(AuditAction::EligibilityDecided, auth()->user(), MerchantReviewDecision::latest('id')->first(), ['decision' => 'approve']);
    }

    public function test_the_two_stripe_set_up_buttons(): void
    {
        $this->fakeStripe();
        $admin = $this->signIn(Role::PlatformAdmin);
        $this->post(route('admin.stripe.demo-merchants'))->assertRedirect();
        $this->assertAudited(AuditAction::DemoMerchantsConnected, $admin, null, ['done' => 0]);
        $this->post(route('admin.stripe.operating-account'))->assertSessionHas('status');
        $this->post(route('admin.stripe.operating-account'));   // only asks how it is doing
        $this->assertAudited(AuditAction::OperatingAccountCreated, $admin);
        $this->assertSame(1, OperatingAccount::count());
    }

    // Access

    public function test_an_invite_made_replaced_revoked_and_used(): void
    {
        $hr = $this->hrAdmin();
        $this->actingAs($hr);
        ['invitation' => $first] = $this->makeInvite($hr, Role::EmployerAdmin, 'wren.new@inbox.test');
        $line = $this->assertAudited(AuditAction::InviteMade, $hr, $first, ['role' => 'employer_admin', 'organization_type' => 'employer']);
        $this->assertNotNull($line->district_id);

        ['invitation' => $second, 'link' => $link] = app(Invitations::class)->newLink($first, $hr);
        $this->assertAudited(AuditAction::InviteRevoked, $hr, $first);
        $this->assertAudited(AuditAction::InviteMade, $hr, $second, ['replaces_invite' => $first->id]);

        app(Invitations::class)->accept($second, null, ['name' => 'Wren Okafor', 'password' => self::PASSWORD]);
        $wren = User::where('email', 'wren.new@inbox.test')->sole();
        $this->assertAudited(AuditAction::InviteUsed, $wren, $second);

        $log = json_encode(DB::table('admin_audit_events')->get());
        foreach (['inbox.test', 'Wren', substr($link, -48)] as $never) {
            $this->assertStringNotContainsString($never, $log);
        }
    }

    public function test_access_removed_with_the_invites_it_revokes(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $hr = User::factory()->role(Role::EmployerAdmin)->create();
        $this->giveMembership($hr);
        $this->makeInvite($hr, Role::EmployerAdmin, 'other@inbox.test');
        $membership = OrganizationMembership::where('user_id', $hr->id)->sole();

        $this->post(route('admin.memberships.revoke', $membership), ['reason' => 'Example reason.', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertSessionHas('status');

        $this->assertAudited(AuditAction::AccessRemoved, $admin, $membership, ['role' => 'employer_admin', 'user_id' => $hr->id, 'invites_revoked' => 1]);
    }

    public function test_judge_links_made_and_made_again(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $this->post(route('admin.reviewers.store'), ['name' => 'Riley Example', 'email' => 'riley@inbox.test', 'reviewer_type' => 'contest_judge'])->assertSessionHasNoErrors();
        $judge = User::where('email', 'riley@inbox.test')->sole();
        $this->assertAudited(AuditAction::JudgeLinkMade, $admin, $judge, ['first' => true, 'public' => false]);
        app(ReviewerLinks::class)->newLink($judge);
        $this->assertSame([true, false], AdminAuditEvent::where('action', AuditAction::JudgeLinkMade)->orderBy('id')->get()->map(fn ($l) => $l->details['first'])->all());
    }

    public function test_a_platform_admin_added_by_the_deploy_or_by_any_code_and_never_twice(): void
    {
        config(['demo.accounts.platform_admin.password' => self::PASSWORD]);
        $this->artisan('demo:seed-accounts')->assertSuccessful();
        $admin = User::where('email', config('demo.accounts.platform_admin.email'))->sole();
        $this->assertAudited(AuditAction::PlatformAdminAdded, AdminAuditEvent::DEPLOY, $admin);
        $this->artisan('demo:seed-accounts')->assertSuccessful();
        $this->assertAudited(AuditAction::PlatformAdminAdded, AdminAuditEvent::DEPLOY, $admin);

        // Its password changed in Beanstalk.
        config(['demo.accounts.platform_admin.password' => self::PASSWORD.'-changed']);
        $this->artisan('demo:seed-accounts')->assertSuccessful();
        $this->assertAudited(AuditAction::PasswordChanged, AdminAuditEvent::DEPLOY, $admin, ['how' => 'beanstalk']);

        $other = User::factory()->withoutMembership()->create();
        OrganizationMembership::ensure($other, Role::PlatformAdmin, null);
        $this->assertAudited(AuditAction::PlatformAdminAdded, AdminAuditEvent::COMMAND, $other);
    }

    public function test_the_platform_admin_moved_to_a_new_email(): void
    {
        $admin = $this->newStaff();
        $this->artisan('admin:change-email', ['from' => $admin->email, 'to' => 'new.address@inbox.test'])->assertSuccessful();
        $this->assertNotAudited(AuditAction::PlatformAdminEmailMoved);
        $this->artisan('admin:change-email', ['from' => $admin->email, 'to' => 'new.address@inbox.test', '--apply' => true])->assertSuccessful();
        $this->assertAudited(AuditAction::PlatformAdminEmailMoved, AdminAuditEvent::COMMAND, $admin);
    }

    // Passwords, two-step and signing in

    public function test_staff_sign_ins_sign_outs_and_failed_tries(): void
    {
        $admin = $this->newStaff(Role::BidAdmin);
        $this->giveMembership($admin);
        $this->post('/login', ['email' => $admin->email, 'password' => 'fake-wrong-password']);
        $this->post('/login', ['email' => $admin->email, 'password' => 'fake-wrong-password']);
        $this->assertAudited(AuditAction::SignInFailed, AdminAuditEvent::VISITOR, $admin, ['step' => 'password']);

        $this->post('/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($admin);
        $line = $this->assertAudited(AuditAction::SignedIn, $admin, $admin, ['remembered' => false]);
        $this->assertSame(Role::BidAdmin, $line->actor_role);
        $this->post('/logout');
        $this->assertAudited(AuditAction::SignedOut, $admin, $admin);

        $this->travel(16)->minutes();
        $this->post('/login', ['email' => $admin->email, 'password' => 'fake-wrong-password']);
        $this->assertSame(2, AdminAuditEvent::where('action', AuditAction::SignInFailed)->count());
        $this->assertStringNotContainsString('fake-', json_encode(DB::table('admin_audit_events')->get()));
    }

    #[DataProvider('notStaff')]
    public function test_nobody_elses_sign_in_is_written_down(?Role $role): void
    {
        $user = $role === null ? null : tap($this->newStaff($role), fn ($u) => $this->giveMembership($u));
        foreach (['fake-wrong-password', self::PASSWORD] as $password) {
            $this->post('/login', ['email' => $user?->email ?? 'nobody@inbox.test', 'password' => $password]);
        }
        $this->assertSame(0, AdminAuditEvent::whereIn('action', [AuditAction::SignedIn, AuditAction::SignInFailed])->count());
    }

    public static function notStaff(): array
    {
        return ['an employee' => [Role::Employee], 'a merchant' => [Role::Merchant], 'no such account' => [null]];
    }

    public function test_passwords_other_devices_and_every_two_step_change(): void
    {
        $admin = $this->newStaff();
        $this->actingAsWithoutTwoStep($admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

        $this->post('/user/two-factor-authentication');
        $this->assertNotAudited(AuditAction::TwoStepOn);
        $secret = decrypt($admin->fresh()->two_factor_secret);
        $this->post('/user/confirmed-two-factor-authentication', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertSessionHasNoErrors();
        $this->assertAudited(AuditAction::TwoStepOn, $admin, $admin, ['platform_admin' => true]);

        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post('/user/two-factor-recovery-codes', ['codes_password' => self::PASSWORD, 'codes_code' => $admin->fresh()->recoveryCodes()[0]]);
        $this->assertAudited(AuditAction::RecoveryCodesMade, $admin, $admin, ['platform_admin' => true]);

        $this->post(route('account.other-devices'), ['other_devices_password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertAudited(AuditAction::OtherDevicesSignedOut, $admin, $admin);

        // A code, then a recovery code, at sign-in.
        auth()->logout();
        $this->flushSession();
        $this->post('/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertAudited(AuditAction::SignInFailed, AdminAuditEvent::VISITOR, $admin, ['step' => 'code']);
        $code = json_decode(decrypt($admin->fresh()->two_factor_recovery_codes), true)[0];
        $this->post('/two-factor-challenge', ['recovery_code' => $code]);
        $this->assertAuthenticatedAs($admin);
        $this->assertAudited(AuditAction::RecoveryCodeUsed, $admin, $admin);

        $this->artisan('auth:disable-two-step', ['email' => $admin->email])->assertSuccessful();
        $this->assertNotAudited(AuditAction::TwoStepOff);
        $this->artisan('auth:disable-two-step', ['email' => $admin->email, '--apply' => true])->assertSuccessful();
        $this->assertAudited(AuditAction::TwoStepOff, AdminAuditEvent::COMMAND, $admin, ['platform_admin' => true]);

        $log = json_encode(DB::table('admin_audit_events')->get());
        foreach ([$secret, $code, self::PASSWORD, $admin->email] as $never) {
            $this->assertStringNotContainsString($never, $log);
        }
    }

    public function test_a_password_changed_on_the_account_page(): void
    {
        $hr = $this->newStaff(Role::EmployerAdmin);
        $this->giveMembership($hr);
        $this->actingAs($hr)->put('/user/password', ['current_password' => self::PASSWORD, 'password' => 'fake-new-password-22', 'password_confirmation' => 'fake-new-password-22'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('fake-new-password-22', $hr->fresh()->password));
        $this->assertAudited(AuditAction::PasswordChanged, $hr, $hr, ['how' => 'account-page']);
    }

    // Downloads

    /** @return array<string, array{Role, string, string, ?string}> */
    public static function downloads(): array
    {
        return [
            'payroll' => [Role::EmployerAdmin, 'employer.payroll.csv', 'payroll', 'employer'],
            'payroll, a whole year' => [Role::EmployerAdmin, 'employer.payroll-tax.year.csv', 'payroll-year', 'employer'],
            'the BID\'s impact data' => [Role::BidAdmin, 'bid-admin.impact.csv', 'impact', 'district'],
            'a merchant\'s sales' => [Role::Merchant, 'merchant.redemptions.csv', 'redemptions', 'merchant'],
            'the business model' => [Role::PlatformAdmin, 'business-model.csv', 'business-model', null],
            'an employer\'s report' => [Role::EmployerAdmin, 'employer.reports.csv', 'employer-report', 'employer'],
            'the BID\'s report' => [Role::BidAdmin, 'bid-admin.reports.csv', 'district-report', 'district'],
            'a shop\'s report' => [Role::Merchant, 'merchant.reports.csv', 'shop-report', 'merchant'],
            'payroll, by a judge' => [Role::Judge, 'employer.payroll.csv', 'payroll', 'employer'],
        ];
    }

    #[DataProvider('downloads')]
    public function test_a_download_is_written_before_the_file_leaves(Role $role, string $route, string $report, ?string $about): void
    {
        $by = $this->signIn($role);
        $response = $this->get(route($route))->assertOk();
        // The file is streamed: nothing has been read from it yet.
        $line = $this->assertAudited(AuditAction::Downloaded, $by, null, ['report' => $report]);
        $this->assertSame([$about, $role], [$line->subject_type, $line->actor_role]);
        $this->assertNotSame('', $response->streamedContent());
    }

    public function test_no_line_no_file_and_a_form_error_is_not_a_download(): void
    {
        $this->signIn(Role::EmployerAdmin);
        $this->get(route('employer.payroll.csv', ['from' => 'nonsense']))->assertRedirect();
        $this->assertNotAudited(AuditAction::Downloaded);

        AdminAuditEvent::creating(fn () => throw new \RuntimeException('disk full'));
        try {
            $this->get(route('employer.payroll.csv'))->assertServerError();
        } finally {
            AdminAuditEvent::flushEventListeners();
            AdminAuditEvent::clearBootedModels();
        }
    }
}
