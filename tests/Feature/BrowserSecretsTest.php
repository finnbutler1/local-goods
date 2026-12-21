<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SweepsPages;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * No secret reaches the browser (ADR 0050, item 3).
 *
 * Every secret setting gets a fake value in its real shape, then every page
 * is opened signed out and as every role, and the built front-end files are
 * read. Neither the configured values nor anything shaped like a secret key
 * may appear. The Stripe publishable key (pk_test_) is the one key meant
 * for the browser.
 */
class BrowserSecretsTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SweepsPages, UsesFakeStripe;

    /** Shapes of secret keys. Matching any of these in a page or a build file fails. */
    private const PATTERNS = [
        'Stripe secret key' => '~\b[sr]k_(live|test)_[A-Za-z0-9_]{4,}~',
        'Stripe webhook secret' => '~\bwhsec_[A-Za-z0-9_]{4,}~',
        'Stripe live publishable key' => '~\bpk_live_[A-Za-z0-9_]{4,}~',
        'Anthropic key' => '~\bsk-ant-[A-Za-z0-9_-]{4,}~',
        'AWS access key id' => '~\b(AKIA|ASIA)[A-Z0-9]{16}\b~',
        'Laravel APP_KEY' => '~base64:[A-Za-z0-9+/]{40,}={0,2}~',
        'private key' => '~-----BEGIN [A-Z ]*PRIVATE KEY-----~',
    ];

    /** @var array<string, string> setting => fake value */
    private array $secrets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStripe();

        $this->secrets = [
            'services.stripe.secret' => 'sk_test_fakeNotARealKeyExample01',
            'services.stripe.webhook_secret' => 'whsec_fakeNotARealSecretExample02',
            'services.stripe.connect_webhook_secret' => 'whsec_fakeNotARealSecretExample03',
            'services.anthropic.key' => 'sk-ant-fake-not-a-real-key-example04',
            'services.ses.key' => 'AKIAFAKEEXAMPLE00005',
            'services.ses.secret' => 'fakeNotARealAwsSecretExample0000000000006',
            'services.cloudfront.origin_secret' => 'fake-not-a-real-origin-secret-example07',
            'sandbox.stripe.secret' => 'sk_test_fakeNotARealSandboxKeyExample08',
            'database.connections.mysql.password' => 'fake-not-a-real-db-password-example09',
            'demo.accounts.employee.password' => 'fake-not-a-real-demo-password-example10',
            'demo.accounts.merchant.password' => 'fake-not-a-real-demo-password-example11',
        ];
        config($this->secrets);
        config(['services.stripe.key' => 'pk_test_fakeNotARealPublishableExample']);
    }

    public function test_no_page_shows_a_secret_as_anyone(): void
    {
        $this->seed(DatabaseSeeder::class);
        $appKey = (string) config('app.key');
        $this->assertNotSame('', $appKey);
        $found = [];

        $checked = $this->sweepPages(function (string $html, string $where) use (&$found, $appKey) {
            foreach ($this->leaks($html, [...$this->secrets, 'app.key' => $appKey]) as $what) {
                $found[] = "{$where}: {$what}";
            }
        });

        $this->assertGreaterThan(100, $checked, 'The sweep opened the pages.');
        $this->assertSame([], array_values(array_unique($found)));
    }

    public function test_the_built_front_end_has_no_secret(): void
    {
        $files = Finder::create()->files()->in(public_path())->notName('index.php');
        $found = [];

        foreach ($files as $file) {
            foreach ($this->leaks($file->getContents(), []) as $what) {
                $found[] = "{$file->getRelativePathname()}: {$what}";
            }
        }

        $this->assertGreaterThan(5, iterator_count($files));
        $this->assertSame([], $found);
    }

    public function test_the_check_catches_each_kind_of_secret(): void
    {
        foreach ($this->secrets as $setting => $value) {
            $this->assertNotSame([], $this->leaks("<p>{$value}</p>", [$setting => $value]), "{$setting} would not be caught.");
        }
        $this->assertNotSame([], $this->leaks('x '.config('app.key'), []), 'APP_KEY would not be caught.');
        $this->assertSame([], $this->leaks('<script>Stripe("pk_test_fakeNotARealPublishableExample")</script>', []), 'The publishable test key may appear.');
    }

    /**
     * @param  array<string, string>  $values  setting => exact value that must not appear
     * @return list<string> what was found (never the value itself)
     */
    private function leaks(string $text, array $values): array
    {
        $found = [];
        foreach (self::PATTERNS as $what => $pattern) {
            if (preg_match($pattern, $text)) {
                $found[] = $what;
            }
        }
        foreach ($values as $setting => $value) {
            if ($value !== '' && str_contains($text, $value)) {
                $found[] = "value of {$setting}";
            }
        }

        return $found;
    }
}
