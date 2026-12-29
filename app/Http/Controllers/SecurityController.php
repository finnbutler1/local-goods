<?php

namespace App\Http\Controllers;

use App\Support\EmailDelivery;
use Illuminate\View\View;

/**
 * "Security & Trust": a plain-English list of the protections that exist, each
 * with the file or setting that backs it, and an honest list of what isn't
 * done. Public. Only claim what the code, config or DNS shows: when a
 * protection changes, change this list with it (SecurityPageTest checks the
 * files exist).
 */
class SecurityController extends Controller
{
    /**
     * group => [title, intro, items of [what we do, evidence label, evidence path or null]].
     *
     * @var array<string, array{title: string, intro: string, items: list<array{0: string, 1: string, 2: ?string}>}>
     */
    public const GROUPS = [
        'money' => [
            'title' => 'Money',
            'intro' => 'Payments run in Stripe test mode, so no real money is at stake. These checks are built for when it is.',
            'items' => [
                ['Every money movement is written to a ledger that can only be added to. An entry can\'t be edited after it is written.', 'The ledger model', 'app/Models/CreditLedgerEntry.php'],
                ['A solvency check refuses any money step that would leave Local Goods owing more than it holds, and the Where the Money Is page shows the result to signed-in BID and Local Goods admins.', 'Solvency guard', 'app/Services/Solvency/SolvencyGuard.php'],
                ['Where the Money Is shows where the funds sit and whether the records agree.', 'The page', 'resources/views/money'],
                ['Stripe runs in test mode only. Live keys are refused, and without keys the live site takes no payments.', 'Stripe mode', 'app/Support/StripeMode.php'],
                ['Employers can pay by card, Apple Pay or Google Pay through Stripe Checkout. Bank debits and other delayed payment methods are deliberately switched off, and credits are added only when Stripe reports the payment succeeded (payment_intent.succeeded).', 'Checkout and webhook', ['app/Services/Payments/StripeCheckout.php', 'app/Services/Payments/StripeWebhookHandler.php']],
                ['A payment that is held, by the fraud check or by a dollar limit, can never be paid out until a person approves it.', 'Transfer gate', 'app/Services/Payments/TransferGate.php'],
                ['A suspended shop can\'t take a payment, even one that is being checked at that moment. What it already earned stays owed and is paid once.', 'Shop status', ['app/Services/Districts/ShopStatus.php', 'tests/Feature/ShopStatusTest.php']],
                ['A dollar limit caps what one payment, and one employee in 24 hours, can spend without a person looking, even if the AI clears it. Only Local Goods can change the limit, and raising it needs the password again.', 'Payment limit', ['app/Services/AutomaticPaymentLimit.php', 'app/Services/PaymentLimitSettings.php', 'tests/Feature/PaymentLimitTest.php']],
                ['Employees can\'t spend more than their balance. The check includes sales tax, happens inside a locked transaction so two purchases at once can\'t use the same credits, and payments held for review keep their credits set aside.', 'Balance tests', 'tests/Feature/EmployeeBalanceSafetyTest.php'],
            ],
        ],
        'access' => [
            'title' => 'Access',
            'intro' => 'Who can see and do what.',
            'items' => [
                ['Judges are read-only. They can view the role screens, but a write is refused unless it is feedback or signing out.', 'Judge write block', 'app/Http/Middleware/BlockJudgeWrites.php'],
                ['Each role (employee, employer, merchant, BID admin, platform admin) only opens its own pages (judges can view them, read-only).', 'Role check', 'app/Http/Middleware/EnsureUserHasRole.php'],
                ['Sign-in allows 5 tries a minute, and payments, feedback and other write actions have their own limits. Tests send one request too many.', 'Rate-limit tests', 'tests/Feature/RateLimitsTest.php'],
                ['Logging out ends that login on our server, so a copied login cookie stops working. Changing or resetting a password, or turning two-step sign-in on or off, ends the account\'s other logins too.', 'Session tests', ['app/Services/Auth/UserSessions.php', 'tests/Feature/EndedSessionsTest.php']],
                ['Every page and action in an area (employee, employer, merchant, BID admin, admin) needs a sign-in and that area\'s role, apart from a short list of tested exceptions. A test tries every route signed out and as every other role.', 'Route coverage test', 'tests/Feature/RoleRouteCoverageTest.php'],
                ['Every form that works without signing in has a rate limit. Tests send one request too many.', 'Public form limits', 'tests/Feature/PublicWriteRateLimitsTest.php'],
                ['Judge sign-in links are stored only as a hash, so a database copy doesn\'t reveal a working link.', 'Reviewer links', 'app/Services/ReviewerLinks.php'],
                ['Two-step sign-in is required for staff accounts (HR admins, BID admins and Local Goods): after the password, a code from an authenticator app or a one-time recovery code. Until it is set up, only the setup page opens. It is optional for employees and shops. The key and recovery codes are stored encrypted, and wrong codes are rate limited. The shared demo logins and judge links don\'t use it, and they can\'t reach a real organization or a Local Goods admin page.', 'Two-step sign-in', ['app/Http/Middleware/RequireTwoStepSignIn.php', 'tests/Feature/RequiredTwoStepTest.php']],
                ['Staff are signed out after 30 minutes without activity, and 12 hours after signing in. The page warns two minutes before, and keeps a half-filled form in the browser, never on our server.', 'Staff timeout', ['app/Support/StaffTimeout.php', 'tests/Feature/StaffTimeoutTest.php']],
                ['The riskiest actions ask for the password again, such as moving money, raising the dollar limit, and giving or removing admin access.', 'Password again', ['app/Support/PasswordAgain.php', 'tests/Feature/PasswordAgainTest.php']],
                ['An audit log records who did what and when: money decisions, settings, access, sign-ins and downloads. Lines are never edited, and only Local Goods can read it. It holds no passwords, codes, keys or card details. Sign-ins and downloads are deleted after 12 months.', 'Audit log', ['app/Services/Audit/AuditLog.php', 'tests/Feature/AuditLogTest.php']],
            ],
        ],
        'data' => [
            'title' => 'Data',
            'intro' => 'We keep and show as little about people as we can.',
            'items' => [
                ['Merchants see an employee\'s initials, never a full name. The BID sees totals only. A test opens every page as every role and looks for names.', 'Name sweep test', 'tests/Feature/EmployeeNamePrivacyTest.php'],
                ['The real businesses we studied are public business information only: no owner names or personal details.', 'Privacy test', 'tests/Feature/MerchantOutputPrivacyTest.php'],
                ['A shop\'s legal name can be a person\'s name. Only the shop, its BID and Local Goods can see it, and the applicant\'s name and license number too. A test opens every page as nine kinds of visitor and looks for them.', 'Legal name test', 'tests/Feature/LegalNamePrivacyTest.php'],
                ['When we look up a license, the names on DC\'s record are compared and never saved or shown.', 'License check', ['app/Services/Districts/Checks/DcLicences.php', 'tests/Feature/ApplicationChecksTest.php']],
                ['Names and other text people type are shown as plain text on every page. The few places that show raw markup are listed with the reason, and a test plants code in every name, address, note and message, then opens every page as every role.', 'Escaping test', 'tests/Feature/XssNamesTest.php'],
                ['Spreadsheet downloads can\'t carry formulas: a cell that starts like one (=, +, - or @) is shown as plain text.', 'Spreadsheet cells', ['app/Support/SpreadsheetCell.php', 'tests/Feature/SpreadsheetCellTest.php']],
                ['Settings, logs and the database can\'t be downloaded from the site. A test checks the files the site serves and the paths attackers try first.', 'Sensitive paths test', 'tests/Feature/SensitivePathsTest.php'],
                ['Every commit in the repository has been searched for keys and passwords, and the search runs on every push to the main branch and every pull request.', 'History scan', 'scripts/scan-history-for-secrets.sh'],
                ['The demo has no email service, and demo addresses are blocked from ever receiving mail.', 'Mail guard', 'app/Support/DemoMailGuard.php'],
            ],
        ],
        'ai' => [
            'title' => 'AI',
            'intro' => 'The AI checks every payment. Small ones go through if it finds nothing wrong. A person decides every shop, every held payment and every larger one.',
            'items' => [
                ['Redemption Fraud Detection fails safe: if the AI errors or replies in an unusable way, the payment is held, never cleared.', 'Fraud check', 'app/Services/RedemptionService.php'],
                ['Only a BID or platform admin can approve or deny a held payment, and must give a reason that is kept.', 'Review service', 'app/Services/RedemptionReviewService.php'],
                ['The fraud check receives anonymous signals only: no names, and no items, tax or corrections.', 'Input tests', 'tests/Feature/FraudInputTaxTest.php'],
                ['Merchant Eligibility Matching only suggests, with its reasoning and a confidence. A person makes every decision.', 'Review decisions', 'app/Models/MerchantReviewDecision.php'],
                ['A new shop goes live only after its BID approves it with a checklist and a person at Local Goods confirms it. Finishing Stripe\'s setup is not enough.', 'Shop checks', ['app/Services/Districts/ShopConfirmations.php', 'tests/Feature/ShopChecksTest.php']],
                ['Neither AI gets a shop\'s legal name, license number, signed statement or DC\'s license data. A test compares what each AI receives, letter for letter, with a recording from before we asked for them.', 'AI input test', 'tests/Feature/NothingNewReachesTheAiTest.php'],
            ],
        ],
        'infrastructure' => [
            'title' => 'Infrastructure',
            'intro' => 'How the site is hosted and protected.',
            'items' => [
                ['The site is served over HTTPS, and the login cookie is only sent over HTTPS.', 'Production check', 'app/Support/ProductionConfig.php'],
                ['Only CloudFront can reach the server. A request that skips it is refused.', 'Origin lock', 'app/Http/Middleware/RequireCloudFrontOrigin.php'],
                ['The domain has SPF and DMARC records in DNS (DMARC rejects mail that fails the checks), so others can\'t easily send email pretending to be uselocalgoods.com. The only mail the domain receives is forwarded for the security contact address; the app itself sends no email.', 'Evidence: public DNS records for uselocalgoods.com', null],
                ['A deploy stops if debug mode is on or the HTTPS and origin settings are missing.', 'Deploy check', 'app/Support/ProductionConfig.php'],
                ['Every push to the main branch and every pull request checks the PHP and JavaScript packages for known problems, and a new one fails the build.', 'CI', '.github/workflows/ci.yml'],
                ['Browser security headers are on every page, and the content policy is enforced: the browser runs only scripts from our own site and Stripe, or a script carrying a one-time code made for that page. A script slipped into a page would not run. '.self::STYLES_BLOCKED.' A test opens every page as every role and checks it.', 'Content policy', ['app/Http/Middleware/SecurityHeaders.php', 'tests/Feature/ContentSecurityPolicyTest.php']],
                ['The site watches itself: a check every five minutes looks for money and outage problems, and for a change to a Local Goods admin\'s two-step sign-in, recovery codes or access, and emails the person who runs the site. An alert never includes a name, an address or an error\'s message.', 'Alert tests', ['app/Services/Alerts/AlertProblems.php', 'tests/Feature/AlertsTest.php']],
                ['There is a way to report a problem: email security@uselocalgoods.com, listed in a security.txt file and a short policy.', 'Policy', 'SECURITY.md'],
                ['The code repository is public. Our own build scans every commit for secrets and audits the PHP and JavaScript packages, and GitHub blocks a push that holds a known kind of secret. GitHub\'s CodeQL checks the JavaScript, not the PHP; the PHP code is covered by our tests and a package audit.', 'Repository protections', 'SECURITY.md'],
            ],
        ],
    ];

