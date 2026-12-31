<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\AdjudicationCase;
use App\Models\AdjudicationSet;
use App\Models\ContactMessage;
use App\Models\Correction;
use App\Models\CreditPurchase;
use App\Models\District;
use App\Models\Employee;
use App\Models\EmployerApplication;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantPayout;
use App\Models\OrganizationMembership;
use App\Models\PayrollCorrection;
use App\Models\Redemption;
use App\Models\SignInEmailChange;
use App\Models\StripeChange;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use App\Services\Payroll\PayrollPeriod;

/**
 * Every action that asks "are you sure?" first, with its wording. Views pass
 * the result to <x-confirm>; controllers call ->unconfirmed($request) on the
 * same object (see Confirmation). Keys are what the `confirmed` field must say.
 */
final class Confirmations
{
    public const CANCEL_PURCHASE = 'cancel-purchase';

    public const CANCEL_HELD_PAYMENT = 'cancel-held-payment';

    public const DENY_HELD_PAYMENT = 'deny-held-payment';

    public const DECLINE_APPLICATION = 'decline-application';

    public const REJECT_CORRECTION = 'reject-correction';

    public const CLOSE_CORRECTION = 'close-correction';

    public const TURN_OFF_TWO_STEP = 'turn-off-two-step';

    public const APPROVE_CORRECTION = 'approve-correction';

    public const SWEEP = 'sweep';

    public const CHANGE_MERCHANT_FEE = 'change-merchant-fee';

    public const INVITE_BID_ADMIN = 'invite-bid-admin';

    public const REMOVE_ADJUDICATION_CASE = 'remove-adjudication-case';

    public const PUBLISH_ADJUDICATION = 'publish-adjudication';

    public const CLOSE_VOTING = 'close-voting';

    public const RESET_DEMO = 'reset-demo';

    public const NEW_REVIEWER_LINK = 'new-reviewer-link';

    public const REVOKE_REVIEWER = 'revoke-reviewer';

    public const START_SANDBOX_OVER = 'start-sandbox-over';

    public const EXIT_SANDBOX = 'exit-sandbox';

    public const STOP_RECEIVING_CREDITS = 'stop-receiving-credits';

    public const REMOVE_MEMBERSHIP = 'remove-membership';

    public const COLLECT_SHORTFALL = 'collect-shortfall';

    public const COVER_SHORTFALL = 'cover-shortfall';

    public const PAY_AGAIN = 'pay-again';

    public const CONFIRM_SHOP = 'confirm-shop';

    public const SUSPEND_SHOP = 'suspend-shop';

    public const REOPEN_SHOP = 'reopen-shop';

    public const PAUSE_PAYOUTS = 'pause-payouts';

    public const RESUME_PAYOUTS = 'resume-payouts';

    public const CLOSE_SHOP = 'close-shop';

    public const RECORD_FROM_STRIPE = 'record-from-stripe';

    public const REVOKE_INVITATION = 'revoke-invitation';

    public const NEW_INVITATION_LINK = 'new-invitation-link';

    public const REMOVE_ROSTER_ROW = 'remove-roster-row';

    public const EMPLOYEE_LEFT = 'employee-left';

    public const CANCEL_PAYROLL_CORRECTION = 'cancel-payroll-correction';

    public const SHARE_FORMER_NUMBER = 'share-former-number';

    public const FINISH_SIGN_IN_MOVE = 'finish-sign-in-move';

    public const APPROVE_EMPLOYER_APPLICATION = 'approve-employer-application';

    public const DECLINE_EMPLOYER_APPLICATION = 'decline-employer-application';

    public const REPLY_TO_CONTACT = 'reply-to-contact';

    private const CANT_UNDO = "This can't be undone.";

    public static function cancelPurchase(CreditPurchase $purchase): Confirmation
    {
        return new Confirmation(
            self::CANCEL_PURCHASE,
            "Cancel purchase {$purchase->reference}?",
            "Cancel purchase {$purchase->reference} for ".Money::format($purchase->totalCents()).'? Nothing has been charged, and to buy credits you would start a new purchase. '.self::CANT_UNDO,
            'Cancel purchase',
            $purchase->id,
        );
    }

