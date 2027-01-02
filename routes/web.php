<?php

use App\Enums\EmailCategory;
use App\Http\Controllers\AdjudicateController;
use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AdjudicationController;
use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ChangelogController;
use App\Http\Controllers\Admin\ContactInboxController;
use App\Http\Controllers\Admin\EmailTestController;
use App\Http\Controllers\Admin\FeedbackInboxController;
use App\Http\Controllers\Admin\HomeController as AdminHomeController;
use App\Http\Controllers\Admin\InvitationController as AdminInvitationController;
use App\Http\Controllers\Admin\MembershipController as AdminMembershipController;
use App\Http\Controllers\Admin\PaymentLimitController;
use App\Http\Controllers\Admin\ReconciliationController;
use App\Http\Controllers\Admin\ReviewerController;
use App\Http\Controllers\Admin\ShopCheckController;
use App\Http\Controllers\Admin\SignInMoveController as AdminSignInMoveController;
use App\Http\Controllers\BidAdmin\ApplicationController;
use App\Http\Controllers\BidAdmin\BidAdminController;
use App\Http\Controllers\BidAdmin\CollusionExampleController;
use App\Http\Controllers\BidAdmin\CorrectionsController;
use App\Http\Controllers\BidAdmin\DemoActivityController;
use App\Http\Controllers\BidAdmin\DistrictReportController;
use App\Http\Controllers\BidAdmin\EmployerApplicationController;
use App\Http\Controllers\BidAdmin\ImpactController;
use App\Http\Controllers\BidAdmin\ImpactExportController;
use App\Http\Controllers\BidAdmin\MerchantEligibilityController;
use App\Http\Controllers\BidAdmin\MerchantFeeController;
use App\Http\Controllers\BidAdmin\ParticipationController;
use App\Http\Controllers\BidAdmin\PartnershipController;
use App\Http\Controllers\BidAdmin\PeopleController as BidPeopleController;
use App\Http\Controllers\BidAdmin\ProgramFeeController;
use App\Http\Controllers\BidAdmin\ResetDemoController;
use App\Http\Controllers\BidAdmin\ReviewRedemptionController;
use App\Http\Controllers\BidAdmin\ShopChangeController;
use App\Http\Controllers\BidAdmin\ShopController;
use App\Http\Controllers\Building\AllBuildingsController;
use App\Http\Controllers\Building\BuildingHomeController;
use App\Http\Controllers\Building\BuildingReportController;
use App\Http\Controllers\Building\GiveCreditsController;
use App\Http\Controllers\ChooseMembershipController;
use App\Http\Controllers\ChoosePasswordController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CorrectionRequestController;
use App\Http\Controllers\Districts\ApplyController;
use App\Http\Controllers\Districts\DistrictMapController;
use App\Http\Controllers\Districts\WhoDoesWhatController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\Employee\EmployeeWalletController;
use App\Http\Controllers\Employee\ExploreController;
use App\Http\Controllers\Employee\PayCodeController;
use App\Http\Controllers\Employee\PayController;
use App\Http\Controllers\Employee\ReceivingCreditsController;
use App\Http\Controllers\Employee\ShopPageController;
use App\Http\Controllers\Employer\BillingController;
use App\Http\Controllers\Employer\EmployerDashboardController;
use App\Http\Controllers\Employer\EmployerReportController;
use App\Http\Controllers\Employer\GroupController;
use App\Http\Controllers\Employer\ListUploadController;
use App\Http\Controllers\Employer\MonthlyGiftsController;
use App\Http\Controllers\Employer\PayrollCorrectionController;
use App\Http\Controllers\Employer\PayrollNumberController;
use App\Http\Controllers\Employer\PayrollReportController;
use App\Http\Controllers\Employer\PayrollTaxController;
use App\Http\Controllers\Employer\PayrollYearController;
use App\Http\Controllers\Employer\PeopleController;
use App\Http\Controllers\Employer\TermsController as EmployerTermsController;
use App\Http\Controllers\Employers\ApplyController as EmployerApplyController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\Forms\CheckingController;
use App\Http\Controllers\FraudEvalController;
use App\Http\Controllers\InvitationAcceptController;
use App\Http\Controllers\JudgeController;
use App\Http\Controllers\JudgeLinkController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\Merchant\CounterController;
use App\Http\Controllers\Merchant\MenuController;
use App\Http\Controllers\Merchant\MerchantDashboardController;
use App\Http\Controllers\Merchant\NewOrdersController;
use App\Http\Controllers\Merchant\PayCodeController as MerchantPayCodeController;
use App\Http\Controllers\Merchant\RedemptionsExportController;
use App\Http\Controllers\Merchant\ShopDetailsController;
use App\Http\Controllers\Merchant\ShopReportController;
use App\Http\Controllers\Merchant\StripeOnboardingController;
use App\Http\Controllers\MerchantEvalController;
use App\Http\Controllers\Money\StripeChangesController;
use App\Http\Controllers\Money\WhereTheMoneyIsController;
use App\Http\Controllers\OtherDevicesController;
use App\Http\Controllers\PaymentDecisionsController;
use App\Http\Controllers\Projections\BusinessModelController;
use App\Http\Controllers\Projections\ProjectionController;
use App\Http\Controllers\SandboxApplyController;
use App\Http\Controllers\SandboxController;
use App\Http\Controllers\SandboxEmployerApplyController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SignInEmailController;
use App\Http\Controllers\SignInMoveController;
use App\Http\Controllers\StaffSessionController;
use App\Http\Controllers\StyleguideController;
use App\Http\Controllers\VersionController;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureEmployerSignupEnabled;
use App\Http\Middleware\EnsureEmployerTermsAccepted;
use App\Http\Middleware\RememberPlatformDistrict;
use App\Services\Email\EmailOptOuts;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\EmailDelivery;
use App\Support\RequiredTwoStep;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

Route::get('/', LandingController::class)->name('home');

// Public: the landing page links here.
Route::get('/eval', [FraudEvalController::class, 'public'])->name('eval');
// Public, but business names only for named reviewers and admins (see the controller).
Route::get('/eval/merchants', MerchantEvalController::class)->name('eval.merchants');
// Public: district numbers only, labelled "Projection, not results" (ADR 0030).
Route::get('/projection', ProjectionController::class)->name('projection');
// The district map and address checker (ADR 0031). Checking an address is throttled; the map alone is not.
Route::get('/district', DistrictMapController::class)->middleware('throttle:district-check')->name('district');
// Who does what, for BIDs (ADR 0031): public, linked from the landing page.
Route::get('/who-does-what', WhoDoesWhatController::class)->name('who-does-what');
Route::get('/security', SecurityController::class)->name('security');
// Plain-English Privacy Policy and Terms. Public; the "Last updated" date is config('localgoods.pages_updated'), one each.
Route::view('/privacy', 'legal.privacy')->name('privacy');
Route::view('/terms', 'legal.terms')->name('terms');
// Commit and build time of this copy, from the files the build script wrote. JSON, no-store.
Route::get('/version', VersionController::class)->name('version');
// Roadmap ideas drawn as concepts, none built. Shows a page and does nothing else.
Route::view('/coming-next', 'coming-next')->name('coming-next');
// Plain-English questions and answers. Public; "Last updated" is config('localgoods.pages_updated.faq').
Route::view('/faq', 'faq')->name('faq');
// The staff timeout's question (ADR 0056): how long is left. Open to all, so a page whose session ended gets an answer, not a login page.
Route::get('/staff-session', [StaffSessionController::class, 'show'])->name('staff-session.show');
// Apply to join (ADR 0031): no account needed. Sending is limited per IP and guarded by a honeypot.
// One-click unsubscribe from an optional email (ADR 0047 step 10): signed, names a hash of the address, never the address.
Route::get('/email/unsubscribe', [EmailUnsubscribeController::class, 'show'])->middleware(['signed', 'throttle:30,1,email.unsubscribe.show'])->name('email.unsubscribe');
Route::post('/email/unsubscribe', [EmailUnsubscribeController::class, 'store'])->middleware(['signed', 'throttle:10,1,email.unsubscribe'])->name('email.unsubscribe.store');

// Where an emailed password reset link lands (ADR 0047 step 10): /password/new#<token>. 404 while email is off.
Route::middleware('guest')->group(function () {
    Route::get('/password/new', [ChoosePasswordController::class, 'show'])->name('password.choose');
    Route::post('/password/new', [ChoosePasswordController::class, 'store'])->middleware('throttle:10,1,password.choose.store')->name('password.choose.store');
});

