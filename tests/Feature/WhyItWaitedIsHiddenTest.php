<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Http\Controllers\Merchant\PayCodeController;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use App\Services\RedemptionReviewService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\IgnoresRandomCodes;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Why a payment waited is only for the people who decide (ADR 0059). One
 * payment, and only the saved reason it waited changes: the AI held it, it was
 * over the limit, both, or the check failed. Everything the employee, the shop
 * and a judge can open must then be the same, byte for byte: pages with their
 * source, exports and the answers pages ask for in the background.
 */
class WhyItWaitedIsHiddenTest extends TestCase
{
    use IgnoresRandomCodes, RefreshDatabase, SeedsOnAFixedDate;

    private const REASONS = [
        'the AI held it' => ['ai_decision' => 'hold', 'risk_score' => 88, 'scored_by' => 'claude', 'ai_explanation' => 'EXPLANATION-ONE', 'limit_reason' => null, 'limit_payment_cents' => 5000, 'limit_daily_cents' => 7500, 'limit_daily_total_cents' => 850],
        'over one payment' => ['ai_decision' => 'clear', 'risk_score' => 12, 'scored_by' => 'claude', 'ai_explanation' => 'EXPLANATION-TWO', 'limit_reason' => 'over_payment', 'limit_payment_cents' => 500, 'limit_daily_cents' => 7500, 'limit_daily_total_cents' => 850],
        'over 24 hours' => ['ai_decision' => 'clear', 'risk_score' => 14, 'scored_by' => 'claude', 'ai_explanation' => 'EXPLANATION-SIX', 'limit_reason' => 'over_daily', 'limit_payment_cents' => 5000, 'limit_daily_cents' => 7500, 'limit_daily_total_cents' => 8100],
        'no limit set' => ['ai_decision' => 'clear', 'risk_score' => 12, 'scored_by' => 'claude', 'ai_explanation' => 'EXPLANATION-TEN', 'limit_reason' => 'not_set', 'limit_payment_cents' => null, 'limit_daily_cents' => null, 'limit_daily_total_cents' => 850],
        'the check failed' => ['ai_decision' => 'hold', 'risk_score' => 100, 'scored_by' => 'fallback', 'ai_explanation' => 'EXPLANATION-OUT', 'limit_reason' => null, 'limit_payment_cents' => 5000, 'limit_daily_cents' => 7500, 'limit_daily_total_cents' => 850],
    ];

    private User $employeeLogin;

    private User $shopLogin;

    private User $judge;

    private Redemption $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->freezeTime();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(88, 'hold'));
        $this->employeeLogin = $this->signIn(Role::Employee);
        $this->shopLogin = $this->signIn(Role::Merchant);
        $this->judge = $this->signIn(Role::Judge);
        $employee = Employee::where('user_id', $this->employeeLogin->id)->firstOrFail();
        $shop = Merchant::where('user_id', $this->shopLogin->id)->firstOrFail();
        $this->payment = app(PayCodes::class)->confirm(app(PayCodes::class)->issue($employee, $shop, 850), $shop);
        $this->assertTrue($this->payment->isUnderReview());
    }

    public static function states(): array
    {
        return ['waiting' => ['waiting'], 'approved' => ['approved'], 'not approved' => ['no_purchase'], 'not approved, to the employer' => ['suspected_abuse'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('states')]
    public function test_nothing_an_employee_a_shop_or_a_judge_opens_differs_by_the_reason(string $state): void
    {
        $reviews = app(RedemptionReviewService::class);
        $reason = 'DECIDERS-ONLY words.';
        match ($state) {
            'waiting' => null,
            'approved' => $reviews->approve($this->payment, $this->signIn(Role::BidAdmin), $reason),
            'cancelled' => $reviews->cancel($this->payment, $this->shopLogin),
            default => $reviews->deny($this->payment, $this->signIn(Role::BidAdmin), $reason, DenialReason::from($state)),
        };

        $first = null;
        foreach (self::REASONS as $name => $columns) {
            DB::table('redemptions')->where('id', $this->payment->id)->update($columns);
            $seen = $this->everythingTheySee();
            $first ??= $seen;
            foreach ($seen as $where => $body) {
                $this->assertDoesNotMatchRegularExpression('/EXPLANATION-|DECIDERS-ONLY|suspected.abuse|suspicious pattern/i', $body, "{$where}: {$name}");
                // Not assertSame on the whole page: say where they part.
                if ($body !== $first[$where]) {
                    $at = strspn($body ^ $first[$where], "\0");
                    $this->fail("{$where} differs for \"{$name}\": …".substr($body, max(0, $at - 80), 200).'…');
                }
            }
        }
        $this->assertGreaterThan(12, count($first));
    }

    public function test_the_people_who_decide_still_see_the_real_reason(): void
    {
        foreach ([Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $this->actingAs($this->signIn($role));
            foreach (['the AI held it' => 'AI held (risk 88)', 'over one payment' => 'over the $5.00 automatic limit', 'the check failed' => 'AI check failed'] as $name => $words) {
                DB::table('redemptions')->where('id', $this->payment->id)->update(self::REASONS[$name]);
                $this->get(route('bid-admin.dashboard'))->assertOk()->assertSee($words)->assertSee(self::REASONS[$name]['ai_explanation'])->assertDontSee('data-why-hidden', false);
            }
        }
    }

    /** @return array<string, string> */
    private function everythingTheySee(): array
    {
        $wallet = route('wallet');
        $shop = route('shops.show', $this->payment->merchant_id);
        $code = $this->payment->fresh()->id;
        $seen = [];
        $visits = [
            'employee' => [$this->employeeLogin, [route('explore'), $shop, $shop.'?pay=in-person', route('pay'), route('pay', ['tab' => 'to-go']), $wallet, $wallet.'?history=1', route('employee.credits'), route('employee.decisions', ['after' => 0, 'scope' => 'live']), route('account.data')], ['redemption_id' => $code]],
            'shop' => [$this->shopLogin, [route('merchant.dashboard'), route('merchant.dashboard', ['all' => 1]), route('merchant.counter'), route('merchant.counter.now'), route('merchant.decisions', ['after' => 0, 'scope' => 'live']), route('merchant.redemptions.csv'), route('merchant.orders.new', ['after' => $code - 1, 'scope' => 'live']), route('account.data')], [PayCodeController::RESULT_KEY => $code, PayCodeController::SESSION_KEY => PayCode::where('redemption_id', $code)->value('id')]],
            'judge' => [$this->judge, [route('explore'), $shop, route('pay'), $wallet, route('merchant.dashboard'), route('merchant.redemptions.csv'), route('bid-admin.dashboard'), route('bid-admin.home'), route('bid-admin.impact'), route('bid-admin.participation'), route('bid-admin.demo-activity'), route('bid-admin.corrections'), route('employer.dashboard')], ['redemption_id' => $code, PayCodeController::RESULT_KEY => $code]],
        ];
        foreach ($visits as $who => [$user, $urls, $session]) {
            foreach ($urls as $url) {
                $response = $this->actingAs($user)->withSession($session)->get($url)->assertOk();
                $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
                $seen["{$who} {$url}"] = $this->withoutRandomCodes($body);
            }
        }

        $this->assertStringContainsString('data-stage="result"', $seen['shop '.route('merchant.counter')]);

        return $seen;
    }
}
