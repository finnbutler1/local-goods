<?php

namespace App\Models;

use App\Enums\EmailSendStatus;
use App\Enums\EmailType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the send log (ADR 0047 step 10): which kind of email, to whom
 * (a login's id, or a keyed hash of the address), when, and what happened.
 * Never the address or the body. Written only by Outbox; deleted after
 * retention.email_send_days by email-sends:purge.
 */
class EmailSend extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => EmailType::class,
            'status' => EmailSendStatus::class,
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
