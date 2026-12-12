<?php

namespace App\Services\Invitations;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only place invitations change (ADR 0047 §4, step 6): make one, revoke
 * one, swap it for a new link, find it from a link, and accept it.
 *
 * The token is 48 random characters. Only its SHA-256 is stored, compared
 * with hash_equals, and cleared once the invite is used or revoked. The
 * link is /invite#<id>.<token>: the token sits after the #, so it never
 * reaches a server log or a query string; the page posts it. Never log it.
 *
 * Lock order: the employer first (create), then the invitation, the
 * membership and the roster row (accept), as the rest of the app does.
 */
class Invitations
{
    public const LINK_PATTERN = '/^(\d{1,12})\.([A-Za-z0-9]{48})$/';

    public const TOO_MANY = 'This employer already has %d pending invites. Revoke some before making more.';

    public const ALREADY_PENDING_EMAIL = 'There is already a pending invite for this email. Use New link on it instead.';

    public const ALREADY_PENDING_PERSON = 'There is already a pending invite for this person. Use New link on it instead.';

    public const PICK_ROSTER_ROW = 'Choose who on your roster this invite is for.';

    public const ROSTER_ROW_TAKEN = 'This person already has a login. Invite the email they signed up with.';

    public const NO_ROSTER_ROW_FOR_ADMIN = 'An HR admin invite is not for a roster row.';

    public const DEMO_EMAIL = "That's one of the shared demo logins. Use another email.";

    public const SANDBOX_EMAIL = 'In Try it yourself, invites go to made-up addresses ending in @sandbox.invalid.';

    public const LIVE_SANDBOX_EMAIL = "Addresses ending in @sandbox.invalid only work in Try it yourself.";

    public const NOT_OPEN = 'That invite was already used, revoked or has expired.';

    public const ALREADY_HAS_WALLET = 'This account already has a wallet with another employer, so it can\'t take this employee invite.';

    /**
     * @return array{invitation: Invitation, link: string}
     *
     * @throws InvalidArgumentException with the plain reason
     */
    public function create(User $by, Employer $employer, Role $role, string $email, ?Employee $employee = null): array
    {
        return DB::transaction(function () use ($by, $employer, $role, $email, $employee) {
            Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();

            return $this->make($by, $employer, $role, $email, $employee);
        });
    }

