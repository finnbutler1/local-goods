<?php

namespace App\Services\Districts;

use App\Enums\Role;
use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantApplication as Application;
use App\Models\MerchantApplicationEvent as Event;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Applications\ApplicationPipeline;
use App\Services\Eligibility\MerchantEligibilityMatcher;
use App\Services\Geo\AddressLookup;
use App\Services\Geo\GeocodeResult;
use App\Services\Sandbox\Sandbox;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * The merchant joining pipeline (ADR 0031), the only place an
 * application's status changes:
 *
 *   applied → eligibility_checked → bid_approved → stripe_onboarding → live
 *                                 ↘ declined (also from applied)
 *
 * Each move is one UPDATE that only succeeds from the expected status, plus
 * one append-only event (who, when, why), in one transaction, so no step is
 * skipped and two presses can't both win.
 *
 * The eligibility check asks Merchant Eligibility Matching for a suggestion
 * (name, address and category only, with no business activity) and checks
 * the boundary. The AI never moves an application beyond
 * eligibility_checked: a BID admin approves or declines.
 */
class MerchantApplications
{
    use ApplicationPipeline;

    public const MOVED_ON = 'This application has moved on since you opened it, so nothing changed. Reload the page.';

    public const CHECK_FIRST = 'Run the eligibility check before approving: no step is skipped.';

    public const NEEDS_INSIDE = 'Only an address inside the district can be approved. Run the eligibility check again or decline.';

    public const ADDRESS_SERVICE_DOWN = 'DC\'s address service didn\'t answer, so nothing changed and the AI was not asked. Try again in a minute.';

    /** Inside a sandbox: DC was slow, down, or the sandbox used its lookups. Nothing changed; the BID admin can decline. */
    public const ADDRESS_NOT_CHECKED = 'The address couldn\'t be checked right now. Nothing changed and the AI was not asked: try again later, or decline the application.';

    /** Shown with the approval inside a sandbox, where the last two steps happen at once. */
    public const SANDBOX_STEPS_SIMULATED = 'On the live site, the shop would now create its own login and finish Stripe onboarding. In the sandbox those steps are simulated.';

    public const EMAIL_TAKEN = 'That contact email already has a Local Goods login. Ask the BID to sort it out; nothing changed.';

    /** The status link signs in a login that only runs this shop, nothing more. */
    public const SIGN_IN_WITH_PASSWORD = 'This login needs its password. Log in with your email and password to carry on. If you never chose one, use "Forgot password?" on the login page.';

    /** The form's district isn't open to merchant applications (ADR 0047 step 9). */
    public const DISTRICT_CLOSED = 'That district isn\'t taking applications from shops right now. Nothing was saved.';

    /** The address was found and is outside the chosen district (ADR 0047 step 9). */
    public const OUTSIDE = 'That address is outside the district you chose. Your shop must be inside it. Nothing was saved.';

    /** Only this district's BID admin (when it has a BID row) or the platform admin decides. */
    public const NOT_YOURS = 'Only this district\'s BID admin or the platform admin decides on its applications.';

    public const STATUS_LINK_PATH = '/apply/status';

    public function __construct(private AddressLookup $lookup, private MerchantEligibilityMatcher $matcher, private DistrictCheck $check) {}

    /**
     * A new application from the public form or the sandbox's (ADR 0047
     * step 9): the district must be open to merchant applications (the
     * sandbox's form passes $anyDistrict: it offers its own current
     * district), and an address DC finds outside that district is refused
     * with nothing saved. Not found, DC down or a sandbox over its lookups =
     * saved as before; the BID admin's eligibility check says so. The
     * lookup's answer isn't stored on the application and never reaches
     * the AI: runCheck looks the address up again, as it always has.
     *
     * @param  array{business_name: string, address: string, category: string, contact_email: string, independence_answer: string}  $data
     * @return array{0: Application, 1: string}
     */
    public function applyFromForm(array $data, District $district, bool $anyDistrict = false, ?string $token = null, ?Closure $whenSaved = null): array
    {
        if (! $anyDistrict && ! District::whereKey($district->id)->openToMerchantApplications()->exists()) {
            throw new InvalidArgumentException(self::DISTRICT_CLOSED);
        }
        $result = $this->check->address($district, trim($data['address']), AddressLookup::ORIGIN_APPLICATION);
        if ($result->inside === false) {
            throw new InvalidArgumentException(self::OUTSIDE);
        }

        return $this->submit($data, $district, token: $token, whenSaved: $whenSaved);
    }

