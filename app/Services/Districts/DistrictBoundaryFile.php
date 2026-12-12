<?php

namespace App\Services\Districts;

use App\Models\District;
use App\Services\Eligibility\BidBoundary;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;

/**
 * A new district's boundary file (ADR 0047 step 7, `districts:add`):
 * database/districts/<slug>.geojson, committed to the repo with where it
 * came from. Checked before anything is written:
 *
 * - a Feature, or a FeatureCollection with exactly one Feature, whose
 *   geometry is one Polygon with one ring (no holes, no MultiPolygon);
 * - 4 to 2,000 points, closed (first = last), finite, every point inside
 *   the DC area, no edges crossing each other;
 * - between 0.02 and 15 square kilometres;
 * - properties description, source_name, source_url (https) and
 *   source_edited_on (Y-m-d), none empty; a demo district's description
 *   says it is fictional.
 *
 * The stored boundary is the file's exact bytes and its SHA-256, as the
 * Golden Triangle migration stores its file.
 */
final class DistrictBoundaryFile
{
    /** The DC area: longitude west to east, latitude south to north. */
    public const DC_AREA = ['west' => -77.12, 'east' => -76.90, 'south' => 38.79, 'north' => 39.00];

    public const MIN_POINTS = 4;

    public const MAX_POINTS = 2000;

    public const MIN_KM2 = 0.02;

    public const MAX_KM2 = 15.0;

    /** Overlap counts once the shared area is more than this share of the smaller district (shared street edges don't). */
    public const OVERLAP_SHARE = 0.01;

    private const GRID = 150;

    public const PROPERTIES = ['description', 'source_name', 'source_url', 'source_edited_on'];

    /** @param  list<array{0: float, 1: float}>  $ring  [longitude, latitude] points, closed */
    private function __construct(
        public readonly string $bytes,
        public readonly array $ring,
        public readonly array $properties,
    ) {}

    /** @throws InvalidArgumentException naming what is wrong */
    public static function parse(string $bytes, bool $demo): self
    {
        try {
            $data = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The boundary file is not valid JSON.');
        }
        if (! is_array($data)) {
            throw new InvalidArgumentException('The boundary file is not a GeoJSON object.');
        }

        $feature = match ($data['type'] ?? null) {
            'Feature' => $data,
            'FeatureCollection' => count($data['features'] ?? []) === 1 ? ($data['features'][0] ?? null)
                : throw new InvalidArgumentException('The FeatureCollection must hold exactly one Feature.'),
            default => throw new InvalidArgumentException('The boundary file must be a GeoJSON Feature or a FeatureCollection with one Feature.'),
        };
        if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature') {
            throw new InvalidArgumentException('The boundary file must hold one GeoJSON Feature.');
        }

        $geometry = $feature['geometry'] ?? null;
        if (! is_array($geometry) || ($geometry['type'] ?? null) !== 'Polygon') {
            throw new InvalidArgumentException('The geometry must be a single Polygon (not a MultiPolygon or anything else).');
        }
        $rings = $geometry['coordinates'] ?? null;
        if (! is_array($rings) || count($rings) !== 1) {
            throw new InvalidArgumentException('The Polygon must have exactly one ring (no holes).');
        }

        $ring = self::ring($rings[0]);
        $properties = self::properties(is_array($feature['properties'] ?? null) ? $feature['properties'] : [], $demo);

        $file = new self($bytes, $ring, $properties);
        if ($file->crossesItself()) {
            throw new InvalidArgumentException('The boundary crosses itself.');
        }
        $area = $file->areaKm2();
        if ($area < self::MIN_KM2 || $area > self::MAX_KM2) {
            throw new InvalidArgumentException(sprintf('The area is %.3f km²; a district must be between %s and %s km².', $area, self::MIN_KM2, self::MAX_KM2));
        }