Route::get('/apply', [ApplyController::class, 'create'])->name('apply');
Route::post('/apply', [ApplyController::class, 'store'])->middleware('throttle:'.config('applications.per_ten_minutes', 3).',10,apply.store')->name('apply.store');
Route::get('/apply/status', [ApplyController::class, 'status'])->name('apply.status');
Route::post('/apply/status', [ApplyController::class, 'open'])->middleware('throttle:10,1,apply.status.open')->name('apply.status.open');
// Before a decision the shop corrects its answers and signs again; the email link shows only a button (ADR 0058).
Route::get('/apply/status/edit', [ApplyController::class, 'edit'])->name('apply.edit');
Route::post('/apply/status/edit', [ApplyController::class, 'correct'])->middleware('throttle:5,10,apply.correct')->name('apply.correct');
Route::post('/apply/status/email', [ApplyController::class, 'resendEmail'])->middleware('throttle:3,10,apply.status.email')->name('apply.status.email');
Route::get('/email/confirm-application/{application}/{hash}', [ApplyController::class, 'showEmail'])->whereNumber('application')->middleware(['signed', 'throttle:30,1,apply.email.show'])->name('apply.email.show');
Route::post('/email/confirm-application/{application}/{hash}', [ApplyController::class, 'confirmEmail'])->whereNumber('application')->middleware(['signed', 'throttle:10,1,apply.email.confirm'])->name('apply.email.confirm');
Route::post('/apply/status/sign-in', [ApplyController::class, 'signIn'])->middleware('throttle:10,1,apply.status.sign-in')->name('apply.status.sign-in');
// Employer self sign-up (ADR 0047 step 8): every page 404s unless EMPLOYER_SIGNUP_ENABLED is exactly
// true. No account needed; honeypot, timing token, 3 per IP per 10 minutes, and the office address must
// be inside the chosen district. The status link's token is after the # (the page posts it).
Route::middleware(EnsureEmployerSignupEnabled::class)->prefix('employers/apply')->name('employers.apply')->group(function () {
    Route::get('/', [EmployerApplyController::class, 'create']);
    Route::post('/', [EmployerApplyController::class, 'store'])->middleware('throttle:'.config('employer_signup.per_ten_minutes', 3).',10,employers.apply.store')->name('.store');
    Route::get('/status', [EmployerApplyController::class, 'status'])->name('.status');
    Route::post('/status', [EmployerApplyController::class, 'open'])->middleware('throttle:10,1,employers.apply.status.open')->name('.status.open');
    Route::post('/status/sign-in', [EmployerApplyController::class, 'setUpSignIn'])->middleware('throttle:10,1,employers.apply.status.sign-in')->name('.status.sign-in');
});
// Contact: stored for the platform admin's inbox, never emailed. Honeypot,
// timing check and 5 messages per visitor per 10 minutes (ContactController).
Route::get('/contact', [ContactController::class, 'create'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,10,contact.store')->name('contact.store');

// The pre-login demo pages now live behind login. Old links go to Log in.
Route::redirect('/demo/{any?}', '/login')->where('any', '.*');

// Login, logout and password reset routes come from Laravel Fortify
// (see App\Providers\FortifyServiceProvider). There is no registration.

// Rate limits: "throttle:N,1,<route name>" gives each route its own counter.
// Without the third part every throttle:N,1 route shares one counter per
// person, so one busy button would lock out the others (RateLimitsTest).

// Reviewers' magic links: /judge-access#<id>.<token> signs them straight in,
// read-only, until judging ends. Rate-limited per visitor IP.
Route::get('/judge-access', [JudgeLinkController::class, 'show'])->middleware('throttle:20,1,judge-access.show')->name('judge-access.show');
Route::post('/judge-access', [JudgeLinkController::class, 'store'])->middleware('throttle:10,1,judge-access.store')->name('judge-access.store');
// Invite links (ADR 0047 step 6): /invite#<id>.<token>; the page posts the part after #. Before the
// old catch-all below, so /invite/accept isn't taken by it. Signed out or in; accepting makes an account
// only from an open invite, for its email (InvitationAcceptController).
Route::get('/invite', [InvitationAcceptController::class, 'show'])->middleware('throttle:30,1,invite')->name('invite');
Route::post('/invite', [InvitationAcceptController::class, 'open'])->middleware('throttle:10,1,invite.open')->name('invite.open');
Route::get('/invite/accept', [InvitationAcceptController::class, 'accept'])->middleware('throttle:30,1,invite.show')->name('invite.show');
Route::post('/invite/accept', [InvitationAcceptController::class, 'store'])->middleware('throttle:10,1,invite.accept')->name('invite.accept');
// A move of someone's sign-in by Local Goods (ADR 0061): the person proves who they are, signed out.
// The page posts the part of the link after #, as invites do.
Route::get('/sign-in-move', [SignInMoveController::class, 'link'])->middleware('throttle:30,1,sign-in-move')->name('sign-in-move');
Route::post('/sign-in-move', [SignInMoveController::class, 'open'])->middleware('throttle:10,1,sign-in-move.open')->name('sign-in-move.open');
Route::get('/sign-in-move/payments', [SignInMoveController::class, 'show'])->middleware('throttle:30,1,sign-in-move.show')->name('sign-in-move.show');
Route::post('/sign-in-move/payments', [SignInMoveController::class, 'prove'])->middleware('throttle:5,1,sign-in-move.prove')->name('sign-in-move.prove');
// The link to a new address. Open to anyone, so a link opened signed out says what to do; confirming needs the login.
Route::get('/account/sign-in-email/confirm', [SignInEmailController::class, 'openLink'])->middleware('throttle:30,1,sign-in-email.link')->name('sign-in-email.confirm');
// The old single-use password invite links no longer work.
Route::get('/invite/{any}', [JudgeLinkController::class, 'ended'])->where('any', '.*');

// A form sent twice while the first one is still being checked (ADR 0052). Looks again by itself; starts nothing.
// Public forms use it too: it shows a row only to the login or the browser session that sent it.
Route::get('/checking/{action}/{submission}', CheckingController::class)->whereNumber('submission')
    ->middleware('throttle:60,1,forms.checking')->name('forms.checking');

Route::middleware('auth')->group(function () {
    // Where Fortify sends people after logging in: the current membership's dashboard, or
    // "Choose where to go" with more than one (ADR 0047 step 5).
    Route::get('/dashboard', [ChooseMembershipController::class, 'dashboard'])->name('dashboard');
    Route::get('/choose', [ChooseMembershipController::class, 'show'])->name('choose');
    Route::post('/choose', [ChooseMembershipController::class, 'store'])->middleware('throttle:30,1,choose.store')->name('choose.store');

    // Confirming a new account's email address (ADR 0047 step 10). 404 while email is off.
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->whereNumber('id')
        ->middleware(['signed', 'throttle:6,1,verification.verify'])->name('verification.verify');
    Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:3,10,verification.send')->name('verification.send');

    // Optional emails on Your account (ADR 0047 step 10).
    Route::post('/account/email-updates', function (Request $request) {
        $user = $request->user();
        abort_if(! EmailDelivery::active() || $user->isReadOnly() || DemoLogins::isSharedLogin($user), 404);
        $wanted = $request->validate(['categories' => ['array'], 'categories.*' => ['string', Rule::enum(EmailCategory::class)]])['categories'] ?? [];
        foreach (EmailCategory::cases() as $category) {
            in_array($category->value, $wanted, true) ? EmailOptOuts::start($user->email, $category) : EmailOptOuts::stop($user->email, $category);
        }

        return redirect()->to(route('account').'#email-updates')->with('status', 'Email updates saved.');
    })->middleware('throttle:20,1,account.email-preferences')->name('account.email-preferences');

    // Every role: change your own password (the form posts to Fortify's user-password.update).
    Route::get('/account', fn (Request $request) => view('account.show', [
        // Everyone on the public judge link shares one account, so its past feedback stays private.
        'feedback' => $request->user()->isPublicReviewer() ? collect() : $request->user()->feedback()->latest()->latest('id')->get(),
    ]))->name('account');

    // Log out of all other devices (ADR 0049): asks for the password; refused on shared logins.
    // The staff timeout's own questions (ADR 0056): how long is left, and "someone is here". Never for a judge.
    Route::post('/staff-session/stay', [StaffSessionController::class, 'stay'])->middleware('throttle:60,1,staff-session.stay')->name('staff-session.stay');
    Route::post('/account/log-out-other-devices', OtherDevicesController::class)->middleware('throttle:5,1,account.other-devices')->name('account.other-devices');

    // Where I sign in, and a personal email for links (ADR 0061). 404 while email is off.
    Route::get('/account/sign-in-email', [SignInEmailController::class, 'show'])->name('sign-in-email');
    Route::post('/account/sign-in-email', [SignInEmailController::class, 'store'])->middleware('throttle:6,60,sign-in-email.store')->name('sign-in-email.store');
    Route::post('/account/sign-in-email/confirm', [SignInEmailController::class, 'confirm'])->middleware('throttle:10,1,sign-in-email.confirm')->name('sign-in-email.confirm.store');
    Route::post('/account/sign-in-email/stop', [SignInEmailController::class, 'stop'])->middleware('throttle:10,1,sign-in-email.stop')->name('sign-in-email.stop');
    Route::post('/account/sign-in-email/trust', [SignInEmailController::class, 'trust'])->middleware('throttle:5,1,sign-in-email.trust')->name('sign-in-email.trust');
    Route::post('/account/sign-in-email/later', [SignInEmailController::class, 'later'])->middleware('throttle:10,1,sign-in-email.later')->name('sign-in-email.later');

    // Two-step sign-in (required for staff, ADR 0056): set up, new recovery codes, turn off or move phone. Asks for
    // the password first (password.confirm). Real password accounts only: never
    // a judge or one of the four shared demo logins (GuardTwoStepSignIn refuses
    // the buttons' posts on the server too). The buttons post to Fortify's routes.
    Route::get('/account/two-step-sign-in', function (Request $request) {
        abort_unless($request->user()->mayUseTwoStepSignIn(), 403);

        // Staff who still have to set it up see the setup page on its own, without a menu that opens nothing (ADR 0056).
        return view($request->user()->hasEnabledTwoFactorAuthentication() || ! app(RequiredTwoStep::class)->appliesTo($request->user()) ? 'account.two-step' : 'auth.two-step-setup');
    })->middleware('password.confirm')->name('account.two-step');

    // Plain words about what is stored about the signed-in person (read-only).
    Route::get('/account/data', fn (Request $request) => view('account.data'))->name('account.data');

    // The Feedback button on every signed-in page, and editing your own items.
    // Rate-limited, more tightly for the shared public reviewer (AppServiceProvider).
    Route::middleware('throttle:feedback')->group(function () {
        Route::post('/feedback', [FeedbackController::class, 'store'])->name('feedback.store');
        Route::patch('/feedback/{feedback}', [FeedbackController::class, 'update'])->name('feedback.update');
    });

    Route::middleware('role:employee')->group(function () {
        // Three tabs and a page for each shop, for employees and residents alike (ADR 0066). Opening one records nothing (PrivatePages).
        Route::get('/explore', [ExploreController::class, 'show'])->name('explore');
        Route::get('/shops', fn () => redirect()->route('explore'))->name('shops.index');
        Route::get('/shops/{merchant}', [ShopPageController::class, 'show'])->where('merchant', '[0-9]{1,18}')->name('shops.show');
        Route::get('/pay', [PayController::class, 'show'])->name('pay');
        Route::get('/wallet', [EmployeeWalletController::class, 'show'])->name('wallet');
        // Where all of it was before: old links, bookmarks and emails lead on from here, for good (OldWalletLinks).
        Route::get('/employee', [ExploreController::class, 'oldWallet'])->name('employee.home');
        // Receiving credits (ADR 0046): stop (asks first) or start again. Credits already given stay theirs.
        Route::get('/employee/decisions', [PaymentDecisionsController::class, 'forEmployee'])->middleware('throttle:60,1,employee.decisions')->name('employee.decisions');
        Route::get('/account/credits', [ReceivingCreditsController::class, 'show'])->name('employee.credits');
        Route::post('/account/credits', [ReceivingCreditsController::class, 'update'])->middleware('throttle:10,1,employee.credits.update')->name('employee.credits.update');
        // Demo controls kept off the wallet (ADR 0038 batch): the suspicious-redemption button.
        // Demo world only (ADR 0047 step 3): an employee of a real employer gets 404.
        Route::get('/employee/demo-tools', fn (CurrentOrganization $current) => $current->seesDemoTools() ? view('employee.demo-tools') : abort(404))->name('employee.demo-tools');
        // One Redemption Fraud Detection call to Claude each, so rate-limited (AppServiceProvider).
        Route::post('/employee/redeem', [EmployeeWalletController::class, 'redeem'])->middleware('throttle:redeem')->name('employee.redeem');
        // Pay in person (ADR 0026): a one-time code for the merchant to confirm. Getting one moves nothing.
        Route::post('/employee/pay-code', [PayCodeController::class, 'store'])->middleware('throttle:10,1,employee.pay-code.store')->name('employee.pay-code.store');
        Route::post('/employee/pay-code/{payCode}/cancel', [PayCodeController::class, 'cancel'])->middleware('throttle:20,1,employee.pay-code.cancel')->name('employee.pay-code.cancel');
        Route::get('/employee/pay-code/{payCode}/status', [PayCodeController::class, 'status'])->middleware('throttle:90,1,employee.pay-code.status')->name('employee.pay-code.status');
        // Request a correction (ADR 0028): moves no money, a platform admin decides.
        Route::post('/employee/redemptions/{redemption}/correction', [CorrectionRequestController::class, 'employeeRedemption'])->middleware('throttle:5,1,employee.correction.store')->name('employee.correction.store');
    });

    // Home for the BID admin (the platform admin's Home is /admin); judges see it as the BID admin.
    // /bid-admin itself stays Fraud Review.
    Route::middleware('role:bid_admin')->get('/bid-admin/home', AdminHomeController::class)->name('bid-admin.home');

    // RememberPlatformDistrict: the platform admin's district picker (?district=<slug>, ADR 0047 step 7).
    Route::middleware(['role:bid_admin,platform_admin', RememberPlatformDistrict::class])->prefix('bid-admin')->name('bid-admin.')->group(function () {
        Route::get('/', BidAdminController::class)->name('dashboard');
        Route::get('/eval', [FraudEvalController::class, 'admin'])->name('eval');
        Route::get('/participation', ParticipationController::class)->name('participation');
        Route::get('/impact', ImpactController::class)->name('impact');
        // The district's aggregate data, any time (ADR 0031: the partnership's data terms).
        Route::get('/impact.csv', ImpactExportController::class)->middleware(['throttle:30,1,bid-admin.impact.csv', 'record-download:impact'])->name('impact.csv');
        // The district's impact report for a month or quarter, to print or as a CSV (ADR 0060). Reads only.
        Route::get('/reports', [DistrictReportController::class, 'show'])->name('reports');
        Route::get('/reports.csv', [DistrictReportController::class, 'csv'])->middleware(['throttle:30,1,bid-admin.reports.csv', 'record-download:district-report'])->name('reports.csv');
        Route::post('/redemptions/{redemption}/approve', [ReviewRedemptionController::class, 'approve'])->middleware('throttle:30,1,bid-admin.approve')->name('approve');
        Route::post('/redemptions/{redemption}/deny', [ReviewRedemptionController::class, 'deny'])->middleware('throttle:30,1,bid-admin.deny')->name('deny');
        // Admins only, never judges: a fresh synthetic collusion example through the real AI check (ADR 0016).
        Route::post('/collusion-example', CollusionExampleController::class)->middleware('throttle:5,1,bid-admin.collusion-example')->name('collusion-example');
        Route::post('/reset', ResetDemoController::class)->middleware('throttle:5,1,bid-admin.reset')->name('reset');

        // Corrections (ADR 0028): the BID admin and judges look; only the platform admin decides (decide-corrections).
        Route::get('/corrections', [CorrectionsController::class, 'index'])->name('corrections');
        // What the demo activity generator has done (ADR 0032). Read-only for everyone; no write routes.
        Route::get('/demo-activity', DemoActivityController::class)->name('demo-activity');
        Route::post('/corrections/{correction}/approve', [CorrectionsController::class, 'approve'])->middleware('throttle:30,1,bid-admin.corrections.approve')->name('corrections.approve');
        Route::post('/corrections/{correction}/reject', [CorrectionsController::class, 'reject'])->middleware('throttle:30,1,bid-admin.corrections.reject')->name('corrections.reject');
        Route::post('/corrections/{correction}/retry', [CorrectionsController::class, 'retry'])->middleware('throttle:20,1,bid-admin.corrections.retry')->name('corrections.retry');
        Route::post('/corrections/{correction}/close', [CorrectionsController::class, 'close'])->middleware('throttle:20,1,bid-admin.corrections.close')->name('corrections.close');

        // Fee settings (ADR 0029): the BID admin and judges look; only the platform admin changes it (change-merchant-fee).
        Route::get('/fees', [MerchantFeeController::class, 'index'])->name('fees');
        Route::post('/fees/review', [MerchantFeeController::class, 'review'])->middleware('throttle:20,1,bid-admin.fees.review')->name('fees.review');
        Route::post('/fees', [MerchantFeeController::class, 'store'])->middleware('throttle:10,1,bid-admin.fees.store')->name('fees.store');
        // Merchant applications (ADR 0031). The check asks the AI for a suggestion; a person decides.
        Route::get('/applications', [ApplicationController::class, 'index'])->name('applications');
        Route::get('/applications/{application}', [ApplicationController::class, 'show'])->whereNumber('application')->name('applications.show');
        Route::post('/applications/{application}/check', [ApplicationController::class, 'check'])->whereNumber('application')->middleware('throttle:10,1,bid-admin.applications.check')->name('applications.check');
        Route::post('/applications/{application}/approve', [ApplicationController::class, 'approve'])->whereNumber('application')->middleware('throttle:30,1,bid-admin.applications.approve')->name('applications.approve');
        Route::post('/applications/{application}/decline', [ApplicationController::class, 'decline'])->whereNumber('application')->middleware('throttle:30,1,bid-admin.applications.decline')->name('applications.decline');
        Route::post('/applications/{application}/recheck', [ApplicationController::class, 'recheck'])->whereNumber('application')->middleware('throttle:10,1,bid-admin.applications.recheck')->name('applications.recheck');
        Route::post('/applications/{application}/correction', [ApplicationController::class, 'askForCorrection'])->whereNumber('application')->middleware('throttle:10,1,bid-admin.applications.correction')->name('applications.correction');
        // Shops (ADR 0058): a BID admin suspends and opens its own district's shops again; only the platform admin pauses payouts or closes one.
        Route::get('/shops', [ShopController::class, 'index'])->name('shops');
        Route::get('/shops/{merchant}', [ShopController::class, 'show'])->whereNumber('merchant')->name('shops.show');
        Route::post('/shops/{merchant}/suspend', [ShopController::class, 'suspend'])->whereNumber('merchant')->middleware('throttle:20,1,bid-admin.shops.suspend')->name('shops.suspend');
        Route::post('/shops/{merchant}/reopen', [ShopController::class, 'reopen'])->whereNumber('merchant')->middleware('throttle:20,1,bid-admin.shops.reopen')->name('shops.reopen');
        Route::post('/shops/{merchant}/pause-payouts', [ShopController::class, 'pausePayouts'])->whereNumber('merchant')->middleware('throttle:20,1,bid-admin.shops.pause-payouts')->name('shops.pause-payouts');
        Route::post('/shops/{merchant}/resume-payouts', [ShopController::class, 'resumePayouts'])->whereNumber('merchant')->middleware('throttle:20,1,bid-admin.shops.resume-payouts')->name('shops.resume-payouts');
        Route::post('/shops/{merchant}/close', [ShopController::class, 'close'])->whereNumber('merchant')->middleware('throttle:20,1,bid-admin.shops.close')->name('shops.close');
        // A shop's new name or address: the same people decide.
        Route::post('/shop-changes/{merchantChangeRequest}/recheck', [ShopChangeController::class, 'recheck'])->whereNumber('merchantChangeRequest')->middleware('throttle:10,1,bid-admin.shop-changes.recheck')->name('shop-changes.recheck');
        Route::post('/shop-changes/{merchantChangeRequest}/approve', [ShopChangeController::class, 'approve'])->whereNumber('merchantChangeRequest')->middleware('throttle:20,1,bid-admin.shop-changes.approve')->name('shop-changes.approve');
        Route::post('/shop-changes/{merchantChangeRequest}/decline', [ShopChangeController::class, 'decline'])->whereNumber('merchantChangeRequest')->middleware('throttle:20,1,bid-admin.shop-changes.decline')->name('shop-changes.decline');
        // Employer applications (ADR 0047 step 8): the district's BID admin (when it has a BID row) or the
        // platform admin approves or declines. No AI. The platform admin also opens real districts to sign-up.
        Route::get('/employer-applications', [EmployerApplicationController::class, 'index'])->name('employer-applications');
        Route::get('/employer-applications/{application}', [EmployerApplicationController::class, 'show'])->whereNumber('application')->name('employer-applications.show');
        Route::post('/employer-applications/{application}/approve', [EmployerApplicationController::class, 'approve'])->whereNumber('application')->middleware('throttle:30,1,bid-admin.employer-applications.approve')->name('employer-applications.approve');
        Route::post('/employer-applications/{application}/decline', [EmployerApplicationController::class, 'decline'])->whereNumber('application')->middleware('throttle:30,1,bid-admin.employer-applications.decline')->name('employer-applications.decline');
        Route::post('/employer-signup/{district}', [EmployerApplicationController::class, 'signup'])->whereNumber('district')->middleware('throttle:10,1,bid-admin.employer-signup')->name('employer-signup');
        Route::post('/merchant-applications-open/{district}', [EmployerApplicationController::class, 'merchantApplications'])->whereNumber('district')->middleware('throttle:10,1,bid-admin.merchant-signup')->name('merchant-signup');
        // The BID partnership (ADR 0031): judges read it; a BID admin or the platform admin changes it in two steps.
        Route::get('/partnership', [PartnershipController::class, 'index'])->name('partnership');
        Route::post('/partnership/review', [PartnershipController::class, 'review'])->middleware('throttle:20,1,bid-admin.partnership.review')->name('partnership.review');
        Route::post('/partnership', [PartnershipController::class, 'store'])->middleware('throttle:10,1,bid-admin.partnership.store')->name('partnership.store');

        // The BID annual program fee (ADR 0044): everyone here reads it; a BID admin pays in Stripe test mode
        // (pay-bid-program-fee); the platform admin sets the district's details and writes notes.
        Route::get('/program-fee', [ProgramFeeController::class, 'index'])->name('program-fee');
        Route::post('/program-fee/pay', [ProgramFeeController::class, 'pay'])->middleware('throttle:10,1,bid-admin.program-fee.pay')->name('program-fee.pay');
        Route::post('/program-fee/district', [ProgramFeeController::class, 'district'])->middleware('throttle:10,1,bid-admin.program-fee.district')->name('program-fee.district');
        Route::post('/program-fee/{payment}/note', [ProgramFeeController::class, 'note'])->whereNumber('payment')->middleware('throttle:10,1,bid-admin.program-fee.note')->name('program-fee.note');

        // People (ADR 0047 step 7): invite an employer's HR admin or a merchant's login in this district,
        // pending invites, who has access, removing access. Another district's anything is a 404.
        Route::get('/people', [BidPeopleController::class, 'show'])->name('people');
        Route::post('/invitations', [BidPeopleController::class, 'storeInvitation'])->middleware(['throttle:30,60,bid-admin.invitations.store', EnsureEmailVerified::class])->name('invitations.store');
        Route::post('/invitations/{invitation}/revoke', [BidPeopleController::class, 'revoke'])->whereNumber('invitation')->middleware('throttle:30,1,bid-admin.invitations.revoke')->name('invitations.revoke');
        Route::post('/invitations/{invitation}/new-link', [BidPeopleController::class, 'renew'])->whereNumber('invitation')->middleware(['throttle:30,60,bid-admin.invitations.renew', EnsureEmailVerified::class])->name('invitations.renew');
        Route::get('/memberships/{membership}/remove', [BidPeopleController::class, 'editAccess'])->whereNumber('membership')->name('memberships.edit');
        Route::post('/memberships/{membership}/remove', [BidPeopleController::class, 'revokeAccess'])->whereNumber('membership')->middleware('throttle:10,1,bid-admin.memberships.revoke')->name('memberships.revoke');

        // Merchant Eligibility Matching review queue: real candidates, never participants.
        Route::get('/merchants', [MerchantEligibilityController::class, 'index'])->name('merchants');
        Route::post('/merchants/{candidate}/decisions', [MerchantEligibilityController::class, 'decide'])
            ->where('candidate', 'MC-\d{3}')->middleware('throttle:30,1,bid-admin.merchants.decide')->name('merchants.decide');
    });

    // Employer/HR dashboard. "Buy credits" is one step: Stripe's embedded Checkout on the page
    // (credits locked until the webhook confirms), or paid at once when simulated (ADR 0014, 0015).
    Route::middleware('role:employer_admin')->prefix('employer')->name('employer.')->group(function () {
        // kind:employer: only an employer has this page. A residential building has its own (EnsureOrganizationKind); the rest is shared.
        Route::get('/', [EmployerDashboardController::class, 'show'])->middleware('kind:employer')->name('dashboard');
        // The employer terms (ADR 0047 step 8): an HR admin accepts them before buying, giving or inviting.
        // EnsureEmployerTermsAccepted guards the routes that add to the program; stopping or lowering never waits.
        Route::post('/terms', [EmployerTermsController::class, 'accept'])->middleware(['throttle:10,1,employer.terms.accept', EnsureEmailVerified::class])->name('terms.accept');
        Route::post('/program', [EmployerDashboardController::class, 'updateProgram'])->middleware('kind:employer')->name('program.update');
        Route::post('/purchases', [EmployerDashboardController::class, 'storePurchase'])->middleware(['throttle:20,1,employer.purchases.store', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('purchases.store');
        Route::post('/purchases/{purchase}/pay', [EmployerDashboardController::class, 'payPurchase'])->middleware(['throttle:20,1,employer.purchases.pay', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('purchases.pay');
        Route::post('/purchases/{purchase}/checkout', [EmployerDashboardController::class, 'checkout'])->middleware(['throttle:20,1,employer.purchases.checkout', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('purchases.checkout');
        Route::get('/purchases/{purchase}/status', [EmployerDashboardController::class, 'purchaseStatus'])->middleware('throttle:90,1,employer.purchases.status')->name('purchases.status');
        Route::post('/purchases/{purchase}/cancel', [EmployerDashboardController::class, 'cancelPurchase'])->middleware('throttle:10,1,employer.purchases.cancel')->name('purchases.cancel');
        // Back from Stripe's hosted Checkout inside a sandbox (ADR 0045 addendum); a 404 anywhere else.
        Route::get('/purchases/{purchase}/sandbox-return', [EmployerDashboardController::class, 'sandboxReturn'])->middleware(['throttle:30,1,employer.purchases.sandbox-return', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('purchases.sandbox-return');
        Route::post('/allocations', [EmployerDashboardController::class, 'allocate'])->middleware(['kind:employer', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('allocations.store');
        // Repeat last month (ADR 0061): a list to look at, and one approval. Nothing is scheduled.
        Route::get('/monthly', [MonthlyGiftsController::class, 'show'])->middleware('kind:employer')->name('monthly');
        Route::post('/monthly', [MonthlyGiftsController::class, 'store'])->middleware(['throttle:20,1,employer.monthly.store', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('monthly.store');
        // Payroll report: credits given to each employee in a date range, as a CSV. Reads only.
        Route::get('/payroll.csv', PayrollReportController::class)->middleware(['kind:employer', 'throttle:30,1,employer.payroll.csv', 'record-download:payroll'])->name('payroll.csv');
        // Payroll & Tax (ADR 0065): estimates, what payroll needs, corrections and payroll numbers. Never what anyone spent.
        // Recording what happened never waits for the terms, and moves no credits.
        Route::middleware('kind:employer')->prefix('payroll-tax')->group(function () {
            Route::get('/', [PayrollTaxController::class, 'show'])->name('payroll-tax');
            Route::post('/rates', [PayrollTaxController::class, 'rates'])->middleware('throttle:30,1,employer.payroll-tax.rates')->name('payroll-tax.rates');
            Route::get('/gifts/{creditAllocation}', [PayrollCorrectionController::class, 'show'])->whereNumber('creditAllocation')->name('payroll-tax.gift');
            Route::post('/gifts/{creditAllocation}/corrections', [PayrollCorrectionController::class, 'store'])->whereNumber('creditAllocation')->middleware('throttle:60,1,employer.payroll-tax.corrections.store')->name('payroll-tax.corrections.store');
            Route::post('/corrections/{payrollCorrection}/cancel', [PayrollCorrectionController::class, 'cancel'])->whereNumber('payrollCorrection')->middleware('throttle:60,1,employer.payroll-tax.corrections.cancel')->name('payroll-tax.corrections.cancel');
            Route::get('/year', [PayrollYearController::class, 'show'])->name('payroll-tax.year');
            Route::get('/year.csv', [PayrollYearController::class, 'file'])->middleware(['throttle:30,1,employer.payroll-tax.year.csv', 'record-download:payroll-year'])->name('payroll-tax.year.csv');
            Route::get('/tax-sheet', [PayrollYearController::class, 'sheet'])->name('payroll-tax.sheet');
            Route::get('/numbers', [PayrollNumberController::class, 'index'])->name('payroll-tax.numbers');
            Route::get('/numbers/{employee}', [PayrollNumberController::class, 'edit'])->whereNumber('employee')->name('payroll-tax.number');
            Route::post('/numbers/{employee}', [PayrollNumberController::class, 'update'])->whereNumber('employee')->middleware('throttle:120,1,employer.payroll-tax.number.update')->name('payroll-tax.number.update');
        });
        // Billing (ADR 0061): what was paid and what went back, and a receipt to print. Reads only.
        Route::get('/billing', [BillingController::class, 'show'])->middleware('kind:employer')->name('billing');
        Route::get('/billing/{creditPurchase}', [BillingController::class, 'receipt'])->whereNumber('creditPurchase')->middleware('kind:employer')->name('billing.receipt');
        // The impact report for a month or quarter, to print or as a CSV (ADR 0060). Reads only.
        Route::get('/reports', [EmployerReportController::class, 'show'])->middleware('kind:employer')->name('reports');
        Route::get('/reports.csv', [EmployerReportController::class, 'csv'])->middleware(['kind:employer', 'throttle:30,1,employer.reports.csv', 'record-download:employer-report'])->name('reports.csv');
        // Refund of unspent credits (ADR 0028): a request only; a platform admin decides.
        Route::post('/corrections', [CorrectionRequestController::class, 'employerCredits'])->middleware('throttle:5,1,employer.correction.store')->name('correction.store');

        // People (ADR 0047 step 6): invite links, the roster, removing access. Only the employer the
        // HR admin acts for now; anything of another employer is a 404 (PeopleController).
        Route::get('/people', [PeopleController::class, 'show'])->middleware('kind:employer')->name('people');
        Route::post('/invitations', [PeopleController::class, 'storeInvitation'])->middleware(['throttle:30,60,employer.invitations.store', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('invitations.store');
        Route::post('/invitations/{invitation}/revoke', [PeopleController::class, 'revoke'])->whereNumber('invitation')->middleware('throttle:30,1,employer.invitations.revoke')->name('invitations.revoke');
        Route::post('/invitations/{invitation}/new-link', [PeopleController::class, 'renew'])->whereNumber('invitation')->middleware(['throttle:30,60,employer.invitations.renew', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('invitations.renew');
        Route::post('/roster', [PeopleController::class, 'storeRoster'])->middleware(['throttle:30,60,employer.roster.store', EnsureEmployerTermsAccepted::class])->name('roster.store');
        Route::post('/roster/{employee}', [PeopleController::class, 'updateRoster'])->whereNumber('employee')->middleware(['throttle:30,1,employer.roster.update', EnsureEmployerTermsAccepted::class])->name('roster.update');
        // A person left their job, or is back (ADR 0061). Leaving always works; coming back can start gifts again, so it waits for the terms.
        Route::post('/roster/{employee}/left', [PeopleController::class, 'left'])->whereNumber('employee')->middleware('throttle:60,1,employer.roster.left')->name('roster.left');
        Route::post('/roster/{employee}/back', [PeopleController::class, 'back'])->whereNumber('employee')->middleware(['throttle:60,1,employer.roster.back', EnsureEmployerTermsAccepted::class])->name('roster.back');
        Route::post('/roster/{employee}/remove', [PeopleController::class, 'destroyRoster'])->whereNumber('employee')->middleware('throttle:30,1,employer.roster.destroy')->name('roster.destroy');
        // Add many people from a CSV file (ADR 0061): checking saves nothing; adding is a second press; invites are a third.
        Route::get('/roster/upload', [ListUploadController::class, 'show'])->middleware('kind:employer')->name('upload');
        Route::get('/roster/upload/sample', [ListUploadController::class, 'sample'])->middleware('kind:employer')->name('upload.sample');
        Route::post('/roster/upload', [ListUploadController::class, 'check'])->middleware(['throttle:30,60,employer.upload.check', EnsureEmployerTermsAccepted::class])->name('upload.check');
        Route::post('/roster/upload/add', [ListUploadController::class, 'store'])->middleware(['throttle:30,60,employer.upload.store', EnsureEmployerTermsAccepted::class])->name('upload.store');
        Route::post('/roster/upload/invites', [ListUploadController::class, 'invite'])->middleware(['throttle:20,60,employer.upload.invites', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('upload.invites');
        // Groups with their own monthly amount (ADR 0061). Archiving always works; the rest waits for the terms.
        Route::get('/groups', [GroupController::class, 'show'])->middleware('kind:employer')->name('groups');
        Route::post('/groups', [GroupController::class, 'store'])->middleware(['kind:employer', 'throttle:30,60,employer.groups.store', EnsureEmployerTermsAccepted::class])->name('groups.store');
        Route::post('/groups/move', [GroupController::class, 'move'])->middleware(['kind:employer', 'throttle:60,1,employer.groups.move', EnsureEmployerTermsAccepted::class])->name('groups.move');
        Route::post('/groups/{employeeGroup}', [GroupController::class, 'update'])->whereNumber('employeeGroup')->middleware(['kind:employer', 'throttle:60,1,employer.groups.update', EnsureEmployerTermsAccepted::class])->name('groups.update');
        Route::post('/groups/{employeeGroup}/archive', [GroupController::class, 'archive'])->whereNumber('employeeGroup')->middleware(['kind:employer', 'throttle:60,1,employer.groups.archive'])->name('groups.archive');
        Route::post('/groups/{employeeGroup}/restore', [GroupController::class, 'restore'])->whereNumber('employeeGroup')->middleware(['kind:employer', 'throttle:60,1,employer.groups.restore', EnsureEmployerTermsAccepted::class])->name('groups.restore');
        // Local Goods asks whether someone left, before it moves their sign-in (ADR 0061).
        Route::post('/sign-in-moves/{signInEmailChange}/confirm', [PeopleController::class, 'confirmMove'])->whereNumber('signInEmailChange')->middleware('throttle:20,1,employer.sign-in-moves.confirm')->name('sign-in-moves.confirm');
        Route::post('/sign-in-moves/{signInEmailChange}/refuse', [PeopleController::class, 'refuseMove'])->whereNumber('signInEmailChange')->middleware('throttle:20,1,employer.sign-in-moves.refuse')->name('sign-in-moves.refuse');
        Route::get('/people/{membership}/remove', [PeopleController::class, 'editAccess'])->whereNumber('membership')->middleware('kind:employer')->name('memberships.edit');
        Route::post('/people/{membership}/remove', [PeopleController::class, 'revokeAccess'])->whereNumber('membership')->middleware('throttle:10,1,employer.memberships.revoke')->name('memberships.revoke');
    });

    // A residential building's own pages (ADR 0062). Residents, Repeat Last Month and Billing are the employer's
    // pages with a building's words, at an address of its own (EnsureOrganizationKind). The forms on them, and
    // buying, paying and refunds, are the employer's, above. Another kind of organization gets a 404 here.
    Route::middleware(['role:employer_admin', 'kind:building'])->prefix('building')->name('building.')->group(function () {
        Route::get('/', [BuildingHomeController::class, 'show'])->name('home');
        Route::post('/amounts', [BuildingHomeController::class, 'updateAmounts'])->middleware('throttle:30,1,building.amounts.update')->name('amounts.update');
        // Giving: an occasion and people, a list to look at (saves nothing), one approval.
        Route::get('/give', [GiveCreditsController::class, 'show'])->name('give');
        Route::post('/give/check', [GiveCreditsController::class, 'preview'])->middleware(['throttle:60,1,building.give.preview', EnsureEmployerTermsAccepted::class])->name('give.preview');
        Route::post('/give', [GiveCreditsController::class, 'store'])->middleware(['throttle:20,1,building.give.store', EnsureEmailVerified::class, EnsureEmployerTermsAccepted::class])->name('give.store');
        Route::get('/monthly', [MonthlyGiftsController::class, 'show'])->name('monthly');
        Route::get('/billing', [BillingController::class, 'show'])->name('billing');
        Route::get('/billing/{creditPurchase}', [BillingController::class, 'receipt'])->whereNumber('creditPurchase')->name('billing.receipt');
        Route::get('/residents', [PeopleController::class, 'show'])->name('residents');
        Route::get('/residents/{membership}/remove', [PeopleController::class, 'editAccess'])->whereNumber('membership')->name('residents.access');
        // Checking a file shows the next page at the form's own address, so it has one here too.
        Route::get('/residents/upload', [ListUploadController::class, 'show'])->name('upload');
        Route::get('/residents/upload/sample', [ListUploadController::class, 'sample'])->name('upload.sample');
        Route::post('/residents/upload', [ListUploadController::class, 'check'])->middleware(['throttle:30,60,building.upload.check', EnsureEmployerTermsAccepted::class])->name('upload.check');
        // The building's report, and every building this person runs side by side. Reads only.
        Route::get('/reports', [BuildingReportController::class, 'show'])->name('reports');
        Route::get('/reports.csv', [BuildingReportController::class, 'csv'])->middleware(['throttle:30,1,building.reports.csv', 'record-download:building-report'])->name('reports.csv');
        Route::get('/all', [AllBuildingsController::class, 'show'])->name('all');
        Route::get('/all.csv', [AllBuildingsController::class, 'csv'])->middleware(['throttle:30,1,building.all.csv', 'record-download:buildings-report'])->name('all.csv');
    });
    // Merchant sale pop-up: rows added to the merchant's received list since the open page last looked.
    // JSON, reads only. Outside role:merchant on purpose: SaleAlert::merchantFor decides (the signed-in
    // merchant; in a sandbox, the merchant being viewed as while the shared session is another role).
    Route::get('/merchant/orders/new', NewOrdersController::class)->middleware('throttle:60,1,merchant.orders.new')->name('merchant.orders.new');
    Route::middleware('role:merchant')->group(function () {
        Route::get('/merchant', MerchantDashboardController::class)->name('merchant.dashboard');
        // Has a payment that waited been decided? (ADR 0059) JSON, reads only.
        Route::get('/merchant/decisions', [PaymentDecisionsController::class, 'forMerchant'])->middleware('throttle:60,1,merchant.decisions')->name('merchant.decisions');
        // Redemptions with subtotal, DC sales tax and total, for the merchant's records (ADR 0027). Reads only.
        Route::get('/merchant/redemptions.csv', RedemptionsExportController::class)->middleware(['throttle:30,1,merchant.redemptions.csv', 'record-download:redemptions'])->name('merchant.redemptions.csv');
        // The shop's report for a month or quarter, to print or as a CSV (ADR 0060). Reads only.
        Route::get('/merchant/reports', [ShopReportController::class, 'show'])->name('merchant.reports');
        Route::get('/merchant/reports.csv', [ShopReportController::class, 'csv'])->middleware(['throttle:30,1,merchant.reports.csv', 'record-download:shop-report'])->name('merchant.reports.csv');
        // The merchant's own product menu (ADR 0023). Display only; never sent to the fraud AI.
        // Shop Details (ADR 0058): the shop asks for a new name or address; a person decides.
        Route::get('/merchant/details', [ShopDetailsController::class, 'show'])->name('merchant.details');
        Route::post('/merchant/details', [ShopDetailsController::class, 'store'])->middleware('throttle:10,1,merchant.details.store')->name('merchant.details.store');
        Route::post('/merchant/details/{merchantChangeRequest}/withdraw', [ShopDetailsController::class, 'withdraw'])->whereNumber('merchantChangeRequest')->middleware('throttle:10,1,merchant.details.withdraw')->name('merchant.details.withdraw');
        Route::get('/merchant/menu', [MenuController::class, 'show'])->name('merchant.menu');
        Route::post('/merchant/menu', [MenuController::class, 'store'])->middleware('throttle:20,1,merchant.menu.store')->name('merchant.menu.store');
        Route::post('/merchant/menu/{product}', [MenuController::class, 'update'])->middleware('throttle:30,1,merchant.menu.update')->name('merchant.menu.update');
        // Pay in person (ADR 0026): the customer's pay code. Misses are also limited to 5 a minute (PayCodes).
        // Confirm makes the redemption through RedemptionService, so one Redemption Fraud Detection call each.
        // The counter page (ADR 0059): the only page that may use the camera. Both only read.
        Route::get('/merchant/counter', [CounterController::class, 'show'])->name('merchant.counter');
        Route::get('/merchant/counter/now', [CounterController::class, 'now'])->middleware('throttle:90,1,merchant.counter.now')->name('merchant.counter.now');
        // Sandbox only: one browser can't scan its own screen.
        Route::post('/merchant/pay-code/mine', [MerchantPayCodeController::class, 'useMine'])->middleware('throttle:30,1,merchant.pay-code.mine')->name('merchant.pay-code.mine');
        Route::post('/merchant/pay-code', [MerchantPayCodeController::class, 'lookup'])->middleware('throttle:30,1,merchant.pay-code.lookup')->name('merchant.pay-code.lookup');
        Route::post('/merchant/pay-code/clear', [MerchantPayCodeController::class, 'clear'])->middleware('throttle:30,1,merchant.pay-code.clear')->name('merchant.pay-code.clear');
        Route::post('/merchant/pay-code/{payCode}/confirm', [MerchantPayCodeController::class, 'confirm'])->middleware('throttle:20,1,merchant.pay-code.confirm')->name('merchant.pay-code.confirm');
        Route::post('/merchant/pay-code/{payCode}/decline', [MerchantPayCodeController::class, 'decline'])->middleware('throttle:20,1,merchant.pay-code.decline')->name('merchant.pay-code.decline');
        // Request a correction (ADR 0028): "Customer was charged wrongly" and "I wasn't paid". Requests only.
        Route::post('/merchant/redemptions/{redemption}/correction', [CorrectionRequestController::class, 'merchantRedemption'])->middleware('throttle:5,1,merchant.correction.redemption')->name('merchant.correction.redemption');
        Route::post('/merchant/payouts/{merchantPayout}/correction', [CorrectionRequestController::class, 'merchantPayout'])->middleware('throttle:5,1,merchant.correction.payout')->name('merchant.correction.payout');
        Route::post('/merchant/redemptions/{redemption}/cancel', [MerchantPayCodeController::class, 'cancelHeld'])->middleware('throttle:20,1,merchant.redemption.cancel')->name('merchant.redemption.cancel');
        // Stripe Express onboarding, test mode (ADR 0015). Only the merchant's own login; GETs create nothing.
        Route::post('/merchant/stripe/onboard', [StripeOnboardingController::class, 'start'])->middleware(['throttle:10,1,merchant.stripe.onboard', EnsureEmailVerified::class])->name('merchant.stripe.onboard');
        Route::post('/merchant/stripe/sync', [StripeOnboardingController::class, 'sync'])->middleware('throttle:20,1,merchant.stripe.sync')->name('merchant.stripe.sync');
        Route::get('/merchant/stripe/refresh', [StripeOnboardingController::class, 'refresh'])->name('merchant.stripe.refresh');
        Route::get('/merchant/stripe/return', [StripeOnboardingController::class, 'return'])->middleware('throttle:20,1,merchant.stripe.return')->name('merchant.stripe.return');
    });
    Route::middleware('role:judge')->group(function () {
        Route::get('/judge', [JudgeController::class, 'dashboard'])->name('judge.dashboard');
        // Read-only "view as" switcher. With no role, goes back to the judge's own view.
        Route::get('/judge/view-as/{role?}', [JudgeController::class, 'viewAs'])->name('judge.view-as');

        // "Help check the AI": blind votes on eval cases (ADR 0011). Every judge
        // can open the page; only named BID and contest-judge reviewers can vote.
        Route::get('/adjudicate', [AdjudicateController::class, 'show'])->name('adjudication.show');
        Route::middleware('throttle:60,1,adjudication')->group(function () {
            Route::post('/adjudicate/start', [AdjudicateController::class, 'start'])->name('adjudication.start');
            Route::post('/adjudicate/cases/{adjudicationCase}', [AdjudicateController::class, 'vote'])->name('adjudication.vote');
            Route::post('/adjudicate/submit', [AdjudicateController::class, 'submit'])->name('adjudication.submit');
            Route::post('/adjudicate/more', [AdjudicateController::class, 'more'])->name('adjudication.more');
            Route::post('/adjudicate/finish', [AdjudicateController::class, 'finish'])->name('adjudication.finish');
        });
    });
    // The business model (ADR 0030): reviewers, BID admin and platform admin; never logged-out visitors.
    // Personal contacts are kept to adjudication by KeepPersonalContactsToAdjudication.
    Route::middleware('role:judge,bid_admin,platform_admin')->group(function () {
        Route::get('/business-model', [BusinessModelController::class, 'show'])->name('business-model');
        Route::get('/business-model.csv', [BusinessModelController::class, 'csv'])->middleware(['throttle:30,1,business-model.csv', 'record-download:business-model'])->name('business-model.csv');
        // Customer funds, operating funds and the solvency check (ADR 0033). Read-only for judges and the BID admin.
        Route::get('/where-the-money-is', [WhereTheMoneyIsController::class, 'show'])->name('money');
        // Money Stripe moved without the app (ADR 0051). Read-only for judges and the BID admin.
        Route::get('/stripe-changes', [StripeChangesController::class, 'show'])->name('stripe-changes');
    });
    Route::middleware('role:platform_admin')->group(function () {
        Route::get('/admin', AdminHomeController::class)->name('admin.dashboard');
        Route::get('/admin/accounts', AccountController::class)->name('admin.accounts');
        // The automatic payment limits (ADR 0053): review, then confirm; raising one asks for the password again.
        // Alerts (ADR 0055): what is open, and a sample email to the alert address.
        Route::get('/admin/alerts', [AlertController::class, 'index'])->name('admin.alerts');
        Route::post('/admin/alerts/sample', [AlertController::class, 'sample'])->middleware('throttle:3,10,admin.alerts.sample')->name('admin.alerts.sample');
        // Moving the sign-in of someone who left their job and can't sign in (ADR 0061).
        Route::get('/admin/sign-in-moves', [AdminSignInMoveController::class, 'index'])->name('admin.sign-in-moves');
        Route::post('/admin/sign-in-moves', [AdminSignInMoveController::class, 'store'])->middleware('throttle:10,60,admin.sign-in-moves.store')->name('admin.sign-in-moves.store');
        Route::post('/admin/sign-in-moves/{signInEmailChange}/notify', [AdminSignInMoveController::class, 'notify'])->whereNumber('signInEmailChange')->middleware('throttle:10,1,admin.sign-in-moves.notify')->name('admin.sign-in-moves.notify');
        Route::post('/admin/sign-in-moves/{signInEmailChange}/complete', [AdminSignInMoveController::class, 'complete'])->whereNumber('signInEmailChange')->middleware('throttle:10,1,admin.sign-in-moves.complete')->name('admin.sign-in-moves.complete');
        Route::post('/admin/sign-in-moves/{signInEmailChange}/stop', [AdminSignInMoveController::class, 'stop'])->whereNumber('signInEmailChange')->middleware('throttle:10,1,admin.sign-in-moves.stop')->name('admin.sign-in-moves.stop');
        // The audit log (ADR 0056): reads only.
        Route::get('/admin/audit-log', AuditLogController::class)->name('admin.audit-log');
        Route::get('/admin/payment-limits', [PaymentLimitController::class, 'index'])->name('admin.payment-limits');
        Route::post('/admin/payment-limits/review', [PaymentLimitController::class, 'review'])->middleware('throttle:20,1,admin.payment-limits.review')->name('admin.payment-limits.review');
        Route::post('/admin/payment-limits', [PaymentLimitController::class, 'store'])->middleware('throttle:10,1,admin.payment-limits.store')->name('admin.payment-limits.store');
        // Removing a membership (ADR 0047 step 5): reason, "are you sure?", never deleted.
        Route::get('/admin/memberships/{membership}/remove', [AdminMembershipController::class, 'edit'])->name('admin.memberships.edit');
        Route::post('/admin/memberships/{membership}/remove', [AdminMembershipController::class, 'revoke'])
            ->middleware('throttle:10,1,admin.memberships.revoke')->name('admin.memberships.revoke');
        // Invite links for any employer (ADR 0047 step 6).
        Route::get('/admin/invitations', [AdminInvitationController::class, 'index'])->name('admin.invitations');
        Route::post('/admin/invitations', [AdminInvitationController::class, 'store'])->middleware(['throttle:30,60,admin.invitations.store', EnsureEmailVerified::class])->name('admin.invitations.store');
        Route::post('/admin/invitations/{invitation}/revoke', [AdminInvitationController::class, 'revoke'])->whereNumber('invitation')->middleware('throttle:30,1,admin.invitations.revoke')->name('admin.invitations.revoke');
        Route::post('/admin/invitations/{invitation}/new-link', [AdminInvitationController::class, 'renew'])->whereNumber('invitation')->middleware(['throttle:30,60,admin.invitations.renew', EnsureEmailVerified::class])->name('admin.invitations.renew');

        Route::prefix('admin/reviewers')->name('admin.reviewers.')->group(function () {
            Route::get('/', [ReviewerController::class, 'index'])->name('index');
            Route::post('/', [ReviewerController::class, 'store'])->name('store');
            Route::post('/{user}/link', [ReviewerController::class, 'link'])->name('link');
            Route::post('/{user}/revoke', [ReviewerController::class, 'revoke'])->name('revoke');
        });

        // A person's check of each shop before it goes live (ADR 0058).
        Route::middleware('can:confirm-shops')->group(function () {
            Route::get('/admin/shop-checks', [ShopCheckController::class, 'index'])->name('admin.shop-checks');
            Route::get('/admin/shop-checks/{merchant}', [ShopCheckController::class, 'show'])->whereNumber('merchant')->name('admin.shop-checks.show');
            Route::post('/admin/shop-checks/{merchant}/confirm', [ShopCheckController::class, 'confirm'])->whereNumber('merchant')->middleware('throttle:20,1,admin.shop-checks.confirm')->name('admin.shop-checks.confirm');
            Route::post('/admin/shop-checks/{merchant}/tell', [ShopCheckController::class, 'tellShop'])->whereNumber('merchant')->middleware('throttle:20,1,admin.shop-checks.tell')->name('admin.shop-checks.tell');
        });

        // Ledger next to Stripe, Stripe-funded activity only (ADR 0015).
        Route::get('/admin/reconciliation', [ReconciliationController::class, 'index'])->name('admin.reconciliation');
        Route::post('/admin/reconciliation/retry', [ReconciliationController::class, 'retry'])->middleware('throttle:10,1,admin.reconciliation.retry')->name('admin.reconciliation.retry');
        Route::post('/admin/solvency-check', [WhereTheMoneyIsController::class, 'run'])->middleware(['can:run-solvency-check', 'throttle:6,1,admin.solvency.run'])->name('admin.solvency.run');
        // A sweep to Local Goods Operating (ADR 0034): review writes nothing, then confirm.
        Route::post('/admin/sweep/review', [WhereTheMoneyIsController::class, 'reviewSweep'])->middleware(['can:sweep-operating-funds', 'throttle:20,1,admin.operating.sweep.review'])->name('admin.operating.sweep.review');
        Route::post('/admin/sweep', [WhereTheMoneyIsController::class, 'sweep'])->middleware(['can:sweep-operating-funds', 'throttle:6,1,admin.operating.sweep'])->name('admin.operating.sweep');
        // Stripe Changes (ADR 0051): one exact amount, "are you sure?", refused if it changed.
        Route::post('/admin/stripe-changes/record', [StripeChangesController::class, 'record'])->middleware(['can:settle-stripe-changes', 'throttle:20,1,admin.stripe-changes.record'])->name('admin.stripe-changes.record');
        Route::post('/admin/stripe-changes/{stripeChange}/collect', [StripeChangesController::class, 'collect'])->whereNumber('stripeChange')->middleware(['can:settle-stripe-changes', 'throttle:20,1,admin.stripe-changes.collect'])->name('admin.stripe-changes.collect');
        Route::post('/admin/stripe-changes/{stripeChange}/cover', [StripeChangesController::class, 'cover'])->whereNumber('stripeChange')->middleware(['can:settle-stripe-changes', 'throttle:20,1,admin.stripe-changes.cover'])->name('admin.stripe-changes.cover');
        Route::post('/admin/stripe-changes/payouts/{merchantPayout}/pay-again', [StripeChangesController::class, 'payAgain'])->whereNumber('merchantPayout')->middleware(['can:settle-stripe-changes', 'throttle:20,1,admin.stripe-changes.pay-again'])->name('admin.stripe-changes.pay-again');
        Route::post('/admin/stripe/demo-merchants', [ReconciliationController::class, 'connectDemoMerchants'])->middleware('throttle:30,1,admin.stripe.demo-merchants')->name('admin.stripe.demo-merchants');
        // Local Goods Operating, the account for Local Goods' own money (ADR 0034).
        Route::post('/admin/stripe/operating-account', [ReconciliationController::class, 'createOperatingAccount'])->middleware('throttle:6,1,admin.stripe.operating-account')->name('admin.stripe.operating-account');

        // Email (ADR 0047 step 10): one test email to the signed-in platform admin.
        Route::post('/admin/email/test', EmailTestController::class)->middleware('throttle:3,10,admin.email.test')->name('admin.email.test');

        Route::get('/admin/feedback', [FeedbackInboxController::class, 'index'])->name('admin.feedback.index');
        Route::patch('/admin/feedback/{feedback}', [FeedbackInboxController::class, 'update'])->name('admin.feedback.update');
        // Messages from the public Contact page: read, mark read/unread, and reply when email is on.
        Route::get('/admin/contact', [ContactInboxController::class, 'index'])->name('admin.contact.index');
        Route::patch('/admin/contact/{contactMessage}', [ContactInboxController::class, 'update'])->middleware('throttle:60,1,admin.contact.update')->name('admin.contact.update');
        // Reply by email (ADR 0047 step 10): saved with the message, sent through Outbox.
        Route::post('/admin/contact/{contactMessage}/reply', [ContactInboxController::class, 'reply'])->middleware('throttle:10,10,admin.contact.reply')->name('admin.contact.reply');
        Route::get('/admin/changelog', [ChangelogController::class, 'index'])->name('admin.changelog.index');
        Route::post('/admin/changelog', [ChangelogController::class, 'store'])->name('admin.changelog.store');

        // Blind adjudication of the fraud eval (ADR 0011): build, publish, close, results.
        Route::prefix('admin/adjudication')->name('admin.adjudication.')->group(function () {
            Route::get('/', [AdjudicationController::class, 'index'])->name('index');
            Route::post('/', [AdjudicationController::class, 'store'])->name('store');
            Route::post('/cases', [AdjudicationController::class, 'addCase'])->name('cases.store');
            Route::delete('/cases/{adjudicationCase}', [AdjudicationController::class, 'removeCase'])->name('cases.destroy');
            Route::post('/publish', [AdjudicationController::class, 'publish'])->name('publish');
            Route::post('/close', [AdjudicationController::class, 'close'])->name('close');
        });
    });
});

// "Try it yourself" sandboxes (ADR 0045). 404 unless SANDBOX_ENABLED is true and PHP has SQLite.
// They run on the sandbox's own session (UseSandbox), never the live login's. The role bar,
// the checklist, Start over and Exit work only inside a live sandbox (sandbox:active).
Route::middleware('sandbox:enabled')->prefix('sandbox')->name('sandbox.')->group(function () {
    Route::get('/', [SandboxController::class, 'show'])->name('show');
    Route::post('/start', [SandboxController::class, 'start'])->middleware('throttle:20,1,sandbox.start')->name('start');
    Route::middleware('sandbox:active')->group(function () {
        Route::get('/home', [SandboxController::class, 'home'])->name('home');
        Route::post('/role', [SandboxController::class, 'role'])->middleware('throttle:60,1,sandbox.role')->name('role');
        // Which demo district to play in (ADR 0047 step 4): the same role, that district's login.
        Route::post('/district', [SandboxController::class, 'district'])->middleware('throttle:60,1,sandbox.district')->name('district');
        Route::post('/exit', [SandboxController::class, 'exit'])->middleware('throttle:30,1,sandbox.exit')->name('exit');
        // A new shop joins (ADR 0045 addendum): the sandbox's own Apply to join, saved in the sandbox file only.
        Route::get('/apply', [SandboxApplyController::class, 'create'])->name('apply');
        Route::post('/apply', [SandboxApplyController::class, 'store'])->middleware('throttle:5,10,sandbox.apply.store')->name('apply.store');
        // A new employer joins (ADR 0047 step 8): the sandbox's own employer sign-up, whatever EMPLOYER_SIGNUP_ENABLED says.
        Route::get('/employers/apply', [SandboxEmployerApplyController::class, 'create'])->name('employers.apply');
        Route::post('/employers/apply', [SandboxEmployerApplyController::class, 'store'])->middleware('throttle:5,10,sandbox.employers.apply.store')->name('employers.apply.store');
        Route::post('/employers/sign-in', [SandboxEmployerApplyController::class, 'signIn'])->middleware('throttle:10,1,sandbox.employers.sign-in')->name('employers.sign-in');
    });
});

// Design system reference. Returns 404 outside the local environment.
Route::get('/styleguide', StyleguideController::class)->name('styleguide');
