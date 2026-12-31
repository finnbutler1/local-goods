<?php

namespace App\Services\Invitations;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Employers\EmployerApplications;
use App\Services\Payroll\PayrollNumbers;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\EmailDelivery;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only place invitations change (ADR 0047 §4, steps 6 and 7): make one, revoke
 * one, swap it for a new link, find it from a link, and accept it.
 *
 * The token is 48 random characters. Only its SHA-256 is stored, compared
 * with hash_equals, and cleared once the invite is used or revoked. The
 * link is /invite#<id>.<token>: the token sits after the #, so it never
 * reaches a server log or a query string; the page posts it. Never log it.
 *
 * An invite is for an employer (employee, HR admin), a merchant (its one
 * login) or a district (BID admin); InvitationRules says who may make which.
 *
 * Lock order: the organization first (create), then the invitation, the
 * organization, the membership and the roster row or merchant (accept), as
 * the rest of the app does (employer before employee).
 */
class Invitations
{
    /** <id>.<token>, plus .<proof> on the emailed link only (ADR 0047 step 10). */
    public const LINK_PATTERN = '/^(\d{1,12})\.([A-Za-z0-9]{48})(?:\.([A-Za-z0-9]{32}))?$/';

    public const TOO_MANY = 'This organization already has %d pending invites. Revoke some before making more.';

    public const ALREADY_PENDING_EMAIL = 'There is already a pending invite for this email. Use New link on it instead.';

    public const ALREADY_PENDING_PERSON = 'There is already a pending invite for this person. Use New link on it instead.';

    public const PICK_ROSTER_ROW = 'Choose who on your roster this invite is for.';

    public const ROSTER_ROW_TAKEN = 'This person already has a login with access.';

    /** HR would choose the address, and so could take the wallet (ADR 0061). */
    public const LEFT_WITHOUT_LOGIN = "This person left before they ever signed in, so they can't be invited now. If that is a mistake, press They're back first.";

    public const NO_ROSTER_ROW_FOR_ADMIN = 'An HR admin invite is not for a roster row.';

    public const DEMO_EMAIL = "That's one of the shared demo logins. Use another email.";

    public const SANDBOX_EMAIL = 'In Try it yourself, invites go to made-up addresses ending in @sandbox.invalid.';

    public const LIVE_SANDBOX_EMAIL = 'Addresses ending in @sandbox.invalid only work in Try it yourself.';

    public const NOT_OPEN = 'That invite was already used, revoked or has expired.';

    public const ALREADY_HAS_WALLET = 'This account already has a wallet with another employer, so it can\'t take this employee invite.';

    public const ALREADY_PENDING_SHOP = 'There is already a pending invite for this shop. Use New link on it instead.';

    public const SHOP_HAS_LOGIN = 'This shop already has a login. Remove its access first, then invite the new person.';

    public const ALREADY_RUNS_A_SHOP = 'This account already runs another shop, so it can\'t take this merchant invite.';

