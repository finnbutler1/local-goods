<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * An employee's or resident's own pages (ADR 0066). Which shop someone looks
 * at and what they search for is never recorded: not in the server's log
 * (.platform/nginx), the session's "previous page" (PrivateStartSession), the
 * address the next request sends (SecurityHeaders), the error log (log()) or
 * the Feedback button. A search never leaves the browser at all
 * (resources/js/explore.js). What can't be stopped is on the Privacy page.
 *
 * The same five paths are in .platform/nginx: PrivatePagesTest keeps them alike.
 */
final class PrivatePages
{
    public const PATHS = ['explore', 'shops', 'pay', 'wallet', 'employee'];

    public static function is(Request $request): bool
    {
        return in_array($request->segment(1), self::PATHS, true);
    }

    /** One of our addresses with nothing in it that says which shop or search; any other address as it is. */
    public static function plain(string $url): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        if (! in_array($first = Str::before($path, '/'), self::PATHS, true)) {
            return $url;
        }

        return Str::before(Str::before($url, '?'), '/'.$path).'/'.($first === 'employee' ? 'explore' : $first);
    }

    /**
     * An error on one of these pages: what went wrong and where in our code.
     * Never the address, the message (a database error quotes the shop's
     * number), what was passed to a function, or who was signed in.
     */
    public static function log(Throwable $e): void
    {
        $at = fn (?string $file, ?int $line) => $file === null ? '(PHP)' : Str::after($file, base_path().'/').':'.$line;

        Log::error('An error on an employee\'s or resident\'s page. Its address, message and person are left out on purpose (ADR 0066).', [
            'error' => $e::class,
            'code' => is_scalar($e->getCode()) ? (string) $e->getCode() : '',
            'at' => $at($e->getFile(), $e->getLine()),
            'caused_by' => $e->getPrevious() === null ? null : $e->getPrevious()::class,
            'route' => request()->route()?->getName(),
            'trace' => array_map(fn (array $f) => $at($f['file'] ?? null, $f['line'] ?? null).' '.($f['class'] ?? '').($f['type'] ?? '').$f['function'], array_slice($e->getTrace(), 0, 30)),
        ]);
    }
}
