<?php

namespace Tests\Feature;

use App\Support\ProductionConfig;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * app:check-production-config stops a deploy whose settings are unsafe
 * (the deploy hook runs it before migrating), and production never shows a
 * debug page even if APP_DEBUG slipped through.
 */
class ProductionConfigTest extends TestCase
{
    private const SECRET = 'test-origin-secret-not-real';

    protected function tearDown(): void
    {
        (fn () => self::$debugWasForcedOff = false)->bindTo(null, ProductionConfig::class)();
        parent::tearDown();
    }

    private function safeProduction(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://uselocalgoods.com',
            'session.secure' => true,
            'session.driver' => 'database',
            'session.encrypt' => true,
            'services.cloudfront.enforce' => true,
            'services.cloudfront.origin_secret' => self::SECRET,
            // Fake test keys: live needs all three (ADR 0051, PaymentsBlockedTest).
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'services.stripe.webhook_secret' => 'whsec_fake_not_a_real_secret',
            'services.stripe.connect_webhook_secret' => 'whsec_fake_not_a_real_connect_secret',
        ]);
    }

    public function test_safe_production_settings_pass(): void
    {
        $this->safeProduction();

        $this->artisan('app:check-production-config')->expectsOutput('Production settings are safe.')->assertSuccessful();
    }

    public static function unsafe(): array
    {
        return [
            'debug on' => [['app.debug' => true], 'APP_DEBUG must be "false"'],
            'not production' => [['app.env' => 'local'], 'APP_ENV must be "production"'],
            'APP_URL not https' => [['app.url' => 'http://uselocalgoods.com'], 'APP_URL must start with "https://"'],
            'APP_URL unset' => [['app.url' => 'http://localhost'], 'APP_URL must start with "https://"'],
            'cookie not secure' => [['session.secure' => null], 'SESSION_SECURE_COOKIE must be "true"'],
            'cookie secure false' => [['session.secure' => false], 'SESSION_SECURE_COOKIE must be "true"'],
            'cookie sessions' => [['session.driver' => 'cookie'], 'SESSION_DRIVER must be "database", so logging out really ends a login. Set it to database in the Beanstalk console, or remove it there after the new version is live.'],
            'readable sessions' => [['session.encrypt' => false], 'SESSION_ENCRYPT must be "true", so session records can\'t be read from the database or its backups. Set it to true in the Beanstalk console, or remove it there after the new version is live.'],
            'no Connected accounts webhook secret' => [['services.stripe.connect_webhook_secret' => null], 'STRIPE_CONNECT_WEBHOOK_SECRET is missing.'],
            'only spaces' => [['services.stripe.connect_webhook_secret' => '  '], 'STRIPE_CONNECT_WEBHOOK_SECRET is missing.'],
            'the same secret for both webhooks' => [['services.stripe.connect_webhook_secret' => 'whsec_fake_not_a_real_secret'], 'STRIPE_CONNECT_WEBHOOK_SECRET is the same as STRIPE_WEBHOOK_SECRET.'],
            'no CloudFront secret while enforcing' => [['services.cloudfront.origin_secret' => ''], 'CLOUDFRONT_ORIGIN_SECRET is empty'],
        ];
    }

    #[DataProvider('unsafe')]
    public function test_an_unsafe_setting_fails_the_check(array $override, string $message): void
    {
        $this->safeProduction();
        config($override);

        $this->assertNotEmpty(ProductionConfig::problems());
        $this->artisan('app:check-production-config')->expectsOutputToContain($message)->assertFailed();
    }

    public static function usableFees(): array
    {
        return ['unset' => [null], 'blank' => [''], 'spaces' => ['  '], 'zero' => ['0'], 'two and a half' => ['2.5'], 'the most' => ['20']];
    }

    /** PLATFORM_FEE_PERCENT missing from Beanstalk means no fee, and the deploy goes ahead (ADR 0021). */
    #[DataProvider('usableFees')]
    public function test_an_unset_or_valid_platform_fee_passes(?string $fee): void
    {
        $this->safeProduction();
        config(['payments.platform_fee_percent' => $fee]);

        $this->artisan('app:check-production-config')->expectsOutput('Production settings are safe.')->assertSuccessful();
    }

    public static function badFees(): array
    {
        return ['words' => ['abc'], 'negative' => ['-1'], 'too high' => ['25'], 'percent sign' => ['2%'], 'three decimals' => ['2.505']];
    }

    #[DataProvider('badFees')]
    public function test_a_bad_platform_fee_stops_the_deploy(string $fee): void
    {
        $this->safeProduction();
        config(['payments.platform_fee_percent' => $fee]);

        $this->artisan('app:check-production-config')->expectsOutputToContain('PLATFORM_FEE_PERCENT must be a number from 0 to 20')->assertFailed();
    }

    public function test_the_kill_switch_allows_an_empty_secret(): void
    {
        $this->safeProduction();
        config(['services.cloudfront.enforce' => false, 'services.cloudfront.origin_secret' => null]);

        $this->artisan('app:check-production-config')->assertSuccessful();
    }

    public function test_the_check_never_prints_the_secret(): void
    {
        $this->safeProduction();
        config(['app.debug' => true]);

        $this->artisan('app:check-production-config')->doesntExpectOutputToContain(self::SECRET)->doesntExpectOutputToContain('whsec_')->assertFailed();
    }

    public function test_production_turns_debug_off_and_logs_it(): void
    {
        Log::spy();
        config(['app.env' => 'production', 'app.debug' => true]);

        ProductionConfig::forceDebugOff();

        $this->assertFalse(config('app.debug'));
        Log::shouldHaveReceived('critical')->once();

        // The deploy check runs after boot has turned debug off, and must still fail.
        config(['session.secure' => true, 'services.cloudfront.origin_secret' => self::SECRET]);
        $this->artisan('app:check-production-config')->expectsOutputToContain('APP_DEBUG must be "false"')->assertFailed();
    }

    public function test_debug_is_left_alone_outside_production(): void
    {
        config(['app.env' => 'local', 'app.debug' => true]);

        ProductionConfig::forceDebugOff();

        $this->assertTrue(config('app.debug'));
    }

    public function test_beanstalk_config_keeps_the_safe_values(): void
    {
        $config = file_get_contents(base_path('.ebextensions/laravel.config'));

        $this->assertMatchesRegularExpression('/^\s+APP_ENV: production$/m', $config);
        $this->assertMatchesRegularExpression('/^\s+APP_DEBUG: "false"$/m', $config);
        $this->assertMatchesRegularExpression('/^\s+SESSION_SECURE_COOKIE: "true"$/m', $config);
        $this->assertMatchesRegularExpression('/^\s+SESSION_DRIVER: database$/m', $config);
        $this->assertMatchesRegularExpression('/^\s+SESSION_ENCRYPT: "true"$/m', $config);
        $this->assertStringNotContainsString('ORIGIN_VERIFY_ENFORCE: "false"', $config);
    }

    public static function emailSettings(): array
    {
        return [
            'mailer unset' => [['mail.default' => null], null],
            'log' => [['mail.default' => 'log'], null],
            'ses with our From and the instance role' => [['mail.default' => 'ses', 'mail.from.address' => 'no-reply@uselocalgoods.com', 'services.ses.key' => null, 'services.ses.secret' => null], null],
            'smtp' => [['mail.default' => 'smtp'], 'MAIL_MAILER must be "ses" or unset'],
            'ses v2' => [['mail.default' => 'ses-v2'], 'MAIL_MAILER must be "ses" or unset'],
            'ses from another domain' => [['mail.default' => 'ses', 'mail.from.address' => 'hello@example.com'], 'must be an address at uselocalgoods.com'],
            'ses from a lookalike' => [['mail.default' => 'ses', 'mail.from.address' => 'a@notuselocalgoods.com'], 'must be an address at uselocalgoods.com'],
            'ses with access keys' => [['mail.default' => 'ses', 'mail.from.address' => 'no-reply@uselocalgoods.com', 'services.ses.key' => 'AKIAEXAMPLEFAKE', 'services.ses.secret' => 'fake-not-a-real-secret'], 'must be unset while MAIL_MAILER is "ses"'],
        ];
    }

    /** Email (ADR 0047 step 10): SES only, from our domain, through the instance role. */
    #[DataProvider('emailSettings')]
    public function test_email_settings(array $override, ?string $message): void
    {
        $this->safeProduction();
        config($override);

        if ($message === null) {
            $this->artisan('app:check-production-config')->expectsOutput('Production settings are safe.')->assertSuccessful();
        } else {
            $this->artisan('app:check-production-config')->expectsOutputToContain($message)->assertFailed();
        }
    }
}
