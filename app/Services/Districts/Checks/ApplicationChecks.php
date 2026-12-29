<?php

namespace App\Services\Districts\Checks;

use App\Models\MerchantApplication;
use App\Models\MerchantApplicationCheck as Check;
use App\Services\Sandbox\Sandbox;
use App\Support\EmailDelivery;
use Illuminate\Support\Facades\DB;

/**
 * The automatic checks of a merchant application (ADR 0058), the only writer
 * of merchant_application_checks. They never decide: a person reads them, and
 * a failed or open line needs that person's written explanation to approve.
 * Nothing here is ever sent to the AI.
 */
class ApplicationChecks
{
    public const PASSED = 'passed';

    public const FAILED = 'failed';

    public const NOT_CHECKED = 'not_checked';

    public const RESULTS = [self::PASSED => 'Passed', self::FAILED => 'Failed', self::NOT_CHECKED => 'Not checked'];

    /** The checks, in the order shown. */
    public const LINES = [
        'address' => 'Address', 'licence' => 'License', 'licence_address' => 'License address', 'licence_name' => 'License name',
        'independence' => 'Independence answers', 'duplicates' => 'Duplicates', 'email' => 'Email address',
    ];

    public const SANDBOX = 'sandbox';

    public const SAMPLE = 'sample';

    public const SEE_LICENCE = 'see_licence';

    public const NOTHING_TO_EXPLAIN = [self::SANDBOX, self::SAMPLE, self::SEE_LICENCE];

    /** "It and any sister brands have five or fewer locations." */
    public const MOST_LOCATIONS = 5;

    private const SENTENCES = [
        'address.inside' => 'In DC\'s address records and inside the district.',
        'address.outside' => 'Outside the district.',
        'address.not_found' => 'Not in DC\'s address records.',
        'address.dc_down' => 'DC\'s address service didn\'t answer. Run the checks again in a minute.',
        'licence.active' => 'In DC\'s license records, active, and not past its end date.',
        'licence.not_active' => 'DC has this license, but it is not active.',
        'licence.ended' => 'DC has this license, but its end date has passed.',
        'licence.not_found' => 'DC has no license with this number.',
        'licence.not_given' => 'The shop didn\'t have the number with it. Ask for it, or say below why you approve without it.',
        'licence.dc_down' => 'DC\'s license service didn\'t answer. Run the checks again in a minute.',
        'licence.no_status' => 'DC has this license, but its record doesn\'t say whether it is active.',
        'licence.no_end_date' => 'DC says it is active, but its record has no end date.',
        'licence_address.matches' => 'The license is for this address.',
        'licence_address.different' => 'The license is for another address.',
        'licence_address.no_address' => 'DC\'s record has no address we can compare.',
        'licence_name.matches' => 'The name on the license fits this application.',
        'licence_name.different' => 'The name on the license doesn\'t fit the trading name, the legal name or the owner.',
        'licence_name.no_name' => 'DC\'s record has no name we can compare.',
        'independence.fits' => 'Five or fewer locations, not a franchise, no outside control, based in the DC area. This is what the shop answered, not proof.',
        'independence.locations' => 'The shop says it has more than five locations.',
        'independence.franchise' => 'The shop says it is a franchise.',
        'independence.outside_control' => 'The shop says it is part of a chain or controlled by another company.',
        'independence.not_dc_area' => 'The shop says its owner is not based in the DC area.',
        'independence.not_answered' => 'The shop hasn\'t answered these questions yet.',
        'duplicates.none' => 'No other application or shop has the same license, email, phone, or name and address.',
        'email.confirmed' => 'The shop opened the link we sent and confirmed this address.',
        'email.not_confirmed' => 'We sent a link; it hasn\'t been used yet.',
        'email.email_off' => 'Email is switched off on this site, so no link was sent.',
    ];

    public function __construct(private DcLicences $licences) {}

    public static function sentence(string $line, string $reason): string
    {
        return self::SENTENCES[$line.'.'.$reason] ?? match (true) {
            $reason === self::SANDBOX => 'Not checked in the sandbox: it asks for no real contact details or license.',
            $reason === self::SAMPLE => 'Not checked: this is a fictional sample.',
            $reason === self::SEE_LICENCE => 'There is no license record to compare.',
            $line === 'duplicates' => 'Another application or shop has the same '.collect(explode(',', $reason))->map(fn ($k) => Duplicates::KINDS[$k] ?? $k)->join(', ', ' and ').'.',
            default => 'This check hasn\'t run yet. Run the checks again.',
        };
    }

