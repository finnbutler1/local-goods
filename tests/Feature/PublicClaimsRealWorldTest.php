<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SweepsPages;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * PublicClaimsTest's wording rules, unchanged, over the pages a real
 * organization's people see (ADR 0047 step 8): the real-world honesty
 * wording ("Prototype. Payments run in Stripe test mode: no real money is
 * charged or paid out.") never says Stripe is missing or live, never
 * overclaims, and any 3x mention carries the outside-estimate label.
 * (Which signed-in roles may see business-model figures is checked by the
 * business model page tests.)
 */
class PublicClaimsRealWorldTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SweepsPages;
    use TwoTenants;

    public function test_the_real_worlds_pages_follow_the_public_claims_rules(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();

        $checked = 0;
        $sawRealWording = false;
        foreach (self::TENANT_ROLES as $role) {
            foreach ($this->pages() as $uri) {
                $response = $this->actingAs($this->tenantUser('B', $role))->get($uri);
                if (! $response->isOk() || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
                    continue;
                }
                $html = (string) $response->getContent();
                $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));
                $where = "{$uri} as B:{$role->value}";
                $checked++;
                $sawRealWording = $sawRealWording || str_contains($html, 'data-honesty-real');

                $this->assertDoesNotMatchRegularExpression(PublicClaimsTest::STRIPE_MISSING_OR_LIVE, $text, $where);
                $this->assertDoesNotMatchRegularExpression(PublicClaimsTest::OVERCLAIM, $text, $where);
                $withoutFraudSignals = preg_replace('/(\b3\s?x|three times|\d+(\.\d+)? times)[^.]{0,40}\b(usual|median)\b/i', '', $text);
                if (preg_match(PublicClaimsTest::MULTIPLIER, $withoutFraudSignals)) {
                    $this->assertStringContainsString(PublicClaimsTest::LABEL, $text, $where);
                }
            }
        }

        $this->assertGreaterThan(30, $checked);
        $this->assertTrue($sawRealWording, 'The real-world wording was on the pages checked');
    }
}
