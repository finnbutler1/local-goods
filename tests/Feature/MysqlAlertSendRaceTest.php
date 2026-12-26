<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\EmailSendStatus;
use App\Mail\AlertEmail;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Services\Alerts\AlertSender;
use App\Services\Email\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Two runs of alerts:check at the same moment, on two connections (ADR 0055):
 * each urgent email and the day's summary go once. Runs only on MySQL.
 */
#[OnlyOnMysql]
class MysqlAlertSendRaceTest extends TestCase
{
    use DatabaseMigrations, SendsEmail;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
        $this->emailOn();
        config(['alerts.email' => 'alerts.owner@inbox.test']);
    }

    protected function tearDown(): void
    {
        if (DB::getDefaultConnection() === 'mysql_other') {
            DB::setDefaultConnection('mysql');
        }
        DB::purge('mysql_other');
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> the time in DC, and the statement just before which the other run does everything */
    public static function moments(): array
    {
        return [
            'an urgent problem' => ['2026-10-27 05:00', 'for update'],
            'the summary' => ['2026-10-27 08:00', 'insert ignore into `alert_emails`'],
        ];
    }

    #[DataProvider('moments')]
    public function test_two_runs_at_the_same_moment_send_each_email_once(string $dc, string $before): void
    {
        $this->travelTo(CarbonImmutable::parse($dc, 'America/New_York')->utc());
        if ($before === 'for update') {
            AlertProblem::create(['kind' => AlertKind::DiskFull, 'open_key' => 'disk_full', 'level' => 'urgent', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
        $sent = [];
        $this->mock(Outbox::class)->shouldReceive('send')->andReturnUsing(function (AlertEmail $m) use (&$sent) {
            $sent[] = $m->envelope()->subject;

            return EmailSendStatus::Sent;
        });

        $other = null;
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$other, $before) {
            if ($other === null && $connection->getName() === 'mysql' && str_contains($sql, $before)) {
                $other = false;
                DB::setDefaultConnection('mysql_other');
                app()->make(AlertSender::class)->sendDue();
                DB::setDefaultConnection('mysql');
                $other = true;
            }
        });
        app(AlertSender::class)->sendDue();

        $this->assertTrue($other, 'the other run never ran');
        $this->assertCount(1, $sent);
        $this->assertSame(['sent'], AlertSend::pluck('status')->all());
    }
}
