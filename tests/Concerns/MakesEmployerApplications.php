<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\EmployerApplication;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Employers\EmployerApplications;
use App\Support\FormTimingToken;
use Illuminate\Support\Str;

/**
 * Employer applications (ADR 0047 step 8) for tests. Use with
 * FakesDcAddresses after the seed. The real district shares the Golden
 * Triangle's boundary (decision 3: the other world may share one), so
 * 1700 K St NW is inside it and 50 Massachusetts Ave NE is not.
 */
trait MakesEmployerApplications
{
    protected function realDistrict(bool $withBid = true, bool $open = true, string $slug = 'gt-real'): District
    {
        $demo = District::default();
        $district = District::create([
            'name' => 'Real Test District '.Str::upper($slug), 'slug' => $slug, 'boundary_geojson' => $demo->boundary_geojson,
            'boundary_sha256' => $demo->boundary_sha256, 'description' => 'A real-world test district sharing the demo boundary.',
            'source_name' => 'Test fixture', 'source_url' => 'https://example.test/'.$slug, 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01',
            'is_demo' => false,
        ]);
        if ($withBid) {
            Bid::create(['name' => 'Real Test '.Str::upper($slug), 'city' => 'Washington, DC', 'district_id' => $district->id]);
        }
        if ($open) {
            $district->forceFill(['employer_signup_opened_at' => now()])->save();
        }

        return $district->fresh();
    }

    protected function bidAdminOf(District $district, string $name = 'Robin Avery'): User
    {
        $user = User::factory()->role(Role::BidAdmin)->withoutMembership()->create(['name' => $name, 'email' => Str::slug($name, '.').'.'.Str::lower(Str::random(4)).'@example.test']);
        OrganizationMembership::ensure($user, Role::BidAdmin, $district);

        return $user;
    }

    protected function platformAdmin(): User
    {
        return User::where('role', Role::PlatformAdmin)->orderBy('id')->first() ?? User::factory()->role(Role::PlatformAdmin)->create(['name' => 'Pat Admin']);
    }

    /** @return array<string, mixed> */
    protected function employerApplicationData(array $overrides = []): array
    {
        return [
            'organization_name' => 'Calloway & Finch LLP', 'office_address' => '1700 K St NW', 'contact_name' => 'Jordan Ellis',
            'contact_title' => 'HR Director', 'contact_email' => 'jordan.ellis@calloway.example', 'headcount' => 140,
            ...$overrides,
        ];
    }

    /** The form post, with a timing token from a minute ago. */
    protected function employerApplyPost(District $district, array $overrides = []): array
    {
        $this->travel(-1)->minutes();
        $started = FormTimingToken::make();
        $this->travelBack();

        return $this->employerApplicationData($overrides) + ['district_id' => $district->id, 'prototype' => '1', 'authority' => '1', FormTimingToken::FIELD => $started];
    }

    /** @return array{0: EmployerApplication, 1: string} */
    protected function submitEmployerApplication(District $district, array $overrides = []): array
    {
        return app(EmployerApplications::class)->submit($this->employerApplicationData($overrides), $district, anyDistrict: $district->is_demo);
    }
}
