<?php

namespace App\Services\Forms;

use App\Models\FormSubmission;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A form sent twice does its work once (ADR 0052). The form carries a
 * one-time key (<x-request-key>). The key is claimed with a unique insert,
 * saved before any work starts, so of two requests at the same moment only
 * one does the work. A repeat gets the first one's answer.
 *
 * No lock and no transaction is open while the work runs (the fraud check
 * takes seconds), and a repeat never waits: it is sent to a page that looks
 * again every few seconds, so repeats can't use up the server's workers.
 */
class FormSubmissions
{
    public const ORDER = 'order';

    public const PAY_CODE = 'pay-code';

    public const GIVE = 'give-credits';

    public const BUY = 'buy-credits';

    /** Every route that takes a one-time key, and its action. */
    public const ROUTES = [
        'employee.redeem' => self::ORDER,
        'employee.pay-code.store' => self::PAY_CODE,
        'employer.allocations.store' => self::GIVE,
        'employer.purchases.store' => self::BUY,
    ];

    public const NO_KEY = 'This page was out of date, so nothing was sent. Your answers are still here: check them and send again.';

    public const CHANGED = 'That form was already sent with other details, so nothing was done this time. This is a new form: check it and send it if you still want this.';

    public const REPLACED = 'This took too long and was stopped. Nothing was done. Check below before you try again.';

    public function __construct(private FormResults $results) {}

    /**
     * @param  array<string, mixed>  $asked  what was asked for, the organization it is for included; the same key with anything else is refused
     * @param  Closure(FormAttempt): ?RedirectResponse  $work  saves the record and calls finish() in the same transaction; returns null for the usual answer
     */
    public function once(Request $request, string $action, array $asked, Closure $work): Response
    {
        $key = FormKey::read($request->input(FormKey::FIELD), $action);
        if ($key === null) {
            return $this->refuse($action, self::NO_KEY);
        }
        $fingerprint = self::fingerprint($action, $asked);

        $claimed = $this->claim($key, $action, $fingerprint);
        if ($claimed instanceof FormSubmission) {
            return $this->repeat($claimed, $action, $fingerprint);
        }
        if ($claimed === null) {
            return $this->refuse($action, self::NO_KEY);
        }

        try {
            $response = $work($claimed);
        } catch (FormAttemptReplaced) {
            return $this->results->home($action)->with('error', self::REPLACED);
        } finally {
            // Refused or failed: nothing was saved, so the same form can be tried again. Does nothing once it is done.
            $claimed->release();
        }

        return $response ?? $this->results->show(FormSubmission::where('key_hash', $key->hash)->firstOrFail());
    }

    /** Scrambled with APP_KEY: a plain hash of a merchant and an amount could be guessed. */
    public static function fingerprint(string $action, array $asked): string
    {
        return hash_hmac('sha256', 'form-asked|'.$action.'|'.json_encode($asked, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Ours to do; or the submission that already has this key; or null when the page is too old to start anything. */
    private function claim(FormKey $key, string $action, string $fingerprint): FormAttempt|FormSubmission|null
    {
        $existing = FormSubmission::where('key_hash', $key->hash)->first();
        if ($existing === null) {
            if ($key->isTooOld()) {
                return null;
            }
            try {
                $new = FormSubmission::create(['key_hash' => $key->hash, 'owner' => FormKey::owner(), 'action' => $action,
                    'fingerprint' => $fingerprint, 'status' => FormSubmission::WORKING, 'attempt' => 1, 'claimed_at' => now()]);

                return new FormAttempt($new->id, 1);
            } catch (UniqueConstraintViolationException) {
                // The other request claimed it a moment ago. (Gone again: it failed just now.)
                $existing = FormSubmission::where('key_hash', $key->hash)->first();
                if ($existing === null) {
                    return null;
                }
            }
        }

        if (! $existing->looksDead() || ! hash_equals($existing->fingerprint, $fingerprint)) {
            return $existing;
        }

        // The first attempt died. Of two repeats at once, one takes over.
        $next = $existing->attempt + 1;
        $taken = FormSubmission::whereKey($existing->id)->where('status', FormSubmission::WORKING)->where('attempt', $existing->attempt)
            ->update(['attempt' => $next, 'claimed_at' => now()]);

        return $taken === 1 ? new FormAttempt($existing->id, $next) : ($existing->fresh() ?? $existing);
    }

    private function repeat(FormSubmission $first, string $action, string $fingerprint): Response
    {
        if ($first->owner !== FormKey::owner() || $first->action !== $action) {
            return $this->refuse($action, self::NO_KEY);
        }
        if (! hash_equals($first->fingerprint, $fingerprint)) {
            return $this->refuse($action, self::CHANGED);
        }

        return $first->isDone() ? $this->results->show($first, repeat: true)
            : redirect()->route('forms.checking', ['action' => $action, 'submission' => $first->id]);
    }

    private function refuse(string $action, string $why): RedirectResponse
    {
        return $this->results->home($action)->withInput()->with('error', $why);
    }
}
