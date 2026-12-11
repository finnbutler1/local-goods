<?php

namespace App\Models;

use App\Services\Districts\DemoWorld;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The organization that runs a district (ADR 0047 decision 1: one BID per
 * district, linked by bids.district_id). A district with no bids row has no
 * BID partner (decision 15).
 */
class Bid extends Model
{
    protected $fillable = ['name', 'city', 'district_id', 'is_demo'];

    protected function casts(): array
    {
        return ['is_demo' => 'boolean'];
    }

    /** Always the same world (demo or real) as its district (ADR 0047 step 3). */
    protected static function booted(): void
    {
        static::saving(fn (Bid $bid) => DemoWorld::sync($bid));
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function employers(): HasMany
    {
        return $this->hasMany(Employer::class);
    }

    public function merchants(): HasMany
    {
        return $this->hasMany(Merchant::class);
    }
}
