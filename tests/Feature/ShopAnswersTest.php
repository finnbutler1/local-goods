<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ConfirmApplicationEmail;
use App\Mail\MerchantApplicationCorrectionEmail;
use App\Models\MerchantApplication;
use App\Models\MerchantApplicationStatement;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\ApplicantAnswers;
use App\Services\Districts\MerchantApplications;
use App\Services\Districts\SignedStatement;
use App\Services\Email\ApplicationEmailConfirmation;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\SendsEmail;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * What a shop answers and signs (ADR 0058): the questions, the signature,
 * correcting before a decision, applying again after a decline, and
 * confirming the email address.
 */
class ShopAnswersTest extends TestCase
{
    use DuringJudging, FakesDcAddresses, MakesApplications, RefreshDatabase, SendsEmail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    private function send(array $overrides = []): MerchantApplication
    {
        $this->post('/apply', [...$this->applicationData(), 'prototype' => '1', ...$overrides])->assertOk();

        return MerchantApplication::latest('id')->firstOrFail();
    }

    private function openStatusPage(MerchantApplication $application): void
    {
        $this->withSession(['merchant_application_id' => $application->id]);
    }

    public function test_the_answers_are_saved_tidied_and_signed_for(): void
    {
        $application = $this->send(['licence_number' => '4003-9999 0001', 'phone' => '1 (202) 555-0134', 'contact_email' => 'Owner@Example.com']);

        $this->assertSame([
            'business_name' => 'Kettle & Crumb', 'legal_name' => 'Kettle & Crumb LLC', 'licence_number' => '400399990001', 'address' => '1700 K St NW', 'category' => 'cafe',
            'applicant_name' => 'Robin Example', 'applicant_role' => 'owner', 'contact_email' => 'owner@example.com', 'phone' => '2025550134',
            'location_count' => 1, 'is_franchise' => false, 'outside_control' => false, 'dc_area_based' => true,
            'independence_answer' => 'One shop, owned by two neighbors who live in Adams Morgan.',
        ], ApplicantAnswers::of($application));

        $signed = $application->statements()->sole();
        $this->assertSame(['Robin Example', 'owner', 'I may act for this business, and these answers are true.'], [$signed->name, $signed->role, $signed->wording()]);
        $this->assertEquals(ApplicantAnswers::of($application), $signed->answers);
        $this->assertNotNull($signed->signed_at);
    }

    public function test_the_ticks_stand_in_for_a_legal_name_and_a_license(): void
    {
        $application = $this->send(['legal_name' => '', 'same_name' => '1', 'licence_number' => '', 'no_licence' => '1', 'independence_answer' => '']);

        $this->assertSame(['Kettle & Crumb', null, ''], [$application->legal_name, $application->licence_number, $application->independence_answer]);
    }

    public static function wrongAnswers(): array
    {
        return [
            'no legal name and no tick' => ['legal_name', ''], 'no license and no tick' => ['licence_number', ''], 'nine digits, like a tax number' => ['licence_number', '123-45-6789'],
            'not a license' => ['licence_number', 'see the wall'], 'no name' => ['applicant_name', ''], 'another role' => ['applicant_role', 'customer'], 'a short phone number' => ['phone', '555-0134'],
            'words in the phone number' => ['phone', '2025550134 ask for Robin'], 'no locations' => ['location_count', '0'], 'locations in words' => ['location_count', 'one'],
            'franchise not answered' => ['is_franchise', ''], 'control not answered' => ['outside_control', ''], 'area not answered' => ['dc_area_based', 'maybe'],
            'a Social Security number in the note' => ['independence_answer', 'My number is 123-45-6789.'], 'not signed' => ['statement', ''],
        ];
    }

    #[DataProvider('wrongAnswers')]
    public function test_a_wrong_answer_is_refused_and_the_rest_is_kept(string $field, string $value): void
    {
        $before = MerchantApplication::count();
        $page = $this->from('/apply')->followingRedirects()->post('/apply', [...$this->applicationData(), 'prototype' => '1', $field => $value])->assertOk()->getContent();

        $this->assertSame($before, MerchantApplication::count());
        $this->assertSame([], AccessibilityAudit::problems($page));
        $this->assertStringContainsString('href="#apply-'.$field.'"', $page);
        $this->assertStringContainsString('id="apply-'.$field.'-error"', $page);
        $field === 'business_name' || $this->assertStringContainsString('value="Kettle &amp; Crumb"', $page);
        $field === 'applicant_name' || $this->assertStringContainsString('value="Robin Example"', $page);
    }

