<?php

namespace App\Http\Controllers\Employers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\InvitationAcceptController;
use App\Models\District;
use App\Models\EmployerApplication;
use App\Services\Employers\EmployerApplications;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormKey;
use App\Services\Forms\FormSubmissions;
use App\Services\Forms\PublicForms;
use App\Services\Invitations\Invitations;
use App\Support\FormTimingToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Employer self sign-up (ADR 0047 §3, step 8), behind
 * EMPLOYER_SIGNUP_ENABLED. No account needed. Guards: the honeypot, the
 * timing token, a rate limit on the route, validation, and the office
 * address check (outside the district = nothing saved). No AI.
 *
 * The private status link is shown once, on the page after applying; we
 * send no email. The status page opens from that link (the token is after
 * the #, so it never reaches a server log) and keeps only the application
 * id in the session. Once approved, "Set up your sign-in" hands a fresh HR
 * admin invite to the invite accept flow through the session.
 */
class ApplyController extends Controller
{
    public const PROTOTYPE_NOTICE = 'Local Goods is a student prototype running in Stripe test mode. '
        .'Joining runs a pilot with no real money: nothing is charged and nothing is paid out.';

    public const PROTOTYPE_ACK = 'I understand this is a prototype in Stripe test mode with no real money';

    public const AUTHORITY_ACK = 'I can act for this organization';

    public const BID_SEES = 'The district\'s BID can see your organization\'s participation figures.';

    public const HONEYPOT = 'website';

    public const SESSION_KEY = 'employer_application_id';

    public const LINK_NOT_VALID = 'That status link isn\'t valid. Copy the whole link from the page you saw after applying, including everything after the # sign.';

    public const MAX_HEADCOUNT = 1_000_000;

    /** @return Collection<int, District> */
    public static function openDistricts(): Collection
    {
        return District::openToEmployerSignup()->with('bid')->orderBy('name')->get();
    }

    public function create(): View
    {
        return view('employers.apply.create', ['districts' => self::openDistricts(), 'started' => FormTimingToken::make()]);
    }

    public function store(Request $request, EmployerApplications $applications, FormSubmissions $forms): View|Response
    {
        if (filled($request->input(self::HONEYPOT))) {
            return view('employers.apply.sent', ['link' => null]);   // a bot: the same answer, nothing stored
        }
        if ($again = PublicForms::lost($request)) {
            return $again;
        }
        if (FormTimingToken::expired($request->input(FormTimingToken::FIELD))) {
            throw ValidationException::withMessages(['form' => 'This form was open too long, or something went wrong. Check your answers and press Send again.']);
        }
        if (FormTimingToken::tooFast($request->input(FormTimingToken::FIELD))) {
            return view('employers.apply.sent', ['link' => null]);
        }

        $open = self::openDistricts();
        $data = $request->validate(self::rules() + [
            'district_id' => ['required', 'integer', Rule::in($open->pluck('id')->all())],
            'contact_email' => ['required', 'string', 'email:rfc', 'max:254'],
        ], self::messages());

        // Sent twice, or refreshed: the same application and the same private link (ADR 0052).
        return $forms->once($request, FormSubmissions::EMPLOYER_APPLICATION, $data, function (FormAttempt $attempt) use ($request, $applications, $data, $open) {
            try {
                $applications->submit($data, $open->firstWhere('id', (int) $data['district_id']), token: FormKey::linkToken($request->input(FormKey::FIELD)),
                    whenSaved: fn (EmployerApplication $application) => $attempt->finish(['id' => $application->id]));
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages([$e->getMessage() === EmployerApplications::DISTRICT_CLOSED ? 'district_id' : 'office_address' => $e->getMessage()]);
            }

            return null;
        });
    }

    /** The fields both forms ask (the sandbox one adds no email and no district). */
    public static function rules(): array
    {
        return [
            'organization_name' => ['required', 'string', 'max:120'],
            'office_address' => ['required', 'string', 'max:200'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_title' => ['required', 'string', 'min:2', 'max:120'],
            'headcount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_HEADCOUNT],
            'prototype' => ['accepted'],
            'authority' => ['accepted'],
        ];
    }

    public static function messages(): array
    {
        return [
            'organization_name.required' => 'Enter your organization\'s name.',
            'office_address.required' => 'Enter your office address in DC.',
            'contact_name.required' => 'Enter your full name.',
            'contact_title.required' => 'Enter your job title.',
            'headcount.required' => 'Enter about how many people work at this office.',
            'headcount.integer' => 'Enter a whole number, like 120.',
            'headcount.min' => 'Enter a whole number, like 120.',
            'district_id.required' => 'Choose the district your office is in.',
            'district_id.in' => 'Choose one of the districts in the list.',
            'contact_email.required' => 'Enter your work email.',
            'contact_email.email' => 'Enter an email address like name@example.com.',
            'prototype.accepted' => 'Tick "'.self::PROTOTYPE_ACK.'" to apply.',
            'authority.accepted' => 'Tick "'.self::AUTHORITY_ACK.'" to apply.',
        ];
    }

    public function status(Request $request): View
    {
        $application = EmployerApplication::with(['events.actorUser', 'district.bid'])->find($request->session()->get(self::SESSION_KEY));

        return view('employers.apply.status', ['application' => $application]);
    }

    /** The link's key ("<id>.<token>", or the whole link pasted) opens the status page for this browser session. */
    public function open(Request $request): RedirectResponse
    {
        $link = (string) $request->validate(['link' => ['required', 'string', 'max:500']])['link'];
        $application = EmployerApplications::forKey(str_contains($link, '#') ? substr($link, strrpos($link, '#') + 1) : $link);

        if ($application === null) {
            throw ValidationException::withMessages(['link' => self::LINK_NOT_VALID]);
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $application->id);

        return redirect()->route('employers.apply.status');
    }

    /** "Set up your sign-in": a fresh HR admin invite, handed to the accept flow through the session. */
    public function setUpSignIn(Request $request, EmployerApplications $applications): RedirectResponse
    {
        $application = EmployerApplication::find($request->session()->get(self::SESSION_KEY)) ?? abort(404);

        try {
            $invitation = $applications->setUpSignIn($application);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('employers.apply.status')->with('error', $e->getMessage());
        }

        $request->session()->put(InvitationAcceptController::SESSION_KEY, ['id' => $invitation->id, 'fingerprint' => Invitations::sessionFingerprint($invitation)]);

        return redirect()->route('invite.show');
    }
}