    /**
     * @param  ?Closure(Invitation): void  $whenMade  runs last, inside the transaction that saves it (ADR 0052)
     * @return array{invitation: Invitation, link: string, email_link: ?string}
     *
     * @throws InvalidArgumentException with the plain reason
     */
    public function create(User $by, Employer|Merchant|District $organization, Role $role, string $email, ?Employee $employee = null, ?Closure $whenMade = null): array
    {
        return DB::transaction(function () use ($by, $organization, $role, $email, $employee, $whenMade) {
            $locked = $organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();

            $made = $this->make($by, $locked, $role, $email, $employee);
            $whenMade && $whenMade($made['invitation']);

            return $made;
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
            $row->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'token_hash' => null, 'email_proof_hash' => null])->save();
            AuditLog::record(AuditAction::InviteRevoked, $by, $row, self::auditDetails($row));

            return $row;
        });
    }

    /**
     * "New link": the old link stops working and a fresh one, for the same
     * email, role and roster row, is made in the same transaction.
     *
     * @return array{invitation: Invitation, link: string, email_link: ?string}
     */
    public function newLink(Invitation $invitation, User $by, ?Closure $whenMade = null): array
    {
        return DB::transaction(function () use ($invitation, $by, $whenMade) {
            $class = Invitation::MODEL_OF_TYPE[$invitation->organization_type] ?? throw new InvalidArgumentException(InvitationRules::NOT_ALLOWED);
            $organization = $class::whereKey($invitation->organization_id)->lockForUpdate()->firstOrFail();
            $old = $this->revoke($invitation, $by);

            $made = $this->make($by, $organization, $old->role, $old->email, $old->employee_id ? Employee::find($old->employee_id) : null, replaces: $old->id);
            $whenMade && $whenMade($made['invitation']);

            return $made;
        });
    }

    /**
     * Revokes every open invite $user made with the access $removed gave
     * them: an HR admin's for that employer; a BID admin's for the
     * district's employers and merchants.
     */
    public function revokeAllMadeBy(User $user, OrganizationMembership $removed, User $by): int
    {
        $query = Invitation::where('invited_by_user_id', $user->id)->open();
        if ($removed->role === Role::EmployerAdmin) {
            $query->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('organization_id', $removed->organization_id);
        } elseif ($removed->role === Role::BidAdmin) {
            $district = $removed->organization_id;
            $query->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
                    ->whereIn('organization_id', Employer::inDistrict($district)->select('id')))
                ->orWhere(fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_MERCHANT)
                    ->whereIn('organization_id', Merchant::inDistrict($district)->select('id'))));
        } else {
            return 0;
        }

        return $query->update(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'token_hash' => null, 'email_proof_hash' => null, 'updated_at' => now()]);
    }

    /** Every open invite for this person at their employer: they left, or their access was removed (ADR 0061). */
    public function revokeAllFor(Employee $employee, User $by): int
    {
        return Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('organization_id', $employee->employer_id)
            ->where('employee_id', $employee->id)->open()
            ->update(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'token_hash' => null, 'email_proof_hash' => null, 'updated_at' => now()]);
    }

    /**
     * The login an employee invite is for, when that wallet already has one
     * (their access was removed). Only it can accept, whatever address the
     * invite was sent to; null for every other invite.
     */
    public static function ownerOf(Invitation $invitation): ?User
    {
        $id = $invitation->role === Role::Employee ? Employee::whereKey($invitation->employee_id)->value('user_id') : null;

        return $id === null ? null : User::find($id);
    }

    /** May this login use the invite: the wallet's own login if it has one, else the invited address. */
    public static function isFor(Invitation $invitation, User $user): bool
    {
        $owner = self::ownerOf($invitation);

        return $owner !== null ? $owner->is($user) : strtolower($user->email) === $invitation->email;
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

    /**
     * True when $link is the emailed link (ADR 0047 step 10): its third part
     * matches the proof only the email carried, so whoever opened it can read
     * that inbox. The copy link (two parts) never proves anything.
     */
    public function proofMatches(Invitation $invitation, string $link): bool
    {
        if (preg_match(self::LINK_PATTERN, trim($link), $parts) !== 1 || ($parts[3] ?? '') === '' || $invitation->email_proof_hash === null) {
            return false;
        }

        return hash_equals($invitation->email_proof_hash, self::hashToken($parts[3]));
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
     * A new account made here must confirm its email before it can buy,
     * give, invite or accept terms (ADR 0047 step 10), unless $emailProved:
     * the invite was opened from the emailed link. Sandbox logins never have
     * to. An existing account's address is marked confirmed only when proved.
     *
     * @param  array{name: string, password: string}|null  $newAccount
     *
     * @throws InvitationNotValid
     */
    public function accept(Invitation $invitation, ?User $user, ?array $newAccount = null, bool $emailProved = false): OrganizationMembership
    {
        try {
            return $this->acceptOnce($invitation, $user, $newAccount, $emailProved);
        } catch (UniqueConstraintViolationException) {
            // Two accepts making the same new account at once: the second waits, then hits the unique email.
            throw new InvitationNotValid;
        }
    }

    /** @param  array{name: string, password: string}|null  $newAccount */
    private function acceptOnce(Invitation $invitation, ?User $user, ?array $newAccount, bool $emailProved): OrganizationMembership
    {
        return DB::transaction(function () use ($invitation, $user, $newAccount, $emailProved) {
            if ($user === null) {
                if ($newAccount === null || self::ownerOf($invitation) !== null || User::where('email', $invitation->email)->exists()) {
                    throw new InvitationNotValid;
                }
                $user = User::forceCreate([
                    'name' => trim($newAccount['name']),
                    'email' => $invitation->email,
                    'password' => $newAccount['password'],
                    'email_verification_required' => ! Sandbox::active(),
                    'email_verified_at' => $emailProved ? now() : null,
                ]);
            } elseif (! self::isFor($invitation, $user) || $user->isReadOnly() || $user->revoked_at !== null) {
                throw new InvitationNotValid;
            } elseif ($emailProved && strtolower($user->email) === $invitation->email && $user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $used = Invitation::whereKey($invitation->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')->whereNotNull('token_hash')
                ->where('expires_at', '>', now())
                ->update(['accepted_at' => now(), 'accepted_by_user_id' => $user->id, 'token_hash' => null, 'email_proof_hash' => null, 'updated_at' => now()]);
            if ($used !== 1) {
                throw new InvitationNotValid;
            }
            $invitation->refresh();

            $class = Invitation::MODEL_OF_TYPE[$invitation->organization_type] ?? null;
            if ($class === null || $class::whereKey($invitation->organization_id)->lockForUpdate()->doesntExist()) {
                throw new InvitationNotValid;
            }

            // A shared demo login only ever opens the demo (ADR 0056): it can't have two-step sign-in.
            if (! Sandbox::active() && DemoLogins::isSharedEmail($invitation->email) && $class::whereKey($invitation->organization_id)->value('is_demo') != true) {
                throw new InvitationNotValid;
            }

            $membership = $this->membershipFor($invitation, $user);

            if ($invitation->role === Role::Employee) {
                $this->linkRosterRow($invitation, $user);
            } elseif ($invitation->role === Role::Merchant) {
                $this->linkMerchant($invitation, $user);
            } elseif ($invitation->role === Role::EmployerAdmin) {
                EmployerApplications::adminSetUp($invitation, $user);   // a signed-up employer's first HR admin: application → active
            }

            AuditLog::record(AuditAction::InviteUsed, $user, $invitation, self::auditDetails($invitation));

            return $membership;
        });
    }

    /** @return array<string, int|string|null> never the address, name or link */
    private static function auditDetails(Invitation $invitation): array
    {
        return ['role' => $invitation->role->value, 'organization_type' => $invitation->organization_type, 'organization_id' => $invitation->organization_id];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * "Set up your sign-in" on an approved employer application's status
     * page (ADR 0047 step 8): the open HR admin invite for the contact email
     * is revoked and a fresh one made, in one transaction. The status token
     * is the authority here, so InvitationRules is not asked again (the
     * approving reviewer stays the inviter); every email check still runs.
     *
     * @return array{invitation: Invitation, link: string, email_link: ?string}
     */
    public function reissueForApplication(EmployerApplication $application): array
    {
        return DB::transaction(function () use ($application) {
            $employer = Employer::whereKey($application->employer_id)->lockForUpdate()->first() ?? throw new InvitationNotValid;
            $email = strtolower(trim($application->contact_email));
            $open = Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
                ->where('organization_id', $employer->id)->where('role', Role::EmployerAdmin->value)->where('email', $email)->open();
            $inviter = $application->invitation?->invitedBy;
            $replaces = (clone $open)->max('id');
            $open->update(['revoked_at' => now(), 'revoked_by_user_id' => null, 'token_hash' => null, 'email_proof_hash' => null, 'updated_at' => now()]);

            return $this->make($inviter, $employer, Role::EmployerAdmin, $email, null, checkRules: false, replaces: $replaces, madeBy: AdminAuditEvent::VISITOR);
        });
    }

    /**
     * link: the copy link shown to the inviter. email_link: the same plus a
     * proof only the email carries (ADR 0047 step 10), made only while email
     * is on; only its SHA-256 is kept, cleared with the token.
     *
     * @return array{invitation: Invitation, link: string, email_link: ?string}
     */
    private function make(?User $by, Model $organization, Role $role, string $email, ?Employee $employee, bool $checkRules = true, ?int $replaces = null, ?string $madeBy = null): array
    {
        if ($checkRules && ($by === null || ($reason = InvitationRules::refusal($by, $organization, $role)))) {
            throw new InvalidArgumentException($reason ?? InvitationRules::NOT_ALLOWED);
        }
        $email = strtolower(trim($email));
        if ($reason = self::emailRefusal($email)) {
            throw new InvalidArgumentException($reason);
        }

        $type = Invitation::typeOf($organization);
        $open = Invitation::where('organization_type', $type)
            ->where('organization_id', $organization->id)->open();
        $max = (int) config('invitations.max_open', 200);
        if ((clone $open)->count() >= $max) {
            throw new InvalidArgumentException(sprintf(self::TOO_MANY, $max));
        }
        if ((clone $open)->where('email', $email)->where('role', $role->value)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_PENDING_EMAIL);
        }

        if ($role === Role::Employee) {
            $this->checkRosterRow($organization, $employee, $email, $open);
        } elseif ($employee !== null) {
            throw new InvalidArgumentException(self::NO_ROSTER_ROW_FOR_ADMIN);
        }
        if ($organization instanceof Merchant) {
            if ((clone $open)->exists()) {
                throw new InvalidArgumentException(self::ALREADY_PENDING_SHOP);
            }
            if ($organization->hasActiveLogin()) {
                throw new InvalidArgumentException(self::SHOP_HAS_LOGIN);
            }
        }

        $token = Str::random(48);
        $proof = EmailDelivery::active() ? Str::random(32) : null;
        $invitation = Invitation::forceCreate([
            'token_hash' => self::hashToken($token),
            'email_proof_hash' => $proof === null ? null : self::hashToken($proof),
            'organization_type' => $type,
            'organization_id' => $organization->id,
            'role' => $role,
            'email' => $email,
            'employee_id' => $role === Role::Employee ? $employee->id : null,
            'invited_by_user_id' => $by?->id,
            'expires_at' => now()->addDays((int) config('invitations.days', 7)),
        ]);

        if ($invitation->employee_id !== null) {
            // The address from an uploaded list has done its work (ADR 0061).
            Employee::whereKey($invitation->employee_id)->whereNotNull('invite_email')->update(['invite_email' => null]);
        }

        AuditLog::record(AuditAction::InviteMade, $madeBy ?? $by, $invitation, self::auditDetails($invitation) + ['replaces_invite' => $replaces]);

        $link = route('invite').'#'.$invitation->id.'.'.$token;

        return ['invitation' => $invitation, 'link' => $link, 'email_link' => $proof === null ? null : $link.'.'.$proof];
    }

    /** Why an address can't be invited here, or null. */
    public static function emailRefusal(string $email): ?string
    {
        $sandboxAddress = str_ends_with($email, '@'.config('sandbox.email_domain', 'sandbox.invalid'));

        return match (true) {
            DemoLogins::isSharedEmail($email) => self::DEMO_EMAIL,
            Sandbox::active() && ! $sandboxAddress => self::SANDBOX_EMAIL,
            ! Sandbox::active() && $sandboxAddress => self::LIVE_SANDBOX_EMAIL,
            default => null,
        };
    }

    private function checkRosterRow(Employer $employer, ?Employee $employee, string $email, $open): void
    {
        if ($employee === null || $employee->employer_id !== $employer->id) {
            throw new InvalidArgumentException(self::PICK_ROSTER_ROW);
        }
        $row = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
        if ($row->user_id !== null) {
            // Whatever address was typed, only the login this wallet belongs to can accept (ownerOf). So the
            // answer never depends on that login's address: HR isn't told the person moved it (ADR 0061).
            if (! $row->isCutOff()) {
                throw new InvalidArgumentException(self::ROSTER_ROW_TAKEN);
            }
        } elseif ($row->hasLeft()) {
            throw new InvalidArgumentException(self::LEFT_WITHOUT_LOGIN);
        }
        if ((clone $open)->where('employee_id', $row->id)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_PENDING_PERSON);
        }
    }

    private function refuseUnlessAllowed(User $by, Invitation $invitation): void
    {
        $organization = $invitation->organization();
        if ($organization === null || ($reason = $this->revokeRefusal($by, $organization))) {
            throw new InvalidArgumentException($reason ?? InvitationRules::NOT_ALLOWED);
        }
    }

    /**
     * Revoking or renewing needs the same say over the organization as
     * making the invite, except that a shop going off the live list doesn't
     * stop anyone revoking its invite.
     */
    private function revokeRefusal(User $by, Model $organization): ?string
    {
        $reason = InvitationRules::refusal($by, $organization);

        return $reason === InvitationRules::MERCHANT_NOT_LIVE ? null : $reason;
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
        app(PayrollNumbers::class)->giveUpIfTaken($row, $user);   // access is back: someone else may have their number now (ADR 0065)
    }

    /**
     * A merchant invite: the new login runs the shop (merchants.user_id, as
     * MerchantApplications::startOnboarding sets it). One login per shop: a
     * shop whose login still has access is refused, and a login that already
     * runs another shop can't take a second (User::merchant is one shop).
     * A removed login's link is replaced; its revoked membership stays.
     */
    private function linkMerchant(Invitation $invitation, User $user): void
    {
        $merchant = Merchant::whereKey($invitation->organization_id)->lockForUpdate()->first();
        if ($merchant === null) {
            throw new InvitationNotValid;
        }
        if ($merchant->user_id !== null && $merchant->user_id !== $user->id && $merchant->hasActiveLogin()) {
            throw new InvalidArgumentException(self::SHOP_HAS_LOGIN);
        }
        if (Merchant::where('user_id', $user->id)->whereKeyNot($merchant->id)->exists()) {
            throw new InvalidArgumentException(self::ALREADY_RUNS_A_SHOP);
        }
        if ($merchant->user_id !== $user->id) {
            Merchant::whereKey($merchant->id)->update(['user_id' => $user->id, 'updated_at' => now()]);
        }
        $user->unsetRelation('merchant');
    }
}
