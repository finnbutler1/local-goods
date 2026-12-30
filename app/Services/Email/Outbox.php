<?php

namespace App\Services\Email;

use App\Enums\EmailSendStatus;
use App\Mail\AlertEmail;
use App\Mail\LocalGoodsMail;
use App\Models\EmailSend;
use App\Models\User;
use App\Support\AlertAddress;
use App\Support\DemoLogins;
use App\Support\DemoMailGuard;
use App\Support\EmailDelivery;
use App\Support\EmailHash;
use App\Support\PlainEmail;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Throwable;

/**
 * The only place Local Goods sends email (ADR 0047 step 10).
 *
 * - Off (EmailDelivery::active() false: MAIL_MAILER isn't "ses", or a
 *   sandbox): nothing is sent or logged, and Mail is never touched, so the
 *   "log" mailer never writes a link with a token into the server log.
 * - Only after the database transaction commits: called inside one, it
 *   throws (outside production) or refuses and reports (production).
 * - Never to a demo or sandbox address, a shared demo login, a judge or a
 *   removed login. Optional email respects the person's opt-out.
 * - Never to anything but one plain address (PlainEmail), whoever saved it.
 * - One exception (ADR 0055): an alert to exactly the address in ALERT_EMAIL
 *   skips the login rules, because the site owner chose that address on the
 *   server. It is still refused on a demo or sandbox domain.
 * - A failed send never breaks the page: it is caught, logged without the
 *   address, and the caller still shows its copy-link fallback.
 *
 * One email_sends row per attempt (not when off): type, login or a hash of
 * the address, status. Never the address or the body.
 */
class Outbox
{
    public function send(LocalGoodsMail $mail, string $to, ?User $user = null, ?string $reference = null): EmailSendStatus
    {
        if (! EmailDelivery::active()) {
            return EmailSendStatus::Off;
        }

        $type = $mail->type();
        if ($this->insideTransaction()) {
            $problem = new LogicException('Email is sent only after the database transaction commits (Outbox, '.$type->value.').');
            if (! app()->isProduction()) {
                throw $problem;
            }
            report($problem);

            return EmailSendStatus::Failed;
        }

        $user ??= User::where('email', $to)->first();
        $status = match (true) {
            ! PlainEmail::is($to) => EmailSendStatus::Refused,
            // The last stop for ADR 0061, whatever asked for it: a link that opens the account never goes to a mailbox an old employer controls.
            $type->opensAccount() && $user !== null && $user->sign_in_email_untrusted_at !== null && strcasecmp($to, $user->email) === 0 => EmailSendStatus::Refused,
            self::isOwnersAlert($mail, $to) ? DemoMailGuard::isBlocked($to) : self::refuses($to, $user) => EmailSendStatus::Refused,
            ($category = $type->category()) !== null && EmailOptOuts::isOptedOut($to, $category) => EmailSendStatus::OptedOut,
            default => $this->deliver($mail, $to),
        };

        EmailSend::create([
            'type' => $type,
            'user_id' => $user?->id,
            'recipient_hash' => EmailHash::of($to),
            'reference' => $reference,
            'status' => $status,
            'created_at' => now(),
        ]);

        return $status;
    }

    /** Only an AlertEmail, only to that address: every other email to the same person follows refuses(). */
    private static function isOwnersAlert(LocalGoodsMail $mail, string $to): bool
    {
        return $mail instanceof AlertEmail && AlertAddress::is($to);
    }

    public static function refuses(string $to, ?User $user): bool
    {
        return DemoMailGuard::isBlocked($to)
            || DemoLogins::isSharedEmail($to)
            || ($user !== null && ($user->isReadOnly() || DemoLogins::isSharedLogin($user) || $user->revoked_at !== null));
    }

    private function deliver(LocalGoodsMail $mail, string $to): EmailSendStatus
    {
        try {
            Mail::to($to)->send($mail->forRecipient($to));

            return EmailSendStatus::Sent;
        } catch (Throwable $e) {
            // Never the address or SES's message (it can name the address): the error code only.
            Log::warning('Email not sent: the email service refused or failed.', ['type' => $mail->type()->value, 'error' => self::errorCode($e)]);

            return EmailSendStatus::Failed;
        }
    }

    private static function errorCode(Throwable $e): string
    {
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof AwsException && $at->getAwsErrorCode()) {
                return (string) $at->getAwsErrorCode();
            }
        }

        return class_basename($e);
    }

    /** Ignores the test suite's own wrapping transaction (RefreshDatabase). */
    private function insideTransaction(): bool
    {
        return app('db.transactions')->callbackApplicableTransactions()->isNotEmpty();
    }
}
