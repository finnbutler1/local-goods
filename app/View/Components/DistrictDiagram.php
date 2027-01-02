<?php

namespace App\View\Components;

use App\Models\District;
use App\Services\Eligibility\BidBoundary;
use App\Support\Districts\DistrictMap;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * The district as a transit diagram (ADR 0038): the stored boundary from
 * data/sources/golden_triangle_bid.geojson, four main streets and the given
 * stops on one closed teal line, drawn with the same projection as
 * <x-district-map> (DistrictMap). Display only: it reads the boundary file,
 * never the database or the network.
 */
class DistrictDiagram extends Component
{
    /** Labels may run past the boundary's padding, so the drawing is a little wider. */
    public const BLEED = 20;

    /** With more linked stops than this, no line joins them, and a name with no room shows only when pointed at or focused. */
    public const CROWDED = 20;

    /**
     * The four streets that frame the district, as [latitude, longitude]
     * points, each with where its label sits (on the first segment).
     */
    public const STREETS = [
        ['K ST NW', [[38.902350, -77.048924], [38.902350, -77.036275]], [38.902508, -77.048660], 'start'],
        ['17TH ST NW', [[38.909500, -77.039449], [38.897197, -77.039449]], [38.906424, -77.039253], 'middle'],
        ['CONNECTICUT AVE NW', [[38.909600, -77.043399], [38.902400, -77.039449], [38.900068, -77.036934]], [38.907531, -77.041967], 'middle'],
        ['PENNSYLVANIA AVE NW', [[38.902098, -77.048924], [38.898925, -77.039449], [38.898925, -77.036275]], [38.900785, -77.045893], 'middle'],
    ];

    public readonly DistrictMap $map;

    /** Only the Golden Triangle has street lines and labels. */
    public readonly bool $drawsStreets;

    /** @var list<array{name: string, lines: list<string>, x: float, y: float, side: string, local: bool, href: ?string}> */
    public readonly array $points;

    /**
     * @param  list<array{name: string, lat: float, lng: float, lines?: list<string>, side?: string, href?: string}>  $stops
     *                                                                                                                        href: an optional #fragment that makes the stop a link (the wallet's merchant list)
     *                                                                                                                        side: right, left, above, below, below-left or below-right (where the label goes)
     */
    public function __construct(public array $stops, public string $local, public string $title, public ?District $district = null)
    {
        // Another district (the sandbox's second demo district, ADR 0047 step 4) is drawn from its
        // stored boundary, without the Golden Triangle's four streets.
        $this->drawsStreets = $district === null || $district->slug === config('districts.default_slug');
        $this->map = new DistrictMap($this->drawsStreets
            ? BidBoundary::fromFile(config('districts.golden_triangle.boundary_path'))->outerRings()
            : $district->outerRings());
        $shown = array_values(array_filter($stops, fn (array $stop) => $this->map->shows($stop['lat'], $stop['lng'])));
        $projected = array_map(function (array $stop) {
            [$x, $y] = $this->map->project($stop['lat'], $stop['lng']);

            return ['name' => $stop['name'], 'lines' => $stop['lines'] ?? [$stop['name']], 'x' => $x, 'y' => $y,
                'side' => $stop['side'] ?? null, 'local' => $this->local !== '' && $stop['name'] === $this->local,
                'href' => $stop['href'] ?? null];
        }, $shown);
        $this->points = self::loop(self::placeLabels($projected));
    }

    /**
     * Stops without a given side get the first side where their label stays
     * inside the drawing and clear of every stop and of the labels already
     * placed (a rough box from the text length). Stops that name no side and
     * are not linked keep the default, right, as on the landing page.
     *
     * @param  list<array{name: string, lines: list<string>, x: float, y: float, side: ?string, local: bool, href: ?string}>  $points
     * @return list<array{name: string, lines: list<string>, x: float, y: float, side: string, local: bool, href: ?string}>
     */
    public static function placeLabels(array $points): array
    {
        $boxes = [];
        $box = function (array $point, string $side): array {
            $point['side'] = $side;
            [$lx, $ly, $anchor] = self::labelAt($point);
            $width = 14 * max(array_map('mb_strlen', $point['lines']));
            $left = match ($anchor) {
                'end' => $lx - $width,
                'middle' => $lx - $width / 2,
                default => $lx,
            };

            return [$left, $ly - 22, $left + $width, $ly + 6 + 26 * (count($point['lines']) - 1)];
        };
        $hits = fn (array $a, array $b) => $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
        $circles = array_map(fn (array $p) => [$p['x'] - 22, $p['y'] - 22, $p['x'] + 22, $p['y'] + 22], $points);

        foreach ($points as $index => $point) {
            if ($point['side'] !== null || $point['href'] === null) {
                $points[$index]['side'] ??= 'right';
                if ($point['href'] === null) {
                    continue;
                }
                $boxes[] = $box($points[$index], $points[$index]['side']);

                continue;
            }
            $chosen = null;
            foreach (['right', 'left', 'above', 'below', 'below-right', 'below-left'] as $side) {
                $candidate = $box($point, $side);
                $inside = $candidate[0] >= -self::BLEED && $candidate[2] <= DistrictMap::WIDTH + self::BLEED;
                $clear = ! array_filter($boxes, fn ($other) => $hits($candidate, $other))
                    && ! array_filter($circles, fn ($c, $i) => $i !== $index && $hits($candidate, $c), ARRAY_FILTER_USE_BOTH);
                if ($inside && $clear) {
                    $chosen = $side;
                    break;
                }
            }
            $points[$index]['side'] = $chosen ?? 'right';
            if ($chosen === null && count($points) > self::CROWDED) {
                $points[$index]['tucked'] = true;

                continue;
            }
            $boxes[] = $box($points[$index], $points[$index]['side']);
        }

        return $points;
    }