    /**
     * Stores a new application in $district. Returns it and the private
     * status link token (shown once; only its hash is kept).
     * $token: the status link's, when the form decides it (ADR 0052); otherwise random. $whenSaved runs last, inside the transaction that saves it.
     *
     * @param  array{business_name: string, address: string, category: string, contact_email: string, independence_answer: string}  $data
     * @return array{0: Application, 1: string}
     */
    public function submit(array $data, District $district, bool $isSample = false, ?string $token = null, ?Closure $whenSaved = null): array
    {
        $token ??= Str::random(40);

        $application = DB::transaction(function () use ($data, $district, $token, $isSample, $whenSaved) {
            $application = Application::create([
                'business_name' => trim($data['business_name']), 'address' => trim($data['address']),
                'category' => $data['category'], 'contact_email' => mb_strtolower(trim($data['contact_email'])),
                'independence_answer' => trim($data['independence_answer']),
                'status' => Application::APPLIED, 'status_token_hash' => self::hashToken($token),
                'prototype_acknowledged_at' => now(), 'district_id' => $district->id, 'is_sample' => $isSample,
            ]);
            $this->log($application, null, Application::APPLIED, $isSample ? Event::ACTOR_SEED : Event::ACTOR_APPLICANT, null, 'Application sent.');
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

    /**
     * Step 2: where the address is, whether that is inside the district, and
     * the AI's suggestion. From applied (or again from eligibility_checked,
     * e.g. after the address service was down). The status never goes
     * further than eligibility_checked, whatever the AI says.
     */
    public function runCheck(Application $application, User $by): Application
    {
        $this->ensureStaff($by);
        if (! in_array($application->status, [Application::APPLIED, Application::ELIGIBILITY_CHECKED], true)) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }

        $place = $this->lookup->lookup($application->address, AddressLookup::ORIGIN_APPLICATION);
        if ($place->status === GeocodeResult::UNAVAILABLE) {
            throw new InvalidArgumentException(Sandbox::active() ? self::ADDRESS_NOT_CHECKED : self::ADDRESS_SERVICE_DOWN);
        }

        $district = $application->district;
        $inside = $place->isFound() && DistrictRules::isInside($district, $place->latitude, $place->longitude);
        $suggestion = $this->matcher->assess([
            'name' => $application->business_name, 'address' => $application->address,
            'category' => $application->category, 'business_activity' => '',
        ]);

        return DB::transaction(function () use ($application, $by, $place, $inside, $suggestion) {
            $from = $application->status;
            $moved = Application::whereKey($application->id)->where('status', $from)->update([
                'status' => Application::ELIGIBILITY_CHECKED,
                'matched_address' => $place->matchedAddress, 'latitude' => $place->latitude, 'longitude' => $place->longitude,
                'inside_district' => $place->isFound() ? $inside : null,
                'ai_eligible' => $suggestion->eligible, 'ai_classification' => $suggestion->classification,
                'ai_confidence' => $suggestion->confidence, 'ai_reasoning' => $suggestion->reasoning,
                'ai_needs_review' => $suggestion->needsHumanReview, 'ai_prompt_version' => MerchantEligibilityMatcher::promptVersion(),
                'ai_model' => $suggestion->assessedBy, 'updated_at' => now(),
            ]);
            if ($moved !== 1) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }

            $where = match (true) {
                ! $place->isFound() => 'Address not found in DC\'s Master Address Repository',
                $inside => 'Address inside the district',
                default => 'Address outside the district',
            };
            $this->log($application, $from, Application::ELIGIBILITY_CHECKED, Event::ACTOR_STAFF, $by,
                $where.'. AI suggestion: '.str_replace('_', ' ', $suggestion->classification).' (a suggestion only; a BID admin decides).');

            return $application->fresh();
        });
    }

    /** Step 3: a BID admin approves. Only after the check, and only inside the district. */
    public function approve(Application $application, User $by, string $reason): Application
    {
        $this->ensureStaff($by);
        $reason = $this->reason($reason);
        if ($application->status === Application::APPLIED) {
            throw new InvalidArgumentException(self::CHECK_FIRST);
        }
        if ($application->status !== Application::ELIGIBILITY_CHECKED) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }
        if ($application->inside_district !== true) {
            throw new InvalidArgumentException(self::NEEDS_INSIDE);
        }
        // The boundary rule itself, on the stored point, not only the stored answer.
        DistrictRules::ensureInside($application->district, $application->latitude, $application->longitude);

        return $this->move($application, Application::ELIGIBILITY_CHECKED, Application::BID_APPROVED, Event::ACTOR_STAFF, $by, $reason);
    }