    /** Said only while it is true (ADR 0057): both switches are Beanstalk settings. */
    private const STYLES_BLOCKED = 'Styles come only from our own files, and inline styles are blocked.';

    /** @var list<string> */
    public const NOT_DONE = [
        'The app never edits the audit log, but someone with direct access to the database could.',
        'No independent security review or penetration test.',
        'This is a prototype in Stripe test mode; the public demo\'s people and businesses are fictional.',
        'Rate limits are counted on one server and start again after each deploy.',
        'Package checks cover production packages only, and only known problems.',
        'A card dispute is recorded automatically, but a person answers it in Stripe. Returned bank payments aren\'t handled (test mode only).',
    ];

    /** With email on (ADR 0047 step 10) the two email claims say what is sent and how; off, GROUPS as written. */
    public static function groups(): array
    {
        $groups = self::GROUPS;
        if (! config('security.csp_enforce') || ! config('security.csp_strict_styles')) {
            foreach ($groups as $key => $group) {
                foreach (array_keys($group['items']) as $i) {
                    $groups[$key]['items'][$i][0] = str_replace(self::STYLES_BLOCKED, 'Inline styles are allowed at the moment.', $groups[$key]['items'][$i][0]);
                }
            }
        }
        if (! EmailDelivery::active()) {
            return $groups;
        }
        // Found by its evidence label, not its position, so rows added above it don't move it.
        $mailGuard = array_search('Mail guard', array_column($groups['data']['items'], 1), true);
        $groups['data']['items'][$mailGuard] = ['Email goes out through Amazon SES only after the change it reports is saved. Demo and sandbox addresses are blocked from ever receiving it, and links in emails never contain an email address.', 'Mail guard', 'app/Services/Email/Outbox.php'];
        $groups['infrastructure']['items'][2][0] = 'The domain has SPF, DKIM and DMARC records in DNS (DMARC rejects mail that fails the checks), so others can\'t easily send email pretending to be uselocalgoods.com. The app sends its own email (invites, confirmations, password resets) through Amazon SES, signed with DKIM.';

        return $groups;
    }

    public function __invoke(): View
    {
        return view('security', ['groups' => self::groups(), 'notDone' => self::NOT_DONE]);
    }
}
