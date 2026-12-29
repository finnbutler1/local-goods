<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantApplicationCheck;
use App\Models\MerchantApplicationEvent;
use App\Models\User;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\Checks\DcLicences;
use App\Services\Districts\Checks\ReviewChecklist;
use App\Services\Districts\MerchantApplications;
use App\Services\Email\ApplicationEmailConfirmation;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\SendsEmail;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * The automatic checks and the reviewer's checklist (ADR 0058): each check in
 * all three results, what blocks an approval, and what a person must explain.
 */
class ApplicationChecksTest extends TestCase
{
    use DuringJudging, FakesDcAddresses, MakesApplications, RefreshDatabase, SendsEmail;

    private const NUMBER = '400399990001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    /** @return array{0: string, 1: string} */
    private function line(MerchantApplication $application, string $name): array
    {
        $line = ApplicationChecks::newest($application->fresh())[$name];

        return [$line->result, $line->reason];
    }

    /** Changes DC's record for the shop's license. */
    private function dcSays(array $changes): void
    {
        $this->dcLicences[self::NUMBER] = [[...$this->dcLicences[self::NUMBER][0], ...$changes]];
    }

    /** DC's midnight at the start of that day, as its layer sends dates. */
    private static function dcMidnight(string $day): int
    {
        return Carbon::parse($day, 'America/New_York')->startOfDay()->getTimestampMs();
    }

    private function post_(string $what, MerchantApplication $application, array $fields = []): mixed
    {
        return $this->post(route('bid-admin.applications.'.$what, $application), ['reason' => 'Independent, inside the district.', ...$this->checklistFields($application), ...$fields]);
    }

    private function assertRefused(Closure $step, string $message): void
    {
        try {
            $step();
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }
        $this->fail('It must refuse.');
    }

    public function test_a_shop_that_fits_passes_every_line_but_the_email_we_can_not_send(): void
    {
        $application = $this->checked();

        $this->assertSame([
            'address' => ['passed', 'inside'], 'licence' => ['passed', 'active'], 'licence_address' => ['passed', 'matches'], 'licence_name' => ['passed', 'matches'],
            'independence' => ['passed', 'fits'], 'duplicates' => ['passed', 'none'], 'email' => ['not_checked', 'email_off'],
        ], array_map(fn ($l) => [$l->result, $l->reason], ApplicationChecks::newest($application)));
    }

    public static function licences(): array
    {
        $today = '2026-12-28';

        return [
            'ends today' => [['LICENSEENDDATE' => self::dcMidnight($today)], ['passed', 'active']],
            'ended yesterday' => [['LICENSEENDDATE' => self::dcMidnight('2026-12-27')], ['failed', 'ended']],
            'expired' => [['LICENSESTATUS' => 'Expired - Lapsed'], ['failed', 'not_active']],
            'closed' => [['LICENSESTATUS' => 'Closed'], ['failed', 'not_active']],
            'no status' => [['LICENSESTATUS' => null], ['not_checked', 'no_status']],
            'no end date' => [['LICENSEENDDATE' => null], ['not_checked', 'no_end_date']],
        ];
    }

    #[DataProvider('licences')]
    public function test_the_license_is_active_and_not_ended(array $record, array $expected): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 23:30', 'America/New_York'));
        $this->dcSays($record);

