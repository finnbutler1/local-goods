<?php

/**
 * One-off trial for step 11 (a stricter merchant application). Not part of
 * the app; never run by it, by CI or by a deploy. Finn runs it by hand:
 *
 *   php scripts/stripe-trial-business-name.php
 *
 * First, once: in the sandbox's Dashboard open Connect and finish its platform
 * profile, choosing "separate charges and transfers". Without it Stripe refuses
 * to make the accounts.
 *
 * Result (Finn, 2026-12-28): NO for both; both accounts deleted. See ADR 0058.
 *
 * The question: after a shop fills in Stripe's own form, can Local Goods read
 * the business name it registered there? Asked once for a company and once for
 * a sole trader. The answer is yes or no; the name itself is never shown.
 *
 * Safety: plain PHP with the Stripe SDK. No Laravel, no database, no settings
 * file. The key is typed at a hidden prompt, must start with sk_test_, stays in
 * memory and is never printed: errors show only Stripe's short code, because
 * Stripe's own message can repeat part of a key. Nothing is made until Finn
 * types yes. Every account is tagged lg_env=scratch, so Local Goods ignores
 * Stripe's messages about it, and is deleted at the end, also after an error
 * or Ctrl-C. StripeTrialBusinessNameTest runs it against a fake Stripe.
 */

require_once __DIR__.'/../vendor/autoload.php';

use Stripe\Exception\ApiErrorException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Util\LoggerInterface;

/** Ctrl-C, or the end of the typing: stop, and clean up. */
final class TrialStopped extends RuntimeException {}

