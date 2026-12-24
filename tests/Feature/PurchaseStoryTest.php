<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditPurchase;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\PurchaseStory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** What an employer reads about a refunded or disputed purchase, and about paused giving (ADR 0051): plain words, true amounts. */
class PurchaseStoryTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    public function test_refunds(): void
    {
        $purchase = $this->buy(10000);
        $this->assertSame([], PurchaseStory::of($purchase));
        $refund = $this->dashboardRefund($purchase, 4000);
        $this->tell($refund);
        $this->assertStory($purchase, 'Partly refunded', '$40.00 went back to the card on ', '$40.00 of credits came off your balance. Nothing is owed for it.');
        $this->failsInStripe($refund);
        $this->assertStory($purchase, 'Refund didn\'t go through', 'A refund of $40.00 to the card failed');
        $this->assertNull(PurchaseStory::paused($this->acme));
    }

    public function test_a_refund_with_a_shortfall_that_is_then_covered(): void
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $refund = $this->dashboardRefund($purchase, 10000);
        $this->tell($refund);
        $this->assertStory($purchase, 'Refunded', '$100.00 went back to the card', '$30.00 of credits came off your balance. $70.00 is still missing, because those credits had already been given out.');
        $this->assertStringContainsString('$70.00 of the credits it paid for had already been given out', PurchaseStory::paused($this->acme));

        $this->feesEarned();
        $this->settle($refund, 'cover', 7000);
        $this->assertStory($purchase, 'Refunded', 'Local Goods covered $70.00. Nothing is owed for it.');
        $this->assertNull(PurchaseStory::paused($this->acme));
    }

    public function test_disputes(): void
    {
        $won = $this->buy(5000);
        $id = $this->dispute($won, 5000);
        $this->tellDispute($id);
        $this->assertStory($won, 'Disputed', 'is questioning this payment and has taken $50.00 back while it decides', 'If the bank decides for you, it comes back.');
        $this->won($id);
        $this->assertStory($won, 'Dispute settled in your favor', 'then returned the $50.00. The payment stands');

        $lost = $this->buy(5000);
        $id = $this->dispute($lost, 5000);
        $this->tellDispute($id);
        $this->lost($id);
        $this->assertStory($lost, 'Payment reversed by the bank', 'decided to return $50.00 to the card');

        $asked = $this->buy(5000);
        $this->tellDispute($this->dispute($asked, 5000, 'warning_needs_response'));
        $this->assertStory($asked, 'Bank question', 'No money has moved and your credits are unchanged.');
    }

    public function test_the_employer_page_says_it_without_stripe_words_and_pauses_the_forms(): void
    {
        $hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create(['name' => 'Synthetic Hrperson']);
        OrganizationMembership::ensure($hr, Role::EmployerAdmin, $this->acme);
        $purchase = $this->buy(10000);
        $page = $this->actingAs($hr)->get(route('employer.dashboard'))->assertOk()->assertDontSee('data-giving-paused', false)->assertDontSee('data-purchase-story', false);
        $this->assertStringNotContainsString('giving-paused-note', $page->getContent());

        $this->give(7000);
        $this->tell($this->dashboardRefund($purchase, 10000));
        $html = $this->get(route('employer.dashboard'))->assertOk()->assertSee('Giving credits is paused')->assertSee('$70.00 of the credits it paid for')
            ->assertSee('Credits your team already has still work')->getContent();
        $this->assertSame(2, preg_match_all('/<fieldset\s+disabled[^>]*>\s*<legend class="sr-only">Give credits to/', $html));
        $this->assertSame([], AccessibilityAudit::problems($html));

        foreach (PurchaseStory::of($purchase->fresh()) as $part) {
            $words = $part['label'].' '.$part['sentence'].' '.PurchaseStory::paused($this->acme);
            $this->assertDoesNotMatchRegularExpression('/stripe|webhook|dashboard|shortfall|ledger|transfer|reversal|\b(re|dp|pi)_/i', $words);
        }
    }

    private function assertStory(CreditPurchase $purchase, string $label, string ...$sentences): void
    {
        $story = PurchaseStory::of($purchase->fresh());
        $this->assertCount(1, $story);
        $this->assertSame($label, $story[0]['label']);
        foreach ($sentences as $sentence) {
            $this->assertStringContainsString($sentence, $story[0]['sentence']);
        }
    }
}
