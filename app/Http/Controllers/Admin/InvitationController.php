<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\MakesInvitations;
use App\Http\Controllers\Controller;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Services\Invitations\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform admin's Invitations page (ADR 0047 step 6): invite an
 * employee or HR admin to any employer, and see, revoke or renew every
 * pending invite. Removing access stays on Accounts → Remove access.
 */
class InvitationController extends Controller
{
    use MakesInvitations;

    public function index(Request $request): View
    {
        $employers = Employer::orderBy('name')->get();
        $chosen = $employers->firstWhere('id', (int) $request->query('employer')) ?? $employers->first();

        return view('admin.invitations', [
            'employers' => $employers,
            'employer' => $chosen,
            'roster' => $chosen?->employees()->whereNull('user_id')->orderBy('id')->get() ?? collect(),
            'pending' => Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->open()
                ->with('employer', 'employee')->orderBy('expires_at')->get(),
        ]);
    }

    public function store(Request $request, Invitations $invitations): RedirectResponse
    {
        $employer = Employer::find((int) $request->input('employer_id'));
        if ($employer === null) {
            return redirect()->to(route('admin.invitations').'#invite')->withInput()
                ->withErrors(['employer_id' => 'Choose an employer.'], 'invite');
        }
        $this->employerId = $employer->id;

        return $this->createInvitation($request, $employer, $invitations);
    }

    public function revoke(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        return $this->revokeInvitation($request, $invitation, $invitations);
    }

    public function renew(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        $this->employerId = $invitation->organization_id;

        return $this->renewInvitation($request, $invitation, $invitations);
    }

    private ?int $employerId = null;

    protected function backTo(): string
    {
        return route('admin.invitations', $this->employerId ? ['employer' => $this->employerId] : []);
    }
}
