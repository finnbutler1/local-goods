<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\Bid;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\MonthlyGifts;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;
use Throwable;

/**
 * Two HR admins approve the same month at the same moment (ADR 0061), in two
 * real processes with their own connections, several times over: the gifts are
 * given once, and the other one is told that something changed. Runs only on
 * MySQL (the MySQL CI job).
 */
#[OnlyOnMysql]
class MysqlMonthlyGiftsRaceTest extends TestCase
{
    use DatabaseMigrations, PlacesMerchantsInTheDistrict;

    private const ROUNDS = 5;

    private const PEOPLE = 12;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two processes are only checked against MySQL.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->fail('This test needs PHP\'s pcntl.');
        }
    }

    public function test_two_hr_admins_approving_at_once_give_the_gifts_once(): void
    {
        $hr = [User::factory()->role(Role::EmployerAdmin)->create(), User::factory()->role(Role::EmployerAdmin)->create()];

        Bid::create(['name' => 'Example BID', 'city' => 'Washington, DC', 'district_id' => $this->inTheDistrict()['district_id']]);   // so the migrations can be undone afterwards
        foreach (range(1, self::ROUNDS) as $round) {
            $this->travelTo('2026-12-02 15:00:00');
            $employer = Employer::create(['name' => "Example Employer {$round}", 'monthly_allowance_cents' => 15000, 'staff_count' => 20, 'district_id' => $this->inTheDistrict()['district_id']]);
            $people = array_map(fn ($n) => Employee::create(['employer_id' => $employer->id, 'display_name' => "Test Person{$n}"]), range(1, self::PEOPLE));
            // Enough for both, twice over: only the check may stop the second.
            app(CreditLedger::class)->purchase($employer, 15000 * self::PEOPLE * 5, "EXAMPLE-{$round}");
            app(CreditLedger::class)->allocateMany($employer, $people, 15000, Occasion::Monthly);
            $this->travelTo('2027-01-04 15:00:00');
            $seen = app(MonthlyGifts::class)->plan($employer->fresh(), now())['seen'];

            $said = $this->bothAtOnce(fn (int $who) => count(app(MonthlyGifts::class)->approve($employer, '2027-01', array_column($people, 'id'), $seen, $hr[$who], taxCover: TaxCover::Employee)));

            sort($said);
            $this->assertSame([(string) self::PEOPLE, MonthlyGifts::CHANGED], $said, "Round {$round}");
            $january = CreditAllocation::where('employer_id', $employer->id)->where('allocated_at', '>=', '2027-01-01');
            $this->assertSame([self::PEOPLE, self::PEOPLE], [$january->count(), $january->distinct()->count('employee_id')]);
            $this->assertSame(2 * self::PEOPLE, CreditLedgerEntry::whereIn('credit_allocation_id', $january->pluck('id'))->count());
            $this->assertSame(15000 * self::PEOPLE * 3, $employer->balanceCents());
        }
    }

    /**
     * Runs $do twice, in two processes that start together, and returns what each said.
     *
     * @return list<string>
     */
    private function bothAtOnce(callable $do): array
    {
        $files = [tempnam(sys_get_temp_dir(), 'lg-race-'), tempnam(sys_get_temp_dir(), 'lg-race-')];
        DB::purge();   // a connection can't be shared by two processes
        $start = microtime(true) + 0.3;
        $children = [];
        foreach ([0, 1] as $who) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::connection()->getPdo();
                    usleep((int) max(0, ($start - microtime(true)) * 1e6));
                    $answer = (string) $do($who);
                } catch (InvalidArgumentException $e) {
                    $answer = $e->getMessage();
                } catch (Throwable $e) {
                    $answer = $e::class.': '.$e->getMessage();
                }
                file_put_contents($files[$who], $answer);
                posix_kill(getmypid(), SIGKILL);   // leaves without PHPUnit's own ending
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $said = array_map(file_get_contents(...), $files);
        array_map(unlink(...), $files);

        return $said;
    }
}