    /** Revokes an open invite (Pending invites → Revoke). */
    public function revoke(Invitation $invitation, User $by): Invitation
    {
        return DB::transaction(function () use ($invitation, $by) {
            $this->refuseUnlessAllowed($by, $invitation);
            $row = Invitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if (! $row->isOpen()) {
                throw new InvalidArgumentException(self::NOT_OPEN);
            }
            $row->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'token_hash' => null])->save();

            return $row;
        });
    }

    /**
     * "New link": the old link stops working and a fresh one, for the same
     * email, role and roster row, is made in the same transaction.
     *
     * @return array{invitation: Invitation, link: string}
     */
    public function newLink(Invitation $invitation, User $by): array
    {
        return DB::transaction(function () use ($invitation, $by) {
            $employer = Employer::whereKey($invitation->organization_id)->lockForUpdate()->firstOrFail();
            $old = $this->revoke($invitation, $by);

            return $this->make($by, $employer, $old->role, $old->email, $old->employee_id ? Employee::find($old->employee_id) : null);
        });
    }

    /** Revokes every open invite $user made for $employer (their HR admin access was removed). */
    public function revokeAllMadeBy(User $user, int $employerId, User $by): int
    {
        return Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
            ->where('organization_id', $employerId)->where('invited_by_user_id', $user->id)->open()
            ->update(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'token_hash' => null, 'updated_at' => now()]);
    }

    /** The open invitation a link points at, or null for every kind of miss. */
    public function forLink(string $link): ?Invitation
    {
        if (preg_match(self::LINK_PATTERN, trim($link), $parts) !== 1) {
            return null;
        }
        $invitation = Invitation::find((int) $parts[1]);
        if ($invitation === null || $invitation->token_hash === null
            || ! hash_equals($invitation->token_hash, self::hashToken($parts[2])) || ! $invitation->isOpen()) {
            return null;
        }

        return $invitation;
    }

    /** What the session keeps between opening the link and accepting it: never the token. */
    public static function sessionFingerprint(Invitation $invitation): string
    {
        return hash('sha256', 'session|'.$invitation->token_hash);
    }

    /** The open invitation the session holds, if its fingerprint still matches. */
    public function fromSession(mixed $held): ?Invitation
    {
        if (! is_array($held) || ! is_numeric($held['id'] ?? null) || ! is_string($held['fingerprint'] ?? null)) {
            return null;
        }
        $invitation = Invitation::find((int) $held['id']);
        if ($invitation === null || $invitation->token_hash === null || ! $invitation->isOpen()
            || ! hash_equals(self::sessionFingerprint($invitation), $held['fingerprint'])) {
            return null;
        }

        return $invitation;
    }

    /**
     * Uses the invite, once. With $user null a new account is made from
     * $newAccount (name, password; the email is the invite's). Single use is
     * a conditional UPDATE: of two accepts at once, one changes the row and
     * the other changes nothing and gets InvitationNotValid.
     *
     * A membership that had been removed is revived; its removal (when, by
     * whom, why) is copied onto this invitation first, so it is never lost.
     *
     * @param  array{name: string, password: string}|null  $newAccount
     *
     * @throws InvitationNotValid
     */
    public function accept(Invitation $invitation, ?User $user, ?array $newAccount = null): OrganizationMembership
    {
        try {
            return $this->acceptOnce($invitation, $user, $newAccount);
        } catch (UniqueConstraintViolationException) {
            // Two accepts making the same new account at once: the second waits, then hits the unique email.
            throw new InvitationNotValid;
        }
    }

    /** @param  array{name: string, password: string}|null  $newAccount */
    private function acceptOnce(Invitation $invitation, ?User $user, ?array $newAccount): OrganizationMembership
    {
        return DB::transaction(function () use ($invitation, $user, $newAccount) {
            if ($user === null) {
                if ($newAccount === null || User::where('email', $invitation->email)->exists()) {
                    throw new InvitationNotValid;
                }
                $user = User::forceCreate([
                    'name' => trim($newAccount['name']),
                    'email' => $invitation->email,
                    'password' => $newAccount['password'],
                    'role' => $invitation->role,
                ]);
            } elseif (strtolower($user->email) !== $invitation->email || $user->isReadOnly() || $user->revoked_at !== null) {
                throw new InvitationNotValid;
            }

            $used = Invitation::whereKey($invitation->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')->whereNotNull('token_hash')
                ->where('expires_at', '>', now())
                ->update(['accepted_at' => now(), 'accepted_by_user_id' => $user->id, 'token_hash' => null, 'updated_at' => now()]);
            if ($used !== 1) {
                throw new InvitationNotValid;
            }
            $invitation->refresh();

            if (Employer::whereKey($invitation->organization_id)->lockForUpdate()->doesntExist()) {
                throw new InvitationNotValid;
            }

            $membership = $this->membershipFor($invitation, $user);

            if ($invitation->role === Role::Employee) {
                $this->linkRosterRow($invitation, $user);
            }

            return $membership;
        });
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{invitation: Invitation, link: string} */
    private function make(User $by, Employer $employer, Role $role, string $email, ?Employee $employee): array
    {
        if ($reason = InvitationRules::refusal($by, $employer, $role)) {
            throw new InvalidArgumentException($reason);
        }
        $email = strtolower(trim($email));
        $this->checkEmail($email);

        $open = Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
            ->where('organization_id', $employer->id)->open();
        $max = (int) config('invitations.max_open', 200);
        if ((clone $open)->count() >= $max) {
            throw new InvalidArgumentException(sprintf(self::TOO_MANY, $max));
        }
        if ((clone $open)->where('email', $email)->where('role', $role->value)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_PENDING_EMAIL);
        }

        if ($role === Role::Employee) {
            $this->checkRosterRow($employer, $employee, $email, $open);
        } elseif ($employee !== null) {
            throw new InvalidArgumentException(self::NO_ROSTER_ROW_FOR_ADMIN);
        }

        $token = Str::random(48);
        $invitation = Invitation::forceCreate([
            'token_hash' => self::hashToken($token),
            'organization_type' => OrganizationMembership::TYPE_EMPLOYER,
            'organization_id' => $employer->id,
            'role' => $role,
            'email' => $email,
            'employee_id' => $role === Role::Employee ? $employee->id : null,
            'invited_by_user_id' => $by->id,
            'expires_at' => now()->addDays((int) config('invitations.days', 7)),
        ]);

        return ['invitation' => $invitation, 'link' => route('invite').'#'.$invitation->id.'.'.$token];
    }

    private function checkEmail(string $email): void
    {
        if (DemoLogins::isSharedEmail($email)) {
            throw new InvalidArgumentException(self::DEMO_EMAIL);
        }
        $sandboxAddress = str_ends_with($email, '@'.config('sandbox.email_domain', 'sandbox.invalid'));
        if (Sandbox::active() && ! $sandboxAddress) {
            throw new InvalidArgumentException(self::SANDBOX_EMAIL);
        }
        if (! Sandbox::active() && $sandboxAddress) {
            throw new InvalidArgumentException(self::LIVE_SANDBOX_EMAIL);
        }
    }

    private function checkRosterRow(Employer $employer, ?Employee $employee, string $email, $open): void
    {
        if ($employee === null || $employee->employer_id !== $employer->id) {
            throw new InvalidArgumentException(self::PICK_ROSTER_ROW);
        }
        $row = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
        if ($row->user_id !== null) {
            $linked = User::find($row->user_id);
            $stillHasAccess = OrganizationMembership::matching($row->user_id, OrganizationMembership::TYPE_EMPLOYER, $employer->id, Role::Employee->value)->active()->exists();
            if ($stillHasAccess || $linked === null || strtolower($linked->email) !== $email) {
                throw new InvalidArgumentException(self::ROSTER_ROW_TAKEN);
            }
        }
        if ((clone $open)->where('employee_id', $row->id)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_PENDING_PERSON);
        }
    }

    private function refuseUnlessAllowed(User $by, Invitation $invitation): void
    {
        $employer = Employer::find($invitation->organization_id);
        if ($employer === null || ($reason = InvitationRules::refusal($by, $employer))) {
            throw new InvalidArgumentException($reason ?? InvitationRules::NOT_ALLOWED);
        }
    }

    private function membershipFor(Invitation $invitation, User $user): OrganizationMembership
    {
        $existing = OrganizationMembership::matching($user->id, $invitation->organization_type, $invitation->organization_id, $invitation->role->value)
            ->lockForUpdate()->first();

        if ($existing === null) {
            return OrganizationMembership::create([
                'user_id' => $user->id,
                'organization_type' => $invitation->organization_type,
                'organization_id' => $invitation->organization_id,
                'role' => $invitation->role,
                'created_by_user_id' => $invitation->invited_by_user_id,
                'invitation_id' => $invitation->id,
            ]);
        }

        if (! $existing->isActive()) {
            // Keep the removal this invite reverses, then restore the row.
            $invitation->forceFill([
                'restored_membership_id' => $existing->id,
                'previous_revoked_at' => $existing->revoked_at,
                'previous_revoked_by_user_id' => $existing->revoked_by_user_id,
                'previous_revoke_reason' => $existing->revoke_reason,
            ])->save();
            $existing->forceFill([
                'revoked_at' => null,
                'revoked_by_user_id' => null,
                'revoke_reason' => null,
                'invitation_id' => $invitation->id,
                'created_by_user_id' => $invitation->invited_by_user_id,
            ])->save();
        }
        app(CurrentOrganization::class)->forget();

        return $existing;
    }

    private function linkRosterRow(Invitation $invitation, User $user): void
    {
        $row = $invitation->employee_id ? Employee::whereKey($invitation->employee_id)->lockForUpdate()->first() : null;
        if ($row === null || $row->employer_id !== $invitation->organization_id
            || ($row->user_id !== null && $row->user_id !== $user->id)) {
            throw new InvitationNotValid;
        }
        if (Employee::where('user_id', $user->id)->whereKeyNot($row->id)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_HAS_WALLET);
        }
        if ($row->user_id === null) {
            $row->forceFill(['user_id' => $user->id])->save();
        }
    }
}
