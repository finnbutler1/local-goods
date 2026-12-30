<?php

namespace Tests\Feature;

use App\Enums\OrganizationKind;
use App\Services\Sandbox\Sandbox;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\UsesSandboxes;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** What we say about residential buildings, everywhere we say it (ADR 0062). */
class BuildingDisclosuresTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_every_page_that_should_says_the_ai_was_never_tested_on_residents(): void
    {
        $this->assertSame('Never tested on residential payments. Our accuracy figures come from employee-style cases.', OrganizationKind::AI_NOTICE);
        foreach (['home', 'eval', 'faq'] as $page) {
            $html = $this->get(route($page))->assertOk()->assertSee(OrganizationKind::AI_NOTICE)->getContent();
            $this->assertSame([], AccessibilityAudit::problems($html), $page);
        }
        $this->assertStringContainsString(OrganizationKind::AI_NOTICE, (string) preg_replace('/\s+/', ' ', (string) file_get_contents(base_path('TRANSPARENCY.md'))));

        $this->artisan('sandbox:build-template')->assertSuccessful();
        $this->startSandbox();
        $this->switchRole('building_manager');
        $this->sandboxGet(route('building.home'))->assertOk()->assertSee(OrganizationKind::AI_NOTICE);
        $this->sandboxGet(route('building.reports'))->assertOk()->assertSee(OrganizationKind::AI_NOTICE);
        $this->switchRole('resident');
        $this->sandboxGet(route('resident.wallet'))->assertOk()->assertSee(OrganizationKind::AI_NOTICE);
        $this->switchRole('employee');
        $this->sandboxGet(route('employee.wallet'))->assertOk()->assertDontSee(OrganizationKind::AI_NOTICE);
    }

    public function test_the_landing_section_opens_the_sandbox_as_the_building_manager(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<section id="residential-buildings".*?</section>~s', $html, $section));
        foreach (['For Residential Buildings', e(OrganizationKind::EARLY), 'href="'.route('contact').'"', 'Spend where you live.', 'No real building has joined, and none can yet.', 'Try it as a building manager', 'data-agree-terms', 'name="as" value="building_manager"'] as $words) {
            $this->assertStringContainsString($words, $section[0]);
        }
        $this->assertDoesNotMatchRegularExpression('/partner|endorse|\$\d/i', $section[0]);
        preg_match_all('~<(?:p|span)[^>]*stop-num[^>]*>.*?(\d+)~s', $html, $numbers);
        $this->assertSame(array_unique($numbers[1]), $numbers[1], 'No stop number twice');

        $this->artisan('sandbox:build-template')->assertSuccessful();
        $this->sandboxPost(route('sandbox.start'), ['as' => 'building_manager'])->assertRedirect(route('building.home'));
        $this->sandboxGet(route('building.home'))->assertOk()->assertSee('The Alderwick')->assertSee('data-latest-month="shown"', false);
    }

    public function test_with_sandboxes_off_there_is_no_section_and_no_dead_link(): void
    {
        config(['sandbox.enabled' => false]);
        $this->assertFalse(Sandbox::enabled());
        $this->get(route('home'))->assertOk()->assertDontSee('residential-buildings');
        $this->get(route('faq'))->assertOk()->assertSee('no real building can join')->assertDontSee(route('sandbox.show'));
        $this->get(route('coming-next'))->assertOk()->assertDontSee('residential-buildings');
    }

    public function test_the_live_terms_and_privacy_say_nothing_about_buildings(): void
    {
        foreach (['terms', 'privacy'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee('residential')->assertDontSee('resident');
        }
    }

    public function test_nothing_claims_landlord_feedback_or_that_a_person_only_decides_what_the_ai_holds(): void
    {
        $this->assertSame('Early concept. We\'re looking for feedback from landlords and property managers.', OrganizationKind::EARLY);
        $this->assertSame('Small payments go through if it finds nothing wrong. A person decides every payment it holds and every larger one.', OrganizationKind::WHO_DECIDES);
        foreach (['home', 'faq'] as $page) {
            $this->get(route($page))->assertOk()->assertSee(OrganizationKind::EARLY)->assertSee(OrganizationKind::AI_NOTICE.' '.OrganizationKind::WHO_DECIDES);
        }
        $files = [base_path('README.md'), base_path('TRANSPARENCY.md'), base_path('CHANGELOG.md'), ...glob(base_path('docs/adr/*.md')),
            ...array_map(fn ($file) => $file->getPathname(), [...File::allFiles(resource_path('views')), ...File::allFiles(app_path())])];
        foreach ($files as $file) {
            $words = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/landlord feedback|feedback from (?:a )?landlords?\b(?! and property managers)|landlords? (?:told|asked|said)|shaped by|only sorts/i', $words, $file);
        }
    }
}
