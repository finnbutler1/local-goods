<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\EmployerApplication;
use App\Models\FormSubmission;
use App\Models\MerchantApplication;
use App\Services\Forms\FormKey;
use App\Services\Forms\PublicForms;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * The public forms for a visitor whose session has expired or whose browser
 * blocks cookies (ADR 0052): a clear message, their answers kept, and the
 * very form they get back works.
 */
class PublicFormsWithoutASessionTest extends TestCase
{
    use FakesDcAddresses, FillsRealForms, MakesApplications, MakesCorrections, MakesEmployerApplications, SendsEmail;
    use RefreshDatabase, SeedsOnAFixedDate, SubmitsRealForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    /** Route, what it saves, and the fields whose answers must still be there. */
    public static function forms(): array
    {
        return [
            'contact' => ['contact.store', ContactMessage::class, ['name', 'email', 'message']],
            'shop' => ['apply.store', MerchantApplication::class, ['business_name', 'address', 'contact_email', 'independence_answer']],
            'employer' => ['employers.apply.store', EmployerApplication::class, ['organization_name', 'office_address', 'contact_name', 'contact_email']],
        ];
    }

    /** As in a browser: Laravel turns this check off in tests. */
    private function checkForgery(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    private function assertKept(TestResponse $response, array $form, array $fields, string $why): void
    {
        $response->assertStatus(419)->assertSee($why)->assertHeader('Content-Security-Policy');
        foreach ($fields as $field) {
            $response->assertSee($form[$field]);
        }
        $this->assertSame([], AccessibilityAudit::problems($response->getContent()));
        $this->assertSame(0, FormSubmission::count());
    }

    /** What the form that came back would send now, box ticks included. */
    private function fromPage(TestResponse $response, string $to, array $form): array
    {
        return self::formIn($response->getContent(), $to) + $form;
    }

    #[DataProvider('forms')]
    public function test_an_expired_session_brings_the_form_back_filled_in_and_it_then_works(string $route, string $model, array $fields): void
    {
        [$to, $form] = $this->realForm($route);
        $before = $model::count();
        $this->flushSession();

        $back = $this->post($to, $form);
        $this->assertKept($back, $form, $fields, 'Nothing was sent. This page was open too long, or your browser blocks cookies.');
        $this->assertSame($before, $model::count());

        // Sent again at once: not taken for a bot for being quick.
        $this->post($to, $this->fromPage($back, $to, $form))->assertSessionHasNoErrors();
        $this->assertSame($before + 1, $model::count());
    }

    #[DataProvider('forms')]
    public function test_a_browser_that_blocks_cookies_is_told_so_and_how_to_reach_us(string $route, string $model, array $fields): void
    {
        [$to, $form] = $this->realForm($route);
        $before = $model::count();
        $this->flushSession();
        $first = $this->post($to, $form);

        for ($i = 0; $i < 2; $i++) {
            $this->flushSession();
            $first = $this->post($to, $this->fromPage($first, $to, $form));
            $this->assertKept($first, $form, $fields, 'Your browser blocks cookies, and this form needs one.');
            $first->assertSee(config('localgoods.contact_email'));
        }
        $this->assertSame($before, $model::count());
    }

    #[DataProvider('forms')]
    public function test_a_form_that_did_arrive_is_never_called_not_sent(string $route, string $model, array $fields): void
    {
        [$to, $form] = $this->realForm($route);
        $this->post($to, $form)->assertSessionHasNoErrors();
        $count = $model::count();
        $this->flushSession();

        $this->post($to, $form)->assertStatus(419)->assertSee(PublicForms::ARRIVED)->assertDontSee('Nothing was sent.')->assertDontSee($route === 'contact.store' ? 'no link here' : '/status#', false);
        $this->assertSame($count, $model::count());
    }

    #[DataProvider('forms')]
    public function test_laravels_own_page_expired_answer_keeps_the_answers_too(string $route, string $model, array $fields): void
    {
        $this->checkForgery();
        [$to, $form] = $this->realForm($route);
        $this->flushSession();

        $back = $this->post($to, ['_token' => 'old-example'] + $form);
        $this->assertKept($back, $form, $fields, PublicForms::EXPIRED);
        $this->post($to, ['_token' => session()->token()] + $this->fromPage($back, $to, $form))->assertSessionHasNoErrors();
        $this->assertSame(1, FormSubmission::count());
    }

    /** The answers come back before they are checked, so a list where text belongs must not break the page. */
    #[DataProvider('forms')]
    public function test_a_bot_sending_lists_gets_the_form_not_an_error(string $route, string $model, array $fields): void
    {
        [$to, $form] = $this->realForm($route);
        $this->flushSession();
        $this->post($to, array_map(fn ($value) => [$value], $form))->assertStatus(419)->assertSee(PublicForms::EXPIRED);
        $this->assertSame(0, FormSubmission::count());
    }

    public function test_a_page_that_is_switched_off_stays_off(): void
    {
        $this->checkForgery();
        config(['employer_signup.enabled' => false]);
        $this->post(route('employers.apply.store'), ['_token' => 'old-example', 'organization_name' => 'Example'])->assertStatus(419)->assertDontSee('Your answers are still here');
    }

    public function test_any_other_page_that_expired_says_what_to_do(): void
    {
        $this->checkForgery();
        $this->post(route('login.store'), ['_token' => 'old-example'])->assertStatus(419)->assertSee('your browser may be blocking cookies', false);
    }

    public function test_one_visitor_cannot_use_or_see_another_visitors_form(): void
    {
        [$to, $form] = $this->realForm('apply.store');
        $sent = $this->post($to, $form)->assertOk();
        preg_match('/value="([^"]+#\d+\.[A-Za-z0-9]{40})"/', $sent->getContent(), $link);
        $url = route('forms.checking', ['shop-application', FormSubmission::sole()->id]);
        // Their own browser may look again, but without the form's own key there is no link to show.
        $this->get($url)->assertOk()->assertDontSee($link[1]);
        $this->withCookie(FormKey::FIELD, $form[FormKey::FIELD])->get($url)->assertOk()->assertSee($link[1]);

        $this->flushSession();
        $this->realForm('apply.store');   // another visitor, with a session of their own
        $this->withCookie(FormKey::FIELD, $form[FormKey::FIELD])->get($url)->assertRedirect(route('apply'));
        $this->post($to, $form)->assertStatus(419)->assertDontSee($link[1]);
        $this->assertSame(1, FormSubmission::count());
    }

    public function test_while_the_first_is_still_working_a_visitor_gets_the_waiting_page(): void
    {
        [$to, $form] = $this->realForm('apply.store');
        $this->post($to, $form)->assertOk();
        FormSubmission::query()->update(['status' => FormSubmission::WORKING, 'result' => null]);

        $wait = $this->post($to, $form)->assertRedirect(route('forms.checking', ['shop-application', FormSubmission::sole()->id]))->assertCookie(FormKey::FIELD, $form[FormKey::FIELD]);
        $page = $this->get($wait->headers->get('Location'))->assertOk()->assertHeader('Refresh', '3')->assertSee('Still being checked');
        $this->assertSame([], AccessibilityAudit::problems($page->getContent()));
    }
}
