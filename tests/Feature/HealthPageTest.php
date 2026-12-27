<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\HealthController;
use App\Models\AlertSend;
use App\Services\Alerts\AlertState;
use App\Services\Alerts\ServerHealth;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/** /health (ADR 0055): three lines for the outside check, also while the database is down, and no false "scheduler late" after a deploy or restart. */
class HealthPageTest extends TestCase
{
    // Committed rows: on MySQL /health reads through a connection of its own.
    use DatabaseMigrations, SendsEmail;

    private const GOOD = "site ok\nscheduler ok\nalert email ok\n";

    private const DOWN = "site problem\nscheduler unknown\nalert email unknown\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->emailOn();
        config(['alerts.email' => 'alerts.owner@inbox.test']);
        $this->serverUpFor(86400);
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now());
        AlertSend::create(['key' => 'earlier', 'kind' => 'summary', 'status' => 'sent', 'attempted_at' => now()->subHour(), 'sent_at' => now()->subHour()]);
    }

    private function serverUpFor(?int $seconds): void
    {
        $this->partialMock(ServerHealth::class)->shouldReceive('uptimeSeconds')->andReturn($seconds);
    }

    public function test_all_well_is_three_lines_and_nothing_else(): void
    {
        $r = $this->get('/health')->assertOk();
        $this->assertSame(self::GOOD, $r->getContent());
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame([], $r->headers->getCookies());

        $this->signIn(Role::Employee);
        $this->assertSame(self::GOOD, $this->get('/health')->getContent(), 'The same for everyone');
    }

    public function test_the_scheduler_is_late_after_fifteen_minutes(): void
    {
        $this->travel(14)->minutes();
        $this->get('/health')->assertSee('scheduler ok');
        $this->travel(2)->minutes();
        $this->get('/health')->assertOk()->assertSee('site ok')->assertSee('scheduler late');
    }

    public function test_no_false_alarm_just_after_a_deploy_or_a_restart_and_a_real_one_soon_after(): void
    {
        $this->travel(3)->hours();
        $this->get('/health')->assertSee('scheduler late');

        $this->artisan('alerts:check --deployed')->assertSuccessful();
        $this->get('/health')->assertSee('scheduler ok');
        $this->travel(16)->minutes();
        $this->get('/health')->assertSee('scheduler late');

        $this->serverUpFor(120);
        $this->get('/health')->assertSee('scheduler ok');
        $this->serverUpFor(16 * 60);
        $this->get('/health')->assertSee('scheduler late');
    }

    public function test_alert_email_says_off_and_problem(): void
    {
        config(['alerts.email' => null]);
        $this->get('/health')->assertSee('alert email off');
        config(['alerts.email' => 'alerts.owner@inbox.test']);

        foreach (AlertSend::NOT_SENT as $status) {
            AlertSend::create(['key' => $status, 'kind' => 'urgent', 'status' => $status, 'attempted_at' => now()]);
            $this->get('/health')->assertSee('alert email problem')->assertSee('site ok');
            AlertSend::create(['key' => $status.' then sent', 'kind' => 'urgent', 'status' => 'sent', 'attempted_at' => now()]);
            $this->get('/health')->assertSee('alert email ok');
        }
    }

    public function test_alert_email_is_ok_only_after_one_really_went(): void
    {
        AlertSend::query()->delete();
        $this->get('/health')->assertOk()->assertSee('alert email not sent yet')->assertDontSee('alert email ok');
        $sending = AlertSend::create(['key' => 'a', 'kind' => 'sample', 'status' => 'sending', 'attempted_at' => now()]);
        $this->get('/health')->assertSee('alert email not sent yet');
        $sending->update(['status' => 'sent']);
        $this->get('/health')->assertSee('alert email ok');
    }

    public function test_a_missing_table_is_a_plain_503(): void
    {
        Schema::drop('alert_state');
        $this->assertSame(self::DOWN, $this->get('/health')->assertStatus(503)->getContent());
    }

    public function test_a_database_that_refuses_is_a_quick_plain_503(): void
    {
        $this->assertDown(fn () => $this->port(listen: false));
    }

    /** The worst case: something accepts the connection and never says a word. */
    public function test_a_database_that_never_answers_is_a_503_within_seconds(): void
    {
        $this->assertDown(fn () => $this->port(listen: true));
    }

    public function test_it_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/health');
        }
        $this->get('/health')->assertStatus(429);
    }

    private function assertDown(callable $port): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->fail('pdo_mysql is needed for this test.');
        }
        $was = config('database.default');
        $timeout = ini_get('mysqlnd.net_read_timeout');
        config(['database.connections.dead' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port(), 'database' => 'example', 'username' => 'example', 'password' => 'not-a-real-password', 'prefix' => '', 'options' => []]]);
        DB::setDefaultConnection('dead');
        try {
            $start = microtime(true);
            $r = $this->withCookies([session()->getName() => 'example', 'remember_web_example' => 'example'])->get('/health');
            $took = microtime(true) - $start;
            $this->assertSame('dead', config('database.default'), 'The usual connection is back');
        } finally {
            DB::setDefaultConnection($was);
        }

        $this->assertSame(self::DOWN, $r->assertStatus(503)->getContent());
        $this->assertLessThan(6, $took);
        $this->assertSame($timeout, ini_get('mysqlnd.net_read_timeout'));
        $this->assertSame([], array_filter([config('database.connections.'.HealthController::CONNECTION.'.password')], fn ($p) => str_contains($r->getContent(), (string) $p)));
    }

    /** @var resource|null */
    private $socket;

    private function port(bool $listen): int
    {
        $this->socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($this->socket, false), ':'), 1);
        if (! $listen) {
            fclose($this->socket);
        }

        return $port;
    }
}
