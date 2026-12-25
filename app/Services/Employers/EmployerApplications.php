<?php

namespace App\Services\Employers;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employer;
use App\Models\EmployerApplication as Application;
use App\Models\EmployerApplicationEvent as Event;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Applications\ApplicationPipeline;
use App\Services\Districts\DistrictCheck;
use App\Services\Districts\DistrictRules;
use App\Services\Geo\AddressLookup;
use App\Services\Geo\GeocodeResult;
use App\Services\Invitations\Invitations;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * The employer joining pipeline (ADR 0047 §3, step 8), the only place an
 * employer application's status changes:
 *
 *   applied → approved → active
 *          ↘ declined
 *
 * The office address is checked against the district boundary before
 * anything is saved: outside, not found or not checked = no row. No AI is
 * asked anything. A person decides: the district's BID admin, or the
 * platform admin; in a district with no BID row (decision 15), only the
 * platform admin.
 *
 * Approval creates the Employer and its first HR admin invite in one
 * transaction. Until then there is no Employer row, so nothing can be
 * signed in to, bought, given or charged.
 */
class EmployerApplications
{
    use ApplicationPipeline;

    public const MOVED_ON = 'This application has moved on since you opened it, so nothing changed. Reload the page.';

    public const OUTSIDE = 'That address is outside the district you chose. Your office must be inside it. Nothing was saved.';

    public const NOT_FOUND = 'We couldn\'t find that address in DC\'s Master Address Repository. Write it like "1700 K St NW". Nothing was saved.';

    public const NOT_CHECKED = 'We couldn\'t check that address right now. Nothing was saved: try again in a few minutes.';

    public const DISTRICT_CLOSED = 'That district isn\'t open to employer sign-up. Nothing was saved.';

    public const NOT_YOURS = 'Only this district\'s BID admin or the platform admin decides on its applications.';

    public const NO_BID_PLATFORM_ONLY = 'This district has no BID partner, so only the platform admin decides on its applications.';

    public const NOT_INSIDE_ANY_MORE = 'The stored office location is not inside the district, so it can\'t be approved. Decline it instead.';

    public const NOT_APPROVED = 'This application isn\'t approved, so there is no sign-in to set up.';

    public const ALREADY_SET_UP = 'The sign-in for this application is already set up. Sign in with it.';

    public const STATUS_LINK_PATH = '/employers/apply/status';

    public function __construct(private DistrictCheck $check, private Invitations $invitations) {}

    /**
     * A new application. The address is checked first; anything but
     * "inside" throws with a message for the address field and saves
     * nothing. Returns it and the private status link token (shown once;
     * only its hash is kept).
     * $token: the status link's, when the form decides it (ADR 0052); otherwise random. $whenSaved runs last, inside the transaction that saves it.
     *
     * @param  array{organization_name: string, office_address: string, contact_name: string, contact_title: string, contact_email: string, headcount: int|string}  $data
     * @return array{0: Application, 1: string}
     *
     * @throws InvalidArgumentException
     */
    public function submit(array $data, District $district, bool $anyDistrict = false, ?string $token = null, ?Closure $whenSaved = null): array
    {
        if (! $anyDistrict && ! $district->isOpenToEmployerSignup()) {
            throw new InvalidArgumentException(self::DISTRICT_CLOSED);
        }

        $result = $this->check->address($district, trim($data['office_address']), AddressLookup::ORIGIN_APPLICATION);
        if ($result->inside === null) {
            throw new InvalidArgumentException($result->lookup->status === GeocodeResult::UNAVAILABLE ? self::NOT_CHECKED : self::NOT_FOUND);
        }
        if ($result->inside === false) {
            throw new InvalidArgumentException(self::OUTSIDE);
        }

        $token ??= Str::random(40);
        $application = DB::transaction(function () use ($data, $district, $result, $token, $whenSaved) {
            $application = Application::create([
                'organization_name' => trim($data['organization_name']), 'district_id' => $district->id,
                'office_address' => trim($data['office_address']), 'matched_address' => $result->lookup->matchedAddress,
                'latitude' => $result->lookup->latitude, 'longitude' => $result->lookup->longitude,
                'contact_name' => trim($data['contact_name']), 'contact_title' => trim($data['contact_title']),
                'contact_email' => mb_strtolower(trim($data['contact_email'])), 'headcount' => (int) $data['headcount'],
                'status' => Application::APPLIED, 'status_token_hash' => self::hashToken($token),
                'prototype_acknowledged_at' => now(), 'attested_at' => now(), 'terms_version' => EmployerTerms::version(),
            ]);
            $this->log($application, null, Application::APPLIED, Event::ACTOR_APPLICANT, null, 'Application sent. The office address is inside the district.');
            $whenSaved && $whenSaved($application);

            return $application;
        });

        return [$application, $token];
    }

    /** The private link: the token is after the #, so it never reaches a server log. */
    public static function statusLink(Application $application, string $token): string
    {
        return url(self::STATUS_LINK_PATH).'#'.$application->id.'.'.$token;
    }

