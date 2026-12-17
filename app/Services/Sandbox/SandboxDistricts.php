<?php

namespace App\Services\Sandbox;

use App\Models\District;
use App\Support\CurrentOrganization;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which demo district the visitor is playing in (ADR 0047 step 4). A
 * sandbox template holds two fictional demo districts; each has its own HR,
 * employee, merchant and BID admin login (the reviewer is one, for every
 * district). The choice is kept in the sandbox's own session; the role bar
 * signs in as that district's login for the role pressed. A sandbox made
 * from an older template has one district, and the choice is not shown.
 *
 * Nothing here works without an active sandbox: the default connection would
 * be the live one.
 */
class SandboxDistricts
{
    public const SESSION_KEY = 'sandbox_district';

    /** How the sandbox's Apply forms describe an address inside a district (ADR 0047 step 9); else the demo district's. */
    private const ADDRESS_EXAMPLES = [SandboxSecondDistrictSeeder::SLUG => 'near 14th and M St NW'];

    public static function exampleAddress(?District $district): string
    {
        return self::ADDRESS_EXAMPLES[$district?->slug] ?? 'like 1700 K St NW';
    }

    /** @return Collection<int, District> the demo districts in this sandbox, the demo district (Golden Triangle) first */
    public function all(): Collection
    {
        $this->ensureActive();
        $demo = CurrentOrganization::demoDistrict();

        return District::where('is_demo', true)->orderBy('id')->get()
            ->sortBy(fn (District $d) => $demo !== null && $d->is($demo) ? 0 : 1)->values();
    }

    /** More than one district to choose from. */
    public function offersChoice(): bool
    {
        return $this->all()->count() > 1;
    }

    /** The district chosen in this sandbox's session, else the demo district. */
    public function current(): ?District
    {
        $this->ensureActive();
        $slug = session()->get(self::SESSION_KEY);
        $chosen = is_string($slug) ? $this->all()->firstWhere('slug', $slug) : null;

        return $chosen ?? CurrentOrganization::demoDistrict();
    }

    /** The sandbox login's email for a role key in the current district. */
    public function email(string $key): string
    {
        return SandboxRoutes::email($key, $this->current()?->slug);
    }

    public function choose(District $district): void
    {
        if (! $this->all()->contains('id', $district->id)) {
            throw new LogicException('Only a demo district in this sandbox can be chosen.');
        }
        session()->put(self::SESSION_KEY, $district->slug);
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    private function ensureActive(): void
    {
        if (! Sandbox::active() || DB::getDefaultConnection() !== Sandbox::CONNECTION) {
            throw new LogicException('Districts can only be chosen inside a sandbox.');
        }
    }
}
