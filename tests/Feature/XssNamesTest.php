<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ContactMessage;
use App\Models\District;
use App\Models\EmployerApplication;
use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * A name or note that holds code is shown as text, never run (ADR 0050,
 * item 4).
 *
 * Every name, address, note and message people can type is replaced with
 * code, then every page is opened signed out and as every role (plus the
 * application pages that take an id). The code must only ever appear
 * escaped. The raw-output check lists every {!! !!} in the views; each is
 * built from our own strings or escaped first (reasons in the list).
 */
class XssNamesTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SweepsPages;

    private const SCRIPT = '<script>lgXssOne()</script>';

    private const ATTRIBUTE = '"><img src=x onerror=lgXssTwo()>';

    private const PAYLOAD = self::ATTRIBUTE.' '.self::SCRIPT;

    /** Text people type, by table. Only columns that exist are written. */
    private const TYPED_COLUMNS = [
        'users' => ['name'],
        'employees' => ['display_name'],
        'merchants' => ['name', 'address'],
        'merchant_products' => ['name', 'description'],
        'employers' => ['name'],
        'merchant_applications' => ['business_name', 'address', 'independence_answer', 'legal_name', 'applicant_name', 'correction_note'],
        'employer_applications' => ['organization_name', 'contact_name', 'contact_title', 'office_address'],
        'contact_messages' => ['name', 'organisation', 'message'],
        'feedback' => ['comment'],
        'corrections' => ['note', 'decision_reason'],
        'redemption_decisions' => ['reason'],
        'organization_memberships' => ['revoke_reason'],
    ];

    /** Every {!! !!} in resources/views, and why it can't carry someone's text. */
    private const RAW_OUTPUT = [
        'faq.blade.php' => 'answers written in the view itself, no variables',
        'components/field.blade.php' => 'the slot, already escaped by Blade, with aria attributes added (FieldControl)',
        'components/breakable.blade.php' => 'e($value) first, then <wbr> after punctuation',
        'dashboards/employer.blade.php' => '$invalid() returns one of two fixed attribute strings',
        'account/partials/two-step-setup.blade.php' => 'the QR code SVG Fortify draws (paths only)',
        'employee/partials/pay-tabs.blade.php' => 'tab icons written in the view itself',
        // Plain-text email parts (text/plain): a mail program never runs them as HTML.
        'mail/confirm-application-email-text.blade.php' => 'text/plain email',
        'mail/merchant-application-correction-text.blade.php' => 'text/plain email',
        'mail/employer-terms-changed-text.blade.php' => 'text/plain email',
        'mail/employer-application-declined-text.blade.php' => 'text/plain email',
        'mail/verify-email-text.blade.php' => 'text/plain email',
        'mail/merchant-application-decision-text.blade.php' => 'text/plain email',
        'mail/password-reset-text.blade.php' => 'text/plain email',
        'mail/left-employer-text.blade.php' => 'text/plain email', 'mail/confirm-sign-in-email-text.blade.php' => 'text/plain email', 'mail/sign-in-notice-text.blade.php' => 'text/plain email',
        'mail/payment-decided-text.blade.php' => 'text/plain email',
        'mail/review-reminder-text.blade.php' => 'text/plain email',
        'mail/invite-text.blade.php' => 'text/plain email',
        'mail/test-text.blade.php' => 'text/plain email',
        'mail/alert-text.blade.php' => 'text/plain email',
        'mail/contact-reply-text.blade.php' => 'text/plain email',
        'mail/layout-text.blade.php' => 'text/plain email',
    ];

    public function test_no_page_runs_code_typed_into_a_name_or_note(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->extraRows();
        $written = $this->writePayloadEverywhere();
        $this->assertGreaterThan(20, $written);

        $found = [];
        $escapedSeen = 0;
        $check = function (string $html, string $where) use (&$found, &$escapedSeen) {
            if (str_contains($html, '<script>lgXssOne') || preg_match('~<img[^>]*onerror=["\']?lgXssTwo~i', $html)) {
                $found[] = $where;
            }
            $escapedSeen += substr_count($html, 'lgXssOne');
        };

        $checked = $this->sweepPages($check);
        foreach ([Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $user = $this->signIn($role);
            foreach ($this->pagesWithIds() as $uri) {
                $response = $this->actingAs($user)->get($uri);
                $this->assertTrue($response->isOk(), "{$uri} answered {$response->getStatusCode()}");
                $check($response->getContent(), "{$uri} as {$role->value}");
                $checked++;
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertGreaterThan(50, $escapedSeen, 'The typed text was on the pages (escaped), so the sweep really looked.');
        $this->assertSame([], array_values(array_unique($found)));
    }

    public function test_every_raw_output_in_the_views_is_listed(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            if (str_contains($file->getContents(), '{!!')) {
                $found[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($found);
        $listed = array_keys(self::RAW_OUTPUT);
        sort($listed);

        $this->assertSame($listed, $found, 'A new {!! !!} needs a reason here that someone\'s text can never reach it.');
    }

    public function test_the_faq_answers_hold_no_variables(): void
    {
        $faq = file_get_contents(resource_path('views/faq.blade.php'));
        preg_match_all('~\{!!\s*(.*?)\s*!!\}~', $faq, $m);

        $this->assertSame(['$p'], array_values(array_unique($m[1])));
        // $p only ever comes from the $groups array written in the same file.
        $this->assertStringContainsString('@foreach ($paragraphs as $p)', $faq);
        $this->assertStringNotContainsString('request(', $faq);
        $this->assertStringNotContainsString('old(', $faq);
    }

    public function test_the_scripts_write_text_never_html(): void
    {
        foreach (Finder::create()->files()->in(resource_path('js'))->name('*.js') as $file) {
            $code = $file->getContents();
            $this->assertDoesNotMatchRegularExpression('~insertAdjacentHTML|outerHTML\s*=|document\.write|createContextualFragment|setHTMLUnsafe~', $code, $file->getFilename());
            // The counter page swaps in a part the server rendered, escaped by Blade (ADR 0059): one function, one script.
            $this->assertSame($file->getFilename() === 'counter.js' ? 1 : 0, substr_count($code, 'parseFromString'), $file->getFilename());
            preg_match_all('~\.innerHTML\s*=\s*([^;]+);~', $code, $m);
            foreach ($m[1] as $value) {
                // app.js puts a busy button's own markup back, saved from that same button.
                $this->assertSame('button.dataset.idleLabel', trim($value), "{$file->getFilename()} sets innerHTML from {$value}");
            }
        }
    }

    /** A merchant and an employer application and a contact message, so their pages and inbox rows exist. */
    private function extraRows(): void
    {
        app(MerchantApplications::class)->submit(['business_name' => 'Shop', 'address' => '1700 K St NW', 'category' => 'cafe',
            'contact_email' => 'shop@inbox.test', 'independence_answer' => 'One shop.'], District::default());
        EmployerApplication::create([
            'organization_name' => 'Employer', 'district_id' => District::default()->id, 'office_address' => '1700 K St NW',
            'latitude' => 38.90217607, 'longitude' => -77.0398332, 'contact_name' => 'Sam Example', 'contact_title' => 'HR Lead',
            'contact_email' => 'hr@inbox.test', 'headcount' => 20, 'status' => EmployerApplication::APPLIED,
            'status_token_hash' => hash('sha256', 'xss-sweep-token'), 'terms_version' => '2026-12-12',
        ]);
        ContactMessage::create(['name' => 'Sam', 'email' => 'sam@inbox.test', 'sender_type' => 'employer', 'message' => 'Hello.']);
    }

    private function writePayloadEverywhere(): int
    {
        $written = 0;
        foreach (self::TYPED_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    $written += DB::table($table)->whereNotNull($column)->update([$column => self::PAYLOAD]);
                }
            }
        }

        return $written;
    }

    /** @return list<string> */
    private function pagesWithIds(): array
    {
        return [
            '/bid-admin/applications/'.MerchantApplication::orderBy('id')->value('id'),
            '/bid-admin/employer-applications/'.EmployerApplication::orderBy('id')->value('id'),
        ];
    }
}
