<?php

namespace App\Services\Alerts;

use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a request or command writes when something goes wrong (ADR 0055): one
 * short line in a local file, and nothing else. No database write, email or
 * outside call. Nothing here can throw or wait for long, so it can't break a
 * payment or a page: a line that can't be written is dropped.
 *
 * - One writer at a time (flock), tried for at most a tenth of a second.
 * - The file stops growing at alerts.file_max_bytes. Its last line then says
 *   it was full, so a count is never shown as complete when it isn't.
 * - A line holds the kind, where in our code, and the route's name. Never an
 *   error's message, an address, or anything a person typed.
 */
class AlertFile
{
    public const APP_ERROR = 'app_error';

    public const WEBHOOK = 'webhook_refused';

    /** One message from Stripe that could not be saved (ADR 0057). */
    public const CLASH = 'webhook_clash';

    public const SCHEDULED = 'scheduled_command';

    public const MONEY = 'money_message';

    /** The file was full, so there were more than were counted. */
    public const FULL = 'file_full';

    public const KINDS = [self::APP_ERROR, self::WEBHOOK, self::CLASH, self::SCHEDULED, self::MONEY, self::FULL];

    public const WEBHOOK_ROUTE = 'stripe.webhook';

    public const WRONG_SIGNATURE = 'wrong signature';

    public const STRIPE_UNREADABLE = 'Stripe could not be read';

    /** Critical log lines about money that a person must look at: the log line => the words stored. Never its details. */
    public const MONEY_MESSAGES = [
        'A reversal made in Stripe is not in the ledger; a person must check' => 'reversal not in the ledger',
        'Stripe made a second transfer for money already sent; a person must check' => 'second transfer',
        'Money Stripe moved without the app is not in the ledger as Stripe shows it; a person must check' => 'money moved, not in the ledger',
        'Stripe has a sweep transfer the ledger does not count as sent; a person must check' => 'sweep not counted as sent',
        'Stripe has a second transfer for one payout; a person must check' => 'second transfer for a payout',
        'A card refund failed after it had gone through; a platform admin must retry or close it' => 'refund failed later',
        'Stripe has a second refund for one correction step; a person must check' => 'second refund',
        'Refunds of one sale add up to more than the sale; a person must check' => 'refunds past the sale',
    ];

    private const LINE_MAX = 500;

    /** Reported exceptions (bootstrap/app.php). Laravel has already left out 404s, wrong forms and the like. */
    public static function exception(Throwable $e): void
    {
        try {
            // The scheduler's own report of a failed command: scheduled() has it, with the command's name.
            if (str_ends_with($e->getFile(), 'ScheduleRunCommand.php')) {
                return;
            }
            self::write(self::APP_ERROR, self::place($e), request()->route()?->getName());
        } catch (Throwable) {
        }
    }

    public static function webhook(string $why): void
    {
        self::write(self::WEBHOOK, $why, self::WEBHOOK_ROUTE);
    }

    public static function clash(string $eventId): void
    {
        self::write(self::CLASH, self::stripeMessage($eventId), self::WEBHOOK_ROUTE);
    }

    /** The same words for the same message, never Stripe's own id for it. */
    public static function stripeMessage(string $eventId): string
    {
        return 'message '.substr(hash_hmac('sha256', 'stripe-message|'.$eventId, (string) config('app.key')), 0, 12);
    }

    /** $command is the scheduler's full command line; only the command's name is kept. */
    public static function scheduled(string $command): void
    {
        self::write(self::SCHEDULED, preg_match('/\b[a-z][a-z-]*:[a-z][a-z-]*\b/', $command, $m) === 1 ? $m[0] : 'unnamed command');
    }

    /** Every log line passes here (AppServiceProvider); only the ones listed above are kept. */
    public static function logged(string $message): void
    {
        if (isset(self::MONEY_MESSAGES[$message])) {
            self::write(self::MONEY, self::MONEY_MESSAGES[$message]);
        }
    }

