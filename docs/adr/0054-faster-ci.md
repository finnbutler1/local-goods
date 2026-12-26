# 0054. Faster CI with the same tests

**Status:** Accepted (Finn, 2026-12-26). Built on `faster-ci`, not pushed yet. Two parallel processes (step 8) are not built.

## Context

CI had gone from about 30 minutes to 2 hours, nearly all of it in Tests (MySQL). Measured on GitHub on 2026-12-26:

- The last 20 runs took 43 to 125 minutes for MySQL (median 74) and 13 to 33 for SQLite. The same commit took 52 and
  83 minutes, so one run before and one after prove little: compare medians.
- December to the 25th used about 6,300 minutes (estimated from job times). Dependabot was about a third. About 950
  went on running one commit twice, once for the push and once for its pull request.
- About 250 test files loaded the whole demo again for each test. 52 files rebuild the database for each test, and each
  one made the next ordinary test rebuild it too.

## Decision

1. **CI runs on pushes to `main` and on pull requests only.** A pull request runs its own commit, not GitHub's trial
   merge, so green means that commit. A newer push cancels the older run. Every job has a time limit.
2. **The CI MySQL keeps its data in memory** and doesn't wait for the disk. The version, locking, isolation and SQL mode are
   unchanged. This is for that throwaway database only.
3. **Tests that rebuild the database run together, last** (suite `OwnDatabase` in `phpunit.xml`). `TestSuitesTest` fails if
   a test file is in the wrong suite, in two or in none.
4. **MySQL-only tests carry `#[OnlyOnMysql]`** and are skipped elsewhere before a database is built. The MySQL job runs with
   `--fail-on-skipped`, so they can't be skipped there unnoticed.
5. **The demo data is loaded once per date and shared** (`Tests\Concerns\LoadsDemoDataOnce`). `$this->seed(DatabaseSeeder::class)`
   moves the test to a second database that already holds the data, and everything it does is rolled back. No test changed
   for this.
6. **Dependabot opens one grouped pull request a month** for each of Composer, npm and Actions. Security updates are a GitHub
   setting and still come at once.

7. **The package audits run first** (added 2026-12-26). The Composer job runs `scripts/check-advisories.sh`, which audits the
   PHP and the JavaScript packages, and both test jobs wait for it. A new advisory had failed a run only after the tests
   had used up to an hour. The script also runs locally, before a push. The cached boot smoke job doesn't wait.

The deploy script is unchanged: all four jobs must be green on the exact commit. A cancelled or skipped job isn't green.

## Keeping the tests as strict as before

- A test shares the data only if a real load would give the same: the same clock, unchanged settings, nothing written yet,
  no fake events or queue. Otherwise it loads for real, and so do the tests of the seed and Reset demo.
- A test on the real clock gets data at most an hour old and from the same day in Washington.
- Ids in the shared data start at 70,001 and differ by table, so a test that assumes id 1 fails. On SQLite that is stricter than before.
- At the end of the run the shared data is compared with its first copy, and a difference fails the run.
- `SharedDemoDataTest` compares it with a real load, row by row.

## Checked

Full runs of the old and new code on one Mac, 2026-12-26, compared test by test:

- **SQLite:** 26.5 to 14.6 minutes. 3,623 passed and 89 skipped before; 3,629 and 89 after.
- **MySQL:** 57.5 to 34.0 minutes. 3,712 passed before, 3,718 after, none skipped.
- The seven new names are `SharedDemoDataTest` (5), `TestSuitesTest` and the renamed Dependabot test, whose old name is the
  only one gone. No other test changed result.
- Assertion counts are the same except in two places. One MySQL-only test now skips on SQLite before its set-up assertions.
  `DisputesTest::test_no_order_of_events_takes_back_more_than_was_paid` varies a little from run to run on MySQL; the old
  code does too (three runs). Why is not known. It always passes.
- With four rules broken on purpose, 2,823 tests were run on the old and the new code: the same 27 failed.
- A lock removed, a migration changed, a test that commits to the shared data and a test file in the wrong suite each failed.

Other work ran at the same time, so the minutes are rough. The times on GitHub are not measured yet.

## Consequences

- If the Composer job fails, GitHub marks both test jobs "skipped", and the deploy script refuses that commit by name.
- Every green run takes about a minute longer, because the tests start after the Composer job.
- A branch with no pull request gets no CI and can't be deployed.
- Two quick pushes to `main` cancel the first one's CI. To deploy that older commit, run its CI again.
- If a local MySQL run is killed, databases named `testing_demo_…` can stay on the throwaway server. Drop them before the next run.
- If MySQL still takes over 40 minutes on GitHub, the next step is two parallel processes (step 8).
