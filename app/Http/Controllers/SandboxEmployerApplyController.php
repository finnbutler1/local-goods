<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Employers\ApplyController as EmployerApply;
use App\Models\EmployerApplication;
use App\Services\Employers\EmployerApplications;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Invitations\Invitations;
use App\Services\Sandbox\SandboxDistricts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "A new employer joins", inside a sandbox only (ADR 0047 step 8): the
 * sandbox's own employer sign-up, always on in Try it yourself whatever
 * EMPLOYER_SIGNUP_ENABLED says. It saves through the same
 * EmployerApplications::submit as the public form (the office address is
 * checked through the sandbox's capped address lookups), into the current
 * sandbox district (always a demo one), with a made-up @sandbox.invalid
 * email. No status link: this browser's session remembers the application,
 * and once the BID admin approves it, "Set up your sign-in" signs this same
 * browser in as the new HR admin. Its routes sit in the sandbox:active
 * group, so they 404 everywhere else.
 */
class SandboxEmployerApplyController extends Controller
{
    public const SESSION_KEY = 'sandbox_employer_application_id';

    public function create(Request $request, SandboxDistricts $districts): View|RedirectResponse
    {
        if (! $request->user()) {
            return redirect()->route('sandbox.home');
        }

        return view('sandbox.employer-apply', ['district' => $districts->current(), 'application' => $this->mine($request)]);
    }

    public function store(Request $request, SandboxDistricts $districts, EmployerApplications $applications, FormSubmissions $forms): View|Response
    {
        if (! $request->user()) {
            return redirect()->route('sandbox.home');
        }
        $district = $districts->current();
        if (filled($request->input(EmployerApply::HONEYPOT))) {
            return view('sandbox.employer-apply', ['district' => $district, 'application' => null]);
        }

        $data = $request->validate(EmployerApply::rules(), EmployerApply::messages());

        return $forms->once($request, FormSubmissions::SANDBOX_EMPLOYER, ['district' => $district->id] + $data, function (FormAttempt $attempt) use ($request, $applications, $data, $district) {
            $email = 'new-employer-'.Str::lower(Str::random(8)).'@sandbox.invalid';

            try {
                [$application] = $applications->submit([...$data, 'contact_email' => $email], $district, anyDistrict: true,
                    whenSaved: fn (EmployerApplication $application) => $attempt->finish(['id' => $application->id]));
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['office_address' => $e->getMessage()]);
            }
            $request->session()->put(self::SESSION_KEY, $application->id);

            return null;
        });
    }

    /** "Set up your sign-in": the same fresh invite as the public status page, accepted in this browser. */
    public function signIn(Request $request, EmployerApplications $applications): RedirectResponse
    {
        $application = $this->mine($request) ?? abort(404);

        try {
            $invitation = $applications->setUpSignIn($application);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('sandbox.employers.apply')->with('error', $e->getMessage());
        }
        $request->session()->put(InvitationAcceptController::SESSION_KEY, ['id' => $invitation->id, 'fingerprint' => Invitations::sessionFingerprint($invitation)]);

        return redirect()->route('invite.show');
    }

    private function mine(Request $request): ?EmployerApplication
    {
        return EmployerApplication::with(['events.actorUser', 'district.bid'])->find($request->session()->get(self::SESSION_KEY));
    }
}
