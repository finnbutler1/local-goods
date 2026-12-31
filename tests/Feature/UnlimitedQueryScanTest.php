<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Support\OrganizationQueryScanner;
use Tests\Support\UnlimitedQueries;
use Tests\TestCase;

/**
 * No new query may read across organizations without someone writing down
 * why. OrganizationQueryScanner reads app/, routes/ and the views; every
 * query it can't see a limit in must be on the UnlimitedQueries list with
 * its reason, as many times as it is written there. One that has gone must
 * come off the list.
 *
 * It reads code, it doesn't run it: the TenantIsolation tests check with two
 * organizations that nobody gets another's page or record.
 */
class UnlimitedQueryScanTest extends TestCase
{
    /** Folders to read. Console commands are left out: they run on the server as the platform, never for someone signed in. */
    private const SCANNED = ['app', 'routes', 'resources/views'];

    /** Tables with no organization's or person's rows. Any other table is watched, a new one too. */
    private const PLATFORM_TABLES = [
        'address_lookups' => 'DC\'s public address answers.',
        'adjudication_assignments' => 'Reviewers\' votes on the synthetic evaluation.',
        'adjudication_cases' => 'Reviewers\' votes on the synthetic evaluation.',
        'adjudication_participants' => 'Reviewers\' votes on the synthetic evaluation.',
        'adjudication_sets' => 'Reviewers\' votes on the synthetic evaluation.',
        'adjudication_votes' => 'Reviewers\' votes on the synthetic evaluation.',
        'alert_emails' => 'Local Goods\' own alerts: counts and fixed words.',
        'alert_problems' => 'Local Goods\' own alerts: counts and fixed words.',
        'alert_state' => 'Local Goods\' own alerts: counts and fixed words.',
        'app_errors' => 'Local Goods\' own alerts: counts and fixed words.',
        'cache' => 'The framework\'s own.',
        'cache_locks' => 'The framework\'s own.',
        'changelog_entries' => 'What we shipped, for everyone.',
        'demo_activity_days' => 'The demo\'s day plans.',
        'failed_jobs' => 'The framework\'s own.',
        'job_batches' => 'The framework\'s own.',
        'jobs' => 'The framework\'s own.',
        'merchant_fee_changes' => 'One fee for every shop.',
        'money_checks' => 'Local Goods\' own daily check.',
        'operating_accounts' => 'Local Goods\' own account.',
        'operating_sweeps' => 'Local Goods\' own money.',
        'payment_limit_changes' => 'One limit for everyone.',
        'solvency_checks' => 'Results for the whole ledger.',
        'stripe_events' => 'Stripe message numbers.',
    ];

    public function test_every_unlimited_query_is_on_the_list_with_its_reason(): void
    {
        $scanner = self::scanner();
        $found = [];
        foreach (self::SCANNED as $folder) {
            foreach (Finder::create()->files()->name('*.php')->in(base_path($folder))->sortByName() as $file) {
                $path = $folder.'/'.str_replace('\\', '/', $file->getRelativePathname());
                if (str_starts_with($path, 'app/Console/')) {
                    continue;
                }
                $code = $folder === 'resources/views' ? Blade::compileString($file->getContents()) : $file->getContents();
                foreach ($scanner->unlimited($code) as $query) {
                    $found[] = "{$path}::{$query}";
                }
            }
        }
        $this->assertGreaterThan(100, count($found), 'The scan found almost nothing, so it isn\'t working.');

        [$found, $listed] = [array_count_values($found), self::listed()];
        $new = $gone = [];
        foreach ($found + $listed as $query => $any) {
            $more = ($found[$query] ?? 0) - ($listed[$query] ?? 0);
            $more > 0 && $new[] = $query.($more > 1 ? " x {$more}" : '');
            $more < 0 && $gone[] = $query.($more < -1 ? ' x '.-$more : '');
        }

        $this->assertSame([], $new, 'New queries that aren\'t limited to one organization or person. Limit each to the one signed in '
            .'(CurrentOrganization, or the relation from their own record). If it is right that it isn\'t, add it to UnlimitedQueries with the reason.');
        $this->assertSame([], $gone, 'These are on the UnlimitedQueries list but not in the code any more (or were renamed): take them off.');
    }

    public function test_every_reason_is_written_down(): void
    {
        foreach (UnlimitedQueries::LIST as [$why, $files]) {
            $this->assertGreaterThan(20, strlen(trim($why)));
            $this->assertNotSame([], $files, $why);
        }
    }

    /** A new table is watched unless it is on the platform's list, which only names tables that exist. */
    public function test_every_table_is_watched_or_the_platforms_own(): void
    {
        $made = [];
        foreach (Finder::create()->files()->name('*.php')->in(database_path('migrations')) as $file) {
            preg_match_all('/Schema::create\(\s*[\'"](\w+)/', $file->getContents(), $names);
            array_push($made, ...$names[1]);
        }

        $this->assertSame([], array_values(array_diff(array_keys(self::PLATFORM_TABLES), $made)));
        $this->assertSame([], array_values(array_diff($made, array_keys(self::PLATFORM_TABLES), self::watched(), self::tablesWithoutAModel())));
        $this->assertContains('credit_ledger_entries', self::watched());
    }

