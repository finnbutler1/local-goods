<?php

namespace App\Services\Districts;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantApplicationCheck;
use App\Models\MerchantChangeRequest as ChangeRequest;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\Checks\DcLicences;
use App\Services\Forms\FormAttempt;
use App\Services\Geo\AddressLookup;
use App\Services\Geo\GeocodeResult;
use App\Services\Sandbox\Sandbox;
use App\Support\DemoLogins;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

/**
 * A live shop changes its name or moves (ADR 0058). The shop asks; the old
 * details stay until a person at the BID or Local Goods approves; then a
 * person at Local Goods checks the shop again (ShopConfirmations::askAgain),
 * and its payouts wait for that. The checks are the application's own, and no
 * AI is asked. A new owner isn't a change: they apply as a new shop, and the
 * old one is closed (ShopStatus::close).
 */
class ShopChanges
{
    /** What a request can change => how it reads. */
    public const LABELS = ['name' => 'Trading name', 'legal_name' => 'Legal name', 'address' => 'Address', 'licence_number' => 'License number'];

    private const FIELDS = [ChangeRequest::NAME => ['name', 'legal_name', 'licence_number'], ChangeRequest::ADDRESS => ['address', 'licence_number']];

    public const NOT_NOW = 'Your shop has to be live before you can change its details here. Write to us instead.';

    public const ONE_AT_A_TIME = 'You already have a request waiting. Withdraw it first if you want to change it.';

    public const NOTHING_NEW = 'That is what we already have, so there is nothing to change.';

    public const OUTSIDE = 'That address is outside the district, and only shops inside it can take these credits. Nothing was sent. If you are moving there, write to us.';

    public const ALREADY_DECIDED = 'This request isn\'t waiting any more, so nothing changed.';

    public const SEEN_CHANGED = 'Something about this request or shop changed since you opened the page. Look at it again.';

    public const NOT_INSIDE = 'The new address isn\'t confirmed inside the district, so this can\'t be approved.';

    public const SHARED_LOGIN = 'Not available on the shared demo account: it would change the shop for everyone.';

    public function __construct(private DistrictCheck $districts, private DcLicences $licences, private ShopConfirmations $confirmations) {}

    /** @return array<string, list<mixed>> */
    public static function rules(string $kind): array
    {
        $rules = ApplicantAnswers::rules();
        $licence = array_values(array_filter($rules['licence_number'], fn ($r) => $r !== 'required_without:no_licence'));

        return $kind === ChangeRequest::NAME
            ? ['name' => $rules['business_name'], 'legal_name' => ['required', 'string', 'max:160'], 'licence_number' => ['required', ...$licence]]
            : ['address' => $rules['address'], 'licence_number' => ['required', ...$licence]];
    }

    /** May this login ask? Its own shop, live and not closed; never the shared demo login, and not in a sandbox. */
    public static function refusalFor(User $by, Merchant $merchant): ?string
    {
        return match (true) {
            Sandbox::active(), DemoLogins::isSharedLogin($by) => self::SHARED_LOGIN,
            ! $merchant->isApprovedAndLive() || $merchant->left_at !== null => self::NOT_NOW,
            default => null,
        };
    }

