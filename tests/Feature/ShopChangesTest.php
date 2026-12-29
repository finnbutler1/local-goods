<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest as Change;
use App\Models\MerchantStatusChange;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\Checks\Duplicates;
use App\Services\Districts\ShopChanges;
use App\Services\Districts\ShopStatus;
use App\Services\Payments\MerchantPayouts;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesShopChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\TwoTenants;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** A live shop's new name or address (ADR 0058): the old details stay until a person approves, then a person checks the shop again. */
class ShopChangesTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesCorrections, MakesShopChanges, SetsPaymentLimits, TwoTenants, UsesFakeStripe;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    private const WHY = 'Example: seen on the new sign.';

    private int $shopId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->shopId = $this->farragut()->id;
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(50000);
        $this->fakeDcAddresses();
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));
    }

    /** By its number: its name changes. */
    private function shop(): Merchant
    {
        return Merchant::findOrFail($this->shopId);
    }

    private function assertRefused(string $why, callable $try): void
    {
        try {
            $try();
        } catch (InvalidArgumentException $e) {
            $this->assertSame($why, $e->getMessage());

            return;
        }
        $this->fail('Should be refused: '.$why);
    }

    public function test_a_new_name_waits_for_a_person_then_for_a_second_check_and_owed_money_is_paid_once(): void
    {
        $before = $this->shop()->only(['name', 'legal_name', 'address', 'licence_number', 'live_at']);
        $ai = FakeClaudeClient::verdict(10, 'clear');
        $this->app->instance(ClaudeClient::class, $ai);

        $change = $this->askForChange();
        $this->assertEquals($before, $this->shop()->only(array_keys($before)), 'Nothing changes yet');
        $this->assertNull($this->shop()->confirmation_needed_at);
        $this->assertSame(['licence', 'licence_address', 'licence_name', 'duplicates'], array_keys($change->checks()));
        $this->assertTrue($change->checks()['licence']->passed());
        $this->assertTrue($change->checks()['licence_name']->passed());

        $id = $this->shop()->id;
        $shop = $this->approveChange($change);
        $this->assertSame([], $ai->calls, 'No AI is asked about a change');
        $this->assertSame($id, $shop->id);
        $this->assertSame(array_values(self::NEW_NAME), [$shop->name, $shop->legal_name, $shop->licence_number]);
        $this->assertSame($before['address'], $shop->address);
        $this->assertNotNull($shop->confirmation_needed_at);
        $this->assertTrue($shop->isTakingSales(), 'It keeps selling');
        $this->assertSame(1, MerchantStatusChange::where('merchant_id', $id)->where('reason', 'Its name changed.')->count());

        // A sale now is earned and owed; nothing goes out until the person's check, then once.
        $sent = count($this->stripe->transfers);
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $this->shopper(), 700);
        $sale = app(RedemptionService::class)->redeem($this->shopper(), $shop, 700);
        app(MerchantPayouts::class)->send($shop->fresh());
        $this->assertCount($sent, $this->stripe->transfers);
        $this->assertSame(700, $shop->fresh()->owedViaStripeCents());
        $this->confirmShop($shop->fresh());
        app(MerchantPayouts::class)->send($shop->fresh());
        $this->assertCount($sent + 1, $this->stripe->transfers);
        $this->assertSame(0, $shop->fresh()->owedViaStripeCents());
    }

    public function test_a_new_address_must_be_inside_the_district(): void
    {
        $old = $this->shop()->only(['address', 'latitude', 'longitude']);
        $this->assertRefused(ShopChanges::OUTSIDE, fn () => $this->askForChange(Change::ADDRESS, ['address' => '50 Massachusetts Ave NE']));
        $this->assertSame(0, Change::count());

        $change = $this->askForChange(Change::ADDRESS);
        $this->assertTrue($change->checks()['address']->passed());
        $this->assertSame($old, $this->shop()->only(array_keys($old)));

        $shop = $this->approveChange($change);
        $this->assertSame('1700 K St NW', $shop->address);
        $this->assertEqualsWithDelta(38.90217607, $shop->latitude, 0.000001);
        $this->assertNotNull($shop->confirmation_needed_at);
        $this->assertSame(1, MerchantStatusChange::where('merchant_id', $shop->id)->where('reason', 'Its address changed.')->count());
    }

    public function test_an_address_nobody_could_find_cannot_be_approved_until_a_new_check_finds_it(): void
    {
        $this->fakeDcAddresses(down: true);
        $user = $this->signIn(Role::Merchant);
        $change = app(ShopChanges::class)->request($this->shop(), $user, Change::ADDRESS, self::NEW_ADDRESS);
        $this->assertSame(['not_checked', 'dc_down'], [$change->checks()['address']->result, $change->checks()['address']->reason]);
        $this->assertRefused(ShopChanges::NOT_INSIDE, fn () => $this->approveChange($change));
        $this->get(route('bid-admin.shops.show', $change->merchant_id))->assertOk()->assertSee(ShopChanges::NOT_INSIDE);

        $this->fakeDcAddresses();
        $this->post(route('bid-admin.shop-changes.recheck', $change))->assertSessionHas('status');
        $this->assertTrue($change->fresh()->checks()['address']->passed());
        $this->assertSame('1700 K St NW', $this->approveChange($change)->address);
    }

    public function test_the_page_asks_shows_and_withdraws_and_only_one_request_is_open(): void
    {
        $this->signIn(Role::Merchant);
        $this->get(route('merchant.details'))->assertOk()->assertSee('Our name changed')->assertSee('We moved');
        $this->post(route('merchant.details.store'), ['kind' => 'name'] + self::NEW_NAME)->assertSessionHas('status', 'Sent. Nothing changes until a person approves it.');
        $change = Change::sole();
        $this->get(route('merchant.details'))->assertSee('data-open-change', false)->assertDontSee('We moved')->assertSee('Withdraw this request');

        $this->post(route('merchant.details.store'), ['kind' => 'address'] + self::NEW_ADDRESS)->assertSessionHas('error', ShopChanges::ONE_AT_A_TIME);
        $this->assertSame(1, Change::count());

        $this->post(route('merchant.details.withdraw', $change))->assertSessionHas('status');
        $this->assertSame(Change::WITHDRAWN, $change->fresh()->status);
        $this->post(route('merchant.details.withdraw', $change))->assertSessionHas('error', ShopChanges::ALREADY_DECIDED);
        $this->assertRefused(ShopChanges::ALREADY_DECIDED, fn () => $this->approveChange($change));

        // Two at the same moment: the database keeps one.
        $this->askForChange();
        $this->expectException(UniqueConstraintViolationException::class);
        Change::create(Change::latest('id')->first()->only(['merchant_id', 'kind', 'old_details', 'new_details', 'status', 'requested_by_user_id']));
    }

    public function test_the_reviewer_explains_open_lines_and_a_form_sent_twice_decides_once(): void
    {
        $this->dcLicences['400399990001'][0]['LICENSESTATUS'] = 'Expired';
        $change = $this->askForChange();
        $admin = $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.shops'))->assertSee('data-change-waiting', false);
        $this->get(route('bid-admin.shops.show', $change->merchant_id))->assertSee('data-change-request', false)->assertSee('Kettle and Crumb LLC')->assertSee('not active');

        $form = ['reason' => self::WHY, 'seen' => ShopChanges::key($change)];
        $this->post(route('bid-admin.shop-changes.approve', $change), $form)->assertSessionHasErrorsIn('change', ['explanations.licence']);
        $this->post(route('bid-admin.shop-changes.approve', $change), ['seen' => str_repeat('0', 64),
            'explanations' => array_map(fn () => 'Example: looked at by hand.', $change->checks())] + $form)->assertSessionHas('error', ShopChanges::SEEN_CHANGED);
        $this->assertTrue($change->fresh()->isOpen());

        $form['explanations'] = array_map(fn () => 'Example: looked at by hand.', $change->checks());
        $this->post(route('bid-admin.shop-changes.approve', $change), $form)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post(route('bid-admin.shop-changes.approve', $change), $form)->assertSessionHas('status');
        $this->assertSame(1, MerchantStatusChange::where('merchant_id', $change->merchant_id)->where('reason', 'Its name changed.')->count());
        $this->assertSame('Example: looked at by hand.', $change->fresh()->new_details['explanations']['licence']);
        $this->assertSame($admin->id, $change->fresh()->decided_by_user_id);
        $this->post(route('bid-admin.shop-changes.decline', $change), ['reason' => self::WHY])->assertSessionHas('error', ShopChanges::ALREADY_DECIDED);
    }

    public function test_declined_the_shop_keeps_its_details_and_reads_why(): void
    {
        $name = $this->shop()->name;
        $change = $this->askForChange();
        $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.shop-changes.decline', $change), ['reason' => 'Example: the sign still says the old name.'])->assertSessionHas('status');
        $shop = Merchant::findOrFail($change->merchant_id);
        $this->assertSame($name, $shop->name);
        $this->assertNull($shop->confirmation_needed_at);
        $this->signIn(Role::Merchant);
        $this->get(route('merchant.details'))->assertSee('Example: the sign still says the old name.');
    }

    public function test_closing_a_shop_withdraws_its_request_and_a_closed_shop_cannot_ask(): void
    {
        $change = $this->askForChange();
        app(ShopStatus::class)->close($this->shop(), $this->staff(Role::PlatformAdmin), 'Example: a new owner applied.');
        $this->assertSame(Change::WITHDRAWN, $change->fresh()->status);
        $this->assertRefused(ShopChanges::NOT_NOW, fn () => $this->askForChange());
    }

    public function test_another_district_a_judge_and_the_shared_demo_login_cannot_decide_or_ask(): void
    {
        $this->buildTwoTenants();
        $change = Change::findOrFail($this->tenantIds('A')['merchantChangeRequest']);
        $change->update(['new_details' => ['legal_name' => 'Kettle and Crumb LLC'] + $change->new_details]);
        $this->actingAs($this->tenantUser('B', Role::BidAdmin));
        $this->get(route('bid-admin.shops.show', $change->merchant_id))->assertNotFound();
        foreach (['approve' => ['seen' => ShopChanges::key($change), 'reason' => self::WHY], 'decline' => ['reason' => self::WHY], 'recheck' => []] as $step => $form) {
            $this->post(route('bid-admin.shop-changes.'.$step, $change), $form)->assertNotFound();
        }
        $this->actingAs($this->tenantUser('B', Role::Merchant))->post(route('merchant.details.withdraw', $change))->assertNotFound();

        $this->signIn(Role::Judge);
        $this->get(route('bid-admin.shops.show', $change->merchant_id))->assertOk()->assertDontSee('Kettle and Crumb')->assertDontSee('data-change-request', false);
        $this->get(route('merchant.details'))->assertOk()->assertDontSee('Kettle and Crumb');
        $this->assertTrue($change->fresh()->isOpen());

        $demo = User::findOrFail($this->shop()->user_id);
        $demo->forceFill(['email' => config('demo.accounts.merchant.email')])->save();
        $this->assertSame(ShopChanges::SHARED_LOGIN, ShopChanges::refusalFor($demo, $this->shop()));
    }

    public function test_the_forms_check_the_answers_and_the_same_details_are_no_change(): void
    {
        $this->signIn(Role::Merchant);
        $this->post(route('merchant.details.store'), ['kind' => 'name', 'licence_number' => '123-45-6789'] + self::NEW_NAME)->assertSessionHasErrorsIn('name', ['licence_number']);
        $this->post(route('merchant.details.store'), ['kind' => 'address', 'address' => ''] + self::NEW_ADDRESS)->assertSessionHasErrorsIn('address', ['address']);
        $this->post(route('merchant.details.store'), ['kind' => 'owner'])->assertSessionHasErrors('kind');
        $this->approveChange($this->askForChange());
        $this->assertRefused(ShopChanges::NOTHING_NEW, fn () => $this->askForChange());
    }

    /** The shop's own row may say something its application doesn't, so both are looked at. */
    public function test_a_new_application_with_a_changed_shops_details_is_a_duplicate(): void
    {
        $this->approveChange($this->askForChange());
        [$application] = $this->apply(['business_name' => 'Another Example', 'address' => '1100 Connecticut Ave NW']);
        $found = array_filter(Duplicates::of($application), fn ($f) => $f['merchant'] !== null);
        $this->assertSame([$this->shopId], array_column(array_map(fn ($f) => ['id' => $f['merchant']->id], $found), 'id'));
    }
}
