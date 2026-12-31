<?php

namespace App\Enums;

/**
 * Every urgent problem (ADR 0055) and the fixed sentences about it. Emails and
 * the Alerts page say only these, with counts and times: never an error's own
 * message, a name, address, amount, Stripe id, key or card detail.
 */
enum AlertKind: string
{
    case PaymentsBlocked = 'payments_blocked';
    case DailyCheckFailed = 'daily_check_failed';
    case DailyCheckMissing = 'daily_check_missing';
    case LedgerCheckFailed = 'ledger_check_failed';
    case OpenShortfall = 'open_shortfall';
    case MoneyNeedsAPerson = 'money_needs_a_person';
    case ShopToConfirm = 'shop_to_confirm';
    case WebhookFailing = 'webhook_failing';
    case StripeMessageStuck = 'stripe_message_stuck';
    case FraudCheckDown = 'fraud_check_down';
    case DatabaseNotEncrypted = 'database_not_encrypted';
    case DatabaseLoginTooStrong = 'database_login_too_strong';
    case DiskFull = 'disk_full';
    case MemoryFull = 'memory_full';
    case AppError = 'app_error';
    case AdminTwoStepOff = 'admin_two_step_off';
    case AdminNewRecoveryCodes = 'admin_new_recovery_codes';
    case AdminAdded = 'admin_added';

    private const NOT_YOU = 'If not, change your password and log out your other devices on Your account, get new recovery codes, then look at the Audit Log.';

    public function title(): string
    {
        return match ($this) {
            self::PaymentsBlocked => 'Payments are blocked',
            self::DailyCheckFailed => 'The Daily Check found a problem',
            self::DailyCheckMissing => 'The Daily Check is missing',
            self::LedgerCheckFailed => 'A ledger check failed',
            self::OpenShortfall => 'There is an open shortfall',
            self::MoneyNeedsAPerson => 'A person must check something in Stripe',
            self::ShopToConfirm => 'A shop is waiting for your check',
            self::WebhookFailing => 'Messages from Stripe are failing',
            self::StripeMessageStuck => 'A message from Stripe can\'t be recorded',
            self::FraudCheckDown => 'The fraud check is down',
            self::DatabaseNotEncrypted => 'The database connection is not encrypted',
            self::DatabaseLoginTooStrong => 'The app is using a database login that can change tables',
            self::DiskFull => 'The server\'s disk is nearly full',
            self::MemoryFull => 'The server is short of memory',
            self::AppError => 'An app error keeps happening',
            self::AdminTwoStepOff => 'A platform admin\'s two-step sign-in was turned off',
            self::AdminNewRecoveryCodes => 'New recovery codes were made for a platform admin',
            self::AdminAdded => 'A new platform admin was added',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::PaymentsBlocked => 'Nobody can buy credits. A Stripe setting is missing or wrong on the server.',
            self::DailyCheckFailed => 'The ledger is not balanced, or it does not match Stripe.',
            self::DailyCheckMissing => 'No Daily Check has finished in more than 24 hours, so a money problem could go unseen.',
            self::LedgerCheckFailed => 'The newest check of the ledger found that it is not balanced.',
            self::OpenShortfall => 'Stripe took back money that the ledger could not take from anyone. That employer can\'t give out credits until it is settled.',
            self::MoneyNeedsAPerson => 'Stripe shows a refund, reversal or transfer that the app could not record or did not expect.',
            self::ShopToConfirm => 'Stripe can pay it. A new shop is not live until you confirm it. A shop that changed its name or address is not paid until you do.',
            self::WebhookFailing => 'The app is refusing or failing on messages from Stripe, so a paid purchase may not turn into credits.',
            self::StripeMessageStuck => 'One message from Stripe clashes with something already saved, so nothing in it was recorded. Stripe sends it again a few times, then stops. Other messages are not held up.',
            self::FraudCheckDown => 'The last three fraud checks did not finish. No money is at risk: every payment waits for a person.',
            self::DatabaseNotEncrypted => 'What the app and its database send each other could be read inside our network. Everything else works as usual.',
            self::DatabaseLoginTooStrong => 'It used the limited login before. Everything works, but a mistake or an attack in the app could now do more harm in the database.',
            self::DiskFull => 'When the disk is full, pages and uploads stop working.',
            self::MemoryFull => 'Memory has been nearly used up for at least 15 minutes. Pages may become slow or fail.',
            self::AppError => 'The same error has happened at least 5 times in 15 minutes.',
            self::AdminTwoStepOff => 'It was turned off on the account page, for a move to a new phone, or with the server\'s emergency command.',
            self::AdminNewRecoveryCodes => 'The old codes stopped working. The new ones can be used in place of a code from the phone.',
            self::AdminAdded => 'An account was given platform admin access, which opens everything, or was given it back.',
        };
    }

