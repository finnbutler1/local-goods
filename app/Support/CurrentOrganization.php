<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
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
 *   organizations, always is_demo rows (ADR 0047 step 3): the demo district
 *   (config districts.default_slug), the employer named in
 *   demo.accounts.employer_admin.business, the demo login's employee and
 *   the merchant named in demo.accounts.merchant.business.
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
     * The demo activity generator acts only in the demo world: the platform
     * admin and anyone whose district is_demo see what it did; a BID admin
     * of a real district doesn't (ADR 0047 step 3).
     */
    public function seesDemoActivity(?User $user = null): bool
    {
        $district = $this->listDistrict($user);

        // The generator runs only in the demo district: not in the sandbox's second demo district (ADR 0047 step 4).
        return $district === null || ($district->is_demo && $district->is(self::demoDistrict()));
    }

    /**
     * The district a signed-in page is about, for its wording (ADR 0047 step
     * 4): the BID admin's district, the HR admin's employer's, the
     * employee's employer's, the merchant's own. Judges and the platform
     * admin get the demo district, as every page showed before. Null for
     * anyone with none.
     */
    public function homeDistrict(?User $user = null): ?District
    {
        $user ??= auth()->user();
        if ($user === null) {
            return null;
        }
        if ($user->isReadOnly() || $user->role === Role::PlatformAdmin) {
            return self::demoDistrict();
        }

        return match ($user->role) {
            Role::BidAdmin => $this->district($user),
            Role::EmployerAdmin => $this->employer($user)?->district,
            Role::Employee => $user->employee?->employer?->district,
            Role::Merchant => $user->merchant?->district,
            default => null,
        };
    }

    /**
     * "Golden Triangle BID · Washington, DC": the header line of a signed-in
     * page (app-shell's default). Signed out (the local styleguide): the demo district's.
     */
    public function contextLine(?User $user = null): string
    {
        $user ??= auth()->user();
        $district = $user === null ? self::demoDistrict() : $this->homeDistrict($user);

        return $district?->contextLine() ?? 'Washington, DC';
    }

    /**
     * Demo Tools (the wallet's "try a suspicious payment" buttons) are for
     * the demo world only (ADR 0047 step 3): hidden from an employee of a
     * real employer. Judges and sandboxes always see the demo employee; a
     * login with no wallet yet has no world and keeps the link.
     */
    public function seesDemoTools(?User $user = null): bool
    {
        $user ??= auth()->user();
        if ($user === null) {
            return false;
        }
        if ($user->isReadOnly()) {
            return true;
        }

        $employer = $user->employee()->with('employer')->first()?->employer;

        return $employer === null || $employer->is_demo;
    }

    /** What judges "view as", and the platform admin's one-district pages: the demo district (is_demo). */
    public static function demoDistrict(): ?District
    {
        return District::where('is_demo', true)->where('slug', config('districts.default_slug'))->first();
    }

    /** What judges "view as": the demo employer (is_demo, in the demo district, by its configured name). */
    public static function demoEmployer(): ?Employer
    {
        $district = self::demoDistrict();
        if ($district === null) {
            return null;
        }

        return Employer::where('is_demo', true)->inDistrict($district)
            ->where('name', config('demo.accounts.employer_admin.business'))->orderBy('id')->first();
    }

    /**
     * What judges see when viewing as an employee: the demo login's wallet
     * when its employer is the demo employer, else the demo employer's
     * first employee. Never a real organization's.
     */
    public static function demoEmployee(): ?Employee
    {
        $employer = self::demoEmployer();
        if ($employer === null) {
            return null;
        }

        return $employer->employees()->with('employer')
            ->whereHas('user', fn ($q) => $q->where('email', config('demo.accounts.employee.email')))->first()
            ?? $employer->employees()->with('employer')->orderBy('id')->first();
    }

    /**
     * What judges see when viewing as a merchant: the demo merchant
     * (demo.accounts.merchant.business) in the demo district, else the
     * first live demo merchant there. Never a real organization's.
     */
    public static function demoMerchant(): ?Merchant
    {
        $district = self::demoDistrict();
        if ($district === null) {
            return null;
        }

        $demo = Merchant::where('is_demo', true)->inDistrict($district);

        return (clone $demo)->where('name', config('demo.accounts.merchant.business'))->orderBy('id')->first()
            ?? (clone $demo)->whereNotNull('live_at')->orderBy('id')->first();
    }
}
