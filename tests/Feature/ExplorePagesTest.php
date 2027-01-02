<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Support\MerchantGroups;
use App\Support\PlacesToSpend;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** Explore, a shop's page, Pay and the Wallet (ADR 0066). */
class ExplorePagesTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private Employee $jordan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->jordan = $this->signIn(Role::Employee)->employee()->first();
    }

    private function shop(string $name): Merchant
    {
        return Merchant::where('name', $name)->firstOrFail();
    }

    private function part(string $html, string $marker, string $end = '</nav>'): string
    {
        return str_contains($html, $marker) ? str($html)->after($marker)->before($end)->toString() : '';
    }

    public function test_signing_in_opens_explore_with_the_three_tabs_and_the_balance_on_every_page(): void
    {
        $this->get('/dashboard')->assertRedirect(route('explore'));
        $balance = '$'.number_format($this->jordan->balanceCents() / 100, 2);
        foreach (['/explore' => 'Explore', '/shops/'.$this->shop('Farragut Grind')->id => 'Explore', '/pay' => 'Pay', '/wallet' => 'Wallet'] as $page => $tab) {
            $html = $this->get($page)->assertOk()->getContent();
            $this->assertStringContainsString($balance, strip_tags(str($html)->after('data-bar-balance')->before('</p>')->toString()), $page);
            $tabs = str($html)->afterLast('<nav aria-label="App"')->before('</nav>')->toString();
            $this->assertSame(['Explore', 'Pay', 'Wallet'], array_values(array_filter(array_map('trim', explode("\n", strip_tags($tabs))), fn ($t) => preg_match('/^[A-Z][a-z]+$/', $t))), $page);
            $this->assertMatchesRegularExpression('~aria-current="page"[^>]*>(?:(?!</a>).)*'.$tab.'\s*</a>~s', $tabs, $page);
        }
    }

    public function test_pay_again_and_new_to_you_come_from_their_own_payments_only(): void
    {
        $paid = $this->jordan->redemptions()->whereIn('status', ['approved', 'under_review'])->distinct()->pluck('merchant_id');
        $never = Merchant::whereNotIn('id', $paid)->pluck('name')->all();
        $this->assertSame(['K Street Cuts'], $never, 'the seed has one shop Jordan never paid');

        $html = $this->get('/explore')->getContent();
        $this->assertStringContainsString('K Street Cuts', $this->part($html, 'data-new-to-you'));
        $this->assertStringNotContainsString('Farragut Grind', $this->part($html, 'data-new-to-you'));

        // Somebody else's payment there changes nothing. Jordan's own does.
        $other = Employee::where('employer_id', $this->jordan->employer_id)->where('id', '!=', $this->jordan->id)->get()->first(fn ($e) => $e->balanceCents() >= 500);
        app(RedemptionService::class)->redeem($other, $this->shop('K Street Cuts'), 300);
        $this->assertStringContainsString('K Street Cuts', $this->part($this->get('/explore')->getContent(), 'data-new-to-you'));
        app(RedemptionService::class)->redeem($this->jordan, $this->shop('K Street Cuts'), 300);
        $html = $this->get('/explore')->getContent();
        $this->assertSame('', $this->part($html, 'data-new-to-you'), 'Nothing new left, so no heading either');
        $this->assertStringContainsString('K Street Cuts', $this->part($html, 'data-pay-again'));
    }

    public function test_someone_who_never_paid_sees_the_list_without_either(): void
    {
        $new = Employee::create(['employer_id' => $this->jordan->employer_id, 'display_name' => 'Test Person']);
        $places = PlacesToSpend::of($new);
        $this->assertCount(8, $places->all);
        $this->assertCount(0, $places->payAgain());
        $this->assertCount(0, $places->newToYou(), 'All of them are new: the list says it');
    }

    /** The page says "No shop can pay to be higher", and the order reads nothing but the kind, the name and the id. */
    public function test_the_order_said_is_the_order_used(): void
    {
        $order = PlacesToSpend::of($this->jordan)->all->pluck('name')->all();
        DB::table('merchants')->where('name', 'Triangle Stems')->update(['stripe_account_id' => 'acct_example', 'created_at' => '2020-01-01', 'updated_at' => now()]);
        app(RedemptionService::class)->redeem($this->jordan, $this->shop('Triangle Stems'), 300);
        $this->assertSame($order, PlacesToSpend::of($this->jordan)->all->pluck('name')->all());
        foreach (['/explore', '/pay'] as $page) {
            $this->get($page)->assertSee('Kinds of shop take turns, then A to Z. No shop can pay to be higher.');
        }
        $this->assertSame(array_values(MerchantGroups::GROUPS), array_values(PlacesToSpend::of($this->jordan)->groups()->all()));
    }

    public function test_a_waiting_payment_and_then_its_decision_show_on_explore_and_the_wallet(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $payment = app(RedemptionService::class)->redeem($this->jordan, $this->shop('Farragut Grind'), 850);
        foreach (['/explore', '/wallet'] as $page) {
            $this->get($page)->assertOk()->assertSee('data-waiting="'.$payment->id.'"', false)->assertSee('$8.50 of your credits is set aside')->assertDontSee('Farragut Grind, $8.50: Approved.');
        }

        app(RedemptionReviewService::class)->approve($payment->fresh(), $this->signIn(Role::BidAdmin), 'Example reason.');
        $this->signIn(Role::Employee);
        foreach (['/explore', '/wallet'] as $page) {
            $this->get($page)->assertOk()->assertSee('data-decided-recently', false)->assertSee('Farragut Grind, $8.50: Approved.')->assertDontSee('data-waiting="'.$payment->id.'"', false);
        }
        $this->travel(8)->days();
        $this->get('/explore')->assertOk()->assertDontSee('data-decided-recently', false);
    }

    public function test_every_shop_they_cant_use_gives_the_same_page(): void
    {
        $shop = $this->shop('Triangle Stems');
        $page = fn (int $id) => preg_replace(['/nonce="[^"]+"/', '/content="[A-Za-z0-9]{40}"/', '/value="[^"]{20,}"/', '/data-(after|decisions)[a-z-]*="[^"]*"/'], '', $this->get('/shops/'.$id)->assertNotFound()->getContent());
        $made_up = $page(999999);
        $this->assertStringContainsString("This shop isn't available", $made_up);

        foreach ([['live_at' => null], ['suspended_at' => now()], ['left_at' => now()], ['district_id' => null], ['is_demo' => false]] as $change) {
            $was = array_intersect_key($shop->getAttributes(), $change);
            DB::table('merchants')->where('id', $shop->id)->update($change);
            $this->assertSame($made_up, $page($shop->id), json_encode($change));
            $this->get('/explore')->assertOk()->assertDontSee('Triangle Stems');
            DB::table('merchants')->where('id', $shop->id)->update($was);
        }
        $this->get('/shops/'.$shop->id)->assertOk();
    }

    /** HR, a shop and the BID can't open these pages, so they can't see what someone sees on them. */
    public function test_nobody_else_can_open_them(): void
    {
        foreach ([Role::EmployerAdmin, Role::Merchant, Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $this->signIn($role);
            foreach (['/explore', '/pay', '/wallet', '/employee', '/shops/'.$this->shop('Farragut Grind')->id] as $page) {
                $this->get($page)->assertForbidden();
            }
        }
    }

    /** A payment by someone else is never shown, whatever the session or the address says. */
    public function test_pay_shows_only_their_own_payment(): void
    {
        $theirs = Redemption::where('employee_id', '!=', $this->jordan->id)->latest('id')->firstOrFail();
        $this->withSession(['redemption_id' => $theirs->id])->get('/pay')->assertOk()->assertDontSee('confirmation-heading', false);
    }

    /** Looking at a shop is never an input to either AI, and neither page text nor "new to you" is. */
    public function test_nothing_here_reaches_the_ai_or_the_shop(): void
    {
        foreach (['ExploreController', 'ShopPageController', 'PayController'] as $name) {
            $code = File::get(app_path("Http/Controllers/Employee/{$name}.php"));
            foreach (['ClaudeClient', 'SignalCalculator', '->save(', '::create(', 'Log::'] as $never) {
                $this->assertStringNotContainsString($never, $code);
            }
        }
        $users = collect(File::allFiles(app_path()))->filter(fn ($f) => str_contains($f->getContents(), 'PlacesToSpend'))->map(fn ($f) => $f->getFilename())->sort()->values()->all();
        $this->assertSame(['ExploreController.php', 'PayController.php', 'PlacesToSpend.php', 'ShopPageController.php'], $users);
    }
}
