<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Models\Employer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An employer and a residential building share one record (ADR 0062); an employer's words and occasions stay as they were. */
class OrganizationKindTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_employer_keeps_its_words_and_occasions(): void
    {
        $kind = OrganizationKind::Employer;
        foreach (Role::cases() as $role) {
            $this->assertSame($role->label(), $kind->roleLabel($role));
        }
        $this->assertSame([Occasion::Monthly, Occasion::Welcome, Occasion::Birthday, Occasion::Recognition], $kind->occasions());
        $this->assertSame(Role::EmployerAdmin->dashboardRoute(), $kind->homeRoute());
        $this->assertSame([Occasion::MoveIn, Occasion::Renewal, Occasion::Referral, Occasion::Monthly], OrganizationKind::Building->occasions());
        $this->assertSame(['Building manager', 'Resident'], array_map(OrganizationKind::Building->roleLabel(...), [Role::EmployerAdmin, Role::Employee]));
    }

    public function test_a_new_organization_is_an_employer_and_a_form_can_never_say_otherwise(): void
    {
        $made = Employer::create(['name' => 'Test Employer', 'monthly_allowance_cents' => 1000, 'kind' => 'building']);
        $this->assertFalse($made->isBuilding());
        $this->assertSame('employer', $made->fresh()->kind);
        $this->assertSame([Occasion::Monthly], $made->fresh()->activeOccasions());
    }
}