    /** A BID admin declines, before or after the check. Final; the applicant sees the reason. */
    public function decline(Application $application, User $by, string $reason): Application
    {
        $this->ensureStaff($by);
        $reason = $this->reason($reason);
        $from = in_array($application->status, [Application::APPLIED, Application::ELIGIBILITY_CHECKED], true) ? $application->status : '-';

        return $this->move($application, $from, Application::DECLINED, Event::ACTOR_STAFF, $by, $reason, ['decline_reason' => $reason]);
    }

    /**
     * Step 4, by the applicant from their status page: a merchant login and
     * the merchant itself, approved for the district through DistrictRules
     * (so it can only be inside) but not live until Stripe onboarding is
     * done. Returns the login to sign in as.
     */
    public function startOnboarding(Application $application): User
    {
        if ($application->status === Application::STRIPE_ONBOARDING && $application->user !== null) {
            if (! self::linkMaySignIn($application->user, $application)) {
                throw new InvalidArgumentException(self::SIGN_IN_WITH_PASSWORD);
            }

            return $application->user;   // pressed again: carry on
        }
        if ($application->status !== Application::BID_APPROVED) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }
        if (User::where('email', $application->contact_email)->exists()) {
            throw new InvalidArgumentException(self::EMAIL_TAKEN);
        }

