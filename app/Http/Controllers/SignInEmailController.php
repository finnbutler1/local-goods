<?php

namespace App\Http\Controllers;

use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Auth\SignInEmail;
use App\Services\Auth\SignInEmailChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * "Sign-in email" (ADR 0061): an employee adds a personal email, or moves
 * their sign-in to it. Their password every time. Not there (404) while email
 * is off, for shared demo logins, judges and sandboxes (SignInEmailChanges::mayUse).
 */
class SignInEmailController extends Controller
{
    public function __construct(private SignInEmailChanges $changes) {}

    public function show(Request $request): View
    {
        $user = $this->person($request);

        return view('account.sign-in-email', [
            'user' => $user,
            'personal' => SignInEmail::personal($user),
            'trusted' => $user->sign_in_email_untrusted_at === null,
            'isTheirOwn' => SignInEmail::isTheirOwn($user),
            'open' => SignInEmailChanges::openFor($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->person($request);
        $data = $this->validated($request, [
            'kind' => ['required', Rule::in([SignInEmailChange::PERSONAL, SignInEmailChange::MOVE])],
            'new_email' => ['required', 'string', 'email:rfc', 'max:254'],
        ]);
        try {
            $done = $this->changes->ask($user, $data['kind'], $data['new_email'], $request);
        } catch (InvalidArgumentException $e) {
            return back()->withInput($request->only('kind', 'new_email'))->withErrors(['new_email' => $e->getMessage()], 'signInEmail');
        }

        return $done ? $this->toPage('status', 'Done. From now on, sign in with your personal email and the same password.') : $this->toPage('notice', SignInEmailChanges::SENT);
    }

    /** The link from the email lands here, signed in or not. The part after # never reaches the server until the page posts it. */
    public function openLink(Request $request): View
    {
        return view('account.confirm-sign-in-email', ['signedIn' => SignInEmailChanges::mayUse($request->user())]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $this->person($request);
        try {
            $done = $this->changes->confirm($user, $request->validate(['link' => ['required', 'string', 'max:500']])['link'], $request);
        } catch (InvalidArgumentException $e) {
            return $this->toPage('error', $e->getMessage());
        }

        return $this->toPage('status', $done->kind === SignInEmailChange::PERSONAL
            ? 'Your personal email is confirmed. Links about your account go there from now on.'
            : 'Done. From now on, sign in with your new address and the same password. Every other device was logged out.');
    }

    /** Stops whatever is open: their own, or a move Local Goods was asked for. */
    public function stop(Request $request): RedirectResponse
    {
        $user = $this->person($request);
        $open = SignInEmailChanges::openFor($user);
        try {
            $open !== null && $this->changes->stop($open, $user);
        } catch (InvalidArgumentException) {
            // Ended a moment ago: the page shows how it stands.
        }

        return $this->toPage('status', 'Stopped. Your sign-in stays as it is.');
    }

    /** "This mailbox is mine to use": the one way a sign-in address is trusted again. */
    public function trust(Request $request, SignInEmail $signIn): RedirectResponse
    {
        $user = $this->person($request);
        $this->validated($request, ['mine' => ['accepted']], ['mine.accepted' => 'Tick the box if only you can read that mailbox.'], 'trustEmail');
        $signIn->trustAgain($user);

        return $this->toPage('status', 'Password links can go to '.$user->email.' again.');
    }

    /** "Not now" on the wallet's invitation to add a personal email. The page stays under Your Account. */
    public function later(Request $request): RedirectResponse
    {
        $this->person($request)->forceFill(['personal_email_asked_at' => now()])->save();

        return redirect()->route('employee.wallet');
    }

    /** Should the wallet invite this person to add a personal email? */
    public static function invites(User $user): bool
    {
        return $user->personal_email_asked_at === null && SignInEmail::personal($user) === null && SignInEmailChanges::mayUse($user);
    }

    private function person(Request $request): User
    {
        abort_unless(SignInEmailChanges::mayUse($request->user()), 404);

        return $request->user();
    }

    /** @return array<string, mixed> with the password checked */
    private function validated(Request $request, array $rules, array $messages = [], string $bag = 'signInEmail'): array
    {
        $field = $bag === 'trustEmail' ? 'trust_password' : 'sign_in_password';

        return $request->validateWithBag($bag, $rules + [$field => ['required', 'string', 'current_password:web']], $messages + [
            'new_email.*' => 'Enter an email address like name@example.com.',
            $field.'.required' => 'Enter your current password.', $field.'.current_password' => 'That is not your current password.',
        ]);
    }

    private function toPage(string $key, string $message): RedirectResponse
    {
        return redirect()->route('sign-in-email')->with($key, $message);
    }
}
