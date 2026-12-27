<?php

namespace Tests\Feature;

use App\Models\CorrectionAction;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\FormSubmission;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Forms\FormResults;
use App\Services\Forms\FormSubmissions;
use App\Services\Solvency\SolvencyCheck;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\FillsRealForms;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The same form twice at the same moment, on two connections (ADR 0052). The
 * other request's rows commit on the second connection at the worst moment of
 * ours. Runs only on MySQL (the MySQL CI job).
 */
#[OnlyOnMysql]
class MysqlDoubleSubmitRaceTest extends TestCase
{
    use DatabaseMigrations;
    use FakesDcAddresses, FillsRealForms, MakesApplications, MakesEmployerApplications, SendsEmail;

    // committed rows, so the second connection sees them
    use MakesCorrections;
    use MakesDashboardRefunds;
    use SeedsOnAFixedDate;
    use SubmitsRealForms;
    use UsesFakeStripe;

    private FakeClaudeClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, $this->ai = FakeClaudeClient::verdict(5, 'clear'));
        app(CreditLedger::class)->purchase(Employer::orderBy('id')->firstOrFail(), 100000, 'EXAMPLE-1');
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public static function forms(): array
    {
        return collect(FormSubmissions::ROUTES)->reject(fn ($action, $route) => str_starts_with($route, 'sandbox.'))->mapWithKeys(fn ($action, $route) => [$route => [$route]])->all();
    }

    /** The claim is the same code for every form: one of money, one that emails, one public. */
    public static function oneOfEachKind(): array
    {
        return array_intersect_key(self::forms(), array_flip(['employee.redeem', 'employer.allocations.store', 'employer.purchases.store', 'admin.operating.sweep', 'admin.contact.reply', 'apply.store']));
    }

    /** @return array<string, int> how many rows every table has, and how often the AI was asked */
    private function done(): array
    {
        $tables = array_diff(array_column(Schema::getTables(schema: DB::getDatabaseName()), 'name'), ['form_submissions', 'sessions', 'cache', 'cache_locks', 'address_lookups']);

        return ['ai' => count($this->ai->calls)] + collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    }

    /** Both looked for the key and found nothing; the other one's insert commits just before ours. */
    #[DataProvider('oneOfEachKind')]
    public function test_of_two_at_the_same_moment_only_the_one_that_claims_the_key_does_the_work(string $route): void
    {
        [$to, $form] = $this->realForm($route);
        $before = $this->done();
        $ran = $this->justBefore(fn (string $sql) => str_starts_with($sql, 'insert into `form_submissions`'), function ($other, array $bindings) {
            $row = array_combine(['key_hash', 'owner', 'action', 'fingerprint', 'status', 'attempt', 'claimed_at', 'updated_at', 'created_at'], $bindings);
            $other->table('form_submissions')->insert($row);
        });

        $response = $this->post($to, $form);

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertStringContainsString('/checking/', $response->headers->get('Location'));
        $this->assertSame([$before, 1], [$this->done(), FormSubmission::count()], 'Ours did nothing, and asked the AI nothing');
    }

    /** Given up on at the last moment: everything is written, only "done" is left. All of it is undone. */
    #[DataProvider('forms')]
    public function test_an_attempt_taken_over_at_the_last_moment_saves_nothing(string $route): void
    {
        Mail::fake();
        $this->fakeStripe();
        [$to, $form] = $this->realForm($route);
        $before = array_diff_key($this->done(), ['ai' => 1]);
        $this->stripe->calls = [];
        $ran = $this->justBefore(fn (string $sql) => str_starts_with($sql, 'update `form_submissions`'),
            fn ($other) => $other->table('form_submissions')->update(['attempt' => 2]));

        $response = $this->post($to, $form);
        $response->status() === 419 ? $response->assertSee(FormSubmissions::REPLACED) : $response->assertSessionHas('error', FormSubmissions::REPLACED);

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame($before, array_diff_key($this->done(), ['ai' => 1]));
        $made = array_diff(array_column($this->stripe->calls, 0), ['balance', 'account_balance', 'lookup', 'retrieve_account']);
        $this->assertSame([], $made, 'Nothing was made at Stripe');
        Mail::assertNothingSent();
        $this->assertSame([2, 'working'], [FormSubmission::sole()->attempt, FormSubmission::sole()->status], 'The later attempt still has the form');
    }

    /** The first is saving when the takeover is tried: the takeover waits for it, then finds it done. */
    public function test_a_takeover_waits_for_an_attempt_that_is_saving(): void
    {
        [, $form] = $this->realForm('employee.redeem');
        $waited = null;
        $done = false;
        DB::listen(function ($query) use (&$waited, &$done) {
            if (! $done && $query->connectionName === 'mysql' && str_starts_with($query->sql, 'update `form_submissions`')) {
                $done = true;
                $other = DB::connection('mysql_other');
                $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
                try {
                    $other->table('form_submissions')->where('status', 'working')->update(['attempt' => 2]);
                } catch (QueryException $e) {
                    $waited = $e->errorInfo[1];
                }
            }
        });

        $this->post(route('employee.redeem'), $form)->assertSessionHas('status');

        $this->assertSame(1205, $waited, 'The takeover waited for the lock');
        $this->assertSame([0, 1, 'done'], [DB::connection('mysql_other')->table('form_submissions')->where('status', 'working')->update(['attempt' => 2]),
            FormSubmission::sole()->attempt, FormSubmission::sole()->status]);
    }

    /** During the fraud check another connection can change the employee and the submission at once: nothing is locked. */
    public function test_nothing_is_locked_during_the_fraud_check(): void
    {
        [, $form] = $this->realForm('employee.redeem');
        $free = [];
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(function () use (&$free) {
            $other = DB::connection('mysql_other');
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach (['employers', 'employees', 'credit_purchases', 'merchants', 'form_submissions'] as $table) {
                $other->transaction(function () use ($other, $table, &$free) {
                    $free[$table] = $other->table($table)->lockForUpdate()->count() > 0;
                });
            }
            $free['level'] = DB::transactionLevel();

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));

        $this->post(route('employee.redeem'), $form)->assertSessionHas('status');
        $this->assertSame(['employers' => true, 'employees' => true, 'credit_purchases' => true, 'merchants' => true, 'form_submissions' => true, 'level' => 0], $free);
    }

    /** Two real purchases at once: the other commits while we wait for the employer, and ours gets the next number. */
    public function test_two_purchases_at_once_get_their_own_references(): void
    {
        [, $form] = $this->realForm('employer.purchases.store');
        $employer = Employer::orderBy('id')->firstOrFail();
        $ran = $this->justBefore(fn (string $sql) => str_contains($sql, 'from `employers`') && str_contains($sql, 'for update'),
            fn ($other) => $other->table('credit_purchases')->insert(['employer_id' => $employer->id, 'amount_cents' => 10000, 'reference' => 'MPG-20261024-1', 'purchased_at' => now(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]));

        $this->post(route('employer.purchases.store'), $form)->assertSessionHas('status');

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame(['MPG-20261024-1', 'MPG-20261024-2'], CreditPurchase::where('reference', 'like', 'MPG-20261024-%')->orderBy('reference')->pluck('reference')->all());
    }

    public static function twoOnPurpose(): array
    {
        return ['order' => ['employee.redeem'], 'gift' => ['employer.allocations.store'], 'purchase' => ['employer.purchases.store']];
    }

    /** Two separate forms, exactly alike: all of the second one commits on the other connection just before the first takes its locks. */
    #[DataProvider('twoOnPurpose')]
    public function test_an_identical_fresh_form_committing_at_the_same_moment_is_done_too(string $route): void
    {
        [[$to, $one], [, $two]] = [$this->realForm($route), $this->realForm($route)];
        $before = $this->done();
        $ran = $this->justBefore(fn (string $sql) => str_contains($sql, 'for update') && str_contains($sql, 'from `employe'), function () use ($to, $two) {
            $request = request();
            DB::setDefaultConnection('mysql_other');
            $this->post($to, $two)->assertSessionHas('status');
            DB::setDefaultConnection('mysql');
            $this->app->instance('request', $request);
        });

        $this->post($to, $one)->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertTrue($ran(), 'the other request never ran');
        $grew = array_map(fn ($now, $was) => $now - $was, $after = $this->done(), $before);
        $grew = array_combine(array_keys($after), $grew);
        $table = ['employee.redeem' => 'redemptions', 'employer.allocations.store' => 'credit_allocations', 'employer.purchases.store' => 'credit_purchases'][$route];
        $this->assertSame([2, $route === 'employee.redeem' ? 2 : 0], [$grew[$table], $grew['ai']]);
        $this->assertSame(2, FormSubmission::where('status', FormSubmission::DONE)->count());
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
    }

    /** Both admins' presses pass the first look; the other one's decision commits just before ours. One decision, one Stripe call at most. */
    public function test_a_refund_approved_on_the_other_connection_just_before_ours_is_shown_not_done_again(): void
    {
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(50000);
        $correction = $this->refundRequest($this->cleared(650));
        $admin = $this->admin();
        $this->actingAs($admin);
        $approve = fn () => $this->post(route('bid-admin.corrections.approve', $correction), ['amount' => '4.00', 'reason' => 'Example reason (synthetic).', 'confirmed' => 'approve-correction']);
        $ran = $this->justBefore(fn (string $sql) => str_contains($sql, 'for update'), function () use ($approve) {
            $request = request();
            DB::setDefaultConnection('mysql_other');
            $approve();
            DB::setDefaultConnection('mysql');
            $this->app->instance('request', $request);
        });

        $approve();

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertStringEndsWith(FormResults::SENT_BEFORE, session('notice'));
        $this->assertCount(1, $this->stripe->callsOf('reversal'));
        $this->assertSame([1, 400], [CorrectionAction::where('correction_id', $correction->id)->count(), $correction->fresh()->amount_cents]);
    }

    /** Runs $theirs once on the second connection, just before our first query that matches. */
    private function justBefore(callable $when, callable $theirs): callable
    {
        $done = false;
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$done, $when, $theirs) {
            if ($done || $connection->getName() !== 'mysql' || ! $when($sql)) {
                return;
            }
            $done = true;
            $theirs(DB::connection('mysql_other'), $bindings);
        });

        return function () use (&$done) {
            return $done;
        };
    }
}
