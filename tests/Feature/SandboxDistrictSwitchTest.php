<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\DistrictRules;
use App\Services\Sandbox\SandboxRoutes;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder as Second;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\UsesFakeStripe;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Playing the second demo district in a sandbox (ADR 0047 step 4): the
 * district choice signs in as that district's login, its employee pays only
 * its merchants (both channels), its merchant sees the sale, Change merchant
 * lists only its merchants, and each BID admin sees only its own district.
 */
class SandboxDistrictSwitchTest extends TestCase
{
    use RefreshDatabase, UsesFakeStripe, UsesSandboxes;

    /** Names that must never reach the other district's BID pages. */
    private const GOLDEN_ONLY = ['Meridian Policy Group', 'Farragut Grind', 'Seventeenth Street Kitchen', 'K Street Cuts', 'Triangle Stems', 'Page &amp; Quill Books'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->fakeStripe();
        $this->clearing();
    }

    private function clearing(): void
    {
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(fn () => json_encode(
            ['risk_score' => 10, 'decision' => 'clear', 'explanation' => 'Looks like a normal purchase.'])));
    }

    private function holding(): void
    {
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(fn () => json_encode(
            ['risk_score' => 90, 'decision' => 'hold', 'explanation' => 'Unusual for this employee.'])));
    }

    private function chooseSecond(): void
    {
        $this->sandboxPost(route('sandbox.district'), ['district' => Second::SLUG])->assertRedirect()->assertSessionHas('status');
    }

    /** Who the sandbox session is signed in as: the account menu's name, looked up in the sandbox. */
    private function signedInEmail(): ?string
    {
        $html = $this->sandboxGet(route('sandbox.home'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#Signed in as</p>\s*<p[^>]*>([^<]+)</p>#', $html, $m), 'The account menu names the login');
        $name = html_entity_decode(trim($m[1]), ENT_QUOTES);

        return $this->insideSandbox(fn () => User::where('name', $name)->sole()->email);
    }

    private function merchant(string $name): Merchant
    {
        return $this->insideSandbox(fn () => Merchant::where('name', $name)->firstOrFail());
    }

    public function test_choosing_a_district_signs_in_as_that_districts_login_for_the_role(): void
    {
        $this->startSandbox();
        $this->assertSame(SandboxRoutes::email('employer'), $this->signedInEmail());

        $this->sandboxPost(route('sandbox.district'), ['district' => Second::SLUG])
            ->assertRedirect(route('employer.dashboard'))->assertSessionHas('status', "You're now the Employer (HR) in Larkspur Row BID.");
        $this->assertSame(SandboxRoutes::email('employer', Second::SLUG), $this->signedInEmail());
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertSee(Second::EMPLOYER)->assertDontSee('Meridian Policy Group');

        foreach (SandboxRoutes::DISTRICT_ROLES as $key) {
            $this->switchRole($key);
            $this->assertSame(SandboxRoutes::email($key, Second::SLUG), $this->signedInEmail(), $key);
        }
        // The reviewer is one login for every district, and keeps the district choice.
        $this->switchRole('reviewer');
        $this->assertSame(SandboxRoutes::email('reviewer'), $this->signedInEmail());
        $this->switchRole('bid_admin');
        $this->assertSame(SandboxRoutes::email('bid_admin', Second::SLUG), $this->signedInEmail());

        // Back to the Golden Triangle as the same role.
        $this->sandboxPost(route('sandbox.district'), ['district' => 'golden-triangle'])->assertRedirect(route('bid-admin.home'));
        $this->assertSame(SandboxRoutes::email('bid_admin'), $this->signedInEmail());

        // Starting over starts in the demo district again.
        $this->chooseSecond();
        $this->startSandbox();
        $this->assertSame(SandboxRoutes::email('employer'), $this->signedInEmail());
    }

    public function test_an_unknown_district_changes_nothing(): void
    {
        $this->startSandbox();
        $this->sandboxPost(route('sandbox.district'), ['district' => 'nowhere'])->assertNotFound();
        $this->sandboxPost(route('sandbox.district'), [])->assertRedirect()->assertSessionHasErrors('district');
        $this->assertSame(SandboxRoutes::email('employer'), $this->signedInEmail());

        // Outside a sandbox the route does not exist for anyone.
        $this->sandboxJar = [];
        $this->post(route('sandbox.district'), ['district' => Second::SLUG])->assertNotFound();
    }

    public function test_the_bar_offers_the_districts_and_the_checklist_mentions_the_second_once(): void
    {
        $this->startSandbox();
        $html = $this->sandboxGet(route('sandbox.home'))->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="Sandbox districts"', $html);
        $this->assertSame(2, substr_count($html, 'action="'.route('sandbox.district').'"'));
        $this->assertStringContainsString('<span class="sr-only">Switch to </span>Golden Triangle BID<span class="sr-only"> (current)</span>', $html);
        $this->assertSame(1, substr_count($html, e(sprintf(SandboxRoutes::SECOND_DISTRICT_HINT, Second::BID_NAME))));
        $this->assertSame(1, substr_count($html, 'Larkspur Row under District'));

        $this->chooseSecond();
        $html = $this->sandboxGet(route('sandbox.home'))->getContent();
        $this->assertStringContainsString('Larkspur Row BID<span class="sr-only"> (current)</span>', $html);
    }

    public function test_a_sandbox_with_one_demo_district_shows_no_choice(): void
    {
        $this->startSandbox();
        // As a sandbox made from an older template: one demo district.
        $this->insideSandbox(fn () => DB::table('districts')->where('slug', Second::SLUG)->update(['is_demo' => false]));

        $html = $this->sandboxGet(route('sandbox.home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Sandbox districts', $html);
        $this->assertStringNotContainsString('under District', $html);
        $this->sandboxPost(route('sandbox.district'), ['district' => Second::SLUG])->assertNotFound();
    }

    public function test_the_second_districts_employee_pays_its_merchants_on_both_channels_and_the_merchant_sees_them(): void
    {
        $this->startSandbox();
        $this->chooseSecond();
        $cafe = $this->merchant('Kettlewhistle Café');
        $paper = $this->merchant('Mapleknot Paper Goods');
        $latte = $this->insideSandbox(fn () => $cafe->products()->where('name', 'Oat latte')->firstOrFail());

        // Order to go from the menu: an oat latte, prepared food, 10% tax.
        $this->switchRole('employee');
        $this->sandboxGet(route('employee.wallet'))->assertOk()->assertSee('Kettlewhistle Café')->assertDontSee('Farragut Grind');
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $cafe->id, 'items' => [$latte->id => 1]])->assertSessionHasNoErrors();
        $sale = $this->insideSandbox(fn () => Redemption::orderByDesc('id')->firstOrFail());
        $this->assertSame([$cafe->id, Redemption::CHANNEL_TO_GO, Redemption::STATUS_APPROVED], [$sale->merchant_id, $sale->channel, $sale->status]);

        $this->switchRole('merchant');
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee('Viewing as Kettlewhistle Café')->assertSee('1× Oat latte')
            ->assertSee(Money::format($sale->amount_cents));

        // Pay in person at the paper shop with a pay code; its merchant confirms it.
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.pay-code.store'), ['pay_merchant_id' => $paper->id, 'amount' => '6.42'])->assertSessionHasNoErrors();
        $code = $this->insideSandbox(fn () => PayCode::orderByDesc('id')->firstOrFail());
        $this->sandboxPost(route('sandbox.role'), ['role' => 'merchant', 'merchant_id' => $paper->id])->assertRedirect(route('merchant.dashboard'));
        $this->sandboxPost(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertSessionHasNoErrors();
        $this->sandboxPost(route('merchant.pay-code.confirm', $code->id))->assertRedirect(route('merchant.dashboard').'#take-payment');
        $sale = $this->insideSandbox(fn () => Redemption::orderByDesc('id')->firstOrFail());
        $this->assertSame([$paper->id, Redemption::CHANNEL_IN_PERSON, 642], [$sale->merchant_id, $sale->channel, $sale->amount_cents]);
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee('Viewing as Mapleknot Paper Goods')->assertSee('$6.42');

        // The sale pop-up answers for the merchant being viewed.
        $orders = $this->sandboxGet(route('merchant.orders.new', ['after' => 0]))->assertOk()->json();
        $this->assertSame('Mapleknot Paper Goods', $orders['merchant']);
    }

    public function test_paying_the_other_districts_merchant_is_refused_and_nothing_is_charged(): void
    {
        $this->startSandbox();
        $this->chooseSecond();
        $this->switchRole('employee');
        $grind = $this->merchant('Farragut Grind');
        $counts = fn () => $this->insideSandbox(fn () => [Redemption::count(), CreditLedgerEntry::count(), PayCode::count()]);
        $before = $counts();
        $refusal = str_replace(':district', 'Larkspur Row BID', DistrictRules::NOT_REDEEMABLE);

        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $grind->id, 'amount' => '5.00'])->assertSessionHasErrors(['merchant_id' => $refusal]);
        $this->sandboxPost(route('employee.pay-code.store'), ['pay_merchant_id' => $grind->id, 'amount' => '5.00'])->assertSessionHasErrorsIn('payCode', ['pay_merchant_id' => $refusal]);

        $this->assertSame($before, $counts(), 'Nothing written');
        // And the other way: the Golden Triangle's employee can't pay a Larkspur Row merchant.
        $this->sandboxPost(route('sandbox.district'), ['district' => 'golden-triangle']);
        $cafe = $this->merchant('Kettlewhistle Café');
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $cafe->id, 'amount' => '5.00'])->assertSessionHasErrors('merchant_id');
        $this->assertSame($before, $counts());
    }

    public function test_change_merchant_lists_only_the_current_districts_merchants(): void
    {
        $this->startSandbox();
        $this->chooseSecond();
        $this->switchRole('merchant');
        $html = $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee('Change merchant')->getContent();
        foreach (Second::merchantNames() as $name) {
            $this->assertStringContainsString(e($name).' <span class="text-sm text-muted">', $html);
        }
        foreach (array_column(DatabaseSeeder::DEMO_MERCHANTS, 0) as $name) {
            $this->assertStringNotContainsString(e($name), $html);
        }

        // A Golden Triangle merchant can't be picked from here.
        $grind = $this->merchant('Farragut Grind');
        $this->sandboxPost(route('sandbox.role'), ['role' => 'merchant', 'merchant_id' => $grind->id])->assertNotFound();

        $this->sandboxPost(route('sandbox.district'), ['district' => 'golden-triangle']);
        $html = $this->sandboxGet(route('merchant.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Viewing as Farragut Grind', $html);
        foreach (Second::merchantNames() as $name) {
            $this->assertStringNotContainsString(e($name), $html);
        }
    }

    public function test_each_bid_admin_sees_only_its_own_district_on_every_bid_page(): void
    {
        $this->startSandbox();
        // A held payment in each district, so Fraud Review and Home have rows to leak.
        $this->holding();
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $this->merchant('Farragut Grind')->id, 'amount' => '61.00'])->assertSessionHasNoErrors();
        $this->chooseSecond();
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $this->merchant('Bramblecut Barbers')->id, 'amount' => '38.00'])->assertSessionHasNoErrors();
        $this->clearing();

        $pages = $this->bidPages();
        $this->assertContains(route('bid-admin.dashboard'), $pages);
        $this->assertContains(route('money'), $pages);

        $this->switchRole('bid_admin');
        $seen = '';
        foreach ($pages as $uri) {
            $html = $this->withoutDistrictChoice($this->sandboxGet($uri)->assertOk()->getContent());
            $seen .= $html;
            foreach ([...self::GOLDEN_ONLY, 'Golden Triangle'] as $name) {
                $this->assertStringNotContainsString($name, $html, "{$uri} as Larkspur Row's BID admin");
            }
        }
        $this->assertStringContainsString('Bramblecut Barbers', $seen, 'It sees its own held payment');
        // The sandbox's Apply to join places new shops in the demo district (step 9 changes that): said, not offered.
        $this->sandboxGet(route('bid-admin.applications'))->assertOk()->assertDontSee('data-sandbox-apply>', false)
            ->assertSee('In the sandbox, new shops join Golden Triangle BID only.');
        $this->assertStringContainsString('Larkspur Row BID', $seen);

        $this->sandboxPost(route('sandbox.district'), ['district' => 'golden-triangle']);
        $seen = '';
        foreach ($pages as $uri) {
            $html = $this->withoutDistrictChoice($this->sandboxGet($uri)->assertOk()->getContent());
            $seen .= $html;
            foreach ([...Second::merchantNames(), Second::EMPLOYER, 'Larkspur'] as $name) {
                $this->assertStringNotContainsString(e($name), $html, "{$uri} as the Golden Triangle's BID admin");
            }
        }
        $this->assertStringContainsString('Farragut Grind', $seen);
    }

    /** The sandbox bar's district buttons name both districts on every page, by design. */
    private function withoutDistrictChoice(string $html): string
    {
        $out = preg_replace('#<nav aria-label="Sandbox districts".*?</nav>#s', '', $html, 1, $count);
        $this->assertSame(1, $count, 'The district choice is on the page');

        // And the applications page says where the sandbox's new shops join (step 9 changes that).
        return preg_replace('#<p[^>]*data-sandbox-apply-elsewhere>.*?</p>#s', '', $out);
    }

    /** Every parameterless BID admin GET a sandbox opens, plus Where the Money Is. @return list<string> */
    private function bidPages(): array
    {
        $pages = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if ($name === null || ! in_array('GET', $route->methods(), true) || $route->parameterNames() !== []
                || ! (str_starts_with($name, 'bid-admin.') || $name === 'money') || ! SandboxRoutes::allows($name)) {
                continue;
            }
            if (str_ends_with($route->uri(), '.csv')) {
                continue;
            }
            $pages[] = route($name);
        }

        return $pages;
    }
}
