<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\Role;
use App\Models\AlertProblem;
use App\Services\Alerts\AlertProblems;
use App\Support\DatabaseEncryption;
use App\Support\ProductionConfig;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The live app's connection to its database is encrypted and Amazon's
 * certificate is checked (ADR 0063); a bad certificate stops the deploy, and
 * the emergency switch can't be forgotten.
 */
class DatabaseEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = config('database.default');
    }

    protected function tearDown(): void
    {
        // Back to the test's own database, or its rollback would go to the one below.
        config(['database.default' => $this->connection]);
        parent::tearDown();
    }

    private const CERTIFICATE = 'resources/certs/rds-us-east-1.crt';

    /** What config/database.php makes of these settings, as at a deploy. */
    private function configFrom(array $settings): array
    {
        $names = ['APP_ENV', 'DB_TLS', 'MYSQL_ATTR_SSL_CA'];
        $before = [];
        foreach ($names as $name) {
            $before[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if (isset($settings[$name])) {
                $_SERVER[$name] = $_ENV[$name] = $settings[$name];
            }
        }
        try {
            return require config_path('database.php');
        } finally {
            foreach ($before as $name => [$server, $env, $put]) {
                unset($_SERVER[$name], $_ENV[$name]);
                $server === null || $_SERVER[$name] = $server;
                $env === null || $_ENV[$name] = $env;
                putenv($put === false ? $name : "{$name}={$put}");
            }
        }
    }

    public static function settings(): array
    {
        return [
            'live, nothing set' => [['APP_ENV' => 'production'], true],
            'live, true' => [['APP_ENV' => 'production', 'DB_TLS' => 'true'], true],
            'live, a typing mistake stays on' => [['APP_ENV' => 'production', 'DB_TLS' => 'flase'], true],
            'live, blank stays on' => [['APP_ENV' => 'production', 'DB_TLS' => ''], true],
            'live, zero stays on' => [['APP_ENV' => 'production', 'DB_TLS' => '0'], true],
            'no APP_ENV counts as live' => [[], true],
            'live, switched off' => [['APP_ENV' => 'production', 'DB_TLS' => 'false'], false],
            'switched off beats a certificate' => [['APP_ENV' => 'production', 'DB_TLS' => 'false', 'MYSQL_ATTR_SSL_CA' => '/example/ca.crt'], false],
            'a computer' => [['APP_ENV' => 'local'], false],
            'a rehearsal with its own certificate' => [['APP_ENV' => 'local', 'MYSQL_ATTR_SSL_CA' => '/example/ca.crt'], true],
        ];
    }

    #[DataProvider('settings')]
    public function test_only_false_switches_it_off_on_live(array $settings, bool $on): void
    {
        $config = $this->configFrom($settings);
        $mysql = $config['connections']['mysql'];

        $this->assertSame($on, $mysql['tls']);
        $this->assertSame(($settings['DB_TLS'] ?? null) === 'false', $config['tls_off']);
        $this->assertSame($on ? [
            Mysql::ATTR_SSL_CA => $settings['MYSQL_ATTR_SSL_CA'] ?? base_path(self::CERTIFICATE),
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
        ] : [], $mysql['options']);
    }

    /** Only ever set by hand in Beanstalk, so no deploy can switch it off. */
    public function test_no_deploy_file_or_workflow_sets_the_switch(): void
    {
        $files = array_merge(glob(base_path('.ebextensions/*')), glob(base_path('.github/workflows/*')), glob(base_path('database/seeders/*.php')),
            glob(base_path('.platform/{hooks,confighooks}/*/*'), GLOB_BRACE), glob(base_path('scripts/*.sh')));
        $this->assertGreaterThan(20, count($files));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('DB_TLS', file_get_contents($file), $file);
        }
    }

    /** Amazon's own file for our region, as downloaded: three root certificates. A newer one is a deliberate change here. */
    public function test_the_certificate_is_amazons_and_has_years_left(): void
    {
        $file = file_get_contents(base_path(self::CERTIFICATE));
        $this->assertSame('b1711d12bae51838581281e23b6cb97b1074016873b4dafc80ed14002462dd77', hash('sha256', $file));
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $file, $found);
        $this->assertCount(3, $found[0]);
        foreach ($found[0] as $pem) {
            $certificate = openssl_x509_parse($pem);
            $this->assertStringStartsWith('Amazon RDS us-east-1 Root CA ', $certificate['subject']['CN']);
            $this->assertSame($certificate['subject'], $certificate['issuer'], 'Only roots: the ones Amazon signs with change by themselves');
            $this->assertGreaterThan(now()->addYears(5)->timestamp, $certificate['validTo_time_t']);
        }
    }

    /** MySQL with TLS on, at an address where nothing answers. */
    private function onMysqlWithTls(array $more = []): void
    {
        config(['database.default' => 'unreachable', 'database.connections.unreachable' => $more + ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'example',
            'username' => 'example-login', 'password' => 'not-a-real-password', 'tls' => true, 'tls_ca' => base_path(self::CERTIFICATE), 'options' => []]]);
    }

    public function test_a_missing_or_broken_certificate_stops_the_deploy(): void
    {
        foreach (['/example/missing.crt', base_path('composer.json'), ''] as $file) {
            $this->onMysqlWithTls(['tls_ca' => $file]);
            $this->assertStringContainsString('certificate is missing', (string) DatabaseEncryption::problem());
            $this->assertContains(DatabaseEncryption::problem(), ProductionConfig::problems());
        }
    }

    public function test_a_refused_connection_stops_the_deploy_and_names_no_setting(): void
    {
        $this->onMysqlWithTls();
        $problem = (string) DatabaseEncryption::problem();

        $this->assertStringContainsString('did not accept an encrypted connection', $problem);
        foreach (['127.0.0.1', 'example-login', 'not-a-real-password'] as $value) {
            $this->assertStringNotContainsString($value, $problem);
        }
        $this->artisan('app:check-production-config')->expectsOutputToContain($problem)->assertFailed();
        $this->artisan('database:check-connection')->expectsOutput('Could not connect to the database with the app\'s own settings.')->assertFailed();
    }

    public function test_switched_off_never_stops_a_deploy_but_says_so(): void
    {
        $this->onMysqlWithTls(['tls' => false]);
        config(['database.tls_off' => true]);

        $this->assertNull(DatabaseEncryption::problem());
        $this->assertTrue(DatabaseEncryption::isOff());
    }

    public function test_admin_home_and_an_alert_say_it_is_off_until_it_is_on(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = $this->signIn(Role::PlatformAdmin);
        $heading = 'The database connection is not encrypted';
        $alert = fn () => AlertProblem::open()->where('kind', AlertKind::DatabaseNotEncrypted)->whereNull('clear_since')->count();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee($heading);
        app(AlertProblems::class)->update();
        $this->assertSame(0, $alert());

        config(['database.tls_off' => true]);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee($heading)->assertSee('remove DB_TLS');
        app(AlertProblems::class)->update();
        $this->assertSame(1, $alert());
        $this->actingAs($admin)->get(route('admin.alerts'))->assertOk()->assertSee($heading)->assertSee('data-database-connection', false);

        // Only for Local Goods.
        $this->actingAs($this->signIn(Role::BidAdmin))->get(route('bid-admin.home'))->assertOk()->assertDontSee($heading);

        config(['database.tls_off' => false]);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertDontSee($heading);
        app(AlertProblems::class)->update();
        $this->assertSame(0, $alert());
    }
}
