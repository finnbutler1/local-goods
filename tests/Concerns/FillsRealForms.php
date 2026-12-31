<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\ContactMessage;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Invitations\Invitations;
use App\Services\Payments\OperatingAccountSetup;
use App\Support\Confirmations;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * Every form with a one-time key (ADR 0052), opened on its real page by the
 * right person and filled in. realForm() may be called again for a second,
 * freshly opened copy. Use after the demo seed, with SubmitsRealForms,
 * MakesCorrections, FakesDcAddresses, MakesApplications,
 * MakesEmployerApplications and SendsEmail.
 */
trait FillsRealForms
{
    use MakesBuildings;

    protected const INVITED = 'wren.new@inbox.test';

    protected const WHY = 'Example reason (synthetic).';

    /** @var array<string, mixed> what a form is about, so a second copy is about the same thing */
    private array $about = [];

    private function about(string $what, callable $make): mixed
    {
        return $this->about[$what] ??= $make();
    }

    /** @return array{string, array<string, mixed>} the address it posts to, and every field */
    protected function realForm(string $route): array
    {
        $this->fakeDcAddresses();
        $grind = Merchant::where('name', 'Farragut Grind')->value('id');
        $open = function (Role $role, string $page, array $with, array $having = [], array $parameters = []) use ($route): array {
            $this->signIn($role);
            $to = route($route, $parameters);

            return [$to, $with + $this->formOn($page, $to, $having)];
        };

        return match ($route) {
            'employee.redeem' => $open(Role::Employee, route('employee.wallet', ['merchant' => $grind]), ['amount' => '6.50']),
            'employee.pay-code.store' => $open(Role::Employee, route('employee.wallet', ['tab' => 'in-person', 'pay_merchant' => $grind]), ['amount' => '6.50']),
            'employer.allocations.store' => $open(Role::EmployerAdmin, route('employer.dashboard'),
                ['occasion' => 'recognition', 'tax_cover' => 'employee', 'amount' => '25', 'employee_id' => Employee::orderBy('id')->value('id')], ['mode' => 'individual']),
            'employer.monthly.store' => $this->monthlyForm(),
            'building.give.store' => $this->buildingGiftForm(),
            'employer.upload.store' => $this->uploadForm(),
            'employer.purchases.store' => $open(Role::EmployerAdmin, route('employer.dashboard'), ['purchase_amount' => '100']),

            'contact.store' => $this->asVisitor(route('contact'), route($route),
                ['name' => 'Riley Example', 'email' => 'riley@inbox.test', 'sender_type' => 'employer', 'message' => 'Could we try Local Goods at our office?']),
            'apply.store' => $this->asVisitor(route('apply'), route($route), $this->applicationData() + ['prototype' => '1']),
            'employers.apply.store' => $this->asVisitor(route('employers.apply'), route($route),
                $this->employerApplicationData() + ['district_id' => $this->openDistrict()->id, 'prototype' => '1', 'authority' => '1']),

            'feedback.store' => $open(Role::Employee, route('employee.wallet'), ['category' => 'ux_design', 'rating' => '4', 'severity' => 'nice_to_have', 'comment' => 'Example comment.']),
            'employer.payroll-tax.corrections.store' => $open(Role::EmployerAdmin, route('employer.payroll-tax.gift', $gift = $this->ownGift()), ['repaid_amount' => '5.00', 'repaid_on' => now('America/New_York')->format('Y-m-d')], ['kind' => 'repaid'], [$gift]),
            'employer.groups.store' => $open(Role::EmployerAdmin, route('employer.groups'), ['group_name' => 'Example group', 'monthly' => '75']),
            'employer.roster.store' => $open(Role::EmployerAdmin, route('employer.people'), ['display_name' => 'Wren Okafor']),
            'merchant.menu.store' => $open(Role::Merchant, route('merchant.menu'), ['name' => 'Example Muffin', 'price' => '4.25']),
            'merchant.details.store' => $open(Role::Merchant, route('merchant.details'),
                ['name' => 'Example Grind', 'legal_name' => 'Example Grind LLC', 'licence_number' => '400399990001'], ['kind' => 'name']),
            'admin.changelog.store' => $open(Role::PlatformAdmin, route('admin.changelog.index'), ['title' => 'Example entry', 'body' => 'Example body.']),
            'admin.contact.reply' => $open(Role::PlatformAdmin, route('admin.contact.index'),
                ['body' => 'Thanks for writing. We would be glad to show you a demo.', 'confirmed' => Confirmations::REPLY_TO_CONTACT], [], [$this->contactMessage()]),
            'bid-admin.collusion-example' => $open(Role::BidAdmin, route('bid-admin.dashboard'), []),
            'bid-admin.merchants.decide' => $open(Role::BidAdmin, route('bid-admin.merchants'), ['decision' => 'approve', 'note' => 'Example note.'], [], [$this->candidate()]),
            'admin.operating.sweep' => $this->sweepForm(),

            'employer.invitations.store' => $open(Role::EmployerAdmin, route('employer.people'), ['role' => 'employer_admin', 'email' => self::INVITED]),
            'bid-admin.invitations.store' => $open(Role::BidAdmin, route('bid-admin.people'),
                ['kind' => 'employer_admin', 'employer_id' => Employer::orderBy('id')->value('id'), 'email' => self::INVITED]),
            'admin.invitations.store' => $open(Role::PlatformAdmin, route('admin.invitations'),
                ['district_id' => District::default()->id, 'email' => self::INVITED], ['kind' => 'bid_admin']),
            'employer.invitations.renew' => $open(Role::EmployerAdmin, route('employer.people'), ['confirmed' => Confirmations::NEW_INVITATION_LINK], [], [$this->openInvitation()]),
            'bid-admin.invitations.renew' => $open(Role::BidAdmin, route('bid-admin.people'), ['confirmed' => Confirmations::NEW_INVITATION_LINK], [], [$this->openInvitation()]),
            'admin.invitations.renew' => $open(Role::PlatformAdmin, route('admin.invitations'), ['confirmed' => Confirmations::NEW_INVITATION_LINK], [], [$this->openInvitation()]),

            'employee.correction.store' => $open(Role::Employee, route('employee.wallet'), ['reason' => 'wrong_amount', 'note' => 'Example note.'], [], [$this->ownSale()]),
            'merchant.correction.redemption' => $open(Role::Merchant, route('merchant.dashboard'), ['reason' => 'wrong_amount', 'note' => 'Example note.'], [], [$this->ownSale()]),
            'merchant.correction.payout' => $open(Role::Merchant, route('merchant.dashboard'), ['reason' => 'not_received', 'note' => 'Example note.'], [], [$this->stripePayout()]),
            'employer.correction.store' => $open(Role::EmployerAdmin, route('employer.dashboard'), ['reason' => 'bought_too_much', 'note' => 'Example note.']),
            default => throw new LogicException("Nobody has said how to fill in {$route}: add it here, so its real page is tested."),
        };
    }

