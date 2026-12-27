<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Middleware\BlockJudgeWrites;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\MerchantPayout;
use App\Models\MoneyCheck;
use App\Models\PayoutRepayment;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use App\Services\Payments\PayAgain;
use App\Services\Payments\RecordFromStripe;
use App\Services\Payments\StripeReconciliation;
use App\Support\Confirmations;
use App\Support\DemoLogins;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Stripe Changes (ADR 0051): who sees what, who can press what, and that each
 * button does exactly what it says once. Synthetic data, a fake Stripe.
 */
class StripeChangesPageTest extends TestCase
{
    use DuringJudging;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use UsesFakeStripe;

    private const REASON = 'Example reason (synthetic).';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits(); // not about the automatic limit (ADR 0053): these payments are over it
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    // What each button does

    public function test_collect_shows_the_exact_amount_and_takes_it_once(): void
    {
        $change = $this->shortBy7000();
        $this->buy(10000);
        $this->actingAs($this->admin());
        $page = $this->get(route('stripe-changes'))->assertOk()->assertSee('$70.00</span> missing', false)->assertSee('Collect $70.00')->assertDontSee('Cover $')
            ->assertSee('Not possible now: Local Goods has no fees earned through Stripe left to cover it with.');
        $form = $this->fields($page, 'collect', $change->id);

        // Without the confirm step: asked, nothing changed.
        $before = $this->moneyRows();
        $this->post(route('admin.stripe-changes.collect', $change), $form)->assertOk()->assertSee('Collect $70.00?')->assertSee('Nothing has changed yet.')->assertSee(self::REASON);
        $this->assertSame($before, $this->moneyRows());

        $form['confirmed'] = Confirmations::COLLECT_SHORTFALL;
        $this->post(route('admin.stripe-changes.collect', $change), $form)->assertRedirect(route('stripe-changes').'#change-'.$change->id)
            ->assertSessionHas('status', '$70.00 collected from the employer\'s unspent credits. Nothing is missing for it any more.');
        // The same form again, as a double click sends it: the same decision.
        $this->post(route('admin.stripe-changes.collect', $change), $form)->assertSessionHas('status');

        $this->assertSame(1, StripeShortfallSettlement::count());
        $this->assertSame([3000, 0], [$this->acme->balanceCents(), $this->openCents()]);
        $this->assertAudited(AuditAction::ShortfallSettled, $this->admin(), $change, ['method' => 'collect', 'amount_cents' => 7000]);
        $this->get(route('stripe-changes'))->assertSee('Nothing is missing.')->assertSee('Collected from Example Employer (synthetic)')->assertSee(self::REASON)
            ->assertDontSee($this->admin()->name.' ');
    }

    public function test_cover_uses_earned_fees_and_only_the_platform_admin_ever_sees_it(): void
    {
        $change = $this->shortBy7000();
        $this->feesEarned();
        $this->actingAs($this->admin());
        $page = $this->get(route('stripe-changes'))->assertSee('Cover $70.00')->assertDontSee('Collect $');
        $form = ['confirmed' => Confirmations::COVER_SHORTFALL] + $this->fields($page, 'cover', $change->id);
        $this->post(route('admin.stripe-changes.cover', $change), $form)->assertSessionHas('status', '$70.00 covered from fees Local Goods has earned. Nothing is missing for it any more.');
        $this->assertSame(['cover', 7000], [StripeShortfallSettlement::sole()->method, StripeShortfallSettlement::sole()->amount_cents]);
        $this->assertAudited(AuditAction::ShortfallSettled, $this->admin(), $change, ['method' => 'cover', 'amount_cents' => 7000]);
        $this->get(route('stripe-changes'))->assertSee('Covered by Local Goods');

        foreach ([Role::BidAdmin, Role::Judge] as $role) {
            $this->signIn($role);
            $this->get(route('stripe-changes'))->assertOk()->assertDontSee('Covered by Local Goods')->assertDontSee('$70.00')->assertDontSee('Cover $');
        }
    }

