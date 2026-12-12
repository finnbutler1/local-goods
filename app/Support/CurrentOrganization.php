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
 * - current(): the membership the login acts for, and so its role
 *   (User::actingRole(), which every access check reads since ADR 0047
 *   step 5; users.role no longer decides access). The one chosen in the
 *   session (SESSION_KEY, set by /choose, the Account-menu switcher and the
 *   sandbox's switchers) if it is still one of the login's active ones;
 *   else the only active one; else, with several and no choice (role pages
 *   send the login to /choose first), the default one: users.role's, lowest
 *   id. Outside a request (console, the demo generator) the same fallback.
 * - Judges (read-only) have no membership. They "view as" the demo
 *   organizations, always is_demo rows (ADR 0047 step 3): the demo district
 *   (config districts.default_slug), the employer named in
 *   demo.accounts.employer_admin.business, the demo login's employee and
 *   the merchant named in demo.accounts.merchant.business.
 * - The platform admin is global by design (ADR 0047 §2.5): lists on BID
 *   pages show every district (listDistrict() is null), and pages about
 *   one district show the district chosen with the picker (step 7,
 *   PLATFORM_DISTRICT_KEY, set by RememberPlatformDistrict from
 *   ?district=<slug>), else the demo district (pageDistrict()).
 */
class CurrentOrganization
{
    public const SESSION_KEY = 'membership_id';

    /** The district the platform admin chose on a one-district page (ADR 0047 step 7). Never a BID admin's or judge's. */
    public const PLATFORM_DISTRICT_KEY = 'platform_district_id';

    /** @var array<int, Collection<int, OrganizationMembership>> user id => every membership row, revoked ones included */
    private array $loaded = [];

    /** @var array<int, ?District> the platform admin's chosen district, by id, for this request */
    private array $platformDistrict = [];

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

    /** @return Collection<int, OrganizationMembership> the user's active memberships, by id */
    public function active(?User $user = null): Collection
    {
        return $this->memberships($user)->filter(fn (OrganizationMembership $m) => $m->isActive())->values();
    }

    /** The membership id chosen in this session, if any (not checked: current() checks it). */
    public function chosenId(): ?int
    {
        $chosen = request()->hasSession() ? request()->session()->get(self::SESSION_KEY) : null;

        return is_numeric($chosen) ? (int) $chosen : null;
    }

    /**
     * The membership $user acts for on this request, or null (judges, and a
     * login with no active membership). A chosen id that isn't one of the
     * user's own active rows is ignored.
     */
    public function current(?User $user = null): ?OrganizationMembership
    {
        $user ??= auth()->user();
        if ($user === null || $user->isReadOnly()) {
            return null;
        }

        $active = $this->active($user);
        $chosen = $this->chosenId();

        return ($chosen !== null ? $active->firstWhere('id', $chosen) : null)
            ?? ($active->count() === 1 ? $active->first() : null)
            ?? $active->first(fn (OrganizationMembership $m) => $m->role === $user->role)   // users.role: the default membership (ADR 0047 §1)
            ?? $active->first();
    }

    /** True when $user has several active memberships and hasn't chosen one of them in this session. */
    public function needsChoice(?User $user = null): bool
    {
        $user ??= auth()->user();
        if ($user === null || $user->isReadOnly()) {
            return false;
        }
        $active = $this->active($user);
        $chosen = $this->chosenId();

        return $active->count() > 1 && ($chosen === null || ! $active->contains('id', $chosen));
    }

    /** The current membership if it is for $role, else null: acting as one role gives none of another's powers. */
    public function forRole(Role $role, ?User $user = null): ?OrganizationMembership
    {
        $current = $this->current($user);

        return $current?->role === $role ? $current : null;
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

        return $this->forRole(Role::BidAdmin, $user)?->district();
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
        if ($user?->hasRole(Role::PlatformAdmin)) {
            return null;
        }

        return $this->district($user) ?? abort(403);
    }

    /**
     * The one district a page is about (partnership, program fee, impact,
     * participation, eligibility, District People): the BID admin's or
     * judge's own; for the platform admin the one chosen with the picker,
     * else the demo district.
     */
    public function pageDistrict(?User $user = null): District
    {
        $user ??= auth()->user();

        return ($this->viewingAsPlatform($user) ? $this->platformDistrict() : $this->district($user)) ?? abort(403);
    }

    /** True when the platform admin sees a one-district page ("Viewing: …" and the district picker). */
    public function viewingAsPlatform(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user?->hasRole(Role::PlatformAdmin) ?? false;
    }

    /** The platform admin's chosen district, if it still exists, else the demo district. */
    public function platformDistrict(): ?District
    {
        $id = request()->hasSession() ? request()->session()->get(self::PLATFORM_DISTRICT_KEY) : null;
        $chosen = is_numeric($id) ? ($this->platformDistrict[(int) $id] ??= District::find((int) $id)) : null;

        return $chosen ?? self::demoDistrict();
    }

    /** Remembers the platform admin's choice for this session (RememberPlatformDistrict). */
    public function choosePlatformDistrict(District $district): void
    {
        request()->session()->put(self::PLATFORM_DISTRICT_KEY, $district->id);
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
        if ($user->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        return $user->hasRole(Role::BidAdmin) && $districtId !== null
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
        if ($user->isReadOnly() || $user->hasRole(Role::PlatformAdmin)) {
            return self::demoDistrict();
        }

        return match ($user->actingRole()) {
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
