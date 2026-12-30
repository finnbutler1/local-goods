<?php

namespace App\Services\Sandbox;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Support\CurrentOrganization;
use App\Support\MerchantGroups;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which business the sandbox's merchant login runs (ADR 0045 addendum,
 * "The Merchant role follows where the money went"). There is one merchant
 * login per sandbox; switching merchant moves its link (`merchants.user_id`)
 * from one merchant row to another, in the sandbox's own file only. The
 * merchant pages already show only `$user->merchant`'s sales, so each
 * merchant sees only its own.
 *
 * Nothing here works without an active sandbox: the default connection would
 * be the live one.
 */
class SandboxMerchant
{
    public function __construct(private Sandbox $sandbox, private SandboxFiles $files, private SandboxDistricts $districts) {}

    /**
     * The merchants the role bar offers: where the sandbox employee can pay,
     * and not linked to any login other than the sandbox merchant's.
     *
     * @return Collection<int, Merchant>
     */
    public function pickable(): Collection
    {
        $this->ensureActive();
        $employee = $this->employee();
        $user = $this->merchantUser();

        // Taking turns through the groups, as the wallet lists them (MerchantGroups).
        return MerchantGroups::ordered(Merchant::query()
            ->when($employee !== null, fn ($q) => $q->redeemableFor($employee))
            ->where(fn ($q) => $q->whereNull('user_id')->when($user !== null, fn ($q) => $q->orWhere('user_id', $user->id)))
            ->orderBy('name')->orderBy('id')
            ->get());
    }

    /** Where the sandbox employee, or the buildings' resident (ADR 0062), last paid since this sandbox started (seeded history doesn't count). */
    public function lastPaid(): ?Merchant
    {
        $this->ensureActive();
        $payers = User::whereIn('email', [$this->districts->email('employee'), SandboxRoutes::email('resident')])->pluck('id');
        $since = $this->files->createdAt((string) $this->sandbox->id());
        if ($since === null) {
            return null;
        }

        $merchantId = Redemption::whereIn('employee_id', Employee::whereIn('user_id', $payers)->select('id'))
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->value('merchant_id');

        return $merchantId === null ? null : $this->pickable()->firstWhere('id', $merchantId);
    }

    /**
     * What the Merchant button opens: where the money last went, else the demo
     * merchant, else (in the second demo district, ADR 0047 step 4) the
     * merchant the district's login runs in the template.
     */
    public function default(): ?Merchant
    {
        return $this->lastPaid()
            ?? $this->pickable()->firstWhere('name', config('demo.accounts.merchant.business'))
            ?? $this->viewed()
            ?? $this->pickable()->first();
    }

    /** Point the sandbox merchant login at this merchant (and away from any other). */
    public function linkTo(Merchant $merchant, User $user): void
    {
        $this->ensureActive();
        // Which login: the sandbox merchant login is the one with a merchant membership (users.role is retired, ADR 0047 step 11).
        $isMerchantLogin = OrganizationMembership::where('user_id', $user->id)->where('role', Role::Merchant->value)->exists();
        if (! SandboxUserProvider::isSandboxUser($user) || ! $isMerchantLogin) {
            throw new LogicException('Only the sandbox merchant login can be linked.');
        }
        if ($merchant->getConnectionName() !== Sandbox::CONNECTION) {
            throw new LogicException('Only a merchant in this sandbox can be linked.');
        }
        if (! $this->pickable()->contains('id', $merchant->id)) {
            throw new LogicException('That merchant cannot be linked in this sandbox.');
        }

        DB::connection(Sandbox::CONNECTION)->transaction(function () use ($merchant, $user) {
            Merchant::where('user_id', $user->id)->whereKeyNot($merchant->id)->update(['user_id' => null]);
            Merchant::whereKey($merchant->id)->update(['user_id' => $user->id]);
            // The login's merchant membership follows it (ADR 0047): one, for this merchant.
            $moved = OrganizationMembership::where('user_id', $user->id)->where('organization_type', OrganizationMembership::TYPE_MERCHANT)
                ->update(['organization_id' => $merchant->id, 'revoked_at' => null, 'updated_at' => now()]);
            if ($moved === 0) {
                OrganizationMembership::ensure($user, Role::Merchant, $merchant);
            }
        });
        $user->unsetRelation('merchant');
        app(CurrentOrganization::class)->forget();
    }

    /** The employee the visitor plays in the current district (Jordan Rivera in the demo district). */
    public function employee(): ?Employee
    {
        $id = User::where('email', $this->districts->email('employee'))->value('id');

        return $id === null ? null : Employee::where('user_id', $id)->first();
    }

    /**
     * The merchant the visitor is viewing as now: the one the sandbox
     * merchant login is linked to (Change merchant, the Merchant button and
     * "See this as the merchant" all move that link). The "Viewing as" line
     * reads the same link, through `$user->merchant`.
     */
    public function viewed(): ?Merchant
    {
        $this->ensureActive();
        $user = $this->merchantUser();

        return $user === null ? null : Merchant::where('user_id', $user->id)->first();
    }

    private function merchantUser(): ?User
    {
        $user = User::where('email', $this->districts->email('merchant'))->first();

        return SandboxUserProvider::isSandboxUser($user) ? $user : null;
    }

    private function ensureActive(): void
    {
        if (! Sandbox::active() || DB::getDefaultConnection() !== Sandbox::CONNECTION) {
            throw new LogicException('Merchants can only be switched inside a sandbox.');
        }
    }
}
