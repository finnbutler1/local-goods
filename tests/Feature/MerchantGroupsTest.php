<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\Fraud\SignalCalculator;
use App\Services\Sandbox\SandboxMerchant;
use App\Services\Sandbox\SandboxRoutes;
use App\Support\MerchantGroups;
use App\Support\PlacesToSpend;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesFakeStripe;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Merchants are shown in four groups (Food & drink, Shops, Services, Health &
 * fitness) and listed taking turns through them, so shops and services sit
 * near the top. Display only: the stored category, and what Redemption Fraud
 * Detection receives, are unchanged.
 */
class MerchantGroupsTest extends TestCase
{
    use RefreshDatabase, UsesFakeStripe, UsesSandboxes;

    /** The seeded demo merchants, taking turns: food, shops, services, fitness, then round again. */
    private const ORDER = [
        'Connecticut Noodle Bar',
        'Page & Quill Books',
        'K Street Cuts',
        'Lafayette Cycle Studio',
        'Farragut Grind',
        'Triangle Stems',
        'Press Room Deli',
        'Seventeenth Street Kitchen',
    ];

    public function test_every_category_merchants_can_have_is_in_a_group(): void
    {
        foreach (array_keys(MerchantApplication::CATEGORIES) as $category) {
            $this->assertArrayHasKey($category, MerchantGroups::OF_CATEGORY, "{$category} has no group");
            $this->assertArrayHasKey(MerchantGroups::OF_CATEGORY[$category], MerchantGroups::GROUPS);
        }
        foreach (DatabaseSeeder::DEMO_MERCHANTS as [$name, $category]) {
            $this->assertArrayHasKey($category, MerchantGroups::OF_CATEGORY, "{$name} has no group");
        }
        $this->assertSame('Services', MerchantGroups::labelFor('salon'));
        $this->assertSame('Food & drink', MerchantGroups::labelFor('cafe'));
        $this->assertSame('Health & fitness', MerchantGroups::labelFor('fitness'));
        $this->assertSame('Shops', MerchantGroups::labelFor('retail'));
    }

    public function test_the_seeded_merchants_take_turns_through_the_groups(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(count(DatabaseSeeder::DEMO_MERCHANTS), count(self::ORDER));
        $this->assertSame(self::ORDER, MerchantGroups::ordered(Merchant::orderBy('id')->get())->pluck('name')->all());
        // The order doesn't depend on how the rows came in.
        $this->assertSame(self::ORDER, MerchantGroups::ordered(Merchant::orderByDesc('id')->get())->pluck('name')->all());
    }

    public function test_the_wallet_and_the_district_map_list_in_that_order_with_group_labels(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
        $this->signIn(Role::Employee);

        // Explore's list, and both lists on Pay, in the one order the page says.
        $html = $this->get('/explore')->assertOk()->assertSee(PlacesToSpend::ORDER)->getContent();
        $browse = str($html)->after('id="browse"')->toString();
        $link = '/stretched-link">([^<]+)<\/a>/';
        $this->assertSame(self::ORDER, $this->namesInOrder($browse, $link));
        $pay = $this->get('/pay')->assertOk()->assertSee(PlacesToSpend::ORDER)->getContent();
        $this->assertSame([...self::ORDER, ...self::ORDER], $this->namesInOrder($pay, $link));
        foreach (Merchant::all() as $merchant) {
            $this->assertStringContainsString('<span data-merchant-group>'.e($merchant->groupLabel()).'</span> · '.e($merchant->address), $browse);
        }
        $this->assertStringContainsString('<p role="status" data-shop-count', $browse);
        $this->assertStringContainsString('8 places', strip_tags(str($browse)->after('data-shop-count')->before('</p>')->toString()));

        $district = $this->get('/district')->assertOk()->getContent();
        $list = str($district)->after('id="merchants-heading"')->toString();
        $this->assertSame(self::ORDER, $this->namesInOrder($list, '/<p class="font-bold">([^<]+)<\/p>/'));
    }

    public function test_the_group_filter_and_search(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
        $this->signIn(Role::Employee);

        $chips = str($this->get('/explore')->getContent())->after('aria-label="Filter by kind of business"')->before('</ul>')->toString();
        $this->assertSame(['All', 'Food & drink', 'Shops', 'Services', 'Health & fitness'], $this->namesInOrder($chips, '/>([^<>]+)<\/a>/'));

        // Without JavaScript a kind is a link: the rest of the list is there, hidden.
        $shown = function (string $group): array {
            $html = $this->get('/explore?group='.$group)->assertOk()->getContent();
            preg_match_all('/<li id="merchant-\d+"([^>]*)>\s*<h3><a [^>]*>([^<]+)</', $html, $rows, PREG_SET_ORDER);
            $this->assertCount(8, $rows);

            return [trim(strip_tags('<p'.str($html)->after('data-shop-count')->before('</p>'))), collect($rows)->reject(fn ($r) => preg_match('/\shidden\s/', $r[1]))->map(fn ($r) => html_entity_decode($r[2]))->values()->all()];
        };
        $this->assertSame(['1 place in Services', ['K Street Cuts']], $shown('services'));
        $this->assertSame(['2 places in Shops', ['Page & Quill Books', 'Triangle Stems']], $shown('shops'));
        // An unknown group is ignored, not an error.
        $this->assertSame(['8 places', self::ORDER], $shown('nonsense'));
        // A search runs in the browser (explore.spec.mjs). Every row carries the words it looks in, its kind's name too.
        $this->get('/explore')->assertSee('data-words="triangle stems retail shops ', false);
    }

