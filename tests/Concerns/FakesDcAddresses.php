<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fakes DC's Master Address Repository address points layer (ADR 0031):
 * the addresses given are found, anything else isn't, and no other HTTP
 * request may leave the test.
 */
trait FakesDcAddresses
{
    /** MAR-spelled address => [latitude, longitude] */
    protected const DC_ADDRESSES = [
        '1700 K STREET NW' => [38.90217607, -77.0398332],        // inside the Golden Triangle
        '1100 CONNECTICUT AVENUE NW' => [38.904052, -77.040644], // inside
        '50 MASSACHUSETTS AVENUE NE' => [38.89761945, -77.00617579], // Union Station, outside
        '1400 M STREET NW' => [38.9057, -77.0322],                 // inside the sandbox's Larkspur Row, outside the Golden Triangle
    ];

    /** License number => its records, as DC's license layer sends them. Change it in a test. */
    protected array $dcLicences = [
        '400399990001' => [['LICENSESTATUS' => 'Active', 'LICENSEENDDATE' => 4102462800000, 'PREMISEADDRESS' => '1700 K ST NW, 100, WASHINGTON, DC, 20006, USA',
            'ENTITYTRADENAME' => null, 'ENTITYNAME' => 'KETTLE AND CRUMB, L.L.C.']],
    ];

    /** DC's license layer alone doesn't answer. */
    protected bool $dcLicencesDown = false;

    /** Set by fakeDcAddresses(down: true); a later call changes it, since the first fake stays registered. */
    protected bool $dcAddressesDown = false;

    protected bool $dcAddressesFaked = false;

    protected function fakeDcAddresses(bool $down = false): void
    {
        $this->dcAddressesDown = $down;
        if ($this->dcAddressesFaked) {
            return;
        }
        $this->dcAddressesFaked = true;

        Http::preventStrayRequests();
        Http::fake([
            parse_url(config('districts.mar_address_points_url'), PHP_URL_HOST).'/*' => function (Request $request) {
                if ($this->dcAddressesDown) {
                    return Http::response('Service Unavailable', 503);
                }

                if (str_starts_with($request->url(), config('eligibility.licenses_url'))) {
                    return $this->dcLicencesDown ? Http::response('Service Unavailable', 503) : Http::response(['features' => $this->licenceFeatures($request->data())]);
                }

                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $features = [];
                foreach (self::DC_ADDRESSES as $address => [$lat, $lng]) {
                    [$number, $rest] = explode(' ', $address, 2);
                    $street = preg_replace('/ (STREET|AVENUE) (NW|NE|SW|SE)$/', '', $rest);
                    $quadrant = substr($address, -2);
                    if (str_contains($query['where'] ?? '', "ADDRESS='{$address}'")
                        || str_contains($query['where'] ?? '', "ADDRESS_NUMBER={$number} AND STREET_NAME='{$street}' AND QUADRANT='{$quadrant}'")) {
                        $features[] = ['attributes' => ['ADDRESS' => $address, 'MAR_ID' => 240000 + count($features), 'LATITUDE' => $lat, 'LONGITUDE' => $lng]];
                    }
                }

                return Http::response(['features' => $features]);
            },
        ]);
    }

    /**
     * @param  array<string, mixed>  $sent
     * @return list<array{attributes: array<string, mixed>}>
     */
    private function licenceFeatures(array $sent): array
    {
        $number = preg_match("/^CUSTOMERNUMBER='([A-Z0-9-]+)'$/", $sent['where'] ?? '', $m) ? $m[1] : '';

        return array_map(fn (array $row) => ['attributes' => ['CUSTOMERNUMBER' => $number, ...$row]], $this->dcLicences[$number] ?? []);
    }
}
