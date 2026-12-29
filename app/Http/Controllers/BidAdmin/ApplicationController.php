<?php

namespace App\Http\Controllers\BidAdmin;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use App\Services\Email\ApplicationEmails;
use App\Services\Forms\FormResults;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\Districts\DistrictMap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Merchant applications for the BID admin (ADR 0031): the queue, and for
 * each one the facts, where the address is on the district map, the AI's
 * suggestion and the decision. Run the eligibility check asks Merchant
 * Eligibility Matching (one AI call), so it is throttled. Only a BID or
 * platform admin approves or declines; judges see it read-only with the
 * contact email masked.
 *
 * A BID admin sees and decides only applications to join their own
 * district; another district's answers 404 (MerchantApplicationPolicy,
 * ADR 0047 step 2). The platform admin sees every district.
 */
class ApplicationController extends Controller
{
    public function index(Request $request, CurrentOrganization $current): View
    {
        $district = $current->listDistrict();
        // A district with no BID row: only the platform admin reviews its applications (ADR 0047 step 9, decision 15).
        $noBid = $district !== null && $district->bid === null && ! $request->user()->hasRole(Role::PlatformAdmin);
        $applications = MerchantApplication::with('district')
            ->when($district, fn ($q) => $q->inDistrict($district))
            ->when($noBid, fn ($q) => $q->whereRaw('1 = 0'))
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', [MerchantApplication::ELIGIBILITY_CHECKED, MerchantApplication::APPLIED])
            ->latest('id')->get();

        return view('bid-admin.applications.index', [
            'applications' => $applications,
            'waiting' => $applications->whereIn('status', [MerchantApplication::APPLIED, MerchantApplication::ELIGIBILITY_CHECKED])->count(),
            'noBid' => $noBid,
            'everyDistrict' => $district === null,
        ]);
    }

    public function show(MerchantApplication $application): View
    {
        Gate::authorize('view', $application);
        $application->load(['events.actorUser', 'district', 'merchant', 'previous']);
        $hasPoint = $application->latitude !== null;

        return view('bid-admin.applications.show', [
            'application' => $application,
            'map' => DistrictMap::for($application->district),
            'pins' => $hasPoint ? [['lat' => (float) $application->latitude, 'lng' => (float) $application->longitude,
                'label' => $application->business_name.' at '.$application->matched_address, 'kind' => 'applicant']] : [],
            'decide' => Gate::allows('decide-merchant-applications'),
            'statement' => $application->statement(),
            // The email, name, phone and license number: only the people who decide.
            'seesEmail' => Gate::allows('decide-merchant-applications'),
        ]);
    }

    public function check(Request $request, MerchantApplication $application, MerchantApplications $applications): RedirectResponse
    {
        Gate::authorize('decide-merchant-applications');
        Gate::authorize('view', $application);

        return $this->attempt($application, fn () => $applications->runCheck($application, $request->user()),
            'Eligibility check done for '.$application->business_name.'. The AI only suggests: approve or decline below.');
    }

    public function approve(Request $request, MerchantApplication $application, MerchantApplications $applications): RedirectResponse
    {
        Gate::authorize('decide-merchant-applications');
        Gate::authorize('view', $application);
        $reason = $request->validateWithBag('approve', ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        $repeat = fn () => MerchantApplications::isRepeat($application, MerchantApplication::BID_APPROVED, $request->user(), $reason);

        // Inside a sandbox the shop goes live at once (ADR 0045 addendum); on the live site nothing else happens here.
        if (Sandbox::active()) {
            return $this->attempt($application, fn () => DB::transaction(fn () => $applications->goLiveInSandbox(
                $applications->approve($application, $request->user(), $reason), $request->user())),
                $application->business_name.' approved for the district and live in this sandbox. '.MerchantApplications::SANDBOX_STEPS_SIMULATED, repeat: $repeat);
        }

        return $this->attempt($application, fn () => $applications->approve($application, $request->user(), $reason),
            $application->business_name.' approved for the district. They can now sign in from their status link and set up Stripe payouts.', notify: true, repeat: $repeat);
    }

    public function decline(Request $request, MerchantApplication $application, MerchantApplications $applications): Response
    {
        Gate::authorize('decide-merchant-applications');
        Gate::authorize('view', $application);
        $reason = $request->validateWithBag('decline', ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        if (in_array($application->status, [MerchantApplication::APPLIED, MerchantApplication::ELIGIBILITY_CHECKED], true) && ($ask = Confirmations::declineApplication($application)->unconfirmed($request))) {
            return $ask;
        }

        return $this->attempt($application, fn () => $applications->decline($application, $request->user(), $reason),
            $application->business_name.' declined. The applicant sees your reason on their status page.', notify: true,
            repeat: fn () => MerchantApplications::isRepeat($application, MerchantApplication::DECLINED, $request->user(), $reason));
    }

    /** Ask the shop to correct something before the decision (ADR 0058). It sees the note on its status page. */
    public function askForCorrection(Request $request, MerchantApplication $application, MerchantApplications $applications, ApplicationEmails $emails): RedirectResponse
    {
        Gate::authorize('decide-merchant-applications');
        Gate::authorize('view', $application);
        $note = trim($request->validateWithBag('correction', ['note' => ['required', 'string', 'min:5', 'max:1000']])['note']);
        $already = $application->correction_note === $note;

        return $this->attempt($application, function () use ($applications, $application, $request, $note, $emails, $already) {
            $applications->askForCorrection($application, $request->user(), $note);
            $already || $emails->merchantCorrectionAsked($application);
        }, $already ? 'You already asked for that, so nothing was sent again.' : 'Asked '.$application->business_name.' for a correction. They see your note on their status page.');
    }

    /** $notify: email the applicant the decision once it has committed (ADR 0047 step 10; off = nothing). A repeat shows the first decision and emails nobody (ADR 0052). */
    private function attempt(MerchantApplication $application, callable $step, string $done, bool $notify = false, ?callable $repeat = null): RedirectResponse
    {
        $back = redirect()->route('bid-admin.applications.show', $application);

        try {
            $step();
        } catch (InvalidArgumentException $e) {
            return $repeat !== null && $repeat() ? $back->with('status', $done.FormResults::SENT_BEFORE) : $back->with('error', $e->getMessage());
        }
        if ($notify && app(ApplicationEmails::class)->merchantDecided($application) === EmailSendStatus::Sent) {
            $done .= ' We emailed them that a decision was made.';
        }

        return $back->with('status', $done);
    }
}