    public function test_groups_never_reach_redemption_fraud_detection(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = Employee::orderBy('id')->firstOrFail();
        $salon = Merchant::where('name', 'K Street Cuts')->firstOrFail();

        $signals = app(SignalCalculator::class)->calculate($employee, $salon, 4200);

        $this->assertSame('salon', $signals['merchant_category']);
        $this->assertSame('salon', $salon->fresh()->category, 'the stored category is unchanged');
        $this->assertStringNotContainsString('Services', json_encode($signals));
        $this->assertStringNotContainsString('MerchantGroups', (string) file_get_contents(app_path('Services/Fraud/SignalCalculator.php')));
    }

    public function test_sandbox_change_merchant_lists_every_group_in_turn(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();

        $names = $this->insideSandbox(fn () => app(SandboxMerchant::class)->pickable()->pluck('name')->all());
        $this->assertSame(self::ORDER, $names);

        $this->switchRole('merchant');
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()
            ->assertSee('Change merchant')
            ->assertSeeInOrder(array_map(fn ($n) => e($n).' <span class="text-sm text-muted">· ', self::ORDER), false)
            ->assertSee('K Street Cuts <span class="text-sm text-muted">· Services</span>', false);
    }

    public function test_in_the_sandbox_an_employee_pays_a_salon_and_a_florist_and_each_sees_the_sale(): void
    {
        $this->setUpSandboxes();
        $this->fakeStripe();
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(fn () => json_encode(
            ['risk_score' => 10, 'decision' => 'clear', 'explanation' => 'Looks like a normal purchase.'])));
        $this->startSandbox();
        $employeeId = $this->insideSandbox(fn () => Employee::whereHas('user', fn ($q) => $q->where('email', SandboxRoutes::email('employee')))->value('id'));
        $this->sandboxPost(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '100', 'employee_id' => $employeeId])
            ->assertSessionHasNoErrors();
        [$salon, $cut, $florist] = $this->insideSandbox(function () {
            $salon = Merchant::where('name', 'K Street Cuts')->firstOrFail();

            return [$salon, $salon->products()->where('name', 'Classic cut')->firstOrFail(), Merchant::where('name', 'Triangle Stems')->firstOrFail()];
        });

        // Order to go: a haircut from the menu (salon services are not taxed: $42.00).
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $salon->id, 'items' => [$cut->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame(4200, (int) $this->insideSandbox(fn () => Redemption::orderByDesc('id')->value('amount_cents')));
        $this->sandboxPost(route('sandbox.role'), ['role' => 'merchant', 'merchant_id' => $salon->id])->assertRedirect(route('merchant.dashboard'));
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee('Viewing as K Street Cuts')->assertSee('1× Classic cut')->assertSee('$42.00');

        // Pay in person at the florist with a pay code.
        $this->switchRole('employee');
        $this->sandboxPost(route('employee.pay-code.store'), ['pay_merchant_id' => $florist->id, 'amount' => '6.89'])->assertSessionHasNoErrors();
        $code = $this->insideSandbox(fn () => PayCode::orderByDesc('id')->firstOrFail());
        $this->sandboxPost(route('sandbox.role'), ['role' => 'merchant', 'merchant_id' => $florist->id])->assertRedirect(route('merchant.dashboard'));
        $this->sandboxPost(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertSessionHasNoErrors();
        $this->sandboxPost(route('merchant.pay-code.confirm', $code->id))->assertRedirect(route('merchant.dashboard').'#take-payment');
        $sale = $this->insideSandbox(fn () => Redemption::orderByDesc('id')->firstOrFail());
        $this->assertSame([$florist->id, Redemption::CHANNEL_IN_PERSON, 689], [$sale->merchant_id, $sale->channel, $sale->amount_cents]);
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee('Viewing as Triangle Stems')->assertSee('$6.89');
    }

    /** @return list<string> */
    private function namesInOrder(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $m);

        return array_map(fn ($n) => html_entity_decode(trim($n), ENT_QUOTES), $m[1]);
    }
}
