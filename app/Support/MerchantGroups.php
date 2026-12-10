<?php

namespace App\Support;

use App\Models\Merchant;
use Illuminate\Support\Collection;

/**
 * Four groups for showing merchants to people: Food & drink, Shops, Services,
 * Health & fitness. Display only. The stored merchants.category (cafe,
 * restaurant, retail, salon, fitness) is unchanged, and it is what Redemption
 * Fraud Detection, the tax defaults and Merchant Eligibility Matching use.
 * Never pass a group to the signals or the AI.
 */
final class MerchantGroups
{
    /** In the order lists take turns through them. */
    public const GROUPS = [
        'food' => 'Food & drink',
        'shops' => 'Shops',
        'services' => 'Services',
        'fitness' => 'Health & fitness',
    ];

    /** Every stored category, by group (MerchantGroupsTest checks each application category is here). */
    public const OF_CATEGORY = [
        'cafe' => 'food',
        'restaurant' => 'food',
        'retail' => 'shops',
        'salon' => 'services',
        'fitness' => 'fitness',
    ];

    /** Where an unmapped category is shown. */
    public const FALLBACK = 'shops';

    public static function groupOf(string $category): string
    {
        return self::OF_CATEGORY[$category] ?? self::FALLBACK;
    }

    public static function label(string $group): string
    {
        return self::GROUPS[$group] ?? self::GROUPS[self::FALLBACK];
    }

    public static function labelFor(string $category): string
    {
        return self::label(self::groupOf($category));
    }

    /** A known group key, or '' for anything else. */
    public static function known(string $group): string
    {
        return array_key_exists($group, self::GROUPS) ? $group : '';
    }

    /**
     * Take turns through the groups (Food & drink, Shops, Services, Health &
     * fitness, then round again), by name and id within each group, so shops
     * and services sit near the top instead of after every café.
     *
     * @template T of Collection<int, Merchant>
     *
     * @param  T  $merchants
     * @return T
     */
    public static function ordered(Collection $merchants): Collection
    {
        $queues = [];
        foreach (array_keys(self::GROUPS) as $group) {
            $queues[$group] = $merchants
                ->filter(fn (Merchant $m) => self::groupOf((string) $m->category) === $group)
                ->sortBy([['name', 'asc'], ['id', 'asc']])
                ->values()->all();
        }

        $ordered = [];
        while ($queues !== []) {
            foreach ($queues as $group => $queue) {
                if ($queue === []) {
                    unset($queues[$group]);

                    continue;
                }
                $ordered[] = array_shift($queues[$group]);
            }
        }

        // Same collection class as given (an Eloquent collection stays one).
        return $merchants::make($ordered);
    }
}
