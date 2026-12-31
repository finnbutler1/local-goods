<?php

namespace Tests\Concerns;

use App\Enums\ContactSenderType;
use App\Enums\FeedbackCategory;
use App\Enums\FeedbackSeverity;
use App\Enums\PayrollCorrectionKind;
use App\Enums\Role;
use App\Models\Bid;
use App\Models\BidProgramFeePayment;
use App\Models\ContactMessage;
use App\Models\Correction;
use App\Models\District;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\EmployerTermsAcceptance;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest;
use App\Models\MerchantPayout;
use App\Models\MerchantProduct;
use App\Models\OrganizationMembership;
use App\Models\Partnership;
use App\Models\PayrollCorrection;
use App\Models\Redemption;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\MerchantApplications;
use App\Services\PayCodes;
use App\Services\Payments\NoticeSafeStripeGateway;
use App\Services\Payments\StripeGateway;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fakes\FakeClaudeClient;
use Tests\Fakes\FakeStripeGateway;

/**
 * Two organizations side by side (ADR 0047, step 0), so a page or a write
 * that crosses from one to the other shows up in a test.
 *
 * - Tenant A is the seeded Golden Triangle world (Meridian, Farragut Grind,
 *   Sam Taylor's BID), plus a few rows carrying the marker "ZZTENANTA".
 * - Tenant B is a second district, BID, employer (3 employees), merchant and
 *   their money, applications, partnership, program fee, contact message and
 *   feedback. Every name and visible value carries the marker "ZZTENANTB".
 *
 * Markers have no hyphens or dots: <x-breakable> puts <wbr> after them, and
 * pages are compared case-insensitively (emails are lower case).
 *
 * Every tenant login has its membership (ADR 0047 step 1): tenant A's come
 * from TestCase::signIn(), tenant B's are made here (HR admin and employees
 * to employer B, merchant to merchant B, BID admin to district B). BID pages
 * take the district from that membership (step 2).
 *
 * Each BID runs its district (`bids.district_id`, ADR 0047 step 2).
 *
 * What today's schema can't express yet: tenant B's merchant has no menu
 * (Merchant::mayHaveProducts allows the demo merchants only).
 *
 * Call buildTwoTenants() after seedOnAFixedDate() and seed(DatabaseSeeder::class). Nothing here
 * can reach an outside service: stray HTTP fails the test, and Claude and
 * Stripe are fakes (Stripe keys stay unset, so the app is in simulated mode).
 */
trait TwoTenants
{
    use FakesDcAddresses, PlacesMerchantsInTheDistrict;

    public const MARKER_A = 'ZZTENANTA';

    public const MARKER_B = 'ZZTENANTB';

    /**
     * Amounts only one tenant uses, for answers that show figures but no
     * names (the payroll CSV): $43.21 is an allocation in A, $37.19 in B.
     */
    public const AMOUNT_A_CENTS = 4321;

    public const AMOUNT_B_CENTS = 3719;

    /** The roles each tenant has a login for. The platform admin is global by design, so it isn't here. */
    public const TENANT_ROLES = [Role::EmployerAdmin, Role::Employee, Role::Merchant, Role::BidAdmin];

    /**
     * tenant => ['users' => role value => User, 'ids' => route parameter => id, 'employer' => Employer, ...]
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $tenants = [];

    /** Not setUpTwoTenants(): Laravel calls setUp<Trait>() itself, before the seed. */
    protected function buildTwoTenants(): void
    {
        $this->keepOutsideServicesOut();

        // Tenant A's logins first, so signIn() keeps returning them (it takes the lowest id per role).
        $usersA = [];
        foreach (self::TENANT_ROLES as $role) {
            $usersA[$role->value] = $this->signIn($role);
        }

        $this->tenants['A'] = $this->buildTenantA($usersA);
        $this->tenants['B'] = $this->buildTenantB();
        $this->app['auth']->forgetGuards();
    }