    public static function cancelPayrollCorrection(PayrollCorrection $correction): Confirmation
    {
        return new Confirmation(
            self::CANCEL_PAYROLL_CORRECTION,
            'Cancel this correction?',
            'Cancel "'.PayrollPeriod::detail($correction).'"? It stays in the list, and a new line dated today says it was cancelled. Files you already handed over don\'t change, so tell payroll if they used it. '.self::CANT_UNDO,
            'Cancel the correction',
            $correction->id,
        );
    }

    /** Says only that a former employee has it, never who. */
    public static function shareFormerNumber(Employee $employee): Confirmation
    {
        return new Confirmation(
            self::SHARE_FORMER_NUMBER,
            'A former employee has this number',
            'A former employee has this number. Use it for '.$employee->publicLabel().' too? That is right if they are the same person, back with a new record.',
            'Use this number',
            $employee->id,
        );
    }

    public static function cancelHeldPayment(Redemption $redemption): Confirmation
    {
        $redemption->loadMissing('employee');

        return new Confirmation(
            self::CANCEL_HELD_PAYMENT,
            'Cancel this payment?',
            'Cancel the '.Money::format($redemption->amount_cents)." payment from {$redemption->employee->initials()}? The credits go back to the customer, who will need to pay another way. ".self::CANT_UNDO,
            'Cancel payment',
            $redemption->id,
        );
    }

    public static function denyHeldPayment(Redemption $redemption): Confirmation
    {
        $redemption->loadMissing('merchant');

        return new Confirmation(
            self::DENY_HELD_PAYMENT,
            'Deny this payment?',
            'Deny '.Money::format($redemption->amount_cents)." at {$redemption->merchant->name}? No money goes to the merchant, ever, and the credit goes where you chose above. ".self::CANT_UNDO,
            'Deny payment',
            $redemption->id,
        );
    }

    public static function declineApplication(MerchantApplication $application): Confirmation
    {
        return new Confirmation(
            self::DECLINE_APPLICATION,
            "Decline {$application->business_name}?",
            "Decline the application from {$application->business_name}? The shop sees your reason, and the application can't be reopened. ".self::CANT_UNDO,
            'Decline application',
            $application->id,
        );
    }

    public static function approveCorrection(Correction $correction): Confirmation
    {
        return (new Confirmation(
            self::APPROVE_CORRECTION,
            "Approve correction #{$correction->id}?",
            "Approve correction #{$correction->id} ({$correction->typeLabel()}, {$correction->amountLabel()}), for what you chose above? The money goes back as shown, and the person who asked sees your reason. ".self::CANT_UNDO,
            'Approve correction',
            $correction->id,
        ))->withPassword();
    }

    public static function rejectCorrection(Correction $correction): Confirmation
    {
        return new Confirmation(
            self::REJECT_CORRECTION,
            "Reject correction #{$correction->id}?",
            "Reject correction #{$correction->id} ({$correction->typeLabel()}, {$correction->amountLabel()})? No money moves, and the person who asked sees your reason. ".self::CANT_UNDO,
            'Reject correction',
            $correction->id,
        );
    }

    public static function closeCorrection(Correction $correction): Confirmation
    {
        return new Confirmation(
            self::CLOSE_CORRECTION,
            "Close correction #{$correction->id}?",
            "Close correction #{$correction->id} ({$correction->typeLabel()}, {$correction->amountLabel()}) without a refund? Any credits held for it are released, and the person who asked sees your reason. ".self::CANT_UNDO,
            'Close correction',
            $correction->id,
        );
    }

    public static function turnOffTwoStep(): Confirmation
    {
        return new Confirmation(
            self::TURN_OFF_TWO_STEP,
            'Turn off two-step sign-in?',
            'Turn off two-step sign-in? You will sign in with your password alone, and your authenticator app and recovery codes stop working for this account. You can set it up again later, from the start.',
            'Turn off two-step sign-in',
        );
    }

    /** Its form is a review already; this is the page when the password is missing or wrong. */
    public static function sweep(int $cents): Confirmation
    {
        $amount = Money::format($cents);

        return (new Confirmation(self::SWEEP, "Sweep {$amount}?", "Move {$amount} from the customer funds account to Local Goods Operating? ".self::CANT_UNDO, 'Confirm the sweep'))->withPassword();
    }

