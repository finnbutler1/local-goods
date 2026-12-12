<?php

namespace App\Support;

/**
 * Whether the honesty labels ("Demo: fictional data", "All people and
 * transactions are fictional") follow the world yet (ADR 0047 step 8, the
 * last gap in TenantIsolationTest::KNOWN_DISTRICT_GAPS). Until they do,
 * every page says everything is fictional, which is only true while every
 * organization is a demo one. So `districts:add --real` is refused on the
 * live site while this is false. Step 8 makes the labels follow the world
 * and flips this.
 */
final class HonestyLabels
{
    public const FOLLOW_THE_WORLD = false;

    public static function followTheWorld(): bool
    {
        return self::FOLLOW_THE_WORLD;
    }
}
