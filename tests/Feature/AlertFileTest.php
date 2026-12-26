<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\Alerts\AlertFile;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeWebhookHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesAlertFile;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * The file requests write to when something goes wrong (ADR 0055): it can't
 * break the request, grow without end, be mangled by two writers at once, or
 * hold anything personal.
 */
class AlertFileTest extends TestCase
{
    use RefreshDatabase, UsesAlertFile, UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useAlertFile();
        $this->fakeStripe();
    }

    public function test_an_error_on_a_page_adds_one_line_and_no_query(): void
    {
        Route::get('/example-crash', fn () => throw new RuntimeException('SQL: insert into users (name, email) values (Jamie Example, jamie@inbox.test), key sk_test_not_a_real_key, card 4242 4242 4242 4242'))->name('example.crash');
        DB::enableQueryLog();
        $this->get('/example-crash?email=jamie@inbox.test')->assertStatus(500);

        $this->assertSame([], DB::getQueryLog());
        $lines = $this->alertLines();
        $this->assertCount(1, $lines);
        $this->assertSame(['app_error', 'example.crash'], [$lines[0]['kind'], $lines[0]['route']]);
        $this->assertMatchesRegularExpression('#^RuntimeException at tests/Feature/AlertFileTest\.php:\d+$#', $lines[0]['place']);
        foreach (['Jamie', 'inbox.test', 'sk_test', '4242', 'insert into', '?email'] as $secret) {
            $this->assertStringNotContainsString($secret, file_get_contents($this->alertFile));
        }
    }

    public function test_a_page_that_is_not_an_error_adds_nothing(): void
    {
        $this->get('/no-such-page')->assertNotFound();
        $this->post('/login', [])->assertSessionHasErrors();
        $this->signIn(Role::Employee);
        $this->get('/admin')->assertForbidden();
        $this->assertSame([], $this->alertLines());
    }

    public function test_a_file_that_cannot_be_written_never_breaks_anything(): void
    {
        Route::get('/example-crash', fn () => throw new RuntimeException('example'));
        foreach (['/no/such/folder/alerts.jsonl', dirname($this->alertFile), ''] as $path) {
            config(['alerts.file' => $path]);
            $this->get('/example-crash')->assertStatus(500);
            Log::critical(array_key_first(AlertFile::MONEY_MESSAGES));
            $this->assertNull(AlertFile::take());
        }
        $this->get('/')->assertOk();
    }

    public function test_a_writer_never_waits_long_for_a_stuck_one(): void
    {
        $stuck = fopen($this->alertFile, 'c+b');
        flock($stuck, LOCK_EX);
        $start = microtime(true);
        AlertFile::write(AlertFile::APP_ERROR, 'Example at app/Example.php:1');
        $this->assertLessThan(1.0, microtime(true) - $start);
        fclose($stuck);
        $this->assertSame([], $this->alertLines());
    }

    public function test_a_burst_of_errors_stops_at_the_size_limit_and_says_so(): void
    {
        config(['alerts.file_max_bytes' => 20000]);
        for ($i = 0; $i < 2000; $i++) {
            AlertFile::write(AlertFile::APP_ERROR, 'Example at app/Example.php:'.$i, str_repeat('x', 5000));
        }
        clearstatcache();
        $this->assertLessThanOrEqual(20000 + 600, filesize($this->alertFile));
        $kinds = array_count_values(array_column($this->alertLines(), 'kind'));
        $this->assertSame(1, $kinds['file_full']);
        $this->assertGreaterThan(50, $kinds['app_error']);

        // Emptied, it takes new ones again.
        unlink(AlertFile::take());
        AlertFile::write(AlertFile::APP_ERROR, 'Example at app/Example.php:1');
        $this->assertCount(1, $this->alertLines());
    }

    /** Real processes, all writing at once while another empties the file: every line arrives once and whole. */
    public function test_many_processes_writing_at_once_lose_and_mangle_nothing(): void
    {
        $code = 'require $argv[1]."/vendor/autoload.php"; $app = require $argv[1]."/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            .' config(["alerts.file" => $argv[2], "alerts.file_max_bytes" => 50000000]); while (! file_exists($argv[2].".go")) { usleep(500); }'
            .' for ($i = 0; $i < 300; $i++) { App\Services\Alerts\AlertFile::write("app_error", "Writer".$argv[3]." at app/Example.php:".$i, str_repeat("r", $i % 90)); usleep(100); }';
        $writers = [];
        foreach (range(1, 6) as $n) {
            ($writers[] = new Process([PHP_BINARY, '-r', $code, base_path(), $this->alertFile, (string) $n], env: ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']))->start();
        }
        usleep(1500000);
        touch($this->alertFile.'.go');

        $seen = [];
        $raw = 0;
        $collect = function () use (&$seen, &$raw) {
            if (($taken = AlertFile::take()) !== null) {
                $raw += substr_count(file_get_contents($taken), "\n");
                foreach (AlertFile::lines($taken) as $line) {
                    $seen[] = $line['place'];
                }
                unlink($taken);
            }
        };
        while (array_filter($writers, fn (Process $p) => $p->isRunning()) !== []) {
            $collect();
            usleep(3000);
        }
        $collect();

        foreach ($writers as $writer) {
            $this->assertSame(0, $writer->getExitCode(), $writer->getErrorOutput());
        }
        $this->assertSame(1800, $raw);
        $this->assertCount(1800, $seen, 'No line was mangled');
        $this->assertCount(1800, array_unique($seen), 'No line came twice');
    }

    public function test_a_taken_file_left_by_a_crash_is_returned_again(): void
    {
        AlertFile::write(AlertFile::APP_ERROR, 'First at app/Example.php:1');
        $taken = AlertFile::take();
        AlertFile::write(AlertFile::APP_ERROR, 'Second at app/Example.php:2');
        $this->assertSame($taken, AlertFile::take());
        $this->assertSame(['First at app/Example.php:1'], array_column(iterator_to_array(AlertFile::lines($taken), false), 'place'));
        unlink($taken);
        $this->assertSame(['Second at app/Example.php:2'], array_column(iterator_to_array(AlertFile::lines(AlertFile::take()), false), 'place'));
    }

    public function test_lines_that_are_not_ours_are_skipped(): void
    {
        file_put_contents($this->alertFile, "not json\n{\"t\":1,\"k\":\"made_up\",\"p\":\"x\"}\n{\"t\":\"x\",\"k\":\"app_error\",\"p\":\"x\"}\n[]\n\n{\"t\":5,\"k\":\"app_error\",\"p\":\"Good at app/A.php:1\",\"r\":null}\n{\"t\":6,\"k\":\"app_e");
        $this->assertSame([['at' => 5, 'kind' => 'app_error', 'place' => 'Good at app/A.php:1', 'route' => null]], $this->alertLines());
    }

    public function test_a_webhook_that_claims_to_be_signed_is_recorded_and_junk_is_not(): void
    {
        $this->postJson('/stripe/webhook', ['id' => 'evt_example'])->assertStatus(400);
        $this->assertSame([], $this->alertLines());

        $this->postJson('/stripe/webhook', ['id' => 'evt_example'], ['Stripe-Signature' => 't=1,v1=example'])->assertStatus(400);
        $this->assertSame([['webhook_refused', 'wrong signature']], array_map(fn ($l) => [$l['kind'], $l['place']], $this->alertLines()));
    }

    public function test_only_the_listed_money_messages_are_kept_and_without_details(): void
    {
        Log::critical('Something else', ['email' => 'jamie@inbox.test']);
        Log::critical('Stripe made a second transfer for money already sent; a person must check', ['transfer' => 'tr_example']);
        $this->assertSame([['money_message', 'second transfer']], array_map(fn ($l) => [$l['kind'], $l['place']], $this->alertLines()));
        $this->assertStringNotContainsString('tr_example', file_get_contents($this->alertFile));
    }

    /** A new critical log line must be listed, or named here with what else reports it. */
    public function test_every_critical_log_line_reaches_an_alert(): void
    {
        $elsewhere = [
            'The daily money check found a problem; a person must look',            // money_checks
            'Money Stripe took back left a shortfall; a platform admin must settle it',   // open shortfalls
            'APP_DEBUG was true in production; it has been turned off for this request. Set APP_DEBUG to "false" in Beanstalk.',   // the deploy check refuses it
        ];
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all("/Log::(?:critical|alert|emergency)\('((?:[^'\\\\]|\\\\.)*)'/", file_get_contents($file->getPathname()), $m);
            array_push($found, ...$m[1]);
        }
        $this->assertEqualsCanonicalizing([...array_keys(AlertFile::MONEY_MESSAGES), ...$elsewhere], $found);
    }

    public function test_a_failed_scheduled_command_keeps_only_its_name(): void
    {
        AlertFile::scheduled("'/usr/bin/php' 'artisan' money:daily-check --if-needed > '/var/log/x' 2>&1");
        $this->assertSame(['money:daily-check'], array_column($this->alertLines(), 'place'));
    }

    public function test_stripe_that_cannot_be_read_is_recorded_and_still_answers_503(): void
    {
        $this->mock(StripeWebhookHandler::class)->shouldReceive('handle')->andThrow(new StripeGatewayException('example', definite: false));
        $this->postWebhook(['id' => 'evt_example', 'object' => 'event', 'type' => 'payment_intent.succeeded', 'livemode' => false, 'data' => ['object' => []]])->assertStatus(503);
        $this->assertSame(['Stripe could not be read'], array_column($this->alertLines(), 'place'));
    }
}
