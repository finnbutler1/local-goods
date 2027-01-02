<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionService;
use App\Support\ViewAs;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SweepsPages;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Opens every page signed out, as every role and as a judge viewing as each
 * role, and runs the static checks in Tests\Support\AccessibilityAudit
 * (labels, alt text, names, ids, landmarks). What a test can't judge is
 * listed in docs/accessibility.md.
 */
class AccessibilityTest extends TestCase
{
    use DuringJudging, RefreshDatabase;
    use SweepsPages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        // A held redemption, so the fraud review queue shows its approve/deny forms.
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $merchant = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        app(RedemptionService::class)->redeem(Employee::orderBy('id')->skip(1)->firstOrFail(), $merchant, 500);
    }

    /** @param array<string, list<string>> $found */
    private function assertNoProblems(array $found): void
    {
        $report = collect($found)->map(fn ($problems, $where) => "{$where}:\n  - ".implode("\n  - ", array_unique($problems)))->implode("\n");
        $this->assertSame([], $found, "Accessibility problems:\n{$report}");
    }

    public function test_every_page_passes_the_static_checks_for_every_role(): void
    {
        $found = [];
        $checked = $this->sweepPages(function (string $html, string $where) use (&$found) {
            if ($problems = AccessibilityAudit::problems($html)) {
                $found[$where] = $problems;
            }
        });

        $this->assertGreaterThan(25, $checked, 'Too few pages were checked.');
        $this->assertNoProblems($found);
    }

    public function test_every_view_as_page_passes_the_static_checks(): void
    {
        $judge = $this->signIn(Role::Judge);
        $found = [];

        foreach (ViewAs::ROLES as $role) {
            $html = $this->actingAs($judge)->followingRedirects()->get(route('judge.view-as', $role->value))->assertOk()->getContent();
            if ($problems = AccessibilityAudit::problems($html)) {
                $found["view as {$role->value}"] = $problems;
            }
        }

        $this->assertNoProblems($found);
    }

    public function test_pages_with_a_parameter_in_their_address_pass_the_static_checks(): void
    {
        $found = array_filter([
            'reset password' => AccessibilityAudit::problems($this->get('/reset-password/some-token?email=someone@example.com')->assertOk()->getContent()),
            'old invite link' => AccessibilityAudit::problems($this->get('/invite/old-token')->getContent()),
            'adjudication case' => AccessibilityAudit::problems($this->actingAs($this->signIn(Role::Judge))->get('/adjudicate?n=1')->assertOk()->getContent()),
            'redeem from a menu' => AccessibilityAudit::problems($this->actingAs($this->signIn(Role::Employee))->get(route('shops.show', ['merchant' => Merchant::where('name', 'Farragut Grind')->value('id'), 'pay' => 'to-go']))->assertOk()->getContent()),
            'redeem, suspicious example' => AccessibilityAudit::problems($this->actingAs($this->signIn(Role::Employee))->followingRedirects()->get('/pay?suspicious=1')->assertOk()->getContent()),
            'pay in person, from a menu' => AccessibilityAudit::problems($this->actingAs($this->signIn(Role::Employee))->get(route('shops.show', ['merchant' => Merchant::where('name', 'Farragut Grind')->value('id'), 'pay' => 'in-person']))->assertOk()->getContent()),
            'pay in person, sample code for judges' => AccessibilityAudit::problems($this->actingAs($this->signIn(Role::Judge))->followingRedirects()->get(route('judge.view-as', 'employee'))->assertOk()->getContent()),
        ]);

        // A live pay code, on each page that shows it.
        $employee = $this->signIn(Role::Employee);
        $this->actingAs($employee)->post('/employee/pay-code', ['pay_merchant_id' => Merchant::where('name', 'Farragut Grind')->value('id'), 'amount' => '5'])->assertRedirect();
        foreach (['/explore', '/pay', '/shops/'.Merchant::where('name', 'Farragut Grind')->value('id')] as $page) {
            $found += array_filter(['pay code screen on '.$page => AccessibilityAudit::problems($this->actingAs($employee)->get($page)->assertOk()->assertSee('data-pay-code', false)->getContent())]);
        }
        $found += array_filter(['a shop that isn\'t available' => AccessibilityAudit::problems($this->get('/shops/999999')->assertNotFound()->getContent())]);

        // The cashier's review card for that code.
        $merchant = $this->signIn(Role::Merchant);
        $this->actingAs($merchant)->post('/merchant/pay-code', ['pay_code' => PayCode::latest('id')->firstOrFail()->code])->assertSessionHasNoErrors();
        $found += array_filter(['pay code review' => AccessibilityAudit::problems($this->actingAs($merchant)->get('/merchant')->assertOk()->assertSee('Confirm payment')->getContent())]);

        $this->assertNoProblems($found);
    }

    public function test_the_styleguide_passes_the_static_checks(): void
    {
        $this->app['env'] = 'local';

        $this->assertNoProblems(array_filter(['/styleguide' => AccessibilityAudit::problems($this->get('/styleguide')->assertOk()->getContent())]));
    }

    /** A shop is picked from a list of links, so there is no field to mark: the error is above the list and the summary leads to it. */
    public function test_an_order_with_no_shop_says_so_above_the_list(): void
    {
        $this->signIn(Role::Employee);
        foreach ([['/employee/redeem', ['merchant_id' => '', 'amount' => '5'], 'order-shops'], ['/employee/pay-code', ['pay_merchant_id' => '', 'amount' => '5'], 'pay-merchant']] as [$to, $data, $list]) {
            $html = $this->followingRedirects()->post($to, $data)->assertOk()->getContent();
            $this->assertStringContainsString('data-error-summary', $html);
            $this->assertStringContainsString('href="#'.$list.'"', $html);
            $this->assertStringContainsString('id="'.$list.'-error"', $html);
            $this->assertNoProblems(array_filter([$to => AccessibilityAudit::problems($html)]));
        }
    }

    /** @return array<string, array{0: ?Role, 1: string, 2: string, 3: string, 4: array<string, mixed>}> */
    public static function formsWithErrors(): array
    {
        return [
            'login, wrong password' => [null, '/login', 'post', '/login', ['email' => 'nobody@example.com', 'password' => 'wrong']],
            'buy credits, not a number' => [Role::EmployerAdmin, '/employer', 'post', '/employer/purchases', ['purchase_amount' => 'abc']],
            'give credits to one person, bad amount' => [Role::EmployerAdmin, '/employer', 'post', '/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'monthly', 'employee_id' => '', 'amount' => 'abc']],
            'give credits to several, nobody ticked' => [Role::EmployerAdmin, '/employer', 'post', '/employer/allocations', ['mode' => 'bulk', 'tax_cover' => 'employee', 'occasion' => 'monthly', 'recipients' => 'selected', 'amount' => '5']],
            'program setup, bad budget' => [Role::EmployerAdmin, '/employer', 'post', '/employer/program', ['monthly_budget' => 'abc', 'monthly_allowance' => '']],
            'redeem from a menu, bad quantity' => [Role::Employee, '/wallet', 'post', '/employee/redeem', ['merchant_id' => 'grind', 'items' => ['latte' => '99']]],
            'redeem from a menu, nothing picked' => [Role::Employee, '/wallet', 'post', '/employee/redeem', ['merchant_id' => 'grind', 'items' => ['latte' => '0']]],
            'pay code, bad amount' => [Role::Employee, '/wallet', 'post', '/employee/pay-code', ['pay_merchant_id' => 'grind', 'amount' => 'abc']],
            'pay code from a menu, nothing picked' => [Role::Employee, '/wallet', 'post', '/employee/pay-code', ['pay_merchant_id' => 'grind', 'items' => ['latte' => '0']]],
            'deny, no reason given' => [Role::BidAdmin, '/bid-admin', 'post', 'deny', ['reason' => '']],
            'menu, change a product badly' => [Role::Merchant, '/merchant/menu', 'post', 'menu-product', ['name' => '', 'price' => 'free']],
            'pay code at the counter, not valid' => [Role::Merchant, '/merchant', 'post', '/merchant/pay-code', ['pay_code' => 'ZZZZZZ']],
            'menu, add a product badly' => [Role::Merchant, '/merchant/menu', 'post', '/merchant/menu', ['name' => '', 'price' => '0']],
            'feedback, empty' => [Role::Employee, '/wallet', 'post', '/feedback', ['page_url' => 'http://localhost/employee']],
            'change password, wrong current one' => [Role::Employee, '/account', 'put', '/user/password', ['current_password' => 'wrong', 'password' => 'x', 'password_confirmation' => 'y']],
            'apply to join, empty' => [null, '/apply', 'post', '/apply', []],
            'merchant fee review, bad' => [Role::PlatformAdmin, '/bid-admin/fees', 'post', '/bid-admin/fees/review', ['percent' => 'abc', 'fixed' => 'x', 'reason' => '']],
            'payment limits review, bad' => [Role::PlatformAdmin, '/admin/payment-limits', 'post', '/admin/payment-limits/review', ['payment' => 'abc', 'daily' => 'x', 'reason' => '']],
            'partnership review, empty' => [Role::PlatformAdmin, '/bid-admin/partnership', 'post', '/bid-admin/partnership/review', ['reason' => '']],
            'district program settings, empty' => [Role::PlatformAdmin, '/bid-admin/program-fee', 'post', '/bid-admin/program-fee/district', ['reason' => '']],
            'changelog entry, empty' => [Role::PlatformAdmin, '/admin/changelog', 'post', '/admin/changelog', []],
            'forgot password, empty' => [null, '/forgot-password', 'post', '/forgot-password', []],
            'invite reviewer, empty' => [Role::PlatformAdmin, '/admin/reviewers', 'post', '/admin/reviewers', []],
        ];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('formsWithErrors')]
    public function test_a_form_sent_with_errors_ties_each_error_to_its_field(?Role $role, string $page, string $method, string $action, array $data): void
    {
        if ($role) {
            $this->actingAs($this->signIn($role));
        }
        if (($data['merchant_id'] ?? null) === 'grind') {
            $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
            $data = ['merchant_id' => $grind->id, 'items' => [$grind->products()->where('name', 'Latte')->value('id') => $data['items']['latte']]];
        }
        if (($data['pay_merchant_id'] ?? null) === 'grind') {
            $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
            $data['pay_merchant_id'] = $grind->id;
            if (isset($data['items'])) {
                $data['items'] = [$grind->products()->where('name', 'Latte')->value('id') => $data['items']['latte']];
            }
        }
        if ($action === 'menu-product') {
            $action = route('merchant.menu.update', Merchant::where('name', 'Farragut Grind')->firstOrFail()->products()->firstOrFail());
        }
        if ($action === 'deny') {
            $action = route('bid-admin.deny', Redemption::where('status', Redemption::STATUS_UNDER_REVIEW)->firstOrFail());
        }
        if ($action === '/forgot-password') {
            config(['mail.default' => 'ses']);   // the form exists only while email is on (ADR 0047 step 10); nothing is sent here
        }

        $html = $this->from($page)->followingRedirects()->{$method}($action, $data)->assertOk()->getContent();

        $this->assertStringContainsString('aria-invalid="true"', $html, 'No field is marked invalid.');
        $this->assertStringContainsString('data-error-summary', $html, 'The form shows an error but no summary.');
        $this->assertNoProblems(array_filter([$page => AccessibilityAudit::problems($html)]));
    }

    public function test_people_who_ask_for_less_motion_get_none(): void
    {
        $css = File::get(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\)\s*\{[^}]*animation-duration: 0\.01ms !important;[^}]*transition-duration: 0\.01ms !important;/s', $css);
        // Animations in views only run for people who haven't asked for less motion.
        foreach (File::allFiles(resource_path('views')) as $view) {
            preg_match_all('/(?<![\w:-])animate-\w+/', $view->getContents(), $m);
            $this->assertSame([], $m[0], "{$view->getRelativePathname()} animates without motion-safe:");
        }
    }

    public function test_every_form_that_posts_shows_it_is_working_and_cant_be_sent_twice(): void
    {
        // Log out is instant; the magic-link form submits itself before anyone sees it.
        $exempt = ["route('logout')", "route('judge-access.store')"];

        foreach (File::allFiles(resource_path('views')) as $view) {
            preg_match_all('/<form\b[^>]*method="POST"[^>]*>/', $view->getContents(), $forms);
            foreach ($forms[0] as $form) {
                if (collect($exempt)->contains(fn ($e) => str_contains($form, $e))) {
                    continue;
                }
                $this->assertMatchesRegularExpression('/data-busy="[^"]+"/', $form, "{$view->getRelativePathname()}: {$form}");
            }
        }
    }

    public function test_each_chart_has_a_summary_sentence_and_a_table(): void
    {
        foreach ([[Role::EmployerAdmin, '/employer', ['employees spent credits in the newest week shown']], [Role::BidAdmin, '/bid-admin/impact', ['this week', 'out of a peak of']]] as [$role, $page, $sentence]) {
            $this->actingAs($this->signIn($role))->get($page)->assertOk()
                // The bars themselves are hidden from screen readers…
                ->assertSee('items-end gap-1.5 border-b border-muted/40 sm:gap-3" aria-hidden="true"', false)
                // …so a sentence sums them up and a table has every number.
                ->assertSeeInOrder($sentence, false)
                ->assertSeeInOrder(['Show as a table', '<table', 'Week of'], false);
        }
    }
}
