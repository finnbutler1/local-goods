<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ContactReplyEmail;
use App\Mail\EmployerApplicationDeclinedEmail;
use App\Mail\InviteEmail;
use App\Mail\MerchantApplicationDecisionEmail;
use App\Models\ChangelogEntry;
use App\Models\ContactMessage;
use App\Models\ContactReply;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\Feedback;
use App\Models\Invitation;
use App\Models\MerchantApplication;
use App\Models\MerchantProduct;
use App\Models\MerchantReviewDecision;
use App\Models\OperatingSweep;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Services\Ai\ClaudeClient;
use App\Services\Corrections\CorrectionDecisions;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\FillsRealForms;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Everything but orders, gifts and purchases, sent twice (ADR 0052):
 * applications, messages, invites, refund requests, decisions and sweeps.
 * Done once, one email, and the second answer is the first one's.
 */
class DoubleSubmitRecordsTest extends TestCase
{
    use FakesDcAddresses, FillsRealForms, MakesApplications, MakesCorrections, MakesEmployerApplications;
    use RefreshDatabase, SeedsOnAFixedDate, SendsEmail, SubmitsRealForms, UsesFakeStripe;

    private const AGAIN = ' You had already sent this, so nothing more was done.';

    private FakeClaudeClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, $this->ai = FakeClaudeClient::verdict(5, 'clear'));
    }

    /** Sends the real form twice. @return array{TestResponse, TestResponse, string, string} both answers and their messages */
    private function twice(string $route): array
    {
        [$to, $form] = $this->realForm($route);
        $first = $this->post($to, $form)->assertSessionHasNoErrors();
        $said = $this->messageAfter($first);
        $second = $this->post($to, $form)->assertSessionHasNoErrors();

        return [$first, $second, $said, $this->messageAfter($second)];
    }

    // ---- One record each

    public static function records(): array
    {
        return [
            'contact message' => ['contact.store', ContactMessage::class],
            'feedback' => ['feedback.store', Feedback::class],
            'roster row' => ['employer.roster.store', Employee::class],
            'menu item' => ['merchant.menu.store', MerchantProduct::class],
            'changelog entry' => ['admin.changelog.store', ChangelogEntry::class],
            'candidate decision' => ['bid-admin.merchants.decide', MerchantReviewDecision::class],
            'refund asked by an employee' => ['employee.correction.store', Correction::class],
            'refund asked by a merchant' => ['merchant.correction.redemption', Correction::class],
            'refund asked by an employer' => ['employer.correction.store', Correction::class],
            'payout question' => ['merchant.correction.payout', Correction::class],
        ];
    }

    #[DataProvider('records')]
    public function test_a_record_sent_twice_is_saved_once_and_says_the_same(string $route, string $model): void
    {
        $this->realForm($route);   // whatever it is about exists before we count
        $before = $model::count();

        [, , $first, $second] = $this->twice($route);

        $this->assertSame(1, $model::count() - $before);
        $this->assertStringStartsWith('status: ', $first);
        $this->assertSame($first.self::AGAIN, $second);
    }

    public function test_a_refund_request_sent_again_after_the_decision_opens_no_new_one(): void
    {
        [$to, $form] = $this->realForm('employee.correction.store');
        $this->post($to, $form)->assertSessionHas('status');
        $correction = Correction::latest('id')->firstOrFail();
        app(CorrectionDecisions::class)->reject($correction, $this->admin(), self::WHY);
        $count = Correction::count();

        $this->post($to, $form);

        $this->assertSame($count, Correction::count());
        $this->assertStringContainsString('Not approved', session('notice'));
    }

    // ---- Applications

    public static function applications(): array
    {
        return ['a shop' => ['apply.store', MerchantApplication::class], 'an employer' => ['employers.apply.store', EmployerApplication::class]];
    }

    #[DataProvider('applications')]
    public function test_an_application_sent_twice_is_one_application_with_the_same_private_link(string $route, string $model): void
    {
        $before = $model::count();
        [$first, $second] = $this->twice($route);

        $this->assertSame(1, $model::count() - $before);
        $link = fn (TestResponse $r) => preg_match('/value="([^"]+#\d+\.[A-Za-z0-9]{40})"/', $r->assertOk()->getContent(), $m) ? $m[1] : 'no link';
        $this->assertSame($link($first), $link($second));
        $this->post(route(str_replace('.store', '.status.open', $route)), ['link' => $link($second)])->assertSessionHasNoErrors()->assertRedirect();
        $second->assertSee('You already sent this application');
    }

    #[DataProvider('applications')]
    public function test_declining_an_application_twice_shows_the_decision_and_sends_one_email(string $route, string $model): void
    {
        $this->emailOn();
        [$to, $form] = $this->realForm($route);
        $this->post($to, ['contact_email' => 'owner@inbox.test'] + $form)->assertOk();
        $application = $model::latest('id')->firstOrFail();
        $shop = $route === 'apply.store';
        $this->signIn(Role::PlatformAdmin);
        $decline = fn () => $this->messageAfter($this->post(route($shop ? 'bid-admin.applications.decline' : 'bid-admin.employer-applications.decline', $application),
            ['reason' => self::WHY, ...($shop ? $this->checklistFields($application) : []), 'confirmed' => $shop ? Confirmations::DECLINE_APPLICATION : Confirmations::DECLINE_EMPLOYER_APPLICATION]));

        [$first, $second] = [$decline(), $decline()];

        $this->assertStringStartsWith('status: ', $first);
        $this->assertStringEndsWith(self::AGAIN, $second);
        $this->assertStringStartsWith(substr($second, 0, -strlen(self::AGAIN)), $first);
        Mail::assertSent($shop ? MerchantApplicationDecisionEmail::class : EmployerApplicationDeclinedEmail::class, 1);
        // A shop also got the link that confirms its address, when it applied (ADR 0058).
        Mail::assertSentCount($shop ? 2 : 1);
    }

    public function test_approving_an_employer_twice_makes_one_employer_one_invite_and_one_email(): void
    {
        $this->emailOn();
        [$to, $form] = $this->realForm('employers.apply.store');
        $this->post($to, ['contact_email' => 'owner@inbox.test'] + $form)->assertOk();
        $application = EmployerApplication::latest('id')->firstOrFail();
        $this->signIn(Role::PlatformAdmin);
        $approve = fn () => $this->post(route('bid-admin.employer-applications.approve', $application), ['reason' => self::WHY, 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION]);
        $employers = Employer::count();

        $approve()->assertSessionHas('new_invitation_link');
        $this->assertStringContainsString('Invite already made; press New link if you didn\'t get the link.', $this->messageAfter($approve()));

        $this->assertSame([1, 1], [Employer::count() - $employers, Invitation::count()]);
        Mail::assertSentCount(1);
    }

    // ---- Invites and replies: one email

    public static function invites(): array
    {
        return ['employer' => ['employer.invitations.store'], 'BID' => ['bid-admin.invitations.store'], 'platform admin' => ['admin.invitations.store']];
    }

    #[DataProvider('invites')]
    public function test_an_invite_sent_twice_is_one_invite_and_one_email(string $route): void
    {
        $this->emailOn();
        [$first, , , $said] = $this->twice($route);

        $this->assertSame(1, Invitation::where('email', self::INVITED)->count());
        $this->assertSame('notice: Invite already made; press New link if you didn\'t get the link.', $said);
        Mail::assertSent(InviteEmail::class, 1);
        Mail::assertSentCount(1);
    }

    #[DataProvider('invites')]
    public function test_new_link_pressed_twice_makes_one_new_link_and_one_email(string $route): void
    {
        $this->emailOn();
        [, , , $said] = $this->twice(str_replace('.store', '.renew', $route));

        $this->assertSame([2, 1], [Invitation::where('email', 'pending@inbox.test')->count(), Invitation::where('email', 'pending@inbox.test')->open()->count()]);
        $this->assertSame('notice: New link already made; press New link again if you didn\'t get it.', $said);
        Mail::assertSentCount(1);
    }

    public function test_a_contact_reply_sent_twice_is_one_email_and_one_saved_reply(): void
    {
        [, , $first, $second] = $this->twice('admin.contact.reply');

        $this->assertSame(1, ContactReply::count());
        $this->assertSame($first.self::AGAIN, $second);
        Mail::assertSent(ContactReplyEmail::class, 1);
        Mail::assertSentCount(1);
    }

    public function test_a_collusion_example_pressed_twice_is_one_example_and_one_fraud_check(): void
    {
        $orders = Redemption::count();
        [$first, $second] = $this->twice('bid-admin.collusion-example');

        $this->assertSame([1, 1], [Redemption::count() - $orders, count($this->ai->calls)]);
        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
    }

    // ---- Sweeps

    public function test_a_stripe_sweep_sent_twice_is_one_transfer_and_shows_the_first(): void
    {
        $this->fakeStripe();
        [, , $first, $second] = $this->twice('admin.operating.sweep');

        $this->assertStringStartsWith('status: Swept $1.00 to Local Goods Operating: Stripe test-mode transfer tr_', $first);
        $this->assertSame($first.self::AGAIN, $second);
        $this->assertSame([1, 1], [OperatingSweep::count(), count($this->stripe->callsOf('transfer'))]);
        $this->assertSame(1, CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_OPERATING_SWEEP)->count());
    }

    // ---- Refund decisions

    private function correctionTo(string $step, Correction $correction, array $with = []): array
    {
        $this->actingAs($this->admin());
        $calls = count($this->stripe->calls);
        $response = $this->post(route("bid-admin.corrections.{$step}", $correction), $with + ['reason' => self::WHY, 'confirmed' => $step.'-correction'])->assertSessionHasNoErrors();

        return [$this->messageAfter($response), count($this->stripe->calls) - $calls];
    }

    public function test_approving_a_stripe_refund_twice_shows_the_first_decision_and_asks_stripe_nothing_more(): void
    {
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(50000);
        $correction = $this->refundRequest($this->cleared(650));

        [$first] = $this->correctionTo('approve', $correction, ['amount' => '4.00']);
        [$second, $calls] = $this->correctionTo('approve', $correction, ['amount' => '4.00']);

        $this->assertStringStartsWith('notice: ', $first);
        $this->assertSame([$first.self::AGAIN, 0], [$second, $calls]);
        $this->assertCount(1, $this->stripe->callsOf('reversal'));

        // Another amount or reason is not a repeat: refused, nothing changes.
        $was = $correction->fresh()->getAttributes();
        foreach ([['amount' => '5.00'], ['amount' => '4.00', 'reason' => 'Another example reason.']] as $other) {
            [$refused, $calls] = $this->correctionTo('approve', $correction, $other);
            $this->assertSame(['error: Nothing changed: This request was already decided.', 0], [$refused, $calls]);
        }
        $this->assertSame($was, $correction->fresh()->getAttributes());
    }

    public function test_approving_an_employer_card_refund_twice_refunds_the_card_once(): void
    {
        $this->fakeStripe();
        $purchase = $this->stripePurchase(50000);
        $correction = Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => Correction::openKeyFor(Correction::TYPE_EMPLOYER_REFUND, $purchase->employer_id), 'requested_by_role' => 'employer_admin', 'reason_category' => 'other', 'employer_id' => $purchase->employer_id]);

        [$first] = $this->correctionTo('approve', $correction, ['amount' => '100']);
        [$second, $calls] = $this->correctionTo('approve', $correction, ['amount' => '100.00']);

        $this->assertSame([$first.self::AGAIN, 0], [$second, $calls]);
        $this->assertCount(1, $this->stripe->callsOf('refund'));
    }

    public function test_rejecting_a_refund_twice_shows_the_first_decision_but_another_admin_is_told_it_was_decided(): void
    {
        $this->fakeStripe();
        $correction = $this->refundRequest($this->cleared(650));
        $confirmed = ['confirmed' => Confirmations::REJECT_CORRECTION];

        [$first] = $this->correctionTo('reject', $correction, $confirmed);
        [$second] = $this->correctionTo('reject', $correction, $confirmed);
        $this->assertSame($first.self::AGAIN, $second);
        $this->assertSame('error: Nothing changed: This request was already decided.', $this->correctionTo('approve', $correction, ['amount' => '4.00'])[0], 'Not the same decision');
        $correction->forceFill(['decided_by_user_id' => $this->signIn(Role::BidAdmin)->id])->save();
        $this->assertSame('error: Nothing changed: This request was already decided.', $this->correctionTo('reject', $correction, $confirmed)[0], 'Not the same person');
    }

    // ---- Held payments

    public static function heldDecisions(): array
    {
        return ['approve' => ['bid-admin.approve', []], 'deny' => ['bid-admin.deny', ['denial' => 'suspected_abuse', 'confirmed' => Confirmations::DENY_HELD_PAYMENT]]];
    }

    #[DataProvider('heldDecisions')]
    public function test_deciding_a_held_payment_twice_shows_the_first_decision_and_pays_at_most_once(string $route, array $with): void
    {
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(50000);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(85, 'hold', 'Example.'));
        [$to, $form] = $this->realForm('employee.redeem');
        $this->post($to, $form)->assertSessionHas('notice');
        $held = Redemption::latest('id')->firstOrFail();
        $this->signIn(Role::BidAdmin);
        $decide = fn (string $why) => $this->messageAfter($this->post(route($route, $held), ['reason' => $why] + $with)->assertSessionHasNoErrors());

        [$first, $second] = [$decide(self::WHY), $decide(self::WHY)];

        $this->assertStringStartsWith('status: ', $first);
        $this->assertSame($first.self::AGAIN, $second);
        $this->assertStringStartsWith('error: Nothing changed', $decide('Another example reason.'));
        $this->assertSame([1, $route === 'bid-admin.approve' ? 1 : 0], [RedemptionDecision::where('redemption_id', $held->id)->count(), count($this->stripe->callsOf('transfer'))]);
    }
}