        return $file;
    }

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }

    /** Points, the closing point not counted twice. */
    public function pointCount(): int
    {
        return count($this->ring) - 1;
    }

    /** Approximate area (equirectangular, fine at this size). */
    public function areaKm2(): float
    {
        $lat0 = deg2rad(array_sum(array_column($this->ring, 1)) / count($this->ring));
        $sum = 0.0;
        for ($i = 0; $i < count($this->ring) - 1; $i++) {
            [$x1, $y1] = $this->km($this->ring[$i], $lat0);
            [$x2, $y2] = $this->km($this->ring[$i + 1], $lat0);
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }

    public function boundary(): BidBoundary
    {
        return new BidBoundary([[$this->ring]]);
    }

    /**
     * True when this boundary and $other share more than OVERLAP_SHARE of
     * the smaller one's area, by sampling a grid over the box both cover.
     */
    public function overlaps(District $other): bool
    {
        $theirs = $other->boundary();
        $theirRing = $theirs->outerRings()[0] ?? [];
        if ($theirRing === []) {
            return false;
        }
        [$w1, $e1, $s1, $n1] = self::box($this->ring);
        [$w2, $e2, $s2, $n2] = self::box($theirRing);
        $west = max($w1, $w2);
        $east = min($e1, $e2);
        $south = max($s1, $s2);
        $north = min($n1, $n2);
        if ($west >= $east || $south >= $north) {
            return false;
        }

        $mine = $this->boundary();
        $inBoth = 0;
        for ($i = 0; $i < self::GRID; $i++) {
            $lon = $west + ($east - $west) * ($i + 0.5) / self::GRID;
            for ($j = 0; $j < self::GRID; $j++) {
                $lat = $south + ($north - $south) * ($j + 0.5) / self::GRID;
                if ($mine->contains($lat, $lon) && $theirs->contains($lat, $lon)) {
                    $inBoth++;
                }
            }
        }

        $lat0 = deg2rad(($south + $north) / 2);
        $boxKm2 = ($east - $west) * 111.320 * cos($lat0) * ($north - $south) * 110.574;
        $sharedKm2 = $boxKm2 * $inBoth / (self::GRID * self::GRID);
        $theirKm2 = (new self('', $theirRing, []))->areaKm2();

        return $sharedKm2 > self::OVERLAP_SHARE * min($this->areaKm2(), $theirKm2);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function ring(mixed $points): array
    {
        if (! is_array($points) || count($points) < self::MIN_POINTS + 1 || count($points) > self::MAX_POINTS + 1) {
            throw new InvalidArgumentException(sprintf('The ring must have %d to %d points, plus the closing point.', self::MIN_POINTS, self::MAX_POINTS));
        }
        $ring = [];
        foreach (array_values($points) as $n => $point) {
            if (! is_array($point) || count($point) < 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
                || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1])) {
                throw new InvalidArgumentException("Point {$n} is not a pair of numbers.");
            }
            [$lon, $lat] = [(float) $point[0], (float) $point[1]];
            $area = self::DC_AREA;
            if ($lon < $area['west'] || $lon > $area['east'] || $lat < $area['south'] || $lat > $area['north']) {
                throw new InvalidArgumentException("Point {$n} ({$lon}, {$lat}) is outside the DC area.");
            }
            $ring[] = [$lon, $lat];
        }
        if ($ring[0] !== $ring[count($ring) - 1]) {
            throw new InvalidArgumentException('The ring is not closed: its first and last points must be the same.');
        }

        return $ring;
    }

    /** @return array<string, string> */
    private static function properties(array $given, bool $demo): array
    {
        $out = [];
        foreach (self::PROPERTIES as $key) {
            $value = $given[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException("The Feature's properties need a non-empty \"{$key}\".");
            }
            $out[$key] = trim($value);
        }
        if (! str_starts_with($out['source_url'], 'https://') || filter_var($out['source_url'], FILTER_VALIDATE_URL) === false
            || strlen($out['source_url']) > 500) {
            throw new InvalidArgumentException('The property "source_url" must be an https address (500 characters at most).');
        }
        $date = Carbon::createFromFormat('!Y-m-d', $out['source_edited_on']);
        if ($date === false || $date->format('Y-m-d') !== $out['source_edited_on']) {
            throw new InvalidArgumentException('The property "source_edited_on" must be a date like 2026-02-17.');
        }
        if (mb_strlen($out['source_name']) > 255) {
            throw new InvalidArgumentException('The property "source_name" is longer than 255 characters.');
        }
        if ($demo && stripos($out['description'], 'fictional') === false) {
            throw new InvalidArgumentException('A demo district\'s "description" must say it is fictional.');
        }

        return $out;
    }

    /** @return array{0: float, 1: float} */
    private function km(array $point, float $lat0): array
    {
        return [$point[0] * 111.320 * cos($lat0), $point[1] * 110.574];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} west, east, south, north */
    private static function box(array $ring): array
    {
        $lons = array_column($ring, 0);
        $lats = array_column($ring, 1);

        return [min($lons), max($lons), min($lats), max($lats)];
    }

    /** Any two edges that don't share a point cross. */
    private function crossesItself(): bool
    {
        $n = count($this->ring) - 1;
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 2; $j < $n; $j++) {
                if ($i === 0 && $j === $n - 1) {
                    continue;   // the first and last edges meet at the closing point
                }
                if (self::properlyCross($this->ring[$i], $this->ring[$i + 1], $this->ring[$j], $this->ring[$j + 1])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function properlyCross(array $a, array $b, array $c, array $d): bool
    {
        $o = fn ($p, $q, $r) => ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]);
        $d1 = $o($c, $d, $a);
        $d2 = $o($c, $d, $b);
        $d3 = $o($a, $b, $c);
        $d4 = $o($a, $b, $d);

        return (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0));
    }
}
