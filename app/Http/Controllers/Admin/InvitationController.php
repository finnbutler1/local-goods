<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Concerns\MakesInvitations;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform admin's Invitations page (ADR 0047 steps 6 and 7): invite an
 * employee or HR admin to any employer, a BID admin to any district, or the
 * login for any approved, live merchant, and see, revoke or renew every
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
            'districts' => District::orderBy('name')->orderBy('id')->get(),
            'shops' => Merchant::approvedAndLive()->with('district')->orderBy('name')->orderBy('id')->get()->reject(fn (Merchant $m) => $m->hasActiveLogin())->values(),
            'pending' => Invitation::open()->with('employee')->orderBy('expires_at')->get(),
        ]);
    }

    public function store(Request $request, Invitations $invitations): Response
    {
        $kind = (string) $request->input('kind', 'employer');
        if ($kind === 'bid_admin') {
            $district = District::find((int) $request->input('district_id'));

            if ($district === null) {
                return $this->missing('invite-bid', 'district_id', 'Choose a district.');
            }

            return Confirmations::inviteBidAdmin($district)->withoutPassword($request)
                ?? $this->createInvitationFor($request, $district, Role::BidAdmin, $invitations, 'invite-bid');
        }
        if ($kind === 'merchant') {
            $merchant = Merchant::find((int) $request->input('merchant_id'));

            return $merchant === null
                ? $this->missing('invite-shop', 'merchant_id', 'Choose a merchant.')
                : $this->createInvitationFor($request, $merchant, Role::Merchant, $invitations, 'invite-shop');
        }

        $employer = Employer::find((int) $request->input('employer_id'));
        if ($employer === null) {
            return redirect()->to(route('admin.invitations').'#invite')->withInput()
                ->withErrors(['employer_id' => 'Choose an employer.'], 'invite');
        }
        $this->employerId = $employer->id;

        return $this->createInvitation($request, $employer, $invitations);
    }

    private function missing(string $bag, string $field, string $message): RedirectResponse
    {
        return redirect()->to(route('admin.invitations').'#'.$bag)->withInput()->withErrors([$field => $message], $bag);
    }

    public function revoke(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        return $this->revokeInvitation($request, $invitation, $invitations);
    }

    public function renew(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        $this->employerId = $invitation->organization_type === OrganizationMembership::TYPE_EMPLOYER ? $invitation->organization_id : null;

        return $this->renewInvitation($request, $invitation, $invitations);
    }

    private ?int $employerId = null;

    protected function backTo(): string
    {
        return route('admin.invitations', $this->employerId ? ['employer' => $this->employerId] : []);
    }
}
