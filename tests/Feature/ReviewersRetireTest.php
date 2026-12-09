<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\User;
use App\Services\ReviewerLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * reviewers:retire: after judging, disables every reviewer account; from
 * 2027-01-31 on, --anonymize removes named reviewers' names and emails. A dry
 * run unless --apply, never deletes an account (feedback and adjudication
 * votes would cascade), prints counts only, never touches other roles.
 */
class ReviewersRetireTest extends TestCase
{
    use RefreshDatabase;

    private User $judge;

    private User $public;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reviewers.judging_ends_at' => '2026-11-30 23:59']);
        $this->travelTo(Carbon::parse('2026-11-15 12:00', 'America/New_York'));
        [$this->judge] = app(ReviewerLinks::class)->invite('Pat Example', 'pat.judge@example.com', ReviewerType::ContestJudge);
        [$this->public] = app(ReviewerLinks::class)->invite('Public judge access', 'public-judge@example.com', ReviewerType::Public);
        $this->staff = User::factory()->role(Role::BidAdmin)->create(['name' => 'Sam Taylor', 'email' => 'sam@example.com']);
        DB::table('feedback')->insert([
            'user_id' => $this->judge->id, 'page_url' => '/judge', 'category' => 'idea', 'rating' => 4, 'severity' => 'low',
            'comment' => 'Fake feedback.', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_it_refuses_while_judging_is_still_open(): void
    {
        $this->artisan('reviewers:retire', ['--apply' => true])->expectsOutputToContain('Refused: judging has not ended yet')->assertFailed();
        $this->assertFalse($this->judge->fresh()->isRevoked());
    }

    public function test_a_dry_run_counts_and_apply_disables_only_reviewers(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00', 'America/New_York'));
        $before = User::orderBy('id')->get()->toArray();

        $this->artisan('reviewers:retire')
            ->expectsOutput('Would disable 2 of 2 reviewer account(s).')
            ->expectsOutput('Dry run: nothing was written. Add --apply to make the change.')
            ->doesntExpectOutputToContain('Pat')
            ->assertSuccessful();
        $this->assertSame($before, User::orderBy('id')->get()->toArray());

        $this->artisan('reviewers:retire', ['--apply' => true])->expectsOutput('Disabled 2 of 2 reviewer account(s).')->assertSuccessful();
        $this->assertTrue($this->judge->fresh()->isRevoked());
        $this->assertNull($this->judge->fresh()->invite_token_hash);
        $this->assertTrue($this->public->fresh()->isRevoked());
        $this->assertFalse($this->staff->fresh()->isRevoked());
        $this->assertSame('Pat Example', $this->judge->fresh()->name, 'disabling keeps the name until the anonymize date');

        $this->artisan('reviewers:retire', ['--apply' => true])->expectsOutput('Disabled 0 of 2 reviewer account(s).')->assertSuccessful();
    }

    public function test_anonymize_is_refused_before_its_date_and_then_keeps_the_rows(): void
    {
        $this->travelTo(Carbon::parse('2027-01-30 23:59', 'America/New_York'));
        $this->artisan('reviewers:retire', ['--anonymize' => true, '--apply' => true])
            ->expectsOutputToContain('Refused: names and emails are removed on or after January 31, 2027')->assertFailed();
        $this->assertSame('Pat Example', $this->judge->fresh()->name);

        $this->travelTo(Carbon::parse('2027-01-31 00:01', 'America/New_York'));
        $this->artisan('reviewers:retire', ['--anonymize' => true])->expectsOutput('Would remove the name and email of 1 reviewer account(s). No account, feedback or vote is deleted.')->assertSuccessful();
        $this->assertSame('Pat Example', $this->judge->fresh()->name);

        $this->artisan('reviewers:retire', ['--anonymize' => true, '--apply' => true])
            ->expectsOutput('Removed the name and email of 1 reviewer account(s). No account, feedback or vote is deleted.')
            ->doesntExpectOutputToContain('pat.judge')
            ->assertSuccessful();

        $judge = $this->judge->fresh();
        $this->assertSame('Reviewer #'.$judge->id, $judge->name);
        $this->assertSame('reviewer-'.$judge->id.'@retired.invalid', $judge->email);
        $this->assertTrue($judge->isRevoked());
        $this->assertSame(1, DB::table('feedback')->where('user_id', $judge->id)->count(), 'feedback stays with the account');
        $this->assertSame('Public judge access', $this->public->fresh()->name, 'the shared account names no one and keeps its name');
        $this->assertSame('Sam Taylor', $this->staff->fresh()->name);
        $this->assertSame(3, User::count(), 'nothing is deleted');
    }
}
