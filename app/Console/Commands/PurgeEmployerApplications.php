<?php

namespace App\Console\Commands;

use App\Models\EmployerApplication;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deletes employer applications, with their steps (ADR 0047 step 8):
 *
 * - declined: config('retention.application_months') (12) after the decision;
 * - never decided: the same, after it was sent;
 * - approved but no HR admin ever set up a sign-in: config('retention.
 *   employer_application_abandoned_days') (90) after the last invite
 *   expired (if the invite is already gone, its expiry is worked out from
 *   when it was last made: config('invitations.days') after that);
 * - active (an HR admin signed in): kept with the employer record.
 *
 * Only the application and its steps go. The employer an approval created
 * stays: it is the organization's record, not the applicant's personal
 * data. Terms acceptances are never purged here (kept with the employer).
 *
 * Query-builder deletes on purpose: the step log refuses deletes through
 * its model, and retention is the one sanctioned exception. Runs daily
 * from the scheduler; prints counts only.
 */
class PurgeEmployerApplications extends Command
{
    protected $signature = 'employer-applications:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete declined, undecided and abandoned employer applications when their time is up';

    public function handle(): int
    {
        $months = (int) config('retention.application_months', 12);
        $days = (int) config('retention.employer_application_abandoned_days', 90);
        $cutoff = now()->subMonths($months);

        $decidedAt = DB::table('employer_application_events')
            ->select('employer_application_id', DB::raw('MAX(created_at) as decided_at'))
            ->where('to_status', EmployerApplication::DECLINED)
            ->groupBy('employer_application_id');

        $declined = DB::table('employer_applications')
            ->joinSub($decidedAt, 'decided', 'decided.employer_application_id', '=', 'employer_applications.id')
            ->where('employer_applications.status', EmployerApplication::DECLINED)
            ->where('decided.decided_at', '<', $cutoff)
            ->pluck('employer_applications.id');

        $undecided = DB::table('employer_applications')
            ->where('status', EmployerApplication::APPLIED)->where('created_at', '<', $cutoff)->pluck('id');

        $abandoned = DB::table('employer_applications')
            ->leftJoin('invitations', 'invitations.id', '=', 'employer_applications.invitation_id')
            ->where('employer_applications.status', EmployerApplication::APPROVED)
            ->get(['employer_applications.id', 'employer_applications.updated_at', 'invitations.expires_at'])
            ->filter(function ($row) use ($days) {
                $expired = $row->expires_at !== null
                    ? Carbon::parse($row->expires_at)
                    : Carbon::parse($row->updated_at)->addDays((int) config('invitations.days', 7));

                return $expired->addDays($days)->lessThan(now());
            })
            ->pluck('id');

        $ids = $declined->merge($undecided)->merge($abandoned)->unique()->values();
        $events = DB::table('employer_application_events')->whereIn('employer_application_id', $ids);
        $counts = [$declined->count(), $undecided->count(), $abandoned->count(), $events->count()];

        if (! $this->option('dry-run') && $ids->isNotEmpty()) {
            DB::transaction(function () use ($events, $ids) {
                $events->delete();
                DB::table('employer_applications')->whereIn('id', $ids)->delete();
            });
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$ids->count()} employer application(s) with {$counts[3]} step(s): {$counts[0]} declined more than {$months} months ago, "
            ."{$counts[1]} never decided after {$months} months, {$counts[2]} approved with no sign-in set up {$days} days after the invite expired. "
            .'Applications whose HR admin signed in are kept with the employer.');

        return self::SUCCESS;
    }
}
