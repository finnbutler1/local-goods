<?php

namespace App\Services\Employers;

use App\Enums\Role;
use App\Models\District;
use App\Models\DistrictSignupChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Opens or closes a real district to the employer sign-up form (ADR 0047
 * step 8). Platform admin only, with a reason, logged append-only in
 * district_signup_changes. A demo district is never opened: the live form
 * only ever offers real districts (the sandbox has its own form).
 */
class DistrictSignupSettings
{
    public const DEMO_DISTRICT = 'A demo district can\'t be opened to employer sign-up. Try it yourself has its own sign-up form.';

    public const ALREADY = 'Nothing changed: the district is already %s.';

    public function set(User $by, District $district, bool $open, string $reason): DistrictSignupChange
    {
        if (! $by->hasRole(Role::PlatformAdmin) || $by->isReadOnly()) {
            throw new LogicException('Only the platform admin opens or closes a district to employer sign-up.');
        }
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write a reason (at least 5 characters).');
        }
        if ($open && $district->is_demo) {
            throw new InvalidArgumentException(self::DEMO_DISTRICT);
        }

        return DB::transaction(function () use ($by, $district, $open, $reason) {
            $row = District::whereKey($district->id)->lockForUpdate()->firstOrFail();
            if (($row->employer_signup_opened_at !== null) === $open) {
                throw new InvalidArgumentException(sprintf(self::ALREADY, $open ? 'open' : 'closed'));
            }
            $row->forceFill(['employer_signup_opened_at' => $open ? now() : null])->save();

            return DistrictSignupChange::create([
                'district_id' => $district->id, 'action' => $open ? DistrictSignupChange::OPENED : DistrictSignupChange::CLOSED,
                'reason' => $reason, 'changed_by_user_id' => $by->id,
            ]);
        });
    }
}