    /** Its form is a review already; this is the page when the password is missing or wrong. */
    public static function changeMerchantFee(MerchantFee $new): Confirmation
    {
        return (new Confirmation(self::CHANGE_MERCHANT_FEE, 'Change the Local Goods fee?', 'Change the Local Goods fee to '.($new->isNone() ? 'none' : $new->label()).' for new redemptions?', 'Confirm the change'))->withPassword();
    }

    /** Asked in the invite form itself; this is the page when the password is missing or wrong. */
    public static function inviteBidAdmin(?District $district = null): Confirmation
    {
        return (new Confirmation(self::INVITE_BID_ADMIN, 'Invite a BID admin?', 'Make an invite link for a BID admin'.($district ? ' of '.$district->name : '').'? Whoever accepts it sees and acts for that district.', 'Make BID admin invite link'))->withPassword();
    }

    /** The platform admin's removals of staff ask for the password; an employer's or BID's own don't, nor a merchant's or employee's login. */
    private static function removesStaffAsPlatformAdmin(OrganizationMembership $membership): bool
    {
        return in_array($membership->role, RequiredTwoStep::ROLES, true) && request()->user()?->hasRole(Role::PlatformAdmin) === true;
    }

    public static function removeAdjudicationCase(AdjudicationCase $case): Confirmation
    {
        return new Confirmation(
            self::REMOVE_ADJUDICATION_CASE,
            "Remove {$case->case_id}?",
            "Remove {$case->case_id} from this draft? To bring it back you would add it again by its id.",
            'Remove case',
            $case->id,
        );
    }

    public static function publishAdjudication(AdjudicationSet $draft): Confirmation
    {
        return new Confirmation(
            self::PUBLISH_ADJUDICATION,
            "Publish version {$draft->version}?",
            "Publish version {$draft->version}? Its cases are locked once published; changing them needs a new version. ".self::CANT_UNDO,
            'Publish and lock',
        );
    }

    public static function closeVoting(): Confirmation
    {
        return new Confirmation(
            self::CLOSE_VOTING,
            'Close voting?',
            'Close voting? Nobody can vote after this, and every vote and reason appears on /eval without names. '.self::CANT_UNDO,
            'Close voting',
        );
    }

    public static function resetDemo(): Confirmation
    {
        return new Confirmation(
            self::RESET_DEMO,
            'Reset the demo?',
            'Reset the demo? This removes every redemption made since the last deploy and restores the seeded data. '.self::CANT_UNDO,
            'Reset demo',
        );
    }

    public static function newReviewerLink(User $reviewer): Confirmation
    {
        if ($reviewer->isRevoked()) {
            $who = $reviewer->isPublicReviewer() ? 'public judge access' : $reviewer->adminLabel();

            return (new Confirmation(
                self::NEW_REVIEWER_LINK,
                "Restore {$who}?",
                "Restore {$who} with a new link? Old links stay switched off; only the new link works.",
                'Restore with a new link',
                $reviewer->id,
            ))->withPassword($reviewer->isPublicReviewer());
        }

        return $reviewer->isPublicReviewer()
            ? (new Confirmation(
                self::NEW_REVIEWER_LINK,
                'Make a new public link?',
                'Make a new public link? The current one, including the link in the README, stops working at once. '.self::CANT_UNDO,
                'Make a new public link',
                $reviewer->id,
            ))->withPassword()
            : new Confirmation(
                self::NEW_REVIEWER_LINK,
                "Make a new link for {$reviewer->adminLabel()}?",
                "Make a new link for {$reviewer->adminLabel()}? Their current link stops working at once, and any open session ends. ".self::CANT_UNDO,
                'Make a new link',
                $reviewer->id,
            );
    }

    public static function revokeReviewer(User $reviewer): Confirmation
    {
        return $reviewer->isPublicReviewer()
            ? new Confirmation(
                self::REVOKE_REVIEWER,
                'Switch off public judge access?',
                'Switch off public judge access? The README link stops working and open sessions end. Restoring it makes a new link.',
                'Switch off',
                $reviewer->id,
            )
            : new Confirmation(
                self::REVOKE_REVIEWER,
                "Revoke {$reviewer->adminLabel()}?",
                "Revoke {$reviewer->adminLabel()}? Their link stops working and any open session ends. Restoring them makes a new link.",
                'Revoke access',
                $reviewer->id,
            );
    }

