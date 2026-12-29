<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\District;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\MerchantApplications;
use App\Support\CurrentOrganization;
use Tests\Fakes\FakeClaudeClient;

/** Merchant applications (ADR 0031) for tests. Use with FakesDcAddresses. */
trait MakesApplications
{
    protected function eligibilityReply(string $classification = 'independent', float $confidence = 0.9): FakeClaudeClient
    {
        $fake = new FakeClaudeClient(json_encode([
            'eligible' => $classification === 'independent', 'classification' => $classification, 'confidence' => $confidence,
            'reasoning' => 'A single cafe run by a local owner, as far as I know.', 'needs_human_review' => $classification === 'undetermined',
        ]));
        $this->app->instance(ClaudeClient::class, $fake);

        return $fake;
    }

    /** @return array<string, string> */
    protected function applicationData(array $overrides = []): array
    {
        return [
            'business_name' => 'Kettle & Crumb', 'address' => '1700 K St NW', 'category' => 'cafe',
            'contact_email' => 'owner@example.com', 'independence_answer' => 'One shop, owned by two neighbors who live in Adams Morgan.',
            'legal_name' => 'Kettle & Crumb LLC', 'licence_number' => '400399990001', 'applicant_name' => 'Robin Example', 'applicant_role' => 'owner', 'phone' => '(202) 555-0134',
            'location_count' => '1', 'is_franchise' => '0', 'outside_control' => '0', 'dc_area_based' => '1', 'statement' => '1',
            ...$overrides,
        ];
    }

    /** Stored straight into $district (default: the demo district), with no form checks. @return array{0: MerchantApplication, 1: string} */
    protected function apply(array $overrides = [], ?District $district = null): array
    {
        return app(MerchantApplications::class)->submit($this->applicationData($overrides), $district ?? CurrentOrganization::demoDistrict());
    }

    protected function staff(Role $role = Role::BidAdmin): User
    {
        return $this->loginFor($role) ?? User::factory()->role($role)->create(['name' => 'Sam Taylor']);
    }

    protected function checked(array $overrides = []): MerchantApplication
    {
        [$application] = $this->apply($overrides);

        return app(MerchantApplications::class)->runCheck($application, $this->staff());
    }

    protected function approved(array $overrides = []): MerchantApplication
    {
        return app(MerchantApplications::class)->approve($this->checked($overrides), $this->staff(), 'Independent, inside the district.');
    }
}