    /** @param  array<string, mixed>  $data  checked with rules() */
    public function request(Merchant $merchant, User $by, string $kind, array $data, ?FormAttempt $attempt = null): ChangeRequest
    {
        if ($merchant->user_id !== $by->id || ! $by->hasRole(Role::Merchant)) {
            throw new LogicException('Only the shop\'s own login asks for a change.');
        }
        if (($no = self::refusalFor($by, $merchant)) !== null) {
            throw new InvalidArgumentException($no);
        }
        $old = $merchant->only(self::FIELDS[$kind]);
        $new = array_map(fn ($v) => trim((string) $v), array_intersect_key($data, $old));
        $new['licence_number'] = ApplicantAnswers::licence($new['licence_number']);
        if ($new == $old) {
            throw new InvalidArgumentException(self::NOTHING_NEW);
        }
        if (ChangeRequest::where('merchant_id', $merchant->id)->where('status', ChangeRequest::REQUESTED)->exists()) {
            throw new InvalidArgumentException(self::ONE_AT_A_TIME);
        }

        // DC is asked outside the transaction.
        $new = $this->checked($merchant, $kind, $new);
        if ($kind === ChangeRequest::ADDRESS && $new['inside_district'] === false) {
            throw new InvalidArgumentException(self::OUTSIDE);
        }

        try {
            return DB::transaction(function () use ($merchant, $by, $kind, $old, $new, $attempt) {
                $made = ChangeRequest::create(['merchant_id' => $merchant->id, 'kind' => $kind, 'old_details' => $old, 'new_details' => $new,
                    'status' => ChangeRequest::REQUESTED, 'requested_by_user_id' => $by->id]);
                $attempt?->finish(['id' => $made->id]);

                return $made;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException(self::ONE_AT_A_TIME);
        }
    }

    /** The shop changes its mind. */
    public function withdraw(ChangeRequest $change, User $by): void
    {
        if ($change->merchant->user_id !== $by->id) {
            throw new LogicException('Only the shop\'s own login withdraws its request.');
        }
        $this->decide($change, ChangeRequest::WITHDRAWN, null, null);
    }

    /** The checks again, for the reviewer: DC may have been down. */
    public function recheck(ChangeRequest $change, User $by): void
    {
        $this->ensureReviewer($change, $by);
        if (! $change->isOpen()) {
            throw new InvalidArgumentException(self::ALREADY_DECIDED);
        }
        $new = $this->checked($change->merchant, $change->kind, array_intersect_key($change->new_details, $change->old_details));
        if (ChangeRequest::whereKey($change->id)->where('status', ChangeRequest::REQUESTED)->update(['new_details' => json_encode($new)]) !== 1) {
            throw new InvalidArgumentException(self::ALREADY_DECIDED);
        }
    }

    /**
     * @param  string  $seen  key() of what the page showed
     * @param  array<string, string>  $explanations  check => why it is accepted
     */
    public function approve(ChangeRequest $change, User $by, string $reason, string $seen, array $explanations = []): void
    {
        $this->ensureReviewer($change, $by);
        $reason = self::reason($reason);

        DB::transaction(function () use ($change, $by, $reason, $seen, $explanations) {
            $shop = Merchant::whereKey($change->merchant_id)->lockForUpdate()->firstOrFail();
            $fresh = ChangeRequest::whereKey($change->id)->lockForUpdate()->firstOrFail();
            match (true) {
                ! $fresh->isOpen() => throw new InvalidArgumentException(self::ALREADY_DECIDED),
                $shop->left_at !== null => throw new InvalidArgumentException(ShopStatus::CLOSED),
                ! hash_equals(self::key($fresh->setRelation('merchant', $shop)), $seen) => throw new InvalidArgumentException(self::SEEN_CHANGED),
                self::blocked($fresh) !== null => throw new InvalidArgumentException(self::blocked($fresh)),
                self::unexplained($fresh, $explanations) !== [] => throw new InvalidArgumentException('Say why you approve with a line open.'),
                default => null,
            };
            $new = $fresh->new_details;
            $shop->forceFill(array_intersect_key($new, $fresh->old_details)
                + ($fresh->kind === ChangeRequest::ADDRESS ? ['latitude' => $new['latitude'], 'longitude' => $new['longitude']] : []))->save();   // Merchant's own hook checks the boundary once more
            $new['explanations'] = array_intersect_key($explanations, array_filter($fresh->checks(), fn ($c) => $c->needsExplanation()));
            $fresh->update(['status' => ChangeRequest::APPROVED, 'new_details' => $new, 'reason' => $reason, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);
            $this->confirmations->askAgain($shop, $by, $fresh->kind === ChangeRequest::NAME ? 'Its name changed.' : 'Its address changed.');
            AuditLog::record(AuditAction::ShopChangeApproved, $by, $shop);
        });
    }

    public function decline(ChangeRequest $change, User $by, string $reason): void
    {
        $this->ensureReviewer($change, $by);
        $this->decide($change, ChangeRequest::DECLINED, $by, self::reason($reason));
    }

    /** The shop closed: nothing is left to decide. Inside ShopStatus's transaction, with the shop locked. */
    public static function withdrawAllAt(Merchant $locked): void
    {
        ChangeRequest::where('merchant_id', $locked->id)->where('status', ChangeRequest::REQUESTED)->update(['status' => ChangeRequest::WITHDRAWN, 'decided_at' => now()]);
    }

    /** Which request, results and shop a page showed. */
    public static function key(ChangeRequest $change): string
    {
        return hash('sha256', json_encode([$change->id, $change->status, $change->new_details['checked_at'] ?? null, $change->merchant->only(array_keys(self::LABELS))]));
    }

    /** Why it can't be approved, whatever anyone writes, or null. */
    public static function blocked(ChangeRequest $change): ?string
    {
        return $change->kind === ChangeRequest::ADDRESS && ($change->new_details['inside_district'] ?? null) !== true ? self::NOT_INSIDE : null;
    }

    /** @param  array<string, string>  $explanations  @return list<string> the open lines with no explanation */
    public static function unexplained(ChangeRequest $change, array $explanations): array
    {
        return array_keys(array_filter($change->checks(),
            fn (MerchantApplicationCheck $c, string $name) => $c->needsExplanation() && mb_strlen(trim($explanations[$name] ?? '')) < 5, ARRAY_FILTER_USE_BOTH));
    }

    /** The same person, the same answer, word for word: a form sent twice. */
    public static function isRepeat(ChangeRequest $change, User $by, string $status, string $reason): bool
    {
        return $change->status === $status && $change->decided_by_user_id === $by->id && $change->reason === trim($reason);
    }

    /**
     * The new details with where they are and what the checks found: the
     * application's own checks, on an application that is never saved.
     *
     * @param  array<string, ?string>  $new
     * @return array<string, mixed>
     */
    private function checked(Merchant $merchant, string $kind, array $new): array
    {
        $own = MerchantApplication::where('merchant_id', $merchant->id)->first();
        $as = (new MerchantApplication)->forceFill([
            'id' => $own->id ?? 0, 'previous_application_id' => $own?->previous_application_id, 'merchant_id' => $merchant->id, 'user_id' => $merchant->user_id,
            'business_name' => $new['name'] ?? $merchant->name, 'legal_name' => $new['legal_name'] ?? $merchant->legal_name, 'licence_number' => $new['licence_number'],
            'address' => $new['address'] ?? $merchant->address, 'applicant_name' => $own?->applicant_name, 'applicant_role' => $own?->applicant_role, 'is_sample' => false,
        ]);

        $lines = [];
        if ($kind === ChangeRequest::ADDRESS) {
            $place = $this->districts->address(District::findOrFail($merchant->district_id), $new['address'], AddressLookup::ORIGIN_APPLICATION);
            $as->matched_address = $place->lookup->matchedAddress;
            $new += ['latitude' => $place->lookup->latitude, 'longitude' => $place->lookup->longitude, 'matched_address' => $place->lookup->matchedAddress, 'inside_district' => $place->inside];
            $lines['address'] = match (true) {
                $place->inside === true => [ApplicationChecks::PASSED, 'inside'],
                $place->inside === false => [ApplicationChecks::FAILED, 'outside'],
                $place->lookup->status === GeocodeResult::UNAVAILABLE => [ApplicationChecks::NOT_CHECKED, 'dc_down'],
                default => [ApplicationChecks::FAILED, 'not_found'],
            };
        }
        $lines += $this->licences->check($as, $as->matched_address);
        $lines['duplicates'] = ApplicationChecks::duplicates($as);

        $at = now()->toIso8601String();

        return $new + ['checked_at' => $at, 'checks' => collect($lines)
            ->map(fn (array $r, string $name) => ['name' => $name, 'result' => $r[0], 'reason' => $r[1], 'checked_at' => $at])->all()];
    }

    private function decide(ChangeRequest $change, string $status, ?User $by, ?string $reason): void
    {
        DB::transaction(function () use ($change, $status, $by, $reason) {
            $shop = Merchant::whereKey($change->merchant_id)->lockForUpdate()->firstOrFail();
            $fresh = ChangeRequest::whereKey($change->id)->lockForUpdate()->firstOrFail();
            if (! $fresh->isOpen()) {
                throw new InvalidArgumentException(self::ALREADY_DECIDED);
            }
            $fresh->update(['status' => $status, 'reason' => $reason, 'decided_by_user_id' => $by?->id, 'decided_at' => now()]);
            if ($by !== null) {
                AuditLog::record(AuditAction::ShopChangeDeclined, $by, $shop);
            }
        });
    }

    private function ensureReviewer(ChangeRequest $change, User $by): void
    {
        if (Gate::forUser($by)->denies('manage', $change->merchant)) {
            throw new LogicException('Only the shop\'s own BID admin or the platform admin decides a change.');
        }
        if (! ShopStatus::mayManage($by)) {
            throw new InvalidArgumentException(self::SHARED_LOGIN);
        }
    }

    private static function reason(string $reason): string
    {
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write at least 5 characters.');
        }

        return $reason;
    }
}
