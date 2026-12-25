<?php

namespace App\Http\Controllers;

use App\Enums\ContactSenderType;
use App\Models\ContactMessage;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Forms\PublicForms;
use App\Support\FormTimingToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public Contact page. Messages are stored in contact_messages for the
 * platform admin's inbox (/admin/contact) and never emailed. Spam guards: a
 * honeypot field (as on /apply), a timing token (an encrypted time the form
 * was shown: sent in under MIN_SECONDS looks like a bot, older than
 * MAX_SECONDS is refused), a per-visitor rate limit on the route, and
 * validation. A bot that trips the honeypot or the timing check sees the same
 * success message and nothing is stored.
 */
class ContactController extends Controller
{
    /** A field people never see; only a bot fills it in. */
    public const HONEYPOT = 'website';

    /** The encrypted time the form was shown. */
    public const STARTED = FormTimingToken::FIELD;

    public const MIN_SECONDS = FormTimingToken::MIN_SECONDS;

    public const MAX_SECONDS = FormTimingToken::MAX_SECONDS;

    public const UTM_FIELDS = ['utm_source', 'utm_medium', 'utm_campaign'];

    /** Letters, digits, spaces and . _ - + only: anything else in a UTM value is dropped. */
    public const UTM_PATTERN = '/^[A-Za-z0-9 ._\-+]{1,100}$/';

    public const SENT = 'Thanks, your message was sent. We reply by email, usually within two working days.';

    public const FORM_EXPIRED = 'This form was open too long, or something went wrong. Check your message and press Send again.';

    public function create(Request $request): View
    {
        return view('contact.create', [
            'started' => self::startedToken(),
            'utm' => self::utmFrom($request->only(self::UTM_FIELDS)),
        ]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        // A bot filled the hidden field: answer as if all went well, store nothing.
        if (filled($request->input(self::HONEYPOT))) {
            return $this->sent();
        }

        if ($again = PublicForms::lost($request)) {
            return $again;
        }

        $shownAt = self::shownAt($request->input(self::STARTED));
        if ($shownAt === null || now()->getTimestamp() - $shownAt > self::MAX_SECONDS) {
            throw ValidationException::withMessages(['form' => self::FORM_EXPIRED]);
        }
        // Filled in faster than a person could: the same answer as the honeypot.
        if (now()->getTimestamp() - $shownAt < self::MIN_SECONDS) {
            return $this->sent();
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'organisation' => ['nullable', 'string', 'max:150'],
            'sender_type' => ['required', Rule::enum(ContactSenderType::class)],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'name.required' => 'Enter your name.',
            'name.max' => 'Your name can be up to 100 characters.',
            'email.required' => 'Enter your email address, so we can reply.',
            'email.email' => 'Enter an email address like name@example.com.',
            'email.max' => 'Your email address can be up to 254 characters.',
            'organisation.max' => 'The organisation can be up to 150 characters.',
            'sender_type.required' => 'Choose which of these describes you best.',
            'sender_type.enum' => 'Choose one of the options in the list.',
            'message.required' => 'Write your message.',
            'message.min' => 'Tell us a little more: at least 10 characters.',
            'message.max' => 'Your message can be up to 2,000 characters.',
        ]);

        $data += self::utmFrom($request->only(self::UTM_FIELDS));

        return $forms->once($request, FormSubmissions::CONTACT, $data, function (FormAttempt $attempt) use ($data) {
            DB::transaction(fn () => $attempt->finish(['id' => ContactMessage::create($data)->id]));

            return null;
        });
    }

    public static function startedToken(): string
    {
        return FormTimingToken::make();
    }

    /** When the form was shown (Unix time), or null if the token is missing or not ours. */
    public static function shownAt(mixed $token): ?int
    {
        return FormTimingToken::shownAt($token);
    }

    /**
     * The UTM values worth keeping: trimmed, and only if they match UTM_PATTERN.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     */
    public static function utmFrom(array $input): array
    {
        $utm = [];
        foreach (self::UTM_FIELDS as $field) {
            $value = $input[$field] ?? null;
            $value = is_string($value) ? trim($value) : '';
            $utm[$field] = preg_match(self::UTM_PATTERN, $value) ? $value : null;
        }

        return $utm;
    }

    /** Back to an empty form with the success message. */
    private function sent(): RedirectResponse
    {
        return redirect()->route('contact')->with('status', self::SENT);
    }
}
