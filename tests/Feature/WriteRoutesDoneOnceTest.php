<?php

namespace Tests\Feature;

use App\Services\Forms\FormSubmissions;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every address that writes, and why sending it twice does no harm (ADR
 * 0052). A new one fails here until someone decides: give the form a
 * one-time key (FormSubmissions::ROUTES), or write down below what makes a
 * repeat harmless.
 */
class WriteRoutesDoneOnceTest extends TestCase
{
    /** The record itself is the key: a repeat finds it decided and shows the first decision. */
    private const DECIDED_ONCE = [
        'bid-admin.approve', 'bid-admin.deny', 'merchant.redemption.cancel',
        'bid-admin.corrections.approve', 'bid-admin.corrections.reject', 'bid-admin.corrections.close',
        'bid-admin.applications.approve', 'bid-admin.applications.decline',
        'bid-admin.employer-applications.approve', 'bid-admin.employer-applications.decline',
        'merchant.pay-code.confirm', 'admin.shop-checks.confirm', 'admin.shop-checks.tell',
        'bid-admin.shops.suspend', 'bid-admin.shops.reopen', 'bid-admin.shops.pause-payouts', 'bid-admin.shops.resume-payouts', 'bid-admin.shops.close',
        'bid-admin.shop-changes.approve', 'bid-admin.shop-changes.decline',
    ];

    /** The form's own key is kept on the decision, in a unique column (ADR 0051). */
    private const OWN_KEY = ['admin.stripe-changes.collect', 'admin.stripe-changes.cover', 'admin.stripe-changes.pay-again'];

    /** Works on one row that can change this way once, or finishes something already started; Stripe is asked what it has first (ADR 0048). */
    private const ONLY_FROM_ONE_STATE = [
        'employer.purchases.pay' => 'only a pending purchase', 'employer.purchases.cancel' => 'only a pending purchase',
        'employer.purchases.checkout' => 'the purchase\'s own payment page again', 'bid-admin.program-fee.pay' => 'one payment per program year (unique)',
        'employee.pay-code.cancel' => 'only an open code', 'merchant.pay-code.decline' => 'only an open code', 'invite.accept' => 'an invite works once',
        'merchant.details.withdraw' => 'only an open request', 'bid-admin.shop-changes.recheck' => 'runs the same checks on an open request',
        'merchant.pay-code.clear' => 'closes what is on screen',
        'bid-admin.corrections.retry' => 'the same refund, with its own Stripe key', 'admin.reconciliation.retry' => 'the same transfers, with their own Stripe keys',
        'admin.stripe-changes.record' => 'once per Stripe balance transaction', 'merchant.stripe.onboard' => 'one Stripe account per merchant',
        'merchant.stripe.sync' => 'copies what Stripe says', 'admin.stripe.demo-merchants' => 'one Stripe account per merchant',
        'admin.stripe.operating-account' => 'one per environment (unique)', 'stripe.webhook' => 'Stripe\'s event id (stripe_events)',
        'employer.terms.accept' => 'accepted once', 'two-factor.confirm' => 'turned on once',
        'admin.reviewers.store' => 'one reviewer per email (unique)', 'admin.adjudication.close' => 'closed once', 'admin.adjudication.publish' => 'published once',
        'employer.upload.check' => 'reads a file and saves nothing', 'building.upload.check' => 'the same, at a building\'s address', 'employer.upload.invites' => 'each person is invited once',
        'employer.roster.destroy' => 'removed once', 'admin.adjudication.cases.destroy' => 'removed once',
        'admin.invitations.revoke' => 'revoked once', 'bid-admin.invitations.revoke' => 'revoked once', 'employer.invitations.revoke' => 'revoked once',
        'employer.payroll-tax.corrections.cancel' => 'cancelled once: a unique index on the line it cancels',
        'admin.memberships.revoke' => 'removed once', 'bid-admin.memberships.revoke' => 'removed once', 'employer.memberships.revoke' => 'removed once',
        'admin.reviewers.revoke' => 'revoked once',
        'admin.sign-in-moves.store' => 'one open move per person (unique)', 'admin.sign-in-moves.notify' => 'the wait starts once', 'admin.sign-in-moves.complete' => 'moved once', 'admin.sign-in-moves.stop' => 'stopped once',
        'employer.sign-in-moves.confirm' => 'confirmed once', 'employer.sign-in-moves.refuse' => 'stopped once', 'sign-in-email.stop' => 'stopped once', 'sign-in-email.confirm.store' => 'a link works once',
        'sign-in-move.prove' => 'proved once; a wrong answer counts each time, on purpose',
    ];

    /** Sets something to a value: twice is the same as once. Where a history is kept, a repeat is refused or at most adds the same line again. */
    private const SETS_A_VALUE = [
        'sign-in-email.trust', 'sign-in-email.later',
        'employer.payroll-tax.rates', 'employer.payroll-tax.number.update',
        'employer.groups.update', 'employer.groups.move', 'employer.groups.archive', 'employer.groups.restore',
        'employee.credits.update', 'account.email-preferences', 'admin.contact.update', 'admin.feedback.update', 'feedback.update',
        'building.amounts.update', 'employer.program.update', 'employer.roster.update', 'employer.roster.left', 'employer.roster.back', 'merchant.menu.update', 'email.unsubscribe.store',
        'bid-admin.employer-signup', 'bid-admin.merchant-signup', 'bid-admin.program-fee.district', 'bid-admin.program-fee.note',
        'bid-admin.fees.store', 'bid-admin.partnership.store', 'admin.payment-limits.store',   // all compare the change the admin reviewed with the newest
        'choose.store', 'sandbox.district', 'sandbox.role',
        'apply.correct', 'bid-admin.applications.correction',   // the same answers, or the same note, again change nothing
        'apply.email.confirm',
        'user-password.update', 'password.choose.store', 'password.update', 'two-factor.enable', 'two-factor.disable',
        'adjudication.vote',
    ];

