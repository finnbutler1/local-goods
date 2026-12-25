<?php

namespace App\Services\Forms;

use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * The one-time key in a form (ADR 0052): "<uuid>.<time shown>.<signature>".
 * The signature (HMAC with APP_KEY) covers the action and the login it was
 * shown to, so a made-up key, another form's or another person's is refused.
 * On a public form it is the visitor's browser session instead of a login.
 *
 * An unused key stops working after MAX_AGE_SECONDS. That is far less than
 * retention.form_submission_days, so once a used key's row is purged the same
 * page can't be sent again, even if the person never signed out.
 */
final readonly class FormKey
{
    public const FIELD = 'request_key';

    /** A random value that marks a visitor's session. Not the session id: that changes when a status page opens. */
    public const VISITOR = 'form_visitor';

    public const MAX_AGE_SECONDS = 24 * 60 * 60;

    private function __construct(public string $hash, public int $shownAt) {}

    public static function make(string $action): string
    {
        if (Auth::guest() && ! self::knowsVisitor()) {
            session()->put(self::VISITOR, Str::random(40));
        }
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
        return (Sandbox::active() ? 'sandbox-' : '')
            .(Auth::check() ? 'user:'.Auth::id() : 'guest:'.hash('sha256', (string) session(self::VISITOR)));
    }

    /** False for a visitor whose session is gone, or whose browser blocks cookies: no form we showed is theirs. */
    public static function knowsVisitor(): bool
    {
        return is_string(session(self::VISITOR));
    }

    /**
     * The token in an application's private status link, worked out from the
     * form's key and APP_KEY. So the same form sent again shows the same link,
     * though only the token's hash is stored.
     */
    public static function linkToken(string $sent): string
    {
        return substr(hash_hmac('sha256', 'status-link|'.$sent, (string) config('app.key')), 0, 40);
    }

    private static function sign(string $key, string $action): string
    {
        return hash_hmac('sha256', 'form-key|'.$key.'|'.$action.'|'.self::owner(), (string) config('app.key'));
    }
}