    public static function removeMembership(OrganizationMembership $membership): Confirmation
    {
        $who = $membership->user?->adminLabel() ?? 'this login';
        $what = $membership->roleLabel().' at '.$membership->organizationName();

        return (new Confirmation(
            self::REMOVE_MEMBERSHIP,
            "Remove {$who}'s access as {$what}?",
            "Remove {$who}'s access as {$what}? It ends on their next page; with no other access they are signed out. They see your reason on What We Store About You. ".self::CANT_UNDO,
            'Remove access',
            $membership->id,
        ))->withPassword(self::removesStaffAsPlatformAdmin($membership));
    }

    /**
     * An HR admin removing someone in their own employer (ADR 0047 step 6),
     * or a BID admin in their own district (step 7).
     * $who is how the page names them (initials, never an employee's name).
     */
    public static function removeEmployerAccess(OrganizationMembership $membership, string $who): Confirmation
    {
        $what = $membership->roleLabel().' at '.$membership->organizationName();
        $money = $membership->role === Role::Employee
            ? ' They won\'t be able to reach credits you already gave them. If they '.($membership->employer()?->isBuilding() ? 'moved out, use "Moved out"' : 'left their job, use "They\'ve left"').' instead: they keep their wallet.'
            : '';

        return (new Confirmation(
            self::REMOVE_MEMBERSHIP,
            "Remove {$who}'s access as {$what}?",
            "Remove {$who}'s access as {$what}? It ends on their next page; with no other access they are signed out.{$money} They see your reason on What We Store About You. Inviting them again restores it.",
            'Remove access',
            $membership->id,
        ))->withPassword(self::removesStaffAsPlatformAdmin($membership));
    }

    /** Replying from the contact inbox emails the sender at once (ADR 0047 step 10). */
    public static function replyToContact(ContactMessage $message): Confirmation
    {
        return new Confirmation(
            self::REPLY_TO_CONTACT,
            "Send this reply to {$message->name}?",
            "Send this reply to {$message->name} at {$message->email}? It is emailed at once from Local Goods, with replies going to ".config('mail.local_goods_reply_to').'. '.self::CANT_UNDO,
            'Send reply',
            $message->id,
        );
    }

    public static function revokeInvitation(Invitation $invitation): Confirmation
    {
        return new Confirmation(
            self::REVOKE_INVITATION,
            "Revoke the invite for {$invitation->email}?",
            "Revoke the invite for {$invitation->email}? The link stops working at once. You can make a new invite later.",
            'Revoke invite',
            $invitation->id,
        );
    }

    public static function newInvitationLink(Invitation $invitation): Confirmation
    {
        return (new Confirmation(
            self::NEW_INVITATION_LINK,
            "Make a new link for {$invitation->email}?",
            "Make a new invite link for {$invitation->email}? The old link stops working at once, and the new one works for ".(int) config('invitations.days', 7).' days.',
            'Make a new link',
            $invitation->id,
        ))->withPassword($invitation->role === Role::BidAdmin);
    }

    public static function approveEmployerApplication(EmployerApplication $application): Confirmation
    {
        return new Confirmation(
            self::APPROVE_EMPLOYER_APPLICATION,
            "Approve {$application->organization_name}?",
            "Approve {$application->organization_name} for the {$application->district->name}? This creates the employer and an HR admin invite for {$application->contact_email}. "
                .'Nothing can be bought or given until an HR admin accepts the employer terms. '.self::CANT_UNDO,
            'Approve and create the employer',
            $application->id,
        );
    }

    public static function declineEmployerApplication(EmployerApplication $application): Confirmation
    {
        return new Confirmation(
            self::DECLINE_EMPLOYER_APPLICATION,
            "Decline {$application->organization_name}?",
            "Decline the application from {$application->organization_name}? They see your reason, nothing is created, and the application can't be reopened. ".self::CANT_UNDO,
            'Decline application',
            $application->id,
        );
    }