    public function test_the_form_uses_the_right_phone_keyboards(): void
    {
        $page = $this->get('/apply')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="phone" type="tel"[^>]*autocomplete="tel"/', $page);
        $this->assertMatchesRegularExpression('/name="contact_email" type="email"[^>]*inputmode="email"/', $page);
        $this->assertMatchesRegularExpression('/name="location_count"[^>]*inputmode="numeric"/', $page);
        $this->assertStringNotContainsString('type="file"', $page);
        $this->assertSame([], AccessibilityAudit::problems($page));
    }

    /** An application names the wording it was signed under, so an old one may never change. A new one is added here too. */
    public function test_the_wordings_that_were_signed_never_change(): void
    {
        $this->assertSame(['2026-12-28' => 'I may act for this business, and these answers are true.'], SignedStatement::WORDINGS);
    }

    public function test_a_signature_is_never_edited_or_deleted(): void
    {
        $signed = $this->send()->statements()->sole();
        foreach ([fn () => $signed->update(['name' => 'Someone Else']), fn () => $signed->delete()] as $change) {
            try {
                $change();
                $this->fail('It must refuse.');
            } catch (LogicException) {
                $this->assertSame('Robin Example', MerchantApplicationStatement::sole()->name);
            }
        }
    }

    public function test_correcting_an_answer_starts_the_checks_over_and_needs_a_new_signature(): void
    {
        $application = $this->checked();
        $this->assertSame(MerchantApplication::ELIGIBILITY_CHECKED, $application->status);
        $this->openStatusPage($application);

        $page = $this->get('/apply/status/edit')->assertOk()->assertSee('value="Kettle &amp; Crumb LLC"', false)->assertSee('value="400399990001"', false)->getContent();
        $this->assertSame([], AccessibilityAudit::problems($page));
        $this->assertDoesNotMatchRegularExpression('/id="apply-statement"[^>]*checked/', $page, 'Signed again by hand');

        $answers = $this->applicationData(['address' => '1100 Connecticut Ave NW']);
        $this->post('/apply/status/edit', ['statement' => ''] + $answers)->assertSessionHasErrors('statement');
        $this->post('/apply/status/edit', $answers)->assertRedirect('/apply/status')->assertSessionHas('status');

        $fresh = $application->fresh();
        $this->assertSame([MerchantApplication::APPLIED, '1100 Connecticut Ave NW', null, null, null], [$fresh->status, $fresh->address, $fresh->inside_district, $fresh->ai_classification, $fresh->latitude]);
        $this->assertSame(2, $fresh->statements()->count());
        $this->assertSame('1700 K St NW', $fresh->statements()->first()->answers['address'], 'The first signature keeps its own answers');
        $this->get('/apply/status')->assertSee('Answers corrected');

        // The same answers again: a form sent twice.
        $this->post('/apply/status/edit', $answers)->assertSessionHas('notice');
        $this->assertSame([2, 3], [$fresh->statements()->count(), $fresh->events()->count()]);
    }

    public function test_a_correction_before_the_first_check_is_not_called_a_request(): void
    {
        [$application] = $this->apply();
        app(MerchantApplications::class)->correct($application, $this->applicationData(['location_count' => '2']));
        app(MerchantApplications::class)->askForCorrection($application->fresh(), $this->staff(), 'Please check the address.');

        $this->assertSame(['Applied', 'Answers corrected', 'Correction asked for'], $application->events()->get()->map->title()->all());
    }

    public function test_an_approval_of_answers_that_changed_meanwhile_is_refused(): void
    {
        $application = $this->checked();
        $staff = $this->staff();
        $reviewed = $this->reviewed($application);
        app(MerchantApplications::class)->correct($application->fresh(), $this->applicationData(['location_count' => '9']));

        $this->expectException(InvalidArgumentException::class);
        app(MerchantApplications::class)->approve($application, $staff, 'What I saw looked fine.', $reviewed);
    }

    public function test_answers_corrected_while_the_ai_was_thinking_are_not_the_ones_checked(): void
    {
        [$application] = $this->apply();
        $stale = $application->fresh();
        $answer = $this->eligibilityReply()->json('', '', []);
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(function () use ($application, $answer) {
            app(MerchantApplications::class)->correct($application->fresh(), $this->applicationData(['business_name' => 'Another Name']));

            return $answer;
        }));

        try {
            app(MerchantApplications::class)->runCheck($stale, $this->staff());
            $this->fail('It must refuse.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(MerchantApplications::MOVED_ON, $e->getMessage());
        }
        $this->assertSame([MerchantApplication::APPLIED, null], [$application->fresh()->status, $application->fresh()->ai_classification]);
    }

