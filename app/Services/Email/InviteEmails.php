<?php

namespace App\Services\Email;

use App\Enums\EmailSendStatus;
use App\Mail\InviteEmail;
use App\Models\Invitation;

/**
 * Emails an invite link right after it was made (ADR 0047 step 10): called
 * once the invite's transaction has committed. The copy link stays on the
 * page whatever happens here.
 */
class InviteEmails
{
    public function __construct(private Outbox $outbox) {}

    /** @param  array{invitation: Invitation, link: string, email_link?: ?string}  $made */
    public function send(array $made): EmailSendStatus
    {
        $invitation = $made['invitation'];
        $link = $made['email_link'] ?? null;
        if ($link === null) {
            return EmailSendStatus::Off;   // made while email was off: no proof, nothing to send
        }

        return $this->outbox->send(new InviteEmail(
            organizationName: (string) $invitation->organizationName(),
            roleLabel: $invitation->role->label(),
            link: $link,
            until: $invitation->expires_at->timezone('America/New_York')->format('F j, Y \a\t g:i A'),
        ), $invitation->email);
    }

    /** The line under the copy link: null when email is off (the page reads as before). */
    public static function line(EmailSendStatus $status, string $email): ?string
    {
        return match ($status) {
            EmailSendStatus::Sent => 'We also emailed this link to '.$email.'.',
            EmailSendStatus::Off => null,
            default => 'We couldn\'t email this link ('.lcfirst(str_replace('Not sent: ', '', $status->label())).'). Send it yourself.',
        };
    }
}