    public function test_pay_again_sends_exactly_what_is_owed_once(): void
    {
        $payout = $this->reversedPayout(10000, 3000);
        $this->actingAs($this->admin());
        $page = $this->get(route('stripe-changes'))->assertSee('Pay $30.00 again');
        $form = $this->fields($page, 'pay-again', $payout->id);
        $this->post(route('admin.stripe-changes.pay-again', $payout), $form)->assertOk()->assertSee('Pay $30.00 again?')->assertSee('A new transfer goes to them in Stripe (test mode).');
        $this->assertCount(1, $this->stripe->transfers);

        $form['confirmed'] = Confirmations::PAY_AGAIN;
        $this->post(route('admin.stripe-changes.pay-again', $payout), $form)->assertSessionHas('status');
        $this->post(route('admin.stripe-changes.pay-again', $payout), $form)->assertSessionHas('status');

        $this->assertSame([10000, 3000], array_column($this->stripe->transfers, 'amount'));
        $this->assertAudited(AuditAction::PaidAgain, $this->admin(), $payout, ['amount_cents' => 3000]);
        $this->assertSame(1, PayoutRepayment::count());
        $this->get(route('stripe-changes'))->assertSee('No merchant is owed a reversed payment.')->assertSee('Paid '.$payout->merchant->name.' again');
    }

    public function test_a_payment_stripe_refuses_stays_on_the_page_as_being_paid_again(): void
    {
        $payout = $this->reversedPayout(5000, 5000);
        $this->stripe->transferFailures[] = ['Fake refusal.'];
        $this->actingAs($this->admin());
        $form = ['confirmed' => Confirmations::PAY_AGAIN] + $this->fields($this->get(route('stripe-changes')), 'pay-again', $payout->id);
        $this->post(route('admin.stripe-changes.pay-again', $payout), $form)->assertSessionHas('error');
        $this->get(route('stripe-changes'))->assertSee('Being paid again')->assertSee(self::REASON)->assertDontSee('Pay $50.00 again');
    }

    #[DataProvider('unheard')]
    public function test_record_from_stripe_books_the_same_as_the_webhook_and_only_once(string $what): void
    {
        [$parent, $tell, $button] = $this->unheardOf($what);
        $this->actingAs($this->admin());
        $page = $this->get(route('stripe-changes'))->assertSee($button);
        $this->assertStringContainsString('data-unrecorded="'.$parent.'"', $page->getContent());
        $form = $this->fields($page, 'record', null);
        $before = $this->moneyRows();
        $this->post(route('admin.stripe-changes.record'), $form)->assertOk()->assertSee('nothing is sent');
        $this->assertSame($before, $this->moneyRows());

        $sent = $this->stripe->transfers;
        $form['confirmed'] = Confirmations::RECORD_FROM_STRIPE;
        $line = (int) CreditLedgerEntry::max('id');
        $this->post(route('admin.stripe-changes.record'), $form)->assertSessionHas('status');
        $booked = $this->linesAfter($line);
        $this->assertNotSame([], $booked);
        $this->assertSame(['admin', $this->admin()->id], [StripeMovement::latest('id')->first()->recorded_via, StripeMovement::latest('id')->first()->recorded_by_user_id]);
        $this->assertSame($sent, $this->stripe->transfers, 'Nothing is sent');
        $this->assertAudited(AuditAction::RecordedFromStripe, $this->admin());
        $this->assertSame([], app(StripeReconciliation::class)->report()['mismatches']);

        // Again, and then the webhook after all: nothing twice.
        $this->post(route('admin.stripe-changes.record'), $form)->assertSessionHas('error', 'This is already in the ledger. Nothing was recorded twice.');
        $this->assertStringContainsString('already recorded', $tell());
        $this->assertSame($booked, $this->linesAfter($line));
        $this->assertLedgerInvariant();
    }

    #[DataProvider('unheard')]
    public function test_the_webhook_alone_books_those_same_lines(string $what): void
    {
        [, $tell] = $this->unheardOf($what);
        $line = (int) CreditLedgerEntry::max('id');
        $tell();
        $this->assertSame(match ($what) {
            'refund' => [['stripe_credits_taken', -4000]], 'dispute' => [['stripe_credits_taken', -4000]], 'reversal' => [['payout_reversed', 3000]],
        }, $this->linesAfter($line));
    }

    public static function unheard(): array
    {
        return ['a refund' => ['refund'], 'a dispute' => ['dispute'], 'a reversal' => ['reversal']];
    }

    // An amount that changed since the page was opened

    public function test_every_button_is_refused_when_the_amount_changed(): void
    {
        $this->actingAs($this->admin());
        $change = $this->shortBy7000();
        $this->buy(5000);
        $collect = ['confirmed' => Confirmations::COLLECT_SHORTFALL] + $this->fields($this->get(route('stripe-changes'))->assertSee('Collect $50.00'), 'collect', $change->id);
        $this->buy(1000);
        $this->post(route('admin.stripe-changes.collect', $change), $collect)->assertSessionHas('error', 'The amount has changed since you opened the page (now $60.00). Review it again; nothing was settled.');
        // Not the amount shown, typed into the form by hand.
        $this->post(route('admin.stripe-changes.collect', $change), ['collect_cents' => 1] + $collect)->assertSessionHas('error');
        $this->assertSame(0, StripeShortfallSettlement::count());

        $refund = $this->dashboardRefund($this->buy(2000), 500);
        $record = ['confirmed' => Confirmations::RECORD_FROM_STRIPE] + $this->fields($this->get(route('stripe-changes')), 'record', null);
        $this->dashboardRefund($this->stripeRefund($refund)['payment_intent'], 300);
        $this->post(route('admin.stripe-changes.record'), $record)->assertSessionHas('error', 'Stripe shows something else than when you opened the page. Review it again; nothing was recorded.');
        $this->assertSame(1, StripeChange::count());
    }

