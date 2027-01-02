<?php

namespace App\Services\Sandbox;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use Illuminate\Support\Str;

/**
 * What a sandbox can open (ADR 0045). Only the money loop: buy, give, pay,
 * see the payout and the impact, review a held payment. Everything else is a
 * 404 inside a sandbox, including every /admin page (reviewer names, Stripe
 * reconciliation, sweeps, fee settings, the public judge link), Your account,
 * sign-in pages, feedback and the evals. Plus one optional step: a new shop
 * applies (sandbox.apply, the sandbox's own form) and the BID admin decides. Route names, exact or "prefix.*".
 */
final class SandboxRoutes
{
    public const ALLOWED = [
        'sandbox.*',
        // Footer links on every page
        'privacy',
        'terms',
        'faq',
        // The first of two identical forms is still being checked (ADR 0052)
        'forms.checking',
        // Employer (HR)
        'employer.dashboard',
        'employer.program.update',
        'employer.purchases.store',
        'employer.purchases.checkout',
        'employer.purchases.pay',
        'employer.purchases.status',
        'employer.purchases.cancel',
        'employer.purchases.sandbox-return',
        'employer.allocations.store',
        'employer.monthly',
        'employer.monthly.store',
        'employer.correction.store',
        'employer.payroll.csv',
        'employer.payroll-tax',
        'employer.payroll-tax.*',
        // Impact reports (ADR 0060)
        'employer.billing',
        'employer.billing.receipt',
        'employer.reports',
        'employer.reports.csv',
        // A residential building's own pages (ADR 0062)
        'building.*',
        // Its manager's other building, from the button on Building Home (only their own memberships)
        'choose.store',
        // People (ADR 0047 step 6): invite links, the roster and removing access. An invite made
        // here lives in this sandbox's file and is accepted in this same browser (/invite).
        'employer.people',
        'employer.invitations.*',
        'employer.roster.*',
        'employer.upload',
        'employer.upload.*',
        'employer.groups',
        'employer.groups.*',
        'employer.memberships.*',
        'invite',
        'invite.*',
        // District People (ADR 0047 step 7): a BID admin invites an employer's HR admin or a merchant's
        // login, in either sandbox district, and removes access there. Accepted in this same browser.
        'bid-admin.people',
        'bid-admin.invitations.*',
        'bid-admin.memberships.*',
        // Employee
        'explore',
        'shops.*',
        'pay',
        'wallet',
        'employee.home',
        'employee.demo-tools',
        'employee.redeem',
        'employee.pay-code.*',
        'employee.correction.store',
        'employee.credits',
        'employee.credits.update',
        // Merchant
        'merchant.dashboard',
        'merchant.orders.new',
        'merchant.decisions',
        'employee.decisions',
        'merchant.menu',
        'merchant.menu.store',
        'merchant.menu.update',
        'merchant.redemptions.csv',
        'merchant.reports',
        'merchant.reports.csv',
        'merchant.pay-code.*',
        'merchant.counter',
        'merchant.counter.now',
        'merchant.correction.*',
        'merchant.redemption.cancel',
        // BID admin and the Local Goods reviewer
        'bid-admin.home',
        'bid-admin.dashboard',
        'bid-admin.approve',
        'bid-admin.deny',
        'bid-admin.collusion-example',
        'bid-admin.impact',
        'bid-admin.reports',
        'bid-admin.reports.csv',
        'bid-admin.participation',
        'bid-admin.corrections',
        'bid-admin.corrections.*',
        // A new shop joins (ADR 0045 addendum): the queue, one application, the check
        // (address lookup and AI, both capped), approve (live at once here) and decline.
        'bid-admin.applications',
        'bid-admin.applications.show',
        'bid-admin.applications.check',
        'bid-admin.applications.approve',
        'bid-admin.applications.decline',
        'bid-admin.applications.correction',
        'bid-admin.applications.recheck',
        // Shops (ADR 0058): suspend one and open it again. Pausing payouts and closing are for Local Goods.
        'bid-admin.shops',
        'bid-admin.shops.show',
        'bid-admin.shops.suspend',
        'bid-admin.shops.reopen',
        // A new employer joins (ADR 0047 step 8): the queue, one application, approve and decline,
        // then the new HR admin accepts the employer terms.
        'bid-admin.employer-applications',
        'bid-admin.employer-applications.show',
        'bid-admin.employer-applications.approve',
        'bid-admin.employer-applications.decline',
        'employer.terms.accept',
        'money',
    ];