    /** A public form, opened signed out and filled in for longer than a bot would take. */
    private function asVisitor(string $page, string $to, array $with): array
    {
        $this->fakeDcAddresses();
        auth()->logout();
        $form = $this->formOn($page, $to);
        $this->travel(5)->seconds();

        return [$to, $with + $form];
    }

    private function openDistrict(): District
    {
        config(['employer_signup.enabled' => true]);

        return $this->about('district', fn () => $this->realDistrict());
    }

    private function contactMessage(): ContactMessage
    {
        $this->emailOn();

        return $this->about('message', fn () => ContactMessage::create(['name' => 'Riley Example', 'email' => 'riley@inbox.test', 'sender_type' => 'employer', 'message' => 'Could we try it?']));
    }

    private function openInvitation(): Invitation
    {
        return $this->about('invitation', fn () => app(Invitations::class)->create($this->signIn(Role::PlatformAdmin), Employer::orderBy('id')->firstOrFail(), Role::EmployerAdmin, 'pending@inbox.test')['invitation']);
    }

    /** A cleared sale of the signed-in employee at the signed-in merchant's shop. */
    protected function ownSale(): Redemption
    {
        return $this->about('sale', fn () => $this->cleared(650, $this->signIn(Role::Employee)->employee()->first()));
    }

