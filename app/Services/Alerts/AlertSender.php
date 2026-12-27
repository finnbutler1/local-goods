<?php

namespace App\Services\Alerts;

use App\Enums\AlertKind;
use App\Enums\EmailSendStatus;
use App\Mail\AlertEmail;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Services\Email\Outbox;
use App\Support\AlertAddress;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends alert emails (ADR 0055), always through Outbox and only from
 * alerts:check or the sample button, never while someone waits for a payment.
 *
 * Claimed first, sent after: problems are marked with their email's row inside
 * a transaction, so two runs at once can't both send. A send that fails gives
 * the problems back, for the next run. One that stopped half-way is treated as
 * failed after ten minutes: an urgent email may then come twice, never zero
 * times. The daily summary is the other way round: once at most.
 */
class AlertSender
{
    private const STOPPED_AFTER_MINUTES = 10;

    /** After this many failures in a row, wait before the next try. */
    private const FAILURES_BEFORE_WAITING = 3;

    private const WAIT_MINUTES = 30;

    public function __construct(private Outbox $outbox, private DailySummary $summary) {}

    public static function on(): bool
    {
        return AlertAddress::whyOff() === null;
    }

    /** Everything that is due now. */
    public function sendDue(): void
    {
        if (! self::on()) {
            return;
        }
        $this->giveBackStopped();
        if ($this->shouldWait()) {
            return;
        }

        $new = fn () => AlertProblem::open()->where('level', AlertProblem::URGENT)->whereNull('start_email_id')->whereNull('clear_since');
        // Money and outages first, and never limited.
        $this->sendAbout(AlertSend::URGENT, 'start_email_id', fn () => $new()->where('kind', '!=', AlertKind::AppError), fn ($problems) => AlertWriter::started($problems));
        $this->sendAppErrors($new);
        $this->sendAbout(AlertSend::FIXED, 'fixed_email_id', fn () => AlertProblem::whereNotIn('kind', AlertKind::notices())->whereNotNull('fixed_at')->where('fixed_at', '>=', now()->subDays(2))->whereNotNull('start_email_id')->whereNull('fixed_email_id'),
            fn ($problems) => AlertWriter::fixed($problems));
        $this->sendSummary();
    }

    /** The sample button: the same way out as a real alert. The record says how it went. */
    public function sendSample(): AlertSend
    {
        $email = $this->record(AlertSend::SAMPLE, 'sample:'.Str::uuid());

        $this->deliver($email, AlertWriter::sample());

        return $email;
    }

    /** Only these have a daily limit, counted in DC days. Past it they are left to the summary. */
    private function sendAppErrors(callable $new): void
    {
        $limit = (int) config('alerts.app_error_emails_per_day');
        $sent = AlertSend::where('kind', AlertSend::APP_ERRORS)->whereIn('status', [AlertSend::SENT, AlertSend::SENDING])
            ->where('created_at', '>=', CarbonImmutable::now(config('alerts.timezone'))->startOfDay()->utc())->count();
        $due = fn () => $new()->where('kind', AlertKind::AppError);
        if ($sent >= $limit) {
            $due()->update(['level' => AlertProblem::SUMMARY_ONLY]);

            return;
        }
        $this->sendAbout(AlertSend::APP_ERRORS, 'start_email_id', $due, fn ($problems) => AlertWriter::started($problems, $sent + 1 === $limit ? $limit : 0));
    }

    private function sendAbout(string $kind, string $column, callable $due, callable $write): void
    {
        [$email, $problems] = DB::transaction(function () use ($kind, $column, $due) {
            $problems = $due()->orderBy('id')->lockForUpdate()->get();
            if ($problems->isEmpty()) {
                return [null, $problems];
            }
            $email = $this->record($kind, $kind.':'.Str::uuid());
            AlertProblem::whereKey($problems->modelKeys())->update([$column => $email->id]);

            return [$email, $problems];
        });

        if ($email !== null && ! $this->deliver($email, fn () => $write($problems))) {
            $this->giveBack($email);
        }
    }

    /** From 8:00 AM in DC, whatever the clock change does, or at the next run that day. The date is the unique key. */
    private function sendSummary(): void
    {
        $dc = CarbonImmutable::now(config('alerts.timezone'));
        if ($dc->hour < (int) config('alerts.summary_hour')) {
            return;
        }
        $key = 'summary:'.$dc->toDateString();
        $now = now();
        $claimed = AlertSend::insertOrIgnore([['key' => $key, 'kind' => AlertSend::SUMMARY, 'status' => AlertSend::SENDING, 'attempts' => 1, 'attempted_at' => $now, 'created_at' => $now, 'updated_at' => $now]]) === 1
            // Tried and clearly not sent: again. "Sending" is never taken over, so it can't go twice.
            || AlertSend::where('key', $key)->whereIn('status', AlertSend::NOT_SENT)->update(['status' => AlertSend::SENDING, 'attempts' => DB::raw('attempts + 1'), 'attempted_at' => $now, 'updated_at' => $now]) === 1;
        if ($claimed) {
            $this->deliver(AlertSend::where('key', $key)->sole(), fn () => $this->summary->write($dc));
        }
    }

    private function record(string $kind, string $key): AlertSend
    {
        return AlertSend::create(['key' => $key, 'kind' => $kind, 'status' => AlertSend::SENDING, 'attempts' => 1, 'attempted_at' => now()]);
    }

    /** @param  AlertEmail|callable(): AlertEmail  $mail */
    private function deliver(AlertSend $email, AlertEmail|callable $mail): bool
    {
        try {
            $status = self::on() ? match ($this->outbox->send($mail instanceof AlertEmail ? $mail : $mail(), (string) AlertAddress::get())) {
                EmailSendStatus::Sent => AlertSend::SENT,
                EmailSendStatus::Refused => AlertSend::REFUSED,
                EmailSendStatus::Failed => AlertSend::SERVICE_FAILED,
                default => AlertSend::FAILED,
            } : AlertSend::FAILED;
        } catch (Throwable $e) {
            report($e);
            $status = AlertSend::FAILED;
        }
        $email->update(['status' => $status] + ($status === AlertSend::SENT ? ['sent_at' => now()] : []));

        return $status === AlertSend::SENT;
    }

    private function giveBack(AlertSend $email): void
    {
        AlertProblem::where('start_email_id', $email->id)->update(['start_email_id' => null]);
        AlertProblem::where('fixed_email_id', $email->id)->update(['fixed_email_id' => null]);
    }

    private function giveBackStopped(): void
    {
        $stopped = AlertSend::whereIn('kind', [AlertSend::URGENT, AlertSend::APP_ERRORS, AlertSend::FIXED])->where('status', AlertSend::SENDING)
            ->where('attempted_at', '<', now()->subMinutes(self::STOPPED_AFTER_MINUTES))->get();
        foreach ($stopped as $email) {
            $email->update(['status' => AlertSend::FAILED]);
            $this->giveBack($email);
        }
    }

    /** Email down for hours: one try every half hour, not every five minutes. */
    private function shouldWait(): bool
    {
        $last = AlertSend::where('status', '!=', AlertSend::SENDING)->latest('attempted_at')->latest('id')->limit(self::FAILURES_BEFORE_WAITING)->get();

        return $last->count() === self::FAILURES_BEFORE_WAITING && $last->every(fn (AlertSend $e) => in_array($e->status, AlertSend::NOT_SENT, true))
            && $last->first()->attempted_at->gt(now()->subMinutes(self::WAIT_MINUTES));
    }
}
