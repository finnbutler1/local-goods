<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use Database\Seeders\SandboxSecondDistrictSeeder;

/**
 * The honesty labels follow the world (ADR 0047 step 8). "Demo: fictional
 * data" and "All people and transactions are fictional" are said only
 * where they are true: signed out (the public pages show the demo), inside
 * a sandbox, to a judge, and to anyone whose every organization is a demo
 * one. Anyone signed in to a real organization is told instead that this
 * is a prototype in Stripe test mode with no real money, with no claim
 * that the people are fictional. The platform admin sees every district,
 * so they get the demo wording only while no real district exists.
 *
 * FOLLOW_THE_WORLD was the switch that kept `districts:add --real` off the
 * live site until this was done.
 */
final class HonestyLabels
{
    public const FOLLOW_THE_WORLD = true;

    /** The money half of the real-world wording; never "live mode" or "real money moves" (PublicClaimsTest). */
    public const NO_REAL_MONEY = 'no real money is charged or paid out';

    public const REAL_TITLE = 'Prototype';

    public static function followTheWorld(): bool
    {
        return self::FOLLOW_THE_WORLD;
    }

    /** Whether the fictional-data wording is true for what $user is shown. */
    public static function demoFor(?User $user): bool
    {
        if ($user === null || Sandbox::active() || $user->isReadOnly()) {
            return true;
        }
        if ($user->hasRole(Role::PlatformAdmin)) {
            return ! District::where('is_demo', false)->exists();
        }

        return self::everyMembershipIsDemo($user);
    }

    /** One district's pages: the fictional wording only for a demo district. */
    public static function demoForDistrict(?District $district): bool
    {
        return Sandbox::active() || $district === null || $district->is_demo;
    }

    /** "Payments run in Stripe test mode", "Payments are simulated", or that they are paused (blocked). */
    public static function moneyMode(): string
    {
        return match (StripeMode::current()) {
            StripeMode::STRIPE => 'Payments run in Stripe test mode',
            StripeMode::BLOCKED => 'Payments are paused',
            default => 'Payments are simulated',
        };
    }

    /** The sentence a real-world page shows where a demo page says its data is fictional. */
    public static function realLine(): string
    {
        return 'Prototype. '.self::moneyMode().': '.self::NO_REAL_MONEY.'.';
    }

    /**
     * The one notice on a district's impact reports (ADR 0060), on screen, on
     * paper and in the file. A demo of a real place says it isn't that
     * place's BID. Only the sandbox's invented district has no BID to name.
     */
    public static function reportNotice(?District $district): string
    {
        if (! self::demoForDistrict($district)) {
            return self::realLine();
        }
        $bid = match (true) {
            $district === null => 'Not affiliated with or endorsed by any BID. ',
            $district->slug === SandboxSecondDistrictSeeder::SLUG => '',
            default => 'Not affiliated with or endorsed by the '.str($district->bid->name ?? $district->name)->finish(' BID').'. ',
        };

        return "Fictional demonstration. {$bid}Every person, shop and payment is made up: no real money.";
    }

    private static function everyMembershipIsDemo(User $user): bool
    {
        $memberships = OrganizationMembership::where('user_id', $user->id)->active()->get(['organization_type', 'organization_id']);

        foreach ($memberships as $m) {
            $model = match ($m->organization_type) {
                OrganizationMembership::TYPE_DISTRICT => District::class,
                OrganizationMembership::TYPE_EMPLOYER => Employer::class,
                OrganizationMembership::TYPE_MERCHANT => Merchant::class,
                default => null,
            };
            if ($model !== null && $model::whereKey($m->organization_id)->where('is_demo', false)->exists()) {
                return false;
            }
        }

        return true;
    }
}
