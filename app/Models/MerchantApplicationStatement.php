<?php

namespace App\Models;

use App\Services\Districts\SignedStatement;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One signature on a merchant application, with the exact answers signed for (ADR 0058). Append-only; only SignedStatement writes one. */
class MerchantApplicationStatement extends Model
{
    public $timestamps = false;

    protected $fillable = ['merchant_application_id', 'name', 'role', 'wording_version', 'answers', 'signed_at'];

    protected function casts(): array
    {
        return ['answers' => 'array', 'signed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A signed statement is never edited.'));
        static::deleting(fn () => throw new LogicException('A signed statement is never deleted on its own.'));
    }

    public function wording(): string
    {
        return SignedStatement::WORDINGS[$this->wording_version];
    }
}
