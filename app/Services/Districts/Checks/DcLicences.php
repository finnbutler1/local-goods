<?php

namespace App\Services\Districts\Checks;

use App\Models\MerchantApplication;
use App\Services\Geo\DcMarGeocoder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Looks a license number up in DC's public Basic Business License records
 * (config eligibility.licenses_url; no key) and says whether it is active and
 * fits the application (ADR 0058).
 *
 * Only the number is sent. DC's legal name can be a person's name (a sole
 * trader), so names are compared here, in memory, and never saved, logged,
 * shown or passed on: only result codes leave this class. An error or an odd
 * reply is "DC didn't answer", never a pass and never a fail.
 */
class DcLicences
{
    /** Words that say what kind of company it is, not which one. */
    private const COMPANY_WORDS = ['LLC', 'PLLC', 'INC', 'INCORPORATED', 'CORP', 'CORPORATION', 'CO', 'COMPANY', 'LTD', 'LIMITED', 'LP', 'LLP', 'PC', 'THE', 'AND'];

    /** @return array<string, array{0: string, 1: string}> check => [result, reason] */
    public function check(MerchantApplication $application, ?string $matchedAddress): array
    {
        if ($application->licence_number === null) {
            return self::results([ApplicationChecks::NOT_CHECKED, 'not_given']);
        }
        $rows = $this->rows($application->licence_number);
        if ($rows === null) {
            return self::results([ApplicationChecks::NOT_CHECKED, 'dc_down']);
        }
        if ($rows === []) {
            return self::results([ApplicationChecks::FAILED, 'not_found']);
        }

        // One number can have several records: the active ones count when there are any.
        $active = array_values(array_filter($rows, fn (array $r) => mb_strtoupper(trim((string) ($r['LICENSESTATUS'] ?? ''))) === 'ACTIVE'));
        $compare = $active ?: $rows;

        return self::results(self::status($rows, $active), self::address($compare, $matchedAddress ?? $application->address), self::name($compare, $application));
    }

    /** DC's record for a person to open: without the name fields. */
    public static function recordUrl(string $number): string
    {
        return config('eligibility.licenses_url').'?'.http_build_query(['where' => self::where($number),
            'outFields' => 'CUSTOMERNUMBER,LICENSESTATUS,LICENSEENDDATE,PREMISEADDRESS', 'returnGeometry' => 'false', 'f' => 'html']);
    }

    /** @return list<array<string, mixed>>|null null = DC didn't answer */
    private function rows(string $number): ?array
    {
        try {
            $response = Http::timeout((int) config('districts.mar_timeout_seconds', 5))->withoutRedirecting()->asForm()->post(config('eligibility.licenses_url'), [
                'where' => self::where($number),
                'outFields' => 'CUSTOMERNUMBER,LICENSESTATUS,LICENSEENDDATE,PREMISEADDRESS,ENTITYTRADENAME,ENTITYNAME',
                'returnGeometry' => 'false', 'resultRecordCount' => 50, 'f' => 'json',
            ]);
            $features = $response->successful() && $response->json('error') === null ? $response->json('features') : null;
        } catch (Throwable) {
            return null;
        }
        if (! is_array($features)) {
            return null;
        }
        $rows = array_column($features, 'attributes');

        // A reply that isn't about this number is no answer.
        return count($rows) === count($features) && array_filter($rows, fn ($r) => ! is_array($r) || (string) ($r['CUSTOMERNUMBER'] ?? '') !== $number) === [] ? $rows : null;
    }

    private static function where(string $number): string
    {
        return "CUSTOMERNUMBER='".str_replace("'", "''", $number)."'";
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $active
     * @return array{0: string, 1: string}
     */
    private static function status(array $rows, array $active): array
    {
        if ($active === []) {
            $unknown = array_filter($rows, fn (array $r) => trim((string) ($r['LICENSESTATUS'] ?? '')) === '') !== [];

            return $unknown ? [ApplicationChecks::NOT_CHECKED, 'no_status'] : [ApplicationChecks::FAILED, 'not_active'];
        }
        $ends = array_map(fn (array $r) => is_numeric($r['LICENSEENDDATE'] ?? null) ? (int) $r['LICENSEENDDATE'] : null, $active);
        $zone = config('fraud.timezone');
        // The last day counts: DC writes its midnight.
        $valid = fn (?int $ms) => $ms !== null && Carbon::createFromTimestampMs($ms, $zone)->endOfDay()->isFuture();

        return match (true) {
            array_filter($ends, $valid) !== [] => [ApplicationChecks::PASSED, 'active'],
            in_array(null, $ends, true) => [ApplicationChecks::NOT_CHECKED, 'no_end_date'],
            default => [ApplicationChecks::FAILED, 'ended'],
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: string, 1: string}
     */
    private static function address(array $rows, string $address): array
    {
        $ours = DcMarGeocoder::parse($address);
        $theirs = array_filter(array_map(fn (array $r) => DcMarGeocoder::parse((string) ($r['PREMISEADDRESS'] ?? '')), $rows), is_array(...));
        if (! is_array($ours) || $theirs === []) {
            return [ApplicationChecks::NOT_CHECKED, 'no_address'];
        }

        return in_array($ours, $theirs, true) ? [ApplicationChecks::PASSED, 'matches'] : [ApplicationChecks::FAILED, 'different'];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: string, 1: string}
     */
    private static function name(array $rows, MerchantApplication $application): array
    {
        $theirs = [];
        foreach ($rows as $row) {
            array_push($theirs, self::words((string) ($row['ENTITYTRADENAME'] ?? '')), self::words((string) ($row['ENTITYNAME'] ?? '')));
        }
        if (($theirs = array_filter($theirs)) === []) {
            return [ApplicationChecks::NOT_CHECKED, 'no_name'];
        }
        // A sole trader's license is in the owner's own name.
        $ours = array_filter(array_map(self::words(...), [$application->business_name, (string) $application->legal_name,
            $application->applicant_role === 'owner' ? (string) $application->applicant_name : '']));
        foreach ($ours as $mine) {
            foreach ($theirs as $dc) {
                if (self::same($mine, $dc)) {
                    return [ApplicationChecks::PASSED, 'matches'];
                }
            }
        }

        return [ApplicationChecks::FAILED, 'different'];
    }

    /** "The Kettle & Crumb, L.L.C." => [CRUMB, KETTLE]. @return list<string> */
    public static function words(string $name): array
    {
        $plain = str_replace(['.', "'"], '', mb_strtoupper(Str::ascii($name)));
        $words = preg_split('/[^A-Z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY);
        // A name made only of such words ("The Company") keeps them.
        $words = array_diff($words, self::COMPANY_WORDS) ?: $words;
        sort($words);

        return array_values(array_unique($words));
    }

    /**
     * The same words, or one name inside the other when the shorter has at least two.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function same(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return $short === $long || (count($short) >= 2 && array_diff($short, $long) === []);
    }

    /**
     * With no record of the license, its address and name can't be compared: the license line says why.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function results(array $licence, ?array $address = null, ?array $name = null): array
    {
        $nothing = [ApplicationChecks::NOT_CHECKED, ApplicationChecks::SEE_LICENCE];

        return ['licence' => $licence, 'licence_address' => $address ?? $nothing, 'licence_name' => $name ?? $nothing];
    }
}
