<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Services\Payments\StripeOnboarding;
use App\Services\Payments\StripeSdkGateway;
use App\Support\StripeEnvironment;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use StripeTrialBusinessName;
use Tests\TestCase;

require_once __DIR__.'/../../scripts/stripe-trial-business-name.php';

/**
 * scripts/stripe-trial-business-name.php, which Finn runs by hand against
 * Stripe's test mode. Here Stripe is a fake: nothing leaves this computer.
 */
class StripeTrialBusinessNameTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk_test_fakeNotARealKey';

    private const NAME = 'Example Registered Name LLC';

    /** @var list<array{0: string, 1: string, 2: array, 3: ?string}> method, path, params, idempotency key */
    private array $calls = [];

    private string $output = '';

    private ?StripeTrialBusinessName $trial = null;

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    /** @param  Closure(string, string, array): ?array  $answers  [status, body], or null for the usual answer */
    private function fakeStripe(?Closure $answers = null): void
    {
        ApiRequestor::setHttpClient(new class($this->calls, $answers) implements ClientInterface
        {
            public function __construct(private array &$calls, private ?Closure $answers) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = parse_url($absUrl, PHP_URL_PATH);
                $key = collect($headers)->first(fn ($h) => str_starts_with(strtolower($h), 'idempotency-key:'));
                $this->calls[] = [$method, $path, $params ?? [], $key];
                [$status, $body] = ($this->answers ? ($this->answers)($method, $path, $params ?? []) : null) ?? $this->usual($method, $path, $params ?? []);

                return [json_encode($body), $status, []];
            }

            private function usual(string $method, string $path, array $params): array
            {
                return match (true) {
                    $path === '/v1/account' => [200, ['object' => 'account', 'id' => 'acct_platform', 'settings' => ['dashboard' => ['display_name' => 'Example sandbox']]]],
                    $path === '/v2/core/account_links' => [200, ['object' => 'v2.core.account_link', 'url' => 'https://connect.stripe.com/example']],
                    $method === 'post' && $path === '/v2/core/accounts' => [200, ['object' => 'v2.core.account',
                        'id' => str_contains($params['contact_email'], 'company') ? 'acct_company' : 'acct_individual']],
                    $method === 'delete' => [200, ['object' => 'account', 'id' => basename($path), 'deleted' => true]],
                    $params === ['include' => ['identity']] => [200, ['object' => 'v2.core.account', 'id' => basename($path),
                        'identity' => ['business_details' => ['registered_name' => 'Example Registered Name LLC']]]],
                    default => [200, ['object' => 'v2.core.account', 'id' => basename($path), 'requirements' => ['entries' => []]]],
                };
            }
        });
    }

    /** @param  list<string|Closure|null>  $typed  what Finn types, in order; then nothing more */
    private function runTrial(array $typed): int
    {
        $this->trial = new StripeTrialBusinessName(
            new StripeClient(['api_key' => self::KEY, 'max_network_retries' => 0]),
            function (string $line) {
                $this->output .= $line."\n";
            },
            function (string $question) use (&$typed) {
                $this->output .= $question."\n";
                $next = array_shift($typed);

                return $next instanceof Closure ? $next() : $next;
            },
            pause: 0,
        );
        $code = $this->trial->run();

        $this->assertStringNotContainsString(self::KEY, $this->output);
        $this->assertStringNotContainsString(self::NAME, $this->output, 'the name is never shown');

        return $code;
    }

    /** @return list<array> */
    private function made(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, fn ($call) => $call[0] === $method && $call[1] === $path));
    }

    public function test_only_a_test_secret_key_is_taken(): void
    {
        $this->assertTrue(StripeTrialBusinessName::isTestKey(self::KEY));
        foreach (['', 'sk_live_example', 'rk_test_example', 'pk_test_example', ' sk_test_example', 'sk_test_', "sk_test_example\n", 'sk_test_example; ls'] as $wrong) {
            $this->assertFalse(StripeTrialBusinessName::isTestKey($wrong), $wrong);
        }
    }

    public function test_nothing_is_made_until_yes_is_typed(): void
    {
        foreach (['no', '', 'y', null] as $typed) {
            [$this->calls, $this->output] = [[], ''];
            $this->fakeStripe();

            $this->assertSame(1, $this->runTrial([$typed]));
            $this->assertSame([['get', '/v1/account']], array_map(fn ($call) => array_slice($call, 0, 2), $this->calls));
            $this->assertStringContainsString('Example sandbox', $this->output);
            $this->assertStringContainsString('Delete both accounts', $this->output);
        }
    }

    public function test_it_says_yes_for_both_and_confirms_each_account_is_deleted(): void
    {
        $this->fakeStripe();

        $this->assertSame(0, $this->runTrial(['yes', '', '']));

        $this->assertStringContainsString('business name of a company: YES', $this->output);
        $this->assertStringContainsString('business name of a sole trader: YES', $this->output);
        $this->assertStringContainsString('Account for a company, acct_company: DELETED (Stripe confirmed)', $this->output);
        $this->assertStringContainsString('Account for a sole trader, acct_individual: DELETED (Stripe confirmed)', $this->output);
        $this->assertStringNotContainsString('NOT CONFIRMED', $this->output);
        $this->assertCount(1, $this->made('delete', '/v1/accounts/acct_company'));
        $this->assertCount(1, $this->made('delete', '/v1/accounts/acct_individual'));
    }

    public function test_a_missing_name_or_a_refusal_to_show_it_is_a_no_with_what_happens_instead(): void
    {
        $this->fakeStripe(fn ($method, $path, $params) => $params !== ['include' => ['identity']] ? null : match (basename($path)) {
            'acct_company' => [400, ['error' => ['code' => 'kyc_access_not_allowed_service_agreement', 'message' => 'Not for '.self::KEY]]],
            // Our own display name must not count.
            default => [200, ['object' => 'v2.core.account', 'id' => 'acct_individual', 'display_name' => self::NAME, 'identity' => null]],
        });

        $this->assertSame(0, $this->runTrial(['yes', '', '']));

        $this->assertStringContainsString('business name of a company: NO', $this->output);
        $this->assertStringContainsString('business name of a sole trader: NO', $this->output);
        $this->assertStringContainsString('does not hold up step 11', $this->output);
        $this->assertStringNotContainsString('NOT CONFIRMED', $this->output);
    }

    public function test_an_outage_or_the_wrong_kind_of_form_is_not_a_no(): void
    {
        $this->fakeStripe(fn ($method, $path, $params) => $params !== ['include' => ['identity']] ? null : match (basename($path)) {
            'acct_company' => [200, ['object' => 'v2.core.account', 'id' => 'acct_company', 'identity' => ['entity_type' => 'individual']]],
            default => [500, ['error' => ['message' => 'Broken with '.self::KEY]]],
        });

        $this->assertSame(1, $this->runTrial(['yes', '', '']));

        $this->assertStringContainsString('a company: NOT ANSWERED (THE FORM WAS FILLED IN AS ANOTHER TYPE', $this->output);
        $this->assertStringContainsString('a sole trader: NOT ANSWERED', $this->output);
        $this->assertStringNotContainsString(': NO'."\n", $this->output);
        $this->assertStringNotContainsString('NOT CONFIRMED', $this->output, 'both are still deleted');
    }

    public function test_an_unfinished_form_waits_and_a_new_link_can_be_asked_for(): void
    {
        $waiting = 1;
        $this->fakeStripe(function ($method, $path, $params) use (&$waiting) {
            if ($params === ['include' => ['requirements']] && $waiting-- > 0) {
                return [200, ['object' => 'v2.core.account', 'id' => 'acct_company', 'requirements' => ['entries' => [['awaiting_action_from' => 'user']]]]];
            }

            return null;
        });

        $this->assertSame(1, $this->runTrial(['yes', '', 'link', '', 'skip']));

        $this->assertStringContainsString('the form is not finished', $this->output);
        $this->assertCount(3, $this->made('post', '/v2/core/account_links'), 'two for the company, one for the sole trader');
        $this->assertStringContainsString('a company: YES', $this->output);
        $this->assertStringContainsString('a sole trader: NOT ANSWERED (SKIPPED)', $this->output);
        $this->assertStringNotContainsString('NOT CONFIRMED', $this->output);
    }

    public function test_ctrl_c_and_a_failure_halfway_still_delete_what_was_made(): void
    {
        $this->fakeStripe();
        $this->assertSame(1, $this->runTrial(['yes', function () {
            $this->trial->stop = true;

            return null;
        }]));
        $this->assertStringContainsString('acct_company: DELETED', $this->output);
        $this->assertCount(1, $this->made('post', '/v2/core/accounts'), 'the second account was never made');

        [$this->calls, $this->output] = [[], ''];
        $this->fakeStripe(fn ($method, $path) => $path === '/v2/core/account_links' ? [400, ['error' => ['code' => 'example_refusal', 'message' => 'With '.self::KEY]]] : null);
        $this->assertSame(1, $this->runTrial(['yes']));
        $this->assertStringContainsString('example_refusal (HTTP 400)', $this->output);
        $this->assertStringContainsString('acct_company: DELETED', $this->output);
    }

    public function test_an_account_whose_answer_got_lost_is_found_with_the_same_key_and_deleted(): void
    {
        $lost = true;
        $this->fakeStripe(function ($method, $path) use (&$lost) {
            if ($method === 'post' && $path === '/v2/core/accounts' && $lost) {
                $lost = false;
                throw new ApiConnectionException('No answer.');
            }

            return null;
        });

        $this->assertSame(1, $this->runTrial(['yes']));

        $tries = $this->made('post', '/v2/core/accounts');
        $this->assertCount(2, $tries);
        $this->assertNotNull($tries[0][3]);
        $this->assertSame($tries[0], $tries[1], 'the same request with the same key: Stripe answers with the first account');
        $this->assertStringContainsString('acct_company: DELETED', $this->output);
    }

    public function test_a_refused_account_was_never_made_and_is_not_reported_as_left_over(): void
    {
        $this->fakeStripe(fn ($method, $path) => $method === 'post' && $path === '/v2/core/accounts' ? [400, ['error' => ['code' => 'platform_registration_required']]] : null);

        $this->assertSame(1, $this->runTrial(['yes']));

        $this->assertCount(1, $this->made('post', '/v2/core/accounts'));
        $this->assertStringContainsString('Connect may not be set up', $this->output);
        $this->assertStringContainsString('choose "separate charges and transfers"', $this->output);
        $this->assertStringContainsString("=== WHAT THIS TRIAL MADE ===\nNothing.", $this->output);
        $this->assertStringNotContainsString('NOT CONFIRMED', $this->output);
    }

    public function test_deleting_falls_back_to_closing_and_never_claims_what_stripe_did_not_confirm(): void
    {
        $this->fakeStripe(fn ($method, $path) => match (true) {
            $method === 'delete' => [400, ['error' => ['code' => 'example_refusal']]],
            str_ends_with($path, 'acct_company/close') => [200, ['object' => 'v2.core.account', 'id' => 'acct_company', 'closed' => true]],
            str_ends_with($path, '/close') => [500, ['error' => ['message' => 'Broken']]],
            default => null,
        });

        $this->assertSame(1, $this->runTrial(['yes', '', '']));

        $this->assertStringContainsString('acct_company: CLOSED FOR GOOD (Stripe confirmed', $this->output);
        $this->assertStringContainsString('acct_individual: NOT CONFIRMED', $this->output);
        $this->assertStringContainsString('look for "Scratch trial"', $this->output);
        $this->assertCount(3, $this->made('delete', '/v1/accounts/acct_individual'), 'tried three times');
    }

    /** The trial means nothing if its account differs from a shop's. */
    public function test_the_account_is_made_with_the_apps_own_settings_and_another_label(): void
    {
        $this->fakeStripe();
        $this->runTrial(['yes', '', '']);
        $trial = array_column($this->made('post', '/v2/core/accounts'), 2);
        $trialLink = $this->made('post', '/v2/core/account_links')[0][2];

        $this->seed(DatabaseSeeder::class);
        $merchant = Merchant::whereNull('stripe_account_id')->orderBy('id')->firstOrFail();
        $this->calls = [];
        (new StripeOnboarding(new StripeSdkGateway(self::KEY)))->link($merchant);
        $app = $this->made('post', '/v2/core/accounts')[0][2];
        $appLink = $this->made('post', '/v2/core/account_links')[0][2];

        $ownWords = array_flip(['display_name', 'contact_email', 'metadata']);
        $this->assertCount(2, $trial);
        foreach ($trial as $params) {
            $this->assertEquals(array_diff_key($app, $ownWords), array_diff_key($params, $ownWords));
            $this->assertSame(array_keys(array_intersect_key($app, $ownWords)), array_values(array_intersect(array_keys($app), array_keys($params), array_keys($ownWords))));
            $this->assertSame(StripeEnvironment::OTHER, StripeEnvironment::of($params['metadata']), 'the live site ignores it');
        }
        $this->assertSame($appLink['use_case']['type'], $trialLink['use_case']['type']);
        $this->assertSame(array_keys($appLink['use_case']['account_onboarding']), array_keys($trialLink['use_case']['account_onboarding']));
    }

    public function test_it_uses_no_settings_file_no_saved_key_and_writes_no_file(): void
    {
        $code = File::get(base_path('scripts/stripe-trial-business-name.php'));

        foreach (['getenv', '$_ENV', '.env', 'STRIPE_SECRET', 'file_put_contents', 'fopen', 'bootstrap/app', 'getMessage('] as $never) {
            $this->assertStringNotContainsString($never, $code);
        }
    }
}
