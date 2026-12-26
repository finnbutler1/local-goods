<?php

namespace Tests\Concerns;

/**
 * A page without its random codes, for a test that looks for a short name
 * anywhere in it: a three-letter name can turn up by chance inside a script
 * nonce or a form's one-time key. Only the codes themselves go, and only
 * where they look like one, so a name anywhere else is still found.
 */
trait IgnoresRandomCodes
{
    protected function withoutRandomCodes(string $html): string
    {
        $codes = [
            '~\bnonce="[A-Za-z0-9+/=_-]{32,}"~' => 'nonce=""',
            '~(\bname="_token" value=)"[A-Za-z0-9]{40}"~' => '$1""',
            '~\bdata-csrf="[A-Za-z0-9]{40}"~' => 'data-csrf=""',
            // App\Services\Forms\FormKey: a uuid, the time, and a signature.
            '~(\bname="request_key" value=)"[0-9a-f-]{36}\.\d+\.[A-Za-z0-9+/=_-]{32,}"~' => '$1""',
        ];

        return preg_replace(array_keys($codes), array_values($codes), $html);
    }
}