    public static function write(string $kind, string $place, ?string $route = null): void
    {
        try {
            // A sandbox's money is pretend, but an error in one is a real error in our code.
            if ($kind !== self::APP_ERROR && Sandbox::active()) {
                return;
            }
            $line = json_encode(['t' => Carbon::now()->getTimestamp(), 'k' => $kind, 'p' => mb_strcut(self::clean($place), 0, 191), 'r' => $route === null ? null : mb_strcut(self::clean($route), 0, 100)],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($line) && strlen($line) < self::LINE_MAX) {
                self::append($line."\n");
            }
        } catch (Throwable) {
            // Dropped on purpose. Never log it: that could lead straight back here.
        }
    }

    /**
     * Moves what is written so far to a second file and returns that file's
     * path, or null when there is nothing. A second file left by a run that
     * stopped is returned first. The caller deletes it once it is saved.
     */
    public static function take(): ?string
    {
        $path = (string) config('alerts.file');
        $taken = $path.'.taken';
        if (is_file($taken)) {
            return $taken;
        }
        $file = is_file($path) ? @fopen($path, 'r+b') : false;
        if ($file === false) {
            return null;
        }
        try {
            if (! self::lock($file)) {
                return null;
            }
            $lines = stream_get_contents($file);
            if ($lines === false || $lines === '') {
                return null;
            }
            // Whole before it counts: written under another name, then renamed.
            if (@file_put_contents($taken.'.part', $lines) !== strlen($lines) || ! @rename($taken.'.part', $taken)) {
                @unlink($taken.'.part');

                return null;
            }
            ftruncate($file, 0);

            return $taken;
        } finally {
            fclose($file);
        }
    }

    /**
     * The lines of a taken file. One that isn't exactly as write() makes it is skipped.
     *
     * @return iterable<array{at: int, kind: string, place: string, route: ?string}>
     */
    public static function lines(string $path): iterable
    {
        foreach (explode("\n", (string) @file_get_contents($path)) as $line) {
            $data = json_decode($line, true);
            if (is_array($data) && is_int($data['t'] ?? null) && in_array($data['k'] ?? null, self::KINDS, true)
                && is_string($data['p'] ?? null) && (($data['r'] ?? null) === null || is_string($data['r']))) {
                yield ['at' => $data['t'], 'kind' => $data['k'], 'place' => $data['p'], 'route' => $data['r'] ?? null];
            }
        }
    }

    private static function append(string $line): void
    {
        $file = @fopen((string) config('alerts.file'), 'c+b');
        if ($file === false) {
            return;
        }
        try {
            if (! self::lock($file) || fseek($file, 0, SEEK_END) !== 0) {
                return;
            }
            $size = (int) ftell($file);
            $room = (int) config('alerts.file_max_bytes') - self::LINE_MAX;
            if ($size > $room) {
                return;   // full, and the last line already says so
            }
            if ($size + strlen($line) > $room) {
                $line = json_encode(['t' => Carbon::now()->getTimestamp(), 'k' => self::FULL, 'p' => 'error file full', 'r' => null]).str_repeat(' ', self::LINE_MAX)."\n";
            }
            // Half a line (a full disk) is taken back.
            if (@fwrite($file, $line) !== strlen($line) || ! @fflush($file)) {
                @ftruncate($file, $size);
            }
        } finally {
            @fclose($file);
        }
    }

    /** @param resource $file */
    private static function lock($file): bool
    {
        for ($try = 0; $try < 20; $try++) {
            if (flock($file, LOCK_EX | LOCK_NB)) {
                return true;
            }
            usleep(5000);
        }

        return false;
    }

    /** "TypeError at app/Support/Example.php:42": the first place in our own code, or where it was thrown. */
    private static function place(Throwable $e): string
    {
        $base = base_path().'/';
        $ours = fn (?string $file) => $file !== null && str_starts_with($file, $base) && ! str_starts_with($file, $base.'vendor/');
        [$file, $line] = [$e->getFile(), $e->getLine()];
        if (! $ours($file)) {
            foreach ($e->getTrace() as $frame) {
                if ($ours($frame['file'] ?? null)) {
                    [$file, $line] = [$frame['file'], $frame['line'] ?? 0];
                    break;
                }
            }
        }

        return Str::before(class_basename($e), '@').' at '.(str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file)).':'.$line;
    }

    /** One line, printable characters only. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', $text));
    }
}