    /** The demo employer's newest gift. */
    private function ownGift(): int
    {
        return $this->about('gift', fn () => (int) CreditAllocation::where('employer_id', Employer::orderBy('id')->value('id'))->latest('id')->value('id'));
    }

    private function stripePayout(): MerchantPayout
    {
        return $this->about('payout', function () {
            if (! isset($this->stripe)) {
                $this->fakeStripe();
            }
            $this->onboard();
            $this->stripePurchase(50000);
            $this->cleared(650);

            return MerchantPayout::stripe()->latest('id')->firstOrFail();
        });
    }

    private function candidate(): string
    {
        return $this->about('candidate', function () {
            $this->signIn(Role::BidAdmin);
            preg_match('#/bid-admin/merchants/([^/"]+)/decisions#', $this->get(route('bid-admin.merchants'))->getContent(), $found);

            return $found[1];
        });
    }

    /** This month's list with two people ticked, each time two others: this month's gift is given once. */
    private function monthlyForm(): array
    {
        $to = route('employer.monthly.store');
        // The demo's own month is already given: the next one, once.
        $this->about('next month', fn () => $this->travelTo(now()->addMonthNoOverflow()) ?? true);
        $this->signIn(Role::EmployerAdmin);
        preg_match_all('/name="employee_ids\[\]" value="(\d+)"/', $this->get(route('employer.monthly'))->assertOk()->getContent(), $people);
        $form = $this->formOn(route('employer.monthly'), $to);

        return [$to, ['employee_ids' => array_slice($people[1], 0, 2), 'tax_cover' => 'employee'] + $form];
    }

    /** A building's move-in gift for two residents, checked on the real page. */
    private function buildingGiftForm(): array
    {
        [$building, $manager] = $this->about('a building', function () {
            $manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
            $building = $this->makeBuilding('Example House', District::orderBy('id')->value('id'), 2, $manager);
            app(CreditLedger::class)->purchase($building, 50000, 'TEST-BUILDING');

            return [$building, $manager];
        });
        $this->actingAsWithoutMembership($manager);
        $page = $this->post(route('building.give.preview'), ['occasion' => 'move_in', 'who' => 'all'])->assertOk()->getContent();
        $to = route('building.give.store');
        $form = array_diff_key($this->formIn($page, $to), ['resident_ids[]' => 1]);

        return [$to, ['resident_ids' => $building->employees()->orderBy('id')->pluck('id')->map(strval(...))->all()] + $form];
    }

    /** A list of three, checked on the real page. */
    private function uploadForm(): array
    {
        $this->signIn(Role::EmployerAdmin);
        $file = UploadedFile::fake()->createWithContent('list.csv', "name,work email\nWren Example,wren@inbox.test\nXan Sample,\nYael Made-Up,\n");
        $page = $this->post(route('employer.upload.check'), ['file' => $file])->assertOk()->getContent();
        $to = route('employer.upload.store');

        return [$to, ['rows' => ['2', '3', '4']] + $this->formIn($page, $to)];
    }

    /** Local Goods earned $2.50; the platform admin reviews a sweep of $1.00 and gets the form that confirms it. */
    private function sweepForm(): array
    {
        $this->about('earned', function () {
            if (isset($this->stripe)) {
                app(OperatingAccountSetup::class)->create('127.0.0.1');
                config(['payments.platform_fee_percent' => '2.5']);

                return $this->stripePurchase(10000);
            }
            config(['payments.platform_fee_percent' => '2.5']);
            $ledger = app(CreditLedger::class);
            $ledger->payPurchase($ledger->requestPurchase(Employer::orderBy('id')->firstOrFail(), 10000));
            config(['payments.platform_fee_percent' => '0']);

            return CreditPurchase::latest('id')->firstOrFail();
        });
        $this->signIn(Role::PlatformAdmin);
        $page = $this->post(route('admin.operating.sweep.review'), ['amount' => '1.00', 'reason' => self::WHY])->assertOk()->getContent();

        return [$to = route('admin.operating.sweep'), ['confirm' => '1'] + self::formIn($page, $to)];
    }
}
