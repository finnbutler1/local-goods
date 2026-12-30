<?php

namespace App\Models;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Mail\PasswordResetEmail;
use App\Services\Auth\SignInEmail;
use App\Services\Email\Outbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\DemoMailGuard;
use App\Support\EmailDelivery;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

use function Illuminate\Support\defer;

// is_reviewer (and the retired users.role) are deliberately not fillable: set with forceFill.
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'invite_token_hash', 'two_factor_secret', 'two_factor_recovery_codes', 'personal_email', 'personal_email_confirmed_at', 'personal_email_asked_at', 'sign_in_email_untrusted_at'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_reviewer' => 'boolean',
            'reviewer_type' => ReviewerType::class,
            'invited_at' => 'datetime',
            'first_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'previous_visit_at' => 'datetime',
            'revoked_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'email_verification_required' => 'boolean',
            // The person's own address and whether their sign-in one is trusted (ADR 0061): only SignInEmail and SignInEmailChanges write them.
            'personal_email_confirmed_at' => 'datetime',
            'personal_email_asked_at' => 'datetime',
            'sign_in_email_untrusted_at' => 'datetime',
        ];
    }

    /** "Sam Taylor" becomes "S.T.": staff are shown by initials in audit trails, like employees. */
    public static function initialsOf(string $name): string
    {
        return collect(preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)).'.')
            ->implode('');
    }

    /**
     * True if the login acts as one of $roles on this request: the role of
     * its current membership (ADR 0047 step 5), not users.role.
     */
    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->actingRole(), $roles, true);
    }

    /**
     * The role this login acts as now: Judge for reviewers (they have no
     * membership and keep their read-only "view as"), otherwise the role of
     * the current membership (CurrentOrganization::current), or null with no
     * active membership. users.role is retired (ADR 0047 step 11).
     */
    public function actingRole(): ?Role
    {
        if ($this->isReadOnly()) {
            return Role::Judge;
        }

        $m = app(CurrentOrganization::class)->current($this);

        return $m?->role;
    }

    /**
     * Has any active staff access: platform admin, BID admin or HR admin
     * (ADR 0056), whichever organization they are acting for now.
     */
    public function isStaff(): bool
    {
        return ! $this->isReadOnly() && $this->memberships()->active()
            ->whereIn('role', [Role::PlatformAdmin->value, Role::BidAdmin->value, Role::EmployerAdmin->value])->exists();
    }

    public function isPlatformAdmin(): bool
    {
        return ! $this->isReadOnly() && $this->memberships()->active()->where('role', Role::PlatformAdmin->value)->exists();
    }

    /**
     * Judges (every invited reviewer) can look at everything but change
     * nothing. Known by users.is_reviewer (ADR 0047 step 11), set only by
     * ReviewerLinks::invite and the public judge seed; they never have a
     * membership.
     */
    public function isReadOnly(): bool
    {
        return (bool) $this->is_reviewer;
    }

    /** @param  Builder<self>  $query */
    public function scopeReviewers($query): void
    {
        $query->where('is_reviewer', true);
    }

    /** @param  Builder<self>  $query */
    public function scopeNotReviewers($query): void
    {
        $query->where('is_reviewer', false);
    }

    /**
     * The membership that names this login's account type, for display only
     * (never access): the lowest-id active one, else the most recently
     * removed one. Null for reviewers and logins with none.
     */
    public function defaultMembership(): ?OrganizationMembership
    {
        if ($this->isReadOnly()) {
            return null;
        }
        $rows = $this->relationLoaded('memberships')
            ? $this->memberships->sortBy('id')->values()
            : app(CurrentOrganization::class)->memberships($this);

        return $rows->first(fn (OrganizationMembership $m) => $m->isActive())
            ?? $rows->sortByDesc(fn (OrganizationMembership $m) => [$m->revoked_at?->getTimestamp() ?? 0, $m->id])->first();
    }

    /** The account type admin pages and logs show (display only, never access): Judge, or the default membership's role. */
    public function accountType(): ?Role
    {
        return $this->isReadOnly() ? Role::Judge : $this->defaultMembership()?->role;
    }

    /** accountType() as words, or "No organization". */
    public function accountTypeLabel(): string
    {
        return $this->accountType()?->label() ?? 'No organization';
    }

    /** The one shared reviewer account behind the README's public judge link. */
    public function isPublicReviewer(): bool
    {
        return $this->isReadOnly() && $this->reviewer_type === ReviewerType::Public;
    }

    /** Friends, family and classmates who vote in the blind adjudication only (ADR 0019). */
    public function isPersonalContact(): bool
    {
        return $this->isReadOnly() && $this->reviewer_type === ReviewerType::PersonalContact;
    }

    /** How admin pages name this person: personal contacts by initials only (ADR 0019). */
    public function adminLabel(): string
    {
        return $this->isPersonalContact() ? self::initialsOf($this->name) : $this->name;
    }

    /** The email admin pages show; never a personal contact's. */
    public function adminEmail(): ?string
    {
        return $this->isPersonalContact() ? null : $this->email;
    }

    /**
     * Real merchant candidates' names (Merchant Eligibility Matching) are
     * shown only to BID and platform admins and to named reviewers. The
     * shared public reviewer account counts as public: its link is in the
     * README, so it sees totals only, like a logged-out visitor. So does a
     * reviewer with no type, since we can't say who they are.
     */
    public function maySeeCandidateNames(): bool
    {
        if ($this->hasRole(Role::BidAdmin, Role::PlatformAdmin)) {
            return true;
        }

        return $this->isReadOnly() && $this->reviewer_type !== null && $this->reviewer_type !== ReviewerType::Public;
    }

    /**
     * Blind adjudication of the fraud eval (ADR 0011): named BID and
     * contest-judge reviewers vote, and so do personal contacts, whose votes
     * are reported separately (ADR 0019). Not the shared public account,
     * friends, other reviewer types or staff (the person who labeled the cases).
     */
    public function canAdjudicate(): bool
    {
        return $this->isReadOnly()
            && ! $this->isRevoked()
            && ($this->reviewer_type?->mayAdjudicate() ?? false);
    }

    /**
     * Two-step sign-in (Fortify's two-factor feature; required for staff, optional
     * for everyone else, App\Support\RequiredTwoStep) is for real
     * password accounts only: never a judge (they sign in with a magic link)
     * and never one of the four shared demo logins, where one person turning
     * it on would lock out everyone else (DemoLogins).
     */
    public function mayUseTwoStepSignIn(): bool
    {
        return ! $this->isReadOnly() && ! $this->isRevoked() && ! DemoLogins::isSharedLogin($this);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Fortify's "Forgot password?" email (ADR 0047 step 10), through Outbox:
     * only while email is on, never to a demo address, a shared demo login,
     * a judge, a removed login or a login whose password the deploy sets
     * (DemoLogins::passwordSetByDeploy). The link keeps the token after #
     * (/password/new#<token>). Sent after the response, so the page takes
     * as long for an address with an account as for one without.
     *
     * To the personal address if there is one, and never to a work address
     * an old employer controls (ADR 0061). Read again just before sending:
     * HR may have marked the person as left since.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        // The shared demo logins and the platform admin's own: the deploy sets their password from Beanstalk.
        if (! EmailDelivery::active() || DemoMailGuard::isBlocked($this->email) || DemoLogins::passwordSetByDeploy($this)) {
            return;
        }
        $link = route('password.choose').'#'.$token;
        $minutes = (int) config('auth.passwords.users.expire');
        defer(function () use ($link, $minutes) {
            $user = $this->fresh();
            if ($user !== null && ($to = SignInEmail::forLinks($user)) !== null) {
                app(Outbox::class)->send(new PasswordResetEmail($link, $minutes), $to, $user);
            }
        });
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /** The wallet an employee login belongs to (only for the employee role). */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /** The business a merchant login runs (only for the merchant role). */
    public function merchant(): HasOne
    {
        return $this->hasOne(Merchant::class);
    }

    /** Which organizations this login belongs to, revoked ones included (ADR 0047). */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }
}
