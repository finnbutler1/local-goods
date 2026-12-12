<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => Role::Employee,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function role(Role $role): static
    {
        return $this->state(fn (array $attributes) => ['role' => $role]);
    }

    /** No membership is added: for the "not linked" cases (ADR 0047 step 5). */
    public function withoutMembership(): static
    {
        // Runs after configure()'s callback: takes back the membership it gave (a test row, query builder).
        return $this->afterCreating(function (User $user) {
            DB::table('organization_memberships')->where('user_id', $user->id)->delete();
            app(CurrentOrganization::class)->forget();
        });
    }

    /**
     * Every place that makes a login makes its membership (ADR 0047), and
     * since step 5 the membership decides the role. An admin login made here
     * gets the one the step-1 backfill gives: the platform, the default
     * district, the lowest-id employer (when it exists). Employees and
     * merchants get theirs when they're signed in (Tests\TestCase::actingAs),
     * once their wallet or shop exists.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            // A migration safety test may build a login before these tables exist.
            if (! Schema::hasTable('organization_memberships') || ! Schema::hasTable('districts')) {
                return;
            }
            $organization = match ($user->role) {
                Role::PlatformAdmin => null,
                Role::BidAdmin => District::where('slug', config('districts.default_slug'))->first(),
                Role::EmployerAdmin => Employer::orderBy('id')->first(),
                default => false,
            };
            if ($organization !== false && ($organization !== null || $user->role === Role::PlatformAdmin)) {
                OrganizationMembership::ensure($user, $user->role, $organization);
            }
        });
    }
}
