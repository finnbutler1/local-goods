<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Controllers\JudgeController;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

class JudgeLandingTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    public function test_the_landing_page_explains_local_goods_and_numbers_the_tour(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->signIn(Role::Judge);

        $page = $this->get('/judge')->assertOk()
            ->assertSee('Why Local Goods exists')
            ->assertDontSee('What Local Goods is')
            ->assertSee('commute in, sit at a desk, commute out')
            ->assertSee('Redemption Fraud Detection')
            ->assertSeeInOrder(['Employee wallet', 'Fraud Review', 'AI Eval', 'Merchant Eligibility', 'Merchant Applications', 'Employer dashboard', 'Merchant dashboard'])
            ->assertSee('Employers are set up by Local Goods today; a self sign-up form is built but switched off (try it in Try it yourself).')
            ->assertDontSee('Coming in a later build')
            ->assertSee('Payments and merchant payouts run on Stripe Connect in test mode (real Stripe transactions, no real money)')
            ->assertDontSee('later build')
            ->assertSee('append-only ledger')
            ->assertDontSee('holds and moves the money');

        // The nine tour links all open for a judge (the adjudication step was retired, ADR 0041;
        // Merchant Applications was added with the sandbox's "A new shop joins", ADR 0045 addendum).
        preg_match_all('/<a href="([^"]+)" class="tap-target text-primary underline decoration-primary/', $page->getContent(), $links);
        $this->assertCount(9, $links[1]);
        $this->assertContains(route('bid-admin.applications'), $links[1]);

        foreach ($links[1] as $link) {
            $this->followingRedirects()->get($link)->assertOk();
        }
    }

    public function test_judge_home_links_to_security_and_trust_for_the_public_and_a_named_judge(): void
    {
        $this->seed(DatabaseSeeder::class);
        DemoAccountSeeder::seedPublicReviewer(config('demo.accounts.judge'));
        $public = User::where('reviewer_type', ReviewerType::Public)->sole();
        $named = User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::ContestJudge]);

        foreach ([$public, $named] as $judge) {
            $this->actingAs($judge)->get('/judge')->assertOk()
                ->assertSee('href="'.route('security').'"', false)
                ->assertSee('Security &amp; Trust', false);
        }
    }

    public function test_every_tour_screen_is_built(): void
    {
        $this->signIn(Role::Judge);
        $html = $this->get('/judge')->getContent();

        $this->assertSame(0, substr_count($html, 'Coming in a later build'));
        $this->assertTrue(collect(JudgeController::tour())->every('available'));
    }

    public function test_no_adjudication_card_before_a_set_is_published(): void
    {
        $this->signIn(Role::Judge);

        $this->get('/judge')->assertOk()
            ->assertDontSee('id="independent-check-heading"', false)
            ->assertDontSee('Help check the AI');
    }

    public function test_opening_the_landing_page_leaves_view_as_mode(): void
    {
        $this->signIn(Role::Judge);
        $this->get('/judge/view-as/merchant');

        $this->get('/judge')->assertSessionMissing('view_as');
    }
}
