<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\Checks\ReviewChecklist;
use App\Services\Districts\MerchantApplications;
use App\Services\Districts\ShopConfirmations;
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

    /** The person's check before a shop goes live (ADR 0058). */
    protected function confirmShop(Merchant $merchant, string $reason = 'The legal name in Stripe is the same.'): Merchant
    {
        app(ShopConfirmations::class)->confirm($merchant, $this->staff(Role::PlatformAdmin), $reason, ShopConfirmations::shown($merchant->fresh()));

        return $merchant->fresh();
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
        $application = $this->checked($overrides);

        return app(MerchantApplications::class)->approve($application, $this->staff(), 'Independent, inside the district.', $this->reviewed($application));
    }

    /** What a reviewer confirms on this application as it is now, with every open line explained. */
    protected function reviewed(MerchantApplication $application): ReviewChecklist
    {
        return ReviewChecklist::from($this->checklistFields($application));
    }

    /** The same as the page's form sends it. @return array<string, mixed> */
    protected function checklistFields(MerchantApplication $application, array $overrides = []): array
    {
        $open = array_filter(ApplicationChecks::newest($application->fresh()), fn ($line) => $line->needsExplanation());

        return ['seen' => ReviewChecklist::key($application->fresh()), 'ticks' => array_fill_keys(array_keys(ReviewChecklist::TICKS), '1'),
            'explanations' => array_map(fn () => 'Looked at by hand, fine.', $open), ...$overrides];
    }
}
