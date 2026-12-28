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
        $promisedEnd = Carbon::parse(config('retention.applications_promised_until'), DatabaseSeeder::TIMEZONE)->addDay()->startOfDay()->utc();

        $lastSteps = DB::table('merchant_application_events')
            ->select('merchant_application_id', DB::raw('MAX(created_at) as last_step_at'))
            ->groupBy('merchant_application_id');

        $ids = DB::table('merchant_applications')
            ->leftJoinSub($lastSteps, 'steps', 'steps.merchant_application_id', '=', 'merchant_applications.id')
            ->where('merchant_applications.is_sample', false)
            ->where(function ($q) use ($cutoff, $promisedEnd) {
                $q->whereRaw('COALESCE(steps.last_step_at, merchant_applications.created_at) < ?', [$cutoff]);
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

        return self::SUCCESS;
    }
}
