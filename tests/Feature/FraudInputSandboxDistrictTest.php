<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use Database\Seeders\SandboxSecondDistrictSeeder as Second;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesFakeStripe;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * A payment in the sandbox's second demo district (ADR 0047 step 4) reaches
 * Redemption Fraud Detection with exactly the input a Golden Triangle payment
 * has: the same prompt, the same fields as the recording made before step 3
 * (tests/Fixtures/fraud/demo-merchant-ai-input.json), and no district, BID,
 * world or membership in it. FraudInputDistrictTest covers the live-style
 * worlds; this covers the second district as a visitor plays it.
 */
class FraudInputSandboxDistrictTest extends TestCase
{
    use RefreshDatabase, UsesFakeStripe, UsesSandboxes;

    public function test_a_payment_in_the_second_district_sends_the_ai_no_district_field(): void
    {
        $this->setUpSandboxes();
        $this->fakeStripe();
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/fraud/demo-merchant-ai-input.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->startSandbox();
        $this->sandboxPost(route('sandbox.district'), ['district' => Second::SLUG])->assertRedirect();
        $this->switchRole('employee');
        $cafe = $this->insideSandbox(fn () => Merchant::where('name', 'Kettlewhistle Café')->firstOrFail());
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $cafe->id, 'amount' => '12.65'])->assertSessionHasNoErrors();
        $sale = $this->insideSandbox(fn () => Redemption::orderByDesc('id')->firstOrFail());

        $this->assertSame($cafe->id, $sale->merchant_id);
        $this->assertCount(1, $claude->calls);
        $this->assertSame($fixture['system'], $claude->calls[0]['system'], 'The same frozen prompt');
        $input = json_decode($claude->calls[0]['user'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys(json_decode($fixture['user'], true)), array_keys($input), 'Exactly the recorded fields, in order');
        $this->assertSame(array_keys($fixture['signals']), array_keys($sale->signals));
        $this->assertSame(['cafe', 1265], [$input['merchant_category'], $input['amount_cents']]);

        foreach (['district', 'bid', 'slug', 'larkspur', 'golden', 'is_demo', 'demo', 'membership', 'organization', 'Kettlewhistle', 'Tallowbrook', 'latitude', '38.90'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $claude->calls[0]['user'], $word);
            $this->assertStringNotContainsStringIgnoringCase($word, json_encode($sale->signals), $word);
        }
    }
}
