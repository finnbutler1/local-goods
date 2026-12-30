<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\Buildings\BuildingGifts;
use App\Services\CreditLedger;
use App\Services\CreditOptOut;
use App\Services\EmployeeLeaving;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/**
 * A building manager gives credits (ADR 0062): the list first, then exactly
 * that list or nothing. The amount is never typed, a second move-in gift is
 * refused, and a second renewal or referral in a month needs a tick.
 */
class BuildingGiftsTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private Employer $building;

    private User $manager;

    /** @var list<Employee> */
    private array $residents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-14 12:00', 'America/New_York')->utc());
        $this->manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->building = $this->makeBuilding('Example House', $this->inTheDistrict()['district_id'], 3, $this->manager);
        $this->residents = $this->building->employees()->orderBy('id')->get()->all();
        app(CreditLedger::class)->purchase($this->building, 100000, 'TEST-1');
        $this->actingAsWithoutMembership($this->manager);
    }

    /** @param  list<Employee>  $to */
    private function preview(Occasion $for, array $to): TestResponse
    {
        return $this->post(route('building.give.preview'), ['occasion' => $for->value, 'who' => 'some', 'resident_ids' => array_map(fn (Employee $r) => (string) $r->id, $to)]);
    }

    /** @param  list<Employee>  $to */
    private function give(Occasion $for, array $to, array $with = []): TestResponse
    {
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $this->preview($for, $to)->assertOk()->getContent(), $seen);

        return $this->post(route('building.give.store'), $with + ['occasion' => $for->value, 'seen' => $seen[1] ?? str_repeat('0', 64), 'resident_ids' => array_map(fn (Employee $r) => (string) $r->id, $to)]);
    }

    public function test_the_preview_shows_the_list_and_saves_nothing(): void
    {
        $this->preview(Occasion::MoveIn, [$this->residents[0], $this->residents[1]])->assertOk()
            ->assertSee('$100.00 each to 2 residents, $200.00 in all.')->assertSee('Nothing has been given yet.')->assertSee($this->residents[0]->publicLabel())
            ->assertDontSee('Test Resident')->assertDontSee('employee', false);

        $this->assertSame(0, CreditAllocation::count());
        $this->assertSame(100000, $this->building->fresh()->balanceCents());
    }

    public function test_approving_gives_everyone_the_buildings_own_amount_and_writes_it_down(): void
    {
        $this->give(Occasion::MoveIn, [$this->residents[0], $this->residents[1]], ['amount' => '900'])->assertRedirect(route('building.home'))
            ->assertSessionHas('status', '$100.00 move-in credit sent to each of 2 residents ($200.00 in all). They can spend it now.');

        $this->assertSame([10000, 10000], CreditAllocation::orderBy('id')->pluck('amount_cents')->all());
        $this->assertSame(80000, $this->building->fresh()->balanceCents());
        $this->assertSame(1, AdminAuditEvent::where('action', AuditAction::CreditsGiven->value)->count());
        $this->assertTrue(app(SolvencyCheck::class)->history()->passed());
    }

    public function test_a_second_move_in_gift_is_refused_even_years_later(): void
    {
        $this->give(Occasion::MoveIn, [$this->residents[0]]);
        $this->travel(2)->years();

        $this->preview(Occasion::MoveIn, [$this->residents[0]])->assertOk()->assertSee('Already had a move-in gift: gets nothing')->assertDontSee('name="seen"', false);
        $this->give(Occasion::MoveIn, [$this->residents[0]])->assertSessionHas('error');
        $this->assertSame(1, CreditAllocation::count());

        // Someone new on the same list still gets theirs, and only they do.
        $this->give(Occasion::MoveIn, [$this->residents[0], $this->residents[1]])->assertSessionHas('status');
        $this->assertSame([1, 1], CreditAllocation::selectRaw('COUNT(*) as n')->groupBy('employee_id')->pluck('n')->map(fn ($n) => (int) $n)->all());
    }

    public function test_a_second_renewal_or_referral_in_a_month_needs_the_extra_tick(): void
    {
        foreach ([Occasion::Renewal, Occasion::Referral] as $i => $for) {
            $this->give($for, [$this->residents[$i]])->assertSessionHas('status');
            $this->give($for, [$this->residents[$i]])->assertSessionHas('error', BuildingGifts::TICK_AGAIN);
            $this->assertSame(1, CreditAllocation::where('occasion', $for->value)->count());
            $this->give($for, [$this->residents[$i]], ['again' => '1'])->assertSessionHas('status');
            $this->assertSame(2, CreditAllocation::where('occasion', $for->value)->count());
        }

        // Next month in Washington, DC it is the first one again.
        $this->travelTo(Carbon::parse('2026-11-01 00:30', 'America/New_York')->utc());
        $this->give(Occasion::Renewal, [$this->residents[0]])->assertSessionHas('status');
    }

    public function test_the_monthly_gift_is_once_a_month(): void
    {
        $this->give(Occasion::Monthly, [$this->residents[0]])->assertSessionHas('status');
        $this->give(Occasion::Monthly, [$this->residents[0]], ['again' => '1'])->assertSessionHas('error');
        $this->assertSame(1, CreditAllocation::count());
    }

    public function test_nothing_is_given_when_anything_changed_since_the_list(): void
    {
        $page = $this->preview(Occasion::MoveIn, [$this->residents[0], $this->residents[1]])->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $seen);
        $send = fn (array $ids) => $this->post(route('building.give.store'), ['occasion' => 'move_in', 'seen' => $seen[1], 'resident_ids' => array_map(strval(...), $ids)]);

        $send([$this->residents[0]->id])->assertSessionHas('error', BuildingGifts::CHANGED);   // another list
        app(CreditOptOut::class)->stop($this->residents[1], $this->manager);
        $send([$this->residents[0]->id, $this->residents[1]->id])->assertSessionHas('error', BuildingGifts::CHANGED);
        $this->building->update(['move_in_cents' => 20000]);
        $send([$this->residents[0]->id, $this->residents[1]->id])->assertSessionHas('error', BuildingGifts::CHANGED);
        $this->assertSame(0, CreditAllocation::count());
    }

    public function test_the_same_form_sent_twice_gives_once(): void
    {
        $page = $this->preview(Occasion::Renewal, [$this->residents[0]])->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $seen);
        preg_match('/name="request_key" value="([^"]+)"/', $page, $key);
        $send = ['occasion' => 'renewal', 'seen' => $seen[1], 'resident_ids' => [(string) $this->residents[0]->id], 'request_key' => $key[1]];

        $this->post(route('building.give.store'), $send)->assertSessionHas('status');
        $this->post(route('building.give.store'), $send)->assertRedirect(route('building.home'));
        $this->assertSame(1, CreditAllocation::count());
    }

    public function test_people_who_moved_out_or_opted_out_get_nothing(): void
    {
        app(EmployeeLeaving::class)->left($this->residents[0], $this->manager);
        app(CreditOptOut::class)->stop($this->residents[1], $this->manager);

        $this->preview(Occasion::MoveIn, $this->residents)->assertSee('Moved out: gets nothing')->assertSee('Opted out: gets nothing')->assertSee('to 1 resident,');
        $this->give(Occasion::MoveIn, $this->residents)->assertSessionHas('status');
        $this->assertSame([$this->residents[2]->id], CreditAllocation::pluck('employee_id')->all());
    }

    public function test_more_than_is_left_gives_nothing(): void
    {
        $this->building->update(['move_in_cents' => 60000]);
        $this->preview(Occasion::MoveIn, [$this->residents[0], $this->residents[1]])->assertSee('You need $200.00 more in credits.')->assertDontSee('name="seen"', false);
        $this->assertSame(0, CreditAllocation::count());
    }

    public function test_an_occasion_without_an_amount_is_off(): void
    {
        $this->building->update(['referral_cents' => null]);
        $this->get(route('building.give'))->assertOk()->assertSee('Lease renewal')->assertDontSee('Resident referral');
        $this->preview(Occasion::Referral, [$this->residents[0]])->assertSessionHasErrors('resident_ids');
        foreach (['welcome', 'birthday', 'recognition', 'nonsense'] as $not) {
            $this->post(route('building.give.preview'), ['occasion' => $not, 'who' => 'all'])->assertSessionHasErrors('occasion');
        }
    }

    public function test_a_resident_of_another_building_is_never_on_the_list(): void
    {
        $other = $this->makeBuilding('Other House', $this->building->district_id, 1)->employees()->firstOrFail();
        $this->preview(Occasion::MoveIn, [$this->residents[0], $other])->assertSessionHasErrors('resident_ids');
        $this->post(route('building.give.store'), ['occasion' => 'move_in', 'seen' => str_repeat('a', 64), 'resident_ids' => [(string) $other->id]])->assertSessionHas('error');
        $this->assertSame(0, CreditAllocation::count());
    }

    public function test_amounts_are_saved_and_an_empty_one_switches_the_occasion_off(): void
    {
        $this->post(route('building.amounts.update'), ['monthly_allowance_cents' => '30', 'move_in_cents' => '62.50', 'renewal_cents' => '', 'referral_cents' => '40'])
            ->assertRedirect(route('building.home').'#amounts')->assertSessionHas('status');
        $this->assertSame([3000, 6250, null, 4000], array_values($this->building->fresh()->only(['monthly_allowance_cents', 'move_in_cents', 'renewal_cents', 'referral_cents'])));
        $this->post(route('building.amounts.update'), ['monthly_allowance_cents' => '', 'move_in_cents' => '-1'])->assertSessionHasErrorsIn('amounts', ['monthly_allowance_cents', 'move_in_cents']);
    }
}
