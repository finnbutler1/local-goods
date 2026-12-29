<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\MerchantApplications;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The stricter merchant application (ADR 0058) gives neither AI anything new.
 * What each AI receives is compared, byte for byte, with a recording made
 * before any of it was built (December 11 and 16, 2026). Every new answer, the
 * signed statement and DC's license data carry a marker word, so a leak also
 * fails by name.
 */
class NothingNewReachesTheAiTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, RefreshDatabase;

    /** The recordings themselves. A changed recording would prove nothing, so its fingerprint is here. */
    private const RECORDED = [
        'fraud/demo-merchant-ai-input.json' => 'cfaaf20e5bbddc3b5ba94013b71f06be12bc64064421e9c332240f2bf7087822',
        'eligibility/demo-application-ai-input.json' => 'd0e3c3a2e19e470a02dafcebbc3c83aadea6b73467cbfd43de416a8b29e5ad21',
    ];

    private const MARKER = 'quillfeather';

    /** Every answer the new form added. Name, address and category are the ones the AI always had. */
    private const NEW_ANSWERS = [
        'legal_name' => 'Quillfeather Legal LLC', 'licence_number' => '400399997777', 'applicant_name' => 'Quillfeather Signer', 'applicant_role' => 'manager',
        'phone' => '2025557777', 'contact_email' => 'quillfeather@example.com', 'location_count' => '3', 'is_franchise' => '0', 'outside_control' => '0', 'dc_area_based' => '1',
        'independence_answer' => 'Quillfeather note.', 'statement' => '1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->parse('2026-10-20 12:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->dcLicences = ['400399997777' => [['LICENSESTATUS' => 'Active', 'LICENSEENDDATE' => 4102462800000, 'PREMISEADDRESS' => '1700 K ST NW, WASHINGTON, DC, 20006, USA',
            'ENTITYTRADENAME' => 'QUILLFEATHER TRADING', 'ENTITYNAME' => 'QUILLFEATHER OWNER']]];
    }

    /** @return array{system: string, user: string} */
    private function recorded(string $file): array
    {
        $json = (string) file_get_contents(base_path('tests/Fixtures/'.$file));
        $this->assertSame(self::RECORDED[$file], hash('sha256', $json), 'The recording is the one made before the new application');

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param  array{system: string, user: string}  $call */
    private function assertUnchanged(string $file, array $call): void
    {
        $before = $this->recorded($file);
        $this->assertSame($before['system'], $call['system'], 'The prompt, byte for byte');
        $this->assertSame($before['user'], $call['user'], 'What the AI is told, byte for byte');

        $sent = strtolower($call['system'].$call['user']);
        foreach ([self::MARKER, '400399997777', '2025557777', ...self::newColumns()] as $word) {
            $this->assertStringNotContainsString($word, $sent, $word);
        }
    }

    /** What the new columns are called, but for outside_control: the prompt has always used that word for a part of the rule. @return list<string> */
    private static function newColumns(): array
    {
        return ['legal_name', 'licence', 'applicant', 'phone', 'location_count', 'is_franchise', 'dc_area_based', 'email_confirmed', 'correction_', 'checklist',
            'confirmation_needed', 'confirmed_at', 'suspended', 'payouts_paused', 'left_at', 'wording_version', 'signed_at', 'checked_at', 'change_request', 'status_change'];
    }

    private function eligibilityCallFor(MerchantApplication $application, FakeClaudeClient $claude): array
    {
        app(MerchantApplications::class)->runCheck($application, $this->staff());
        $this->assertCount(1, $claude->calls);

        return $claude->calls[0];
    }

    public function test_merchant_eligibility_matching_gets_nothing_new(): void
    {
        $claude = $this->eligibilityReply();
        [$application] = $this->apply(self::NEW_ANSWERS);
        $call = $this->eligibilityCallFor($application, $claude);

        // The new parts were really there: signed for, and DC's record was really read.
        $this->assertSame('Quillfeather Signer', $application->statement()->name);
        $this->assertStringContainsStringIgnoringCase(self::MARKER, json_encode($application->statement()->answers));
        $this->assertTrue(Http::recorded(fn ($r) => str_starts_with($r->url(), config('eligibility.licenses_url')))->isNotEmpty(), 'DC was asked');
        $this->assertSame('passed', DB::table('merchant_application_checks')->where('merchant_application_id', $application->id)->where('name', 'licence')->value('result'));

        $this->assertUnchanged('eligibility/demo-application-ai-input.json', $call);
    }

    public function test_a_corrected_application_sends_the_same_too(): void
    {
        [$application] = $this->apply();
        app(MerchantApplications::class)->askForCorrection($application, $this->staff(), 'Quillfeather correction note.');
        app(MerchantApplications::class)->correct($application->fresh(), $this->applicationData(self::NEW_ANSWERS));
        $claude = $this->eligibilityReply();

        $this->assertUnchanged('eligibility/demo-application-ai-input.json', $this->eligibilityCallFor($application->fresh(), $claude));
    }

    public function test_redemption_fraud_detection_gets_nothing_new(): void
    {
        $this->eligibilityReply();
        $application = $this->approved(self::NEW_ANSWERS);
        $shop = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        // The shop the recording was made at, with everything new filled in.
        DB::table('merchants')->where('id', $shop->id)->update(['legal_name' => 'Quillfeather Legal LLC', 'licence_number' => '400399997777', 'confirmation_needed_at' => now(), 'confirmed_at' => now(), 'payouts_paused_at' => now()]);
        DB::table('merchant_applications')->where('id', $application->id)->update(['merchant_id' => $shop->id]);
        DB::table('merchant_status_changes')->insert(['merchant_id' => $shop->id, 'action' => 'confirmed', 'reason' => 'Quillfeather reason.']);
        DB::table('merchant_change_requests')->insert(['merchant_id' => $shop->id, 'kind' => 'name', 'old_details' => '{"name":"Quillfeather"}', 'new_details' => '{"name":"Quillfeather"}']);

        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $sale = app(RedemptionService::class)->redeem(Employee::orderBy('id')->firstOrFail(), $shop->fresh(), 1265);

        $this->assertCount(1, $claude->calls);
        $this->assertUnchanged('fraud/demo-merchant-ai-input.json', $claude->calls[0]);
        $this->assertStringNotContainsStringIgnoringCase(self::MARKER, json_encode($sale->signals));
    }

    /** Only these files can reach Claude at all, and none of them reads a new column. */
    public function test_nothing_that_talks_to_claude_reads_the_new_data(): void
    {
        $files = [];
        foreach (['Services/Ai', 'Services/Eligibility', 'Services/Fraud'] as $folder) {
            $files = [...$files, ...glob(app_path($folder.'/*.php')) ?: []];
        }
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            foreach (['legal_name', 'licence_number', 'applicant_', 'location_count', 'is_franchise', 'dc_area_based', 'MerchantApplicationStatement', 'SignedStatement', 'DcLicences', 'MerchantApplicationCheck'] as $word) {
                $this->assertStringNotContainsString($word, (string) file_get_contents($file), basename($file));
            }
        }
    }
}
