<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Support\MerchantGroups;
use App\Support\PaymentsInShort;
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

    /** Explore says it in a line each, with a link to the full story in the Wallet (ADR 0066 addendum). */
    public function test_a_waiting_payment_and_then_its_decision_show_on_explore_and_the_wallet(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $pay = fn (int $cents) => app(RedemptionService::class)->redeem($this->jordan, $this->shop('Farragut Grind'), $cents);
        $lines = function (): array {
            preg_match_all('~<a href="[^"]*/wallet#(waiting|decided)-heading" data-\1-in-short[^>]*>([^<]*)</a>~', $this->get('/explore')->assertOk()->getContent(), $found);

            return array_combine($found[1], $found[2]);
        };
        $this->assertSame([], $lines());
        $this->get('/explore')->assertDontSee('data-payments-in-short', false);

        $first = $pay(850);
        $this->assertSame(['waiting' => '1 payment waiting · $8.50'], $lines());
        $this->get('/explore')->assertDontSee('is set aside');
        $this->get('/wallet')->assertOk()->assertSee('data-waiting="'.$first->id.'"', false)->assertSee('$8.50 of your credits is set aside')->assertSee('id="waiting-heading"', false);

        $second = $pay(425);
        $this->assertSame(['waiting' => '2 payments waiting · $12.75'], $lines());

        $admin = $this->signIn(Role::BidAdmin);
        app(RedemptionReviewService::class)->deny($first->fresh(), $admin, 'Example reason.', DenialReason::cases()[0]);
        $this->signIn(Role::Employee);
        $this->assertSame(['waiting' => '1 payment waiting · $4.25', 'decided' => '1 payment not approved · $8.50'], $lines());

        app(RedemptionReviewService::class)->approve($second->fresh(), $admin, 'Example reason.');
        $this->signIn(Role::Employee);
        $this->assertSame(['decided' => '1 approved, 1 not approved · See both'], $lines());
        $this->get('/wallet')->assertOk()->assertSee('id="decided-heading"', false)->assertSee('Farragut Grind, $4.25: Approved.')->assertSee('Farragut Grind, $8.50: Not approved.')->assertDontSee('data-waiting="', false);

        $this->travel(8)->days();
        $this->assertSame([], $lines());
    }

    /** Every outcome is named, in the same words as everywhere else, whichever way it went. */
    public function test_the_short_line_names_every_outcome(): void
    {
        $line = fn (string ...$headings) => PaymentsInShort::decided(collect($headings)->map(fn (string $h) => ['heading' => $h, 'cents' => 650]));
        $this->assertNull($line());
        $this->assertSame('1 payment approved · $6.50', $line('Approved'));
        $this->assertSame('1 payment not approved · $6.50', $line('Not approved'));
        $this->assertSame('1 payment cancelled · $6.50', $line('Cancelled'));
        $this->assertSame('2 payments not approved · See both', $line('Not approved', 'Not approved'));
        $this->assertSame('1 not approved, 2 approved · See all', $line('Not approved', 'Approved', 'Approved'));
        $this->assertSame('1 approved, 1 not approved, 1 cancelled', $line('Approved', 'Not approved', 'Cancelled'));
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
