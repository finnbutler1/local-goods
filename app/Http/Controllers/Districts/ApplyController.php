<?php

namespace App\Http\Controllers\Districts;

use App\Enums\EmailSendStatus;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\MerchantApplication;
use App\Services\Districts\ApplicantAnswers;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\MerchantApplications;
use App\Services\Email\ApplicationEmailConfirmation;
use App\Services\Email\EmailVerification;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormKey;
use App\Services\Forms\FormSubmissions;
use App\Services\Forms\PublicForms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Apply to join" for independent shops (ADR 0031): no account needed,
 * limited per IP and guarded by a honeypot field. The shop applies to one
 * of the districts the platform admin has opened (ADR 0047 step 9); with
 * exactly one open the page shows no choice, with none it says so and
 * saves nothing. An address DC finds outside that district saves nothing.
 * The private status link
 * is shown once, on the page after applying, and is never emailed. The status
 * page opens from that link (the token is after the #, so it never reaches
 * a server log) and keeps only the application id in the session.
 */
class ApplyController extends Controller
{
    public const PROTOTYPE_NOTICE = 'Local Goods is a student prototype in a contest, running in Stripe test mode. '
        .'Applying does not enroll your business in a real program and no money will move.';

    public const ACKNOWLEDGEMENT = 'I understand this is a prototype';

    /** A field people never see; only a bot fills it in. */
    public const HONEYPOT = 'website';

    public const SESSION_KEY = 'merchant_application_id';

    public const LINK_NOT_VALID = 'That status link isn\'t valid. Copy the whole link from the page you saw after applying, including everything after the # sign.';

    public const NONE_OPEN = 'No district is taking applications from shops right now. Please check back later.';

    /** @return Collection<int, District> */
    public static function openDistricts(): Collection
    {
        return District::openToMerchantApplications()->orderBy('name')->get();
    }

    public function create(Request $request): View
    {
        $previous = self::declined($request);

        return view('apply.create', ['districts' => self::openDistricts(), 'previous' => $previous,
            'typed' => $previous === null ? [] : ApplicantAnswers::asTyped($previous)]);
    }

    /** "Apply again" (ADR 0058): the declined application whose status page is open in this browser. Never one named by the form itself. */
    private static function declined(Request $request): ?MerchantApplication
    {
        return $request->boolean('again')
            ? MerchantApplication::where('status', MerchantApplication::DECLINED)->find($request->session()->get(self::SESSION_KEY)) : null;
    }

    public function store(Request $request, MerchantApplications $applications, FormSubmissions $forms, ApplicationEmailConfirmation $confirmation): View|Response
    {
        // A bot filled the hidden field: answer as if all went well, store nothing.
        if (filled($request->input(self::HONEYPOT))) {
            return view('apply.sent', ['link' => null]);
        }

        if ($again = PublicForms::lost($request)) {
            return $again;
        }

        $open = self::openDistricts();
        if ($open->isEmpty()) {
            return $this->create($request);   // nothing to apply to: nothing saved
        }
        // One open district: an old tab (or a form with no choice) still lands there.
        if ($open->count() === 1 && ! $request->filled('district_id')) {
            $request->merge(['district_id' => $open->first()->id]);
        }

        $data = $request->validate([
            'district_id' => ['required', 'integer', Rule::in($open->pluck('id')->all())],
            ...ApplicantAnswers::rules(),
            'prototype' => ['accepted'],
        ], [
            'prototype.accepted' => 'Tick "'.self::ACKNOWLEDGEMENT.'" to apply.',
            ...ApplicantAnswers::messages(),
            'district_id.required' => 'Choose the district your shop is in.',
            'district_id.in' => 'Choose one of the districts in the list.',
        ], ApplicantAnswers::attributes());
        $previous = self::declined($request);

        // Sent twice, or refreshed: the same application and the same private link (ADR 0052).
        return $forms->once($request, FormSubmissions::SHOP_APPLICATION, $data + ['after' => $previous?->id], function (FormAttempt $attempt) use ($request, $applications, $confirmation, $data, $open, $previous) {
            try {
                [$application] = $applications->applyFromForm($data, $open->firstWhere('id', (int) $data['district_id']), token: FormKey::linkToken($request->input(FormKey::FIELD)),
                    whenSaved: fn (MerchantApplication $application) => $attempt->finish(['id' => $application->id]), previous: $previous);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages([$e->getMessage() === MerchantApplications::DISTRICT_CLOSED ? 'district_id' : 'address' => $e->getMessage()]);
            }
            $confirmation->send($application);   // email off = nothing

            return null;
        });
    }

