<?php

namespace App\Console\Commands;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deletes merchant applications, with their steps, 12 months after their
 * last step (config('retention.application_months'): the newest status
 * change, or when it was sent). Applications sent on or before
 * config('retention.applications_promised_until') (the date /privacy and the
 * Apply form promised until 2026-12-09) are deleted once that date has
 * passed. Sample applications are kept. A merchant made from a deleted
 * application stays; only the application and its steps go. A request to
 * delete one sooner is handled by hand.
 *
 * Since ADR 0058 the application of a shop that joined is part of the shop's
 * record: it is kept while the shop is here and financial_record_years after
 * it left (except those sent in 2026, or never signed for, which were promised
 * gone sooner). Then the shop's
 * own legal name and license number are cleared, and its requests and
 * suspensions deleted. A shop that never finished joining loses its legal
 * name and license number once its application is gone and the months are up.
 *
 * Query-builder deletes on purpose: the step log refuses deletes through
 * its model, and this retention clean-up is the one sanctioned exception
 * (like DemoResetter). Runs daily from the scheduler; prints counts only.
 * Address lookups are purged by address-lookups:purge.
 */
class PurgeApplications extends Command
{
    protected $signature = 'applications:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete merchant applications 12 months after their last step';

    public function handle(): int
    {
        $months = (int) config('retention.application_months', 12);
        $cutoff = now()->subMonths($months);
        $years = (int) config('retention.financial_record_years', 7);
        $leftBefore = now()->subYears($years);
        $promisedEnd = Carbon::parse(config('retention.applications_promised_until'), DatabaseSeeder::TIMEZONE)->addDay()->startOfDay()->utc();

        $lastSteps = DB::table('merchant_application_events')
            ->select('merchant_application_id', DB::raw('MAX(created_at) as last_step_at'))
            ->groupBy('merchant_application_id');

        $ids = DB::table('merchant_applications')
            ->leftJoinSub($lastSteps, 'steps', 'steps.merchant_application_id', '=', 'merchant_applications.id')
            ->leftJoin('merchants', 'merchants.id', '=', 'merchant_applications.merchant_id')
            ->where('merchant_applications.is_sample', false)
            ->where(function ($q) use ($cutoff, $promisedEnd, $leftBefore) {
                // Never joined, no shop at all, or sent on the form from before ADR 0058, which promised these months to everyone.
                $q->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('merchants.live_at')
                    ->orWhereNotIn('merchant_applications.id', DB::table('merchant_application_statements')->select('merchant_application_id')))
                    ->whereRaw('COALESCE(steps.last_step_at, merchant_applications.created_at) < ?', [$cutoff]));
                $q->orWhere(fn ($q) => $q->whereNotNull('merchants.live_at')->where('merchants.left_at', '<', $leftBefore));
                if (now()->greaterThanOrEqualTo($promisedEnd)) {
                    $q->orWhere('merchant_applications.created_at', '<', $promisedEnd);
                }
            })
            ->pluck('merchant_applications.id');

        $events = DB::table('merchant_application_events')->whereIn('merchant_application_id', $ids);
        $counts = [$ids->count(), $events->count()];

        if (! $this->option('dry-run') && $counts[0] > 0) {
            DB::transaction(function () use ($events, $ids) {
                foreach (['merchant_application_checks', 'merchant_application_statements'] as $table) {
                    DB::table($table)->whereIn('merchant_application_id', $ids)->delete();
                }
                $events->delete();
                DB::table('merchant_applications')->whereIn('id', $ids)->delete();
            });
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$counts[0]} merchant application(s) with {$counts[1]} step(s): last step more than {$months} months ago, or sent on or before "
            .Carbon::parse(config('retention.applications_promised_until'))->format('F j, Y').' once that date has passed. Sample applications are kept.');

        $this->clearShops($cutoff, $leftBefore, $years);

        return self::SUCCESS;
    }

    /** The names a shop gave us, once there is no more reason to keep them. Its trading name stays on the money records. */
    private function clearShops(Carbon $cutoff, Carbon $leftBefore, int $years): void
    {
        $gone = DB::table('merchants')->where('left_at', '<', $leftBefore)->pluck('id');
        $neverJoined = DB::table('merchants')->whereNull('live_at')->where('district_approved_at', '<', $cutoff)
            ->whereNotIn('id', DB::table('merchant_applications')->whereNotNull('merchant_id')->select('merchant_id'))->pluck('id');
        $names = DB::table('merchants')->whereIn('id', $gone->merge($neverJoined))
            ->where(fn ($q) => $q->whereNotNull('legal_name')->orWhereNotNull('licence_number'));
        $requests = DB::table('merchant_change_requests')->whereIn('merchant_id', $gone);
        $changes = DB::table('merchant_status_changes')->whereIn('merchant_id', $gone);
        $counts = [$names->count(), $requests->count(), $changes->count()];

        if (! $this->option('dry-run') && array_sum($counts) > 0) {
            DB::transaction(function () use ($names, $requests, $changes) {
                $requests->delete();
                $changes->delete();
                $names->update(['legal_name' => null, 'licence_number' => null]);
            });
        }

        $this->info(($this->option('dry-run') ? 'Would clear' : 'Cleared')." the legal name and license number of {$counts[0]} shop(s) that never joined or left more than {$years} years ago, "
            ."and {$counts[1]} request(s) and {$counts[2]} suspension or check line(s) of shops that left that long ago.");
    }
}