    /** Stray HTTP fails; Claude and Stripe never leave the test, whatever a route does. */
    protected function keepOutsideServicesOut(): void
    {
        Http::preventStrayRequests();
        $this->fakeDcAddresses();
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));
        $this->app->instance(StripeGateway::class, new NoticeSafeStripeGateway(new FakeStripeGateway));
    }

    protected function tenantUser(string $tenant, Role $role): User
    {
        return $this->tenants[$tenant]['users'][$role->value];
    }

    /** @return array<string, int> route parameter name => id of that tenant's row */
    protected function tenantIds(string $tenant): array
    {
        return $this->tenants[$tenant]['ids'];
    }

    protected static function otherTenant(string $tenant): string
    {
        return $tenant === 'A' ? 'B' : 'A';
    }

    protected static function markerOf(string $tenant): string
    {
        return $tenant === 'A' ? self::MARKER_A : self::MARKER_B;
    }

    /**
     * Patterns that only this tenant's rows produce: its marker (any case,
     * emails are lower case) and its allocation amount.
     *
     * @return list<string>
     */
    protected static function markerPatterns(string $tenant): array
    {
        [$marker, $cents] = $tenant === 'A' ? [self::MARKER_A, self::AMOUNT_A_CENTS] : [self::MARKER_B, self::AMOUNT_B_CENTS];
        $amount = preg_quote(number_format($cents / 100, 2, '.', ''), '/');

        return ['/'.$marker.'[A-Za-z0-9 .]{0,24}/i', '/(?<![\d.])'.$amount.'(?!\d)/'];
    }

    /** @param  array<string, User>  $users */
    private function buildTenantA(array $users): array
    {
        $employer = Employer::orderBy('id')->firstOrFail();     // Meridian, the seeded employer
        $bid = Bid::orderBy('id')->firstOrFail();
        $farragut = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        $ledger = app(CreditLedger::class);

        // A marked shop in the Golden Triangle, and a marked purchase on Meridian's dashboard.
        $shop = Merchant::create(['name' => self::MARKER_A.' Shop', 'category' => 'retail',
            'address' => '1 '.self::MARKER_A.' St NW', ...$this->inTheDistrict()]);
        $pending = $ledger->requestPurchase($employer, 20000, self::MARKER_A.'PUR1');

        // A held and a cleared payment at it, by a seeded employee who isn't Jordan (the first employee).
        $shopper = Employee::where('employer_id', $employer->id)->orderBy('id')->skip(1)->firstOrFail();
        $ledger->allocate($employer, $shopper, self::AMOUNT_A_CENTS);
        $cleared = $this->redeemAs($shopper, $shop, 1100, 'clear');
        $held = $this->redeemAs($shopper, $shop, 1300, 'hold');
        $correction = $this->refundRequestFor($cleared, $users[Role::Employee->value], self::MARKER_A.' correction note');

        [$application] = app(MerchantApplications::class)->submit([
            'business_name' => self::MARKER_A.' Bakery', 'address' => '1700 K St NW', 'category' => 'cafe',
            'contact_email' => strtolower(self::MARKER_A).'.bakery@example.test', 'independence_answer' => self::MARKER_A.' one shop, locally owned.',
        ], District::default());
        $this->eligibilityFake();
        $application = app(MerchantApplications::class)->runCheck($application, $users[Role::BidAdmin->value]);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));

        $employerApplication = $this->employerApplicationIn(District::default(), self::MARKER_A, 38.90217607, -77.0398332);
        $payCode = app(PayCodes::class)->issue(Employee::whereKey($users[Role::Employee->value]->employee->id)->firstOrFail(), $farragut, 500);
        // The seeded demo partnership, so a page showing it to tenant B can be seen.
        $partnership = Partnership::forDistrict(District::default());
        $partnership->update(['data_terms' => $partnership->data_terms.' '.self::MARKER_A.' terms.']);
        $payment = $this->programFeePayment(District::default(), self::MARKER_A);
        $this->contactAndFeedback(self::MARKER_A, $users[Role::EmployerAdmin->value]);

        return [
            'users' => $users,
            'employer' => $employer,
            'merchant' => $farragut,
            'district' => District::default(),
            'ids' => [
                'merchant' => $farragut->id,
                'merchantChangeRequest' => $this->shopChange($farragut, self::MARKER_A),
                'employee' => $users[Role::Employee->value]->employee->id,
                'employeeGroup' => $this->group($employer, self::MARKER_A),
                'creditAllocation' => $employer->creditAllocations()->orderBy('id')->value('id'),
                'payrollCorrection' => $this->payrollCorrection($employer),
                'signInEmailChange' => $this->signInMove($users[Role::Employee->value]),
                'redemption' => $held->id,
                'purchase' => $pending->id,
                'application' => $application->id,
                'employerApplication' => $employerApplication->id,
                'correction' => $correction->id,
                'payment' => $payment->id,
                'payCode' => $payCode->id,
                // The sweeps ask tenant A's merchant login about these, so they are Farragut Grind's.
                'merchantPayout' => MerchantPayout::where('merchant_id', $farragut->id)->orderBy('id')->value('id'),
                'product' => MerchantProduct::where('merchant_id', $farragut->id)->orderBy('id')->value('id'),
                'feedback' => $users[Role::EmployerAdmin->value]->feedback()->orderBy('id')->value('id'),
                'contactMessage' => ContactMessage::where('name', self::MARKER_A.' Contact')->value('id'),
                'clearedRedemption' => $cleared->id,
                'merchantRedemption' => Redemption::where('merchant_id', $farragut->id)->where('status', Redemption::STATUS_APPROVED)->orderBy('id')->value('id'),
            ],
        ];
    }

    private function buildTenantB(): array
    {
        $m = self::MARKER_B;
        $ledger = app(CreditLedger::class);

        // A small square around Union Station, well away from the Golden Triangle.
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['name' => "{$m} District"],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-77.0100, 38.8930], [-77.0000, 38.8930], [-77.0000, 38.9020], [-77.0100, 38.9020], [-77.0100, 38.8930]]]]]]]);
        $district = District::create([
            'name' => "{$m} District", 'slug' => strtolower($m), 'boundary_geojson' => $geojson, 'boundary_sha256' => hash('sha256', $geojson),
            'description' => "{$m} test district around Union Station.", 'source_name' => "{$m} test fixture",
            'source_url' => 'https://example.test/'.strtolower($m), 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01',
        ]);
        $district->forceFill(['member_businesses' => 400, 'program_starts_on' => '2026-10-01'])->save();

        $bid = Bid::create(['name' => "{$m} BID", 'city' => "{$m} City", 'district_id' => $district->id]);
        $employer = Employer::create(['district_id' => $district->id, 'name' => "{$m} Employer",
            'monthly_allowance_cents' => 5000, 'staff_count' => 10]);

        $users = [
            Role::EmployerAdmin->value => $this->tenantLogin(Role::EmployerAdmin, "{$m} Hradmin"),
            Role::Employee->value => $this->tenantLogin(Role::Employee, "{$m} Employeeone"),
            Role::Merchant->value => $this->tenantLogin(Role::Merchant, "{$m} Merchantlogin"),
            Role::BidAdmin->value => $this->tenantLogin(Role::BidAdmin, "{$m} Bidadmin"),
        ];
        $employees = [
            Employee::create(['employer_id' => $employer->id, 'display_name' => "{$m} Employee One", 'user_id' => $users[Role::Employee->value]->id]),
            Employee::create(['employer_id' => $employer->id, 'display_name' => "{$m} Employee Two", 'user_id' => $this->tenantLogin(Role::Employee, "{$m} Employeetwo")->id]),
            Employee::create(['employer_id' => $employer->id, 'display_name' => "{$m} Employee Three", 'user_id' => $this->tenantLogin(Role::Employee, "{$m} Employeethree")->id]),
        ];

        // Union Station: inside the square, and a DC address FakesDcAddresses knows.
        $merchant = Merchant::create(['name' => "{$m} Cafe", 'category' => 'cafe', 'address' => '50 Massachusetts Ave NE',
            'user_id' => $users[Role::Merchant->value]->id, 'district_id' => $district->id, 'latitude' => 38.89761945, 'longitude' => -77.00617579,
            'district_approved_at' => now(), 'live_at' => now()]);

        OrganizationMembership::ensure($users[Role::EmployerAdmin->value], Role::EmployerAdmin, $employer);
        OrganizationMembership::ensure($users[Role::BidAdmin->value], Role::BidAdmin, $district);
        // A real employer: it has accepted the employer terms, so it behaves as tenant A's does (ADR 0047 step 8).
        EmployerTermsAcceptance::create(['employer_id' => $employer->id, 'terms_version' => (string) config('employer_signup.terms_version'),
            'accepted_by_user_id' => $users[Role::EmployerAdmin->value]->id, 'accepted_by_name' => "{$m} Hradmin", 'accepted_by_title' => "{$m} HR Director", 'accepted_at' => now()]);
        OrganizationMembership::ensure($users[Role::Merchant->value], Role::Merchant, $merchant);
        foreach ($employees as $employee) {
            OrganizationMembership::ensure($employee->user, Role::Employee, $employer);
        }

        $ledger->purchase($employer, 100000, "{$m}PUR1");
        $pending = $ledger->requestPurchase($employer, 20000, "{$m}PUR2");
        foreach ($employees as $employee) {
            $ledger->allocate($employer, $employee, self::AMOUNT_B_CENTS);
        }

        $cleared = $this->redeemAs($employees[0], $merchant, 1200, 'clear');
        $held = $this->redeemAs($employees[1], $merchant, 1500, 'hold');
        $correction = $this->refundRequestFor($cleared, $users[Role::Employee->value], "{$m} correction note");
        $payCode = app(PayCodes::class)->issue($employees[2]->fresh(), $merchant, 700);

        [$application] = app(MerchantApplications::class)->submit([
            'business_name' => "{$m} Bakery", 'address' => '50 Massachusetts Ave NE', 'category' => 'cafe',
            'contact_email' => strtolower($m).'.bakery@example.test', 'independence_answer' => "{$m} one shop, locally owned.",
        ], $district);
        $this->eligibilityFake();
        $application = app(MerchantApplications::class)->runCheck($application, $users[Role::BidAdmin->value]);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));

        $employerApplication = $this->employerApplicationIn($district, $m, 38.89761945, -77.00617579);

        Partnership::create(['bid_id' => $bid->id, 'district_id' => $district->id, 'exclusive' => false, 'starts_on' => '2026-10-01',
            'revenue_share_bps' => 0, 'data_terms' => "{$m} data terms.", 'status' => Partnership::STATUS_ACTIVE, 'is_demo' => true]);
        $payment = $this->programFeePayment($district, $m);
        $this->contactAndFeedback($m, $users[Role::EmployerAdmin->value]);

        // A simulated payout of part of what merchant B earned (clearing makes none in simulated mode).
        $payout = $ledger->payout($merchant->fresh(), 1000, MerchantPayout::STATUS_SIMULATED)->id;

        return [
            'users' => $users,
            'employer' => $employer,
            'merchant' => $merchant,
            'district' => $district,
            'bid' => $bid,
            'ids' => [
                'merchant' => $merchant->id,
                'merchantChangeRequest' => $this->shopChange($merchant, $m),
                'employee' => $employees[0]->id,
                'employeeGroup' => $this->group($employer, $m),
                'creditAllocation' => $employer->creditAllocations()->orderBy('id')->value('id'),
                'payrollCorrection' => $this->payrollCorrection($employer),
                'signInEmailChange' => $this->signInMove($users[Role::Employee->value]),
                'redemption' => $held->id,
                'purchase' => $pending->id,
                'application' => $application->id,
                'employerApplication' => $employerApplication->id,
                'correction' => $correction->id,
                'payment' => $payment->id,
                'payCode' => $payCode->id,
                'merchantPayout' => $payout,
                'product' => null,
                'feedback' => $users[Role::EmployerAdmin->value]->feedback()->orderBy('id')->value('id'),
                'contactMessage' => ContactMessage::where('name', "{$m} Contact")->value('id'),
                'clearedRedemption' => $cleared->id,
                'merchantRedemption' => $cleared->id,
            ],
        ];
    }

    /** A group only its own HR may read or change (ADR 0061). */
    private function group(Employer $employer, string $marker): int
    {
        return EmployeeGroup::create(['employer_id' => $employer->id, 'name' => "{$marker} group", 'monthly_cents' => $marker === self::MARKER_B ? self::AMOUNT_B_CENTS : self::AMOUNT_A_CENTS])->id;
    }

    /** A correction for payroll that HR could cancel (ADR 0065), on another gift than 'creditAllocation'. */
    private function payrollCorrection(Employer $employer): int
    {
        $gift = $employer->creditAllocations()->orderByDesc('id')->value('id');

        return PayrollCorrection::create(['employer_id' => $employer->id, 'credit_allocation_id' => $gift, 'kind' => PayrollCorrectionKind::GivenByMistake, 'once_ref' => "mistake:{$gift}:1"])->id;
    }

    /** A move of a sign-in that HR could confirm or refuse (ADR 0061). */
    private function signInMove(User $user): int
    {
        return SignInEmailChange::create(['user_id' => $user->id, 'open_user_id' => $user->id, 'kind' => SignInEmailChange::BY_LOCAL_GOODS,
            'new_email' => "own.address.{$user->id}@example.test", 'token_hash' => hash('sha256', "fake-token-{$user->id}"), 'expires_at' => now()->addDays(14)])->id;
    }

    /** A marked employer application waiting for review (ADR 0047 step 8), written directly: no address lookup. */
    private function employerApplicationIn(District $district, string $marker, float $lat, float $lng): EmployerApplication
    {
        return EmployerApplication::create([
            'organization_name' => "{$marker} Employer Applicant", 'district_id' => $district->id, 'office_address' => "1 {$marker} Office St NW",
            'matched_address' => "1 {$marker} OFFICE STREET NW", 'latitude' => $lat, 'longitude' => $lng,
            'contact_name' => "{$marker} Applicant", 'contact_title' => "{$marker} HR Lead", 'contact_email' => strtolower($marker).'.employer@example.test',
            'headcount' => 25, 'status' => EmployerApplication::APPLIED, 'status_token_hash' => hash('sha256', $marker.'-employer-application'),
            'terms_version' => (string) config('employer_signup.terms_version'),
        ]);
    }

    private function tenantLogin(Role $role, string $name): User
    {
        // Its membership is made for tenant B below, never the default district's.
        return User::factory()->role($role)->withoutMembership()->create(['name' => $name, 'email' => Str::slug($name, '.').'@example.test']);
    }

    private function redeemAs(Employee $employee, Merchant $merchant, int $cents, string $verdict): Redemption
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict($verdict === 'hold' ? 90 : 10, $verdict));
        $redemption = app(RedemptionService::class)->redeem($employee->fresh(), $merchant, $cents);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));

        return $redemption;
    }

    private function refundRequestFor(Redemption $redemption, User $by, string $note): Correction
    {
        return Correction::create([
            'type' => Correction::TYPE_REDEMPTION_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => Correction::openKeyFor(Correction::TYPE_REDEMPTION_REFUND, $redemption->id),
            'requested_by_user_id' => $by->id, 'requested_by_role' => Role::Employee->value, 'reason_category' => 'wrong_amount',
            'note' => $note, 'redemption_id' => $redemption->id, 'merchant_id' => $redemption->merchant_id, 'employee_id' => $redemption->employee_id,
        ]);
    }

    private function programFeePayment(District $district, string $marker): BidProgramFeePayment
    {
        return BidProgramFeePayment::create([
            'district_id' => $district->id, 'program_year' => 1, 'period_starts_on' => '2026-10-01', 'period_ends_on' => '2027-09-30',
            'tier' => "{$marker} Tier", 'member_businesses' => 400, 'amount_cents' => 250000, 'currency' => 'usd',
            'status' => BidProgramFeePayment::STATUS_PENDING, 'fee_key' => $district->id.':1', 'payment_token' => (string) Str::uuid(),
        ]);
    }

    private function contactAndFeedback(string $marker, User $by): void
    {
        ContactMessage::create(['name' => "{$marker} Contact", 'email' => strtolower($marker).'.contact@example.test',
            'organisation' => "{$marker} Organisation", 'sender_type' => ContactSenderType::Employer->value, 'message' => "{$marker} contact message."]);
        $by->feedback()->create(['page_url' => url('/employer'), 'category' => FeedbackCategory::Functionality, 'rating' => 3,
            'severity' => FeedbackSeverity::ShouldFix, 'comment' => "{$marker} feedback comment."]);
    }

    private function eligibilityFake(): void
    {
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(json_encode([
            'eligible' => true, 'classification' => 'independent', 'confidence' => 0.9,
            'reasoning' => 'A single shop run by a local owner, as far as I know.', 'needs_human_review' => false,
        ])));
    }

    /** An open request for a new name (ADR 0058), so each tenant has one the other must not reach. */
    private function shopChange(Merchant $merchant, string $m): int
    {
        return MerchantChangeRequest::create(['merchant_id' => $merchant->id, 'kind' => MerchantChangeRequest::NAME, 'old_details' => ['name' => $merchant->name],
            'new_details' => ['name' => "{$m} New Name", 'licence_number' => '400300000001', 'checks' => []], 'status' => MerchantChangeRequest::REQUESTED, 'requested_by_user_id' => $merchant->user_id])->id;
    }
}
