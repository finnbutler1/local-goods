<?php

namespace App\Models;

use App\Services\Districts\DemoWorld;
use App\Services\Eligibility\BidBoundary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Business Improvement District and its official boundary (ADR 0031).
 * The MVP has one: the Golden Triangle BID. The boundary is DC's published
 * polygon, stored with its source and dates; nothing fetches it at runtime.
 */
class District extends Model
{
    protected $fillable = [
        'name', 'slug', 'boundary_geojson', 'boundary_sha256', 'description',
        'source_name', 'source_url', 'source_edited_on', 'retrieved_on', 'is_demo',
    ];

    /** Its world can't change once anything belongs to it (ADR 0047 step 3, DemoWorld). */
    protected static function booted(): void
    {
        static::saving(fn (District $district) => DemoWorld::guardDistrict($district));
    }

    protected function casts(): array
    {
        return [
            'source_edited_on' => 'date',
            'retrieved_on' => 'date',
            'program_starts_on' => 'date',
            'employer_signup_opened_at' => 'datetime',
            'merchant_applications_opened_at' => 'datetime',
            'member_businesses' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    /** Payments of the BID annual program fee (ADR 0044). */
    public function programFeePayments(): HasMany
    {
        return $this->hasMany(BidProgramFeePayment::class);
    }

    /** Every change to the member count or program start date, newest first (ADR 0044). */
    public function programChanges(): HasMany
    {
        return $this->hasMany(DistrictProgramChange::class)->latest('id');
    }

    /** Every opening or closing to employer sign-up (step 8) or merchant applications (step 9), newest first. */
    public function signupChanges(): HasMany
    {
        return $this->hasMany(DistrictSignupChange::class)->latest('id');
    }

    /** Real districts the platform admin has opened to the employer sign-up form (ADR 0047 step 8). */
    public function scopeOpenToEmployerSignup(Builder $query): void
    {
        $query->where('is_demo', false)->whereNotNull('employer_signup_opened_at');
    }

    public function isOpenToEmployerSignup(): bool
    {
        return ! $this->is_demo && $this->employer_signup_opened_at !== null;
    }

    /**
     * Districts the platform admin has opened to the Apply to join form
     * (ADR 0047 step 9). Demo or real: the migration opened the demo
     * district, so the public form keeps working as before.
     */
    public function scopeOpenToMerchantApplications(Builder $query): void
    {
        $query->whereNotNull('merchant_applications_opened_at');
    }

    public function isOpenToMerchantApplications(): bool
    {
        return $this->merchant_applications_opened_at !== null;
    }

    private ?BidBoundary $boundary = null;

    /** "Golden Triangle": the BID's name, else the district's without " BID" (ADR 0047 step 4). */
    public function shortName(): string
    {
        return $this->bid?->name ?? preg_replace('/\s+BID$/', '', $this->name);
    }

    /** "Golden Triangle BID · Washington, DC": the header line of a page about this district. */
    public function contextLine(): string
    {
        $bid = $this->bid;

        return $bid !== null ? $bid->name.' BID · '.$bid->city : $this->name;
    }

    /** The one district of the MVP. */
    public static function default(): self
    {
        return self::where('slug', config('districts.default_slug'))->firstOrFail();
    }

    /** Point-in-polygon over the stored boundary (the same code that built the candidate list). */
    public function boundary(): BidBoundary
    {
        return $this->boundary ??= BidBoundary::fromGeoJson($this->boundary_geojson);
    }

    /**
     * The outer rings as [longitude, latitude] points, for drawing the map.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    public function outerRings(): array
    {
        return $this->boundary()->outerRings();
    }

    public function merchants(): HasMany
    {
        return $this->hasMany(Merchant::class);
    }

    /** The BID that runs it (ADR 0047), or none: a district with no BID partner. */
    public function bid(): HasOne
    {
        return $this->hasOne(Bid::class);
    }

    public function partnerships(): HasMany
    {
        return $this->hasMany(Partnership::class);
    }
}
