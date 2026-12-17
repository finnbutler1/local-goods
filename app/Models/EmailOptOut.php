<?php

namespace App\Models;

use App\Enums\EmailCategory;
use Illuminate\Database\Eloquent\Model;

/**
 * An optional email category turned off for one address (ADR 0047 step 10),
 * by a keyed hash of the address (EmailHash). Changed only by EmailOptOuts.
 * Kept until the person turns that email back on.
 */
class EmailOptOut extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'category' => EmailCategory::class,
            'created_at' => 'datetime',
        ];
    }
}
