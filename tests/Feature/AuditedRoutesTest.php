<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Http\Controllers\Employer\ListUploadController;
use App\Http\Middleware\RecordDownload;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every address where staff change something, and every file download, says
 * here whether the audit log records it (ADR 0056). A new one fails until
 * someone decides. That each line is really written is AuditedActionsTest.
 */
class AuditedRoutesTest extends TestCase
{
    /** Route => what it writes in the log. */
    public const RECORDED = [
        'bid-admin.approve' => AuditAction::PaymentApproved, 'bid-admin.deny' => AuditAction::PaymentDenied, 'merchant.redemption.cancel' => AuditAction::PaymentCancelled,
        'bid-admin.corrections.approve' => AuditAction::CorrectionApproved, 'bid-admin.corrections.reject' => AuditAction::CorrectionRejected,
        'bid-admin.corrections.retry' => AuditAction::CorrectionRetried, 'bid-admin.corrections.close' => AuditAction::CorrectionClosed,
        'admin.operating.sweep' => AuditAction::MoneySwept, 'admin.stripe-changes.collect' => AuditAction::ShortfallSettled, 'admin.stripe-changes.cover' => AuditAction::ShortfallSettled,
        'admin.stripe-changes.pay-again' => AuditAction::PaidAgain, 'admin.stripe-changes.record' => AuditAction::RecordedFromStripe, 'admin.reconciliation.retry' => AuditAction::OwedTransfersRetried,
        'employer.purchases.store' => AuditAction::CreditsBought, 'employer.purchases.pay' => AuditAction::PurchasePaymentStarted, 'employer.purchases.cancel' => AuditAction::PurchaseCancelled,
        'employer.allocations.store' => AuditAction::CreditsGiven, 'employer.monthly.store' => AuditAction::CreditsGiven, 'building.give.store' => AuditAction::CreditsGiven, 'building.amounts.update' => AuditAction::EmployerProgramChanged, 'employer.upload.invites' => AuditAction::InviteMade, 'employer.program.update' => AuditAction::EmployerProgramChanged,
        'bid-admin.program-fee.pay' => AuditAction::ProgramFeeRequested, 'bid-admin.program-fee.note' => AuditAction::ProgramFeeNoted,
        'admin.payment-limits.store' => AuditAction::PaymentLimitsChanged, 'bid-admin.fees.store' => AuditAction::MerchantFeeChanged,
        'bid-admin.partnership.store' => AuditAction::PartnershipChanged, 'bid-admin.program-fee.district' => AuditAction::DistrictProgramChanged,
        'bid-admin.employer-signup' => AuditAction::DistrictSignupChanged, 'bid-admin.merchant-signup' => AuditAction::DistrictSignupChanged,
        'admin.shop-checks.confirm' => AuditAction::ShopConfirmed, 'admin.shop-checks.tell' => AuditAction::ShopCheckNoted,
        'bid-admin.shops.suspend' => AuditAction::ShopSuspended, 'bid-admin.shops.reopen' => AuditAction::ShopReopened, 'bid-admin.shops.close' => AuditAction::ShopClosed,
        'bid-admin.shop-changes.approve' => AuditAction::ShopChangeApproved, 'bid-admin.shop-changes.decline' => AuditAction::ShopChangeDeclined,
        'bid-admin.shops.pause-payouts' => AuditAction::PayoutsPaused, 'bid-admin.shops.resume-payouts' => AuditAction::PayoutsResumed,
        'bid-admin.applications.approve' => AuditAction::ApplicationApproved, 'bid-admin.applications.decline' => AuditAction::ApplicationDeclined,
        'bid-admin.employer-applications.approve' => AuditAction::ApplicationApproved, 'bid-admin.employer-applications.decline' => AuditAction::ApplicationDeclined,
        'bid-admin.merchants.decide' => AuditAction::EligibilityDecided,
        'admin.stripe.demo-merchants' => AuditAction::DemoMerchantsConnected, 'admin.stripe.operating-account' => AuditAction::OperatingAccountCreated,
        'admin.invitations.store' => AuditAction::InviteMade, 'bid-admin.invitations.store' => AuditAction::InviteMade, 'employer.invitations.store' => AuditAction::InviteMade,
        'admin.invitations.renew' => AuditAction::InviteMade, 'bid-admin.invitations.renew' => AuditAction::InviteMade, 'employer.invitations.renew' => AuditAction::InviteMade,
        'employers.apply.status.sign-in' => AuditAction::InviteMade, 'invite.accept' => AuditAction::InviteUsed,
        'admin.invitations.revoke' => AuditAction::InviteRevoked, 'bid-admin.invitations.revoke' => AuditAction::InviteRevoked, 'employer.invitations.revoke' => AuditAction::InviteRevoked,
        'admin.memberships.revoke' => AuditAction::AccessRemoved, 'bid-admin.memberships.revoke' => AuditAction::AccessRemoved, 'employer.memberships.revoke' => AuditAction::AccessRemoved,
        'employer.payroll-tax.corrections.store' => AuditAction::PayrollCorrected, 'employer.payroll-tax.corrections.cancel' => AuditAction::PayrollCorrected,
        'employer.payroll-tax.rates' => AuditAction::PayrollRatesChanged, 'employer.payroll-tax.number.update' => AuditAction::PayrollNumberChanged,
        'employer.groups.store' => AuditAction::EmployeeGroupChanged, 'employer.groups.update' => AuditAction::EmployeeGroupChanged, 'employer.groups.move' => AuditAction::EmployeeGroupChanged,
        'employer.groups.archive' => AuditAction::EmployeeGroupChanged, 'employer.groups.restore' => AuditAction::EmployeeGroupChanged,
        'employer.roster.left' => AuditAction::EmployeeLeavingChanged, 'employer.roster.back' => AuditAction::EmployeeLeavingChanged,
        'admin.reviewers.store' => AuditAction::JudgeLinkMade, 'admin.reviewers.link' => AuditAction::JudgeLinkMade, 'admin.reviewers.revoke' => AuditAction::JudgeLinkRevoked,
        'login.store' => AuditAction::SignedIn, 'two-factor.login.store' => AuditAction::SignedIn, 'logout' => AuditAction::SignedOut,
        'user-password.update' => AuditAction::PasswordChanged, 'password.update' => AuditAction::PasswordChanged, 'password.choose.store' => AuditAction::PasswordChanged,
        'account.other-devices' => AuditAction::OtherDevicesSignedOut,
        'sign-in-email.store' => AuditAction::SignInEmailChanged, 'sign-in-email.confirm.store' => AuditAction::SignInEmailChanged,
        'admin.sign-in-moves.store' => AuditAction::SignInMove, 'admin.sign-in-moves.complete' => AuditAction::SignInMove, 'admin.sign-in-moves.stop' => AuditAction::SignInMove,
        'employer.sign-in-moves.confirm' => AuditAction::SignInMove, 'employer.sign-in-moves.refuse' => AuditAction::SignInMove, 'sign-in-email.stop' => AuditAction::SignInMove,
        'two-factor.confirm' => AuditAction::TwoStepOn, 'two-factor.disable' => AuditAction::TwoStepOff, 'two-factor.regenerate-recovery-codes' => AuditAction::RecoveryCodesMade,
    ];