    /** Shows, checks or signs in: nothing that lasts is made, or a second one is what the person asked for. */
    private const NOTHING_TO_DOUBLE = [
        'building.give.preview' => 'a preview', 'admin.operating.sweep.review' => 'a preview', 'bid-admin.fees.review' => 'a preview', 'bid-admin.partnership.review' => 'a preview', 'admin.payment-limits.review' => 'a preview',
        'sign-in-email.store' => 'replaces the link; the newest works', 'sign-in-move.open' => 'opens a page',
        'merchant.pay-code.lookup' => 'looks a code up', 'merchant.pay-code.mine' => 'looks a code up', 'apply.status.open' => 'opens a status page', 'employers.apply.status.open' => 'opens a status page',
        'apply.status.sign-in' => 'makes the one login the application has', 'employers.apply.status.sign-in' => 'opens the application\'s own invite',
        'sandbox.employers.sign-in' => 'opens the application\'s own invite', 'invite.open' => 'opens an invite',
        'login.store' => 'signs in', 'two-factor.login.store' => 'signs in', 'judge-access.store' => 'signs in', 'password.confirm.store' => 'asks for the password',
        'logout' => 'signs out', 'staff-session.stay' => 'moves a time in the session', 'account.other-devices' => 'signs out', 'sandbox.exit' => 'closes a sandbox', 'sandbox.start' => 'a throwaway sandbox',
        'password.email' => 'Laravel sends one a minute', 'apply.status.email' => 'slowed down, and only a fresh link', 'verification.send' => 'slowed down, and only a fresh link', 'admin.email.test' => 'a test email to oneself', 'admin.alerts.sample' => 'a sample email, marked as one',
        'admin.reviewers.link' => 'replaces the link; the newest works', 'two-factor.regenerate-recovery-codes' => 'replaces the codes; the newest work',
        'admin.solvency.run' => 'another check, which changes nothing', 'bid-admin.applications.check' => 'asks the AI again, on purpose; it only suggests',
        'bid-admin.applications.recheck' => 'asks DC again, on purpose; it only reports',
        'bid-admin.reset' => 'local demo only; off on the live site',
        'adjudication.start' => 'retired', 'adjudication.more' => 'retired', 'adjudication.submit' => 'retired', 'adjudication.finish' => 'retired',
        'admin.adjudication.store' => 'retired', 'admin.adjudication.cases.store' => 'retired',
    ];

    /** @return array<string, string> route name => reason */
    private static function reasons(): array
    {
        return array_fill_keys(self::DECIDED_ONCE, 'the decision is the key') + array_fill_keys(self::OWN_KEY, 'own unique key')
            + self::ONLY_FROM_ONE_STATE + array_fill_keys(self::SETS_A_VALUE, 'sets a value') + self::NOTHING_TO_DOUBLE;
    }

    public function test_every_route_that_writes_is_done_once_or_says_why_twice_is_harmless(): void
    {
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [])
            // The retired demo addresses: a redirect for any method.
            ->reject(fn ($route) => $route->uri() === 'demo/{any?}')
            ->map(fn ($route) => $route->getName() ?? 'no name: '.$route->uri())->unique()->sort()->values();
        $known = collect(array_keys(FormSubmissions::ROUTES + self::reasons()))->sort()->values();

        $this->assertSame([], $writes->diff($known)->values()->all(), 'New form: give it a one-time key, or say here why sending it twice does no harm (ADR 0052)');
        $this->assertSame([], $known->diff($writes)->values()->all(), 'Listed here but no such address any more');
        $this->assertSame([], array_keys(array_intersect_key(FormSubmissions::ROUTES, self::reasons())), 'In both lists');
        $this->assertSame(count(FormSubmissions::ROUTES), count(array_unique(FormSubmissions::ROUTES)), 'One action per route, or a key for one form would work on another');
    }

    /** Every form in the views that posts to a protected address carries a key, wherever it is. */
    public function test_every_view_with_a_protected_form_has_its_key(): void
    {
        $views = collect(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')))))
            ->filter(fn ($file) => str_ends_with($file->getFilename(), '.blade.php'))->map(fn ($file) => file_get_contents($file->getPathname()));
        $missing = [];
        foreach (array_keys(FormSubmissions::ROUTES) as $route) {
            $forms = 0;
            foreach ($views as $path => $view) {
                preg_match_all('/<form\b(?:[^>]|(?<=[-=])>)*route\(\''.preg_quote($route, '/').'\'.*?<\/form>/s', $view, $found);
                foreach ($found[0] as $form) {
                    $forms++;
                    str_contains($form, '<x-request-key') || $missing[] = $path.': '.$route;
                }
                // A shared form is told its action by the page that includes it.
                if (preg_match('/\'action\' => route\(\''.preg_quote($route, '/').'\'(?:, \$\w+)?\), \'keyAction\' => \''.FormSubmissions::ROUTES[$route].'\'/', $view)) {
                    $forms++;
                }
            }
            $forms > 0 || str_ends_with($route, '.renew') || $missing[] = 'no form found for '.$route;
        }
        $this->assertSame([], $missing);
        $this->assertStringContainsString('ROUTES[$renewRoute]', $views->first(fn ($v, $p) => str_ends_with($p, 'invitations/partials/pending.blade.php')));
    }
}