    public function test_nothing_is_corrected_after_a_decision_or_without_the_private_link(): void
    {
        $this->get('/apply/status/edit')->assertNotFound();
        $this->post('/apply/status/edit', $this->applicationData())->assertNotFound();

        $application = $this->approved();
        $this->openStatusPage($application);
        $this->get('/apply/status/edit')->assertRedirect('/apply/status');
        $this->post('/apply/status/edit', $this->applicationData(['address' => '1100 Connecticut Ave NW']))->assertSessionHas('error', MerchantApplications::MOVED_ON);
        $this->assertSame('1700 K St NW', $application->fresh()->address);
    }

    public function test_a_corrected_address_outside_the_district_changes_nothing(): void
    {
        $application = $this->checked();
        $this->openStatusPage($application);

        $this->post('/apply/status/edit', $this->applicationData(['address' => '50 Massachusetts Ave NE']))->assertSessionHasErrors(['address' => MerchantApplications::OUTSIDE]);

        $this->assertSame([MerchantApplication::ELIGIBILITY_CHECKED, '1700 K St NW'], [$application->fresh()->status, $application->fresh()->address]);
    }

    public function test_the_reviewer_asks_for_a_correction_and_the_shop_sees_it(): void
    {
        $this->emailOn();
        $application = $this->checked(['contact_email' => 'owner@inbox.test']);
        $this->signIn(Role::BidAdmin);
        $url = route('bid-admin.applications.correction', $application);

        $this->post($url, ['note' => ''])->assertSessionHasErrors('note', null, 'correction');
        $this->post($url, ['note' => 'The license belongs to another address.'])->assertSessionHas('status');
        $this->post($url, ['note' => 'The license belongs to another address.']);   // sent twice
        Mail::assertSent(MerchantApplicationCorrectionEmail::class, fn ($m) => ! str_contains($m->render(), 'another address'));
        Mail::assertSentCount(1);
        $this->assertSame(1, $application->events()->where('reason', 'The license belongs to another address.')->count());
        $this->assertSame(MerchantApplication::ELIGIBILITY_CHECKED, $application->fresh()->status);
        $this->get(route('bid-admin.applications.show', $application))->assertSee('Waiting for the shop to correct:');
        auth()->logout();

        $this->openStatusPage($application);
        $this->get('/apply/status')->assertSee('Please correct something')->assertSee('The license belongs to another address.')->assertSee('Correct my answers');
        $this->post('/apply/status/edit', $this->applicationData(['contact_email' => 'owner@inbox.test', 'licence_number' => '400399990002']));
        $this->assertNull($application->fresh()->correction_note);
    }

    public function test_an_application_from_before_the_new_questions_is_finished_from_its_link(): void
    {
        $old = array_intersect_key($this->applicationData(), array_flip(['business_name', 'address', 'category', 'contact_email', 'independence_answer']));
        [$application] = app(MerchantApplications::class)->submit($old, $this->apply()[0]->district);
        $this->assertTrue($application->lacksAnswers());
        $this->openStatusPage($application);

        $this->get('/apply/status')->assertOk()->assertSee('We need a few more answers');
        $page = $this->get('/apply/status/edit')->assertOk()->assertSee('Finish your application')->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="(is_franchise|outside_control|dc_area_based|applicant_role)"[^>]*checked/', $page, 'Nothing is guessed');
        $this->post('/apply/status/edit', $this->applicationData())->assertSessionHas('status');

        $this->assertFalse($application->fresh()->lacksAnswers());
    }

    public function test_after_a_decline_the_shop_applies_again_with_the_form_filled_in(): void
    {
        $first = $this->checked();
        $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.applications.decline', $first), ['reason' => 'The license has ended.', ...$this->checklistFields($first), 'confirmed' => Confirmations::DECLINE_APPLICATION])->assertSessionHas('status');
        auth()->logout();

        $this->openStatusPage($first);
        $this->get('/apply/status')->assertSee('The license has ended.')->assertSee(route('apply', ['again' => 1]), false);
        $page = $this->get('/apply?again=1')->assertOk()->assertSee('data-apply-again', false)->assertSee('value="Robin Example"', false)->getContent();
        $this->assertSame([], AccessibilityAudit::problems($page));
        $second = $this->send(['again' => '1', 'licence_number' => '400399990003']);

        $this->assertSame($first->id, $second->previous_application_id);
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.applications.show', $second))->assertSee('data-previous-application', false)->assertSee('The license has ended.');
    }

