<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Forms\CheckingController;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\FormSubmission;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Forms\FormKey;
use App\Services\Forms\FormResults;
use App\Services\Forms\FormSubmissions;
use App\Services\RedemptionReviewService;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\FillsRealForms;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** The rules of a form's one-time key (ADR 0052). Keys come only from the real pages. */
class FormKeyTest extends TestCase
{
    use FakesDcAddresses, FillsRealForms, MakesApplications, MakesCorrections, MakesEmployerApplications, SendsEmail, UsesFakeStripe;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SubmitsRealForms;

    private FakeClaudeClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeAi(FakeClaudeClient::verdict(5, 'clear'));
        app(CreditLedger::class)->purchase(Employer::orderBy('id')->firstOrFail(), 100000, 'EXAMPLE-1');
    }

    private function fakeAi(FakeClaudeClient $ai): void
    {
        $this->app->instance(ClaudeClient::class, $this->ai = $ai);
    }

    /** Every form with a key; the sandbox's two are in SandboxDoubleSubmitTest. */
    public static function routesWithAKey(): array
    {
        return collect(FormSubmissions::ROUTES)->reject(fn ($action, $route) => str_starts_with($route, 'sandbox.'))
            ->mapWithKeys(fn ($action, $route) => [$route => [$route]])->all();
    }

    /** Forms two of which, exactly alike, are two things on purpose. The rest allow one open invite, request, sweep or monthly gift at a time, and take a list once. */
    public static function routesThatCanRepeat(): array
    {
        return array_filter(self::routesWithAKey(), fn ($route) => ! preg_match('/invitations|correction|sweep|details|monthly|building|upload/', $route[0]));
    }

    /** @return array<string, mixed> the form on its real page, filled in */
    private function form(string $route): array
    {
        return $this->realForm($route)[1];
    }

    private function shop(string $name): Merchant
    {
        return Merchant::where('name', $name)->firstOrFail();
    }

    /** @return array<string, int> how many rows every table has, and how often the AI was asked */
    private function counts(): array
    {
        $tables = array_diff(array_column(Schema::getTables(), 'name'), ['form_submissions', 'sessions', 'cache', 'cache_locks', 'address_lookups']);

        return ['ai' => count($this->ai->calls)] + collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    }

    private function assertNothingDone(callable $post, string $message): TestResponse
    {
        $before = $this->counts();
        $response = $post();
        $this->assertSame($before, $this->counts());
        // A public form comes straight back; the others go back to their page.
        $response->status() === 419 ? $response->assertSee($message) : $response->assertRedirect()->assertSessionHas('error', $message);

        return $response;
    }

    // ---- Every form really has one

    #[DataProvider('routesWithAKey')]
    public function test_the_real_form_has_a_key_that_works_and_a_new_one_each_time(string $route): void
    {
        [$to, $form] = $this->realForm($route);
        $this->assertArrayHasKey(FormKey::FIELD, $form);
        $this->assertNotSame($form[FormKey::FIELD], $this->form($route)[FormKey::FIELD]);

        $before = $this->counts();
        $this->post($to, $form)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertNotSame($before, $this->counts(), 'The real page\'s own key does the work');
    }

    #[DataProvider('routesWithAKey')]
    public function test_a_post_with_no_key_or_a_wrong_one_is_refused_and_keeps_the_answers(string $route): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$to, $form] = $this->realForm($route);
        $madeUp = Str::uuid().'.'.now()->getTimestamp().'.'.str_repeat('a', 64);
        $other = $this->form($route === 'employee.redeem' ? 'employee.pay-code.store' : 'employee.redeem')[FormKey::FIELD];
        $this->form($route);   // signed in as the right person again

        foreach (['none' => null, 'empty' => '', 'made up' => $madeUp, 'another form\'s' => $other, 'a list' => ['x'], 'changed' => $form[FormKey::FIELD].'0'] as $key) {
            $sent = [FormKey::FIELD => $key] + $form;
            $response = $this->assertNothingDone(fn () => $this->post($to, $key === null ? array_diff_key($sent, [FormKey::FIELD => 1]) : $sent), FormSubmissions::NO_KEY);
            if (($typed = $this->typed($form)) !== null) {
                $response->status() === 419 ? $response->assertSee($form[$typed]) : $this->assertSame($form[$typed], session()->getOldInput($typed));
            }
        }
        $this->assertSame(0, FormSubmission::count());
    }

    /** Something a person typed into this form. */
    private function typed(array $form): ?string
    {
        return array_values(array_intersect(['amount', 'repaid_amount', 'purchase_amount', 'message', 'business_name', 'organization_name', 'group_name', 'comment', 'display_name', 'name', 'body', 'note', 'reason', 'email'], array_keys($form)))[0] ?? null;
    }

    // ---- Same key, other details

    #[DataProvider('routesWithAKey')]
    public function test_the_same_form_with_anything_changed_is_refused(string $route): void
    {
        [$to, $form] = $this->realForm($route);
        if (($typed = $this->typed($form)) === null) {
            $this->assertContains($route, ['bid-admin.collusion-example', 'employer.monthly.store', 'building.give.store', 'employer.upload.store', 'employer.invitations.renew', 'bid-admin.invitations.renew', 'admin.invitations.renew'], 'Nothing to fill in');

            return;
        }
        $this->post($to, $form)->assertSessionHasNoErrors()->assertSessionMissing('error');

        $other = is_numeric($form[$typed]) ? '7.50' : ($typed === 'email' ? 'another@inbox.test' : $form[$typed].' Changed.');
        $this->assertNothingDone(fn () => $this->post($to, [$typed => $other] + $form), FormSubmissions::CHANGED);
        $this->assertSame(1, FormSubmission::count());
    }

    /** The address says which message, payment or invite it is about: a key works for that one only. */
    public function test_the_same_key_for_another_message_payment_or_invite_is_refused(): void
    {
        foreach (['admin.contact.reply', 'employee.correction.store', 'merchant.correction.redemption', 'employer.invitations.renew'] as $route) {
            [$to, $form] = $this->realForm($route);
            $this->post($to, $form)->assertSessionMissing('error');
            $this->about = [];   // about something else of the same kind
            if ($route === 'employer.invitations.renew') {
                Invitation::query()->update(['email' => 'elsewhere@inbox.test']);
            }
            [$other] = $this->realForm($route);
            $this->assertNotSame($to, $other);
            $this->assertNothingDone(fn () => $this->post($other, $form), FormSubmissions::CHANGED);
        }
    }

    public function test_the_same_order_form_with_another_amount_or_merchant_is_refused(): void
    {
        $form = $this->form('employee.redeem');
        $this->post(route('employee.redeem'), $form)->assertSessionHasNoErrors();

        $this->assertNothingDone(fn () => $this->post(route('employee.redeem'), ['amount' => '7.50'] + $form), FormSubmissions::CHANGED);
        $this->assertNothingDone(fn () => $this->post(route('employee.redeem'), ['merchant_id' => $this->shop('Press Room Deli')->id] + $form), FormSubmissions::CHANGED);
    }

    public function test_the_same_gift_or_purchase_form_with_other_details_is_refused(): void
    {
        $gift = $this->form('employer.allocations.store');
        $this->post(route('employer.allocations.store'), $gift)->assertSessionHasNoErrors();
        foreach ([['amount' => '26'], ['occasion' => 'birthday'], ['employee_id' => Employee::orderByDesc('id')->value('id')], ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'all']] as $change) {
            $this->assertNothingDone(fn () => $this->post(route('employer.allocations.store'), $change + $gift), FormSubmissions::CHANGED);
        }

        $buy = $this->form('employer.purchases.store');
        $this->post(route('employer.purchases.store'), $buy)->assertSessionHasNoErrors();
        $this->assertNothingDone(fn () => $this->post(route('employer.purchases.store'), ['purchase_amount' => '101'] + $buy), FormSubmissions::CHANGED);
        $this->post(route('employer.purchases.store'), ['purchase_amount' => '100.00'] + $buy)->assertSessionHas('status');   // the same amount, written another way
    }

    // ---- Two on purpose, and a failed first try

    #[DataProvider('routesThatCanRepeat')]
    public function test_two_freshly_opened_forms_both_go_through(string $route): void
    {
        [[$to, $one], [, $two]] = [$this->realForm($route), $this->realForm($route)];
        $this->assertSame(array_diff_key($one, [FormKey::FIELD => 1, 'started' => 1]), array_diff_key($two, [FormKey::FIELD => 1, 'started' => 1]), 'Exactly alike');
        if ($route === 'employer.groups.store') {
            $two['group_name'] = 'Another group';   // an employer's groups each have their own name (ADR 0061)
        }
        $before = array_sum($this->counts());

        $this->post($to, $one)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $once = array_sum($this->counts()) - $before;
        $this->post($to, $two)->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(2 * $once, array_sum($this->counts()) - $before);
        $this->assertGreaterThan(0, $once);
    }

    /** The second is sent while the first is still at the fraud check: two real orders, two checks. */
    public function test_two_identical_orders_at_the_same_moment_are_two_orders_and_two_fraud_checks(): void
    {
        [$one, $two] = [$this->form('employee.redeem'), $this->form('employee.redeem')];
        $employee = auth()->user()->employee()->first();
        [$orders, $balance] = [Redemption::count(), $employee->balanceCents()];
        $sent = false;
        $this->fakeAi(new FakeClaudeClient(function () use ($two, &$sent) {
            if (! $sent) {
                $sent = true;
                $this->fakeRepeats(fn () => $this->post(route('employee.redeem'), $two)->assertSessionHas('status'));
            }

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        $this->post(route('employee.redeem'), $one)->assertSessionHas('status');

        $this->assertSame(['orders' => 2, 'checks' => 2, 'charged' => 1300],
            ['orders' => Redemption::count() - $orders, 'checks' => count($this->ai->calls), 'charged' => $balance - $employee->balanceCents()]);
        $this->assertStringNotContainsString(FormResults::SENT_BEFORE, session('status'));
    }

    public function test_a_first_try_that_failed_can_be_sent_again_even_corrected(): void
    {
        $form = $this->form('employee.redeem');
        $this->post(route('employee.redeem'), ['amount' => '5000'] + $form)->assertSessionHasErrors('amount');
        $this->assertSame(0, FormSubmission::count());
        $orders = Redemption::count();
        $this->post(route('employee.redeem'), $form)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($orders + 1, Redemption::count());

        $gift = $this->form('employer.allocations.store');
        $this->post(route('employer.allocations.store'), ['amount' => '900000'] + $gift)->assertSessionHasErrors('amount');
        $this->post(route('employer.allocations.store'), $gift)->assertSessionHasNoErrors()->assertSessionHas('status');
    }

    // ---- Whose key it is

    public function test_nobody_can_use_or_see_the_result_of_someone_elses_key(): void
    {
        $unused = $this->form('employee.redeem');
        $used = $this->form('employee.redeem');
        $this->post(route('employee.redeem'), $used)->assertSessionHas('status');
        $row = FormSubmission::sole();

        $other = User::factory()->role(Role::Employee)->create(['name' => 'Example Person']);
        Employee::whereNull('user_id')->orderBy('id')->firstOrFail()->update(['user_id' => $other->id]);
        $this->actingAs($other);

        foreach ([$used, $unused] as $form) {
            $response = $this->assertNothingDone(fn () => $this->post(route('employee.redeem'), $form), FormSubmissions::NO_KEY);
            $response->assertSessionMissing('redemption_id');
        }
        foreach ([$row->id, 999999] as $id) {
            $this->get(route('forms.checking', ['order', $id]))->assertRedirect()->assertSessionHas('error', CheckingController::NOT_THERE)->assertSessionMissing('redemption_id');
        }
        $this->assertSame(FormSubmission::DONE, $row->fresh()->status);
    }

    #[DataProvider('routesWithAKey')]
    public function test_a_result_cannot_be_reopened_after_access_was_removed(string $route): void
    {
        [$to, $form] = $this->realForm($route);
        $this->post($to, $form)->assertSessionHasNoErrors();
        $user = auth()->user();
        $url = route('forms.checking', [FormSubmissions::ROUTES[$route], FormSubmission::sole()->id]);
        $this->assertNotContains($this->get($url)->status(), [403, 404]);
        if ($user === null || $route === 'feedback.store') {
            return;   // whoever sent it may always see that it was sent
        }

        // No access left at all, then access to another employer only.
        OrganizationMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);
        app(CurrentOrganization::class)->forget();
        $this->assertContains($this->get($url)->status(), [403, 404]);

        $other = Employer::create(['name' => 'Example Employer', 'district_id' => Employer::orderBy('id')->value('district_id'), 'monthly_allowance_cents' => 0]);
        OrganizationMembership::ensure($user, Role::EmployerAdmin, $other);
        app(CurrentOrganization::class)->forget();
        $this->actingAsWithoutMembership($user)->get($url)->assertNotFound();
    }

    // ---- Held for review

    public function test_a_held_order_sent_again_shows_held_and_later_what_was_decided(): void
    {
        $this->fakeAi(FakeClaudeClient::verdict(85, 'hold', 'Example reason.'));
        $form = $this->form('employee.redeem');
        $this->post(route('employee.redeem'), $form)->assertSessionHas('notice');

        $this->post(route('employee.redeem'), $form)->assertSessionMissing('status')
            ->assertSessionHas('notice', '$6.50 at Farragut Grind is waiting for a person. $6.50 of your credits is set aside, and Farragut Grind hasn\'t been paid.'.FormResults::SENT_BEFORE);
        $this->assertCount(1, $this->ai->calls);

        $employee = auth()->user();
        app(RedemptionReviewService::class)->approve(Redemption::latest('id')->first(), $this->signIn(Role::BidAdmin), 'Example reason (synthetic).');
        $this->actingAs($employee)->post(route('employee.redeem'), $form)->assertSessionMissing('notice');
        $this->assertStringStartsWith('$6.50 at Farragut Grind approved.', session('status'));
        $this->assertSame(1, substr_count(session('status'), FormResults::SENT_BEFORE));
    }

    // ---- While the first one is still being checked

    public function test_repeats_during_the_fraud_check_are_answered_at_once_with_no_lock_and_no_second_check(): void
    {
        $form = $this->form('employee.redeem');
        $level = DB::transactionLevel();
        $orders = Redemption::count();
        $seen = [];
        $this->fakeAi(new FakeClaudeClient(function () use ($form, &$seen) {
            $this->fakeRepeats(function () use ($form, &$seen) {
                for ($i = 0; $i < 5; $i++) {
                    $seen[] = $to = $this->post(route('employee.redeem'), $form)->assertRedirect()->headers->get('Location');
                    $page = $this->get($to)->assertOk()->assertHeader('Refresh', '3')->assertSee('Still being checked');
                    $this->assertSame([], AccessibilityAudit::problems($page->getContent()));
                }
            });

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        $this->post(route('employee.redeem'), $form)->assertSessionHas('status');

        $this->assertSame([route('forms.checking', ['order', FormSubmission::sole()->id])], array_values(array_unique($seen)));
        $this->assertCount(5, $seen);
        $this->assertSame([1, 1], [count($this->ai->calls), Redemption::count() - $orders]);
        $this->assertSame($level, $this->ai->calls[0]['transaction_level'], 'No transaction, so no database lock, is open during the fraud check');
        $this->get($seen[0])->assertRedirect(route('employee.wallet'))->assertSessionHas('status');
    }

    // ---- The first one died, or only seemed to

    public function test_after_two_minutes_a_repeat_takes_over_and_the_first_can_never_save(): void
    {
        $form = $this->form('employee.redeem');
        $employee = auth()->user()->employee()->first();
        [$orders, $balance] = [Redemption::count(), $employee->balanceCents()];
        $calls = 0;
        $this->fakeAi(new FakeClaudeClient(function () use ($form, &$calls) {
            if (++$calls === 1) {
                $this->fakeRepeats(function () use ($form) {
                    $this->travel(FormSubmission::DEAD_AFTER_SECONDS - 1)->seconds();
                    $this->assertStringContainsString('/checking/', $this->post(route('employee.redeem'), $form)->headers->get('Location'));
                    $this->travel(1)->seconds();
                    $this->post(route('employee.redeem'), $form)->assertSessionHas('status');
                });
            }

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        // The first request wakes up after the repeat has finished, and tries to save.
        $this->post(route('employee.redeem'), $form)->assertSessionHas('error', FormSubmissions::REPLACED);

        $this->assertSame([1, 650], [Redemption::count() - $orders, $balance - $employee->balanceCents()]);
        $this->assertSame([2, FormSubmission::DONE], [FormSubmission::sole()->attempt, FormSubmission::sole()->status]);
        $this->assertSame(Redemption::latest('id')->value('id'), FormSubmission::sole()->result['redemption_id']);
    }

    public function test_once_the_checking_page_says_send_it_again_the_first_can_never_save(): void
    {
        $form = $this->form('employee.redeem');
        $orders = Redemption::count();
        $this->fakeAi(new FakeClaudeClient(function () {
            $this->fakeRepeats(function () {
                $this->travel(FormSubmission::DEAD_AFTER_SECONDS)->seconds();
                $this->get(route('forms.checking', ['order', FormSubmission::sole()->id]))->assertSessionHas('error', CheckingController::NOT_THERE);
            });

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        $this->post(route('employee.redeem'), $form)->assertSessionHas('error', FormSubmissions::REPLACED);
        $this->assertSame([$orders, 0], [Redemption::count(), FormSubmission::count()]);
    }

    // ---- Old pages

    #[DataProvider('routesWithAKey')]
    public function test_a_very_old_page_cannot_be_sent_again_after_its_row_is_purged(string $route): void
    {
        [[$to, $used], [, $unused]] = [$this->realForm($route), $this->realForm($route)];
        $this->post($to, $used)->assertSessionHasNoErrors();
        $refused = function (array $form) use ($to) {
            if (auth()->check()) {
                return $this->assertNothingDone(fn () => $this->post($to, $form), FormSubmissions::NO_KEY);
            }
            // Some public forms say themselves that the page was open too long.
            $before = $this->counts();
            $this->assertContains($this->post($to, $form)->status(), [302, 419]);
            $this->assertSame($before, $this->counts());
        };

        $this->travel(29)->days();
        $this->artisan('form-submissions:purge')->expectsOutput('Deleted 0 form submission(s) older than 30 days.');
        $refused($unused);

        $this->travel(2)->days();
        $this->artisan('form-submissions:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 form submission(s) older than 30 days.');
        $this->artisan('form-submissions:purge')->expectsOutput('Deleted 1 form submission(s) older than 30 days.');
        // Still signed in, and the row that knew this form is gone.
        $refused($used);
        $this->assertSame(0, FormSubmission::count());
    }

    public function test_an_unused_page_works_for_a_day_and_rows_are_kept_much_longer(): void
    {
        $form = $this->form('employee.redeem');
        $this->travel(FormKey::MAX_AGE_SECONDS)->seconds();
        $this->post(route('employee.redeem'), $form)->assertSessionHas('status');
        $this->assertGreaterThan(7 * FormKey::MAX_AGE_SECONDS, config('retention.form_submission_days') * 86400);
    }

    // ---- What is stored

    public function test_the_row_holds_no_key_no_details_and_nothing_that_can_be_guessed(): void
    {
        $form = $this->form('employee.redeem');
        $this->post(route('employee.redeem'), $form)->assertSessionHasNoErrors();
        $row = DB::table('form_submissions')->sole();

        $asked = ['employee' => auth()->user()->employee()->value('id'), 'merchant' => (int) $form['merchant_id'], 'items' => [], 'cents' => 650];
        $this->assertSame(FormSubmissions::fingerprint('order', $asked), $row->fingerprint);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);   // never the key the test runs with
        $this->assertNotSame(FormSubmissions::fingerprint('order', $asked), $row->fingerprint, 'It depends on APP_KEY');
        $this->assertStringNotContainsString($form[FormKey::FIELD], json_encode($row));
        $this->assertSame(['redemption_id' => Redemption::latest('id')->value('id')], json_decode($row->result, true));
    }

    // ---- The pay code and its payment

    public function test_a_payment_that_cannot_be_tied_to_its_code_is_not_recorded(): void
    {
        $this->post(route('employee.pay-code.store'), $this->form('employee.pay-code.store'))->assertSessionHasNoErrors();
        $code = PayCode::latest('id')->firstOrFail();
        $this->signIn(Role::Merchant);
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertSessionHasNoErrors();
        $orders = Redemption::count();
        $this->fakeAi(new FakeClaudeClient(function () use ($code) {
            PayCode::whereKey($code->id)->update(['status' => PayCode::STATUS_CANCELLED]);

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        $this->post(route('merchant.pay-code.confirm', $code))->assertServerError();
        $this->assertSame($orders, Redemption::count());
    }

    /** Runs other requests in the middle of this one, then puts this one back. */
    private function fakeRepeats(callable $others): void
    {
        $request = request();
        $others();
        $this->app->instance('request', $request);
    }
}
