<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\Districts\SignedStatement;
use App\Services\Forms\FormKey;
use App\Services\Sandbox\Sandbox;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The public Privacy Policy (/privacy) and Terms (/terms): open signed out,
 * a "Last updated" date each, linked from every footer, named services and
 * every cookie / storage key listed (checked against the list below, so a new
 * key fails this test until the policy is updated), and the consent line on
 * the four forms. The accessibility sweep covers both pages automatically
 * (AccessibilityTest, ResponsiveTablesTest).
 */
class PrivacyAndTermsPagesTest extends TestCase
{
    use DuringJudging, RefreshDatabase, UsesSandboxes;

    /** Every cookie and browser-storage key the app sets. Add new ones here AND to the policy. */
    private const KEYS = [
        'XSRF-TOKEN',
        'request_key',
        'lg_sandbox',
        'lg_sandbox_session',
        'lg-theme',
        'lg-order-sound',
        'lg-sale-alert-cursor',
        'lg-sale-alert-own',
    ];

    private const SERVICES = ['Stripe', 'Anthropic', 'Amazon Web Services', 'Amazon SES', 'DC GIS', 'Cloudflare'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function text(string $uri): string
    {
        $html = $this->get($uri)->assertOk()->getContent();

        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<wbr>', '', $html)), ENT_QUOTES));
    }

    public function test_both_pages_open_signed_out_each_with_its_own_last_updated_date(): void
    {
        config(['localgoods.pages_updated.privacy' => '2027-03-04', 'localgoods.pages_updated.terms' => '2027-02-03']);

        $this->get('/privacy')->assertOk()->assertSee('data-last-updated', false)->assertSee('March 4, 2027')->assertDontSee('February 3, 2027');
        $this->get('/terms')->assertOk()->assertSee('data-last-updated', false)->assertSee('February 3, 2027')->assertDontSee('March 4, 2027');
    }

    /** Shipped 2027-01-02: shops looked at and searches are not recorded, on Privacy and the FAQ (ADR 0066). Shipped 2026-12-31: what is kept for payroll, on Privacy and the FAQ (ADR 0065); the Terms didn't change. Shipped 2026-12-30: easier months for employers (ADR 0061) on Privacy, Terms and the FAQ. Security last changed on 2026-12-28. Who Does What and Business Model say credits have no expiry date today, so they have the same date. The eval and Coming Next pages name residential buildings since that day too (ADR 0062). */
    public function test_the_shipped_date_is_the_last_deploy_that_changed_them(): void
    {
        foreach (['privacy' => '2027-01-02', 'terms' => '2026-12-30', 'faq' => '2027-01-02', 'security' => '2026-12-28', 'who-does-what' => '2026-12-30', 'business-model' => '2026-12-30', 'eval' => '2026-12-30', 'coming-next' => '2026-12-30'] as $page => $date) {
            $this->assertSame($date, config("localgoods.pages_updated.{$page}"), $page);
        }
        $this->get('/terms')->assertOk()->assertSee('December 30, 2026');
        $this->get('/privacy')->assertOk()->assertSee('January 1, 2027')->assertSee("in a way designed to keep one person's spending private", false)->assertDontSee('without being able to work out');
        $this->get('/terms')->assertSee('What you can see about spending:');
        $this->get('/faq')->assertSee('Can my employer see what I buy?')->assertSee('Can I see how the credits are used?');
        $this->get('/security')->assertOk()->assertSee('December 28, 2026');
        $this->get('/faq')->assertOk()->assertSee('January 1, 2027');
        $this->get('/who-does-what')->assertOk()->assertSee('December 30, 2026')->assertSee('Credits have no expiry date today.');
        $this->signIn(Role::PlatformAdmin);
        $this->get('/business-model')->assertOk()->assertSee('December 30, 2026')->assertSee('Credits have no expiry date today.');
    }

    /** Statements that stopped being true, corrected 2026-12-26. The old wording must not come back. */
    public function test_the_public_pages_say_how_the_app_works_now(): void
    {
        $now = [
            '/' => ['Buy credits by card and give each employee a monthly allowance.', 'are available on request. Already have a login?'],
            '/faq' => ['You see the exact amount before you pay.',
                'A person at the BID or Local Goods decides every shop and every held payment. Small payments go through without one if the AI finds nothing wrong. Larger ones always wait for a person.'],
            '/security' => ['the Where the Money Is page shows the result to signed-in BID and Local Goods admins', 'without keys the live site takes no payments',
                'the search runs on every push to the main branch and every pull request', 'Small ones go through if it finds nothing wrong.'],
            '/privacy' => ['a held payment is approved only by a person at the BID or Local Goods'],
            '/terms' => ['A person at the BID or Local Goods approves or denies every payment that waits'],
            '/who-does-what' => ['real examples visitors can see on the live site'],
        ];
        $old = ['The AI never moves money', 'The AI helps. People decide.', 'on one invoice', 'contest judges get', 'a public page shows the result',
            'simulates payments instead', 'judges can view the demo shop', 'BID admin (judges can view)', 'examples judges can see'];

        foreach ($now as $uri => $phrases) {
            $text = $this->text($uri);
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text, $uri);
            }
            foreach ($old as $phrase) {
                $this->assertStringNotContainsString($phrase, $text, $uri);
            }
        }
    }

    /** Release C (ADR 0061): what HR asked in writing, and what nobody may promise yet. */
    public function test_leaving_groups_uploads_taxes_and_what_is_not_decided_are_written_down(): void
    {
        $expiry = "Credits have no expiry date today. The rule for real money isn't decided.";
        foreach ([
            '/faq' => [$expiry, 'What happens to my credits if I leave my job?', 'What happens when someone leaves?', 'Can I get my money back?', 'How are credits taxed?', "What isn't decided yet?",
                'someone who left before they ever signed in. Today they stay where they are.', "Each needs a lawyer's review before real money, and we promise nothing", 'if an employer or Local Goods closes', 'Nothing renews by itself', 'Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it.'],
            '/terms' => [$expiry, 'Not decided yet', "need a lawyer's review before Local Goods handles real money", 'someone who left before they ever signed in', 'Credits you already gave stay theirs.', 'generally taxable wages', 'not tax invoices', 'Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it.'],
            '/privacy' => ['Lists an employer uploads:', "Only your employer's HR admins see its groups in the app. Local Goods can see them if your employer asks for help or if the law requires it.", 'never keep the file', 'for up to 30 minutes', 'An email address of your own:', "A work email from an employer's uploaded list", 'at most 30 days', "an employer's groups or who left a job"],
        ] as $uri => $phrases) {
            $text = $this->text($uri);
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text, $uri);
            }
            $this->assertDoesNotMatchRegularExpression('/credits[^.]{0,60}(never expire|not expire|don\'t expire|will expire)|guarantee/i', $text, $uri.' promises nothing about expiry');
        }
        $this->assertStringContainsString("Needs a lawyer's view first", file_get_contents(base_path('docs/before-real-money.md')));
    }

    /** Tax tools (ADR 0065): what is kept for payroll, how long and why, and that we never handle the tax. The Terms don't change (Finn). */
    public function test_the_payroll_records_are_written_down(): void
    {
        foreach ([
            '/privacy' => ["Payroll records of an employer's gifts:", "the number that person has in the employer's own payroll system", "Only that employer's HR admins see these in the app.", 'We never ask for Social Security numbers, salaries, tax forms or bank details, and there is nowhere to type a note.',
                'until the end of the year after they left or their access was removed', "The employer still needs that year's totals after someone leaves.", 'its gifts to you and its payroll corrections stay too, without your name', 'payroll numbers, who covers the tax or payroll corrections, card or bank details'],
            '/faq' => ["doesn't pay it again in cash", 'The Payroll & Tax page has a file for your payroll', 'We never collect, hold, file or pay payroll tax', "Your employer's payroll decides how", 'This is not DC sales tax'],
        ] as $uri => $phrases) {
            $text = $this->text($uri);
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text, $uri);
            }
            $this->assertStringNotContainsString('adds only the extra', $text, $uri);
            $this->assertStringNotContainsStringIgnoringCase('payroll report', $text, $uri);
        }
        $this->assertSame(1, config('retention.payroll_number_years_after_leaving'), 'Privacy says the year after: change both');
    }

    /** Employer sign-up (ADR 0047 step 8): what the form keeps and why, the attestation, BID visibility, retention, and the employer terms. */
    public function test_employer_sign_up_is_covered_on_both_pages(): void
    {
        $privacy = $this->text('/privacy');
        foreach (['Employer applications:', 'office address, approximate headcount', 'full name, job title and work email', 'I can act for this organization',
            'No AI is asked anything about it', 'Employer terms acceptances:', 'What a BID sees about an employer:', 'never employee names',
            'Employer applications and their steps Declined: 12 months after the decision. Never decided: 12 months after it was sent. Approved but no HR admin ever set up a sign-in: 90 days after the invite expired.',
            'Employer terms acceptances (name, job title, time, version) Kept with the employer: 7 years if money moved'] as $phrase) {
            $this->assertStringContainsString($phrase, $privacy);
        }

        $terms = $this->get('/terms')->assertOk()->assertSee('id="employers"', false);
        $text = $this->text('/terms');
        foreach (['For employers', 'Payments run in Stripe test mode: no real money is charged or paid out', 'Who may accept:', 'full name and job title',
            "the district's BID can see your organization's participation figures", 'never employee names', 'New versions:', 'How to stop:'] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }
    }

    public function test_the_date_is_not_hardcoded_in_the_views(): void
    {
        foreach (['privacy', 'terms'] as $view) {
            $this->assertDoesNotMatchRegularExpression('/20\d\d-\d\d-\d\d|(January|February|March|April|May|June|July|August|September|October|November|December) \d/', file_get_contents(resource_path("views/legal/{$view}.blade.php")));
        }
    }

    public function test_the_privacy_page_names_every_service_and_the_contact_address(): void
    {
        $text = $this->text('/privacy');

        foreach (self::SERVICES as $service) {
            $this->assertStringContainsString($service, $text);
        }
        $this->assertStringContainsString('We do not sell data', $text);
        $this->assertStringContainsString('hello@uselocalgoods.com', $text);
        $this->assertStringContainsString('Claude Code', $text);
        $this->assertStringContainsString('12 months', $text);
        $this->assertStringContainsString('30 days', $text);
        $this->assertStringContainsString('24 hours', $text);
    }

    public function test_the_retention_table_states_a_rule_for_everything(): void
    {
        config(['reviewers.judging_ends_at' => '2026-11-30 23:59']);   // the real end date; DuringJudging moves it
        $text = $this->text('/privacy');

        $this->assertStringNotContainsString('TODO', $text);
        foreach ([
            'Sign-in sessions (an encrypted cookie in your browser) Until the sign-in expires: '.config('session.lifetime').' minutes without a visit. Staff: '.config('staff_session.idle_minutes').' minutes without activity, and at most '.config('staff_session.max_hours').' hours Nothing is kept on our server',
            'Your sign-in session: kept in an encrypted cookie in your browser, not on our server. It holds who you are signed in as and the page\'s working state, not your IP address or browser string.',
            'Feedback 12 months Deleted automatically every day.',
            'Address lookups (checker and Apply form) 30 days Deleted automatically every day.',
            'Contact messages and our replies to them 12 months Deleted automatically every day. A reply goes with its message.',
            'Email send log (kind of email, sign-in or scrambled address, time, whether it went) 90 days Deleted automatically every day.',
            'Optional emails you turned off (by a scrambled form of your address) Until you turn them back on',
            'Password reset links (a scrambled copy) 30 minutes; used once',
            '12 months after the last step',
            'Applications sent on or before December 31, 2026 are deleted once that date has passed',
            'Accounts As long as the account exists Deleted on request: email hello@uselocalgoods.com.',
            'Organization memberships As long as the account exists Deleted with the account. A removed membership, with the reason given, is kept 7 years if it touched money (you made or approved a purchase, allocation, payment, payout, correction or decision there, or your wallet or shop had money in it), otherwise 12 months, then deleted.',
            'Invitations An unused invite: 30 days after it expired or was revoked. A used one: as long as the membership it made exists Deleted automatically every day.',
            'Switched off after judging ended on November 30, 2026. Names and email addresses removed on or after January 31, 2027',
            'Anonymized',
            'Kept for 7 years for accounting and fraud prevention',
            'CloudFront access logging is off',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }
    }

    public function test_with_database_sessions_the_page_says_what_the_record_holds_and_when_it_goes(): void
    {
        config(['session.driver' => 'database', 'session.encrypt' => true, 'staff_session' => require config_path('staff_session.php')]);   // as live
        $text = $this->text('/privacy');

        $this->assertStringContainsString('a record on our server, deleted when you log out. It holds who you are signed in as, when you signed in, when you were last active and the page\'s working state (stored encrypted), not your IP address or browser string', $text);
        $this->assertStringContainsString('Sign-in session records on our server Until the sign-in expires: '.config('session.lifetime').' minutes without a visit. Staff: 30 minutes without activity, and at most 12 hours Deleted at once when you log out. Expired records: deleted automatically every day. Automatic database backups keep a copy for 7 days.', $text);
    }

    public function test_the_privacy_page_covers_the_audit_list(): void
    {
        $text = $this->text('/privacy');

        foreach (['Reviewer and judge accounts', 'Employee records', 'Organization memberships', 'who added you and when',
            'Invitations:', 'the email address they typed', 'opening the emailed link confirms the address is yours',
            'Email:', 'Essential emails, which you can\'t turn off', 'Optional emails, which you can turn off', 'no link we send contains your email address', 'latitude and longitude', "the AI's eligibility suggestion", 'Stripe account id',
            'audit logs', 'scheduler.log', 'demo-activity.log', 'laravel.log', "visitor's IP address", 'keyed to your IP address',
            'addresses typed into the address checker, the Apply form and, when it\'s open, the employer sign-up form', 'For the Apply form we keep the address as typed'] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }
    }

    /** ADR 0058: the new answers, the signature, DC's license records, a legal name that is a person's, suspensions and the periods. */
    public function test_both_pages_cover_the_stricter_merchant_application(): void
    {
        $privacy = $this->text('/privacy');
        foreach (['DC business license number', '"'.SignedStatement::current().'"', 'passed, failed or not checked', 'legal name may be your name', 'left out of our alerts and audit log',
            'The names DC sends back are never saved or shown.', 'suspended, reopened or closed the shop or paused its payouts', 'never why',
            "or what DC's license records say", 'As long as the shop is here, then 7 years after it leaves', 'even if the shop joined'] as $phrase) {
            $this->assertStringContainsString($phrase, $privacy);
        }
        $terms = $this->text('/terms');
        foreach (['For shops', '"'.SignedStatement::current().'"', 'New sales stop at once', 'Refunds and corrections still apply, as they do for any shop. What you are owed is still paid.', 'A new owner applies as a new shop', 'not an endorsement'] as $phrase) {
            $this->assertStringContainsString($phrase, $terms);
        }
    }

    /** ADR 0056: required two-step, the staff times, and what the audit log holds and for how long. */
    public function test_the_privacy_page_covers_staff_security(): void
    {
        config(['session.driver' => 'database', 'staff_session' => require config_path('staff_session.php')]);
        $text = $this->text('/privacy');
        foreach (['Staff accounts (HR admins, BID admins and Local Goods) must use it; for employees and shops it is optional.',
            'Staff are signed out after 30 minutes without activity, and 12 hours after signing in.', "A form not yet sent stays in your browser's page only",
            'Admin audit log:', 'It never holds a password, code, key, link, card or bank detail, name, email address, IP address or message someone typed.', 'Only Local Goods can open it',
            'Admin audit log: staff sign-ins, sign-outs and failed tries, and downloads 12 months Deleted automatically every day.',
            'Admin audit log: everything else in it (money, settings, access, passwords and two-step sign-in) Kept for 7 years'] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }
    }

    public function test_the_privacy_page_lists_every_cookie_and_storage_key(): void
    {
        $text = $this->text('/privacy');

        foreach ([...self::KEYS, config('session.cookie')] as $key) {
            $this->assertStringContainsString($key, $text, "Privacy Policy does not list {$key}");
        }
    }

    public function test_the_key_list_covers_every_key_the_code_uses(): void
    {
        $this->assertSame('request_key', FormKey::FIELD);
        $this->assertSame('lg_sandbox', Sandbox::COOKIE);
        $this->assertSame('lg_sandbox_session', Sandbox::SESSION_COOKIE);

        $found = [];
        $files = [...File::allFiles(resource_path('js')), ...File::allFiles(resource_path('views'))];
        foreach ($files as $file) {
            if (preg_match_all('/[\'"](lg-[a-z][a-z-]*[a-z])[\'"]/', file_get_contents($file->getPathname()), $m)) {
                array_push($found, ...$m[1]);
            }
        }

        $this->assertSame([], array_values(array_diff(array_unique($found), self::KEYS)), 'A new browser-storage key needs a row in the Privacy Policy and in KEYS.');
    }

    public function test_the_pages_do_not_name_the_bid_director(): void
    {
        foreach (['/privacy', '/terms'] as $uri) {
            $this->assertStringNotContainsStringIgnoringCase('Maggitti', $this->text($uri));
            $this->assertStringNotContainsStringIgnoringCase('Downtown Visions', $this->text($uri));
        }
    }

    public function test_the_terms_cover_fees_ai_review_and_no_automatic_charges(): void
    {
        $text = $this->text('/terms');

        foreach (['no warranty', 'Employer platform fee', 'BID program fee', 'Nothing renews or charges automatically', 'How to stop', 'Refunds', 'held payment to be reviewed', 'test mode'] as $phrase) {
            $this->assertStringContainsStringIgnoringCase($phrase, $text);
        }
        $this->assertStringContainsString("Fees (the employer platform fee and the BID program fee) can't be refunded through the app: email hello@uselocalgoods.com and we'll review any request.", $text);
        $this->assertStringNotContainsString('not refunded', $text);
        $this->assertStringContainsString("Only invite people you're allowed to add to your organization.", $text);
    }

    public function test_the_footer_links_are_on_public_and_signed_in_pages(): void
    {
        foreach (['/', '/login', '/contact', '/security', '/privacy', '/terms'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('privacy').'"', $html, $uri);
            $this->assertStringContainsString('href="'.route('terms').'"', $html, $uri);
            $this->assertStringContainsString('Built with AI tools (Claude Code)', $html, $uri);
        }

        foreach ([Role::Employee, Role::Merchant, Role::EmployerAdmin, Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $html = $this->actingAs($this->signIn($role))->get(match ($role) {
                Role::Employee => '/wallet', Role::Merchant => '/merchant', Role::EmployerAdmin => '/employer',
                Role::BidAdmin => '/bid-admin', default => '/admin',
            })->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('privacy').'"', $html, $role->value);
            $this->assertStringContainsString('href="'.route('terms').'"', $html, $role->value);
            $this->assertStringContainsString('Built with AI tools (Claude Code)', $html, $role->value);
        }
    }

    public function test_the_four_forms_carry_the_agreement_line(): void
    {
        foreach (['/contact', '/apply', '/login'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('data-agree-terms', false)
                ->assertSee('By continuing you agree to the', false);
        }
        $this->assertStringContainsString("@include('partials.agree-terms')", file_get_contents(resource_path('views/sandbox/show.blade.php')));
    }

    public function test_what_we_store_about_you_lists_the_session_details_and_links_to_the_policy(): void
    {
        $text = $this->actingAs($this->signIn(Role::Employee))->get('/account/data')->assertOk()->getContent();
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES));

        $this->assertStringContainsString('IP address', $text);
        $this->assertStringContainsString('browser string', $text);
        foreach (self::KEYS as $key) {
            $this->assertStringContainsString($key, $text);
        }
        $this->actingAs($this->signIn(Role::Employee))->get('/account/data')->assertSee('href="'.route('privacy').'"', false);
    }

    public function test_the_landing_page_says_low_risk_payments_clear_automatically(): void
    {
        $this->assertStringContainsString('Smaller low-risk payments are cleared automatically.', $this->text('/'));
        $this->assertStringContainsString('Larger payments, several close together that add up, and anything the check holds wait for the BID or Local Goods.', $this->text('/'));
    }

    public function test_a_sandbox_can_open_both_pages(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();

        $this->get('/privacy')->assertOk();
        $this->get('/terms')->assertOk();
    }
}
