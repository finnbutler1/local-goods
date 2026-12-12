<?php

namespace App\Http\Controllers\BidAdmin;

use App\Enums\Role;
use App\Http\Controllers\Concerns\MakesInvitations;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationRules;
use App\Services\Invitations\Invitations;
use App\Services\Memberships\RevokeMembership;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The BID People page (ADR 0047 step 7): invite an employer's HR admin or a
 * merchant's login, see and revoke pending invites, see who has access in
 * the district and remove it. Only ever the page's district
 * (CurrentOrganization::pageDistrict: the BID admin's own; the platform
 * admin's choice; judges the demo district, read-only). Anything of another
 * district is a 404. People are named by initials only.
 *
 * No employer is created here: invites are for employers that already exist
 * (employers join through self sign-up, step 8).
 */
class PeopleController extends Controller
{
    use MakesInvitations;

    public function show(Request $request, CurrentOrganization $current): View
    {
        $district = $current->pageDistrict();
        $user = $request->user();
        $employers = Employer::inDistrict($district)->orderBy('name')->orderBy('id')->get();
        $merchants = Merchant::inDistrict($district)->orderBy('name')->orderBy('id')->get();

        return view('bid-admin.people', [
            'district' => $district,
            'readOnly' => $user->isReadOnly(),
            'refusal' => $this->refusal($user),
            'employers' => $employers,
            'shops' => $merchants->filter(fn (Merchant $m) => $m->isApprovedAndLive() && ! $m->hasActiveLogin())->values(),
            'pending' => $this->pendingIn($district)->orderBy('expires_at')->get(),
            'members' => $this->membersOf($district, $employers, $merchants)->map(fn (OrganizationMembership $m) => [
                'membership' => $m,
                'label' => User::initialsOf((string) $m->user?->name) ?: 'This login',
                'you' => $m->user_id === $user->id,
                'removable' => ! $user->isReadOnly() && RevokeMembership::mayRemove($m, $user),
            ]),
        ]);
    }

    public function storeInvitation(Request $request, Invitations $invitations, CurrentOrganization $current): RedirectResponse
    {
        $district = $current->pageDistrict();
        $data = $request->validateWithBag('invite', [
            'kind' => ['required', 'in:employer_admin,merchant'],
            'employer_id' => ['required_if:kind,employer_admin', 'nullable', 'integer'],
            'merchant_id' => ['required_if:kind,merchant', 'nullable', 'integer'],
        ], [
            'employer_id.required_if' => 'Choose an employer.',
            'merchant_id.required_if' => 'Choose a merchant.',
        ]);

        if ($data['kind'] === 'merchant') {
            $merchant = Merchant::inDistrict($district)->find($data['merchant_id']) ?? abort(404);

            return $this->createInvitationFor($request, $merchant, Role::Merchant, $invitations);
        }
        $employer = Employer::inDistrict($district)->find($data['employer_id']) ?? abort(404);

        return $this->createInvitationFor($request, $employer, Role::EmployerAdmin, $invitations);
    }

    public function revoke(Request $request, Invitation $invitation, Invitations $invitations, CurrentOrganization $current): Response
    {
        $this->ownInvitation($invitation, $current->pageDistrict());

        return $this->revokeInvitation($request, $invitation, $invitations);
    }

    public function renew(Request $request, Invitation $invitation, Invitations $invitations, CurrentOrganization $current): Response
    {
        $this->ownInvitation($invitation, $current->pageDistrict());

        return $this->renewInvitation($request, $invitation, $invitations);
    }

    public function editAccess(Request $request, OrganizationMembership $membership, CurrentOrganization $current): View
    {
        $this->ownMembership($membership, $current->pageDistrict());
        abort_unless(RevokeMembership::mayRemove($membership, $request->user()), 403, RevokeMembership::NOT_ALLOWED);
        $label = $this->labelFor($membership);

        return view('bid-admin.remove-access', [
            'membership' => $membership,
            'label' => $label,
            'confirmation' => Confirmations::removeEmployerAccess($membership, $label),
        ]);
    }

    public function revokeAccess(Request $request, OrganizationMembership $membership, RevokeMembership $revoke, CurrentOrganization $current): Response
    {
        $this->ownMembership($membership, $current->pageDistrict());
        $label = $this->labelFor($membership);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        if ($membership->isActive() && ($ask = Confirmations::removeEmployerAccess($membership, $label)->unconfirmed($request))) {
            return $ask;
        }

        try {
            $revoke->revoke($membership, $request->user(), $reason);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('bid-admin.memberships.edit', $membership)->with('error', $e->getMessage());
        }

        return redirect()->to(route('bid-admin.people').'#with-access')
            ->with('status', "Removed {$label}'s access as ".$membership->role->label().' at '.$membership->organizationName().'. It ends on their next page.');
    }

    protected function backTo(): string
    {
        return route('bid-admin.people');
    }

    /** Why this login can't make invites here, or null. */
    private function refusal(User $user): ?string
    {
        if ($user->isReadOnly()) {
            return InvitationRules::NOT_ALLOWED;
        }

        return ! Sandbox::active() && DemoLogins::isSharedLogin($user) ? InvitationRules::INVITES_LOCKED : null;
    }

    /** Open HR admin invites to the district's employers and invites for its merchants. Employee invites are the employer's. */
    private function pendingIn(District $district): Builder
    {
        return Invitation::open()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::EmployerAdmin->value)
                ->whereIn('organization_id', Employer::inDistrict($district)->select('id')))
            ->orWhere(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_MERCHANT)
                ->whereIn('organization_id', Merchant::inDistrict($district)->select('id'))));
    }

    /**
     * Active BID admins of the district, HR admins of its employers and its
     * merchants' logins.
     *
     * @return Collection<int, OrganizationMembership>
     */
    private function membersOf(District $district, Collection $employers, Collection $merchants): Collection
    {
        return OrganizationMembership::active()->with('user')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_DISTRICT)->where('organization_id', $district->id))
                ->orWhere(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::EmployerAdmin->value)
                    ->whereIn('organization_id', $employers->modelKeys()))
                ->orWhere(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_MERCHANT)
                    ->whereIn('organization_id', $merchants->modelKeys())))
            ->orderBy('organization_type')->orderBy('organization_id')->orderBy('id')->get();
    }

    /** Another district's invite (or an employee invite): as if it didn't exist. */
    private function ownInvitation(Invitation $invitation, District $district): void
    {
        abort_unless($this->anyInDistrict($invitation->organization_type, (int) $invitation->organization_id, $invitation->role, $district), 404);
    }

    /** Another district's membership, or an employee's: as if it didn't exist. */
    private function ownMembership(OrganizationMembership $membership, District $district): void
    {
        abort_unless($this->anyInDistrict($membership->organization_type, (int) $membership->organization_id, $membership->role, $district), 404);
    }

    /** The district's own BID admins, its employers' HR admins and its merchants' logins. */
    private function anyInDistrict(string $type, int $organizationId, Role $role, District $district): bool
    {
        return match (true) {
            $type === OrganizationMembership::TYPE_DISTRICT && $role === Role::BidAdmin => $organizationId === $district->id,
            $type === OrganizationMembership::TYPE_EMPLOYER && $role === Role::EmployerAdmin => Employer::inDistrict($district)->whereKey($organizationId)->exists(),
            $type === OrganizationMembership::TYPE_MERCHANT && $role === Role::Merchant => Merchant::inDistrict($district)->whereKey($organizationId)->exists(),
            default => false,
        };
    }

    private function labelFor(OrganizationMembership $membership): string
    {
        return User::initialsOf((string) $membership->user?->name) ?: 'This login';
    }
}
