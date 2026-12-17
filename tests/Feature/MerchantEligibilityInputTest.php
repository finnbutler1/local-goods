<?php

namespace Tests\Feature;

use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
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
    use MakesEmployerApplications;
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

    public function test_an_application_in_a_second_district_sends_the_identical_input(): void
    {
        $claude = $this->eligibilityReply();
        $real = $this->realDistrict(open: false, slug: 'gt-second');
        $real->forceFill(['merchant_applications_opened_at' => now()])->save();

        // Through the form path, whose own address lookup must not reach the AI.
        [$application] = app(MerchantApplications::class)->applyFromForm($this->applicationData(), $real);
        $this->assertSame([], $claude->calls, 'Sending an application never calls the AI');
        app(MerchantApplications::class)->runCheck($application, $this->staff());

        $this->assertCount(1, $claude->calls);
        $this->assertSame($this->fixture()['system'], $claude->calls[0]['system']);
        $this->assertSame($this->fixture()['user'], $claude->calls[0]['user'], 'Byte for byte the demo application\'s input');
        foreach (['district', 'gt-second', 'Real Test', 'bid', 'is_demo', 'demo', 'slug'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $claude->calls[0]['user']);
        }
    }
}