    /** The application a "<id>.<token>" key opens, or null. Same answer for every kind of miss. */
    public static function forKey(string $key): ?Application
    {
        return self::findByKey($key);
    }

    /** Whether $user may decide $application: the district's BID admin when it has a BID row, or the platform admin. */
    public static function mayDecide(User $user, Application $application): bool
    {
        if ($user->isReadOnly()) {
            return false;
        }
        if ($user->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        return $application->district?->bid !== null
            && app(CurrentOrganization::class)->managesDistrict($user, $application->district_id);
    }

    /**
     * Approves: the Employer (in the application's district, whose BID row,
     * if any, is its BID; demo or real from the district) and the first HR admin invite
     * to the contact email, in one transaction. Anything refused rolls all
     * of it back.
     *
     * @return array{application: Application, employer: Employer, invitation: Invitation, link: string, email_link: ?string}
     */
    public function approve(Application $application, User $by, string $reason): array
    {
        $this->ensureStaff($by);
        $this->ensureMayDecide($by, $application);
        $reason = $this->reason($reason);
        if ($application->status !== Application::APPLIED) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }
        $district = $application->district;
        if ($application->latitude === null || ! DistrictRules::isInside($district, $application->latitude, $application->longitude)) {
            throw new InvalidArgumentException(self::NOT_INSIDE_ANY_MORE);
        }

        return DB::transaction(function () use ($application, $by, $reason, $district) {
            $this->claim($application, Application::APPLIED, Application::APPROVED);
            $employer = Employer::create([
                'district_id' => $district->id, 'name' => $application->organization_name,
                'monthly_allowance_cents' => 0, 'staff_count' => $application->headcount,
            ]);
            $made = $this->invitations->create($by, $employer, Role::EmployerAdmin, $application->contact_email);
            Application::whereKey($application->id)->update(['employer_id' => $employer->id, 'invitation_id' => $made['invitation']->id]);
            $this->log($application, Application::APPLIED, Application::APPROVED, Event::ACTOR_STAFF, $by, $reason);

            return ['application' => $application->fresh(), 'employer' => $employer, 'invitation' => $made['invitation'], 'link' => $made['link'], 'email_link' => $made['email_link'] ?? null];
        });
    }

    /** Declines. Final; the applicant sees the reason. Nothing else is created. */
    public function decline(Application $application, User $by, string $reason): Application
    {
        $this->ensureStaff($by);
        $this->ensureMayDecide($by, $application);
        $reason = $this->reason($reason);

        return $this->move($application, $application->status === Application::APPLIED ? Application::APPLIED : '-',
            Application::DECLINED, Event::ACTOR_STAFF, $by, $reason, ['decline_reason' => $reason]);
    }

    /**
     * "Set up your sign-in" from the status page: a fresh HR admin invite
     * for the contact email (the old one stops working). Returns the new
     * invitation; the caller hands it to the accept flow through the
     * session, never in a URL.
     */
    public function setUpSignIn(Application $application): Invitation
    {
        if ($application->status === Application::ACTIVE) {
            throw new InvalidArgumentException(self::ALREADY_SET_UP);
        }
        if ($application->status !== Application::APPROVED || $application->employer_id === null) {
            throw new InvalidArgumentException(self::NOT_APPROVED);
        }

        return DB::transaction(function () use ($application) {
            $made = $this->invitations->reissueForApplication($application);
            Application::whereKey($application->id)->update(['invitation_id' => $made['invitation']->id, 'updated_at' => now()]);

            return $made['invitation'];
        });
    }

    /**
     * Called inside Invitations::accept when an HR admin invite is used: if
     * the employer came from an approved application, it moves to active.
     * Does nothing otherwise (a second HR admin, or a seeded employer).
     */
    public static function adminSetUp(Invitation $invitation, User $user): void
    {
        if ($invitation->organization_type !== OrganizationMembership::TYPE_EMPLOYER) {
            return;
        }
        $application = Application::where('employer_id', $invitation->organization_id)->where('status', Application::APPROVED)->first();
        if ($application === null) {
            return;
        }
        $moved = Application::whereKey($application->id)->where('status', Application::APPROVED)
            ->update(['status' => Application::ACTIVE, 'updated_at' => now()]);
        if ($moved === 1) {
            Event::create([
                'employer_application_id' => $application->id, 'from_status' => Application::APPROVED, 'to_status' => Application::ACTIVE,
                'actor' => Event::ACTOR_APPLICANT, 'actor_user_id' => $user->id, 'reason' => 'The first HR admin sign-in was set up.',
            ]);
        }
    }

    private function ensureMayDecide(User $by, Application $application): void
    {
        if ($by->hasRole(Role::PlatformAdmin)) {
            return;
        }
        if ($application->district?->bid === null) {
            throw new LogicException(self::NO_BID_PLATFORM_ONLY);
        }
        if (! self::mayDecide($by, $application)) {
            throw new LogicException(self::NOT_YOURS);
        }
    }

    protected static function applicationClass(): string
    {
        return Application::class;
    }

    protected static function eventClass(): string
    {
        return Event::class;
    }

    protected static function eventForeignKey(): string
    {
        return 'employer_application_id';
    }
}
