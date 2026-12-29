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
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\Checks\ReviewChecklist;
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
    public const SANDBOX_STEPS_SIMULATED = 'On the live site, the shop would now create its own login and finish Stripe onboarding, and a person at Local Goods would check it before it goes live. In the sandbox those steps are simulated.';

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

    public function __construct(private AddressLookup $lookup, private MerchantEligibilityMatcher $matcher, private DistrictCheck $check, private ApplicationChecks $checks) {}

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
     * @param  array<string, mixed>  $data  the form's answers (ApplicantAnswers)
     * @return array{0: Application, 1: string}
     */
    public function applyFromForm(array $data, District $district, bool $anyDistrict = false, ?string $token = null, ?Closure $whenSaved = null, ?Application $previous = null): array
    {
        if (! $anyDistrict && ! District::whereKey($district->id)->openToMerchantApplications()->exists()) {
            throw new InvalidArgumentException(self::DISTRICT_CLOSED);
        }
        $this->ensureNotOutside($district, $data['address']);

        return $this->submit($data, $district, token: $token, whenSaved: $whenSaved, previous: $previous);
    }

    /** Refuses only an address DC finds outside. Not found, or DC down: the reviewer sees that. */
    private function ensureNotOutside(District $district, string $address): void
    {
        if ($this->check->address($district, trim($address), AddressLookup::ORIGIN_APPLICATION)->inside === false) {
            throw new InvalidArgumentException(self::OUTSIDE);
        }
    }

    /**
     * Stores a new application in $district. Returns it and the private
     * status link token (shown once; only its hash is kept).
     * Signed for (ADR 0058) when the form was; the seed's samples are not.
     * $previous: the declined application this one follows.
     * $token: the status link's, when the form decides it (ADR 0052); otherwise random. $whenSaved runs last, inside the transaction that saves it.
     *
     * @param  array<string, mixed>  $data  the form's answers (ApplicantAnswers)
     * @return array{0: Application, 1: string}
     */
    public function submit(array $data, District $district, bool $isSample = false, ?string $token = null, ?Closure $whenSaved = null, ?Application $previous = null): array
    {
        $token ??= Str::random(40);

        $application = DB::transaction(function () use ($data, $district, $token, $isSample, $whenSaved, $previous) {
            $application = Application::create([
                ...ApplicantAnswers::columns($data),
                'status' => Application::APPLIED, 'status_token_hash' => self::hashToken($token),
                'prototype_acknowledged_at' => now(), 'district_id' => $district->id, 'is_sample' => $isSample,
                'previous_application_id' => $previous?->id,
            ]);
            if ($data['statement'] ?? false) {
                SignedStatement::sign($application);
            }
            $this->log($application, null, Application::APPLIED, $isSample ? Event::ACTOR_SEED : Event::ACTOR_APPLICANT, null,
                $previous === null ? 'Application sent.' : 'Applied again after application #'.$previous->id.' was declined.');
            $whenSaved && $whenSaved($application);

            return $application;
        });

        return [$application, $token];
    }

    /**
     * The shop corrects its answers before a decision, or adds the ones an
     * older application lacks (ADR 0058), and signs again. The application
     * goes back to the start of the checks, so nothing that was checked or
     * suggested about other answers can carry it to an approval. The same
     * answers again change nothing: false.
     *
     * @param  array<string, mixed>  $data
     */
    public function correct(Application $application, array $data): bool
    {
        if (! $application->isOpen()) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }
        $this->ensureNotOutside($application->district, $data['address']);
        $answers = ApplicantAnswers::columns($data);

        return DB::transaction(function () use ($application, $answers) {
            $fresh = Application::whereKey($application->id)->lockForUpdate()->first();
            if ($fresh?->isOpen() !== true) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }
            if (ApplicantAnswers::of($fresh) === $answers && $fresh->statements()->exists()) {
                return false;
            }
            $from = $fresh->status;
            $fresh->forceFill([
                ...$answers, 'status' => Application::APPLIED,
                'email_confirmed_at' => $answers['contact_email'] === $fresh->contact_email ? $fresh->email_confirmed_at : null,
                'correction_requested_at' => null, 'correction_note' => null,
                ...array_fill_keys(['matched_address', 'latitude', 'longitude', 'inside_district', 'ai_eligible', 'ai_classification', 'ai_confidence',
                    'ai_reasoning', 'ai_needs_review', 'ai_prompt_version', 'ai_model'], null),
            ])->save();
            SignedStatement::sign($fresh);
            $this->log($fresh, $from, Application::APPLIED, Event::ACTOR_APPLICANT, null, 'The shop corrected its answers and signed again. The checks start over.');

            return true;
        });
    }

    /** The reviewer asks the shop to correct something. The application stays where it is; asking again replaces the note. */
    public function askForCorrection(Application $application, User $by, string $note): Application
    {
        $this->ensureStaff($by);
        $note = $this->reason($note);

        return DB::transaction(function () use ($application, $by, $note) {
            $fresh = Application::whereKey($application->id)->lockForUpdate()->first();
            if ($fresh?->isOpen() !== true) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }
            if ($fresh->correction_note === $note) {
                return $fresh;   // sent twice: asked once
            }
            $fresh->forceFill(['correction_requested_at' => now(), 'correction_note' => $note])->save();
            $this->log($fresh, $fresh->status, $fresh->status, Event::ACTOR_STAFF, $by, $note);

            return $fresh;
        });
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

        $signed = $application->statement()?->id;
        $place = $this->lookup->lookup($application->address, AddressLookup::ORIGIN_APPLICATION);
        if ($place->status === GeocodeResult::UNAVAILABLE) {
            throw new InvalidArgumentException(Sandbox::active() ? self::ADDRESS_NOT_CHECKED : self::ADDRESS_SERVICE_DOWN);
        }

        $district = $application->district;
        $inside = $place->isFound() && DistrictRules::isInside($district, $place->latitude, $place->longitude);
        $matched = $place->isFound() ? $place->matchedAddress : null;
        $licence = $this->checks->askDc($application, $matched);   // never passed to the AI
        $suggestion = $this->matcher->assess([
            'name' => $application->business_name, 'address' => $application->address,
            'category' => $application->category, 'business_activity' => '',
        ]);

        return DB::transaction(function () use ($application, $by, $place, $inside, $suggestion, $signed, $licence) {
            $from = $application->status;
            // The AI takes seconds: answers corrected meanwhile are not the ones that were checked.
            Application::whereKey($application->id)->lockForUpdate()->first();
            if ($application->statement()?->id !== $signed) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }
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
            $this->checks->record($fresh = $application->fresh(), $licence);

            return $fresh;
        });
    }

    /** The automatic checks again on the same answers, for example after DC's license service was down. The AI is not asked. */
    public function recheck(Application $application, User $by): Application
    {
        $this->ensureStaff($by);
        if ($application->status !== Application::ELIGIBILITY_CHECKED) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }
        $signed = $application->statement()?->id;
        $licence = $this->checks->askDc($application, $application->matched_address);

        return DB::transaction(function () use ($application, $signed, $licence) {
            $fresh = Application::whereKey($application->id)->lockForUpdate()->first();
            if ($fresh?->status !== Application::ELIGIBILITY_CHECKED || $fresh->statement()?->id !== $signed) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }
            $this->checks->record($fresh, $licence);

            return $fresh;
        });
    }

    /**
     * Step 3: a BID admin approves. Only after the checks, only inside the
     * district, only answers that were signed and meet the independence rule,
     * and with a written explanation for every other open line (ADR 0058).
     */
    public function approve(Application $application, User $by, string $reason, ReviewChecklist $checklist): Application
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

        return $this->decide($application, $checklist, function (Application $fresh) use ($by, $reason, $checklist) {
            if (($blocked = ReviewChecklist::blocked($fresh)) !== null) {
                throw new InvalidArgumentException($blocked);
            }
            if ($checklist->unexplained($fresh) !== []) {
                throw new InvalidArgumentException(ReviewChecklist::EXPLAIN);
            }

            return $this->move($fresh, Application::ELIGIBILITY_CHECKED, Application::BID_APPROVED, Event::ACTOR_STAFF, $by, $reason, logged: ['checklist' => $checklist->toSave($fresh)]);
        });
    }

    /** A BID admin declines, before or after the check. Final; the applicant sees the reason. */
    public function decline(Application $application, User $by, string $reason, ReviewChecklist $checklist): Application
    {
        $this->ensureStaff($by);
        $reason = $this->reason($reason);
        if (! $application->isOpen()) {
            throw new InvalidArgumentException(self::MOVED_ON);
        }

        return $this->decide($application, $checklist, fn (Application $fresh) => $this->move($fresh, $fresh->status, Application::DECLINED, Event::ACTOR_STAFF, $by, $reason,
            ['decline_reason' => $reason], ['checklist' => $checklist->toSave($fresh)]));
    }

    /** One decision, on the answers and results the reviewer had on the page and no others. */
    private function decide(Application $application, ReviewChecklist $checklist, Closure $move): Application
    {
        return DB::transaction(function () use ($application, $checklist, $move) {
            $fresh = Application::whereKey($application->id)->lockForUpdate()->first();
            if ($fresh?->status !== $application->status) {
                throw new InvalidArgumentException(self::MOVED_ON);
            }
            $checklist->ensureFor($fresh, self::MOVED_ON);

            return $move($fresh);
        });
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
                // Unless it was confirmed on the application already (ADR 0058): not asked twice.
                'email_verified_at' => $application->email_confirmed_at,
            ]);
            $merchant = Merchant::create([
                'name' => $application->business_name, 'legal_name' => $application->legal_name, 'licence_number' => $application->licence_number,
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
                'name' => $application->business_name, 'legal_name' => $application->legal_name, 'licence_number' => $application->licence_number,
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
     * Once Stripe says a new shop can receive transfers, it waits for a
     * person at Local Goods (ADR 0058, ShopConfirmations); Stripe alone never
     * makes it live. Safe to call any time. The BID's approval is on the
     * merchant itself, so a shop whose application was deleted meanwhile
     * (applications:purge, as /privacy promises) still finishes.
     */
    public function waitForCheckIfReady(Merchant $merchant): bool
    {
        if (! $merchant->isStripeOnboarded() || ! $merchant->isSettingUp() || $merchant->confirmation_needed_at !== null) {
            return false;
        }

        return DB::transaction(function () use ($merchant) {
            // Read again under a lock: two messages from Stripe at once put it in line once.
            $locked = Merchant::whereKey($merchant->id)->lockForUpdate()->first();
            if ($locked?->isSettingUp() !== true || $locked->confirmation_needed_at !== null) {
                return false;
            }

            $application = Application::where('merchant_id', $merchant->id)->lockForUpdate()->first();
            if ($application !== null) {
                if ($application->status !== Application::STRIPE_ONBOARDING) {
                    return false;
                }
                $this->log($application, Application::STRIPE_ONBOARDING, Application::STRIPE_ONBOARDING, Event::ACTOR_STRIPE, null,
                    'Stripe confirmed the account can receive transfers. Local Goods now checks the shop before it goes live.');
            }
            ShopConfirmations::wait($locked, 'Stripe can pay this new shop. It goes live once a person at Local Goods confirms it.');
            $merchant->refresh();

            return true;
        });
    }

    /** Step 5: a person at Local Goods confirmed the shop. Only ShopConfirmations calls this, in its transaction, with the shop locked. */
    public function goLive(Merchant $locked, User $by): void
    {
        $application = Application::where('merchant_id', $locked->id)->lockForUpdate()->first();
        if ($application !== null) {
            $this->claim($application, Application::STRIPE_ONBOARDING, Application::LIVE);
            // The shop reads this one; the admin's own reason stays with the shop's checks.
            $this->log($application, Application::STRIPE_ONBOARDING, Application::LIVE, Event::ACTOR_STAFF, $by, 'Local Goods confirmed the shop. Employees can now spend credits here.');
        }
        $locked->forceFill(['live_at' => now()])->save();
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
