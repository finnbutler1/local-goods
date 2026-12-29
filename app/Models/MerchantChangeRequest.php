<?php

namespace App\Models;

use App\Services\Districts\ShopChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A live shop asking for a new name or address (ADR 0058). The shop's row
 * keeps the old details until a person approves. One open request per shop:
 * open_merchant_id is worked out by the database, never written. Only
 * ShopChanges writes here.
 */
class MerchantChangeRequest extends Model
{
    public const NAME = 'name';

    public const ADDRESS = 'address';

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const KINDS = [self::NAME => 'New name', self::ADDRESS => 'New address'];

    public const STATUSES = [self::REQUESTED => 'Waiting for a person', self::APPROVED => 'Approved', self::DECLINED => 'Not approved', self::WITHDRAWN => 'Withdrawn'];

    protected $fillable = ['merchant_id', 'kind', 'old_details', 'new_details', 'status', 'requested_by_user_id', 'decided_by_user_id', 'reason', 'decided_at'];

    protected function casts(): array
    {
        return ['old_details' => 'array', 'new_details' => 'array', 'decided_at' => 'datetime'];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::REQUESTED;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status];
    }

    /** What changes: label => [old, new]. @return array<string, array{?string, ?string}> */
    public function differences(): array
    {
        $all = collect(ShopChanges::LABELS)->map(fn ($label, $key) => [$label, $this->old_details[$key] ?? null, $this->new_details[$key] ?? null]);

        return $all->filter(fn ($d) => $d[1] !== $d[2])->mapWithKeys(fn ($d) => [$d[0] => [$d[1], $d[2]]])->all();
    }

    /** The automatic checks of the new details, in order. Never saved as rows of their own. @return array<string, MerchantApplicationCheck> */
    public function checks(): array
    {
        return array_map(fn (array $c) => new MerchantApplicationCheck($c), $this->new_details['checks'] ?? []);
    }
}
