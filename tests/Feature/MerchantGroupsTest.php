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

        $wallet = $this->get('/employee')->assertOk();
        $html = $wallet->getContent();
        // The Order to go picker, the Pay in person picker, the map's list and the merchant list.
        $wallet->assertSeeInOrder(array_map(fn ($n) => e($n).' ('.e(Merchant::where('name', $n)->firstOrFail()->groupLabel()).')', self::ORDER), false);
        $this->assertSame(2, substr_count($html, '>K Street Cuts (Services)</option>'));
        $browse = str($html)->after('id="browse"')->toString();
        $this->assertSame(self::ORDER, $this->namesInOrder($browse, '/<p class="text-\[1\.0625rem\] font-extrabold">([^<]+)<\/p>/'));
        foreach (Merchant::all() as $merchant) {
            $this->assertStringContainsString('<span data-merchant-group>'.e($merchant->groupLabel()).'</span> · '.e($merchant->address), $browse);
        }
        $this->assertStringContainsString('aria-label="Filter by kind of business"', $browse);
        $this->assertStringContainsString('<p role="status" data-merchant-count', $browse);
        $this->assertStringContainsString('8 merchants', strip_tags(str($browse)->after('data-merchant-count')->before('</p>')->toString()));

        $district = $this->get('/district')->assertOk()->getContent();
        $list = str($district)->after('id="merchants-heading"')->toString();
        $this->assertSame(self::ORDER, $this->namesInOrder($list, '/<p class="font-bold">([^<]+)<\/p>/'));
    }

    public function test_the_group_filter_and_search(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
        $this->signIn(Role::Employee);

        $chips = str($this->get('/employee')->getContent())->after('aria-label="Filter by kind of business"')->before('</ul>')->toString();
        $this->assertSame(['All', 'Food & drink', 'Shops', 'Services', 'Health & fitness'], $this->namesInOrder($chips, '/>([^<>]+)<\/a>/'));

        $this->get('/employee?group=services')->assertOk()
            ->assertSee('Redeem here<span class="sr-only"> at K Street Cuts', false)
            ->assertDontSee('Redeem here<span class="sr-only"> at Farragut Grind', false)
            ->assertSee('1 merchant in Services')
            ->assertSee('<input type="hidden" name="group" value="services">', false);

        $this->get('/employee?group=shops')->assertOk()
            ->assertSee('Redeem here<span class="sr-only"> at Page &amp; Quill Books', false)
            ->assertSee('Redeem here<span class="sr-only"> at Triangle Stems', false)
            ->assertDontSee('Redeem here<span class="sr-only"> at K Street Cuts', false)
            ->assertSee('2 merchants in Shops');

        // Searching a group's name finds its merchants.
        $this->get('/employee?q=shops')->assertOk()
            ->assertSee('Redeem here<span class="sr-only"> at Triangle Stems', false)
            ->assertDontSee('Redeem here<span class="sr-only"> at Connecticut Noodle Bar', false);

        // An unknown group is ignored, not an error.
        $this->get('/employee?group=nonsense')->assertOk()->assertSee('8 merchants');

        $this->get('/employee?group=fitness&q=pizza')->assertOk()->assertSee('No merchants match &quot;pizza&quot; in Health &amp; fitness', false);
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
