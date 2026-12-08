<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * One action that can't be undone, and the words that ask before it happens.
 *
 * The same object feeds the <x-confirm> dialog and the confirmation page the
 * server shows when a request arrives without the confirmation (JavaScript
 * off, or a stray request), so the two can never say different things.
 *
 * A request is confirmed only when its `confirmed` field equals this action's
 * key exactly. Controllers call unconfirmed() after validation and their own
 * permission checks, and before anything changes:
 *
 *     if ($ask = Confirmations::cancelPurchase($purchase)->unconfirmed($request)) return $ask;
 */
final readonly class Confirmation
{
    public const FIELD = 'confirmed';

    public const KEEP_LABEL = 'Keep it';

    /** Never copied into the confirmation page as hidden fields, whatever the form sent. */
    public const NEVER_REPOSTED = [
        '_token', self::FIELD,
        'password', 'password_confirmation', 'current_password',
        'code', 'recovery_code', 'token',
    ];

    /** Field names containing any of these are never copied either. */
    public const NEVER_REPOSTED_PARTS = ['password', 'secret', 'token'];

    public function __construct(
        public string $key,
        public string $title,
        public string $sentence,
        public string $confirmLabel,
        public string|int|null $subject = null,
    ) {}

    /** The dialog's id on a page: unique per action and subject. */
    public function dialogId(): string
    {
        return 'confirm-'.$this->key.($this->subject !== null ? '-'.Str::slug((string) $this->subject) : '');
    }

    /** The id the action's form carries, so the dialog's button can submit it from anywhere. */
    public function formId(): string
    {
        return $this->dialogId().'-form';
    }

    public function isConfirmedBy(Request $request): bool
    {
        return $request->input(self::FIELD) === $this->key;
    }

    /** Null when the request is confirmed; otherwise the page that asks, and nothing has changed. */
    public function unconfirmed(Request $request): ?Response
    {
        return $this->isConfirmedBy($request) ? null : $this->page($request);
    }

    public function page(Request $request): Response
    {
        return response()->view('confirm', [
            'confirmation' => $this,
            'action' => $request->url(),
            // The real method (DELETE for "Remove", two-step off), however it was sent.
            'method' => strtoupper($request->method()),
            'fields' => self::repostable(Arr::except($request->post(), ['_method'])),
            'back' => url()->previous() !== $request->url() ? url()->previous() : url('/'),
        ]);
    }

    /**
     * The fields to send again, as name => value with bracketed names
     * ("items[3]"), leaving out tokens, passwords, codes and secrets.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<string, string>
     */
    public static function repostable(array $input): array
    {
        $fields = [];
        foreach (Arr::dot(self::withoutSecrets($input)) as $dotted => $value) {
            if (is_array($value) || is_object($value)) {
                continue; // an empty array: nothing to send
            }
            $parts = explode('.', (string) $dotted);
            $name = array_shift($parts).implode('', array_map(fn ($p) => "[{$p}]", $parts));
            $fields[$name] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        return $fields;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function withoutSecrets(array $input): array
    {
        $kept = [];
        foreach ($input as $name => $value) {
            if (self::isSecret((string) $name)) {
                continue;
            }
            $kept[$name] = is_array($value) ? self::withoutSecrets($value) : $value;
        }

        return $kept;
    }

    private static function isSecret(string $name): bool
    {
        $lower = strtolower($name);

        return in_array($lower, self::NEVER_REPOSTED, true) || Str::contains($lower, self::NEVER_REPOSTED_PARTS);
    }
}
