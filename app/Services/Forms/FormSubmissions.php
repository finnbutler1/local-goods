<?php

namespace App\Services\Forms;

use App\Models\FormSubmission;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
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

    public const MONTHLY = 'monthly-gifts';

    public const BUILDING_GIFT = 'building-gift';

    public const BUY = 'buy-credits';

    public const CONTACT = 'contact';

    public const SHOP_APPLICATION = 'shop-application';

    public const EMPLOYER_APPLICATION = 'employer-application';

    public const SANDBOX_SHOP = 'sandbox-shop';

    public const SANDBOX_EMPLOYER = 'sandbox-employer';

    public const FEEDBACK = 'feedback';

    public const ROSTER = 'roster';

    public const UPLOAD = 'employee-list';

    public const GROUP = 'group';

    public const PAYROLL_CORRECTION = 'payroll-correction';

    public const MENU_ITEM = 'menu-item';

    public const SHOP_CHANGE = 'shop-change';

    public const CHANGELOG = 'changelog';

    public const CONTACT_REPLY = 'contact-reply';

    public const COLLUSION_EXAMPLE = 'collusion-example';

    public const CANDIDATE = 'candidate-decision';

    public const SWEEP = 'sweep';

    public const EMPLOYER_INVITE = 'employer-invite';

    public const BID_INVITE = 'bid-invite';

    public const ADMIN_INVITE = 'admin-invite';

    public const EMPLOYER_NEW_LINK = 'employer-new-link';

    public const BID_NEW_LINK = 'bid-new-link';

    public const ADMIN_NEW_LINK = 'admin-new-link';

    public const REFUND_ORDER = 'refund-order';

    public const REFUND_SALE = 'refund-sale';

    public const PAYOUT_QUESTION = 'payout-question';

    public const REFUND_CREDITS = 'refund-credits';

    /** Every route that takes a one-time key, and its action. */
    public const ROUTES = [
        'employee.redeem' => self::ORDER,
        'employee.pay-code.store' => self::PAY_CODE,
        'employer.allocations.store' => self::GIVE,
        'employer.monthly.store' => self::MONTHLY,
        'building.give.store' => self::BUILDING_GIFT,
        'employer.purchases.store' => self::BUY,
        'contact.store' => self::CONTACT,
        'apply.store' => self::SHOP_APPLICATION,
        'employers.apply.store' => self::EMPLOYER_APPLICATION,
        'sandbox.apply.store' => self::SANDBOX_SHOP,
        'sandbox.employers.apply.store' => self::SANDBOX_EMPLOYER,
        'feedback.store' => self::FEEDBACK,
        'employer.roster.store' => self::ROSTER,
        'employer.upload.store' => self::UPLOAD,
        'employer.groups.store' => self::GROUP,
        'employer.payroll-tax.corrections.store' => self::PAYROLL_CORRECTION,
        'merchant.menu.store' => self::MENU_ITEM,
        'merchant.details.store' => self::SHOP_CHANGE,
        'admin.changelog.store' => self::CHANGELOG,
        'admin.contact.reply' => self::CONTACT_REPLY,
        'bid-admin.collusion-example' => self::COLLUSION_EXAMPLE,
        'bid-admin.merchants.decide' => self::CANDIDATE,
        'admin.operating.sweep' => self::SWEEP,
        'employer.invitations.store' => self::EMPLOYER_INVITE,
        'bid-admin.invitations.store' => self::BID_INVITE,
        'admin.invitations.store' => self::ADMIN_INVITE,
        'employer.invitations.renew' => self::EMPLOYER_NEW_LINK,
        'bid-admin.invitations.renew' => self::BID_NEW_LINK,
        'admin.invitations.renew' => self::ADMIN_NEW_LINK,
        'employee.correction.store' => self::REFUND_ORDER,
        'merchant.correction.redemption' => self::REFUND_SALE,
        'merchant.correction.payout' => self::PAYOUT_QUESTION,
        'employer.correction.store' => self::REFUND_CREDITS,
    ];

    /** The same for the routes the shared invite and refund-request code serves. */
    public static function actionOf(Request $request): string
    {
        return self::ROUTES[$request->route()->getName()];
    }

    public const NO_KEY = 'This page was out of date, so nothing was sent. Your answers are still here: check them and send again.';

    public const CHANGED = 'That form was already sent with other details, so nothing was done this time. This is a new form: check it and send it if you still want this.';

    public const REPLACED = 'This took too long and was stopped. Nothing was done. Check below before you try again.';

    public function __construct(private FormResults $results) {}

    /**
     * @param  array<string, mixed>  $asked  what was asked for, the organization it is for included; the same key with anything else is refused
     * @param  Closure(FormAttempt): ?Response  $work  saves the record and calls finish() in the same transaction; returns null for the usual answer
     *
     * On a public form, call PublicForms::lost() before validating: it keeps the answers of a visitor whose session is gone.
     */
    public function once(Request $request, string $action, array $asked, Closure $work): Response
    {
        $key = FormKey::read($request->input(FormKey::FIELD), $action);
        if ($key === null) {
            return $this->refuse($request, $action, self::NO_KEY);
        }
        $fingerprint = self::fingerprint($action, $asked);

        $claimed = $this->claim($key, $action, $fingerprint);
        if ($claimed instanceof FormSubmission) {
            return $this->repeat($request, $claimed, $action, $fingerprint);
        }
        if ($claimed === null) {
            return $this->refuse($request, $action, self::NO_KEY);
        }

        try {
            $response = $work($claimed);
        } catch (FormAttemptReplaced) {
            return $this->results->home($action)->with('error', self::REPLACED);
        } finally {
            // Refused or failed: nothing was saved, so the same form can be tried again. Does nothing once it is done.
            $claimed->release();
        }

        return $response ?? $this->results->show(FormSubmission::where('key_hash', $key->hash)->firstOrFail(), sentKey: $request->input(FormKey::FIELD));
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

    private function repeat(Request $request, FormSubmission $first, string $action, string $fingerprint): Response
    {
        if ($first->owner !== FormKey::owner() || $first->action !== $action) {
            return $this->refuse($request, $action, self::NO_KEY);
        }
        if (! hash_equals($first->fingerprint, $fingerprint)) {
            return $this->refuse($request, $action, self::CHANGED);
        }

        $sent = $request->input(FormKey::FIELD);
        if ($first->isDone()) {
            return $this->results->show($first, repeat: true, sentKey: $sent);
        }
        $checking = redirect()->route('forms.checking', ['action' => $action, 'submission' => $first->id]);

        // The checking page needs the key to show an application's private link. An encrypted cookie: the
        // first request, still running, saves the session last and would lose anything put there now.
        return in_array($action, [self::SHOP_APPLICATION, self::EMPLOYER_APPLICATION], true)
            ? $checking->withCookie(cookie(FormKey::FIELD, $sent, 10, '/checking')) : $checking;
    }

    /** Nothing was done; the form again, with the answers. */
    private function refuse(Request $request, string $action, string $why): Response
    {
        return PublicForms::has($request) ? PublicForms::again($request, $why)
            : $this->results->home($action)->withInput($request->except('list'))->with('error', $why);   // an uploaded list never goes in the session
    }
}
