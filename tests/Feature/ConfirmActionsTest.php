<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\PayCodes;
use App\Services\ReviewerLinks;
use App\Support\Confirmation;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Actions that can't be undone ask first (App\Support\Confirmations), and the
 * server enforces it: without confirmed=<key> the request gets a page that
 * asks, and nothing changes. With JavaScript the same words come in a dialog
 * (<x-confirm>), whose markup AccessibilityAudit checks on every page.
 *
 * Elsewhere: corrections (CorrectionQueueTest), applications
 * (ApplicationQueueTest), two-step sign-in (TwoStepSignInTest), adjudication
 * (AdjudicationAdminTest), the sandbox (SandboxConfirmTest).
 */
class ConfirmActionsTest extends TestCase
{
    use DuringJudging, RefreshDatabase, UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(91, 'hold', 'Round number.'));
    }

    private function assertAsks(TestResponse $response, string $key, string $sentence): TestResponse
    {
        return $response->assertOk()
            ->assertSee('data-confirm-page', false)
            ->assertSee($sentence)
            ->assertSee('name="confirmed" value="'.$key.'"', false)
            ->assertSee('rel="noreferrer"', false)
            ->assertSee(Confirmation::KEEP_LABEL);
    }

    private function heldRedemption(): Redemption
    {
        $deli = Merchant::where('name', 'Press Room Deli')->firstOrFail();
        $this->signIn(Role::Employee);
        $this->post('/employee/redeem', ['merchant_id' => $deli->id, 'amount' => '20']);

        return tap(Redemption::latest('id')->firstOrFail(), fn ($r) => $this->assertTrue($r->isUnderReview()));
    }

    public function test_cancel_purchase_asks_first_and_another_employers_purchase_is_never_shown(): void
    {
        $this->fakeStripe();
        $this->signIn(Role::EmployerAdmin);
        $this->post('/employer/purchases', ['purchase_amount' => '250']);
        $purchase = CreditPurchase::latest('id')->firstOrFail();

        $page = $this->get('/employer?pay='.$purchase->reference)->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm="'.Confirmations::cancelPurchase($purchase)->dialogId().'-buy"', $page);
        $this->assertSame([], AccessibilityAudit::problems($page));

        foreach ([[], ['confirmed' => '1'], ['confirmed' => Confirmations::RESET_DEMO]] as $data) {
            $this->assertAsks($this->post("/employer/purchases/{$purchase->id}/cancel", $data), Confirmations::CANCEL_PURCHASE,
                "Cancel purchase {$purchase->reference} for \$250.00?");
            $this->assertTrue($purchase->fresh()->isPending(), 'Nothing changed');
        }

        $this->post("/employer/purchases/{$purchase->id}/cancel", ['confirmed' => Confirmations::CANCEL_PURCHASE])->assertRedirect();
        $this->assertTrue($purchase->fresh()->isCancelled());

        $other = Employer::create(['bid_id' => Employer::firstOrFail()->bid_id, 'name' => 'Other Co', 'monthly_allowance_cents' => 1000, 'staff_count' => 5]);
        $theirs = app(CreditLedger::class)->requestPurchase($other, 10000, 'OC-1');
        $this->post("/employer/purchases/{$theirs->id}/cancel")->assertNotFound()->assertDontSee('OC-1')->assertDontSee('$100.00');
    }

    public function test_deny_asks_first_and_sends_the_reason_again_but_never_a_password_or_secret(): void
    {
        $held = $this->heldRedemption();
        $this->signIn(Role::BidAdmin);
        $page = $this->get('/bid-admin')->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm="'.Confirmations::denyHeldPayment($held)->dialogId().'"', $page);
        $this->assertSame([], AccessibilityAudit::problems($page));

        $secrets = [
            'password' => 'fake-marker-pw-1', 'password_confirmation' => 'fake-marker-pw-2', 'current_password' => 'fake-marker-pw-3',
            'code' => 'fake-marker-code-4', 'recovery_code' => 'fake-marker-code-5', 'token' => 'fake-marker-token-6',
            'api_secret' => 'fake-marker-secret-7', 'nested' => ['reset_token' => 'fake-marker-token-8', 'NewPassword' => 'fake-marker-pw-9'],
        ];
        $response = $this->assertAsks(
            $this->from('/bid-admin')->post(route('bid-admin.deny', $held), ['reason' => 'Looks like collusion.', 'denial' => 'suspected_abuse', 'items' => ['3' => '2']] + $secrets),
            Confirmations::DENY_HELD_PAYMENT, 'Deny $20.00 at Press Room Deli?');

        $html = $response->getContent();
        $this->assertStringNotContainsString('fake-marker', $html, 'No password, code, token or secret is written into the page');
        $xpath = new DOMXPath(tap(new DOMDocument, fn ($d) => @$d->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));
        $form = $xpath->query('//form[@rel="noreferrer"]')->item(0);
        $this->assertSame(route('bid-admin.deny', $held), $form->getAttribute('action'));
        $hidden = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        unset($hidden['_token']);
        $this->assertSame(['reason' => 'Looks like collusion.', 'denial' => 'suspected_abuse', 'items[3]' => '2'], $hidden);
        $this->assertSame(url('/bid-admin'), $xpath->query('//a[normalize-space()="Keep it"]')->item(0)->getAttribute('href'));
        $this->assertSame([], AccessibilityAudit::problems($html));

        $this->assertTrue($held->fresh()->isUnderReview());
        $this->assertSame(0, RedemptionDecision::count());

        $this->post(route('bid-admin.deny', $held), ['reason' => 'Looks like collusion.', 'denial' => 'suspected_abuse', 'confirmed' => Confirmations::DENY_HELD_PAYMENT])
            ->assertSessionHas('status');
        $this->assertTrue($held->fresh()->isRejected());
    }

    public function test_a_missing_reason_is_a_field_error_not_the_confirmation_page(): void
    {
        $held = $this->heldRedemption();
        $this->signIn(Role::BidAdmin);

        $this->post(route('bid-admin.deny', $held), ['denial' => 'no_purchase'])->assertRedirect()
            ->assertSessionHasErrors('reason', null, "review{$held->id}");
    }

    public function test_cancelling_a_held_payment_at_the_counter_asks_first(): void
    {
        $grind = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        $jordan = $this->signIn(Role::Employee)->employee;
        $codes = app(PayCodes::class);
        $held = $codes->confirm($codes->issue($jordan, $grind, 4000), $grind);
        $this->assertTrue($held->isUnderReview());

        $this->signIn(Role::Merchant);
        $page = $this->get('/merchant')->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm="'.Confirmations::cancelHeldPayment($held)->dialogId().'"', $page);
        $this->assertSame([], AccessibilityAudit::problems($page));

        $this->assertAsks($this->post(route('merchant.redemption.cancel', $held)), Confirmations::CANCEL_HELD_PAYMENT,
            'Cancel the $40.00 payment from J.R.?');
        $this->assertTrue($held->fresh()->isUnderReview());

        $this->post(route('merchant.redemption.cancel', $held), ['confirmed' => Confirmations::CANCEL_HELD_PAYMENT])->assertSessionHas('status');
        $this->assertTrue($held->fresh()->isCancelled());
    }

    public function test_reset_demo_asks_first(): void
    {
        $made = $this->heldRedemption();
        $this->signIn(Role::BidAdmin);
        $this->assertStringContainsString('data-confirm="'.Confirmations::resetDemo()->dialogId().'"', $this->get('/bid-admin')->getContent());

        $this->assertAsks($this->post('/bid-admin/reset'), Confirmations::RESET_DEMO, 'Reset the demo?');
        $this->assertModelExists($made);

        $this->post('/bid-admin/reset', ['confirmed' => Confirmations::RESET_DEMO])->assertRedirect();
        $this->assertModelMissing($made);
    }

    public function test_new_link_and_revoke_ask_first(): void
    {
        [$judge] = app(ReviewerLinks::class)->invite('Casey Morgan', 'casey.judge@example.test', ReviewerType::ContestJudge);
        $hash = $judge->invite_token_hash;
        $this->signIn(Role::PlatformAdmin);

        $page = $this->get('/admin/reviewers')->assertOk()->getContent();
        foreach ([Confirmations::newReviewerLink($judge), Confirmations::revokeReviewer($judge)] as $confirmation) {
            $this->assertStringContainsString('data-confirm="'.$confirmation->dialogId().'"', $page);
        }
        $this->assertStringNotContainsString('onsubmit', $page);
        $this->assertSame([], AccessibilityAudit::problems($page));

        $this->assertAsks($this->post("/admin/reviewers/{$judge->id}/link"), Confirmations::NEW_REVIEWER_LINK,
            "Make a new link for {$judge->adminLabel()}?");
        $this->assertAsks($this->post("/admin/reviewers/{$judge->id}/revoke", ['confirmed' => Confirmations::NEW_REVIEWER_LINK]),
            Confirmations::REVOKE_REVIEWER, "Revoke {$judge->adminLabel()}?");
        $this->assertSame($hash, $judge->fresh()->invite_token_hash);
        $this->assertNull($judge->fresh()->revoked_at);

        $this->post("/admin/reviewers/{$judge->id}/link", ['confirmed' => Confirmations::NEW_REVIEWER_LINK])->assertSessionHas('new_reviewer_link');
        $this->assertNotSame($hash, $judge->fresh()->invite_token_hash);
        $this->post("/admin/reviewers/{$judge->id}/revoke", ['confirmed' => Confirmations::REVOKE_REVIEWER])->assertSessionHas('status');
        $this->assertNotNull($judge->fresh()->revoked_at);
    }

    public function test_judges_are_refused_before_any_confirmation_page(): void
    {
        $held = $this->heldRedemption();
        $judge = $this->signIn(Role::Judge);
        $this->actingAs($judge)->post(route('bid-admin.deny', $held), ['reason' => 'Looks wrong.', 'denial' => 'no_purchase'])
            ->assertForbidden()->assertDontSee('data-confirm-page', false);
    }
}