    /** Staff can send these, and the log leaves them out, for this reason. */
    private const LEFT_OUT = [
        'building.give.preview' => 'a list to look at; saves nothing',
        'sign-in-email.trust' => 'their own mailbox; no one\'s access changes', 'sign-in-email.later' => 'closes a card on their own wallet',
        'admin.sign-in-moves.notify' => 'sends the notice again; the steps before and after are in the log',
        'sign-in-move.open' => 'signed out; opens a page', 'sign-in-move.prove' => 'signed out; right or wrong is on the request itself',
        'admin.operating.sweep.review' => 'a preview, saves nothing', 'bid-admin.fees.review' => 'a preview, saves nothing',
        'bid-admin.partnership.review' => 'a preview, saves nothing', 'admin.payment-limits.review' => 'a preview, saves nothing',
        'admin.solvency.run' => 'a check that changes nothing', 'bid-admin.applications.check' => 'only a suggestion; its own event row says who asked',
        'bid-admin.shop-changes.recheck' => 'runs the automatic checks again; decides nothing',
        'bid-admin.applications.recheck' => 'runs the automatic checks again; decides nothing',
        'bid-admin.applications.correction' => 'a question to the shop; its own event row says who asked',
        'employer.purchases.checkout' => 'opens the payment page of a purchase already in the log',
        'employer.correction.store' => 'a request; the decision on it is recorded', 'employer.terms.accept' => 'its own row says who and when',
        'employer.upload.check' => 'reads a file and saves nothing', 'building.upload.check' => 'the same, at a building\'s address', 'employer.upload.store' => 'names on a list; no access and no money (a group they go into is recorded by EmployeeGroups)',
        'employer.roster.store' => 'a name on a list; no access and no money', 'employer.roster.update' => 'a name on a list; no access and no money', 'employer.roster.destroy' => 'a name on a list; no access and no money',
        'bid-admin.collusion-example' => 'a made-up example', 'bid-admin.reset' => 'local demo only; off on the live site',
        'admin.adjudication.store' => 'retired', 'admin.adjudication.cases.store' => 'retired', 'admin.adjudication.cases.destroy' => 'retired', 'admin.adjudication.close' => 'retired', 'admin.adjudication.publish' => 'retired',
        'admin.changelog.store' => 'a public note', 'admin.contact.update' => 'an inbox label', 'admin.contact.reply' => 'its own row says who replied', 'admin.feedback.update' => 'an inbox label',
        'admin.email.test' => 'a test email to oneself', 'admin.alerts.sample' => 'a sample email to oneself',
        'two-factor.enable' => 'only starts the setup; confirming it is recorded', 'password.confirm.store' => 'asks for the password again',
    ];

