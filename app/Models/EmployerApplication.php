<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An employer's request to join a district's program (ADR 0047 §3, step 8).
 * Only EmployerApplications changes its status, one step at a time, and
 * logs each step in employer_application_events. No AI is asked anything:
 * the office address is checked against the district boundary before the
 * row exists, and a person decides.
 *
 *   applied → approved → active
 *          ↘ declined
 */
class EmployerApplication extends Model
{
    public const APPLIED = 'applied';

    public const APPROVED = 'approved';

    public const ACTIVE = 'active';

    public const DECLINED = 'declined';

    /** The steps shown to the applicant, in order. Declined ends the line at step 2. */
    public const STEPS = [
        self::APPLIED => 'Applied',
        self::APPROVED => 'Approved by the district',
        self::ACTIVE => 'Sign-in set up',
    ];

    public const APPLICANT_LABEL = 'Applicant — not a Local Goods participant yet.';

    protected $fillable = [
        'organization_name', 'district_id', 'office_address', 'matched_address', 'latitude', 'longitude',
        'contact_name', 'contact_title', 'contact_email', 'headcount', 'status', 'status_token_hash',
        'prototype_acknowledged_at', 'attested_at', 'terms_version',
    ];

    protected $hidden = ['status_token_hash'];

    protected function casts(): array
    {
        return [
            'prototype_acknowledged_at' => 'datetime',
            'attested_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'headcount' => 'integer',
        ];
    }

    /** Applications to join $district (ADR 0047 §2.3). */
    public function scopeInDistrict(Builder $query, District|int $district): void
    {
        $query->where('district_id', $district instanceof District ? $district->id : $district);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(EmployerApplicationEvent::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::APPLIED;
    }

    /** 1 to 3, the step the applicant is on now. */
    public function stepNumber(): int
    {
        return match ($this->status) {
            self::APPLIED, self::DECLINED => 2,
            self::APPROVED, self::ACTIVE => 3,
            default => 1,
        };
    }

    public function stepSentence(): string
    {
        return match ($this->status) {
            self::APPLIED => 'Step 2 of 3: waiting for the district to review it.',
            self::DECLINED => 'Step 2 of 3: the district declined this application.',
            self::APPROVED => 'Step 3 of 3: approved. Set up your sign-in.',
            self::ACTIVE => 'Done: your sign-in is set up. Sign in to continue.',
            default => 'Step 1 of 3.',
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::APPLIED => 'Waiting for review',
            self::APPROVED => 'Approved, sign-in not set up yet',
            self::ACTIVE => 'Approved, sign-in set up',
            self::DECLINED => 'Declined',
            default => $this->status,
        };
    }

    /** "j…@example.com" for read-only viewers. */
    public function maskedEmail(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->contact_email, 2), 2, '');

        return mb_substr($local, 0, 1).'…@'.$domain;
    }
}
