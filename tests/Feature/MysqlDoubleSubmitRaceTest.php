<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\FormSubmission;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Forms\FormSubmissions;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The same form twice at the same moment, on two connections (ADR 0052). The
 * other request's rows commit on the second connection at the worst moment of
 * ours. Runs only on MySQL (the MySQL CI job).
 */
class MysqlDoubleSubmitRaceTest extends TestCase
{
    use DatabaseMigrations;   // committed rows, so the second connection sees them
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
        return ['order' => ['employee.redeem'], 'gift' => ['employer.allocations.store'], 'purchase' => ['employer.purchases.store']];
    }

    private function form(string $route): array
    {
        $this->signIn($route === 'employee.redeem' ? Role::Employee : Role::EmployerAdmin);

        return match ($route) {
            'employee.redeem' => $this->formOn(route('employee.wallet', ['merchant' => Merchant::where('name', 'Farragut Grind')->value('id')]), route($route)) + ['amount' => '6.50'],
            'employer.allocations.store' => $this->formOn(route('employer.dashboard'), route($route), ['mode' => 'individual'])
                + ['occasion' => 'recognition', 'amount' => '25', 'employee_id' => Employee::orderBy('id')->value('id')],
            'employer.purchases.store' => $this->formOn(route('employer.dashboard'), route($route)) + ['purchase_amount' => '100'],
        };
    }

    private function done(): array
    {
        return [Redemption::count(), CreditAllocation::count(), CreditPurchase::count(), count($this->ai->calls)];
    }

    /** Both looked for the key and found nothing; the other one's insert commits just before ours. */
    #[DataProvider('forms')]
    public function test_of_two_at_the_same_moment_only_the_one_that_claims_the_key_does_the_work(string $route): void
    {
        $form = $this->form($route);
        $before = $this->done();
        $ran = $this->justBefore(fn (string $sql) => str_starts_with($sql, 'insert into `form_submissions`'), function ($other, array $bindings) {
            $row = array_combine(['key_hash', 'owner', 'action', 'fingerprint', 'status', 'attempt', 'claimed_at', 'updated_at', 'created_at'], $bindings);
            $other->table('form_submissions')->insert($row);
        });

        $response = $this->post(route($route), $form);

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertStringContainsString('/checking/', $response->headers->get('Location'));
        $this->assertSame([$before, 1], [$this->done(), FormSubmission::count()], 'Ours did nothing, and asked the AI nothing');
    }

    /** Given up on at the last moment: everything is written, only "done" is left. All of it is undone. */
    #[DataProvider('forms')]
    public function test_an_attempt_taken_over_at_the_last_moment_saves_nothing(string $route): void
    {
        $this->fakeStripe();
        $form = $this->form($route);
        $before = array_slice($this->done(), 0, 3);
        $entries = DB::table('credit_ledger_entries')->count();
        $ran = $this->justBefore(fn (string $sql) => str_starts_with($sql, 'update `form_submissions`'),
            fn ($other) => $other->table('form_submissions')->update(['attempt' => 2]));

        $this->post(route($route), $form)->assertSessionHas('error', FormSubmissions::REPLACED);

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame([$before, $entries], [array_slice($this->done(), 0, 3), DB::table('credit_ledger_entries')->count()]);
        $this->assertSame([[], []], [$this->stripe->transfers, $this->stripe->sessions], 'Nothing was made at Stripe');
        $this->assertSame([2, 'working'], [FormSubmission::sole()->attempt, FormSubmission::sole()->status], 'The later attempt still has the form');
    }

    /** The first is saving when the takeover is tried: the takeover waits for it, then finds it done. */
    public function test_a_takeover_waits_for_an_attempt_that_is_saving(): void
    {
        $form = $this->form('employee.redeem');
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
        $form = $this->form('employee.redeem');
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
        $form = $this->form('employer.purchases.store');
        $employer = Employer::orderBy('id')->firstOrFail();
        $ran = $this->justBefore(fn (string $sql) => str_contains($sql, 'from `employers`') && str_contains($sql, 'for update'),
            fn ($other) => $other->table('credit_purchases')->insert(['employer_id' => $employer->id, 'amount_cents' => 10000, 'reference' => 'MPG-20261024-1', 'purchased_at' => now(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]));

        $this->post(route('employer.purchases.store'), $form)->assertSessionHas('status');

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame(['MPG-20261024-1', 'MPG-20261024-2'], CreditPurchase::where('reference', 'like', 'MPG-20261024-%')->orderBy('reference')->pluck('reference')->all());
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
