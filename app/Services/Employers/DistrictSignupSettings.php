<?php

namespace App\Services\Employers;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\District;
use App\Models\DistrictSignupChange;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Opens or closes a district to the employer sign-up form (ADR 0047 step 8)
 * or to the merchant Apply to join form (step 9, kind "merchant").
 * Platform admin only, with a reason, logged append-only in
 * district_signup_changes.
 *
 * Employer sign-up: real districts only; a demo district is never opened
 * (the sandbox has its own form). Merchant applications: real or demo; the
 * demo district has been open since Apply to join began.
 */
class DistrictSignupSettings
{
    public const DEMO_DISTRICT = 'A demo district can\'t be opened to employer sign-up. Try it yourself has its own sign-up form.';

    public const ALREADY = 'Nothing changed: the district is already %s.';

    private const COLUMN = [
        DistrictSignupChange::KIND_EMPLOYER => 'employer_signup_opened_at',
        DistrictSignupChange::KIND_MERCHANT => 'merchant_applications_opened_at',
    ];

    public function set(User $by, District $district, bool $open, string $reason, string $kind = DistrictSignupChange::KIND_EMPLOYER): DistrictSignupChange
    {
        $column = self::COLUMN[$kind] ?? throw new LogicException("Unknown kind of switch: {$kind}.");
        if (! $by->hasRole(Role::PlatformAdmin) || $by->isReadOnly()) {
            throw new LogicException('Only the platform admin opens or closes a district to employer sign-up or merchant applications.');
        }
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write a reason (at least 5 characters).');
        }
        if ($open && $district->is_demo && $kind === DistrictSignupChange::KIND_EMPLOYER) {
            throw new InvalidArgumentException(self::DEMO_DISTRICT);
        }

        return DB::transaction(function () use ($by, $district, $open, $reason, $kind, $column) {
            $row = District::whereKey($district->id)->lockForUpdate()->firstOrFail();
            if (($row->{$column} !== null) === $open) {
                throw new InvalidArgumentException(sprintf(self::ALREADY, $open ? 'open' : 'closed'));
            }
            $row->forceFill([$column => $open ? now() : null])->save();

            AuditLog::record(AuditAction::DistrictSignupChanged, $by, $row, ['kind' => $kind, 'change' => $open ? DistrictSignupChange::OPENED : DistrictSignupChange::CLOSED]);

            return DistrictSignupChange::create([
                'district_id' => $district->id, 'kind' => $kind, 'action' => $open ? DistrictSignupChange::OPENED : DistrictSignupChange::CLOSED,
                'reason' => $reason, 'changed_by_user_id' => $by->id,
            ]);
        });
    }
}
