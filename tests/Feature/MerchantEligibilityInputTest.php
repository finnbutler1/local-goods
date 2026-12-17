<?php

namespace Tests\Feature;

use App\Models\MerchantApplication;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\TestCase;

/**
 * Merchant Eligibility Matching's input for an application must not change
 * when applications choose their district (ADR 0047 step 9): no district,
 * slug, BID or is_demo field may reach the AI.
 *
 * tests/Fixtures/eligibility/demo-application-ai-input.json was recorded
 * from this exact application before any step-9 code changed.
 */
class MerchantEligibilityInputTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/eligibility/demo-application-ai-input.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
    }

    /** @return array{system: string, user: string} */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(base_path(self::FIXTURE)), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_ai_input_for_a_demo_application_is_unchanged(): void
    {
        $claude = $this->eligibilityReply();

        $application = $this->checked();

        $this->assertCount(1, $claude->calls);
        $this->assertSame(MerchantApplication::ELIGIBILITY_CHECKED, $application->status);
        $this->assertSame($this->fixture()['system'], $claude->calls[0]['system'], 'The eligibility prompt is what it was before step 9');
        $this->assertSame($this->fixture()['user'], $claude->calls[0]['user'], 'The eligibility AI input is what it was before step 9');
    }
}
