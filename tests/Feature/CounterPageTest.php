<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Merchant\PayCodeController;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use App\Support\CounterStage;
use App\Support\PayCodeQr;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** The counter page (ADR 0059): scan or type, check, confirm, next. It says "Hand over the order" only about a saved payment. */
class CounterPageTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private const HAND_OVER = 'Hand over the order.';

    private FakeClaudeClient $claude;

    private Employee $jordan;

    private Merchant $grind;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->ai(FakeClaudeClient::verdict(5, 'clear'));
        $this->jordan = Employee::orderBy('id')->firstOrFail();
        $this->grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $this->signIn(Role::Merchant);
    }

    private function ai(FakeClaudeClient $claude): void
    {
        $this->claude = $claude;
        $this->app->instance(ClaudeClient::class, $claude);
    }

    private function code(?Merchant $shop = null): PayCode
    {
        return app(PayCodes::class)->issue($this->jordan, $shop ?? $this->grind, 850);
    }

    private function stage(): string
    {
        return $this->getJson(route('merchant.counter.now'))->assertOk()->json('stage');
    }

    public function test_a_scan_goes_through_the_same_lookup_and_confirm_and_never_confirms_by_itself(): void
    {
        $payments = Redemption::count();
        $code = $this->code();

        $answer = $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code, 'by' => 'scan', 'counter' => 1])->assertOk()->assertJsonPath('stage', 'review');
        $this->assertStringContainsString('$8.50', $answer->json('html'));
        $this->assertStringContainsString('J.R.', $answer->json('html'));
        foreach ([$this->jordan->display_name, $code->code, $code->displayCode(), self::HAND_OVER] as $never) {
            $this->assertStringNotContainsString($never, $answer->getContent());
        }
        $this->assertSame([$payments, 'active', 'scan'], [Redemption::count(), $code->fresh()->status, $code->fresh()->looked_up_by]);
        $this->assertSame([], $this->claude->calls);

        $paid = $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0, 'counter' => 1])->assertOk()->assertJsonPath('stage', 'result');
        $this->assertStringContainsString(self::HAND_OVER, $paid->json('html'));
        $this->assertSame($payments + 1, Redemption::count());

        $this->postJson(route('merchant.pay-code.clear'))->assertOk()->assertJsonPath('stage', 'ready');
        $this->assertSame('ready', $this->stage());
    }

    public function test_hand_over_is_said_only_once_the_payment_is_saved(): void
    {
        $code = $this->code();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertOk();
        $during = [];
        // Asked while the AI is still thinking: another request, before anything is saved.
        $this->ai(new FakeClaudeClient(function () use (&$during) {
            $during = $this->getJson(route('merchant.counter.now'))->assertOk()->json();

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));
        $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0]);

        $this->assertSame('checking', $during['stage']);
        $this->assertStringContainsString("Checking. Don't hand over the order yet.", html_entity_decode($during['html'], ENT_QUOTES));
        $this->assertStringNotContainsString(self::HAND_OVER, $during['html']);
        $this->assertStringContainsString(self::HAND_OVER, $this->getJson(route('merchant.counter.now'))->json('html'));
        // The words themselves live in one place, never in the script.
        $this->assertStringNotContainsString('Hand over', File::get(resource_path('js/counter.js')) === '' ? '' : preg_replace('~^\s*//.*$~m', '', File::get(resource_path('js/counter.js'))));
    }

    public function test_a_lost_answer_then_confirm_again_shows_the_real_result_and_charges_once(): void
    {
        $code = $this->code();
        $balance = $this->jordan->balanceCents();
        $payments = Redemption::count();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertOk();
        $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0]);   // the answer never arrived

        $this->assertSame('result', $this->stage());
        for ($i = 0; $i < 3; $i++) {
            $again = $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0])->assertOk()->assertJsonPath('stage', 'result');
            $this->assertStringContainsString(self::HAND_OVER, $again->json('html'));
        }
        // And as an ordinary form, without JavaScript.
        $this->post(route('merchant.pay-code.confirm', $code), ['fee_change' => 0, 'counter' => 1])->assertRedirect(route('merchant.counter'));

        $this->assertSame([$payments + 1, $balance - 850], [Redemption::count(), $this->jordan->balanceCents()]);
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_check_that_breaks_off_charges_nothing_and_confirm_works_again(): void
    {
        $code = $this->code();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertOk();
        $payments = Redemption::count();
        $broken = true;
        Redemption::creating(function () use (&$broken) {
            if ($broken) {
                throw new RuntimeException('Example: the database went away.');
            }
        });

        $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0])->assertStatus(500);
        $this->assertSame(['review', $payments], [$this->stage(), Redemption::count()]);

        $broken = false;
        $this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0])->assertOk()->assertJsonPath('stage', 'result');
        $this->assertSame($payments + 1, Redemption::count());
    }

    public function test_an_unfinished_check_and_an_old_result_are_not_shown_as_a_payment(): void
    {
        $code = $this->code();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertOk();
        DB::table('pay_codes')->where('id', $code->id)->update(['status' => 'used', 'used_at' => now()->subMinutes(6)]);
        $this->assertStringContainsString(e(CounterStage::UNFINISHED), $this->getJson(route('merchant.counter.now'))->assertJsonPath('stage', 'ready')->json('html'));

        $next = $this->code();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $next->code])->assertOk();
        $this->postJson(route('merchant.pay-code.confirm', $next), ['fee_change' => 0])->assertJsonPath('stage', 'result');
        $this->travel(3)->minutes();
        $this->get(route('merchant.counter'))->assertOk()->assertDontSee(self::HAND_OVER)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_waiting_payment_says_hold_the_order(): void
    {
        $this->ai(FakeClaudeClient::verdict(90, 'hold'));
        $code = $this->code();
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code->code]);
        $html = html_entity_decode($this->postJson(route('merchant.pay-code.confirm', $code), ['fee_change' => 0])->assertJsonPath('stage', 'result')->json('html'), ENT_QUOTES);

        $this->assertStringContainsString('Waiting for a person', $html);
        $this->assertStringContainsString('Ask them to pay another way and press Cancel this payment, or hold the order until it\'s approved.', $html);
        $this->assertStringContainsString(route('merchant.redemption.cancel', $code->fresh()->redemption_id), $html);
        $this->assertStringNotContainsString(self::HAND_OVER, $html);
    }

    public function test_wrong_codes_count_the_same_scanned_or_typed_and_say_nothing_more(): void
    {
        $theirs = $this->code(Merchant::where('name', '!=', 'Farragut Grind')->redeemableFor($this->jordan)->orderBy('id')->firstOrFail());
        $wrong = [$theirs->code, 'LG:ZZZ', 'ZZZZZZ', 'YYYYYY', 'XXXXXX'];
        foreach ($wrong as $i => $code) {
            $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $code, 'by' => $i % 2 ? 'scan' : 'typed'])
                ->assertUnprocessable()->assertJsonPath('errors.pay_code.0', PayCodes::NOT_VALID);
        }
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $this->code()->code, 'by' => 'scan'])
            ->assertUnprocessable()->assertJsonPath('errors.pay_code.0', PayCodes::TOO_MANY_TRIES);
        RateLimiter::clear(PayCodes::failureKey($this->grind));
        $this->postJson(route('merchant.pay-code.lookup'), ['pay_code' => $this->code()->code, 'by' => 'camera'])->assertJsonValidationErrors('by');
        $this->assertNull(session(PayCodeController::SESSION_KEY));
    }

    public function test_the_whole_page_works_as_ordinary_forms(): void
    {
        $code = $this->code();
        $back = ['counter' => 1];
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => 'ZZZZZZ'] + $back)->assertRedirect(route('merchant.counter'));
        $this->get(route('merchant.counter'))->assertOk()->assertSee(PayCodes::NOT_VALID);
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => $code->displayCode()] + $back)->assertRedirect(route('merchant.counter'));
        $this->get(route('merchant.counter'))->assertOk()->assertSee('Check the amount')->assertSee('Confirm payment')->assertDontSee(self::HAND_OVER);
        $this->post(route('merchant.pay-code.confirm', $code), ['fee_change' => 0] + $back)->assertRedirect(route('merchant.counter'));
        $this->get(route('merchant.counter'))->assertOk()->assertSee(self::HAND_OVER)->assertSee('Next customer');
        $this->post(route('merchant.pay-code.clear'), $back)->assertRedirect(route('merchant.counter'));
        $this->get(route('merchant.counter'))->assertOk()->assertSee('Scan code')->assertDontSee(self::HAND_OVER);
    }

    public function test_every_step_passes_the_accessibility_checks_and_judges_only_look(): void
    {
        $code = $this->code();
        $problems = ['ready' => AccessibilityAudit::problems($this->get(route('merchant.counter'))->assertOk()->getContent())];
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => $code->code]);
        $problems['review'] = AccessibilityAudit::problems($this->get(route('merchant.counter'))->assertSee('Check the amount')->getContent());
        $this->ai(FakeClaudeClient::verdict(90, 'hold'));
        $this->post(route('merchant.pay-code.confirm', $code), ['fee_change' => 0]);
        $problems['result'] = AccessibilityAudit::problems($this->get(route('merchant.counter'))->assertSee('data-stage="result"', false)->getContent());
        $this->assertSame([], array_filter($problems));

        $this->flushSession();
        $this->actingAs($this->signIn(Role::Judge));
        $this->get(route('merchant.counter'))->assertOk()->assertSee("judges can't take payments", false)->assertDontSee('data-scan-start', false)->assertDontSee(route('merchant.pay-code.lookup'));
        $this->getJson(route('merchant.counter.now'))->assertForbidden();
    }

    public function test_only_the_counter_page_may_use_the_camera(): void
    {
        $this->assertSame('camera=(self), microphone=(), geolocation=()', $this->get(route('merchant.counter'))->assertOk()->headers->get('Permissions-Policy'));

        $tried = 0;
        foreach ([Role::Merchant, Role::Employee, Role::EmployerAdmin, Role::BidAdmin, Role::PlatformAdmin, Role::Judge, null] as $role) {
            if ($role === null) {
                auth()->logout();
            } else {
                $this->actingAs($this->signIn($role));
            }
            foreach (Route::getRoutes()->getRoutesByMethod()['GET'] as $route) {
                if (str_contains($route->uri(), '{') || ! in_array('web', $route->gatherMiddleware(), true) || $route->getName() === 'merchant.counter') {
                    continue;
                }
                $response = $this->get('/'.ltrim($route->uri(), '/'));
                if (str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                    $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'), ($role?->value ?? 'nobody').' '.$route->uri());
                }
                $tried++;
            }
        }
        $this->assertGreaterThan(400, $tried);
        // Refused: no camera either, even at that address.
        $this->assertStringContainsString('camera=()', (string) $this->get(route('merchant.counter'))->assertRedirect()->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('camera=()', (string) $this->get('/no-such-page')->assertNotFound()->headers->get('Permissions-Policy'));
        // One script asks for it, loaded only on that page.
        $asks = array_filter(File::allFiles(resource_path('js')), fn ($f) => str_contains(File::get($f), 'getUserMedia'));
        $this->assertSame(['counter.js'], array_values(array_map(fn ($f) => $f->getFilename(), $asks)));
        $this->assertStringContainsString("if (document.querySelector('[data-counter]')) import('./counter.js');", File::get(resource_path('js/app.js')));
    }

    public function test_the_qr_picture_holds_the_code_only_and_is_never_a_web_address(): void
    {
        $qr = PayCodeQr::of('K7M4PQ');
        $this->assertSame($qr->path, PayCodeQr::of('K7M 4PQ')->path);
        $this->assertSame(29, $qr->size, 'the smallest QR size, plus its margin');
        $this->assertStringNotContainsString('://', PayCodeQr::PREFIX);

        $code = $this->code();
        $this->actingAs($this->signIn(Role::Employee));
        foreach ([route('explore'), route('pay'), route('shops.show', $code->merchant_id)] as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            $this->assertStringContainsString(PayCodeQr::of($code->code)->path, $html);
            $this->assertDoesNotMatchRegularExpression('/(href|src|action)="[^"]*'.$code->code.'/i', $html);
            $this->assertMatchesRegularExpression('/<\/svg>\s*<p[^>]*>Show this to the cashier\. They scan it from their Local Goods Counter page\.<\/p>/', $html);
            // Inside the card that is never printed.
            $this->assertMatchesRegularExpression('/<div class="print-hide[^>]*data-pay-code/', $html);
        }
    }

    public function test_the_sandbox_button_is_only_for_sandboxes(): void
    {
        $this->code();
        $this->get(route('merchant.counter'))->assertDontSee('Use the code I just made');
        $this->post(route('merchant.pay-code.mine'))->assertNotFound();
    }

    public function test_pay_again_goes_straight_to_the_amount_at_the_last_shops(): void
    {
        $this->actingAs($this->signIn(Role::Employee));
        $last = $this->jordan->redemptions()->whereIn('status', ['approved', 'under_review'])->latest()->latest('id')->pluck('merchant_id')->unique()->take(3)->values();
        $page = $this->get(route('explore'))->assertOk();
        foreach ($last as $id) {
            $page->assertSee(e(route('shops.show', ['merchant' => $id, 'pay' => 'in-person']).'#pay'), false);
        }
        $this->assertSame($last->count(), substr_count(str($page->getContent())->after('data-pay-again')->before('</nav>')->toString(), '<li>'));
        $this->get(route('shops.show', ['merchant' => $last[0], 'pay' => 'in-person']))->assertOk()->assertSee('Get pay code')->assertDontSee('data-pay-again', false);

        // A shop that stopped taking sales isn't offered.
        Merchant::whereKey($last[0])->update(['suspended_at' => now()]);
        foreach ([route('explore'), route('pay')] as $page) {
            $this->assertStringNotContainsString('/shops/'.$last[0].'"', str_replace('?pay=in-person#pay', '', $this->get($page)->assertOk()->getContent()));
        }
    }

    public function test_only_the_wrapper_knows_the_qr_library_and_it_loads_only_for_a_scan(): void
    {
        $uses = [];
        foreach (File::allFiles(resource_path('js')) as $file) {
            if (preg_match('/[\'"]qr(\/[^\'"]*)?[\'"]/', $file->getContents())) {
                $uses[] = $file->getRelativePathname();
            }
        }

        $this->assertSame(['qr-reader.js'], $uses);
        $this->assertStringContainsString("await import('./qr-reader.js')", File::get(resource_path('js/counter.js')));
        $this->assertDoesNotMatchRegularExpression('/^import .*qr-reader/m', File::get(resource_path('js/counter.js')));
    }
}
