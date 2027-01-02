<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\RedemptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SendsEmail;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** The resident's wallet (ADR 0062): the employee's, in a resident's words, with a panel only they see. */
class ResidentWalletTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase, SendsEmail;

    private Employer $building;

    /** @var array<int, array{User, Employee}> */
    private array $residents;

    /** @var array<int, Merchant> */
    private array $shops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 17:00:00');
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->building = $this->makeBuilding('Example House', $this->inTheDistrict()['district_id'], 2);
        $this->shops = array_map(fn (int $i) => Merchant::create(['name' => "Example Shop {$i}", 'category' => 'cafe', 'address' => "{$i} Test St NW", ...$this->inTheDistrict()]), [1, 2, 3]);
        app(CreditLedger::class)->purchase($this->building, 100000, 'TEST-1');
        $this->residents = $this->building->employees->map(function (Employee $person) {
            $login = User::factory()->withoutMembership()->create();
            OrganizationMembership::ensure($login, Role::Employee, $this->building);
            $person->update(['user_id' => $login->id]);
            app(CreditLedger::class)->allocate($this->building, $person, 10000);

            return [$login, $person];
        })->all();
    }

    private function pay(int $who, int $shop, int $cents): Redemption
    {
        return app(RedemptionService::class)->redeem($this->residents[$who][1]->fresh(), $this->shops[$shop], $cents);
    }

    private function panel(int $who): string
    {
        $html = $this->actingAsWithoutMembership($this->residents[$who][0])->get('/wallet')->assertOk()->getContent();
        $this->assertSame([], AccessibilityAudit::problems($html));
        $this->assertSame(1, preg_match('~data-own-month.*?</section>~s', $html, $panel));

        return (string) preg_replace('/\s+/', ' ', strip_tags($panel[0]));
    }

    public function test_the_panel_is_this_month_and_every_shop_ever_and_only_their_own(): void
    {
        $this->pay(0, 0, 700);
        $this->travelTo('2026-12-03 17:00:00');
        $this->assertStringContainsString('Spent this month $0.00 Shops you\'ve tried 1 0 this month', $this->panel(0));
        $this->pay(0, 1, 1250);
        $this->pay(0, 1, 500);
        $this->pay(1, 2, 999);

        $this->assertStringContainsString('Your December Spent this month $17.50 Shops you\'ve tried 2 1 this month', $this->panel(0));
        $this->assertStringContainsString('Spent this month $9.99 Shops you\'ve tried 1 1 this month', $this->panel(1));
    }

    public function test_a_payment_that_waits_is_not_counted_until_it_clears(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $this->pay(0, 0, 700);
        $this->assertStringContainsString('Spent this month $0.00 Shops you\'ve tried 0', $this->panel(0));
    }

    public function test_nothing_else_reads_one_persons_spending(): void
    {
        $readers = collect(File::allFiles(app_path()))->concat(File::allFiles(resource_path('views')))->filter(fn ($file) => preg_match('/ownSpending\(|ResidentMonth/', $file->getContents()) === 1)
            ->map(fn ($file) => $file->getFilename())->sort()->values()->all();
        $this->assertSame(['EmployeeWalletController.php', 'Measures.php', 'ResidentMonth.php'], $readers);
    }

    public function test_a_residents_pages_have_their_own_words_and_address(): void
    {
        $this->actingAsWithoutMembership($this->residents[0][0]);
        $shop = '/shops/'.$this->shops[0]->id;
        // Our AI's name for a payment and the notice about it aside, nobody here is an employee.
        $this->emailOn();
        foreach (['/explore', $shop, '/pay', '/wallet', '/account', '/account/credits', '/account/data', '/account/sign-in-email'] as $uri) {
            $html = $this->get($uri)->assertOk()->assertSee('Spend where you live.')->assertDontSee('Spend where you work.')->getContent();
            $main = substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'));
            $words = html_entity_decode(strip_tags((string) preg_replace('~<script.*?</script>~s', '', $main)), ENT_QUOTES);
            foreach (['your employer', 'your HR', 'staff number', 'your job', 'work address', 'change jobs'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $words, "{$uri} says \"{$word}\"");
            }
        }
    }

    public function test_an_employees_wallet_has_no_panel_and_keeps_its_address(): void
    {
        $login = User::factory()->withoutMembership()->create();
        $employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 1000, 'district_id' => $this->building->district_id]);
        OrganizationMembership::ensure($login, Role::Employee, $employer);
        Employee::create(['employer_id' => $employer->id, 'display_name' => 'Test Worker', 'user_id' => $login->id]);
        $this->actingAsWithoutMembership($login)->get('/wallet')->assertOk()->assertDontSee('data-own-month', false)->assertSee('Spend where you work.');
        $this->get('/explore')->assertOk()->assertDontSee('data-own-month', false)->assertSee('Spend where you work.');
    }
}
