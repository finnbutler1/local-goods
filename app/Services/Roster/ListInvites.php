<?php

namespace App\Services\Roster;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\Email\InviteEmails;
use App\Services\Invitations\Invitations;
use App\Services\Sandbox\Sandbox;
use App\Support\EmailDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Invites for people added from a file (ADR 0061), 25 at a press. Each is the
 * ordinary invite, made by Invitations, which also clears the kept address.
 */
class ListInvites
{
    public const AT_ONCE = 25;

    public function __construct(private Invitations $invitations, private InviteEmails $emails) {}

    /** Works only while email is on, and never in a sandbox, which sends none. */
    public static function on(): bool
    {
        return EmailDelivery::active() && ! Sandbox::active();
    }

    public static function waiting(Employer $employer): HasMany|Builder
    {
        return $employer->employees()->whereNotNull('invite_email')->whereNull('user_id')->whereNull('left_at')->orderBy('id');
    }

    /**
     * @return array{sent: int, not_sent: int, refused: list<string>} not_sent: the invite is made, its email wasn't sent
     */
    public function sendNext(Employer $employer, User $by): array
    {
        $done = ['sent' => 0, 'not_sent' => 0, 'refused' => []];
        /** @var Employee $person */
        foreach (self::waiting($employer)->limit(self::AT_ONCE)->get() as $person) {
            try {
                $made = $this->invitations->create($by, $employer, Role::Employee, (string) $person->invite_email, $person);
            } catch (InvalidArgumentException $e) {
                $done['refused'][] = $person->publicLabel().': '.$e->getMessage();
                if (in_array($e->getMessage(), [Invitations::ALREADY_PENDING_PERSON, Invitations::ROSTER_ROW_TAKEN, Invitations::ALREADY_PENDING_EMAIL], true)) {
                    Employee::whereKey($person->id)->update(['invite_email' => null]);

                    continue;
                }
                break;   // too many open invites, or not allowed any more: the rest would say the same
            }
            $this->emails->send($made) === EmailSendStatus::Sent ? $done['sent']++ : $done['not_sent']++;
        }

        return $done;
    }
}
