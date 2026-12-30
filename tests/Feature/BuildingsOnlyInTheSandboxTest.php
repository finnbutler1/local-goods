<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Employer;
use App\Models\User;
use Database\Seeders\SandboxBuildingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** In this version no real building can join (ADR 0062): only the sandbox's seeder makes one, and it runs nowhere else. */
class BuildingsOnlyInTheSandboxTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase;

    public function test_only_the_sandbox_seeder_sets_an_organizations_kind(): void
    {
        $writes = [];
        foreach ([...File::allFiles(app_path()), ...File::allFiles(database_path('seeders')), ...File::allFiles(base_path('routes'))] as $file) {
            if (preg_match('/[\'"]kind[\'"]\s*=>\s*(OrganizationKind|[\'"]building)|->kind\s*=\s*(OrganizationKind|[\'"]building)/', $file->getContents()) === 1) {
                $writes[] = $file->getFilename();
            }
        }
        $this->assertSame(['SandboxBuildingsSeeder.php'], $writes);
        $this->assertNotContains('kind', (new Employer)->getFillable());
    }

    public function test_the_seeder_refuses_any_other_database(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('for sandbox templates only');
        $this->inTheDistrict();
        (new SandboxBuildingsSeeder)->run(District::orderBy('id')->firstOrFail(), User::factory()->create());
    }
}
