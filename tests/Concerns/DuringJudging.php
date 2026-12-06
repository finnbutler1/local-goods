<?php

namespace Tests\Concerns;

use Illuminate\Support\Carbon;

/**
 * For tests of what judges see and do while judging is open. Magic links and
 * judge sessions end at JUDGING_ENDS_AT (ReviewerLinks::endsAt), so without
 * this those tests start failing on the calendar once that date has passed.
 * Moves the end date to a year after the test's "now"; a test that sets its
 * own end date or clock afterwards still wins. Laravel runs
 * setUpDuringJudging() for every test in a class that uses this trait.
 *
 * Links and open sessions answering 410 after the end date are proved on a
 * fixed clock by ReviewerMagicLinkTest
 * (test_the_link_ends_when_judging_ends_and_so_do_open_sessions,
 * test_the_end_date_comes_from_judging_ends_at), which doesn't use this.
 */
trait DuringJudging
{
    protected function setUpDuringJudging(): void
    {
        config(['reviewers.judging_ends_at' => Carbon::now(config('reviewers.timezone'))->addYear()->format('Y-m-d H:i')]);
    }
}
