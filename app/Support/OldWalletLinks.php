<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Where an old wallet link leads now (ADR 0066). Until Release A everything
 * was on one page, /employee (/wallet for a resident), and its parts were
 * ?merchant=, ?tab=, ?q= and so on. Those links are in emails, bookmarks and
 * people's notes, so they work for good.
 *
 * A search goes in the part after #, which browsers never send to a server.
 */
final class OldWalletLinks
{
    /** The new address for an old link's ?… part, or null when it names nothing in particular. */
    public static function to(Request $request): ?string
    {
        $id = fn (string $key) => ctype_digit($value = (string) $request->string($key)) && strlen($value) < 19 ? (int) $value : null;
        $shop = fn (int $merchant, string $pay) => route('shops.show', ['merchant' => $merchant, 'pay' => $pay]);

        return match (true) {
            $id('pay_code') !== null => route('pay', ['pay_code' => $id('pay_code')]),
            $id('pay_merchant') !== null => $shop($id('pay_merchant'), PayPage::IN_PERSON),
            $id('merchant') !== null => $shop($id('merchant'), PayPage::TO_GO),
            $request->boolean('suspicious') => route('pay', ['suspicious' => 1]),
            in_array($request->query('tab'), PayPage::WAYS, true) => route('pay', ['tab' => $request->query('tab')]),
            $request->boolean('history') => route('wallet', ['history' => 1]).'#history',
            $request->boolean('all_recent') => route('wallet', ['all_recent' => 1]).'#recent-heading',
            ($browse = self::browse($request)) !== '' => route('explore').'#'.$browse,
            default => null,
        };
    }

    /** "search=noodle&group=food", or ''. */
    private static function browse(Request $request): string
    {
        $group = MerchantGroups::known((string) $request->string('group'));
        if ($group === '' && $request->filled('category')) {
            $group = MerchantGroups::groupOf((string) $request->string('category'));
        }

        return http_build_query(array_filter(['search' => mb_substr(trim((string) $request->string('q')), 0, 80), 'group' => $group], fn ($v) => $v !== ''), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Someone who has to sign in first: [the page to open afterwards, kept in
     * the session; the rest, kept after # in their own browser]. So the server
     * never holds which shop or search it was. resources/js/old-links.js carries
     * the # part through the sign-in form, and browsers keep it over redirects.
     *
     * @return array{string, string}
     */
    public static function throughSignIn(Request $request): array
    {
        $to = $request->routeIs('employee.home', 'wallet') ? self::to($request) ?? $request->url() : $request->fullUrl();
        $part = $request->routeIs('explore', 'shops.index') ? self::browse($request) : (string) parse_url($to, PHP_URL_FRAGMENT);
        if (preg_match('~/shops/(\d+)(?:\?(?:.*&)?pay=(to-go|in-person))?~', $to, $m) === 1) {
            return [route('explore'), 'shop='.$m[1].(isset($m[2]) ? '&pay='.$m[2] : '')];
        }
        $clean = strtok($to, '#');

        return [$request->routeIs('explore', 'shops.index') ? strtok($clean, '?') : $clean, str_starts_with($part, 'search=') || str_starts_with($part, 'group=') ? $part : ''];
    }
}
