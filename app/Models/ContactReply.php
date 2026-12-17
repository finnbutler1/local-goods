<?php

namespace App\Models;

use App\Enums\EmailSendStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply the platform admin sent from the contact inbox (ADR 0047 step 10):
 * who, when, the text and whether it went out. Deleted with its message
 * (contact:purge, cascade).
 */
class ContactReply extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => EmailSendStatus::class];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ContactMessage::class, 'contact_message_id');
    }

    public function repliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by_user_id');
    }
}
