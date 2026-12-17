<?php

namespace Tests\Feature;

use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * A sandbox copied from a template built before a deploy that added a
 * migration (here: before is_demo, ADR 0047 step 3) must
 * neither crash nor say "not linked": it shows "This sandbox is out of date"
 * with Start over and Exit, and Start over gives a working one. A template
 * from older code isn't today's, so the scheduler builds a new one.
 */
class SandboxOutOfDateTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->setUpSandboxes();
    }

    /**
     * Makes the running sandbox look like a copy of a template from before
     * the newest migration (email, ADR 0047 step 10): its tables
     * are gone and the newest migration isn't recorded.
     */
    private function makeItOld(): void
    {
        $path = app(SandboxFiles::class)->databasePath($this->sandboxId());
        $pdo = new \PDO('sqlite:'.$path);
        $this->assertSame('2026_12_18_000001_add_email_delivery', SandboxFiles::latestMigration(), 'Point makeItOld at the newest migration');
        foreach (['contact_replies', 'email_opt_outs', 'email_sends'] as $table) {
            $pdo->exec("DROP TABLE {$table}");
        }
        $pdo->exec('ALTER TABLE invitations DROP COLUMN email_proof_hash');
        $pdo->exec('ALTER TABLE users DROP COLUMN email_verification_required');
        $pdo->exec("DELETE FROM migrations WHERE migration = '".SandboxFiles::latestMigration()."'");
        $pdo = null;
        DB::purge(Sandbox::CONNECTION);
    }

    public function test_an_old_sandbox_shows_out_of_date_and_start_over_fixes_it(): void
    {
        $this->startSandbox();
        $old = $this->sandboxId();
        $this->makeItOld();

        foreach ([route('sandbox.home'), route('employer.dashboard'), route('employee.wallet'), route('merchant.dashboard'), route('employer.payroll.csv')] as $uri) {
            $this->sandboxGet($uri)->assertOk()
                ->assertSee('This sandbox is out of date')
                ->assertSee('Start over')
                ->assertDontSee("You're not linked to an organization yet", false);
        }
        // Switching role is refused the same way (no write to the old file).
        $this->sandboxPost(route('sandbox.role'), ['role' => 'employee'])->assertOk()->assertSee('This sandbox is out of date');

        $this->startSandbox();
        $this->assertNotSame($old, $this->sandboxId());
        $this->assertFileDoesNotExist(app(SandboxFiles::class)->databasePath($old));
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertSee('Meridian Policy Group');
    }

    public function test_exit_works_from_an_old_sandbox(): void
    {
        $this->startSandbox();
        $old = $this->sandboxId();
        $this->makeItOld();

        $this->sandboxPost(route('sandbox.exit'), ['confirmed' => Confirmations::EXIT_SANDBOX])->assertRedirect(route('home'));
        $this->assertFileDoesNotExist(app(SandboxFiles::class)->databasePath($old));
    }

    public function test_a_template_from_older_code_is_not_todays(): void
    {
        $files = app(SandboxFiles::class);
        $this->assertStringEndsWith('-'.SandboxFiles::schemaKey().'.sqlite', $files->templatePath());
        $this->assertTrue($files->hasTodaysTemplate());

        $older = str_replace('-'.SandboxFiles::schemaKey().'.sqlite', '-00000000.sqlite', $files->templatePath());
        File::move($files->templatePath(), $older);

        $this->assertFalse($files->hasTodaysTemplate(), 'The scheduler builds a fresh one');
        $files->prune();
        $this->assertFileDoesNotExist($older);
    }
}
