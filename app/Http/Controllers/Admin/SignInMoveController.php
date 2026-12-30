<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SignInEmailChange;
use App\Services\Auth\PaymentProof;
use App\Services\Auth\SignInEmailChanges;
use App\Support\Confirmations;
use App\Support\EmailDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-In Moves (ADR 0061): for someone who left their job and can't sign in.
 * Platform admin only. The page never shows an address or what was answered.
 */
class SignInMoveController extends Controller
{
    public function __construct(private SignInEmailChanges $changes) {}

    public function index(): View
    {
        $all = SignInEmailChange::byLocalGoods()->with('user.employee.employer')->latest('id')->limit(100)->get();

        return view('admin.sign-in-moves', [
            'emailOn' => EmailDelivery::active(),
            'open' => $all->filter->isOpen(),
            'ended' => $all->reject->isOpen(),
            'needed' => PaymentProof::NEEDED,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(EmailDelivery::active(), 404);
        $data = $request->validate([
            'sign_in_email' => ['required', 'string', 'email:rfc', 'max:254'], 'new_email' => ['required', 'string', 'email:rfc', 'max:254', 'different:sign_in_email'],
        ], ['*.email' => 'Enter an email address like name@example.com.', 'new_email.different' => 'The new address must be a different one.']);
        try {
            $this->changes->start($request->user(), $data['sign_in_email'], $data['new_email']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput($request->only('sign_in_email', 'new_email'))->withErrors(['sign_in_email' => $e->getMessage()]);
        }

        return $this->toPage('status', 'Started. The old address got a notice, the new one got a link, and HR sees a question on People.');
    }

    /** The notice that starts the 14 days didn't go: try again. */
    public function notify(SignInEmailChange $signInEmailChange): RedirectResponse
    {
        abort_unless($signInEmailChange->isByLocalGoods(), 404);

        return $this->changes->startWait($signInEmailChange->id) ? $this->toPage('status', 'The 14 days have started.') : $this->toPage('error', 'The notice to the old address didn\'t go, so the 14 days haven\'t started.');
    }

    public function complete(Request $request, SignInEmailChange $signInEmailChange): Response
    {
        abort_unless($signInEmailChange->isByLocalGoods(), 404);
        if ($signInEmailChange->isReady() && ($ask = Confirmations::finishSignInMove($signInEmailChange)->unconfirmed($request))) {
            return $ask;
        }

        return $this->answer(fn () => $this->changes->complete($signInEmailChange, $request->user()), 'Moved. Every device was logged out, and the new address was told how to choose a password.');
    }

    public function stop(Request $request, SignInEmailChange $signInEmailChange): RedirectResponse
    {
        abort_unless($signInEmailChange->isByLocalGoods(), 404);

        return $this->answer(fn () => $this->changes->stop($signInEmailChange, $request->user()), 'Stopped. Nothing moved.');
    }

    private function answer(callable $do, string $done): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return $this->toPage('error', $e->getMessage());
        }

        return $this->toPage('status', $done);
    }

    private function toPage(string $key, string $message): RedirectResponse
    {
        return redirect()->route('admin.sign-in-moves')->with($key, $message);
    }
}
