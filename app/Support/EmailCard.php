<?php

namespace App\Support;

use App\Enums\EmailSendStatus;
use App\Models\EmailSend;

/** The Email card on the platform admin's Home (ADR 0047 step 10): stored data only, never SES. */
class EmailCard
{
    /** @return array{on: bool, status: string, region: string, from: string, reply_to: string, counts: string} */
    public static function summary(): array
    {
        $counts = EmailSend::where('created_at', '>=', now()->subDays(7))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $parts = collect(EmailSendStatus::cases())
            ->filter(fn (EmailSendStatus $s) => (int) ($counts[$s->value] ?? 0) > 0)
            ->map(fn (EmailSendStatus $s) => ((int) $counts[$s->value]).' '.strtolower($s === EmailSendStatus::Sent ? 'sent' : $s->label()));

        return [
            'on' => EmailDelivery::active(),
            'status' => EmailDelivery::statusLabel(),
            'region' => (string) config('services.ses.region'),
            'from' => (string) config('mail.from.address'),
            'reply_to' => (string) config('mail.local_goods_reply_to'),
            'counts' => $parts->isEmpty() ? 'none' : $parts->implode(', '),
        ];
    }
}
