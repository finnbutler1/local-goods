<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Feedback;
use App\Models\Merchant;
use App\Services\PayCodes;
use App\Support\PlacesToSpend;
use App\Support\PrivatePages;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\SubmitsRealForms;
use Tests\TestCase;

/**
 * Which shop someone looks at, and what they search for, is never recorded
 * (ADR 0066). The web server's own logs are checked on a real nginx and
 * php-fpm: tests/webserver/private-pages.mjs.
 */
class PrivatePagesTest extends TestCase
{
    use RefreshDatabase, SubmitsRealForms;

    private int $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->signIn(Role::Employee);
        $this->shop = (int) Merchant::where('name', 'Farragut Grind')->value('id');
    }

    /** @return list<string> */
    private function pages(): array
    {
        return ['/explore', '/explore?group=food&q=canary', "/shops/{$this->shop}", "/shops/{$this->shop}?pay=in-person", '/shops/999999', '/pay', '/pay?tab=to-go', '/wallet', '/wallet?history=1', "/employee?merchant={$this->shop}", '/employee?q=canary'];
    }

    public function test_opening_these_pages_writes_nothing_at_all(): void
    {
        $tables = array_values(array_diff(array_column(Schema::getTables(), 'name'), ['sessions', 'cache', 'cache_locks', 'migrations']));
        $read = fn () => array_map(fn ($t) => md5(json_encode(DB::table($t)->get())), array_combine($tables, $tables));
        $this->get('/account');   // "last seen" is saved for any page, at most once in a while
        $before = $read();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            // Codes past their ten minutes are marked so by whoever comes next, as before; it says nothing about the page or the person.
            if (str_contains($query->sql, 'pay_codes') && str_contains($query->sql, 'expires_at')) {
                return;
            }
            if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) && ! preg_match('/["`](sessions|cache|cache_locks)["`]/', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        foreach ($this->pages() as $page) {
            $this->get($page);
        }

        $this->assertSame([], $writes);
        $this->assertSame($before, $read());
    }

    public function test_the_session_keeps_only_which_kind_of_page_came_before(): void
    {
        foreach ($this->pages() as $page) {
            $this->get($page);
            $session = json_encode(session()->all(), JSON_UNESCAPED_SLASHES);
            $this->assertStringNotContainsString('canary', $session, $page);
            $this->assertStringNotContainsString("/shops/{$this->shop}", $session, $page);
            $this->assertStringNotContainsString("merchant={$this->shop}", $session, $page);
            $this->assertMatchesRegularExpression('~^http://[^/]+/(explore|shops|pay|wallet)$~', session()->previousUrl(), $page);
        }
        // Every other page as before, and a request from a script isn't a page.
        $this->get('/faq?x=1');
        $this->assertStringEndsWith('/faq?x=1', session()->previousUrl());
        $this->getJson("/shops/{$this->shop}");
        $this->assertStringEndsWith('/faq?x=1', session()->previousUrl());
    }

    public function test_the_next_request_is_never_told_the_page_it_came_from(): void
    {
        foreach ($this->pages() as $page) {
            $this->assertSame('no-referrer', $this->get($page)->headers->get('Referrer-Policy'), $page);
        }
        $this->assertSame('strict-origin-when-cross-origin', $this->get('/faq')->headers->get('Referrer-Policy'));
    }

    public function test_feedback_never_says_which_shop_or_search(): void
    {
        foreach (["/shops/{$this->shop}?pay=in-person" => '/shops', '/explore?group=food&q=canary' => '/explore'] as $page => $kept) {
            $form = $this->formOn($page, route('feedback.store'));
            $this->assertSame(url($kept), $form['page_url']);
            // Whatever a browser sends, too.
            $this->post(route('feedback.store'), ['page_url' => url($page), 'category' => 'ux_design', 'rating' => '4', 'severity' => 'nice_to_have', 'comment' => 'Example comment.'] + $form)->assertSessionHasNoErrors();
            $this->assertSame(url($kept), Feedback::latest('id')->first()->page_url);
        }
        $this->assertSame('http://localhost/bid-admin?x=1', PrivatePages::plain('http://localhost/bid-admin?x=1'));
    }

    public function test_an_error_is_logged_without_the_shop_the_message_or_the_person(): void
    {
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            $lines[] = [$event->message, $event->context];
        });
        $this->app->bind(PayCodes::class, fn () => throw new RuntimeException("Shop {$this->shop} canary for Jordan."));

        $this->get("/shops/{$this->shop}?pay=in-person")->assertServerError();

        $this->assertCount(1, $lines, 'Logged once, by us, not by Laravel as well');
        $all = json_encode($lines, JSON_UNESCAPED_SLASHES);
        $this->assertSame([RuntimeException::class, 'shops.show'], [$lines[0][1]['error'], $lines[0][1]['route']]);
        $this->assertStringContainsString('tests/Feature/PrivatePagesTest.php:', $lines[0][1]['at']);
        foreach (['canary', "/shops/{$this->shop}", 'Jordan', 'userId', 'pay=in-person'] as $never) {
            $this->assertStringNotContainsString($never, $all);
        }

        // Any other page's error is logged as it always was.
        $lines = [];
        Route::get('/example-broken-page', fn () => throw new RuntimeException('An ordinary error.'));
        $this->get('/example-broken-page')->assertServerError();
        $this->assertSame(['An ordinary error.'], array_column($lines, 0));
    }

    public function test_directions_only_for_a_real_shop_and_google_never_learns_the_page(): void
    {
        $this->get("/shops/{$this->shop}")->assertOk()->assertSee('Fictional shop, so no directions.')->assertDontSee('google.', false)->assertDontSee('data-directions', false);

        // A real person at a real shop (ids and names are made up).
        $employee = $this->signIn(Role::Employee)->employee()->first();
        $district = $employee->employer->district;
        DB::table('districts')->where('id', $district->id)->update(['is_demo' => false]);
        DB::table('employers')->where('id', $employee->employer_id)->update(['is_demo' => false]);
        DB::table('merchants')->where('id', $this->shop)->update(['is_demo' => false, 'address' => '1000 Example St NW & 10th']);

        $html = $this->get("/shops/{$this->shop}")->assertOk()->assertDontSee('no directions')->getContent();
        preg_match('/<a [^>]*data-directions[^>]*>/s', $html, $link);
        $this->assertStringContainsString('href="https://www.google.com/maps/dir/?api=1&amp;destination=1000+Example+St+NW+%26+10th%2C+Washington%2C+DC"', $link[0]);
        $this->assertStringContainsString('rel="noopener noreferrer"', $link[0]);
        $this->assertStringContainsString('referrerpolicy="no-referrer"', $link[0]);
        $this->assertStringNotContainsString((string) $this->shop.'"', $link[0]);
        $this->assertSame(1, substr_count($html, 'google.com'));
    }

    /** nginx's rule, the code and the routes name the same pages. */
    public function test_the_web_server_rule_covers_the_same_pages(): void
    {
        $rule = File::get(base_path('.platform/nginx/conf.d/elasticbeanstalk/private-pages.conf'));
        $this->assertSame(1, preg_match('~^location \~ (\S+) \{$~m', $rule, $m));
        foreach (['/explore', '/pay', '/wallet', '/employee', '/wallet/', '/shops', '/shops/12', '/shops/12/'] as $path) {
            $this->assertMatchesRegularExpression('~'.$m[1].'~', $path);
        }
        foreach (['/', '/payments', '/employee/redeem', '/employer', '/explorer', '/shopsx', '/stripe/webhook', '/up'] as $path) {
            $this->assertDoesNotMatchRegularExpression('~'.$m[1].'~', $path);
        }
        // Both of the server's logs are written again in each of our two locations: access_log there replaces them.
        $this->assertSame(1, preg_match_all('~^location \^\~ /index\.php/ \{$~m', $rule));
        foreach (['access_log /var/log/nginx/access.log lg_private;', 'access_log /var/log/nginx/healthd/application.log.$lg_health_hour lg_private_health;', 'error_log /dev/null crit;'] as $line) {
            $this->assertSame(2, substr_count($rule, $line), $line);
        }

        $formats = File::get(base_path('.platform/nginx/conf.d/private-pages.conf'));
        foreach (preg_grep('/^log_format/', explode("\n", $formats)) as $line) {
            foreach (['$request ', '$request"', '$request_uri', '$uri', '$args', '$query_string', '$http_referer', '$document_uri'] as $never) {
                $this->assertStringNotContainsString($never, $line);
            }
        }
        // Exactly what Beanstalk's Health page reads, with a fixed address.
        $this->assertStringContainsString("log_format lg_private_health '\$msec\"/index.php\"\$status\"\$request_time\"\$upstream_response_time\"\$http_x_forwarded_for';", $formats);
        foreach (PrivatePages::PATHS as $path) {
            $this->assertStringContainsString("~^/{$path} ", $formats);
        }
        foreach (['explore', 'shops.show', 'pay', 'wallet', 'employee.home'] as $name) {
            $this->assertContains(explode('/', Route::getRoutes()->getByName($name)->uri())[0], PrivatePages::PATHS);
        }
    }

    public function test_privacy_and_the_faq_say_what_is_true(): void
    {
        $this->get(route('privacy'))->assertOk()->assertSee('Shops you look at and what you search for: not recorded.')
            ->assertSee('but not which shop', false)->assertSee("it can't be turned off", false)->assertSee('Google isn\'t told which page you came from', false);
        $this->get(route('faq'))->assertOk()->assertSee('Does Local Goods record which shops I look at?')->assertSee('No shop can pay to be higher.')->assertSee(route('privacy').'#browsing', false);
    }

    /** No form, no name, no request: what is typed in the search can't leave the page. */
    public function test_the_search_has_nothing_to_send(): void
    {
        $html = $this->get('/explore')->assertOk()->assertSee(PlacesToSpend::ORDER)->getContent();
        preg_match('/<input id="shop-search"[^>]*>/s', $html, $input);
        $this->assertStringNotContainsString(' name=', $input[0]);
        $before = substr($html, 0, strpos($html, $input[0]));
        $this->assertSame(substr_count($before, '<form'), substr_count($before, '</form>'), 'The search is not inside a form');

        $script = File::get(resource_path('js/explore.js'));
        foreach (['fetch(', 'XMLHttpRequest', 'sendBeacon', 'localStorage', 'sessionStorage', 'cookie', 'geolocation'] as $never) {
            $this->assertStringNotContainsString($never, $script);
        }
    }
}
