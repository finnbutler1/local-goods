<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\Correction;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\ShopStatus;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Reports\AddingUp;
use App\Services\Reports\Measures;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Every page and CSV shows the same figure for the same word (ADR 0060). A
 * worked example: a $30.00 sale paid out and later refunded, and three
 * payments waiting since December ($20.00, $15.00, $10.00). In January the
 * first is approved, the last isn't, and another shop is suspended.
 */
class OneSetOfNumbersTest extends TestCase
{
    use MakesCorrections, RefreshDatabase, SetsPaymentLimits, UsesFakeStripe;

    private Measures $district;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::dc('2026-12-29 12:00'));
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->fakeStripe();
        $this->onboard();
        $this->district = Measures::district(District::default());

        $this->stripePurchase(20000);
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $this->shopper(), 15000);
        $sale = $this->cleared(3000);
        $this->travelTo(self::dc('2026-12-30 12:00'));
        [$approved, , $denied] = [$this->held(2000), $this->held(1500), $this->held(1000)];
        $december = $this->decemberCents();

        $this->travelTo(self::dc('2027-01-03 12:00'));
        app(RedemptionReviewService::class)->approve($approved, $this->admin(), 'Example reason.');
        app(RedemptionReviewService::class)->deny($denied, $this->admin(), 'Example reason.', DenialReason::NoPurchase);
        $refund = $this->refundRequest($sale);
        DB::transaction(fn () => app(CreditLedger::class)->refundRedemption($refund, 3000, $sale->fresh()->stripePayout, pulledBackCents: 3000));
        $refund->forceFill(['status' => Correction::STATUS_COMPLETED, 'amount_cents' => 3000, 'completed_at' => now()])->save();
        app(ShopStatus::class)->suspend(Merchant::where('name', 'K Street Cuts')->firstOrFail(), $this->admin(), 'Example reason.');

        $this->assertSame($december, $this->decemberCents(), 'A decision in January never changes December');
        $this->assertSame([], AddingUp::problems());
    }

    private static function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function decemberCents(): int
    {
        return $this->district->spentCents(self::dc('2026-12-01'), self::dc('2027-01-01'));
    }

    private function held(int $cents): Redemption
    {
        $this->travel(1)->minutes();
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));

        return app(RedemptionService::class)->redeem($this->shopper(), $this->farragut(), $cents);
    }

    private function page(Role $role, string $route): string
    {
        $this->signIn($role);

        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->get(route($route))->assertOk()->getContent())));
    }

    public function test_the_pages_agree_on_spending_and_on_what_waits(): void
    {
        $this->assertSame(-1000, $this->district->spentCents(self::dc('2027-01-01')), '$20.00 cleared in January, $30.00 refunded');
        $this->assertSame(['count' => 1, 'cents' => 1500], $this->district->waiting(), 'Waiting since December');
        $all = Money::format($this->district->spentCents());

        foreach (['bid-admin.impact', 'bid-admin.participation'] as $route) {
            $page = $this->page(Role::BidAdmin, $route);
            $this->assertStringContainsString($all.' since launch (net of refunds)', $page, $route);
            $this->assertMatchesRegularExpression('/\$15\.00 more (waiting for a person|is held for review)/', $page, $route);
        }
        $this->assertStringContainsString($all, $this->page(Role::PlatformAdmin, 'home'));
        $this->assertStringContainsString($all, $this->page(Role::BidAdmin, 'bid-admin.impact'));
    }

    public function test_a_suspended_shop_is_not_counted_as_taking_sales_anywhere(): void
    {
        $this->assertStringContainsString('7 taking sales now', $this->page(Role::BidAdmin, 'bid-admin.impact'));
        $this->assertStringContainsString('7 taking sales now', $this->page(Role::EmployerAdmin, 'employer.dashboard'));
        $participation = $this->page(Role::BidAdmin, 'bid-admin.participation');
        $this->assertStringContainsString('Merchants taking sales 7', $participation);
        $this->assertSame(1, substr_count($participation, 'Not taking sales now'));
    }

    public function test_the_shops_page_and_csv_add_up_to_its_sales(): void
    {
        $figures = Measures::shop($this->farragut())->payouts();
        $this->assertStringContainsString(Money::format($figures[Measures::PAID_TO_SHOPS]).' paid out in all, less anything pulled back', $this->page(Role::Merchant, 'merchant.dashboard'));

        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), array_filter(explode("\n", $this->get(route('merchant.redemptions.csv'))->assertOk()->streamedContent())));
        $header = array_shift($rows);
        $sum = fn (string $column) => (int) round(100 * array_sum(array_map(floatval(...), array_column($rows, array_search($column, $header, true)))));
        $this->assertSame($figures[Measures::SPENT], $sum('Total'));
        $this->assertSame(1500 + 1000, $sum('Not counted: waiting or not approved'));
        $approved = collect($rows)->first(fn ($row) => str_starts_with($row[0], '2026-12-30') && $row[3] === 'Cleared');
        $this->assertSame('2027-01-03', $approved[array_search('Counts as a sale on (DC time)', $header, true)]);
    }

    /** "Participating" is only for who the employer fee counts; nothing claims money was kept in the district. */
    public function test_no_page_uses_the_old_words(): void
    {
        foreach (['dashboards/employer', 'bid-admin/impact', 'bid-admin/participation', 'dashboards/merchant', 'welcome'] as $view) {
            $source = File::get(resource_path('views/'.$view.'.blade.php'));
            $this->assertDoesNotMatchRegularExpression('/(Employees|Employers|Merchants) participating|of every (merchant|business) taking part|Visits out of the office|Dollars kept|stayed (in|with)/', $source, $view);
        }
        $this->assertStringNotContainsString('participating', File::get(app_path('Http/Controllers/BidAdmin/ImpactExportController.php')));
    }
}