    public function test_every_staff_write_route_is_recorded_or_says_why_not(): void
    {
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [] && $r->getName() !== null)
            ->map->getName()
            ->filter(fn (string $n) => preg_match('/^(admin|bid-admin|employer|two-factor|user-password)\./', $n) === 1)->unique();
        $known = self::RECORDED + self::LEFT_OUT;

        $this->assertSame([], $writes->reject(fn ($n) => isset($known[$n]))->values()->all(), 'New staff form: record it in the audit log, or say here why not (ADR 0056)');
        foreach (array_keys($known) as $name) {
            $this->assertTrue(Route::has($name), "{$name} is listed but doesn't exist");
        }
        $this->assertSame([], array_keys(array_intersect_key(self::RECORDED, self::LEFT_OUT)), 'In both lists');
    }

    public function test_every_action_is_written_somewhere_in_the_app(): void
    {
        $code = collect([...File::allFiles(app_path('Services')), ...File::allFiles(app_path('Http')), ...File::allFiles(app_path('Console')), ...File::allFiles(app_path('Models')), ...File::allFiles(database_path('seeders'))])
            ->map->getContents()->implode("\n");
        foreach (AuditAction::cases() as $action) {
            $this->assertStringContainsString('AuditAction::'.$action->name, $code, $action->value.' is never written');
        }
    }

    public function test_every_action_has_a_test_that_does_it(): void
    {
        $tests = collect(File::files(base_path('tests/Feature')))->map->getContents()->implode("\n");
        foreach (AuditAction::cases() as $action) {
            $this->assertStringContainsString('assertAudited(AuditAction::'.$action->name, $tests, $action->value);
        }
    }

    public function test_every_file_download_is_recorded(): void
    {
        $sends = '/streamDownload\(|->download\(|response\(\)->file\(|[\'"]attachment/';
        $name = fn ($f) => 'App\\Http\\Controllers\\'.str_replace(['/', '.php'], ['\\', ''], $f->getRelativePathname());
        $files = collect(File::allFiles(app_path('Http/Controllers')));
        // A shared trait that sends a file: every controller that uses it counts instead.
        $senders = $files->filter(fn ($f) => preg_match($sends, $f->getContents()))->map($name)
            ->flatMap(fn ($c) => trait_exists($c) ? $files->map($name)->filter(fn ($user) => in_array($c, class_uses_recursive($user), true) && ! trait_exists($user))->values()->whenEmpty(fn () => collect([$c])) : [$c]);
        $recorded = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $report = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'record-download:'))->first();
            if ($report !== null) {
                $recorded[strtok($route->getActionName(), '@')] = true;
                $this->assertArrayHasKey(substr($report, 16), RecordDownload::REPORTS);
            }
            $this->assertFalse(str_ends_with($route->uri(), '.csv') && $report === null, $route->uri().' sends a file and isn\'t recorded');
        }
        $this->assertSame([], $senders->reject(fn ($c) => isset($recorded[$c]) || $c === ListUploadController::class /* a made-up sample, the same for everyone */)->values()->all(), 'Sends a file: give its route record-download (ADR 0056)');
        $this->assertCount(10, $recorded);
    }
}
