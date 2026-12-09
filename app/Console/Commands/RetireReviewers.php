<?php

namespace App\Console\Commands;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\User;
use App\Services\ReviewerLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * After judging: disables every reviewer (judge) account, and from
 * config('retention.reviewers_anonymize_after') on, with --anonymize,
 * replaces each named reviewer's name and email with "Reviewer #<id>" and an
 * address that can't receive mail. Never deletes an account: deleting one
 * would also delete its feedback and adjudication votes (cascading foreign
 * keys). The shared Public judge account is disabled but not renamed: it
 * names no one, and demo:seed-accounts keeps its name.
 *
 * Run by hand only (never scheduled), a dry run unless --apply. Prints
 * counts only, never a name or email.
 */
class RetireReviewers extends Command
{
    public const RETIRED_DOMAIN = 'retired.invalid';

    protected $signature = 'reviewers:retire
        {--anonymize : Also remove names and emails (refused before the date in config/retention.php)}
        {--apply : Write the change (without it, nothing is written)}';

    protected $description = 'Disable reviewer accounts after judging; with --anonymize, remove their names and emails (dry run unless --apply)';

    public function handle(ReviewerLinks $links): int
    {
        if (! $links->hasEnded()) {
            $this->error('Refused: judging has not ended yet. Nothing was written.');

            return self::FAILURE;
        }

        $anonymizeAfter = Carbon::parse(config('retention.reviewers_anonymize_after'), $links->endsAt()->getTimezone())->startOfDay();
        if ($this->option('anonymize') && now()->lessThan($anonymizeAfter)) {
            $this->error('Refused: names and emails are removed on or after '.$anonymizeAfter->format('F j, Y').'. Nothing was written.');

            return self::FAILURE;
        }

        $reviewers = User::where('role', Role::Judge)->orderBy('id')->get();
        $toDisable = $reviewers->filter(fn (User $u) => ! $u->isRevoked());
        $toAnonymize = $this->option('anonymize')
            ? $reviewers->filter(fn (User $u) => $u->reviewer_type !== ReviewerType::Public && ! str_ends_with((string) $u->email, '@'.self::RETIRED_DOMAIN))
            : collect();

        if ($this->option('apply')) {
            DB::transaction(function () use ($links, $toDisable, $toAnonymize) {
                $toDisable->each(fn (User $u) => $links->revoke($u));
                $toAnonymize->each(fn (User $u) => $u->forceFill([
                    'name' => 'Reviewer #'.$u->id,
                    'email' => 'reviewer-'.$u->id.'@'.self::RETIRED_DOMAIN,
                    'invite_token_hash' => null,
                ])->save());
            });
        }

        $applied = (bool) $this->option('apply');
        $this->info(($applied ? 'Disabled' : 'Would disable')." {$toDisable->count()} of {$reviewers->count()} reviewer account(s).");
        if ($this->option('anonymize')) {
            $this->info(($applied ? 'Removed' : 'Would remove')." the name and email of {$toAnonymize->count()} reviewer account(s). No account, feedback or vote is deleted.");
        }
        if (! $applied) {
            $this->info('Dry run: nothing was written. Add --apply to make the change.');
        }

        return self::SUCCESS;
    }
}
