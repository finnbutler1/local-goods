<?php

namespace App\Services\Forms;

use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;

/**
 * The one-time key in a form (ADR 0052): "<uuid>.<time shown>.<signature>".
 * The signature (HMAC with APP_KEY) covers the action and the login it was
 * shown to, so a made-up key, another form's or another person's is refused.
 *
 * An unused key stops working after MAX_AGE_SECONDS. That is far less than
 * retention.form_submission_days, so once a used key's row is purged the same
 * page can't be sent again, even if the person never signed out.
 */
final readonly class FormKey
{
    public const FIELD = 'request_key';

    public const MAX_AGE_SECONDS = 24 * 60 * 60;

    private function __construct(public string $hash, public int $shownAt) {}

    public static function make(string $action): string
    {
        $key = Str::uuid().'.'.now()->getTimestamp();

        return $key.'.'.self::sign($key, $action);
    }

    /** Null when it is missing, made up, or was shown for another form or to someone else. */
    public static function read(mixed $sent, string $action): ?self
    {
        if (! is_string($sent) || preg_match('/^([0-9a-f-]{36}\.(\d{1,12}))\.([0-9a-f]{64})$/D', $sent, $parts) !== 1
            || ! hash_equals(self::sign($parts[1], $action), $parts[3])) {
            return null;
        }

        return new self(hash('sha256', $sent), (int) $parts[2]);
    }

    public function isTooOld(): bool
    {
        return now()->getTimestamp() - $this->shownAt > self::MAX_AGE_SECONDS;
    }

    /** Who the key belongs to. A sandbox's logins are not the live site's. */
    public static function owner(): string
    {
        return (Sandbox::active() ? 'sandbox-' : '').'user:'.(Auth::id() ?? throw new LogicException('Only a signed-in person has a form key.'));
    }

    private static function sign(string $key, string $action): string
    {
        return hash_hmac('sha256', 'form-key|'.$key.'|'.$action.'|'.self::owner(), (string) config('app.key'));
    }
}
