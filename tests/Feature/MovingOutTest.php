<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\LeftEmployerEmail;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Auth\SignInEmail;
use App\Services\EmployeeLeaving;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * A resident moves out (ADR 0062). Their address is their own, not a work
 * mailbox, so password links keep going there, with two exceptions (Finn,
 * 2026-12-30): nobody confirmed the address, or an employer marked the same
 * sign-in as left.
 */
class MovingOutTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase, SendsEmail;

    private User $manager;

    private Employer $building;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emailOn();
        $this->manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->building = $this->makeBuilding('Example House', $this->inTheDistrict()['district_id'], 1, $this->manager);
    }

    /** @return array{User, Employee} */
    private function resident(bool $confirmed): array
    {
        $login = User::factory()->withoutMembership()->role(Role::Employee)->create(['email' => 'wren@inbox.test', 'email_verified_at' => $confirmed ? now() : null]);

        return [$login, $this->walletOf($login, $this->building)];
    }

    private function walletOf(User $login, Employer $at): Employee
    {
        OrganizationMembership::ensure($login, Role::Employee, $at);

        return Employee::create(['employer_id' => $at->id, 'display_name' => 'Wren Example', 'user_id' => $login->id]);
    }

    private function resetLinkSent(User $login): bool
    {
        DB::table(config('auth.passwords.users.table'))->delete();
        $login->refresh();
        Password::broker()->sendResetLink(['email' => $login->email]);

        return SignInEmail::forLinks($login) !== null;
    }

    public function test_a_confirmed_address_keeps_getting_password_links(): void
    {
        [$login, $wallet] = $this->resident(confirmed: true);
        Password::broker()->createToken($login);

        app(EmployeeLeaving::class)->left($wallet, $this->manager);

        $this->assertNull($login->refresh()->sign_in_email_untrusted_at);
        $this->assertSame('wren@inbox.test', SignInEmail::forLinks($login));
        $this->assertSame(1, DB::table(config('auth.passwords.users.table'))->count(), 'A link already sent still works');
        $this->actingAsWithoutMembership($login)->get(route('resident.wallet'))->assertOk()->assertSee('You moved out of Example House')->assertDontSee('password links');
    }

    public function test_an_address_nobody_confirmed_stops_getting_them(): void
    {
        [$login, $wallet] = $this->resident(confirmed: false);
        app(EmployeeLeaving::class)->left($wallet, $this->manager);

        $this->assertNotNull($login->refresh()->sign_in_email_untrusted_at);
        $this->assertFalse($this->resetLinkSent($login));
        $this->actingAsWithoutMembership($login)->get(route('resident.wallet'))->assertOk()->assertSee('because nobody confirmed it');

        // Moving back opens nothing again, as for a job.
        app(EmployeeLeaving::class)->back($wallet->refresh(), $this->manager);
        $this->assertNull(SignInEmail::forLinks($login->refresh()));
    }

    public function test_the_employer_rule_wins_whichever_came_first(): void
    {
        $employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 1000, 'district_id' => $this->building->district_id]);
        $hr = User::factory()->create();
        // One sign-in holds one wallet at a time (employees.user_id is unique), so the second place comes after the first.
        foreach (['job first' => [[$employer, $hr], [$this->building, $this->manager]], 'home first' => [[$this->building, $this->manager], [$employer, $hr]]] as $order => $places) {
            $login = User::factory()->withoutMembership()->role(Role::Employee)->create(['email_verified_at' => now()]);
            foreach ($places as [$place, $by]) {
                DB::table('employees')->where('user_id', $login->id)->update(['user_id' => null]);
                app(EmployeeLeaving::class)->left($this->walletOf($login, $place), $by);
            }

            $this->assertNotNull($login->refresh()->sign_in_email_untrusted_at, $order);
            $this->assertNull(SignInEmail::forLinks($login), $order);
        }
    }

    public function test_a_confirmed_address_at_a_job_still_stops(): void
    {
        $login = User::factory()->withoutMembership()->role(Role::Employee)->create(['email_verified_at' => now()]);
        $job = $this->walletOf($login, Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 1000]));
        app(EmployeeLeaving::class)->left($job, $this->manager);
        $this->assertNull(SignInEmail::forLinks($login->refresh()));
    }

    public function test_the_email_says_which_and_the_manager_never_learns_it(): void
    {
        $seen = [];
        foreach ([true, false] as $confirmed) {
            User::where('email', 'wren@inbox.test')->update(['email' => 'earlier@inbox.test']);
            [, $wallet] = $this->resident($confirmed);
            $this->actingAsWithoutMembership($this->manager)->post(route('employer.roster.left', $wallet), ['confirmed' => Confirmations::EMPLOYEE_LEFT])->assertSessionHas('status');
            $seen[] = str_replace($wallet->publicLabel(), 'X', (string) session('status'));
            Mail::assertSent(LeftEmployerEmail::class, fn (LeftEmployerEmail $m) => $m->canReset === $confirmed
                && str_contains($m->render(), $confirmed ? 'you can still reset it by email' : 'because nobody confirmed it'));
        }
        $this->assertSame($seen[0], $seen[1]);
    }
}