    /**
     * The role bar: key => [label, role, where it lands].
     *
     * @var array<string, array{0: string, 1: Role, 2: string}>
     */
    public const ROLES = [
        'employer' => ['Employer (HR)', Role::EmployerAdmin, 'employer.dashboard'],
        'employee' => ['Employee', Role::Employee, 'explore'],
        'merchant' => ['Merchant', Role::Merchant, 'merchant.dashboard'],
        'bid_admin' => ['BID admin', Role::BidAdmin, 'bid-admin.home'],
        'reviewer' => ['Local Goods reviewer', Role::PlatformAdmin, 'bid-admin.dashboard'],
        // The two demo residential buildings, in the second demo district (ADR 0062).
        'building_manager' => ['Building manager', Role::EmployerAdmin, 'building.home'],
        'resident' => ['Resident', Role::Employee, 'explore'],
    ];

    /** Roles of the demo buildings: each is one login, and choosing it moves the visitor to the buildings' district. */
    public const BUILDING_ROLES = ['building_manager', 'resident'];

    /** Two minutes with a landlord (ADR 0062): the last three steps of the checklist. */
    public const BUILDING_STEPS = 13;

    /** Opens this month so far, so the payment just made is in it. */
    public const BUILDING_REPORT_STEP = 15;

    public const BUILDING_GIVE_HOW = 'The Alderwick is a fictional building. On Give Credits, choose Move-in, tick W.H. (that\'s Wren Halloway, who moved in this month) and press through: you see the list first, and nothing is given until you say yes.';

    public const BUILDING_SPEND_HOW = 'You are now Wren. The credits are at the top. Pick a shop, choose something from its menu and pay.';

    public const BUILDING_REPORT_HOW = 'Back as the manager, on this month\'s report: what was given, and what residents spent together. Never who, or where. Then press Fennimore House on Building Home to see a small building\'s figures stay hidden, and why.';

    /** Step 2: credits are given from the employer role, not the employee's. */
    public const GIVE_STEP = 'As Employer (HR): in Give credits, choose J.R. · #001 (that\'s Jordan Rivera, the employee you\'ll pay), enter an amount, and press Give. Employers see initials only, for privacy.';

    public const PAY_STEP = 'Spend credits at any participating merchant (try Farragut Grind for a coffee, K Street Cuts for a haircut or Triangle Stems for a birthday card): pick items from its menu, or get a pay code to pay in person. Then press Merchant, or "See this as the merchant", to see the sale from the shop\'s side.';

    /** The impact step, which mentions the second demo district (ADR 0047 step 4). */
    public const IMPACT_STEP = 4;

    public const SECOND_DISTRICT_HINT = 'Then choose %s under District and press BID admin: each BID sees only its own district.';

    /** The optional last step: the sandbox's own Apply to join, then the BID admin decides (ADR 0045 addendum). */
    public const JOIN_STEP = 7;

    public const JOIN_HOW = 'As BID admin, open Merchant Applications and press "Apply as a new shop". Make up an independent shop at a real address inside the district (like 1700 K St NW) and send it. Then open it, run the eligibility check (the AI only suggests) and approve it. Press Employee and pay there as Jordan, then press Merchant, or pick the shop under Change merchant, to see the sale from its side.';

    /** The optional employer step: the sandbox's own employer sign-up, approved by the BID admin (ADR 0047 step 8). */
    public const EMPLOYER_JOIN_STEP = 8;

    public const EMPLOYER_JOIN_HOW = 'As BID admin, open Employer Applications and press "Sign up as a new employer". Make up an organization with an office at a real address inside the district (like 1700 K St NW) and send it. Approve it as the BID admin, then go back to Sign up as a new employer and press "Set up your sign-in": you become its HR admin in this browser. Accept the employer terms, then buy credits.';

    /** The optional steps for HR's month (ADR 0061). */
    public const MONTH_HOW = 'Everyone who got a monthly gift last month, with today\'s amounts. New people start unticked. Two example groups, Interns and Front Desk, have their own amount. Nobody gets anything until you press Approve. If you need more credits, the page says how many and fills in the Buy form.';

    public const UPLOAD_HOW = 'Download the sample file on that page, then upload it. Check every row, tick who to add, and press Add. The file is never kept. The sandbox sends no email, so no invites go out: make an invite link on People instead.';

    public const LEAVING_HOW = 'On People, press "They\'ve left" next to J.R. · #001 (that\'s Jordan Rivera). New credits stop; then press Employee to see that Jordan can still spend what is there. The sandbox sends no email, so one part is only explained here: on the live site, links that open the account stop going to the work address, and Jordan can add an email address of their own to keep getting in. "They\'re back" undoes it.';

    public const BILLING_HOW = 'Every purchase, what went back, and a receipt you can print for each. No real money was charged.';