    /** @return array<string, array{string}> */
    public static function leaks(): array
    {
        return [
            'every row' => ['Employee::all()'],
            'every row, sorted' => ["Employee::orderBy('id')->get()"],
            'not an owner column' => ["Redemption::where('status', 'approved')->get()"],
            'everyone but one' => ["Employee::where('employer_id', '!=', \$employer->id)->get()"],
            'a number from the address' => ['Employee::find($id)'],
            'an owner from the form' => ["Employee::where('employer_id', \$request->input('employer_id'))->get()"],
            'an owner from the form, short' => ["Employee::where('employer_id', \$request->employer_id)->get()"],
            'an owner from checked fields' => ["CreditPurchase::whereIn('employer_id', \$data['employers'])->get()"],
            'opened again by an or' => ["Employee::where('employer_id', \$employer->id)->orWhere('left_at', null)->get()"],
            'limited only sometimes' => ["Employee::query()->when(\$employer, fn (\$q) => \$q->where('employer_id', \$employer->id))->get()"],
            'the table itself' => ["DB::table('credit_ledger_entries')->sum('amount_cents')"],
            'the table on a connection' => ["DB::connection('mysql')->table('employees')->get()"],
            'the table one step later' => ["DB::query()->from('employees')->get()"],
            'a watched table joined in' => ["DB::table('stripe_events')->join('employees', 'employees.id', '=', 'x')->get()"],
            'written-out SQL' => ["DB::select('select * from employees')"],
            'a new model object' => ['(new Employee)->newQuery()->get()'],
            'a class known only at run time' => ['$model::query()->get()'],
            'a scope with an owner from the form' => ["Merchant::inDistrict(\$request->integer('district'))->get()"],
        ];
    }

    #[DataProvider('leaks')]
    public function test_it_finds_an_unlimited_query(string $query): void
    {
        $this->assertCount(1, self::scanner()->unlimited(self::inAController($query)), $query);
    }

    /** @return array<string, array{string}> */
    public static function limited(): array
    {
        return [
            'one employer' => ["Employee::where('employer_id', \$employer->id)->orderBy('id')->get()"],
            'one employer, by table' => ["DB::table('employees')->where('employees.employer_id', \$employer->id)->get()"],
            'one district' => ['Merchant::inDistrict($district)->get()'],
            'a record in hand' => ['Employer::find($employee->employer_id)'],
            'the same record, locked' => ['Employee::whereKey($employee->id)->lockForUpdate()->first()'],
            'who is signed in' => ["Feedback::where('user_id', \$request->user()->id)->get()"],
            'a relation' => ['$employer->employees()->get()'],
            'an or inside the limit' => ["Employee::where('employer_id', \$employer->id)->where(fn (\$q) => \$q->whereNull('left_at')->orWhere('left_at', '>', now()))->get()"],
            'a new row' => ["Employee::create(['employer_id' => 1])"],
            'a platform table' => ["DB::table('stripe_events')->count()"],
        ];
    }

    #[DataProvider('limited')]
    public function test_it_leaves_a_limited_query_alone(string $query): void
    {
        $this->assertSame([], self::scanner()->unlimited(self::inAController($query)), $query);
    }

    private static function inAController(string $query): string
    {
        return "<?php\nnamespace App\Http\Controllers;\nuse App\Models\{CreditPurchase, Employee, Employer, Feedback, Merchant, Redemption};\nuse Illuminate\Support\Facades\DB;\n"
            ."class ExampleController { public function index(\$request, \$id) { return {$query}; } }";
    }

    private static function scanner(): OrganizationQueryScanner
    {
        return new OrganizationQueryScanner(self::watched(), self::tablesWithoutAModel());
    }

    /** @return array<class-string, string> model => table */
    private static function watched(): array
    {
        $models = [];
        foreach (Finder::create()->files()->name('*.php')->in(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[$class] = (new $class)->getTable();
            }
        }

        return array_filter($models, fn (string $table) => ! isset(self::PLATFORM_TABLES[$table]));
    }

    /** @return list<string> */
    private static function tablesWithoutAModel(): array
    {
        return ['password_reset_tokens', 'sessions'];
    }

    /** @return array<string, int> "file::method | query" => how many times */
    private static function listed(): array
    {
        $all = [];
        foreach (UnlimitedQueries::LIST as [, $files]) {
            foreach ($files as $path => $queries) {
                foreach ($queries as $query) {
                    [$query, $times] = [...explode(' x ', $query), 1];
                    $all["{$path}::{$query}"] = ($all["{$path}::{$query}"] ?? 0) + (int) $times;
                }
            }
        }

        return $all;
    }
}