    public function status(Request $request): View
    {
        $application = MerchantApplication::with(['events.actorUser', 'district'])->find($request->session()->get(self::SESSION_KEY));

        return view('apply.status', ['application' => $application, 'emailNeeded' => $application !== null && ApplicationEmailConfirmation::isNeeded($application)]);
    }

    /** Correct the answers before a decision, or add the ones an older application lacks (ADR 0058). Only from the open status page. */
    public function edit(Request $request): View|RedirectResponse
    {
        $application = $this->opened($request);
        if (! $application->isOpen()) {
            return redirect()->route('apply.status')->with('notice', MerchantApplications::MOVED_ON);
        }

        return view('apply.edit', ['application' => $application, 'typed' => ApplicantAnswers::asTyped($application)]);
    }

    public function correct(Request $request, MerchantApplications $applications, ApplicationEmailConfirmation $confirmation): RedirectResponse
    {
        $application = $this->opened($request);
        $data = $request->validate(ApplicantAnswers::rules(), ApplicantAnswers::messages(), ApplicantAnswers::attributes());

        try {
            $changed = $applications->correct($application, $data);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === MerchantApplications::OUTSIDE) {
                throw ValidationException::withMessages(['address' => $e->getMessage()]);
            }

            return redirect()->route('apply.status')->with('error', $e->getMessage());
        }
        if (! $changed) {
            return redirect()->route('apply.status')->with('notice', 'Your answers are the same as before, so nothing changed.');
        }
        $emailed = $confirmation->send($application->refresh()) === EmailSendStatus::Sent;

        return redirect()->route('apply.status')->with('status', 'Your new answers are saved and signed. The checks start again.'.($emailed ? ' '.self::EMAIL_SENT : ''));
    }

    public const EMAIL_SENT = 'We sent you an email to confirm your address.';

    /** Another confirmation email, to the address on the application. */
    public function resendEmail(Request $request, ApplicationEmailConfirmation $confirmation): RedirectResponse
    {
        $sent = $confirmation->send($this->opened($request)) === EmailSendStatus::Sent;

        return redirect()->route('apply.status')->with($sent ? 'status' : 'notice', $sent ? self::EMAIL_SENT : 'No email was sent. You can try again later; the person reviewing your application can also decide without it.');
    }

    private function opened(Request $request): MerchantApplication
    {
        $application = MerchantApplication::find($request->session()->get(self::SESSION_KEY));
        abort_if($application === null, 404);

        return $application;
    }

    /** The link in the confirmation email: only a button. The route is signed. */
    public function showEmail(Request $request, MerchantApplication $application, string $hash): View
    {
        return view('apply.confirm-email', ['done' => null, 'action' => $request->fullUrl()]);
    }

    public function confirmEmail(MerchantApplication $application, string $hash, ApplicationChecks $checks): View
    {
        if ($done = ApplicationEmailConfirmation::confirm($application, $hash)) {
            $checks->emailConfirmed($application);
        }

        return view('apply.confirm-email', ['done' => $done, 'action' => null]);
    }

    /** The link's key ("<id>.<token>", or the whole link pasted) opens the status page for this browser session. */
    public function open(Request $request): RedirectResponse
    {
        $link = (string) $request->validate(['link' => ['required', 'string', 'max:500']])['link'];
        $application = MerchantApplications::forKey(str_contains($link, '#') ? substr($link, strrpos($link, '#') + 1) : $link);

        if ($application === null) {
            throw ValidationException::withMessages(['link' => self::LINK_NOT_VALID]);
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $application->id);

        return redirect()->route('apply.status');
    }

    /** Step 4: sign in as the new merchant and go on to Stripe. Only from the open status page. */
    public function signIn(Request $request, MerchantApplications $applications, EmailVerification $verification): RedirectResponse
    {
        $application = $this->opened($request);

        try {
            $user = $applications->startOnboarding($application);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('apply.status')->with('error', $e->getMessage());
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $application->id);

        // After the account's transaction committed (ADR 0047 step 10); off = nothing.
        $confirm = $verification->send($user) === EmailSendStatus::Sent;

        return redirect()->route('merchant.dashboard')->with('status', 'Signed in as '.$application->business_name.'. Next: '
            .($confirm ? 'confirm your email with the link we just sent, then set up payouts with Stripe (test mode).' : 'set up payouts with Stripe (test mode).'));
    }
}