    public function test_the_form_never_opens_or_links_to_an_application_that_is_not_this_browsers(): void
    {
        $first = $this->checked();
        app(MerchantApplications::class)->decline($first, $this->staff(), 'Not a shop.', $this->reviewed($first));

        $this->get('/apply?again=1')->assertOk()->assertDontSee('data-apply-again', false)->assertDontSee('Robin Example');
        $this->assertNull($this->send(['again' => '1', 'previous_application_id' => (string) $first->id])->previous_application_id);
        // Open, but not declined: nothing to follow.
        $open = $this->checked();
        $this->openStatusPage($open);
        $this->get('/apply?again=1')->assertDontSee('data-apply-again', false);
    }

    public function test_the_email_is_confirmed_by_the_button_and_never_by_opening_the_link(): void
    {
        $this->emailOn();
        $application = $this->send(['contact_email' => 'owner@inbox.test']);
        $link = null;
        Mail::assertSent(ConfirmApplicationEmail::class, function ($m) use (&$link) {
            $link = $m->link;
            $this->assertStringNotContainsString('Kettle', $m->render(), 'Anyone can type any address: repeat nothing they typed');

            return $m->hasTo('owner@inbox.test');
        });
        $this->assertStringNotContainsString('owner', $link);

        $this->get($link)->assertOk()->assertSee('Confirm my email address')->assertDontSee('Kettle');
        $this->assertNull($application->fresh()->email_confirmed_at);
        $this->post(str_replace('signature=', 'signature=0', $link))->assertForbidden();
        $this->post($link)->assertOk()->assertSee('data-email-confirmed', false);
        $first = $application->fresh()->email_confirmed_at;
        $this->travel(1)->hours();
        $this->post($link)->assertOk()->assertSee('data-email-confirmed', false);

        $this->assertEquals($first, $application->fresh()->email_confirmed_at);
        $this->assertGuest();
        $this->openStatusPage($application);
        $this->get('/apply/status')->assertDontSee('data-email-needed', false);
    }

    public function test_a_corrected_email_has_to_be_confirmed_again(): void
    {
        $this->emailOn();
        $application = $this->send(['contact_email' => 'owner@inbox.test']);
        $old = ApplicationEmailConfirmation::link($application);
        $this->post($old);
        $this->openStatusPage($application);
        $this->post('/apply/status/edit', $this->applicationData(['contact_email' => 'shop@inbox.test']))->assertSessionHas('status', fn ($s) => str_contains($s, 'We sent you an email'));

        $this->assertNull($application->fresh()->email_confirmed_at);
        $this->post($old)->assertOk()->assertSee('no longer on the application');
        $this->assertNull($application->fresh()->email_confirmed_at);
        $this->get('/apply/status')->assertSee('data-email-needed', false)->assertSee('s…@inbox.test');
        $this->post('/apply/status/email')->assertSessionHas('status');
        Mail::assertSent(ConfirmApplicationEmail::class, 3);
    }

    public function test_an_address_confirmed_on_the_application_is_not_asked_for_again_after_approval(): void
    {
        $this->emailOn();
        $application = $this->approved(['contact_email' => 'owner@inbox.test']);
        DB::table('merchant_applications')->where('id', $application->id)->update(['email_confirmed_at' => now()]);

        $user = app(MerchantApplications::class)->startOnboarding($application->fresh());

        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(['Kettle & Crumb LLC', '400399990001'], [$user->merchant->legal_name, $user->merchant->licence_number]);
    }

    public function test_with_email_off_nothing_is_sent_or_asked(): void
    {
        $application = $this->send();
        $this->openStatusPage($application);

        $this->get('/apply/status')->assertOk()->assertDontSee('data-email-needed', false);
        $this->get('/apply')->assertSee('We send no email.');
    }

    public function test_judges_never_see_the_name_phone_or_license_number(): void
    {
        $application = $this->checked();
        $this->signIn(Role::Judge);
        $page = str_replace('<wbr>', '', $this->get(route('bid-admin.applications.show', $application))->assertOk()->assertSee('Hidden from reviewers')->getContent());
        foreach (['Robin Example', '555-0134', '2025550134', '400399990001', 'owner@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $page);
        }
        $this->post(route('bid-admin.applications.correction', $application), ['note' => 'Trying as a judge'])->assertForbidden();

        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.applications.show', $application))->assertSee('Robin Example')->assertSee('(202) 555-0134')->assertSee('400399990001');
    }
}
