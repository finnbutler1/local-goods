<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantPayout;
use App\Models\MerchantStatusChange;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\ShopConfirmations;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The whole way in the demo (ADR 0058), page by page: a shop applies, the BID
 * checks and approves, the shop sets up its sign-in and Stripe, a person at
 * Local Goods confirms it, an employee buys something, and the shop is paid
 * once. The sandbox's way is in SandboxMerchantApplicationTest.
 */
class ApplicationToFirstSaleTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesCorrections, SetsPaymentLimits, SubmitsRealForms, UsesFakeStripe;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    public function test_from_the_application_form_to_a_paid_first_sale(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->fakeStripe();
        $this->fakeDcAddresses();
        $this->eligibilityReply();

        // 1. The shop applies and gets its private link.
        $form = $this->formOn(route('apply'), route('apply.store'));
        $this->travel(10)->seconds();
        $sent = $this->post(route('apply.store'), $this->applicationData() + ['prototype' => '1'] + $form)->assertOk();
        preg_match('~/apply/status#(\d+\.\w+)~', html_entity_decode((string) $sent->getContent()), $link);
        $this->assertNotEmpty($link, 'The private link is on the page');
        $application = MerchantApplication::latest('id')->firstOrFail();

        // 2. The BID checks it and approves with the checklist.
        $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.applications.check', $application))->assertSessionHas('status');
        $this->post(route('bid-admin.applications.approve', $application), ['reason' => 'Independent, inside the district.', ...$this->checklistFields($application)])->assertSessionHas('status');
        $this->assertSame(MerchantApplication::BID_APPROVED, $application->fresh()->status);
        auth()->logout();

        // 3. The shop makes its sign-in from the private link, and finishes Stripe's setup.
        $this->post(route('apply.status.open'), ['link' => $link[1]])->assertSessionHasNoErrors();
        $this->post(route('apply.status.sign-in'), ['password' => $password = 'example-'.Str::random(20), 'password_confirmation' => $password])->assertSessionHasNoErrors();
        $owner = User::findOrFail($application->fresh()->user_id);
        $shop = Merchant::where('user_id', $owner->id)->sole();
        $this->actingAs($owner)->post(route('merchant.stripe.onboard'))->assertRedirect();
        $this->postWebhook($this->stripeEvent('account.updated', $this->stripe->completeOnboarding($shop->fresh()->stripe_account_id)))->assertOk();
        $this->assertNull($shop->fresh()->live_at, 'Stripe alone never makes a shop live');

        // 4. A person at Local Goods confirms it.
        $this->signIn(Role::PlatformAdmin);
        $this->get(route('admin.shop-checks'))->assertSee('Kettle &amp; Crumb', false);
        $this->post(route('admin.shop-checks.confirm', $shop), ['reason' => 'The legal name in Stripe is the same.', 'compared' => '1',
            'shown' => ShopConfirmations::shown($shop->fresh()), 'confirmed' => Confirmations::CONFIRM_SHOP])->assertSessionHas('status');
        $this->assertTrue($shop->fresh()->isTakingSales());
        $this->assertSame([MerchantStatusChange::WAITING, MerchantStatusChange::CONFIRMED], MerchantStatusChange::where('merchant_id', $shop->id)->orderBy('id')->pluck('action')->all());

        // 5. The first sale: the employee pays, the shop earns it and is paid once.
        $this->stripePurchase(50000);
        $employee = $this->signIn(Role::Employee)->employee()->firstOrFail();
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $employee, 2000);
        $before = $employee->fresh()->balanceCents();
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->get(route('wallet'))->assertOk()->assertSee('Kettle &amp; Crumb', false);
        $form = $this->formOn(route('shops.show', ['merchant' => $shop->id, 'pay' => 'to-go']), route('employee.redeem'));
        $this->post(route('employee.redeem'), ['amount' => '12.50'] + $form)->assertSessionHas('status');

        $this->assertSame($before - 1250, $employee->fresh()->balanceCents());
        $this->assertSame(1250, (int) CreditLedgerEntry::where('merchant_id', $shop->id)->where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->sum('amount_cents'));
        $this->assertSame([1250], MerchantPayout::where('merchant_id', $shop->id)->where('status', MerchantPayout::STATUS_SENT)->pluck('amount_cents')->all());
        $this->assertSame([1250], collect($this->stripe->transfers)->where('destination', $shop->fresh()->stripe_account_id)->pluck('amount')->values()->all());
        $this->assertSame(0, $shop->fresh()->owedViaStripeCents());
        $this->actingAs($owner)->get(route('merchant.dashboard'))->assertOk()->assertSee('$12.50');
    }
}