        $this->assertSame($expected, $this->line($this->checked(), 'licence'));
    }

    public function test_an_active_record_counts_over_an_old_one_with_the_same_number(): void
    {
        $now = $this->dcLicences[self::NUMBER][0];
        $this->dcLicences[self::NUMBER] = [['LICENSESTATUS' => 'Closed', 'PREMISEADDRESS' => '1 Elsewhere ST NW'] + $now, $now];
        $application = $this->checked();

        $this->assertSame([['passed', 'active'], ['passed', 'matches']], [$this->line($application, 'licence'), $this->line($application, 'licence_address')]);
    }

    public function test_a_number_dc_does_not_have_fails_and_one_not_given_is_not_checked(): void
    {
        $unknown = $this->checked(['licence_number' => '400399999999']);
        $this->assertSame([['failed', 'not_found'], ['not_checked', 'see_licence'], ['not_checked', 'see_licence']],
            [$this->line($unknown, 'licence'), $this->line($unknown, 'licence_address'), $this->line($unknown, 'licence_name')]);

        $before = $this->licenceRequests();
        $none = $this->checked(['licence_number' => '', 'no_licence' => '1', 'business_name' => 'Another Shop', 'legal_name' => 'Another Shop LLC', 'contact_email' => 'b@example.com', 'phone' => '2025550199']);
        $this->assertSame(['not_checked', 'not_given'], $this->line($none, 'licence'));
        $this->assertSame($before, $this->licenceRequests(), 'Nothing to ask DC');
        $this->assertSame(['licence'], (new ReviewChecklist('', []))->unexplained($none) === ['licence', 'email'] ? ['licence'] : [], 'One explanation for the missing license, not three');
    }

    private function licenceRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_starts_with($r->url(), config('eligibility.licenses_url')))->count();
    }

    public static function names(): array
    {
        return [
            'the trading name' => [['ENTITYTRADENAME' => 'THE KETTLE & CRUMB', 'ENTITYNAME' => 'SOMETHING ELSE INC'], [], ['passed', 'matches']],
            'the legal name' => [['ENTITYNAME' => 'K C HOLDINGS LLC'], ['legal_name' => 'K.C. Holdings, L.L.C.'], ['failed', 'different']],
            'a longer name' => [['ENTITYNAME' => 'KETTLE AND CRUMB OF WASHINGTON LLC'], [], ['passed', 'matches']],
            'the owner of a sole trader' => [['ENTITYNAME' => 'EXAMPLE, ROBIN'], [], ['passed', 'matches']],
            'a manager is not the owner' => [['ENTITYNAME' => 'EXAMPLE, ROBIN'], ['applicant_role' => 'manager'], ['failed', 'different']],
            'one shared word' => [['ENTITYNAME' => 'KETTLE LLC'], [], ['failed', 'different']],
            'another shop' => [['ENTITYNAME' => 'PLUM & THYME LLC'], [], ['failed', 'different']],
            'no name at all' => [['ENTITYNAME' => null], [], ['not_checked', 'no_name']],
        ];
    }

    #[DataProvider('names')]
    public function test_the_name_on_the_license(array $record, array $answers, array $expected): void
    {
        $this->dcSays($record);

        $this->assertSame($expected, $this->line($this->checked($answers), 'licence_name'));
    }

    public function test_the_address_on_the_license(): void
    {
        $this->dcSays(['PREMISEADDRESS' => '1100 CONNECTICUT AVE NW, WASHINGTON, DC, 20036, USA']);
        $this->assertSame(['failed', 'different'], $this->line($application = $this->checked(), 'licence_address'));
        $this->dcSays(['PREMISEADDRESS' => 'PO BOX 12']);
        app(MerchantApplications::class)->recheck($application, $this->staff());
        $this->assertSame(['not_checked', 'no_address'], $this->line($application, 'licence_address'));
    }

    /** DC's names can be people's names: compared in memory only. */
    public function test_the_name_dc_has_is_never_saved_shown_logged_or_sent_on(): void
    {
        $this->dcSays(['ENTITYNAME' => 'ZEBEDEE QUILLFEATHER', 'ENTITYTRADENAME' => 'QUILLFEATHER PRIVATE']);
        $claude = $this->eligibilityReply();
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            $logged[] = $m->message.json_encode($m->context);
        });
        $application = $this->checked();
        $this->signIn(Role::PlatformAdmin);
        $page = $this->get(route('bid-admin.applications.show', $application))->assertOk()->getContent();

        $everything = $page.json_encode($claude->calls).implode('', $logged);
        foreach (DB::connection()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $everything .= json_encode(DB::table($table)->get());
        }
        $this->assertStringNotContainsStringIgnoringCase('quillfeather', $everything);

        // DC gets the number and nothing else about the shop or the applicant.
        $sent = Http::recorded(fn (Request $r) => str_starts_with($r->url(), config('eligibility.licenses_url')))->first()[0];
        $this->assertSame("CUSTOMERNUMBER='".self::NUMBER."'", $sent['where']);
        $this->assertDoesNotMatchRegularExpression('/kettle|robin|example/i', $sent->body().json_encode($sent->headers()));
        $this->assertStringNotContainsString('NAME', DcLicences::recordUrl(self::NUMBER));
    }

    public function test_none_of_the_new_answers_or_checks_reach_the_ai(): void
    {
        $claude = $this->eligibilityReply();
        $this->checked();
        $plain = $claude->calls[0];
        $claude = $this->eligibilityReply();
        $this->checked(['legal_name' => 'Zed LLC', 'licence_number' => '400399999999', 'applicant_name' => 'Pat Example', 'applicant_role' => 'manager', 'phone' => '2025550188', 'location_count' => '7',
            'is_franchise' => '1', 'outside_control' => '1', 'dc_area_based' => '0', 'independence_answer' => 'Something else.', 'contact_email' => 'z@example.com']);

        $this->assertSame($plain, $claude->calls[0], 'Byte for byte the same');
    }

    public function test_when_dc_is_down_the_line_says_so_and_runs_again_without_the_ai(): void
    {
        $claude = $this->eligibilityReply();
        $this->dcLicencesDown = true;
        $application = $this->checked();
        $this->assertSame([['not_checked', 'dc_down'], ['not_checked', 'see_licence']], [$this->line($application, 'licence'), $this->line($application, 'licence_name')]);

        $this->dcLicencesDown = false;
        $this->signIn(Role::BidAdmin);
        $this->post(route('bid-admin.applications.recheck', $application))->assertSessionHas('status');

        $this->assertSame(['passed', 'active'], $this->line($application, 'licence'));
        $this->assertCount(1, $claude->calls);
        $this->assertSame(2, MerchantApplicationCheck::where('name', 'licence')->where('merchant_application_id', $application->id)->count(), 'The first answer is kept');
    }

    public static function oddReplies(): array
    {
        return ['an error inside a 200' => [['error' => ['code' => 400]]], 'no list' => [['hello' => 1]], 'another number' => [['features' => [['attributes' => ['CUSTOMERNUMBER' => '1', 'LICENSESTATUS' => 'Active']]]]], 'no attributes' => [['features' => [[]]]]];
    }

    #[DataProvider('oddReplies')]
    public function test_an_odd_reply_is_never_a_pass_or_a_fail(array $reply): void
    {
        [$application] = $this->apply();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response($reply)]);

        $this->assertSame(['not_checked', 'dc_down'], app(DcLicences::class)->check($application, null)['licence']);
    }

    public static function independence(): array
    {
        return ['six locations' => [['location_count' => '6'], 'locations'], 'a franchise' => [['is_franchise' => '1'], 'franchise'],
            'outside control' => [['outside_control' => '1'], 'outside_control'], 'based elsewhere' => [['dc_area_based' => '0'], 'not_dc_area']];
    }

    #[DataProvider('independence')]
    public function test_answers_that_break_the_rule_can_not_be_approved_whatever_is_written(array $answers, string $reason): void
    {
        $application = $this->checked($answers);
        $this->assertSame(['failed', $reason], $this->line($application, 'independence'));
        $this->signIn(Role::BidAdmin);

        $this->get(route('bid-admin.applications.show', $application))->assertSee('data-cannot-approve', false)->assertSee(ReviewChecklist::NOT_INDEPENDENT);
        $fields = $this->checklistFields($application);
        $fields['explanations']['independence'] = 'I accept it anyway.';
        $this->post_('approve', $application, $fields)->assertSessionHas('error', ReviewChecklist::NOT_INDEPENDENT);

        $this->assertSame(MerchantApplication::ELIGIBILITY_CHECKED, $application->fresh()->status);
    }

    public function test_five_locations_fit(): void
    {
        $this->assertSame(['passed', 'fits'], $this->line($this->checked(['location_count' => '5']), 'independence'));
    }

    public function test_an_application_nobody_signed_can_not_be_approved_but_can_be_declined(): void
    {
        $old = array_intersect_key($this->applicationData(), array_flip(['business_name', 'address', 'category', 'contact_email', 'independence_answer']));
        [$application] = app(MerchantApplications::class)->submit($old, CurrentOrganization::demoDistrict());
        $application = app(MerchantApplications::class)->runCheck($application, $this->staff());
        $this->signIn(Role::BidAdmin);

        $this->get(route('bid-admin.applications.show', $application))->assertSee(ReviewChecklist::NOT_SIGNED);
        $this->post_('approve', $application)->assertSessionHas('error', ReviewChecklist::NOT_SIGNED);
        $this->post_('decline', $application, ['confirmed' => Confirmations::DECLINE_APPLICATION])->assertSessionHas('status');
        $this->assertSame(MerchantApplication::DECLINED, $application->fresh()->status);
    }

    public function test_duplicates_of_other_applications_and_shops_are_found(): void
    {
        $first = $this->checked();
        $other = ['business_name' => 'Plum Thyme', 'legal_name' => 'Plum Thyme LLC', 'licence_number' => '400399990009', 'contact_email' => 'plum@example.com', 'phone' => '2025550177', 'address' => '1100 Connecticut Ave NW'];

        $this->assertSame(['passed', 'none'], $this->line($this->checked($other), 'duplicates'));
        $this->assertSame(['failed', 'licence,email,phone,name_address'], $this->line($again = $this->checked(), 'duplicates'));
        $this->assertSame(['failed', 'phone'], $this->line($this->checked([...$other, 'licence_number' => '', 'no_licence' => '1', 'contact_email' => 'q@example.com', 'business_name' => 'Quince', 'phone' => '202-555-0134']), 'duplicates'));

        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.applications.show', $again))->assertSee('data-duplicates', false)->assertSee("application #{$first->id}");
        $this->signIn(Role::Judge);
        $this->get(route('bid-admin.applications.show', $again))->assertDontSee('data-duplicates', false);
    }

    public function test_a_shop_from_before_or_a_login_with_the_same_email_is_found_too(): void
    {
        $shop = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        DB::table('merchants')->where('id', $shop->id)->update(['licence_number' => self::NUMBER]);
        $this->assertSame(['failed', 'licence'], $this->line($this->checked(), 'duplicates'));

        $hr = User::factory()->role(Role::EmployerAdmin)->create(['email' => 'hr.person@example.com']);
        $application = $this->checked(['contact_email' => $hr->email, 'licence_number' => '', 'no_licence' => '1', 'phone' => '2025550166', 'business_name' => 'Quince', 'address' => '1100 Connecticut Ave NW']);
        $this->assertSame(['failed', 'email'], $this->line($application, 'duplicates'));
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.applications.show', $application))->assertSee("a Local Goods login that isn't a shop's", false);
    }

    public function test_applying_again_does_not_match_the_declined_application_it_follows(): void
    {
        $first = $this->checked();
        $first = app(MerchantApplications::class)->decline($first, $this->staff(), 'The license has ended.', $this->reviewed($first));
        [$second] = app(MerchantApplications::class)->submit($this->applicationData(), $first->district, previous: $first);

        $this->assertSame(['passed', 'none'], $this->line(app(MerchantApplications::class)->runCheck($second, $this->staff()), 'duplicates'));
        $this->assertSame(['failed', 'licence,email,phone,name_address'], $this->line($this->checked(), 'duplicates'), 'One that does not say so is flagged');
    }

    public function test_the_email_line_passes_once_the_shop_confirms_it(): void
    {
        $this->emailOn();
        $application = $this->checked(['contact_email' => 'owner@inbox.test']);
        $this->assertSame(['not_checked', 'not_confirmed'], $this->line($application, 'email'));
        $reviewed = $this->reviewed($application);

        $this->post(ApplicationEmailConfirmation::link($application))->assertOk();
        $this->post(ApplicationEmailConfirmation::link($application))->assertOk();

        $this->assertSame(['passed', 'confirmed'], $this->line($application, 'email'));
        $this->assertSame(2, MerchantApplicationCheck::where('name', 'email')->where('merchant_application_id', $application->id)->count());
        // It happened while the reviewer was reading: the decision still stands.
        $this->assertSame(MerchantApplication::BID_APPROVED, app(MerchantApplications::class)->approve($application, $this->staff(), 'Independent.', $reviewed)->status);
    }

    public function test_approving_needs_every_tick_a_reason_and_a_word_on_each_open_line(): void
    {
        $this->dcSays(['LICENSESTATUS' => 'Closed']);
        $application = $this->checked();
        $this->signIn(Role::BidAdmin);
        $show = route('bid-admin.applications.show', $application);
        $page = $this->get($show)->assertOk()->assertSee('data-review-checklist', false)->assertSee('id="explain-licence"', false)->assertDontSee('id="explain-address"', false)->getContent();
        $this->assertSame([], AccessibilityAudit::problems($page));

        $this->post_('approve', $application, ['ticks' => ['licence' => '1', 'open' => '1']])->assertSessionHasErrors(['ticks.independence', 'ticks.duplicates'], null, 'decide');
        $this->post_('approve', $application, ['reason' => ''])->assertSessionHasErrors('reason', null, 'decide');
        $back = $this->from($show)->followingRedirects()->post(route('bid-admin.applications.approve', $application),
            ['reason' => 'Independent, inside the district.', ...$this->checklistFields($application, ['explanations' => ['licence' => 'no', 'email' => 'Email is off here.']])])->getContent();
        $this->assertSame([], AccessibilityAudit::problems($back));
        $this->assertStringContainsString('href="#explain-licence"', $back);
        $this->assertStringContainsString('Email is off here.', $back, 'What was typed is kept');
        $this->assertSame(MerchantApplication::ELIGIBILITY_CHECKED, $application->fresh()->status);

        $this->post_('approve', $application, ['explanations' => ['licence' => 'I saw the renewal letter.', 'email' => 'Email is off here.', 'address' => 'Not needed.']])->assertSessionHas('status');

        $saved = MerchantApplicationEvent::where('to_status', MerchantApplication::BID_APPROVED)->where('merchant_application_id', $application->id)->sole()->checklist;
        $this->assertSame(['licence', 'independence', 'duplicates', 'open'], $saved['ticks']);
        $this->assertEquals(['licence' => 'I saw the renewal letter.', 'email' => 'Email is off here.'], $saved['explanations'], 'Only for the open lines');
        $this->assertSame(['failed', 'not_active'], [$saved['results']['licence']['result'], $saved['results']['licence']['reason']]);
        $this->assertSame($application->statement()->id, $saved['statement_id']);
        $this->get($show)->assertSee('I saw the renewal letter.');
        $this->signIn(Role::Judge);
        $this->get($show)->assertOk()->assertDontSee('I saw the renewal letter.');
    }

    public function test_declining_needs_the_ticks_and_a_reason_but_no_explanations(): void
    {
        $application = $this->checked();
        $this->signIn(Role::BidAdmin);
        $sure = ['confirmed' => Confirmations::DECLINE_APPLICATION];

        $this->post_('decline', $application, ['ticks' => []] + $sure)->assertSessionHasErrors('ticks.open', null, 'decide');
        // Without JavaScript: the page that asks sends the ticks along.
        $this->post_('decline', $application)->assertOk()->assertSee('name="ticks[open]" value="1"', false)->assertSee('name="seen"', false);
        $this->post_('decline', $application, ['explanations' => []] + $sure)->assertSessionHas('status');

        $this->assertSame(['licence', 'independence', 'duplicates', 'open'], MerchantApplicationEvent::where('to_status', 'declined')->where('merchant_application_id', $application->id)->sole()->checklist['ticks']);
    }

    public function test_a_decision_on_results_that_changed_meanwhile_is_refused(): void
    {
        $application = $this->checked();
        $reviewed = $this->reviewed($application);
        $this->dcSays(['LICENSESTATUS' => 'Closed']);
        app(MerchantApplications::class)->recheck($application, $this->staff());

        $this->assertRefused(fn () => app(MerchantApplications::class)->approve($application, $this->staff(), 'Looks fine to me.', $reviewed), MerchantApplications::MOVED_ON);
        $this->assertRefused(fn () => app(MerchantApplications::class)->decline($application, $this->staff(), 'Looks bad to me.', $reviewed), MerchantApplications::MOVED_ON);
        // And the service asks for the explanation itself, whoever calls it.
        $bare = new ReviewChecklist(ReviewChecklist::key($application), array_keys(ReviewChecklist::TICKS));
        $this->assertRefused(fn () => app(MerchantApplications::class)->approve($application, $this->staff(), 'Looks fine to me.', $bare), ReviewChecklist::EXPLAIN);
        $this->assertRefused(fn () => app(MerchantApplications::class)->approve($application, $this->staff(), 'Looks fine to me.', new ReviewChecklist(ReviewChecklist::key($application), ['open'])), ReviewChecklist::TICK_ALL);
    }

    public function test_the_fictional_samples_can_still_be_decided(): void
    {
        $sample = MerchantApplication::where('is_sample', true)->where('status', MerchantApplication::ELIGIBILITY_CHECKED)->firstOrFail();
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.applications.show', $sample))->assertOk()->assertSee('this is a fictional sample')->assertDontSee('data-open-lines', false);

        $this->post_('approve', $sample)->assertSessionHas('status');

        $this->assertSame(MerchantApplication::BID_APPROVED, $sample->fresh()->status);
    }

    public function test_a_result_is_never_edited_or_deleted(): void
    {
        $this->checked();
        $row = MerchantApplicationCheck::firstOrFail();
        foreach ([fn () => $row->update(['result' => 'failed']), fn () => $row->delete()] as $change) {
            try {
                $change();
                $this->fail('It must refuse.');
            } catch (LogicException) {
                $this->assertTrue($row->fresh()->exists);
            }
        }
    }

    public function test_only_staff_who_decide_run_the_checks(): void
    {
        $application = $this->checked();
        $this->signIn(Role::Judge);
        $this->post(route('bid-admin.applications.recheck', $application))->assertForbidden();
        $this->signIn(Role::EmployerAdmin);
        $this->post(route('bid-admin.applications.recheck', $application))->assertForbidden();
    }
}
