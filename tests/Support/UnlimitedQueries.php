<?php

namespace Tests\Support;

/**
 * Every query UnlimitedQueryScanTest finds with no limit it can see, and why
 * that is right. Grouped by reason: [why, [file => ["method | Model::steps"]]],
 * with " x 2" for one written twice. No line numbers, so moved code changes
 * nothing here.
 *
 * Before adding one, limit the query to the organization or person signed in.
 * Add it only if it really has to read more, under a reason that is true of it.
 */
final class UnlimitedQueries
{
    public const LIST = [
        [
            'Platform admin pages: Local Goods runs every organization, and the routes let nobody else in.',
            [
                'app/Http/Controllers/Admin/AccountController.php' => [
                    '__invoke | User::orderBy.when.with.get',
                    '__invoke | User::whereNotNull.count',
                ],
                'app/Http/Controllers/Admin/AuditLogController.php' => [
                    '__invoke | AdminAuditEvent::with.when.when.when.when.orderByDesc.simplePaginate.withQueryString',
                    '__invoke | AdminAuditEvent::whereNotNull.distinct.orderBy.pluck',
                    '__invoke | User::whereIn.get.keyBy',
                    '__invoke | District::pluck',
                ],
                'app/Http/Controllers/Admin/ContactInboxController.php' => [
                    'index | ContactMessage::query.with.when.latest.latest.get',
                    'index | ContactMessage::unread.count',
                ],
                'app/Http/Controllers/Admin/FeedbackInboxController.php' => [
                    'index | Feedback::with.when.when.when.when.when.latest.latest.get',
                    'index | Feedback::selectRaw.groupBy.get.keyBy',
                    'index | User::whereHas.orderBy.get',
                ],
                'app/Http/Controllers/Admin/InvitationController.php' => [
                    'index | Employer::orderBy.get',
                    'index | District::orderBy.orderBy.get',
                    'index | Merchant::approvedAndLive.with.orderBy.orderBy.get.reject.values',
                    'index | Invitation::open.with.orderBy.get',
                    'store | District::find',
                    'store | Merchant::find',
                    'store | Employer::find',
                ],
                'app/Http/Controllers/Admin/ReconciliationController.php' => [
                    'index | MerchantPayout::query.join.where.groupBy.selectRaw.get.keyBy',
                    'retry | Merchant::orderBy.get',
                ],
                'app/Http/Controllers/Admin/ReviewerController.php' => [
                    'index | User::reviewers.latest.latest.get',
                ],
                'app/Http/Controllers/Admin/ShopCheckController.php' => [
                    'index | Merchant::whereNotNull.orderBy.orderBy.get',
                    'index | MerchantStatusChange::with.where.latest.limit.get',
                ],
                'app/Http/Controllers/Admin/SignInMoveController.php' => [
                    'index | SignInEmailChange::byLocalGoods.with.latest.limit.get',
                ],
            ],
        ],
        [
            'Home, for a platform admin only: counts of new feedback and unread messages. A BID admin\'s Home never shows them.',
            [
                'app/Http/Controllers/Admin/HomeController.php' => [
                    '__invoke | Feedback::where.count',
                    '__invoke | ContactMessage::unread.count',
                ],
                'app/Support/RecentActivity.php' => [
                    'for | Feedback::latest.take.get.each',
                ],
                'resources/views/components/app-shell.blade.php' => [
                    'file | Feedback::where.count',
                ],
            ],
        ],
        [
            'The platform admin\'s list of districts to look at. Everyone else gets their own district only.',
            [
                'app/Http/Controllers/BidAdmin/EmployerApplicationController.php' => [
                    'index | District::where.first',
                    'index | District::with.orderBy.orderBy.get',
                ],
                'app/Http/Middleware/RememberPlatformDistrict.php' => [
                    'handle | District::where.first',
                ],
                'app/Support/CurrentOrganization.php' => [
                    'platformDistrict | District::find',
                ],
                'resources/views/components/viewing-district.blade.php' => [
                    'file | District::orderBy.orderBy.get',
                ],
            ],
        ],
        [
            'Limited with a when(): a BID admin\'s own district (CurrentOrganization::listDistrict, which refuses a BID admin without one), and every district for the platform admin.',
            [
                'app/Http/Controllers/BidAdmin/ApplicationController.php' => [
                    'index | MerchantApplication::with.when.when.orderByRaw.latest.get',
                ],
                'app/Http/Controllers/BidAdmin/BidAdminController.php' => [
                    '__invoke | Redemption::query.when',
                ],
                'app/Http/Controllers/BidAdmin/CorrectionsController.php' => [
                    'index | Correction::with.when',
                ],
                'app/Http/Controllers/BidAdmin/EmployerApplicationController.php' => [
                    'index | EmployerApplication::with.when.when.when.orderByRaw.latest.get',
                ],
                'app/Http/Controllers/BidAdmin/ShopController.php' => [
                    'index | Merchant::with.whereNotNull.when.when.orderByRaw.orderBy.orderBy.get',
                ],
                'app/Http/Controllers/Money/StripeChangesController.php' => [
                    'missing | StripeChange::whereKey.with.when.orderBy.get.map',
                    'owedAgain | MerchantPayout::stripe.where.when.with.orderBy.get.map.filter.values',
                    'done | StripeShortfallSettlement::with.when.latest.take.get.map',
                    'done | PayoutRepayment::with.whereNotNull.when.latest.take.get.map',
                    'done | StripeMovement::with.where.latest.take.get.map',
                ],
                'app/Services/BidImpactMetrics.php' => [
                    'for | Employer::query.when',
                    'for | Employee::query.when.count',
                    'for | Merchant::query.when.takingSales.count',
                ],
                'app/Support/RecentActivity.php' => [
                    'for | RedemptionDecision::query.when.latest.take.get.each',
                    'for | Correction::query.when.latest.take.get.each',
                    'for | MerchantApplicationEvent::query.when.latest.take.get.each',
                ],
                'app/Support/WaitingForAPerson.php' => [
                    'payments | Redemption::query.when.where',
                    'refunds | Correction::query.when.where',
                    'changes | MerchantChangeRequest::query.when.where',
                ],
            ],
        ],
        [
            'Limited in a step this scan can\'t read: by the owner the caller passes in, in a when(), a whereHas() or a nested where(). With no owner passed in, a money check is asking about everybody.',
            [
                'app/Http/Controllers/BidAdmin/PeopleController.php' => [
                    'pendingIn | Invitation::open.where',
                    'membersOf | OrganizationMembership::active.with.where.orderBy.orderBy.orderBy.get',
                ],
                'app/Http/Controllers/BidAdmin/ProgramFeeController.php' => [
                    'index | BidProgramFeePayment::where.first',
                ],
                'app/Http/Controllers/Employer/EmployerDashboardController.php' => [
                    'employerFeeState | CreditPurchase::where.exists',
                ],
                'app/Http/Controllers/Merchant/RedemptionsExportController.php' => [
                    '__invoke | CreditLedgerEntry::select.whereColumn.where.limit',
                ],
                'app/Models/CreditPurchase.php' => [
                    'takenInStripeCents | StripeMovement::whereIn.whereHas.sum',
                ],
                'app/Services/CompletedRefunds.php' => [
                    'rows | CreditLedgerEntry::query.where.join.join.join.when.when.when.when.select.toBase.get.map',
                ],
                'app/Services/CreditLedger.php' => [
                    'employerFeeFor | CreditPurchase::where.exists',
                    'afterLastLine | CreditLedgerEntry::where.max',
                ],
                'app/Services/Districts/PartnershipRevenueShare.php' => [
                    'platformLines | CreditLedgerEntry::query.where.where',
                ],
                'app/Services/Districts/PartnershipSettings.php' => [
                    'ensureNoOtherExclusive | Partnership::where.when.exists',
                ],
                'app/Services/Payments/CardPaymentChanges.php' => [
                    'goneCents | StripeMovement::whereIn.when.whereHas.sum',
                ],
                'app/Services/Payments/OpenShortfalls.php' => [
                    'byChange | table stripe_movements::table.join.whereIn',
                    'lines | table credit_ledger_entries::table.leftJoin.leftJoin.join',
                ],
                'app/Services/Payments/StripeFunding.php' => [
                    'waiting | MerchantPayout::where.when.orderBy',
                ],
                'app/Services/Reports/Measures.php' => [
                    'credits | table stripe_movements::table.whereIn.whereIn.sum',
                    'lines | table credit_ledger_entries::table.when.when',
                    'employers | table employers::table.where.select x 2',
                    'merchantLines | table merchants::table.where.select',
                    'spendingLines | table merchants::table.where.select',
                ],
                'app/Services/Reviews/PaymentDecisions.php' => [
                    'query | RedemptionDecision::query.where.when.whereHas.with',
                ],
                'app/Services/Reviews/ReviewReminders.php' => [
                    'withRole | User::whereIn.orderBy.get.reject.values.toBase',
                ],
                'app/Services/Solvency/DistrictFunds.php' => [
                    'for | table credit_ledger_entries::table.whereIn.groupBy.havingRaw.selectRaw',
                ],
                'app/Support/ReviewTimes.php' => [
                    'median | RedemptionDecision::query.whereIn.where.where.whereHas.with.orderBy.get.map',
                ],
            ],
        ],
        [
            'Reads or changes only rows whose numbers the same code has just read for one organization or person, or that the caller has already checked.',
            [
                'app/Models/CreditPurchase.php' => [
                    'cancelIfPending | CreditPurchase::whereKey.where.update',
                ],
                'app/Models/PayoutRepayment.php' => [
                    'markSent | PayoutRepayment::where.whereNull.update',
                ],
                'app/Services/Auth/SignInEmailChanges.php' => [
                    'openFor | SignInEmailChange::where.open.first',
                    'startWait | SignInEmailChange::find',
                    'startWait | SignInEmailChange::whereKey.whereNull.whereNull.update',
                    'open | SignInEmailChange::where.lockForUpdate.get.each',
                    'finish | SignInEmailChange::whereKey.lockForUpdate.firstOrFail',
                ],
                'app/Services/Corrections/CorrectionProcessor.php' => [
                    'actionFor | CorrectionAction::where.where.first',
                ],
                'app/Services/CreditLedger.php' => [
                    'allocateEach | Employee::whereKey.orderBy.lockForUpdate.get',
                ],
                'app/Services/Districts/DistrictRules.php' => [
                    'ensureRedeemable | District::find',
                ],
                'app/Services/EmployeeGroups.php' => [
                    'move | Employee::whereIn.update',
                ],
                'app/Services/Invitations/Invitations.php' => [
                    'revokeAllMadeBy | Invitation::where.open',
                    'ownerOf | User::find',
                ],
                'app/Services/Invitations/RosterRows.php' => [
                    'editableIds | Employee::whereIn.whereNull.pluck.all',
                ],
                'app/Services/Payments/MerchantPayouts.php' => [
                    'sendWaitingFor | Merchant::whereKey.orderBy.get',
                ],
                'app/Services/Payments/PayAgain.php' => [
                    'owedCents | MerchantPayout::whereIn.sum',
                    'decide | MerchantPayout::whereKey.lockForUpdate.firstOrFail',
                ],
                'app/Services/Payments/ShortfallSettlements.php' => [
                    'settle | Employer::whereKey.lockForUpdate.firstOrFail',
                ],
                'app/Services/Payments/StripeFunding.php' => [
                    'lockEmployer | Employer::whereKey.lockForUpdate.first',
                    'fundWaiting | MerchantPayout::whereKey.lockForUpdate.first',
                ],
                'app/Services/Reports/EmployerSpending.php' => [
                    '__construct | Employer::find',
                ],
                'app/Services/Reports/PaidToShops.php' => [
                    'paidSales | MerchantPayout::whereKey.get.keyBy',
                ],
                'app/Services/Roster/ListUpload.php' => [
                    'add | EmployeeGroup::findOrFail',
                ],
                'app/Support/ReviewTimes.php' => [
                    'decider | District::find',
                ],
            ],
        ],
        [
            'Reads only a time from the whole ledger, never a row: when the last line before a refund was written, so the refund shows in the right month.',
            [
                'app/Services/Reports/EmployerSpending.php' => [
                    'all | table credit_ledger_entries::table.where.max',
                ],
            ],
        ],
        [
            'Asks the database server only how this connection is encrypted, which login it uses and what that login may do. Reads no table.',
            [
                'app/Support/DatabaseEncryption.php' => [
                    'now | DB (raw)::selectOne',
                    'now | DB (raw)::scalar',
                ],
                'app/Support/DatabaseRights.php' => [
                    'have | DB (raw)::scalar',
                    'have | DB (raw)::select',
                ],
            ],
        ],
        [
            'What the signed-in employee picks to pay at: DistrictRules checks the shop inside the transaction. Their last payment\'s number is in their own session.',
            [
                'app/Http/Controllers/Employee/EmployeeWalletController.php' => [
                    'show | Redemption::with.find',
                    'redeem | Merchant::findOrFail',
                ],
                'app/Http/Controllers/Employee/PayCodeController.php' => [
                    'store | Merchant::findOrFail',
                ],
            ],
        ],
        [
            'A form sent twice (ADR 0052), found by the one-time key only its sender has.',
            [
                'app/Http/Controllers/Forms/CheckingController.php' => [
                    '__invoke | FormSubmission::whereKey.where.where.first',
                ],
                'app/Http/Controllers/Money/StripeChangesController.php' => [
                    'settle | StripeShortfallSettlement::where.doesntExist',
                ],
                'app/Services/Forms/FormSubmissions.php' => [
                    'once | FormSubmission::where.firstOrFail',
                    'claim | FormSubmission::where.first x 2',
                ],
                'app/Services/Forms/PublicForms.php' => [
                    'whyLost | FormSubmission::where.where.exists',
                ],
                'app/Services/Payments/PayAgain.php' => [
                    'sentBefore | PayoutRepayment::where.with.first',
                ],
                'app/Services/Payments/ShortfallSettlements.php' => [
                    'sentBefore | StripeShortfallSettlement::where.first',
                ],
            ],
        ],
        [
            'An order or pay code from the person\'s own form (ADR 0052). Only the browser session or login that sent the form gets this far (the form\'s owner); maySee() then asks only that they still act as an employee.',
            [
                'app/Services/Forms/FormResults.php' => [
                    'answer | Redemption::with.findOrFail',
                    'answer | PayCode::with.findOrFail',
                ],
            ],
        ],
        [
            'What the person\'s own form made (ADR 0052): the number comes from the saved form, never from the page, and maySee() asks who owns it.',
            [
                'app/Services/Forms/FormResults.php' => [
                    'answer | CreditPurchase::findOrFail',
                    'maySee | CreditAllocation::whereKey.value',
                    'maySee | CreditPurchase::whereKey.value',
                    'gift | CreditAllocation::with.whereKey.orderBy.get',
                    'monthly | CreditAllocation::whereKey.orderBy.get',
                ],
                'app/Services/Forms/RecordResults.php' => [
                    'show | MerchantApplication::findOrFail',
                    'show | PayrollCorrection::findOrFail',
                    'maySee | PayrollCorrection::whereKey.value',
                    'show | Employee::findOrFail',
                    'show | MerchantProduct::findOrFail',
                    'show | MerchantChangeRequest::findOrFail',
                    'show | ContactReply::findOrFail',
                    'show | MerchantReviewDecision::findOrFail',
                    'show | Correction::findOrFail',
                    'maySee | Employee::whereKey.value',
                    'maySee | EmployeeGroup::whereKey.value',
                    'maySee | Correction::whereKey.value x 2',
                    'maySee | MerchantProduct::whereKey.value',
                    'maySee | MerchantChangeRequest::whereKey.value',
                    'maySee | Invitation::whereKey.where.value',
                    'application | MerchantApplication::findOrFail',
                    'application | EmployerApplication::findOrFail',
                    'uploaded | Employee::findOrFail',
                    'uploaded | Employee::whereKey.whereNotNull.count',
                ],
            ],
        ],
        [
            'Before anyone is signed in: a private link or the session it opened, checked against a stored fingerprint, or the open districts anyone may choose from.',
            [
                'app/Http/Controllers/Districts/ApplyController.php' => [
                    'openDistricts | District::openToMerchantApplications.orderBy.get',
                    'declined | MerchantApplication::where.find',
                    'status | MerchantApplication::with.find',
                    'opened | MerchantApplication::find',
                ],
                'app/Http/Controllers/Employers/ApplyController.php' => [
                    'openDistricts | District::openToEmployerSignup.with.orderBy.get',
                    'status | EmployerApplication::with.find',
                    'setUpSignIn | EmployerApplication::find',
                ],
                'app/Http/Controllers/SandboxEmployerApplyController.php' => [
                    'mine | EmployerApplication::with.find',
                ],
                'app/Http/Controllers/SignInMoveController.php' => [
                    'current | SignInEmailChange::find',
                ],
                'app/Services/Applications/ApplicationPipeline.php' => [
                    'findByKey | $class::find',
                    'claim | $class::whereKey.where.update',
                    'isRepeat | $class::where.where.where.where.exists',
                ],
                'app/Services/Auth/SignInEmailChanges.php' => [
                    'forLink | SignInEmailChange::find',
                ],
                'app/Services/Invitations/Invitations.php' => [
                    'forLink | Invitation::find',
                    'fromSession | Invitation::find',
                ],
                'app/Services/ReviewerLinks.php' => [
                    'userFor | User::find',
                ],
            ],
        ],
        [
            'One address is one login everywhere, so a login is found by its address: to sign in, reset, accept an invite, move a sign-in or send an email.',
            [
                'app/Http/Controllers/InvitationAcceptController.php' => [
                    'accept | User::where.first',
                    'acceptLive | User::where.exists',
                    'acceptLive | User::where.firstOrFail',
                    'acceptInSandbox | User::where.first',
                    'acceptInSandbox | User::where.firstOrFail',
                ],
                'app/Providers/FortifyServiceProvider.php' => [
                    'boot | User::where.first',
                    'boot | User::where.value',
                ],
                'app/Services/Audit/RecordSignIns.php' => [
                    'subscribe | User::where.first',
                ],
                'app/Services/Auth/SignInEmail.php' => [
                    'forgetResetLinks | table {?}::table.where.delete',
                ],
                'app/Services/Auth/SignInEmailChanges.php' => [
                    'start | User::where.first',
                    'isTaken | User::whereKeyNot.where.exists',
                ],
                'app/Services/Districts/MerchantApplications.php' => [
                    'startOnboarding | User::where.exists',
                ],
                'app/Services/Email/EmailOptOuts.php' => [
                    'isOptedOut | EmailOptOut::where.where.exists',
                    'optedOutFor | EmailOptOut::where.orderBy.get.map.values.all',
                    'stopByHash | EmailOptOut::where.where.exists',
                    'start | EmailOptOut::where.where.delete',
                ],
                'app/Services/Email/Outbox.php' => [
                    'send | User::where.first',
                ],
                'app/Services/Invitations/Invitations.php' => [
                    'acceptOnce | User::where.exists',
                ],
            ],
        ],
        [
            'One Stripe account for everybody: the row is found by Stripe\'s own number or our token on it, and Stripe\'s signature or a platform admin comes first.',
            [
                'app/Services/Payments/BidProgramFees.php' => [
                    'request | BidProgramFeePayment::where.first',
                    'request | BidProgramFeePayment::where.firstOrFail',
                ],
                'app/Services/Payments/CardPaymentChanges.php' => [
                    'paymentOf | CreditPurchase::where.first x 2',
                    'paymentOf | BidProgramFeePayment::where.first x 2',
                    'one | StripeChange::where.first',
                    'waiting | StripeChange::whereIn.where.where.orderBy',
                ],
                'app/Services/Payments/RecordFromStripe.php' => [
                    'book | CreditPurchase::where.first',
                    'book | BidProgramFeePayment::where.first',
                    'book | MerchantPayout::where.first',
                    'newMoves | StripeMovement::whereIn.pluck.all',
                    'newMoves | StripeChange::where.where.exists',
                    'newReversals | StripeChange::whereIn.whereIn.pluck.all',
                ],
                'app/Services/Payments/StripeWebhookHandler.php' => [
                    'purchaseFor | CreditPurchase::where.first',
                    'bidFeeFor | BidProgramFeePayment::where.first',
                    'checkoutExpired | BidProgramFeePayment::where.first',
                    'checkoutExpired | CreditPurchase::where.first',
                    'accountUpdated | Merchant::where.first',
                ],
                'app/Services/Payments/TransferReversals.php' => [
                    'payoutFor | MerchantPayout::stripe.where.first',
                    'record | StripeChange::where.first',
                ],
            ],
        ],
        [
            'Money checks add up the whole ledger and the one Stripe balance: limited to one organization they could say all is well when it isn\'t.',
            [
                'app/Http/Controllers/Money/WhereTheMoneyIsController.php' => [
                    'page | StripeMovement::sum',
                ],
                'app/Services/Payments/AppRefundCheck.php' => [
                    'run | CorrectionAction::where.whereNotNull.with.orderBy.get',
                ],
                'app/Services/Payments/EarnedMoney.php' => [
                    'summary | CreditLedgerEntry::where.whereIn',
                    'summary | CreditLedgerEntry::where.where.pluck.unique',
                    'summary | Redemption::whereIn.orderBy.pluck',
                    'summary | CreditLedgerEntry::where.where x 3',
                    'summary | CreditLedgerEntry::whereIn.sum x 2',
                ],
                'app/Services/Payments/OperatingSweeps.php' => [
                    'stripeEarnedAvailable | CreditLedgerEntry::where.sum',
                    'sweepable | CreditLedgerEntry::where.sum',
                    'stripeEarnedUnswept | MerchantPayout::whereNotIn.whereNotNull.select',
                    'stripeEarnedUnswept | CreditPurchase::where.select',
                    'stripeEarnedUnswept | CreditLedgerEntry::where.where.sum',
                    'stripeEarnedUnswept | CreditLedgerEntry::whereIn.sum',
                    'stripeEarnedUnswept | CreditLedgerEntry::whereIn.whereIn.sum',
                    'destination | Merchant::where.exists',
                ],
                'app/Services/Payments/RefundCheck.php' => [
                    'run | CreditPurchase::where.with.orderBy.get.keyBy',
                    'run | BidProgramFeePayment::where.orderBy.get.keyBy',
                    'run | StripeMovement::whereHas.whereHas.sum',
                ],
                'app/Services/Payments/ReversalCheck.php' => [
                    'run | MerchantPayout::stripe.whereNotNull.with.orderBy.get',
                ],
                'app/Services/Payments/StripeReconciliation.php' => [
                    'report | Bid::orderBy.value',
                    'report | CreditPurchase::where.count',
                    'report | CreditPurchase::where.sum',
                    'report | MerchantPayout::where.count',
                    'report | MerchantPayout::where.sum',
                    'report | CorrectionAction::where.count',
                    'report | CorrectionAction::where.sum',
                    'report | MerchantPayout::stripe.where.with.get',
                    'report | CorrectionAction::whereIn.whereIn.get',
                    'compareDashboardPayments | CreditPurchase::whereNotNull.with.get.keyBy',
                    'compareDashboardPayments | BidProgramFeePayment::whereNotNull.get.keyBy',
                    'compareDashboardPayments | StripeChange::whereIn.withSum.get.keyBy',
                    'compareDashboardReversals | MerchantPayout::whereIn.with.get',
                    'compareDashboardReversals | StripeChange::whereIn.pluck',
                    'localTotals | CreditPurchase::where',
                    'localTotals | MerchantPayout::where',
                    'localTotals | MerchantPayout::whereIn',
                    'localTotals | CorrectionAction::where.where',
                    'localTotals | StripeMovement::whereIn.sum',
                    'localTotals | BidProgramFeePayment::where.sum',
                    'localTotals | BidProgramFeePayment::where.count',
                    'localTotals | CreditLedgerEntry::where.where.sum',
                    'compareBidProgramFees | BidProgramFeePayment::where.with.orderBy.get',
                    'compareBidProgramFees | BidProgramFeePayment::where.where.first',
                    'compareBidProgramFees | StripeChange::whereNotNull.where.pluck.all',
                    'compareMerchantFees | MerchantPayout::where.whereNotNull.with.get',
                    'compareMerchantFees | Redemption::where.sum',
                    'compareMerchantFees | Correction::where.where.sum',
                    'compareMerchantFees | CreditLedgerEntry::where.whereIn.sum',
                    'comparePurchases | CreditPurchase::where.get',
                    'comparePurchases | CreditPurchase::where.where.first',
                    'compareTransfers | MerchantPayout::whereIn.with.get',
                    'compareTransfers | MerchantPayout::stripe.with.where.first',
                    'sentSweepCents | CreditLedgerEntry::where.whereIn.sum',
                    'compareReversals | CorrectionAction::where.with.get',
                    'compareRefunds | CorrectionAction::where.with.get',
                    'ourPayment | CreditPurchase::where.orWhere.exists',
                    'ourTransfer | MerchantPayout::stripe.where.exists',
                    'ourRefund | CorrectionAction::where.orWhere.exists',
                ],
                'app/Services/Reports/AddingUp.php' => [
                    'problems | Employer::orderBy.pluck',
                    'problems | Merchant::orderBy.pluck',
                ],
                'app/Services/Solvency/SolvencyCheck.php' => [
                    'now | table credit_ledger_entries::table.groupBy.selectRaw.pluck.map',
                    'now | table credit_ledger_entries::table.whereNotNull.groupBy.havingRaw.selectRaw.get',
                    'now | table credit_ledger_entries::table.where.sum',
                    'now | table credit_ledger_entries::table.whereNotNull.whereIn.groupBy.havingRaw.selectRaw.pluck.map',
                    'now | table credit_ledger_entries::table.whereNotNull.whereIn.groupBy.selectRaw.pluck.map.filter',
                    'now | table credit_ledger_entries::table.join.where.whereIn.groupBy.selectRaw.pluck.map',
                    'now | table credit_ledger_entries::table.join.where.whereIn.sum x 2',
                    'history | table credit_purchases::table.where.pluck.all',
                    'history | table merchant_payouts::table.where.pluck.all',
                    'history | table credit_ledger_entries::table.orderBy.orderBy.select.cursor',
                    'recordsAgree | table credit_ledger_entries::table.whereIn.sum',
                    'recordsAgree | CreditPurchase::whereIn',
                    'recordsAgree | BidProgramFeePayment::where.sum',
                    'recordsAgree | MerchantPayout::whereIn.sum',
                    'recordsAgree | CorrectionAction::where.whereNotNull.whereHas.sum',
                    'sweepMismatches | table credit_ledger_entries::table.whereNotNull.whereIn.groupBy.selectRaw.pluck',
                    'reversedInStripe | table stripe_movements::table.join.where.whereNotNull.groupBy.selectRaw.pluck.map.all',
                    'reversalMismatches | table credit_ledger_entries::table.whereNotNull.whereIn.groupBy.selectRaw.get.keyBy',
                    'reversalMismatches | table merchant_payouts::table.where.orderBy.get',
                    'reversalMismatches | table stripe_changes::table.where.where.orderBy.get',
                    'stripePaymentMovements | table stripe_movements::table.whereIn.whereExists.pluck.map.all',
                    'stripeRefundMismatches | table stripe_movements::table.join.whereIn.whereNotExists.orderBy.get',
                    'stripeRefundMismatches | table stripe_changes::table.where.value',
                    'stripeRefundMismatches | table stripe_shortfall_settlements::table.leftJoin.groupBy.havingRaw.orderBy.get',
                    'stripeRefundMismatches | table stripe_changes::table.whereIn.where.orderBy.get',
                    'accountLabel | Merchant::find',
                    'accountLabel | Employee::find.publicLabel',
                    'accountLabel | Employer::find',
                    'refundActions | table credit_ledger_entries::table.where.get.mapWithKeys',
                    'refundActions | table correction_actions::table.when.whereNotNull.get.mapWithKeys.all',
                    'refundLineAmounts | table credit_ledger_entries::table.whereIn.orderBy.get.groupBy',
                ],
            ],
        ],
        [
            'Scheduled work for the whole platform: alerts and the daily summary (counts only), reminders (one district at a time), old codes and what is due to be deleted.',
            [
                'app/Services/Alerts/AlertProblems.php' => [
                    'shopsToConfirm | Merchant::whereNotNull.orderBy.get.mapWithKeys.all',
                    'fraudCheckDown | Redemption::where.latest.limit.pluck',
                    'accessWithoutALine | OrganizationMembership::where.with.orderBy.get',
                ],
                'app/Services/Alerts/DailySummary.php' => [
                    'smaller | Redemption::where.where.count',
                    'smaller | EmailSend::where.where.count',
                    'stuck | MerchantPayout::where.count',
                    'stuck | Correction::where.count',
                ],
                'app/Services/Memberships/MembershipRetention.php' => [
                    'touchedMoney | table {?}::table.where.exists',
                    'due | OrganizationMembership::whereNotNull.where.orderBy.get',
                ],
                'app/Services/Payroll/PayrollNumbers.php' => [
                    'clearOld | Employee::whereNotNull.where',
                ],
                'app/Services/PayCodes.php' => [
                    'issue | PayCode::where.where.exists',
                    'expireStale | PayCode::where.where.update',
                ],
                'app/Services/Reviews/ReviewReminders.php' => [
                    'send | District::orderBy.get',
                ],
                'app/Support/EmailCard.php' => [
                    'summary | EmailSend::where.selectRaw.groupBy.pluck',
                ],
            ],
        ],
        [
            'The audit log\'s own reads, for alerts and the platform admin.',
            [
                'app/Services/Audit/AuditLog.php' => [
                    'hasSince | AdminAuditEvent::where.when.where.where.exists',
                    'linesSince | AdminAuditEvent::where.where.orderBy.get',
                ],
            ],
        ],
        [
            'One shop applying twice is found in any district. A BID admin reads only that there is one elsewhere, never which.',
            [
                'app/Services/Districts/Checks/Duplicates.php' => [
                    'of | MerchantApplication::whereNotIn.where.orderBy.get',
                    'of | Merchant::whereNotIn.orderBy.get',
                    'of | User::where.first',
                    'itsOwn | MerchantApplication::whereKey.value',
                ],
            ],
        ],
        [
            'Decisions about the public list of candidate shops, which are nobody\'s records here.',
            [
                'app/Services/Eligibility/MerchantReviewQueue.php' => [
                    'items | MerchantReviewDecision::with.whereIn.latest.latest.get.groupBy',
                ],
            ],
        ],
        [
            'The person\'s own rows, by their login or their address.',
            [
                'resources/views/account/data.blade.php' => [
                    'file | Invitation::where.whereNotNull.with.orderBy.get',
                    'file | Invitation::where.open.orderBy.get',
                    'file | EmployerTermsAcceptance::with.where.orderBy.get',
                    'file | EmployerApplication::with.where.orderBy.get',
                ],
            ],
        ],
        [
            'The demo organizations, or a sandbox, where everything belongs to one visitor.',
            [
                'app/Http/Controllers/JudgeController.php' => [
                    'tour | Merchant::where.where.value',
                ],
                'app/Http/Controllers/SandboxController.php' => [
                    'signInAs | User::where.first',
                ],
                'app/Models/District.php' => [
                    'default | District::where.firstOrFail',
                ],
                'app/Services/DemoActivity/ActivityGenerator.php' => [
                    'sentTransfers | MerchantPayout::whereIn.count',
                    'topUp | DemoActivityAction::where.whereHas.exists',
                    'refundRequest | Correction::whereIn.count',
                    'sendOwedPayouts | MerchantPayout::where.distinct.pluck',
                    'sendOwedPayouts | Merchant::where.whereIn.get',
                ],
                'app/Services/DemoActivity/ActivityStatus.php' => [
                    'summary | DemoActivityAction::where.where.with.get.filter',
                    'summary | DemoActivityAction::with.latest.take.get',
                ],
                'app/Services/DemoResetter.php' => [
                    'realOrganizationsExist | table {?}::table.where.exists',
                    'reset | table merchants::table.whereNotNull.get.keyBy',
                    'reset | table organization_memberships::table.whereIn.delete',
                    'reset | table {?}::table.delete',
                    'reset | table merchants::table.where.update',
                ],
                'app/Services/Fraud/CollusionExample.php' => [
                    'run | Employee::whereIn.whereHas.orderBy.get.map.filter.sortByDesc.first',
                ],
                'app/Services/Payments/DemoMerchantStripeSetup.php' => [
                    'demoMerchants | Merchant::whereIn.orderBy.get.reject.values',
                ],
                'app/Services/Sandbox/SandboxDistricts.php' => [
                    'all | District::where.orderBy.get.sortBy.values',
                ],
                'app/Services/Sandbox/SandboxMerchant.php' => [
                    'pickable | Merchant::query.when.where.orderBy.orderBy.get',
                    'lastPaid | User::whereIn.pluck',
                    'employee | User::where.value',
                    'merchantUser | User::where.first',
                ],
                'app/Services/Sandbox/SandboxTemplateBuilder.php' => [
                    'addSandboxLogins | User::findOrFail',
                    'addSandboxLogins | table users::table.where.exists',
                    'addExampleGroups | User::where.firstOrFail',
                    'addSecondDistrict | User::findOrFail',
                    'addBuildings | User::findOrFail',
                    'chooseWhoCoversTheTax | table employers::table.where.select',
                    'ensureDemoOnly | table {?}::table.where.exists',
                ],
                'app/Support/CurrentOrganization.php' => [
                    'demoDistrict | District::where.where.first',
                ],
                'app/Support/HonestyLabels.php' => [
                    'demoFor | District::where.exists',
                ],
                'app/Support/RetiredDemoAccounts.php' => [
                    'cleanUp | User::whereIn.where.get',
                    'hasRecords | table redemptions::table.where.exists x 2',
                    'hasRecords | table credit_ledger_entries::table.where.exists',
                ],
                'resources/views/bid-admin/people.blade.php' => [
                    'file | Invitation::count',
                ],
                'resources/views/invitations/partials/form.blade.php' => [
                    'file | Invitation::count',
                ],
                'routes/console.php' => [
                    'file | table {?}::table.exists',
                    'file | Merchant::whereIn.count',
                    'file | Merchant::where.firstOrFail',
                ],
            ],
        ],
    ];
}
