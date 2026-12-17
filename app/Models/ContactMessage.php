<?php

namespace App\Models;

use App\Enums\ContactSenderType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A message from the public Contact page. Read only by the platform admin
 * (/admin/contact), who may reply from there when email is on (ADR 0047
 * step 10; ContactReply). The message itself is never forwarded anywhere. No
 * IP address or browser details are kept; `contact:purge` deletes messages
 * older than 12 months, and their replies with them.
 */
class ContactMessage extends Model
{
    // read_at is set only by the platform admin's inbox.
    protected $fillable = ['name', 'email', 'organisation', 'sender_type', 'message', 'utm_source', 'utm_medium', 'utm_campaign'];

    protected function casts(): array
    {
        return [
            'sender_type' => ContactSenderType::class,
            'read_at' => 'datetime',
        ];
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ContactReply::class)->orderBy('id');
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    /** "utm_source=…, utm_medium=…" for the values that were given, or null. */
    public function campaignSummary(): ?string
    {
        $parts = array_filter([
            'source' => $this->utm_source,
            'medium' => $this->utm_medium,
            'campaign' => $this->utm_campaign,
        ], fn ($v) => filled($v));

        if ($parts === []) {
            return null;
        }

        return implode(' · ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($parts), $parts));
    }
}