    public function test_pay_again_is_refused_when_the_amount_changed(): void
    {
        $payout = $this->reversedPayout(10000, 3000);
        $this->actingAs($this->admin());
        $form = ['confirmed' => Confirmations::PAY_AGAIN] + $this->fields($this->get(route('stripe-changes')), 'pay-again', $payout->id);
        $this->reverse($payout, 1000);
        $this->post(route('admin.stripe-changes.pay-again', $payout), $form)->assertSessionHas('error', 'The amount owed has changed since you reviewed it (now $40.00). Review it again; nothing was sent.');
        $this->assertCount(1, $this->stripe->transfers);
    }

    public function test_a_dispute_of_another_payment_is_never_recorded_by_a_changed_form(): void
    {
        $dispute = $this->dispute($this->buy(3000), 3000);
        $other = $this->buy(4000)->stripe_payment_intent_id;
        $before = $this->moneyRows();
        $this->actingAs($this->admin())->post(route('admin.stripe-changes.record'), ['stripe_id' => $other, 'shown' => $dispute.'=3000', 'confirmed' => Confirmations::RECORD_FROM_STRIPE])
            ->assertSessionHas('error', 'That dispute is about another payment, so nothing was recorded.');
        $this->assertSame($before, $this->moneyRows());
    }

    // A reason

    public function test_collect_cover_and_pay_again_need_a_reason_and_record_does_not_ask_for_one(): void
    {
        $payout = $this->reversedPayout(5000, 5000);
        $change = $this->shortBy7000();
        $before = $this->moneyRows();
        $this->actingAs($this->admin());
        $page = $this->get(route('stripe-changes'))->getContent();
        $fields = ['open_cents' => 7000, 'collect_cents' => 100, 'cover_cents' => 100, 'owed_cents' => 5000, 'request_key' => (string) Str::uuid()];
        foreach ([[route('admin.stripe-changes.collect', $change), 'change'.$change->id, 'collect-shortfall'], [route('admin.stripe-changes.cover', $change), 'change'.$change->id, 'cover-shortfall'],
            [route('admin.stripe-changes.pay-again', $payout), 'payout'.$payout->id, 'pay-again']] as [$url, $bag, $key]) {
            foreach ([null, '    ', 'abc'] as $reason) {
                $this->post($url, ['reason' => $reason, 'confirmed' => $key] + $fields)->assertSessionHasErrorsIn($bag, 'reason');
            }
        }
        $this->assertSame($before, $this->moneyRows());
        $this->assertSame(1, substr_count($page, 'name="reason"'), 'Only Pay again can be pressed here: nothing to collect or cover with');
    }

    // Who

