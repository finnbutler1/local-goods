<?php

namespace Tests\Concerns;

use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Support\Confirmations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/**
 * Sandboxes switched on in a temporary folder, with today's template ready
 * (ADR 0045). The template is built once per test run and copied in, since
 * every test needs the same one. Requests made with sandboxGet/sandboxPost
 * carry the browser's two sandbox cookies, like a real browser would.
 */
trait UsesSandboxes
{
    /** The day the shared template is seeded on; the same as SeedsOnAFixedDate::SEED_DATE. */
    private const FIXED_TEMPLATE_DATE = '2026-10-24 12:00';

    private static ?string $builtTemplate = null;

    protected string $sandboxDir;

    /** @var array<string, string> the browser's sandbox cookies, decrypted */
    protected array $sandboxJar = [];

    protected function setUpSandboxes(bool $withTemplate = true): void
    {
        // "Today" is the day the shared template was seeded on (see template()), as on live,
        // where the template is rebuilt each day. A test that sets its own clock afterwards wins.
        Carbon::setTestNow(Carbon::parse(self::FIXED_TEMPLATE_DATE, 'America/New_York'));
        $this->sandboxDir = sys_get_temp_dir().'/lg-sandboxes-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->sandboxDir);
        config(['sandbox.enabled' => true, 'sandbox.path' => $this->sandboxDir]);
        $this->sandboxJar = [];

        if ($withTemplate) {
            copy(self::template(), app(SandboxFiles::class)->templatePath());
        }

        $this->beforeApplicationDestroyed(function () {
            if (Sandbox::active()) {
                app(Sandbox::class)->deactivate();
            }
            DB::purge(Sandbox::CONNECTION);
            File::deleteDirectory($this->sandboxDir);
        });
    }

    /**
     * Built once per run, in its own folder, never on the test's database.
     * Always seeded on SeedsOnAFixedDate::SEED_DATE: the demo seed is relative
     * to its day, and on about half the days of a month the employer has no
     * spare credits and Jordan has $270 instead of $120, so tests that give
     * or spend would pass or fail with the calendar. The copy still goes to
     * the test's "today" (setUpSandboxes).
     */
    protected static function template(): string
    {
        if (self::$builtTemplate !== null && is_file(self::$builtTemplate)) {
            return self::$builtTemplate;
        }

        $dir = sys_get_temp_dir().'/lg-sandbox-template-'.getmypid().'-'.bin2hex(random_bytes(3));
        File::ensureDirectoryExists($dir);
        $path = config('sandbox.path');
        $clock = Carbon::getTestNow();
        config(['sandbox.path' => $dir]);
        Carbon::setTestNow(Carbon::parse(self::FIXED_TEMPLATE_DATE, 'America/New_York'));
        try {
            $built = app(SandboxTemplateBuilder::class)->build(force: true);
        } finally {
            Carbon::setTestNow($clock);
            config(['sandbox.path' => $path]);
        }

        return self::$builtTemplate = $built['path'];
    }

    protected function startSandbox(): TestResponse
    {
        // Confirmed, so the same helper also starts over (the first start isn't asked).
        return $this->sandboxPost(route('sandbox.start'), ['confirmed' => Confirmations::START_SANDBOX_OVER])->assertRedirect(route('sandbox.home'));
    }

    protected function sandboxId(): ?string
    {
        $token = $this->sandboxJar[Sandbox::COOKIE] ?? null;

        return $token === null ? null : SandboxFiles::idFor($token);
    }

    protected function switchRole(string $role): TestResponse
    {
        return $this->sandboxPost(route('sandbox.role'), ['role' => $role])->assertRedirect();
    }

    protected function sandboxGet(string $uri): TestResponse
    {
        return $this->remember($this->withCookies($this->sandboxJar)->get($uri));
    }

    protected function sandboxPost(string $uri, array $data = []): TestResponse
    {
        return $this->remember($this->withCookies($this->sandboxJar)->post($uri, $data));
    }

    protected function sandboxPostJson(string $uri, array $data = []): TestResponse
    {
        // JSON requests send cookies only withCredentials(), like fetch with credentials: same-origin (checkout.js).
        return $this->remember($this->withCookies($this->sandboxJar)->withCredentials()->postJson($uri, $data));
    }

    /** Runs $callback with the sandbox's own database, as a request inside it would. */
    protected function insideSandbox(callable $callback): mixed
    {
        $sandbox = app(Sandbox::class);
        $sandbox->activate($this->sandboxId());
        try {
            return $callback();
        } finally {
            $sandbox->deactivate();
        }
    }

    private function remember(TestResponse $response): TestResponse
    {
        foreach ([Sandbox::COOKIE, Sandbox::SESSION_COOKIE] as $name) {
            $cookie = $response->getCookie($name, false);
            if ($cookie === null) {
                continue;
            }
            // Expired by the test's clock, not the machine's: Symfony's isCleared() reads time(),
            // so with the clock frozen days back every new sandbox cookie looked expired.
            $expires = $cookie->getExpiresTime();
            if ($cookie->getValue() === null || ($expires !== 0 && $expires < Carbon::now()->getTimestamp())) {
                unset($this->sandboxJar[$name]);
            } else {
                $this->sandboxJar[$name] = $response->getCookie($name)->getValue();
            }
        }
        $this->defaultCookies = [];

        return $response;
    }
}