    /**
     * The stops in order round the line: by angle about their centre, which
     * makes one closed loop that never crosses itself, starting at the top.
     *
     * @template T of array{x: float, y: float}
     *
     * @param  list<T>  $points
     * @return list<T>
     */
    public static function loop(array $points): array
    {
        if ($points === []) {
            return [];
        }
        $cx = array_sum(array_column($points, 'x')) / count($points);
        $cy = array_sum(array_column($points, 'y')) / count($points);
        $angle = fn (array $p) => fmod(atan2($p['y'] - $cy, $p['x'] - $cx) + 2.5 * M_PI, 2 * M_PI);
        usort($points, fn ($a, $b) => $angle($b) <=> $angle($a));

        return $points;
    }

    /**
     * The line through every point and back to the first, in the transit
     * map's own angles: from each stop a 45° run, then a straight one.
     *
     * @param  list<array{x: float, y: float}>  $points
     */
    public static function route(array $points): string
    {
        if ($points === []) {
            return '';
        }
        $d = 'M'.$points[0]['x'].' '.$points[0]['y'];
        foreach ([...array_slice($points, 1), $points[0]] as $i => $to) {
            $from = $points[$i];
            $dx = $to['x'] - $from['x'];
            $dy = $to['y'] - $from['y'];
            $run = min(abs($dx), abs($dy));
            $d .= ' L'.round($from['x'] + $run * ($dx <=> 0), 1).' '.round($from['y'] + $run * ($dy <=> 0), 1)
                .' L'.$to['x'].' '.$to['y'];
        }

        return $d;
    }

    public function crowded(): bool
    {
        return $this->linked() && count($this->points) > self::CROWDED;
    }

    /** @return list<string> one path per street */
    public function streets(): array
    {
        return array_map(fn (array $street) => 'M'.implode(' L', array_map(
            fn (array $point) => implode(' ', $this->map->project(...$point)), $street[1])), $this->drawsStreets ? self::STREETS : []);
    }

    /** @return list<array{text: string, x: float, y: float, angle: float, anchor: string}> */
    public function streetLabels(): array
    {
        return array_map(function (array $street) {
            [[$x1, $y1], [$x2, $y2]] = array_map(fn (array $p) => $this->map->project(...$p), array_slice($street[1], 0, 2));
            [$x, $y] = $this->map->project(...$street[2]);

            return ['text' => $street[0], 'x' => $x, 'y' => $y, 'angle' => round(rad2deg(atan2($y2 - $y1, $x2 - $x1)), 2), 'anchor' => $street[3]];
        }, $this->drawsStreets ? self::STREETS : []);
    }

    /** Where a stop's label starts: x, y, text-anchor. */
    public static function labelAt(array $point): array
    {
        [$x, $y, $r] = [$point['x'], $point['y'], $point['local'] ? 22 : 15];
        $lines = count($point['lines']);

        return match ($point['side']) {
            'left' => [$x - $r - 11, $y + 8, 'end'],
            'above' => [$x, $y - $r - 25 - 26 * ($lines - 1), 'middle'],
            'below' => [$x, $y + $r + 36, 'middle'],
            'below-left' => [$x - $r - 11, $y + $r + 27, 'end'],
            'below-right' => [$x + $r + 9, $y + $r + 29, 'start'],
            default => [$x + $r + 11, $y + 8, 'start'],
        };
    }

    /** Does any stop link somewhere? Then the drawing is a group of links, not one image. */
    public function linked(): bool
    {
        return collect($this->points)->contains(fn (array $point) => $point['href'] !== null);
    }

    public function viewBox(): string
    {
        return -self::BLEED.' 0 '.(DistrictMap::WIDTH + 4 * self::BLEED).' '.$this->map->height;
    }

    public function render(): View
    {
        return view('components.district-diagram');
    }
}
