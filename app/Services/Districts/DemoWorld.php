<?php

namespace App\Services\Districts;

use App\Models\Bid;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use LogicException;

/**
 * The demo world vs real organizations (ADR 0047 §7, step 3). The district
 * decides the world: a BID, employer or merchant always has the same
 * is_demo as its district.
 *
 * Enforced on every Eloquent save by a saving hook on Bid, Employer and
 * Merchant (sync) and on District (guardDistrict), so every path that
 * creates one (seeders, merchant applications, the sandbox, tests) gets it
 * without remembering:
 * - a row with no district keeps what it was given (default: real);
 * - a new row, or one getting its first district, takes the district's
 *   world unless it was given one;
 * - any other save where the two differ is refused (a wrong value, moving
 *   to a district of the other world, flipping the flag alone);
 * - a district's world can't change once a BID, employer or merchant
 *   belongs to it.
 *
 * Only two writes go around the hooks: the migration's backfill (marks
 * every row of the time demo) and DemoResetter's query-builder deletes;
 * neither mixes the worlds. The flag never reaches fraud signals or the AI
 * (FraudInputDistrictTest).
 */
class DemoWorld
{
    public const MISMATCH = 'A BID, employer or merchant always belongs to the same world (demo or real) as its district. Nothing was saved.';

    public const DISTRICT_IN_USE = 'This district already has a BID, employer or merchant, so it can\'t move between the demo world and the real one. Nothing was saved.';

    /** Called by the saving hook of Bid, Employer and Merchant. */
    public static function sync(Bid|Employer|Merchant $model): void
    {
        if ($model->exists && ! $model->isDirty(['district_id', 'is_demo'])) {
            return;
        }

        $given = $model->exists ? $model->isDirty('is_demo') : array_key_exists('is_demo', $model->getAttributes());

        if ($model->district_id === null) {
            if (! $given && ! $model->exists) {
                $model->is_demo = false;
            }

            return;
        }

        $world = (bool) District::whereKey($model->district_id)->value('is_demo');
        $firstDistrict = ! $model->exists || $model->getOriginal('district_id') === null;

        if (! $given && $firstDistrict) {
            $model->is_demo = $world;

            return;
        }

        if ((bool) $model->is_demo !== $world) {
            throw new LogicException(self::MISMATCH);
        }
    }

    /** Called by District's saving hook. */
    public static function guardDistrict(District $district): void
    {
        if (! $district->exists || ! $district->isDirty('is_demo')) {
            return;
        }

        $inUse = Bid::where('district_id', $district->id)->exists()
            || Employer::where('district_id', $district->id)->exists()
            || Merchant::where('district_id', $district->id)->exists();

        if ($inUse) {
            throw new LogicException(self::DISTRICT_IN_USE);
        }
    }
}