    public function test_everyone_but_a_real_platform_admin_is_refused_on_the_server(): void
    {
        $payout = $this->reversedPayout(5000, 5000);
        $change = $this->shortBy7000();
        $this->buy(20000);
        $refund = $this->dashboardRefund($this->buy(2000), 500);
        $posts = [
            [route('admin.stripe-changes.collect', $change), ['confirmed' => 'collect-shortfall', 'reason' => self::REASON, 'open_cents' => 7000, 'collect_cents' => 7000, 'request_key' => (string) Str::uuid()]],
            [route('admin.stripe-changes.cover', $change), ['confirmed' => 'cover-shortfall', 'reason' => self::REASON, 'open_cents' => 7000, 'cover_cents' => 7000, 'request_key' => (string) Str::uuid()]],
            [route('admin.stripe-changes.pay-again', $payout), ['confirmed' => 'pay-again', 'reason' => self::REASON, 'owed_cents' => 5000, 'request_key' => (string) Str::uuid()]],
            [route('admin.stripe-changes.record'), ['confirmed' => 'record-from-stripe', 'stripe_id' => $this->stripeRefund($refund)['payment_intent'], 'shown' => $refund.'=500']],
        ];
        $before = $this->moneyRows();
        $sent = $this->stripe->transfers;

        foreach ($posts as [$url, $data]) {
            $this->post($url, $data)->assertRedirect(route('login'));
        }
        foreach ([Role::Judge, Role::BidAdmin, Role::EmployerAdmin, Role::Employee, Role::Merchant] as $role) {
            $this->signIn($role);
            foreach ($posts as [$url, $data]) {
                $this->post($url, $data)->assertForbidden();
            }
            $response = $this->get(route('stripe-changes'));
            in_array($role, [Role::Judge, Role::BidAdmin], true) ? $response->assertOk() : $response->assertForbidden();
        }
        // The four shared demo logins, even if one were ever made a platform admin.
        $this->assertCount(4, DemoLogins::emails());
        foreach (DemoLogins::emails() as $email) {
            $user = User::where('email', $email)->first() ?? User::factory()->role(Role::PlatformAdmin)->create(['email' => $email]);
            $this->assertFalse(Gate::forUser($user)->allows('settle-stripe-changes'), $email);
        }
        $shared = $this->admin();
        config(['demo.accounts.bid_admin.email' => $shared->email]);
        foreach ($posts as [$url, $data]) {
            $this->actingAs($shared);   // signed out each time it is refused (ADR 0056)
            $this->post($url, $data)->assertForbidden();
        }

        $this->assertSame($before, $this->moneyRows());
        $this->assertSame($sent, $this->stripe->transfers);
        $this->assertSame(0, StripeShortfallSettlement::count() + PayoutRepayment::count());
    }

    public function test_the_services_refuse_anyone_else_too(): void
    {
        $payout = $this->reversedPayout(5000, 5000);
        $bid = $this->signIn(Role::BidAdmin);
        foreach ([fn () => app(RecordFromStripe::class)->record('pi_test_1', 're_test_1=1', $bid), fn () => app(PayAgain::class)->pay($payout, 5000, self::REASON, $bid, (string) Str::uuid())] as $press) {
            try {
                $press();
                $this->fail('It should be refused.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Only a platform admin', $e->getMessage());
            }
        }
    }

    public function test_view_only_people_see_greyed_out_buttons_and_no_forms(): void
    {
        $this->reversedPayout(5000, 5000);
        $this->shortBy7000();
        $this->dashboardRefund($this->buy(2000), 500);
        MoneyCheck::start()->finish(MoneyCheck::STATUS_FAILED, true, ['Example mismatch about re_fake_1.', 'Another.']);

        foreach ([Role::Judge, Role::BidAdmin] as $role) {
            $this->signIn($role);
            $html = $this->get(route('stripe-changes'))->assertOk()->assertSee('View only.')->assertSee('$70.00')->assertSee('$50.00')->getContent();
            $this->assertStringNotContainsString('/admin/stripe-changes', $html);
            $this->assertStringNotContainsString('data-confirm=', $html);
            $this->assertStringNotContainsString('data-unrecorded', $html);
            $this->assertSame(3, preg_match_all('/<button[^>]*disabled[^>]*>\s*(Collect|Cover|Pay again)\s*</', $html));
            $role === Role::Judge ? $this->assertStringContainsString('found 2 differences with Stripe', $html) : $this->assertStringNotContainsString('differences', $html);
            $this->assertStringNotContainsString('re_fake_1', $html);
        }
        $this->assertContains(BlockJudgeWrites::class, app('router')->getMiddlewareGroups()['web'] ?? [BlockJudgeWrites::class]);
    }

