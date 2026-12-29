<?php

namespace App\Services\Districts\Checks;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Geo\DcMarGeocoder;
use App\Services\Sandbox\Sandbox;

/**
 * Other applications and shops with the same license, email, phone, or name
 * and address (ADR 0058). An application never matches itself, the declined
 * ones it follows, or its own shop. The fictional samples are left out.
 */
class Duplicates
{
    /** What matched => how the reviewer reads it. */
    public const KINDS = ['licence' => 'license number', 'email' => 'email', 'phone' => 'phone number', 'name_address' => 'name and address'];

    /** @return list<array{kinds: list<string>, application: ?MerchantApplication, merchant: ?Merchant}> neither = a login that isn't a shop's */
    public static function of(MerchantApplication $application): array
    {
        // A sandbox fills in the same made-up contact details every time.
        $contact = ! Sandbox::active() && ! $application->is_sample;
        $found = [];

        $others = MerchantApplication::whereNotIn('id', self::itsOwn($application))->where('is_sample', false)->orderBy('id')->get();
        foreach ($others as $other) {
            $kinds = array_keys(array_filter([
                'licence' => $contact && $application->licence_number !== null && $application->licence_number === $other->licence_number,
                'email' => $contact && $application->contact_email === $other->contact_email,
                'phone' => $contact && $application->phone !== null && $application->phone === $other->phone,
                'name_address' => self::samePlace($application, $other->business_name, $other->matched_address ?? $other->address),
            ]));
            if ($kinds !== []) {
                $found[] = ['kinds' => $kinds, 'application' => $other, 'merchant' => null];
            }
        }

        // Its details may have changed since it applied, so shops are looked at too. One already found is not said twice.
        $listed = array_filter(array_map(fn ($f) => $f['application']->merchant_id, $found));
        foreach (Merchant::whereNotIn('id', [...$listed, (int) $application->merchant_id])->orderBy('id')->get() as $merchant) {
            $kinds = array_keys(array_filter([
                'licence' => $contact && $application->licence_number !== null && $application->licence_number === $merchant->licence_number,
                'name_address' => self::samePlace($application, $merchant->name, (string) $merchant->address),
            ]));
            if ($kinds !== []) {
                $found[] = ['kinds' => $kinds, 'application' => null, 'merchant' => $merchant];
            }
        }

        // A login that already uses the address would stop the shop from signing in after approval.
        if ($contact && $application->user_id === null && ! in_array('email', array_merge(...array_column($found, 'kinds')), true)
            && ($login = User::where('email', $application->contact_email)->first()) !== null) {
            $found[] = ['kinds' => ['email'], 'application' => null, 'merchant' => $login->actingRole() === Role::Merchant ? $login->merchant : null];
        }

        return $found;
    }

    /** @return list<int> this application and the declined ones it follows */
    private static function itsOwn(MerchantApplication $application): array
    {
        $ids = [$application->id];
        for ($next = $application->previous_application_id; $next !== null && ! in_array($next, $ids, true);) {
            $ids[] = $next;
            $next = MerchantApplication::whereKey($next)->value('previous_application_id');
        }

        return $ids;
    }

    private static function samePlace(MerchantApplication $application, string $name, string $address): bool
    {
        $ours = DcMarGeocoder::parse($application->matched_address ?? $application->address);

        return is_array($ours) && $ours === DcMarGeocoder::parse($address) && DcLicences::same(DcLicences::words($application->business_name), DcLicences::words($name));
    }
}
