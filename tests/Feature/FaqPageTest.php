<?php

namespace Tests\Feature;

use App\Enums\OrganizationKind;
use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

class FaqPageTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    public function test_the_faq_is_public_with_five_groups_and_native_details(): void
    {
        $html = $this->get('/faq')->assertOk()->assertSee('Last updated')->getContent();

        foreach (['For employees', 'For employers', 'For businesses', 'For BIDs', 'Money and safety'] as $group) {
            $this->assertMatchesRegularExpression('/<h2[^>]*>\s*'.preg_quote($group, '/').'\s*<\/h2>/', $html, $group);
        }
        $this->assertGreaterThanOrEqual(12, substr_count($html, '<details'));
        $this->assertSame(substr_count($html, '<details'), substr_count($html, '<summary'));
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringNotContainsString('data-faq', $html, 'It must work without JavaScript.');
    }

    public function test_it_says_it_is_for_every_kind_of_independent_business(): void
    {
        $this->get('/faq')->assertSee('a bookshop, a florist', false)->assertSee('a barber, a salon', false);
    }

    /** Held payments are decided by "the BID or Local Goods", never by "a person" alone (ADR 0059). */
    public function test_the_faq_and_the_home_page_say_who_decides_held_payments(): void
    {
        $this->get('/faq')->assertSee('A person at the BID or Local Goods then looks at it and decides.', false)
            ->assertSee('A person at the BID or Local Goods decides every shop and every held payment.', false)
            ->assertDontSee('A person at the BID decides', false);
        // Finn's own sentence after the residential notice (2026-12-30, ADR 0062) is the one exception.
        $this->assertStringNotContainsString('A person decides every', str_replace(OrganizationKind::WHO_DECIDES, '', $this->get('/faq')->getContent()));
        $this->get('/')->assertSee('it waits for review by the BID or Local Goods', false)->assertSee('anything the check holds wait for the BID or Local Goods', false);
    }

    public function test_it_links_to_privacy_and_security(): void
    {
        $this->get('/faq')->assertSee(route('privacy'), false)->assertSee(route('security'), false);
    }

    public function test_the_footer_and_the_landing_page_link_to_it(): void
    {
        $this->get('/')->assertSee('href="'.route('faq').'"', false);
        $this->get('/contact')->assertSee('href="'.route('faq').'"', false);
    }

    public function test_the_dashboards_have_a_questions_link(): void
    {
        $this->seed(DatabaseSeeder::class);
        foreach ([Role::EmployerAdmin, Role::Employee, Role::Merchant] as $role) {
            $this->signIn($role);
            $html = $this->get(route($role->dashboardRoute()))->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('faq').'"', $html, $role->value);
            $this->assertStringContainsString('Questions?', $html, $role->value);
        }
    }
}