    public function test_a_bid_admin_sees_only_their_own_district(): void
    {
        $this->reversedPayout(5000, 5000);
        $this->shortBy7000();
        $this->signIn(Role::BidAdmin);
        $other = District::create(['name' => 'Example District (synthetic)', 'slug' => 'example-district', 'is_demo' => true, 'source_name' => 'Test fixture', 'source_url' => 'https://example.test/x', 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01', 'description' => 'Synthetic.']
            + District::default()->only(['boundary_geojson', 'boundary_sha256']))->id;
        $this->acme->forceFill(['district_id' => $other])->saveQuietly();
        $this->farragut()->forceFill(['district_id' => $other])->saveQuietly();
        $this->get(route('stripe-changes'))->assertOk()->assertSee('Nothing is missing.')->assertSee('No merchant is owed a reversed payment.')->assertDontSee('Example Employer');
        $this->actingAs($this->admin())->get(route('stripe-changes'))->assertSee('Example Employer');
    }

    // Not fully checked

    public function test_what_could_not_be_read_is_said_and_never_looks_like_all_clear(): void
    {
        $this->buy(3000);
        $this->actingAs($this->admin());
        $this->get(route('stripe-changes'))->assertSee('Every refund, dispute and reversal in Stripe is in the ledger.');
        $this->get(route('admin.reconciliation'))->assertSee('data-reconciled="yes"', false)->assertSee('>Matches<', false);

        $this->tooManyRefunds();
        $this->get(route('stripe-changes'))->assertSee('Not fully checked')->assertDontSee('is in the ledger.');
        $page = $this->get(route('admin.reconciliation'))->assertSee('Not fully checked')->assertDontSee('data-reconciled="yes"', false)->assertDontSee('Everything matches');
        $this->assertDoesNotMatchRegularExpression('/>\s*Matches\s*</', $page->getContent());
    }

    public function test_the_page_passes_the_accessibility_check_with_everything_on_it(): void
    {
        $this->reversedPayout(5000, 5000);
        $this->shortBy7000();
        $this->buy(1000);
        $this->dashboardRefund($this->buy(2000), 500);
        $this->tooManyRefunds();
        foreach ([$this->admin(), $this->signIn(Role::BidAdmin), $this->signIn(Role::Judge)] as $user) {
            $this->actingAs($user);
            $this->assertSame([], AccessibilityAudit::problems($this->get(route('stripe-changes'))->assertOk()->getContent()));
        }
    }

    // Set-ups

    private function shortBy7000(): StripeChange
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->spend(5000);
        $refund = $this->dashboardRefund($purchase, 10000);
        $this->tell($refund);
        $this->assertSame(7000, $this->openCents());

        return StripeChange::where('stripe_id', $refund)->sole();
    }

    /** A sale of a second employee, paid and then partly pulled back in the Dashboard. */
    private function reversedPayout(int $cents, int $back): MerchantPayout
    {
        $employer = $this->acme;
        $this->newEmployerKeepingLines();
        $this->buy($cents);
        $this->give($cents);
        $payout = $this->spend($cents)->stripePayout;
        $this->acme = $employer;
        $this->reverse($payout, $back);

        return $payout->fresh();
    }

    private function newEmployerKeepingLines(): void
    {
        $first = $this->firstLine;
        $this->newEmployer();
        $this->acme->update(['name' => 'Second Example Employer (synthetic)']);
        $this->firstLine = $first;
    }

    private function reverse(MerchantPayout $payout, int $cents, bool $tell = true): void
    {
        $this->travel(1)->minutes();
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => $cents], 'fake-dashboard-'.Str::random(8));
        if ($tell) {
            $this->postWebhook($this->reversedEvent($payout))->assertOk();
        }
    }

    /** @return array{0: string, 1: callable(): string, 2: string} Stripe's id, the webhook that never came, the button */
    private function unheardOf(string $what): array
    {
        if ($what === 'reversal') {
            $this->buy(5000);
            $this->give(5000);
            $payout = $this->spend(5000)->stripePayout;
            $this->reverse($payout, 3000, tell: false);

            return [$payout->stripe_transfer_id, fn () => $this->postWebhook($this->reversedEvent($payout))->assertOk()->json('outcome'), 'Record $30.00 from Stripe'];
        }
        $purchase = $this->buy(10000);
        if ($what === 'refund') {
            $id = $this->dashboardRefund($purchase, 4000);

            return [$purchase->stripe_payment_intent_id, fn () => $this->tell($id), 'Record $40.00 from Stripe'];
        }
        $id = $this->dispute($purchase, 4000);

        return [$purchase->stripe_payment_intent_id, fn () => $this->tellDispute($id), 'Record $40.00 from Stripe'];
    }

    private function tooManyRefunds(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->dashboardRefund('pi_test_other_'.$i, 100);
        }
    }

    /** The hidden fields of one form on the page, as the browser would send them, with a reason. */
    private function fields(TestResponse $page, string $action, ?int $id): array
    {
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$page->getContent());
        $x = new \DOMXPath($doc);
        $url = match ($action) {
            'record' => route('admin.stripe-changes.record'), 'pay-again' => route('admin.stripe-changes.pay-again', $id), default => route('admin.stripe-changes.'.$action, $id),
        };
        $form = $x->query("//form[@action='$url'] | //form[.//button[@formaction='$url']]")->item(0);
        $this->assertNotNull($form, 'No form for '.$url);
        $out = [];
        foreach ($x->query(".//input[@type='hidden' and @name!='_token']", $form) as $input) {
            $out[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $out + ($action === 'record' ? [] : ['reason' => self::REASON]);
    }

    /** @return list<array{0: string, 1: int}> */
    private function linesAfter(int $id): array
    {
        return CreditLedgerEntry::where('id', '>', $id)->orderBy('id')->get()->map(fn ($e) => [$e->type, $e->amount_cents])->all();
    }
}
