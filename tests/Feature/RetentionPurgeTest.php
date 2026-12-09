<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\Geo\AddressLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The daily retention purges (/privacy "How long we keep things"): each one
 * deletes only rows past their date, keeps everything newer, deletes nothing
 * with --dry-run, and prints counts, never the personal data it removes.
 * Applications: PurgeApplicationsTest; contact messages: PurgeContactMessagesTest.
 */
class RetentionPurgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_feedback_older_than_twelve_months_goes_newer_feedback_stays(): void
    {
        $user = User::factory()->role(Role::EmployerAdmin)->create();
        $row = fn (string $at, string $comment) => DB::table('feedback')->insertGetId([
            'user_id' => $user->id, 'page_url' => '/employer', 'category' => 'bug', 'rating' => 3, 'severity' => 'low',
            'comment' => $comment, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $row('2026-01-09 11:59:00', 'Private old comment');
        $kept = $row('2026-01-09 12:01:00', 'Private new comment');
        $this->travelTo('2027-01-09 12:00:00');

        $this->artisan('feedback:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 feedback entry older than 12 months.')->assertSuccessful();
        $this->assertSame(2, DB::table('feedback')->count());

        $this->artisan('feedback:purge')
            ->expectsOutput('Deleted 1 feedback entry older than 12 months.')
            ->doesntExpectOutputToContain('Private')
            ->assertSuccessful();
        $this->assertSame([$kept], DB::table('feedback')->pluck('id')->all());
    }

    public function test_address_lookups_of_both_kinds_older_than_thirty_days_go(): void
    {
        $this->travelTo('2026-11-01 12:00');
        $this->lookup(AddressLookup::ORIGIN_CHECKER, 'old-checker');
        $this->lookup(AddressLookup::ORIGIN_APPLICATION, 'old-application', '1700 K ST NW');
        $this->travelTo('2026-11-03 12:00');
        $this->lookup(AddressLookup::ORIGIN_CHECKER, 'new-checker');
        $this->lookup(AddressLookup::ORIGIN_APPLICATION, 'new-application', '1100 CONNECTICUT AVE NW');
        $this->travelTo('2026-12-02 13:00');   // 31 days after the first two, 29 after the others

        $this->artisan('address-lookups:purge', ['--dry-run' => true])->expectsOutput('Would delete 2 address lookup(s) older than 30 days.')->assertSuccessful();
        $this->assertSame(4, DB::table('address_lookups')->count());

        $this->artisan('address-lookups:purge')
            ->expectsOutput('Deleted 2 address lookup(s) older than 30 days.')
            ->doesntExpectOutputToContain('K ST')
            ->assertSuccessful();
        $this->assertSame(['new-application', 'new-checker'], DB::table('address_lookups')->orderBy('query_hash')->pluck('query_hash')->all());
    }

    public function test_expired_session_records_go_live_ones_stay(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        $this->travelTo('2026-12-09 12:00:00');
        $session = fn (string $id, int $minutesAgo) => DB::table('sessions')->insert([
            'id' => $id, 'user_id' => null, 'ip_address' => '203.0.113.9', 'user_agent' => 'Example Browser',
            'payload' => '', 'last_activity' => now()->subMinutes($minutesAgo)->getTimestamp(),
        ]);
        $session('expired', 121);
        $session('live', 119);

        $this->artisan('sessions:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 expired session record(s) (idle more than 120 minutes).')->assertSuccessful();
        $this->assertSame(2, DB::table('sessions')->count());

        $this->artisan('sessions:purge')
            ->expectsOutput('Deleted 1 expired session record(s) (idle more than 120 minutes).')
            ->doesntExpectOutputToContain('203.0.113.9')
            ->assertSuccessful();
        $this->assertSame(['live'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_expired_session_files_go_live_ones_stay(): void
    {
        $dir = $this->scratchDir();
        config(['session.driver' => 'file', 'session.files' => $dir, 'session.lifetime' => 120]);
        $this->travelTo('2026-12-09 12:00:00');
        File::put("{$dir}/expired", 'x');
        touch("{$dir}/expired", now()->subMinutes(121)->getTimestamp());
        File::put("{$dir}/live", 'x');
        touch("{$dir}/live", now()->subMinutes(119)->getTimestamp());

        $this->artisan('sessions:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 expired session record(s) (idle more than 120 minutes).')->assertSuccessful();
        $this->assertFileExists("{$dir}/expired");

        $this->artisan('sessions:purge')->expectsOutput('Deleted 1 expired session record(s) (idle more than 120 minutes).')->assertSuccessful();
        $this->assertFileDoesNotExist("{$dir}/expired");
        $this->assertFileExists("{$dir}/live");
    }

    public function test_cookie_sessions_keep_nothing_on_the_server(): void
    {
        config(['session.driver' => 'cookie']);

        $this->artisan('sessions:purge')->expectsOutput('Sessions are not kept on the server (session driver: cookie): nothing to delete.')->assertSuccessful();
    }

    public function test_expired_cache_rows_and_locks_go_live_ones_stay(): void
    {
        config(['cache.default' => 'database']);
        $this->travelTo('2026-12-09 12:00:00');
        $now = now()->getTimestamp();
        DB::table('cache')->insert([
            ['key' => 'login|203.0.113.9', 'value' => '1', 'expiration' => $now - 1],
            ['key' => 'sandbox-create:203.0.113.10', 'value' => '1', 'expiration' => $now + 60],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'old-lock', 'owner' => 'x', 'expiration' => $now - 1],
            ['key' => 'held-lock', 'owner' => 'y', 'expiration' => $now + 60],
        ]);

        $this->artisan('cache:purge-expired', ['--dry-run' => true])->expectsOutput('Would delete 1 expired cache row(s) and 1 expired lock(s).')->assertSuccessful();
        $this->assertSame(2, DB::table('cache')->count());

        $this->artisan('cache:purge-expired')
            ->expectsOutput('Deleted 1 expired cache row(s) and 1 expired lock(s).')
            ->doesntExpectOutputToContain('203.0.113')
            ->assertSuccessful();
        $this->assertSame(['sandbox-create:203.0.113.10'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['held-lock'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_expired_cache_files_go_live_and_forever_ones_stay(): void
    {
        $dir = $this->scratchDir();
        config(['cache.default' => 'file', 'cache.stores.file.path' => $dir]);
        Cache::forgetDriver('file');
        $this->travelTo('2026-12-09 12:00:00');
        Cache::store('file')->put('login|203.0.113.9', 1, 60);
        Cache::store('file')->put('sandbox-create:203.0.113.10', 1, 3600);
        Cache::store('file')->forever('kept-forever', 1);
        File::put("{$dir}/not-a-cache-file", 'hello');
        $this->travelTo('2026-12-09 12:30:00');

        $this->artisan('cache:purge-expired', ['--dry-run' => true])->expectsOutput('Would delete 1 expired cache file(s).')->assertSuccessful();
        $this->assertCount(4, File::allFiles($dir));

        $this->artisan('cache:purge-expired')->expectsOutput('Deleted 1 expired cache file(s).')->doesntExpectOutputToContain('203.0.113')->assertSuccessful();
        $this->assertCount(3, File::allFiles($dir));
        $this->assertSame(1, Cache::store('file')->get('sandbox-create:203.0.113.10'));
        $this->assertSame(1, Cache::store('file')->get('kept-forever'));
    }

    public function test_a_cache_that_expires_by_itself_is_left_alone(): void
    {
        config(['cache.default' => 'array']);

        $this->artisan('cache:purge-expired')->expectsOutput('This cache store expires entries by itself: nothing to delete.')->assertSuccessful();
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir().'/lg-retention-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($dir));

        return $dir;
    }

    private function lookup(string $origin, string $hash, ?string $query = null): void
    {
        DB::table('address_lookups')->insert([
            'origin' => $origin, 'query_hash' => $hash, 'query' => $query, 'status' => 'found',
            'matched_address' => $query, 'looked_up_at' => now(),
        ]);
    }
}
