<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\Employee;
use App\Models\PayrollCorrection;
use App\Models\User;
use App\Services\EmployeeLeaving;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollNumbers;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;
use Throwable;

/**
 * Two HR admins save at the same moment (ADR 0065), in two real processes with
 * their own connections, several times over: one payroll number never goes to
 * two current people, repayments never add up to more than the gift, and one
 * correction is cancelled once. Runs only on MySQL (the MySQL CI job).
 */
#[OnlyOnMysql]
class MysqlPayrollRaceTest extends TestCase
{
    use DatabaseMigrations, MakesPayrollGifts, PlacesMerchantsInTheDistrict;

    private const ROUNDS = 5;

    /** @var list<User> */
    private array $two;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two processes are only checked against MySQL.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->fail('This test needs PHP\'s pcntl.');
        }
        Bid::create(['name' => 'Example BID', 'city' => 'Washington, DC', 'district_id' => $this->inTheDistrict()['district_id']]);   // so the migrations can be undone afterwards
        $this->travelTo($this->dcTime('2026-11-10 12:00'));
        $this->makePayrollEmployer();
        $this->two = [$this->hr, User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create()];
        $this->joinAsHr($this->two[1], $this->employer);
    }

    public function test_two_people_never_take_the_same_number_at_once(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $people = [$this->person("Ana{$round} Example"), $this->person("Ben{$round} Example")];
            $said = $this->bothAtOnce(fn (int $who) => app(PayrollNumbers::class)->set($this->employer, $people[$who], "00{$round}", $this->two[$who]) ? 'saved' : 'same');
            sort($said);
            $this->assertSame([PayrollNumbers::TAKEN, 'saved'], $said, "Round {$round}");
            $this->assertSame(1, Employee::where('payroll_number', "00{$round}")->count());
        }
    }

    public function test_someone_back_while_their_number_is_given_away_never_leaves_two_with_it(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            [$back, $new] = [$this->person("Ana{$round} Example"), $this->person("Ben{$round} Example")];
            app(PayrollNumbers::class)->set($this->employer, $back, "B-{$round}", $this->hr);
            app(EmployeeLeaving::class)->left($back, $this->hr);
            $said = $this->bothAtOnce(fn (int $who) => $who === 0
                ? (app(EmployeeLeaving::class)->back($back->fresh(), $this->two[0]) ? 'back' : 'not back')
                : (app(PayrollNumbers::class)->set($this->employer, $new, "B-{$round}", $this->two[1], evenIfFormer: true) ? 'saved' : 'same'));
            $this->assertSame('back', $said[0], "Round {$round}");
            $this->assertContains($said[1], ['saved', PayrollNumbers::TAKEN]);
            $this->assertSame(1, Employee::where('payroll_number', "B-{$round}")->whereNull('left_at')->count(), "Round {$round}: {$said[1]}");
        }
    }

    public function test_two_repayments_at_once_never_add_up_to_more_than_the_gift(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $gift = $this->gift($this->person("Ana{$round} Example"));
            $said = $this->bothAtOnce(fn (int $who) => (string) app(PayrollCorrections::class)->repaid($this->employer, $gift, 3000, '2026-11-10', $this->two[$who])->amount_cents);
            sort($said);
            $this->assertSame(['3000', PayrollCorrections::tooMuch(2000)], $said, "Round {$round}");
            $this->assertSame(3000, (int) PayrollCorrection::where('credit_allocation_id', $gift->id)->sum('amount_cents'));
        }
    }

    public function test_one_correction_is_cancelled_once(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $row = app(PayrollCorrections::class)->givenByMistake($this->employer, $this->gift($this->person("Ana{$round} Example")), $this->hr);
            $said = $this->bothAtOnce(fn (int $who) => app(PayrollCorrections::class)->cancel($this->employer, $row, $this->two[$who])->kind->value);
            sort($said);
            $this->assertSame([PayrollCorrections::CANT_CANCEL, 'cancelled'], $said, "Round {$round}");
            $this->assertSame(1, PayrollCorrection::where('cancels_id', $row->id)->count());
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