        return DB::transaction(function () use ($application) {
            $this->claim($application, Application::BID_APPROVED, Application::STRIPE_ONBOARDING);

            $user = User::forceCreate([
                'name' => $application->business_name, 'email' => $application->contact_email,
                'password' => Str::password(32),
                // The status link proves who applied, not the inbox: confirm it (ADR 0047 step 10).
                'email_verification_required' => ! Sandbox::active(),
            ]);
            $merchant = Merchant::create([
                'name' => $application->business_name,
                'category' => $application->category, 'address' => $application->address, 'user_id' => $user->id,
                'latitude' => $application->latitude, 'longitude' => $application->longitude,
                'district_id' => $application->district_id,   // its world (demo or real) comes from the district (ADR 0047 step 3)
            ]);
            $approver = $application->events()->where('to_status', Application::BID_APPROVED)->latest('id')->first()?->actorUser;
            DistrictRules::approveMerchant($merchant, $application->district, $approver ?? $user);
            OrganizationMembership::ensure($user, Role::Merchant, $merchant, $approver);   // the new login manages this shop (ADR 0047)

            Application::whereKey($application->id)->update(['user_id' => $user->id, 'merchant_id' => $merchant->id]);
            $this->log($application, Application::BID_APPROVED, Application::STRIPE_ONBOARDING, Event::ACTOR_APPLICANT, null,
                'Signed in and started setting up Stripe payouts.');

            return $user;
        });
    }

    /** Only a login whose one access is this shop, with no two-step sign-in and not removed. */
    private static function linkMaySignIn(User $user, Application $application): bool
    {
        $active = OrganizationMembership::where('user_id', $user->id)->active()->get();

        return ! $user->isReadOnly() && ! $user->isRevoked() && $user->two_factor_confirmed_at === null
            && $active->isNotEmpty() && $active->every(fn (OrganizationMembership $m) => $m->role === Role::Merchant
                && (int) $m->organization_id === (int) $application->merchant_id);
    }

    /**
     * Steps 4 and 5 at once, inside a sandbox only (ADR 0045 addendum): right
     * after a BID admin approves, the shop goes live with no login of its own
     * (the sandbox's one merchant login is linked to it from the role bar)
     * and no Stripe account (payouts in a sandbox are simulated). Approved
     * for the district through DistrictRules, as on the live path. Refuses
     * anywhere but a sandbox's own database.
     */
    public function goLiveInSandbox(Application $application, User $by): Merchant
    {
        if (! Sandbox::active() || DB::getDefaultConnection() !== Sandbox::CONNECTION) {
            throw new LogicException('Only a sandbox application goes live without onboarding.');
        }
        $this->ensureStaff($by);

        return DB::transaction(function () use ($application, $by) {
            $this->claim($application, Application::BID_APPROVED, Application::STRIPE_ONBOARDING);
            $merchant = Merchant::create([
                'name' => $application->business_name,
                'category' => $application->category, 'address' => $application->address,
                'latitude' => $application->latitude, 'longitude' => $application->longitude,
                'district_id' => $application->district_id,   // its world (demo or real) comes from the district (ADR 0047 step 3)
            ]);
            DistrictRules::approveMerchant($merchant, $application->district, $by);
            Application::whereKey($application->id)->update(['merchant_id' => $merchant->id]);
            $this->log($application, Application::BID_APPROVED, Application::STRIPE_ONBOARDING, Event::ACTOR_STAFF, $by,
                'Sandbox: the shop\'s own login is simulated.');

            $this->claim($application, Application::STRIPE_ONBOARDING, Application::LIVE);
            $merchant->forceFill(['live_at' => now()])->save();
            $this->log($application, Application::STRIPE_ONBOARDING, Application::LIVE, Event::ACTOR_STAFF, $by,
                'Sandbox: Stripe onboarding is simulated, and so are payouts. Employees can now spend credits here.');

            return $merchant;
        });
    }

    /**
     * Step 5: once Stripe says the merchant can receive transfers, it goes
     * live. Safe to call any time. The BID's approval is on the merchant
     * itself, so a shop whose application was deleted meanwhile
     * (applications:purge, as /privacy promises) still finishes.
     */
    public function goLiveIfReady(Merchant $merchant): bool
    {
        if (! $merchant->isStripeOnboarded() || ! $merchant->isSettingUp()) {
            return false;
        }

        return DB::transaction(function () use ($merchant) {
            // Read again under a lock: two messages from Stripe at once make it live once.
            if (Merchant::whereKey($merchant->id)->lockForUpdate()->first()?->isSettingUp() !== true) {
                return false;
            }

            $application = Application::where('merchant_id', $merchant->id)->lockForUpdate()->first();
            if ($application !== null) {
                if ($application->status !== Application::STRIPE_ONBOARDING) {
                    return false;
                }
                $this->claim($application, Application::STRIPE_ONBOARDING, Application::LIVE);
                $this->log($application, Application::STRIPE_ONBOARDING, Application::LIVE, Event::ACTOR_STRIPE, null,
                    'Stripe confirmed the account can receive transfers. Employees can now spend credits here.');
            }
            $merchant->forceFill(['live_at' => now()])->save();

            return true;
        });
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
        return 'merchant_application_id';
    }
}
