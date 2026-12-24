<?php

namespace Tests\Concerns;

use App\Support\StripeMode;

/**
 * Stripe settings in every state (ADR 0051). Fake values only: they look like
 * a kind of key and are never sent anywhere. Production is only ever faked in
 * config, so nothing here touches a real server.
 */
trait BlocksPayments
{
    protected const FULL = ['key' => 'pk_test_fake', 'secret' => 'sk_test_fake', 'webhook_secret' => 'whsec_test_local_goods_fake'];

    protected const LIVE = ['key' => 'pk_live_fake_not_a_real_key', 'secret' => 'sk_live_fake_not_a_real_key', 'webhook_secret' => 'whsec_fake_not_a_real_secret'];

    protected const NONE = ['key' => null, 'secret' => null, 'webhook_secret' => null];

    /** @return array<string, array{0: array<string, ?string>, 1: list<string>}> each wrong state, and the settings it must name */
    public static function wrongKeys(): array
    {
        return [
            'live keys' => [self::LIVE, ['STRIPE_KEY is a live key', 'STRIPE_SECRET is a live key']],
            'live publishable key only' => [['key' => self::LIVE['key']] + self::FULL, ['STRIPE_KEY is a live key']],
            'live secret key only' => [['secret' => self::LIVE['secret']] + self::FULL, ['STRIPE_SECRET is a live key']],
            'live restricted key' => [['secret' => 'rk_live_fake_not_a_real_key'] + self::FULL, ['STRIPE_SECRET is a live key']],
            'publishable key missing' => [['key' => null] + self::FULL, ['STRIPE_KEY is missing']],
            'secret key missing' => [['secret' => null] + self::FULL, ['STRIPE_SECRET is missing']],
            'webhook secret missing' => [['webhook_secret' => ''] + self::FULL, ['STRIPE_WEBHOOK_SECRET is missing']],
            'webhook secret only spaces' => [['webhook_secret' => '  '] + self::FULL, ['STRIPE_WEBHOOK_SECRET is missing']],
            'keys swapped' => [['key' => self::FULL['secret'], 'secret' => self::FULL['key']] + self::FULL, ['STRIPE_KEY is not a Stripe test key', 'STRIPE_SECRET is not a Stripe test key']],
            'no keys' => [self::NONE, ['STRIPE_KEY is missing', 'STRIPE_SECRET is missing', 'STRIPE_WEBHOOK_SECRET is missing']],
        ];
    }

    /** @return array<string, array{0: array<string, ?string>}> the same states, for tests that don't need the names */
    public static function wrongKeysOnly(): array
    {
        return array_map(fn (array $case) => [$case[0]], self::wrongKeys());
    }

    protected function stripeSettings(array $keys): void
    {
        // The Connected accounts webhook's own secret is right in every case (ProductionConfigTest checks it).
        config(['services.stripe.connect_webhook_secret' => 'whsec_fake_not_a_real_connect_secret']);
        config(['services.stripe.key' => $keys['key'], 'services.stripe.secret' => $keys['secret'], 'services.stripe.webhook_secret' => $keys['webhook_secret']]);
    }

    /** Production, by the setting pages and the ledger read. (Laravel's own copy stays "testing", so test requests still work.) */
    protected function onProduction(array $keys): void
    {
        config(['app.env' => 'production']);
        $this->stripeSettings($keys);
    }

    protected function blockPayments(): void
    {
        $this->onProduction(self::NONE);
        $this->assertTrue(StripeMode::blocked());
    }

    protected function unblockPayments(): void
    {
        $this->onProduction(self::FULL);
        $this->assertTrue(StripeMode::active());
    }
}
