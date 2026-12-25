<?php

namespace App\Http\Controllers\BidAdmin;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\DistrictSignupChange;
use App\Models\EmployerApplication;
use App\Services\Email\ApplicationEmails;
use App\Services\Email\InviteEmails;
use App\Services\Employers\DistrictSignupSettings;
use App\Services\Employers\EmployerApplications;
use App\Services\Forms\FormResults;
use App\Services\Forms\RecordResults;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\Districts\DistrictMap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Employer applications (ADR 0047 §3, step 8): the queue and, for each
 * one, the facts, where the office is, and the decision. No AI is asked
 * anything. A BID admin sees and decides only their own district's, and
 * only when it has a BID row; the platform admin sees every district and
 * decides any. Another district's application answers 404.
 *
 * Approving creates the employer and its first HR admin invite; the link
 * is shown once here, and the applicant can also make a fresh one from
 * their status page.
 */
class EmployerApplicationController extends Controller
{
    public function index(Request $request, CurrentOrganization $current): View
    {
        $platform = $request->user()->hasRole(Role::PlatformAdmin) && ! $request->user()->isReadOnly();
        $district = $current->listDistrict();
        $noBid = $district !== null && $district->bid === null && ! $platform;
        $only = $platform ? District::where('slug', (string) $request->query('only'))->first() : null;

        $applications = EmployerApplication::with('district')
            ->when($district, fn ($q) => $q->inDistrict($district))
            ->when($only, fn ($q) => $q->inDistrict($only))
            ->when($noBid, fn ($q) => $q->whereRaw('1 = 0'))
            ->orderByRaw('CASE status WHEN ? THEN 0 ELSE 1 END', [EmployerApplication::APPLIED])
            ->latest('id')->get();

        return view('bid-admin.employer-applications.index', [
            'applications' => $applications,
            'waiting' => $applications->where('status', EmployerApplication::APPLIED)->count(),
            'platform' => $platform,
            'noBid' => $noBid,
            'only' => $only,
            'districts' => $platform ? District::with('bid')->orderBy('is_demo')->orderBy('name')->get() : collect(),
        ]);
    }

    public function show(Request $request, EmployerApplication $application): View
    {
        Gate::authorize('view', $application);
        $application->load(['events.actorUser', 'district.bid', 'employer']);
        $decide = Gate::allows('decide-employer-applications') && EmployerApplications::mayDecide($request->user(), $application);

        return view('bid-admin.employer-applications.show', [
            'application' => $application,
            'map' => DistrictMap::for($application->district),
            'pins' => $application->latitude !== null ? [['lat' => (float) $application->latitude, 'lng' => (float) $application->longitude,
                'label' => $application->organization_name.' at '.$application->matched_address, 'kind' => 'applicant']] : [],
            'decide' => $decide,
            'seesEmail' => $decide,
        ]);
    }

    public function approve(Request $request, EmployerApplication $application, EmployerApplications $applications): Response
    {
        Gate::authorize('decide-employer-applications');
        Gate::authorize('view', $application);
        $reason = $request->validateWithBag('approve', ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        if ($application->status === EmployerApplication::APPLIED && ($ask = Confirmations::approveEmployerApplication($application)->unconfirmed($request))) {
            return $ask;
        }

        $back = redirect()->route('bid-admin.employer-applications.show', $application);
        try {
            $made = $applications->approve($application, $request->user(), $reason);
        } catch (InvalidArgumentException|LogicException $e) {
            // Sent twice (ADR 0052): one employer, one invite, one email. The link was shown once.
            if (EmployerApplications::isRepeat($application, EmployerApplication::APPROVED, $request->user(), $reason)) {
                return $back->with('notice', $application->organization_name.' is already approved. '.RecordResults::INVITE_MADE);
            }

            return $back->with('error', $e->getMessage());
        }

        // Emailed after the approval's transaction committed (ADR 0047 step 10); the copy link stays either way.
        $emailed = InviteEmails::line(app(InviteEmails::class)->send($made), $made['invitation']->email);
        $where = match (true) {
            Sandbox::active() => 'In the sandbox, open their status view to set up the sign-in in this browser.',
            $emailed !== null && str_starts_with($emailed, 'We also emailed') => 'We emailed them the invite link; you can also send the link below yourself, or they can set up the sign-in from their status link.',
            default => 'Send them the invite link below, or they can set up the sign-in from their status link.',
        };

        return redirect()->to(route('bid-admin.employer-applications.show', $application).'#new-invite-link')
            ->with('status', $application->organization_name.' approved: the employer is created and an HR admin invite made for '.$made['invitation']->email.'. '.$where)
            ->with('new_invitation_link', [
                'url' => $made['link'],
                'email' => $made['invitation']->email,
                'until' => $made['invitation']->expires_at->timezone('America/New_York')->format('F j, Y \a\t g:i A'),
                'emailed' => $emailed,
            ]);
    }

    public function decline(Request $request, EmployerApplication $application, EmployerApplications $applications): Response
    {
        Gate::authorize('decide-employer-applications');
        Gate::authorize('view', $application);
        $reason = $request->validateWithBag('decline', ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        if ($application->status === EmployerApplication::APPLIED && ($ask = Confirmations::declineEmployerApplication($application)->unconfirmed($request))) {
            return $ask;
        }

        $back = redirect()->route('bid-admin.employer-applications.show', $application);
        $done = $application->organization_name.' declined. Nothing was created; the applicant sees your reason on their status page.';
        try {
            $applications->decline($application, $request->user(), $reason);
        } catch (InvalidArgumentException|LogicException $e) {
            return EmployerApplications::isRepeat($application, EmployerApplication::DECLINED, $request->user(), $reason) ? $back->with('status', $done.FormResults::SENT_BEFORE) : $back->with('error', $e->getMessage());
        }

        $emailed = app(ApplicationEmails::class)->employerDeclined($application) === EmailSendStatus::Sent ? ' We emailed them that a decision was made.' : '';

        return $back->with('status', $done.$emailed);
    }

    /** The platform admin opens or closes a real district to the sign-up form. */
    public function signup(Request $request, District $district, DistrictSignupSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->hasRole(Role::PlatformAdmin) && ! $request->user()->isReadOnly(), 404);
        $data = $request->validateWithBag('signup', [
            'open' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $back = redirect()->to(route('bid-admin.employer-applications').'#signup-districts');
        try {
            $settings->set($request->user(), $district, (bool) $data['open'], $data['reason']);
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('status', $district->name.((bool) $data['open'] ? ' is now open to employer sign-up.' : ' is now closed to employer sign-up.'));
    }

    /** The platform admin opens or closes a district (real or demo) to the merchant Apply to join form (ADR 0047 step 9). */
    public function merchantApplications(Request $request, District $district, DistrictSignupSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->hasRole(Role::PlatformAdmin) && ! $request->user()->isReadOnly(), 404);
        $data = $request->validateWithBag('merchant-signup', [
            'open' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $back = redirect()->to(route('bid-admin.employer-applications').'#merchant-districts');
        try {
            $settings->set($request->user(), $district, (bool) $data['open'], $data['reason'], DistrictSignupChange::KIND_MERCHANT);
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('status', $district->name.((bool) $data['open'] ? ' is now open to merchant applications.' : ' is now closed to merchant applications.'));
    }
}
