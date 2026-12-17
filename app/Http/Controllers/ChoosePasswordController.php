<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Support\EmailDelivery;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where an emailed reset link lands (ADR 0047 step 10): /password/new#<token>.
 * The token stays after #, so it never reaches a server log or a URL path;
 * resources/js/app.js moves it into the form. Without JavaScript the person
 * pastes the whole link (or the part after #) into the form, the same as
 * the invite page; the server takes the token from it and never shows the
 * pasted link back. A form with a mistake is shown again with the token in
 * its hidden field (page body only, never cached). 404 while email is off.
 */
class ChoosePasswordController extends Controller
{
    use PasswordValidationRules;

    public const LINK_NOT_VALID = 'That link doesn\'t work any more, or it\'s for a different email address. Ask for a new link.';

    public const PASTE_THE_LINK = 'Paste the link from your email.';

    public function show(): \Illuminate\View\View
    {
        abort_unless(EmailDelivery::active(), 404);

        return view('auth.choose-password', ['token' => '', 'email' => '']);
    }

    public function store(Request $request, ResetUserPassword $reset): Response
    {
        abort_unless(EmailDelivery::active(), 404);

        $pasted = trim((string) $request->input('reset_link', ''));
        $token = (string) $request->input('token', '') ?: Str::afterLast($pasted, '#');
        if (! preg_match('/^[A-Za-z0-9]{20,100}$/', $token)) {
            $token = '';
        }

        $validator = Validator::make($request->only('email', 'password', 'password_confirmation'), [
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => $this->passwordRules(),
        ]);
        if ($token === '') {
            $validator->after(fn ($v) => $v->errors()->add('reset_link', self::PASTE_THE_LINK));
        }
        if ($validator->fails()) {
            return $this->again($request, $token, $validator->errors()->toArray());
        }

        try {
            $status = Password::broker()->reset(
                ['email' => Str::lower($request->input('email')), 'token' => $token, 'password' => $request->input('password'), 'password_confirmation' => $request->input('password_confirmation')],
                function (User $user) use ($request, $reset) {
                    $reset->reset($user, $request->only('password', 'password_confirmation'));
                    event(new PasswordReset($user));
                },
            );
        } catch (ValidationException) {
            $status = null;   // a demo login, judge or removed login: the same answer as a bad link
        }

        if ($status !== Password::PASSWORD_RESET) {
            return $this->again($request, '', ['email' => [self::LINK_NOT_VALID]]);
        }

        return redirect()->route('login')->with('status', 'Your password was changed. Log in with your new password.');
    }

    /** @param  array<string, list<string>>  $errors */
    private function again(Request $request, string $token, array $errors): Response
    {
        // Shared, so <x-field> and <x-error-summary> read them as after a redirect.
        View::share('errors', (new ViewErrorBag)->put('default', new MessageBag($errors)));

        return response()->view('auth.choose-password', [
            'token' => $token,
            'email' => (string) $request->input('email', ''),
        ], 422)->header('Cache-Control', 'no-store');
    }
}
