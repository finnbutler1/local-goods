<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\IgnoresRandomCodes;
use Tests\TestCase;

/**
 * The browser never talks to the database and never learns how to (ADR 0050,
 * item 9). Every query runs on the server; the browser only gets HTML and a
 * few small JSON answers built field by field. Row-level security (a
 * Postgres/Supabase feature for browsers that query the database directly)
 * does not apply to this stack: access is decided in Laravel by middleware,
 * policies and CurrentOrganization.
 */
class DatabaseExposureTest extends TestCase
{
    use IgnoresRandomCodes, RefreshDatabase;

    private const DB_PASSWORD = 'fake-not-a-real-db-password-example';

    private const DB_HOST = 'fake-example-db.not-a-real-host.example';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.debug' => false,
            'database.connections.mysql.password' => self::DB_PASSWORD,
            'database.connections.mysql.host' => self::DB_HOST,
        ]);
    }

    public function test_a_database_error_shows_no_sql_table_or_connection_detail(): void
    {
        Route::middleware('web')->get('/__test-database-error', fn () => DB::select('select secret_column from users_no_such_table'));

        $response = $this->get('/__test-database-error');

        $response->assertStatus(500);
        $html = $this->withoutRandomCodes($response->getContent());
        foreach (['select', 'secret_column', 'users_no_such_table', 'SQLSTATE', 'QueryException', 'sqlite', self::DB_PASSWORD, self::DB_HOST, base_path()] as $detail) {
            $this->assertStringNotContainsStringIgnoringCase($detail, $html, "The error page shows {$detail}.");
        }
    }

    public function test_a_json_database_error_shows_no_detail_either(): void
    {
        Route::middleware('web')->get('/__test-database-error-json', fn () => DB::select('select secret_column from users_no_such_table'));

        $body = $this->getJson('/__test-database-error-json')->assertStatus(500)->getContent();

        $this->assertStringNotContainsString('secret_column', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('trace', $body);
    }

    public function test_the_version_endpoint_says_nothing_about_the_database(): void
    {
        $body = $this->withoutRandomCodes($this->get('/version')->assertOk()->getContent());

        foreach (['DB_', 'mysql', 'sqlite', 'rds', self::DB_PASSWORD, self::DB_HOST] as $detail) {
            $this->assertStringNotContainsStringIgnoringCase($detail, $body);
        }
    }

    public function test_a_user_turned_into_json_never_carries_a_password_or_two_step_secret(): void
    {
        $user = User::factory()->create(['two_factor_secret' => 'fake-example-secret', 'two_factor_recovery_codes' => 'fake-example-codes']);

        $json = $user->fresh()->toJson();

        foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'invite_token_hash'] as $column) {
            $this->assertStringNotContainsString("\"{$column}\"", $json);
        }
    }

    public function test_json_answers_are_built_field_by_field_never_from_a_whole_model(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(app_path('Http'))->name('*.php') as $file) {
            $code = $file->getContents();
            // A whole model or query result sent as JSON would carry every column.
            if (preg_match('~->json\(\s*\$[a-z]\w*(->(fresh|load|toArray)\(\))?\s*[,)]~i', $code, $m)
                || preg_match('~return\s+\$\w+->(get|paginate|all)\(\)\s*;~', $code, $m)
                || preg_match('~return\s+[A-Z]\w+::(all|find|findOrFail)\(~', $code, $m)) {
                $found[] = "{$file->getRelativePathname()}: {$m[0]}";
            }
        }

        $this->assertSame([], $found, 'Send only the fields the page needs.');
    }

    public function test_no_front_end_file_knows_the_database(): void
    {
        foreach (Finder::create()->files()->in([public_path(), resource_path('js')]) as $file) {
            $text = $file->getContents();
            $this->assertDoesNotMatchRegularExpression('~\bDB_(HOST|PASSWORD|USERNAME|DATABASE)\b|rds\.amazonaws\.com|mysql://~i', $text, $file->getRelativePathname());
        }
    }
}
