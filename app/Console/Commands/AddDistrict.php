<?php

namespace App\Console\Commands;

use App\Models\Bid;
use App\Models\District;
use App\Services\Districts\DistrictBoundaryFile;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Support\HonestyLabels;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Adds a district and the BID that runs it (ADR 0047 step 7), for the
 * platform admin on the server. A dry run unless --apply; every check runs
 * in the dry run too. It creates no employers, merchants or logins: the
 * first BID admin is invited from /admin/invitations, and the member
 * businesses and program start date are set on Program Fee (with a reason,
 * DistrictProgramSettings).
 *
 * --real was refused on the live site until the honesty labels followed the
 * world (HonestyLabels::FOLLOW_THE_WORLD, true since ADR 0047 step 8); the
 * check stays as a guard. A new real district starts closed to employer
 * sign-up. Never in a sandbox. Prints counts and facts only.
 */
class AddDistrict extends Command
{
    protected $signature = 'districts:add
        {--slug= : Lower-case letters, digits and hyphens, 3 to 40 characters}
        {--name= : The district\'s name}
        {--bid-name= : The name of the BID that runs it}
        {--city= : The BID\'s city, e.g. "Washington, DC"}
        {--boundary= : database/districts/<slug>.geojson}
        {--demo : A fictional district in the demo world}
        {--real : A real district}
        {--apply : Write it (without this, nothing is changed)}';

    protected $description = 'Add a district and its BID from a boundary file in the repo (dry run unless --apply)';

    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/';

    /** Same as scripts/artisan-as-webapp.sh: letters, digits, spaces and . , - (2 to 80, starting with a letter or digit). */
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 .,-]{1,79}$/';

    public const REAL_LOCKED = "Real districts can't be added on the live site yet: every page still says the people and transactions are fictional (ADR 0047 step 8). Nothing was changed.";

    public const IN_SANDBOX = 'districts:add never runs in a sandbox. Nothing was changed.';

    public function handle(): int
    {
        try {
            [$slug, $name, $bidName, $city, $demo, $file] = $this->checked();
        } catch (InvalidArgumentException $e) {
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $world = $demo ? 'demo' : 'real';
        $verb = $this->option('apply') ? 'Created' : 'Would create';
        $this->line(($this->option('apply') ? '' : 'Dry run: nothing was changed. ')."{$verb} 1 district and 1 BID ({$world}):");
        $this->line("  District: {$name} ({$slug}), {$file->pointCount()} points, about ".number_format($file->areaKm2(), 2).' km², boundary sha256 '.substr($file->sha256(), 0, 8).'…');
        $this->line("  BID: {$bidName}, {$city}");
        $this->line('  No employers, merchants or logins are created.');

        if ($this->option('apply')) {
            DB::transaction(function () use ($slug, $name, $bidName, $city, $demo, $file) {
                $district = District::create([
                    'name' => $name, 'slug' => $slug, 'is_demo' => $demo,
                    'boundary_geojson' => $file->bytes, 'boundary_sha256' => $file->sha256(),
                    'description' => $file->properties['description'], 'source_name' => $file->properties['source_name'],
                    'source_url' => $file->properties['source_url'], 'source_edited_on' => $file->properties['source_edited_on'],
                    'retrieved_on' => now('America/New_York')->toDateString(),
                ]);
                Bid::create(['name' => $bidName, 'city' => $city, 'district_id' => $district->id]);
            });
        }

        $this->line('Next: set Member businesses and the program start date on Program Fee (choose this district), then invite the first BID admin from /admin/invitations.');
        if (! $this->option('apply')) {
            $this->line('Run the same command with --apply to write it.');
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: bool, 5: DistrictBoundaryFile} */
    private function checked(): array
    {
        if (Sandbox::active() || in_array(DB::getDefaultConnection(), [Sandbox::CONNECTION, SandboxTemplateBuilder::CONNECTION], true)) {
            throw new InvalidArgumentException(self::IN_SANDBOX);
        }
        if ($this->option('demo') === $this->option('real')) {
            throw new InvalidArgumentException('Give exactly one of --demo or --real.');
        }
        $demo = (bool) $this->option('demo');
        if (! $demo && app()->isProduction() && ! HonestyLabels::followTheWorld()) {
            throw new InvalidArgumentException(self::REAL_LOCKED);
        }

        $slug = (string) $this->option('slug');
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new InvalidArgumentException('--slug must be 3 to 40 lower-case letters, digits or hyphens.');
        }
        $texts = [];
        foreach (['name', 'bid-name', 'city'] as $option) {
            $value = trim((string) $this->option($option));
            if (preg_match(self::NAME_PATTERN, $value) !== 1) {
                throw new InvalidArgumentException("--{$option} must be 2 to 80 letters, digits, spaces or . , - (starting with a letter or digit).");
            }
            $texts[] = $value;
        }
        [$name, $bidName, $city] = $texts;

        if ((string) $this->option('boundary') !== "database/districts/{$slug}.geojson") {
            throw new InvalidArgumentException("--boundary must be database/districts/{$slug}.geojson.");
        }
        $path = rtrim((string) config('districts.boundary_dir'), '/')."/{$slug}.geojson";
        if (! is_file($path) || is_link($path)) {
            throw new InvalidArgumentException("There is no boundary file at database/districts/{$slug}.geojson.");
        }

        if (District::where('slug', $slug)->exists()) {
            throw new InvalidArgumentException("A district with the slug {$slug} already exists.");
        }
        if (District::where('name', $name)->exists()) {
            throw new InvalidArgumentException("A district named {$name} already exists.");
        }

        $file = DistrictBoundaryFile::parse((string) file_get_contents($path), $demo);

        foreach (District::where('is_demo', $demo)->orderBy('id')->get() as $other) {
            if ($file->overlaps($other)) {
                throw new InvalidArgumentException("The boundary overlaps {$other->name}, another ".($demo ? 'demo' : 'real').' district.');
            }
        }

        return [$slug, $name, $bidName, $city, $demo, $file];
    }
}
