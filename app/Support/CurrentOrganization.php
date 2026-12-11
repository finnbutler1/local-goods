<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Which organization the signed-in login is acting for on this request
 * (ADR 0047 §2). Controllers take "my employer" from here, never from "the
 * first row". ResolveMembership re-reads the memberships on every request,
 * so a revoked one stops counting at once.
 *
 * - With one active membership of a role, that one.
 * - With several, the one chosen in the session (SESSION_KEY; the
 *   /choose page that sets it is ADR 0047 step 5), otherwise the lowest id.
 * - Judges (read-only) have no membership. They "view as" the demo
 *   organizations: the employer named in demo.accounts.employer_admin.business
 *   and the default district (config districts.default_slug).
 * - The platform admin is global by design (ADR 0047 §2.5): lists on BID
 *   pages show every district (listDistrict() is null), and pages about
 *   one district show the demo district (pageDistrict()) until the
 *   platform admin gets a district picker (step 7).
 */
class CurrentOrganization
{
    public const SESSION_KEY = 'membership_id';

    /** @var array<int, Collection<int, OrganizationMembership>> user id => every membership row, revoked ones included */
    private array $loaded = [];

    public function forget(): void
    {
        $this->loaded = [];
    }

    /** @return Collection<int, OrganizationMembership> every row of the user's, revoked ones included, by id */
    public function memberships(?User $user = null): Collection
    {
        $user ??= auth()->user();
        if ($user === null) {
            return collect();
        }

        return $this->loaded[$user->id] ??= OrganizationMembership::where('user_id', $user->id)->orderBy('id')->get();
    }

    /** The user's active membership for $role this request, or null. */
    public function forRole(Role $role, ?User $user = null): ?OrganizationMembership
    {
        $active = $this->memberships($user)->filter(fn (OrganizationMembership $m) => $m->isActive() && $m->role === $role)->values();
        $chosen = request()->hasSession() ? request()->session()->get(self::SESSION_KEY) : null;

        return $active->firstWhere('id', $chosen) ?? $active->first();
    }

    /**
     * The employer the signed-in HR admin manages: their active employer
     * membership. A judge views the demo employer, read-only. Anyone else: null.
     */
    public function employer(?User $user = null): ?Employer
    {
        $user ??= auth()->user();
        if ($user === null) {
            return null;
        }

        if ($user->isReadOnly()) {
            return self::demoEmployer();
        }

        return $this->forRole(Role::EmployerAdmin, $user)?->employer();
    }

    /** True if $user has an active membership as HR admin of $employer. */
    public function managesEmployer(User $user, Employer $employer): bool
    {
        return OrganizationMembership::matching($user->id, OrganizationMembership::TYPE_EMPLOYER, $employer->id, Role::EmployerAdmin->value)
            ->active()->exists();
    }

    /**
     * The district the signed-in BID admin runs: their active district
     * membership. A judge views the demo district, read-only. Anyone else
     * (the platform admin included): null.
     */
    public function district(?User $user = null): ?District
    {
        $user ??= auth()->user();
        if ($user === null) {
            return null;
        }

        if ($user->isReadOnly()) {
            return self::demoDistrict();
        }

        return $user->role === Role::BidAdmin ? $this->forRole(Role::BidAdmin, $user)?->district() : null;
    }

    /**
     * What a list on a BID page is filtered to: the BID admin's (or judge's)
     * district, or null for the platform admin, who sees every district. A
     * BID admin without a district never gets here (ResolveMembership); if
     * one did, the page is refused rather than shown unfiltered.
     */
    public function listDistrict(?User $user = null): ?District
    {
        $user ??= auth()->user();
        if ($user?->role === Role::PlatformAdmin && ! $user->isReadOnly()) {
            return null;
        }

        return $this->district($user) ?? abort(403);
    }

    /**
     * The one district a page is about (partnership, program fee, impact,
     * participation, eligibility): the BID admin's or judge's own, and the
     * demo district for the platform admin.
     */
    public function pageDistrict(?User $user = null): District
    {
        $user ??= auth()->user();

        return ($this->viewingDemoAsPlatform($user) ? self::demoDistrict() : $this->district($user)) ?? abort(403);
    }

    /** True when the platform admin sees a one-district page for the demo district ("Viewing: …"). */
    public function viewingDemoAsPlatform(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user?->role === Role::PlatformAdmin && ! $user->isReadOnly();
    }

    /** The BID that runs the page's district, or null when it has no BID partner (ADR 0047 decision 15). */
    public function bid(?User $user = null): ?Bid
    {
        return $this->pageDistrict($user)->bid;
    }

    /**
     * True if $user may act for the district with id $districtId: the
     * platform admin always, a BID admin with an active membership there.
     * Reads the database, not the request, so it holds in model hooks too.
     */
    public function managesDistrict(User $user, ?int $districtId): bool
    {
        if ($user->isReadOnly()) {
            return false;
        }
        if ($user->role === Role::PlatformAdmin) {
            return true;
        }

        return $user->role === Role::BidAdmin && $districtId !== null
            && OrganizationMembership::matching($user->id, OrganizationMembership::TYPE_DISTRICT, $districtId, Role::BidAdmin->value)->active()->exists();
    }

    /**
     * The demo activity generator acts only in the demo district: everyone
     * but a BID admin of another district sees what it did.
     */
    public function seesDemoActivity(?User $user = null): bool
    {
        $district = $this->listDistrict($user);

        return $district === null || $district->id === self::demoDistrict()?->id;
    }

    /** What judges "view as", and the platform admin's one-district pages: the demo district. */
    public static function demoDistrict(): ?District
    {
        return District::where('slug', config('districts.default_slug'))->first();
    }

    /** What judges "view as": the demo employer (ADR 0047 §2.2; is_demo replaces the name in step 3). */
    public static function demoEmployer(): ?Employer
    {
        return Employer::where('name', config('demo.accounts.employer_admin.business'))->orderBy('id')->first();
    }
}
