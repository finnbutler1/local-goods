<?php

namespace App\Support;

use App\Services\Sandbox\SandboxStripe;
use Illuminate\Support\Facades\Log;

/**
 * The settings production must have (see .ebextensions/laravel.config and
 * "Security" in TRANSPARENCY.md). The deploy hook runs
 * app:check-production-config, which stops a deploy or configuration change
 * that breaks one of them before PHP restarts. Says which setting is wrong,
 * never what it contains.
 */
class ProductionConfig
{
    /** Set when forceDebugOff() found debug on, so the deploy check still reports it. */
    private static bool $debugWasForcedOff = false;

    /** @return list<string> What is wrong, in plain English; empty when all is well. */
    public static function problems(): array
    {
        $problems = [];

        if (config('app.env') !== 'production') {
            $problems[] = 'APP_ENV must be "production".';
        }
        if (config('app.debug') === true || self::$debugWasForcedOff) {
            $problems[] = 'APP_DEBUG must be "false": debug pages show code, settings and data to anyone.';
        }
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $problems[] = 'APP_URL must start with "https://" (for example https://uselocalgoods.com), so links, Stripe return pages and judge links use the real address.';
        }
        if (config('session.secure') !== true) {
            $problems[] = 'SESSION_SECURE_COOKIE must be "true", so the login cookie is only sent over HTTPS.';
        }
        // Logout and password changes end sessions by deleting their records (ADR 0049); the records hold one-time links, so encrypted.
        if (config('session.driver') !== 'database') {
            $problems[] = 'SESSION_DRIVER must be "database", so logging out really ends a login. Set it to database in the Beanstalk console, or remove it there after the new version is live.';
        }
        if (config('session.encrypt') !== true) {
            $problems[] = 'SESSION_ENCRYPT must be "true", so session records can\'t be read from the database or its backups. Set it to true in the Beanstalk console, or remove it there after the new version is live.';
        }
        if (config('services.cloudfront.enforce') && (string) config('services.cloudfront.origin_secret') === '') {
            $problems[] = 'CLOUDFRONT_ORIGIN_SECRET is empty, so every visitor would be refused. Set it to the X-Origin-Verify value CloudFront sends, or set ORIGIN_VERIFY_ENFORCE to "false".';
        }
        // The published results are for this model only (ADR 0057). Unset is fine: the default is the evaluated one.
        if (config('services.anthropic.model') !== config('fraud.evaluated_model')) {
            $problems[] = 'ANTHROPIC_MODEL is not the AI model that was tested ("'.config('fraud.evaluated_model').'"). Remove it in the Beanstalk console: without it, the tested model is used.';
        }
        // Unset or blank is fine (no fee); only a bad value stops the deploy.
        if (($fee = PlatformFee::problem()) !== null) {
            $problems[] = $fee;
        }
        // Off (the default) is always fine; on, a bad price or both fees on stops the deploy (ADR 0042).
        if (($fee = EmployerPlatformFee::problem()) !== null) {
            $problems[] = $fee;
        }
        // Off (the default) is always fine; on, unusable tiers stop the deploy (ADR 0044).
        if (($fee = BidProgramFee::problem()) !== null) {
            $problems[] = $fee;
        }
        // Without all three test keys nobody could buy credits: payments are blocked, never simulated, in production (ADR 0051).
        foreach (StripeMode::settingProblems() as $stripe) {
            $problems[] = $stripe.' Set it in the Beanstalk console.';
        }
        // The "Connected accounts" webhook signs with its own secret: without it Stripe's news about merchants is refused.
        // Only checked here, never by StripeMode: `stripe listen` on a computer uses one secret for both.
        $connect = trim((string) config('services.stripe.connect_webhook_secret'));
        if ($connect === '') {
            $problems[] = 'STRIPE_CONNECT_WEBHOOK_SECRET is missing. It is the signing secret of the "Connected accounts" webhook in Stripe. Set it in the Beanstalk console.';
        } elseif ($connect === trim((string) config('services.stripe.webhook_secret'))) {
            $problems[] = 'STRIPE_CONNECT_WEBHOOK_SECRET is the same as STRIPE_WEBHOOK_SECRET. Each webhook in Stripe has its own signing secret: "Your account" and "Connected accounts". Fix it in the Beanstalk console.';
        }
        // Sandbox Stripe Checkout (ADR 0045 addendum): its key must be from a separate Stripe account.
        if (($sandbox = SandboxStripe::problem()) !== null) {
            $problems[] = $sandbox;
        }
        if (($sandbox = SandboxStripe::publishableProblem()) !== null) {
            $problems[] = $sandbox;
        }
        // Connects for real: encrypted, with Amazon's certificate checked (ADR 0063). DB_TLS "false" is allowed, and warned about.
        if (($database = DatabaseEncryption::problem()) !== null) {
            $problems[] = $database;
        }
        // Email (ADR 0047 step 10): unset or "log" is always fine.
        if (($email = EmailDelivery::problem()) !== null) {
            $problems[] = $email;
        }

        return $problems;
    }

    /**
     * A last line of defence if the hook was skipped: production never shows
     * debug pages. (Throwing here would itself show one.)
     */
    public static function forceDebugOff(): void
    {
        if (config('app.env') === 'production' && config('app.debug') === true) {
            config(['app.debug' => false]);
            self::$debugWasForcedOff = true;
            Log::critical('APP_DEBUG was true in production; it has been turned off for this request. Set APP_DEBUG to "false" in Beanstalk.');
        }
    }
}