final class StripeTrialBusinessName
{
    /** The same account the app makes for a shop (StripeOnboarding::link and StripeSdkGateway; the test compares them). */
    public const ACCOUNT = [
        'identity' => ['country' => 'US'],
        'defaults' => ['responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'application']],
        'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]]],
        'dashboard' => 'express',
        'include' => ['configuration.recipient', 'requirements'],
    ];

    public const KINDS = ['company' => 'a company', 'individual' => 'a sole trader'];

    /** Where Stripe's form sends the browser at the end: a page that belongs to no one. */
    public const RETURN_PAGE = 'https://example.com/';

    /** Set by Ctrl-C. Looked at between steps, never in the middle of a Stripe call. */
    public bool $stop = false;

    /** @var array<string, array{params: array, key: string, id: ?string, gone: ?string}> by kind; gone is how Stripe confirmed it */
    private array $accounts = [];

    /** @var array<string, string> */
    private array $answers = [];

    private string $run;

    /**
     * @param  Closure(string): void  $say
     * @param  Closure(string): ?string  $ask  null when there is no more typing
     */
    public function __construct(private StripeClient $stripe, private Closure $say, private Closure $ask, private int $pause = 2)
    {
        $this->run = 'business-name-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    }

    public static function isTestKey(string $key): bool
    {
        return preg_match('/^sk_test_[A-Za-z0-9_]+$/D', $key) === 1;
    }

    /** @return int 0 when both questions were answered and everything made was deleted */
    public function run(): int
    {
        try {
            if (! $this->agreed()) {
                $this->say('Stopped. Nothing was created.');

                return 1;
            }
            foreach (self::KINDS as $kind => $words) {
                $this->trial($kind, $words);
            }
        } catch (TrialStopped) {
            $this->say("\nStopping early. Cleaning up first.");
        } catch (ApiErrorException $e) {
            $this->say("\nA Stripe call failed: ".self::code($e).'. Cleaning up.');
        } catch (Throwable $e) {
            // Only the kind of error: its message could hold anything.
            $this->say("\nSomething went wrong (".$e::class.'). Cleaning up.');
        }

        $clean = $this->cleanUp();
        $this->report();

        return $clean && count(array_intersect($this->answers, ['yes', 'no'])) === count(self::KINDS) ? 0 : 1;
    }

    private function agreed(): bool
    {
        $platform = $this->stripe->accounts->retrieve();
        $this->say("\nThis key belongs to the Stripe account \"".($platform->settings->dashboard->display_name ?? 'no name').'" ('.$platform->id.').');
        $this->say('Is that the sandbox test account? If not, type no.');
        $this->say("\nWhat happens if you type yes:");
        $this->say('  1. Make a throwaway test account for a company, and show you a link to Stripe\'s form.');
        $this->say('  2. When you have filled it in, ask Stripe for the business name and say yes or no.');
        $this->say('  3. The same again for a sole trader.');
        $this->say('  4. Delete both accounts and confirm each one.');
        $this->say('Test mode only: no real money, and nothing on the live site changes.');

        return strtolower($this->ask("\nType yes to start: ")) === 'yes';
    }

    private function trial(string $kind, string $words): void
    {
        $this->goOn();
        $this->say("\n=== ".strtoupper($words).' ===');

        $this->accounts[$kind] = [
            'params' => self::ACCOUNT + [
                'display_name' => 'Scratch trial '.($kind === 'company' ? 'company' : 'sole trader'),
                'contact_email' => 'scratch-trial-'.$kind.'@example.com',
                'metadata' => ['lg_env' => 'scratch', 'lg_instance' => 'business-name-trial', 'lg_trial' => '1', 'lg_trial_run' => $this->run],
            ],
            'key' => 'lg-trial-'.$this->run.'-'.$kind,
            'id' => null,
            'gone' => null,
        ];
        $this->create($kind);
        $id = $this->accounts[$kind]['id'];
        $this->say("Made the throwaway account {$id}.");
        $this->showLink($id);

        while (true) {
            $typed = strtolower($this->ask("\nWhen Stripe has sent you to the \"Example Domain\" page, press Enter.\n(Or type link for a new link, or skip to give up on this one.) "));
            if ($typed === 'skip') {
                $this->answers[$kind] = 'not answered (skipped)';

                return;
            }
            if ($typed === 'link') {
                $this->showLink($id);

                continue;
            }
            if ($this->waitingOnTheForm($id)) {
                $this->say('Stripe says the form is not finished. Type link to open it again.');

                continue;
            }
            break;
        }

        $this->answers[$kind] = $this->canReadTheName($id, $kind);
        $this->say("\nCan we read the registered business name of {$words}? ".strtoupper($this->answers[$kind]));
    }

    /** The key makes a repeat return the account already made, never a second one. */
    private function create(string $kind): void
    {
        $account = $this->accounts[$kind];
        try {
            $this->accounts[$kind]['id'] = $this->stripe->v2->core->accounts->create($account['params'], ['idempotency_key' => $account['key']])->id;
        } catch (ApiErrorException $e) {
            // A clear refusal means nothing was made. Anything else may have made it, so it stays on the list.
            if (in_array($e->getHttpStatus(), [400, 401, 403, 404], true)) {
                unset($this->accounts[$kind]);
                $this->say('Stripe refused to make the account. If this is the sandbox account, Connect may not be set up in it yet.');
                $this->say('In that sandbox open Connect, finish its platform profile, and choose "separate charges and transfers". Then run this again.');
            }
            throw $e;
        }
    }

    private function showLink(string $id): void
    {
        $this->goOn();
        $link = $this->stripe->v2->core->accountLinks->create([
            'account' => $id,
            'use_case' => ['type' => 'account_onboarding', 'account_onboarding' => ['refresh_url' => self::RETURN_PAGE, 'return_url' => self::RETURN_PAGE]],
        ]);
        $this->say("\nOpen this link in your browser. It works once, for a few minutes:\n\n".$link->url);
    }

    /** As StripeOnboarding reads it: something is still waiting on the shop. */
    private function waitingOnTheForm(string $id): bool
    {
        $this->goOn();
        $account = $this->stripe->v2->core->accounts->retrieve($id, ['include' => ['requirements']])->toArray();
        foreach ($account['requirements']['entries'] ?? [] as $entry) {
            if (($entry['awaiting_action_from'] ?? null) === 'user') {
                return true;
            }
        }

        return false;
    }

    /** Only the registered name counts: the display name is one we sent Stripe ourselves. */
    private function canReadTheName(string $id, string $kind): string
    {
        $this->goOn();
        try {
            $identity = $this->stripe->v2->core->accounts->retrieve($id, ['include' => ['identity']])->toArray()['identity'] ?? [];
        } catch (ApiErrorException $e) {
            if ($e->getHttpStatus() === 403 || str_starts_with((string) $e->getStripeCode(), 'kyc_access_')) {
                return 'no';   // Stripe's way of saying we may not read it.
            }
            throw $e;
        }
        if (($identity['entity_type'] ?? $kind) !== $kind) {
            return 'not answered (the form was filled in as another type of business)';
        }

        return trim((string) ($identity['business_details']['registered_name'] ?? '')) !== '' ? 'yes' : 'no';
    }

    private function cleanUp(): bool
    {
        if ($this->accounts === []) {
            return true;
        }
        $this->say("\nDeleting what this trial made. Please wait, and don't close the window.");
        foreach (array_keys($this->accounts) as $kind) {
            for ($try = 1; $try <= 3 && isset($this->accounts[$kind]) && $this->accounts[$kind]['gone'] === null; $try++) {
                $try > 1 && sleep($this->pause);
                try {
                    // The answer to "make it" got lost: the same key again tells us which account that was.
                    $this->accounts[$kind]['id'] ?? $this->create($kind);
                    $this->accounts[$kind]['gone'] = $this->remove($this->accounts[$kind]['id']);
                } catch (Throwable) {
                    // Tried again, then reported as not confirmed.
                }
            }
        }

        return ! in_array(null, array_column($this->accounts, 'gone'), true);
    }

    /** What Stripe itself confirmed; null when it confirmed nothing. */
    private function remove(string $id): ?string
    {
        try {
            if ($this->stripe->accounts->delete($id)->deleted ?? false) {
                return 'DELETED (Stripe confirmed)';
            }
        } catch (ApiErrorException) {
            // Stripe's other way, for v2 accounts.
        }

        $closed = $this->stripe->v2->core->accounts->close($id, ['applied_configurations' => ['recipient']])->closed ?? false;

        return $closed === true ? 'CLOSED FOR GOOD (Stripe confirmed; it would not delete it)' : null;
    }

    private function report(): void
    {
        $this->say("\n=== RESULT ===");
        foreach (self::KINDS as $kind => $words) {
            $this->say('Registered business name of '.$words.': '.strtoupper($this->answers[$kind] ?? 'not answered'));
        }
        if (in_array('no', $this->answers, true)) {
            $this->say("\nA \"no\" does not hold up step 11. For those shops the app won't compare names by itself:");
            $this->say('a person at Local Goods checks each one before its first payout, and accepts it with a');
            $this->say('reason or refuses it. Until then the shop is not live, and nothing is paid to it.');
        }

        $this->say("\n=== WHAT THIS TRIAL MADE ===");
        if ($this->accounts === []) {
            $this->say('Nothing.');
        }
        foreach ($this->accounts as $kind => $account) {
            $this->say('Account for '.self::KINDS[$kind].', '.($account['id'] ?? 'id unknown').': '.($account['gone'] ?? 'NOT CONFIRMED'));
        }
        if (in_array(null, array_column($this->accounts, 'gone'), true)) {
            $this->say("\nFor each NOT CONFIRMED one: in the Stripe Dashboard of this same test account, open Connect,");
            $this->say('then Connected accounts, look for "Scratch trial" and remove it there. It holds no money.');
        }
    }

    private function goOn(): void
    {
        if ($this->stop) {
            throw new TrialStopped;
        }
    }

    private function ask(string $question): string
    {
        $this->goOn();
        $typed = ($this->ask)($question);
        if ($typed === null) {
            throw new TrialStopped;
        }
        $this->goOn();

        return trim($typed);
    }

    private function say(string $line): void
    {
        ($this->say)($line);
    }

    /** Stripe's short code, never its message. */
    private static function code(ApiErrorException $e): string
    {
        return ($e->getStripeCode() ?: 'no code').' (HTTP '.($e->getHttpStatus() ?? 'none').')';
    }

    /**
     * One typed line, or null when Ctrl-C was pressed or there is no more
     * typing. fgets alone would go on waiting after Ctrl-C.
     *
     * @param  Closure(): bool  $stopped
     */
    public static function line(string $question, Closure $stopped): ?string
    {
        fwrite(STDOUT, $question);
        while (! $stopped()) {
            [$read, $none] = [[STDIN], null];
            if (@stream_select($read, $none, $none, 1) === 1) {
                $line = fgets(STDIN);

                return $line === false ? null : trim($line);
            }
        }

        return null;
    }

    /** The same with the letters hidden. The terminal is always put back. */
    public static function hiddenLine(string $question, Closure $stopped): ?string
    {
        exec('stty -echo 2>/dev/null', $none, $failed);
        if ($failed !== 0) {
            return null;
        }
        try {
            return self::line($question, $stopped);
        } finally {
            exec('stty echo');
            fwrite(STDOUT, "\n");
        }
    }

    public static function main(int $arguments): int
    {
        // An error must never print the key: no messages, no arguments, no Stripe log lines.
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        ini_set('zend.exception_ignore_args', '1');
        set_error_handler(fn () => true, E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED);

        if ($arguments > 1) {
            fwrite(STDERR, "Type nothing after the script's name. If that was a key, it is now in your shell history: roll it in Stripe.\n");

            return 1;
        }
        if (! stream_isatty(STDIN) || ! stream_isatty(STDOUT) || ! function_exists('pcntl_signal')) {
            fwrite(STDERR, "Run this by hand in a Terminal window, so the key can be typed hidden.\n");

            return 1;
        }

        $trial = null;
        $stopped = false;
        $hasStopped = function () use (&$stopped): bool {
            return $stopped;
        };
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, function () use (&$trial, &$stopped) {
                $stopped = true;
                $trial !== null && $trial->stop = true;
            }, false);   // false: a waiting prompt ends at once
        }

        $key = self::hiddenLine('Paste the test secret key (it stays hidden), then press Enter: ', $hasStopped);
        if ($stopped || $key === null || ! self::isTestKey($key)) {
            fwrite(STDERR, $stopped ? "Stopped. Nothing was created.\n" : "Stopped: that is not a Stripe test secret key (sk_test_...). Nothing was created.\n");

            return 1;
        }

        Stripe\Stripe::setLogger(new class implements LoggerInterface
        {
            public function error($message, array $context = []) {}
        });
        CurlClient::instance()->setTimeout(30)->setConnectTimeout(10);

        $trial = new self(
            new StripeClient(['api_key' => $key, 'max_network_retries' => 2]),
            fn (string $line) => @fwrite(STDOUT, $line."\n"),
            fn (string $question): ?string => self::line($question, $hasStopped),
        );

        return $trial->run();
    }
}

// Only when run by hand, never when the test reads the class.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(StripeTrialBusinessName::main($argc));
}
