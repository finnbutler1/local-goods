<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BidProgramFeePayment;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Merchant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\PaysBidProgramFee;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * No credits, fees or "paid" states without a payment Stripe has confirmed
 * (ADR 0050, item 7).
 *
 * In Stripe test mode a purchase becomes paid only from a signed
 * payment_intent.succeeded webhook that matches it. Here every way back
 * from Checkout is opened directly, with and without a made-up session id,
 * plus "Continue paying", the status poll and a forged webhook: the
 * purchase stays pending, the ledger gets no credits and no page says it
 * was paid. The same for the BID program fee and for merchant onboarding.
 * (A sandbox's own return, with a forged id, is in SandboxStripeCheckoutTest.)
 */
class SkipPaymentTest extends TestCase
{
    use DuringJudging, PaysBidProgramFee, RefreshDatabase, UsesFakeStripe;

    private const FAKE_SESSION = 'cs_test_fake_not_a_real_session_example';

    public function test_no_return_url_or_poll_makes_a_purchase_paid(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $this->signIn(Role::EmployerAdmin);
        $this->post('/employer/purchases', ['purchase_amount' => '250'])->assertRedirect();
        $purchase = CreditPurchase::latest('id')->firstOrFail();
        $this->postJson("/employer/purchases/{$purchase->id}/checkout")->assertOk();
        $ledger = CreditLedgerEntry::count();

        foreach ([
            "/employer?checkout=returned&purchase={$purchase->reference}",
            "/employer?checkout=returned&purchase={$purchase->reference}&session_id=".self::FAKE_SESSION,
            "/employer?checkout=success&paid=1&status=paid&purchase={$purchase->reference}",
            "/employer?pay={$purchase->reference}&session_id=".self::FAKE_SESSION,
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('in credits added', $html, $url);
            $this->assertStringNotContainsString('data-toast="status"', $html, $url);
        }
        // The sandbox return exists only inside a sandbox.
        $this->get("/employer/purchases/{$purchase->id}/sandbox-return?session_id=".self::FAKE_SESSION)->assertNotFound();
        // "Continue paying" opens a fresh Checkout; it never marks anything paid.
        $this->post("/employer/purchases/{$purchase->id}/pay", ['session_id' => self::FAKE_SESSION, 'status' => 'paid']);
        $this->getJson("/employer/purchases/{$purchase->id}/status")->assertOk()->assertJson(['status' => CreditPurchase::STATUS_PENDING]);

        // A webhook with no signature, or a wrong one, changes nothing.
        $event = $this->stripeEvent('payment_intent.succeeded', ['id' => 'pi_test_fake_example', 'object' => 'payment_intent',
            'amount' => $purchase->totalCents(), 'currency' => 'usd', 'status' => 'succeeded', 'metadata' => ['purchase_token' => $purchase->payment_token]]);
        $this->postWebhook($event, 'no-signature')->assertStatus(400);
        $this->postWebhook($event, $this->signedHeader(json_encode($event), 'whsec_fake_wrong_secret_example'))->assertStatus(400);

        $purchase->refresh();
        $this->assertSame(CreditPurchase::STATUS_PENDING, $purchase->status);
        $this->assertNull($purchase->paid_at);
        $this->assertSame($ledger, CreditLedgerEntry::count(), 'No credits reached the ledger.');
    }

    public function test_the_program_fee_return_url_records_no_payment(): void
    {
        $this->fakeStripe();
        $this->switchOnBidFee();
        $this->setUpDistrict(6000, '2026-10-01');
        $this->travelTo(Carbon::parse('2026-11-13 12:00', 'America/New_York'));
        $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.program-fee.pay'))->assertRedirect();
        $ledger = CreditLedgerEntry::count();

        $html = $this->get(route('bid-admin.program-fee', ['checkout' => 'returned', 'session_id' => self::FAKE_SESSION, 'status' => 'paid']))->assertOk()->getContent();

        $this->assertSame(0, BidProgramFeePayment::whereNotNull('paid_at')->count());
        $this->assertSame([BidProgramFeePayment::STATUS_PENDING], BidProgramFeePayment::pluck('status')->unique()->values()->all());
        $this->assertSame($ledger, CreditLedgerEntry::count());
        $this->assertStringNotContainsString('Paid on', $html);
    }

    public function test_the_onboarding_return_url_does_not_make_a_merchant_payable(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $user = $this->signIn(Role::Merchant);
        $merchant = Merchant::where('user_id', $user->id)->firstOrFail();
        $this->post('/merchant/stripe/onboard');

        $this->get('/merchant/stripe/return?account=acct_test_fake_example&complete=1');
        $this->get('/merchant/stripe/refresh');

        $this->assertFalse($merchant->fresh()->isStripeOnboarded(), 'Only Stripe saying so finishes onboarding.');
    }
}