    public static function removeRosterRow(Employee $employee): Confirmation
    {
        $who = $employee->publicLabel();
        $list = $employee->employer?->isBuilding() ? 'list' : 'roster';

        return new Confirmation(
            self::REMOVE_ROSTER_ROW,
            "Remove {$who} from the {$list}?",
            "Remove {$who} from the {$list}? They have no login, invite or credits yet, so nothing else changes. ".self::CANT_UNDO,
            $list === 'list' ? 'Remove from the list' : 'Remove from roster',
            $employee->id,
        );
    }

    /** The last step of a move by Local Goods (ADR 0061): it hands over a wallet, so it asks for the password. */
    public static function finishSignInMove(SignInEmailChange $change): Confirmation
    {
        return (new Confirmation(
            self::FINISH_SIGN_IN_MOVE,
            'Move this sign-in?',
            'Move the sign-in of '.($change->user->employee?->publicLabel() ?? 'this person').' to the new address? Whoever reads that mailbox can then open the wallet and spend the credits in it. The old address and password stop working.',
            'Move the sign-in',
            $change->id,
        ))->withPassword();
    }

    /** Someone left their job (ADR 0061). HR is never told whether they have credits left. */
    public static function employeeLeft(Employee $employee): Confirmation
    {
        $who = $employee->publicLabel();
        if ($employee->employer?->isBuilding()) {
            return new Confirmation(
                self::EMPLOYEE_LEFT,
                "Has {$who} moved out?",
                "Mark {$who} as moved out? They get no new credits from you. Credits you already gave them stay theirs to spend, and past gifts stay in your reports. "
                    .($employee->user_id === null ? 'They never signed in, so any open invite stops working and they can\'t be invited while they are marked as moved out.' : 'They can still sign in, and we email them what stays theirs.')
                    .' If it\'s a mistake, press "Moved back".',
                'Moved out',
                $employee->id,
            );
        }

        return new Confirmation(
            self::EMPLOYEE_LEFT,
            "Has {$who} left?",
            "Mark {$who} as left? They get no new credits from you. Credits you already gave them stay theirs to spend, and past gifts stay in your reports. "
                .($employee->user_id === null ? 'They never signed in, so any open invite stops working and they can\'t be invited while they are marked as left.' : 'They can still sign in, and we email them what stays theirs.')
                .' If it\'s a mistake, press "They\'re back".',
            'They\'ve left',
            $employee->id,
        );
    }

    public static function startSandboxOver(): Confirmation
    {
        return new Confirmation(
            self::START_SANDBOX_OVER,
            'Start over?',
            'Start over with a fresh copy of the demo? Everything you did in this sandbox is deleted. '.self::CANT_UNDO,
            'Start over',
        );
    }

    public static function exitSandbox(): Confirmation
    {
        return new Confirmation(
            self::EXIT_SANDBOX,
            'Exit and delete this sandbox?',
            'Exit and delete this sandbox? Everything you did in it is deleted. You can start a new one from the Try it yourself page.',
            'Exit and delete',
        );
    }

    /** Collect or Cover on Stripe Changes (ADR 0051). */
    public static function settleShortfall(StripeChange $change, string $method, int $cents): Confirmation
    {
        $amount = Money::format($cents);
        $what = $change->creditPurchase?->reference ?? 'the BID program fee';
        $from = $change->creditPurchase?->employer->name ?? 'the payer';

        $confirmation = $method === StripeShortfallSettlement::COLLECT
            ? new Confirmation(self::COLLECT_SHORTFALL, "Collect {$amount}?",
                "Collect {$amount} from {$from}? It comes off their unspent credits for {$what}. Credits their team already has are not touched, and no money moves in Stripe. ".self::CANT_UNDO,
                "Collect {$amount}", $change->id)
            : new Confirmation(self::COVER_SHORTFALL, "Cover {$amount}?",
                "Cover {$amount} for {$what}? Local Goods pays it from fees it has earned, and {$from} owes nothing for it. No money moves in Stripe. ".self::CANT_UNDO,
                "Cover {$amount}", $change->id);

        return $confirmation->withPassword();
    }

