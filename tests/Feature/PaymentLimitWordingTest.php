<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Merchant\PayCodeController;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * What each person reads about a payment the automatic limit stopped (ADR
 * 0053). The people who decide see the dollar limit, apart from the AI's own
 * answer. The employee and the shop get plain words: no fraud words, and no
 * dollar limit, so neither screen shows how to stay under it.
 */
class PaymentLimitWordingTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SetsPaymentLimits;

    private Employee $employee;

    private Merchant $shop;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $this->employee = Employee::orderBy('id')->firstOrFail();
        $this->employeeUser = $this->signIn(Role::Employee);
        $this->employee->update(['user_id' => $this->employeeUser->id]);
        $ledger = app(CreditLedger::class);
        $ledger->payPurchase($ledger->requestPurchase($this->employee->employer, 100000));
        $ledger->allocate($this->employee->employer->fresh(), $this->employee, 30000);
        $this->aiSays('clear', 12);
    }

    private function aiSays(string $decision, int $score): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict($score, $decision));
    }

    private function pay(int $cents, string $channel = Redemption::CHANNEL_TO_GO): Redemption
    {
        $r = app(RedemptionService::class)->redeem($this->employee->fresh(), $this->shop, $cents);
        $r->forceFill(['channel' => $channel])->save();

        return $r->fresh();
    }

    private function text(string $html): string
    {
        return (string) str(html_entity_decode(strip_tags($html), ENT_QUOTES))->squish();
    }

    private function confirmation(Redemption $r): string
    {
        $html = $this->actingAs($this->employeeUser)->withSession(['redemption_id' => $r->id])->get(route('employee.wallet'))->assertOk()->getContent();

        return $this->text('<p '.str($html)->after('id="confirmation-heading"')->before('</section>'));
    }

    private function assertPlain(string $text): void
    {
        foreach (['fraud', 'suspic', '$50', '$75', '24 hours', 'limit'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $text);
        }
    }

    public function test_the_people_who_decide_see_the_limit_apart_from_the_ai(): void
    {
        $over = $this->pay(5001);
        $this->assertSame('over the $50.00 automatic limit', $over->limitLabel(true));
        $this->assertSame(['AI cleared (risk 12)', 'over the $50.00 automatic limit'], array_slice($over->auditTrail(true), 0, 2));

        $this->signIn(Role::BidAdmin);
        $page = $this->text($this->get(route('bid-admin.dashboard'))->assertOk()->getContent());
        $this->assertStringContainsString('AI cleared (risk 12) → over the $50.00 automatic limit', $page);
        $this->assertStringContainsString('Waits for a person: Over the $50.00 automatic limit', $page);

        // A judge isn't told why (ADR 0059): only that it waited.
        $this->signIn(Role::Judge);
        $html = $this->get(route('bid-admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Waited for a person', $html);
        $this->assertStringNotContainsString('data-limit-reason', $html);
        $this->assertStringNotContainsString('AI cleared (risk 12)', $html);
        $this->assertStringNotContainsString('$50.00 automatic limit', $html);
    }

    public function test_the_24_hour_total_is_named_and_both_reasons_show_when_the_ai_held_it_too(): void
    {
        $this->pay(4500);
        $daily = $this->pay(4500);
        $this->assertSame('over $75.00 in 24 hours ($90.00 with this payment)', $daily->limitLabel(true));

        $this->aiSays('hold', 88);
        $both = $this->pay(6000);
        $this->assertSame(['AI held (risk 88)', 'over the $50.00 automatic limit'], array_slice($both->auditTrail(true), 0, 2));
        $this->assertFalse($both->stoppedOnlyByLimit());

        // The limits as they were for this payment, not today's.
        $this->highPaymentLimits();
        $this->assertSame('over $75.00 in 24 hours ($90.00 with this payment)', $daily->fresh()->limitLabel(true));
    }

    public function test_the_employee_reads_plain_words_and_that_nothing_is_wrong(): void
    {
        foreach ([Redemption::CHANNEL_TO_GO, Redemption::CHANNEL_IN_PERSON] as $channel) {
            $text = $this->confirmation($this->pay(6000, $channel));
            $this->assertStringContainsString('Waiting for a person $60.00 Farragut Grind', $text, $channel);
            $this->assertStringContainsString("\$60.00 of your credits is set aside, and Farragut Grind hasn't been paid. A person at the BID or Local Goods will decide. Some payments wait like this, and it doesn't mean anything is wrong.", $text, $channel);
            $this->assertPlain($text);
        }
    }

    public function test_the_employee_is_told_before_paying_either_way(): void
    {
        $this->actingAs($this->employeeUser);
        $this->get(route('employee.wallet'))->assertOk()->assertSee('Larger payments, or several close together that add up, also wait for a person at the BID or Local Goods.');
        $this->get(route('employee.wallet', ['tab' => 'in-person']))->assertOk()
            ->assertSee('so they may not finish at the counter');
    }

    public function test_the_shop_reads_plain_words_and_that_it_is_not_owed_yet(): void
    {
        $login = $this->signIn(Role::Merchant);
        $this->shop->update(['user_id' => $login->id]);
        $over = $this->pay(6000, Redemption::CHANNEL_IN_PERSON);

        $html = $this->withSession([PayCodeController::RESULT_KEY => $over->id])->get('/merchant')->assertOk()->getContent();
        $page = $this->text($html);
        $this->assertStringContainsString('Waited for a person → waiting for the BID or Local Goods', $page);
        $this->assertStringNotContainsString('$50.00 automatic limit', $page);
        $this->assertStringNotContainsString('held by Redemption Fraud Detection', $page);
        $this->assertStringContainsString('Larger payments always wait for that check.', $page);
        $this->assertStringContainsString("You aren't owed this yet. A person at the BID or Local Goods will decide.", $page);
        $this->assertStringContainsString("Ask them to pay another way and press Cancel this payment, or hold the order until it's approved.", $page);
    }

    public function test_with_no_limit_set_every_payment_waits_and_only_deciders_see_that(): void
    {
        $this->setPaymentLimits(9000, 100);
        $small = $this->pay(500);
        $this->assertTrue($small->stoppedOnlyByLimit());
        $this->assertSame('no automatic limit was set, so every payment waits', $small->limitLabel(true));
        $this->assertPlain(implode(' ', $small->plainTrail()));
    }

    public function test_a_payment_that_cleared_says_nothing_about_a_limit(): void
    {
        $ok = $this->pay(5000);
        $this->assertNull($ok->limitLabel(true));
        $this->assertStringNotContainsString('limit', implode(' ', $ok->auditTrail(true)));
        $this->assertSame('Checked and cleared', $ok->plainTrail()[0]);
    }

    public function test_no_page_says_the_ai_alone_decides_what_waits_and_public_pages_give_no_figure(): void
    {
        foreach (['/faq', '/terms', '/privacy', '/', '/who-does-what'] as $path) {
            $text = $this->text($this->get($path)->assertOk()->getContent());
            $this->assertMatchesRegularExpression('/larger payments/i', $text, $path);
            $this->assertDoesNotMatchRegularExpression('/\$(50|75)\b[^.]{0,60}(payment|limit|employee)/i', $text, $path);
        }
        $this->get('/security')->assertOk()->assertSee('A dollar limit caps what one payment', false);
    }

    /** Scores 87 and 13 and the AI's own words must reach no merchant or employee page, however the payment ended. */
    public function test_a_merchant_and_an_employee_never_see_the_ais_score_or_explanation(): void
    {
        $login = $this->signIn(Role::Merchant);
        $this->shop->update(['user_id' => $login->id]);
        $this->aiSays('clear', 13);
        $made = [$this->pay(500), $this->pay(6000), $this->pay(6100, Redemption::CHANNEL_IN_PERSON)];
        $this->aiSays('hold', 87);
        array_push($made, $held = $this->pay(700), $this->pay(800));
        app(RedemptionReviewService::class)->approve($held, $this->signIn(Role::BidAdmin), 'Example reason.');
        Redemption::whereKey(collect($made)->pluck('id'))->update(['ai_explanation' => 'EXPLANATION-FOR-REVIEWERS']);

        $pages = [
            [$login, ['/merchant', route('merchant.redemptions.csv')], []],
            [$this->employeeUser, [route('employee.wallet'), route('employee.wallet', ['tab' => 'in-person']), route('employee.credits'), route('account.data')], []],
        ];
        foreach ($made as $r) {
            $pages[] = [$this->employeeUser, [route('employee.wallet')], ['redemption_id' => $r->id]];
            $pages[] = [$login, ['/merchant'], [PayCodeController::RESULT_KEY => $r->id]];
        }
        foreach ($pages as [$user, $urls, $session]) {
            foreach ($urls as $url) {
                $response = $this->actingAs($user)->withSession($session)->get($url)->assertOk();
                $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
                $this->assertDoesNotMatchRegularExpression('/risk\s*(score)?\W{0,3}\d|\b(87|13)\/100|risk_score|EXPLANATION-FOR-REVIEWERS/i', $body, $url);
            }
        }
    }

    public function test_only_the_review_page_reads_the_ais_score(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            // The eval results are synthetic test cases, never anyone's payment.
            if (! in_array($file->getRelativePathname(), ['bid-admin/partials/redemption-row.blade.php', 'partials/fraud-eval-results.blade.php'], true)) {
                $this->assertDoesNotMatchRegularExpression('/risk_score|ai_explanation|aiDecisionLabel|auditTrail\(/', $file->getContents(), $file->getRelativePathname());
            }
            // Fraud Review's row for one payment: no other page may show it.
            if ($file->getRelativePathname() !== 'bid-admin/dashboard.blade.php') {
                $this->assertStringNotContainsString('partials.redemption-row', $file->getContents(), $file->getRelativePathname());
            }
        }
    }
}
