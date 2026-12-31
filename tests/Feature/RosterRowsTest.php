<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Services\Invitations\RosterRows;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * The roster (ADR 0047 step 6): an HR admin adds someone, and may rename or
 * remove a row only while it has no login, no open invite and no money
 * history; otherwise the button doesn't show and the route is a 404.
 */
class RosterRowsTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_history_tables_cover_every_employee_id_column(): void
    {
        $found = [];
        foreach (Schema::getTableListing() as $table) {
            $table = str_contains($table, '.') ? substr($table, strpos($table, '.') + 1) : $table;
            if ($table !== 'invitations' && Schema::hasColumn($table, 'employee_id')) {
                $found[] = $table;
            }
        }
        sort($found);
        $this->assertSame(RosterRows::HISTORY_TABLES, $found, 'A new table pointing at employees: decide whether it blocks removing a roster row.');
    }

    public function test_add_rename_and_remove_a_fresh_row(): void
    {
        $this->hrAdmin();
        $this->post(route('employer.roster.store'), ['display_name' => 'Quill Ashdown'])->assertRedirect(route('employer.people').'#roster');
        $row = Employee::where('display_name', 'Quill Ashdown')->sole();
        $this->assertSame($this->firstEmployer()->id, $row->employer_id);
        $this->get(route('employer.people'))->assertOk()->assertSee($row->publicLabel())->assertDontSee('Quill Ashdown')
            ->assertSee(route('employer.roster.destroy', $row), false);

        $this->post(route('employer.roster.update', $row), ['display_name' => 'Quill Ashdown-Reyes'])->assertRedirect();
        $this->assertSame('Quill Ashdown-Reyes', $row->fresh()->display_name);

        $this->post(route('employer.roster.destroy', $row))->assertOk()->assertSee('Remove from roster');
        $this->assertNotNull($row->fresh());
        $this->post(route('employer.roster.destroy', $row), ['confirmed' => Confirmations::REMOVE_ROSTER_ROW])->assertRedirect();
        $this->assertNull($row->fresh());
    }

    /** The check is inside, so a new page that forgets it still can't touch another employer's row. */
    public function test_another_employers_row_is_never_renamed_or_removed(): void
    {
        $row = $this->rosterRow(null, 'Quill Ashdown');
        $other = Employer::forceCreate(['name' => 'Other Example Employer', 'monthly_allowance_cents' => 5000, 'staff_count' => 10, 'is_demo' => true]);
        $roster = app(RosterRows::class);

        $this->assertThrows(fn () => $roster->rename($other, $row, 'Someone Else'), InvalidArgumentException::class, RosterRows::NOT_EDITABLE);
        $this->assertThrows(fn () => $roster->remove($other, $row), InvalidArgumentException::class, RosterRows::NOT_EDITABLE);
        $this->assertSame('Quill Ashdown', $row->fresh()->display_name);

        $roster->remove($row->employer, $row);
        $this->assertNull($row->fresh());
    }

    public function test_a_row_with_a_login_an_invite_or_money_history_cant_be_changed(): void
    {
        $hr = $this->hrAdmin();
        $withLogin = Employee::whereNotNull('user_id')->orderBy('id')->first() ?? tap($this->rosterRow(), fn ($r) => $r->forceFill(['user_id' => $hr->id])->save());
        $invited = $this->rosterRow(null, 'Invited Person');
        $this->makeInvite($hr, Role::Employee, 'invited.person@example.test', $invited);
        $withMoney = $this->rosterRow(null, 'Has Money');
        CreditLedgerEntry::forceCreate(['employee_id' => $withMoney->id, 'amount_cents' => 0, 'type' => 'allowance', 'description' => 'Test line']);

        $page = $this->get(route('employer.people'))->assertOk();
        foreach ([$withLogin, $invited, $withMoney] as $row) {
            $page->assertDontSee(route('employer.roster.destroy', $row), false);
            $this->post(route('employer.roster.update', $row), ['display_name' => 'Changed Name'])->assertNotFound();
            $this->post(route('employer.roster.destroy', $row), ['confirmed' => Confirmations::REMOVE_ROSTER_ROW])->assertNotFound();
            $this->assertNotNull($row->fresh());
            $this->assertNotSame('Changed Name', $row->fresh()->display_name);
        }
    }
}