    /**
     * The "Try this" checklist: [what to do, how, role key, page it opens, optional #anchor on that page].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4?: string}>
     */
    public const CHECKLIST = [
        ['Buy credits', 'Under Buy credits, buy up to $5,000 of credits. The payment is simulated: no card is charged and Stripe is not contacted.', 'employer', 'employer.dashboard'],
        ['Give credits to an employee', self::GIVE_STEP, 'employer', 'employer.dashboard', 'allocate'],
        ['Pay at a merchant', self::PAY_STEP, 'employee', 'explore'],
        ['See what the merchant is owed (payouts are grouped and paid later; in the sandbox they stay simulated)', 'Once the fraud check clears the sale, it shows under Redemptions received and its amount is added to Owed, simulated.', 'merchant', 'merchant.dashboard'],
        ['See the district\'s impact', 'Spending at independent merchants in the district, counted from the ledger.', 'bid_admin', 'bid-admin.impact'],
        ['Try a suspicious payment', 'Press "Try a suspicious redemption", then confirm it on the shop\'s page. The AI usually holds it. If the AI clears it, a large payment still waits for a person.', 'employee', 'employee.demo-tools'],
        ['Decide a held payment', 'In Fraud Review, approve or deny the held payment, with a reason. Approving pays the merchant (simulated).', 'reviewer', 'bid-admin.dashboard'],
        self::JOIN_STEP => ['Optional: a new shop joins', self::JOIN_HOW, 'bid_admin', 'bid-admin.applications'],
        self::EMPLOYER_JOIN_STEP => ['Optional: a new employer joins', self::EMPLOYER_JOIN_HOW, 'bid_admin', 'bid-admin.employer-applications'],
        ['Optional: repeat last month', self::MONTH_HOW, 'employer', 'employer.monthly'],
        ['Optional: add people from a file', self::UPLOAD_HOW, 'employer', 'employer.upload'],
        ['Optional: someone leaves', self::LEAVING_HOW, 'employer', 'employer.people'],
        ['Optional: billing and receipts', self::BILLING_HOW, 'employer', 'employer.billing'],
        self::BUILDING_STEPS => ['Give a move-in gift', self::BUILDING_GIVE_HOW, 'building_manager', 'building.give'],
        ['Spend some of it as the resident', self::BUILDING_SPEND_HOW, 'resident', 'explore'],
        self::BUILDING_REPORT_STEP => ['Open the building\'s report', self::BUILDING_REPORT_HOW, 'building_manager', 'building.reports'],
    ];

    /** Step 1 of the checklist says to use Stripe's test card when this sandbox has its own Stripe test account. */
    public const CHECKLIST_STRIPE_BUY = 'Under Buy credits, buy up to $5,000 of credits and pay with Stripe\'s card form. '.SandboxStripe::TEST_CARD_HINT.' It is a separate Stripe test account, and nothing reaches the live demo.';

    /**
     * The checklist as shown: CHECKLIST, with step 1's wording following
     * whether Stripe Checkout is on in this sandbox (ADR 0045 addendum).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4?: string}>
     */
    public static function checklist(): array
    {
        $steps = self::CHECKLIST;
        if (SandboxStripe::available()) {
            $steps[0][1] = self::CHECKLIST_STRIPE_BUY;
        }
        // Mentioned once, on the impact step, when this sandbox has the second demo district (ADR 0047 step 4).
        $districts = app(SandboxDistricts::class);
        if (Sandbox::active() && $districts->offersChoice()) {
            $steps[self::IMPACT_STEP][1] .= ' '.sprintf(self::SECOND_DISTRICT_HINT, $districts->all()->last()->shortName());
        }

        return $steps;
    }

    public static function allows(?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }

        foreach (self::ALLOWED as $pattern) {
            if (Str::is($pattern, $routeName)) {
                return true;
            }
        }

        return false;
    }

    /** Role keys that have their own login in every sandbox district (ADR 0047 step 4); the reviewer is one, platform-wide. */
    public const DISTRICT_ROLES = ['employer', 'employee', 'merchant', 'bid_admin'];

    /**
     * The sandbox login for a role key: e.g. employer@sandbox.invalid in the
     * demo district, employer-larkspur-row@sandbox.invalid in another one.
     */
    public static function email(string $key, ?string $districtSlug = null): string
    {
        $suffix = $districtSlug === null || $districtSlug === config('districts.default_slug') || ! in_array($key, self::DISTRICT_ROLES, true)
            ? '' : '-'.$districtSlug;

        return $key.$suffix.'@'.config('sandbox.email_domain');
    }

    /** The role bar's key for what this membership does: a building's manager and residents have their own (ADR 0062). */
    public static function keyFor(?OrganizationMembership $membership): ?string
    {
        $building = (bool) $membership?->employer()?->isBuilding();
        foreach (self::ROLES as $key => [, $role]) {
            if ($role === $membership?->role && in_array($key, self::BUILDING_ROLES, true) === $building) {
                return $key;
            }
        }

        return null;
    }
}