    /**
     * The part that asks DC. Call it outside any transaction.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function askDc(MerchantApplication $application, ?string $matchedAddress): array
    {
        if (($skip = self::skipped($application)) !== null) {
            return ['licence' => $skip, 'licence_address' => $skip, 'licence_name' => $skip];
        }

        return $this->licences->check($application, $matchedAddress);
    }

    /**
     * Saves a new result for every line, inside the transaction that decides
     * whether these answers are still the ones that were checked.
     *
     * @param  array<string, array{0: string, 1: string}>  $licence  from askDc()
     */
    public function record(MerchantApplication $application, array $licence): void
    {
        $results = [
            'address' => match ($application->inside_district) {
                true => [self::PASSED, 'inside'],
                false => [self::FAILED, 'outside'],
                default => [self::FAILED, 'not_found'],
            },
            ...$licence,
            'independence' => self::independence($application),
            'duplicates' => self::duplicates($application),
            'email' => self::email($application),
        ];
        foreach (self::LINES as $name => $label) {
            $this->save($application, $name, $results[$name]);
        }
    }

    /** The shop confirmed its address after the checks ran: that line passes now. */
    public function emailConfirmed(MerchantApplication $application): void
    {
        DB::transaction(function () use ($application) {
            $fresh = MerchantApplication::whereKey($application->id)->lockForUpdate()->first();
            $line = $fresh === null ? null : (self::newest($fresh)['email'] ?? null);
            if ($fresh?->status === MerchantApplication::ELIGIBILITY_CHECKED && $line !== null && ! $line->passed()) {
                $this->save($fresh, 'email', self::email($fresh));
            }
        });
    }

    /**
     * The newest result of every check, in order. Empty until they have run
     * on these answers: a correction puts the application back to "applied".
     *
     * @return array<string, Check>
     */
    public static function newest(MerchantApplication $application): array
    {
        if ($application->status === MerchantApplication::APPLIED) {
            return [];
        }
        $rows = Check::where('merchant_application_id', $application->id)->orderBy('id')->get()->keyBy('name');   // the last one of each name wins
        $missing = $application->is_sample ? self::SAMPLE : 'not_run';

        return collect(self::LINES)->map(fn ($label, $name) => $rows[$name]
            ?? new Check(['name' => $name, 'result' => self::NOT_CHECKED, 'reason' => $missing]))->all();
    }

    /** @return array{0: string, 1: string}|null */
    private static function skipped(MerchantApplication $application): ?array
    {
        return match (true) {
            $application->is_sample => [self::NOT_CHECKED, self::SAMPLE],
            Sandbox::active() => [self::NOT_CHECKED, self::SANDBOX],
            default => null,
        };
    }

    /** @return array{0: string, 1: string} */
    private static function independence(MerchantApplication $a): array
    {
        return match (true) {
            $a->is_sample => [self::NOT_CHECKED, self::SAMPLE],
            in_array(null, [$a->location_count, $a->is_franchise, $a->outside_control, $a->dc_area_based], true) => [self::NOT_CHECKED, 'not_answered'],
            $a->location_count > self::MOST_LOCATIONS => [self::FAILED, 'locations'],
            $a->is_franchise => [self::FAILED, 'franchise'],
            $a->outside_control => [self::FAILED, 'outside_control'],
            ! $a->dc_area_based => [self::FAILED, 'not_dc_area'],
            default => [self::PASSED, 'fits'],
        };
    }

    /** @return array{0: string, 1: string} */
    public static function duplicates(MerchantApplication $application): array
    {
        $kinds = array_merge(...array_column(Duplicates::of($application), 'kinds'));

        return $kinds === [] ? [self::PASSED, 'none'] : [self::FAILED, implode(',', array_intersect(array_keys(Duplicates::KINDS), $kinds))];
    }

    /** @return array{0: string, 1: string} */
    private static function email(MerchantApplication $application): array
    {
        return self::skipped($application) ?? match (true) {
            $application->email_confirmed_at !== null => [self::PASSED, 'confirmed'],
            ! EmailDelivery::active() => [self::NOT_CHECKED, 'email_off'],
            default => [self::NOT_CHECKED, 'not_confirmed'],
        };
    }

    /** @param  array{0: string, 1: string}  $result */
    private function save(MerchantApplication $application, string $name, array $result): void
    {
        Check::create(['merchant_application_id' => $application->id, 'name' => $name, 'result' => $result[0], 'reason' => $result[1], 'checked_at' => now()]);
    }
}