    public function whatToDo(): string
    {
        return match ($this) {
            self::PaymentsBlocked => 'open Admin Home. It names the setting. Fix it in the Beanstalk console.',
            self::DailyCheckFailed => 'open Reconciliation and Where the Money Is to see what differs. Change nothing in Stripe before you know why.',
            self::DailyCheckMissing => 'open Admin Home to see the last result. If the scheduler has stopped, restart the app server in Beanstalk.',
            self::LedgerCheckFailed => 'open Where the Money Is and read the failed check. Don\'t correct the ledger by hand.',
            self::OpenShortfall => 'open Stripe Changes, then Collect or Cover it.',
            self::MoneyNeedsAPerson => 'open Reconciliation and Stripe Changes, and look for a line that needs checking.',
            self::ShopToConfirm => 'open Shop Checks. It says what to compare in Stripe, and what to do if the name isn\'t there.',
            self::WebhookFailing => 'in Stripe, open Developers, then Webhooks, and look at the failed deliveries. Check that both signing secrets in Beanstalk match. Then send the failed ones again.',
            self::StripeMessageStuck => 'in Stripe, open Developers, then Webhooks, and find the failed delivery at this time. Then open Reconciliation to see what is missing. Once the cause is fixed, send the message again from Stripe.',
            self::FraudCheckDown => 'check the Anthropic account (credit, key and status page). Approve or deny waiting payments on Fraud Review.',
            self::DatabaseNotEncrypted => 'in the Beanstalk console, remove DB_TLS (it is "false" only for an emergency). Then look at Alerts: it says how the website is connected.',
            self::DatabaseLoginTooStrong => 'in the Beanstalk console, set DB_USERNAME to lg_app and DB_PASSWORD to its password, in one change. If you switched back on purpose, leave it until you know why that was needed.',
            self::DiskFull => 'in Beanstalk, request the full logs, then deploy again or replace the server to clear old files.',
            self::MemoryFull => 'restart the app server in Beanstalk. If it comes back, the server needs more memory.',
            self::AppError => 'open Alerts for where it happens, then find the time in the Beanstalk logs.',
            self::AdminTwoStepOff => 'nothing if this was you, but finish the setup on your new phone. '.self::NOT_YOU,
            self::AdminNewRecoveryCodes => 'nothing if this was you. '.self::NOT_YOU,
            self::AdminAdded => 'nothing if this was you. If not, open Accounts and remove that access. Then change your own password and look at the Audit Log.',
        };
    }

    /** The admin page to open. */
    public function routeName(): string
    {
        return match ($this) {
            self::PaymentsBlocked, self::DailyCheckMissing => 'admin.dashboard',
            self::DailyCheckFailed, self::MoneyNeedsAPerson, self::StripeMessageStuck => 'admin.reconciliation',
            self::LedgerCheckFailed => 'money',
            self::OpenShortfall => 'stripe-changes',
            self::ShopToConfirm => 'admin.shop-checks',
            self::FraudCheckDown => 'bid-admin.dashboard',
            self::AdminTwoStepOff, self::AdminNewRecoveryCodes, self::AdminAdded => 'admin.audit-log',
            self::WebhookFailing, self::DatabaseNotEncrypted, self::DatabaseLoginTooStrong, self::DiskFull, self::MemoryFull, self::AppError => 'admin.alerts',
        };
    }

    /** The fixed email's subject for this one alone. */
    public function fixedSubject(): string
    {
        return match ($this) {
            self::AppError => 'Stopped: a repeated app error',
            self::ShopToConfirm => 'Done: the shop that was waiting is confirmed',
            default => 'Fixed: '.lcfirst($this->title()),
        };
    }

    /** What "clear" means in the fixed email. */
    public function howFixed(): string
    {
        return match ($this) {
            self::DailyCheckFailed, self::MoneyNeedsAPerson => 'A later Daily Check found no problem. If it comes back, you will get a new email.',
            self::ShopToConfirm => 'You confirmed it, so nothing waits for you here.',
            self::StripeMessageStuck => 'That message has been recorded, or a later Daily Check read everything in Stripe and found nothing missing.',
            self::AppError => 'It has not happened for 30 minutes or more, but nobody may have fixed the cause. If it comes back, you will get a new email.',
            default => 'It has stayed clear for 30 minutes. If it comes back, you will get a new email.',
        };
    }

    /** Something that happened once (ADR 0056): one email, and nothing to fix, so no second one. */
    public function isNotice(): bool
    {
        return in_array($this, self::notices(), true);
    }

    /** @return list<self> */
    public static function notices(): array
    {
        return [self::AdminTwoStepOff, self::AdminNewRecoveryCodes, self::AdminAdded];
    }

    /** Money and outage problems are always emailed. Only repeated app errors have a daily limit. */
    public function countsTowardLimit(): bool
    {
        return $this === self::AppError;
    }
}
