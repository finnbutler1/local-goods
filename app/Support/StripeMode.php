<?php

namespace App\Support;

use App\Services\Sandbox\Sandbox;

/**
 * Which money mode this server is in (ADR 0015, ADR 0051):
 *
 * - Stripe test mode: all three keys are set and they are test keys.
 * - Simulated: no keys at all, and only on Finn's computer, in tests or in a
 *   sandbox. Nothing is sent to Stripe and every record says "simulated".
 * - Blocked: anything else (a key missing, live keys, or no keys on a server
 *   that isn't clearly local or testing). No credits can be bought, because
 *   simulating them would give them away; sales stay owed.
 *
 * Never returns or prints a key.
 */
class StripeMode
{
    public const STRIPE = 'stripe';

    public const SIMULATED = 'simulated';

    public const BLOCKED = 'blocked';

    /** The only environments where payments may be simulated outside a sandbox. */
    private const MAY_SIMULATE = ['local', 'testing'];

    public static function active(): bool
    {
        return self::problem() === null;
    }

    public static function current(): string
    {
        return match (true) {
            self::active() => self::STRIPE,
            self::simulated() => self::SIMULATED,
            default => self::BLOCKED,
        };
    }

    /** Payments may be pretended here: no keys at all, on a computer, in tests or in a sandbox. */
    public static function simulated(): bool
    {
        return array_filter(self::settings(), fn ($v) => $v !== '') === [] && self::maySimulate();
    }

    /** Neither real nor allowed to be pretended: nothing can be bought or swept, and sales stay owed. */
    public static function blocked(): bool
    {
        return ! self::active() && ! self::simulated();
    }

    /**
     * Is this a place where a payment may ever be pretended, whatever the
     * keys? A sandbox, or both places the environment is kept say local or
     * testing; unknown or disagreeing means no.
     */
    public static function maySimulate(): bool
    {
        return Sandbox::active() || in_array(config('app.env'), self::MAY_SIMULATE, true)
            && in_array(app()->environment(), self::MAY_SIMULATE, true);
    }

    /** @return array<string, string> */
    private static function settings(): array
    {
        return [
            'STRIPE_KEY' => trim((string) config('services.stripe.key')),
            'STRIPE_SECRET' => trim((string) config('services.stripe.secret')),
            'STRIPE_WEBHOOK_SECRET' => trim((string) config('services.stripe.webhook_secret')),
        ];
    }

    /**
     * What is wrong with each setting, for the deploy check and the platform
     * admin: names the setting, never what it contains.
     *
     * @return list<string>
     */
    public static function settingProblems(): array
    {
        $prefixes = ['STRIPE_KEY' => ['pk_test_'], 'STRIPE_SECRET' => ['sk_test_', 'rk_test_'], 'STRIPE_WEBHOOK_SECRET' => []];
        $problems = [];

        foreach (self::settings() as $name => $value) {
            if ($value === '') {
                $problems[] = $name.' is missing.';
            } elseif (preg_match('/^[a-z]+_live_/', $value)) {
                $problems[] = $name.' is a live key. Local Goods only runs with Stripe test keys.';
            } elseif ($prefixes[$name] !== [] && ! str_starts_with($value, $prefixes[$name][0]) && ! str_starts_with($value, $prefixes[$name][1] ?? $prefixes[$name][0])) {
                $problems[] = $name.' is not a Stripe test key (it must start with '.implode(' or ', $prefixes[$name]).').';
            }
        }

        return $problems;
    }

    /**
     * Why Stripe test mode is off, in plain English, or null when it is on.
     * Says which setting is wrong, never what it contains.
     */
    public static function problem(): ?string
    {
        if (self::settingProblems() === []) {
            return null;
        }

        $missing = array_keys(array_filter(self::settings(), fn ($v) => $v === ''));

        return match (count($missing)) {
            3 => 'No Stripe keys are set, so payments are '.(self::simulated() ? 'simulated.' : 'blocked.'),
            0 => 'The Stripe keys are not test-mode keys. Local Goods only runs in Stripe test mode, so they are ignored and payments are blocked.',
            default => 'Stripe keys are incomplete ('.implode(', ', $missing).' not set), so payments are blocked.',
        };
    }

    /** The webhook signing secrets to try, in order. */
    public static function webhookSecrets(): array
    {
        return array_values(array_filter([
            (string) config('services.stripe.webhook_secret'),
            (string) config('services.stripe.connect_webhook_secret'),
        ], fn ($v) => $v !== ''));
    }

    /** Short label for badges. */
    public static function label(?string $mode = null): string
    {
        return match ($mode ?? self::current()) {
            self::STRIPE => 'Stripe test mode',
            self::BLOCKED => 'Payments blocked',
            default => 'Simulated',
        };
    }
}
