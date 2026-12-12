<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One acceptance of the employer terms (ADR 0047 step 8): which version,
 * who (the login, and the full name and job title they gave), when.
 * Append-only, so a new terms version never overwrites an earlier
 * attestation. Only EmployerTerms::accept writes one.
 */
class EmployerTermsAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = ['employer_id', 'terms_version', 'accepted_by_user_id', 'accepted_by_name', 'accepted_by_title', 'accepted_at'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Terms acceptances are a record and never edited.'));
        static::deleting(fn () => throw new LogicException('Terms acceptances are a record and never deleted.'));
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_user_id');
    }
}
