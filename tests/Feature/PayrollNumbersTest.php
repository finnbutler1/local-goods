<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\Employee;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\EmployeeLeaving;
use App\Services\Memberships\RevokeMembership;
use App\Services\Payroll\FormerEmployeeHasNumber;
use App\Services\Payroll\PayrollNumbers;
use App\Services\Payroll\PayrollPeriod;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** A person's number in the employer's payroll system (ADR 0065): one current person each, and a former one only once HR confirms. */
class PayrollNumbersTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private Employee $ana;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dcTime('2026-11-10 12:00'));
        $this->makePayrollEmployer();
        [$this->ana, $this->ben] = [$this->person('Ana Example'), $this->person('Ben Example')];
        $this->set($this->ana, '00123');
    }

    private function set(Employee $who, ?string $number, bool $evenIfFormer = false): bool
    {
        return app(PayrollNumbers::class)->set($who->employer, $who, $number, $this->hr, $evenIfFormer);
    }

    public function test_leading_zeros_stay_and_two_current_people_never_share_a_number(): void
    {
        $this->assertSame('00123', $this->ana->fresh()->payroll_number);
        $this->set($this->ana, 'ab-7');
        foreach (['ab-7', 'AB-7', ' ab-7 '] as $same) {
            try {
                $this->set($this->ben, $same, evenIfFormer: true);
                $this->fail('Two people have it');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(PayrollNumbers::TAKEN, $e->getMessage());
            }
        }
        $this->assertNull($this->ben->fresh()->payroll_number);

        // Another employer uses its own numbers.
        $this->makePayrollEmployer('Second Example Employer');
        $this->assertTrue($this->set($this->person('Cy Example'), 'ab-7'));
    }

    public function test_only_plain_numbers_and_never_a_social_security_number(): void
    {
        $this->actingAs($this->hr);
        foreach (['123-45-6789' => PayrollNumbers::LOOKS_LIKE_SSN, '123456789' => PayrollNumbers::LOOKS_LIKE_SSN, '=1+1' => PayrollNumbers::FORMAT, '-5' => PayrollNumbers::FORMAT,
            'a b' => PayrollNumbers::FORMAT, str_repeat('1', 21) => PayrollNumbers::FORMAT, "12\n" => null] as $typed => $why) {
            $answer = $this->post(route('employer.payroll-tax.number.update', $this->ben), ['payroll_number' => (string) $typed]);
            $why === null ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['payroll_number' => $why]);
            $this->assertNull(session()->getOldInput('payroll_number'), 'What was typed is not kept');
        }
        $this->assertSame('12', $this->ben->fresh()->payroll_number);
    }

    public function test_someone_who_left_keeps_the_number_and_hr_must_confirm_before_it_is_used_again(): void
    {
        app(EmployeeLeaving::class)->left($this->ana, $this->hr);
        $this->assertSame('00123', $this->ana->fresh()->payroll_number, 'Payroll still needs it for this year');
        $this->gift($this->person('Dee Example'));

        $to = route('employer.payroll-tax.number.update', $this->ben);
        $page = $this->actingAs($this->hr)->post($to, ['payroll_number' => '00123'])->assertOk()->assertSee('A former employee has this number');
        $page->assertDontSee($this->ana->publicLabel())->assertDontSee('Ana Example');
        $this->assertNull($this->ben->fresh()->payroll_number, 'Nothing is saved before HR confirms');

        $this->post($to, ['payroll_number' => '00123', 'confirmed' => Confirmations::SHARE_FORMER_NUMBER])->assertSessionHas('status');
        $this->assertSame(['00123', '00123'], [$this->ana->fresh()->payroll_number, $this->ben->fresh()->payroll_number]);
    }

    public function test_someone_back_as_a_new_record_can_use_their_old_number(): void
    {
        app(EmployeeLeaving::class)->left($this->ana, $this->hr);
        $again = $this->person('Ana Example');
        try {
            $this->set($again, '00123');
            $this->fail('HR was not asked');
        } catch (FormerEmployeeHasNumber) {
            $this->assertNull($again->fresh()->payroll_number);
        }
        $this->assertTrue($this->set($again, '00123', evenIfFormer: true));

        // The old record comes back too: only one current person may have it, and HR is told.
        $this->actingAs($this->hr)->post(route('employer.roster.back', $this->ana))->assertSessionHas('status', fn ($said) => str_contains($said, 'Someone else on your roster has their old payroll number now'));
        $this->assertSame([null, '00123'], [$this->ana->fresh()->payroll_number, $again->fresh()->payroll_number]);
    }

    public function test_theyre_back_keeps_the_number_when_nobody_took_it(): void
    {
        app(EmployeeLeaving::class)->left($this->ana, $this->hr);
        $this->actingAs($this->hr)->post(route('employer.roster.back', $this->ana))->assertSessionHas('status', fn ($said) => ! str_contains($said, 'payroll number'));
        $this->assertSame('00123', $this->ana->fresh()->payroll_number);
    }

    public function test_removed_access_counts_as_leaving(): void
    {
        $login = User::factory()->role(Role::Employee)->withoutMembership()->create();
        $this->ana->update(['user_id' => $login->id]);
        $membership = OrganizationMembership::ensure($login, Role::Employee, $this->employer);
        $this->assertTrue($this->ana->fresh()->isCurrent());

        app(RevokeMembership::class)->revoke($membership, $this->hr, 'Example reason.');
        $this->assertFalse($this->ana->fresh()->isCurrent());
        $this->assertSame('00123', $this->ana->fresh()->payroll_number);
        $this->expectException(FormerEmployeeHasNumber::class);
        $this->set($this->ben, '00123');
    }

    /** Account deletion isn't built yet (ADR 0065): a deleted account is a record that left, with no name and no login. */
    public function test_after_a_deleted_account_the_gifts_and_number_stay_and_it_counts_as_a_former_employee(): void
    {
        $gift = $this->gift($this->ana);
        app(EmployeeLeaving::class)->left($this->ana, $this->hr);
        $this->ana->fresh()->forceFill(['display_name' => 'Former employee', 'user_id' => null])->save();

        $row = iterator_to_array(PayrollPeriod::days($this->employer, '2026-11-01', '2026-11-30')->rows(), false)[0];
        $this->assertSame(['Gift', '00123', 'G-'.$gift->id, '50.00'], [$row[0], $row[1], $row[5], $row[8]]);
        $this->assertStringNotContainsString('Ana', implode(' ', $row));
        $this->expectException(FormerEmployeeHasNumber::class);
        $this->set($this->ben, '00123');
    }

    public function test_the_audit_log_never_holds_a_number_and_other_people_are_not_found(): void
    {
        $this->set($this->ana, 'ZQ-777');
        $this->set($this->ana, null);
        $lines = AdminAuditEvent::orderBy('id')->get()->toJson();
        $this->assertStringNotContainsString('ZQ-777', $lines);
        $this->assertStringNotContainsString('00123', $lines);
        $this->assertStringContainsString('cleared', $lines);

        $theirs = $this->ana;
        $this->makePayrollEmployer('Second Example Employer');
        $this->actingAs($this->hr)->get(route('employer.payroll-tax.number', $theirs))->assertNotFound();
        $this->post(route('employer.payroll-tax.number.update', $theirs), ['payroll_number' => '1'])->assertNotFound();
        $this->assertNull($theirs->fresh()->payroll_number);
    }
}