    public static function payAgain(MerchantPayout $payout, int $cents): Confirmation
    {
        $amount = Money::format($cents);

        return (new Confirmation(self::PAY_AGAIN, "Pay {$amount} again?",
            "Pay {$payout->merchant->name} {$amount} again? A new transfer goes to them in Stripe (test mode). The one that was reversed stays as it is. ".self::CANT_UNDO,
            "Pay {$amount}", $payout->id))->withPassword();
    }

    /** The person's check before a shop goes live, or before a changed one is paid again (ADR 0058). */
    public static function confirmShop(Merchant $merchant): Confirmation
    {
        $live = $merchant->isApprovedAndLive();

        return (new Confirmation(self::CONFIRM_SHOP, "Confirm {$merchant->name}?",
            $live ? "Confirm {$merchant->name}? Its payouts start again, and what it is owed is sent through Stripe (test mode)."
                : "Confirm {$merchant->name}? It goes live at once, and employees can spend credits there.",
            $live ? 'Confirm this shop' : 'Confirm and go live', $merchant->id))->withPassword();
    }

    public static function suspendShop(Merchant $merchant): Confirmation
    {
        return (new Confirmation(self::SUSPEND_SHOP, "Suspend {$merchant->name}?",
            "Suspend {$merchant->name}? Employees can't spend credits there from this moment, and its open pay codes stop. What it has already earned is still owed and still paid. You can open it again.",
            'Suspend this shop', $merchant->id))->withPassword();
    }

    public static function reopenShop(Merchant $merchant): Confirmation
    {
        return (new Confirmation(self::REOPEN_SHOP, "Open {$merchant->name} again?", "Open {$merchant->name} again? Employees can spend credits there at once.", 'Open it again', $merchant->id))->withPassword();
    }

    public static function pausePayouts(Merchant $merchant): Confirmation
    {
        return (new Confirmation(self::PAUSE_PAYOUTS, "Pause payouts to {$merchant->name}?",
            "Pause payouts to {$merchant->name}? Nothing is sent to its Stripe account until you start them again. Everything it earns stays written down as owed.", 'Pause payouts', $merchant->id))->withPassword();
    }

    public static function resumePayouts(Merchant $merchant): Confirmation
    {
        return (new Confirmation(self::RESUME_PAYOUTS, "Start payouts to {$merchant->name} again?",
            "Start payouts to {$merchant->name} again? What it is owed is sent through Stripe (test mode) now.", 'Start payouts again', $merchant->id))->withPassword();
    }

    public static function closeShop(Merchant $merchant): Confirmation
    {
        return (new Confirmation(self::CLOSE_SHOP, "Close {$merchant->name} for good?",
            "Close {$merchant->name} for good? Employees can't spend credits there from this moment. What it has already earned is still owed and still paid. If it comes back, or has a new owner, it applies as a new shop. ".self::CANT_UNDO,
            'Close this shop', $merchant->id))->withPassword();
    }

    /** @param  string  $shown  each Stripe id and amount the page showed (RecordFromStripe::groups) */
    public static function recordFromStripe(string $stripeId, string $shown): Confirmation
    {
        $amounts = collect(explode(',', $shown))->map(fn ($part) => Money::format(abs((int) str($part)->after('=')->toString())))->implode(' and ');

        return new Confirmation(self::RECORD_FROM_STRIPE, "Record {$amounts} from Stripe?",
            "Record {$amounts} for {$stripeId}? This has already happened in Stripe: the ledger is only brought up to date, and nothing is sent. ".self::CANT_UNDO,
            "Record {$amounts}", $stripeId);
    }

    /** Undone by "Start receiving credits again", so it doesn't say it can't be undone (ADR 0046). */
    public static function stopReceivingCredits(string $giver = 'employer'): Confirmation
    {
        return new Confirmation(
            self::STOP_RECEIVING_CREDITS,
            'Stop receiving credits?',
            "Stop receiving credits? Your {$giver} won't be able to give you any. Credits already in your wallet stay yours and you can still spend them. Credits have no expiry date today. The rule for real money isn't decided. You can start receiving credits again at any time.",
            'Stop receiving credits',
        );
    }
}
