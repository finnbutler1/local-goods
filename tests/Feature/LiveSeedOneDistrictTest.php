<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Merchant;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * The second demo district exists in sandbox templates only (ADR 0047 step
 * 4): what the deploy hook runs on live leaves exactly one district, the
 * seeder refuses to run anywhere but the template being built, and only the
 * template builder runs it.
 */
class LiveSeedOneDistrictTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_fresh_live_style_seed_has_exactly_one_district(): void
    {
        // What the predeploy hook runs after migrating (DeployHookTest pins the hook itself).
        $this->artisan('demo:seed-accounts')->assertSuccessful();
        $this->artisan('demo:seed-if-empty')->assertSuccessful();
        $this->artisan('demo:seed-if-empty')->assertSuccessful();

        $this->assertSame(['golden-triangle'], District::pluck('slug')->all());
        $this->assertSame(0, Merchant::whereIn('name', [...SandboxSecondDistrictSeeder::merchantNames(), ...array_column(SandboxBuildingsSeeder::SHOPS, 0)])->count());
    }

    public function test_the_seeder_refuses_outside_the_sandbox_template_build(): void
    {
        try {
            (new SandboxSecondDistrictSeeder)->run();
            $this->fail('The second demo district was seeded on the main connection.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sandbox templates only', $e->getMessage());
        }

        $this->assertSame(1, District::count());
    }

    public function test_only_the_sandbox_template_builder_runs_it(): void
    {
        $runs = [];
        foreach ([...File::allFiles(app_path()), ...File::allFiles(database_path()), ...File::allFiles(base_path('routes'))] as $file) {
            if (preg_match('/new\s+SandboxSecondDistrictSeeder|SandboxSecondDistrictSeeder::class/', $file->getContents())) {
                $runs[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }

        $this->assertSame(['app/Services/Sandbox/SandboxTemplateBuilder.php'], $runs);
    }
}
