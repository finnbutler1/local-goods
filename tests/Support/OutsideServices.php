<?php

namespace Tests\Support;

/**
 * No test may contact a real outside service (ADR 0057): DC's address service,
 * Stripe, Anthropic, Amazon or any other.
 *
 * Every library the app uses to reach one honours the usual proxy settings, so
 * tests/bootstrap.php points those at a small local stand-in. It refuses each
 * call at once and writes down the host. The app often handles a service that
 * doesn't answer, so a test would not notice by itself: TestCase::tearDown fails
 * the test when anything was written down, and the end of the run fails if a
 * test outside TestCase did it. Calls to this computer are left alone.
 */
class OutsideServices
{
    private const STAND_IN = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        fwrite(STDOUT, stream_socket_get_name($server, false)."\n");
        while (true) {
            $read = [$server, STDIN];
            $none = null;
            if (stream_select($read, $none, $none, null) === false || in_array(STDIN, $read, true)) {
                exit; // the tests are over
            }
            if (! $call = @stream_socket_accept($server, 1)) {
                continue;
            }
            stream_set_timeout($call, 2);
            $asked = explode(' ', (string) fgets($call))[1] ?? '';
            $host = parse_url(str_contains($asked, '://') ? $asked : 'https://'.$asked, PHP_URL_HOST) ?: 'an unknown host';
            file_put_contents($argv[1], $host."\n", FILE_APPEND);
            fwrite($call, "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            fclose($call);
        }
        PHP;

    private static ?string $file = null;

    /** @var resource */
    private static $process;

    private static array $pipes = [];

    public static function block(): void
    {
        self::$file = tempnam(sys_get_temp_dir(), 'lg-outside-');
        self::$process = proc_open([PHP_BINARY, '-r', self::STAND_IN, '--', self::$file], [['pipe', 'r'], ['pipe', 'w'], STDERR], self::$pipes);
        $address = trim((string) fgets(self::$pipes[1]));
        if ($address === '') {
            throw new \RuntimeException('The stand-in for outside services did not start, so no test may run.');
        }

        foreach (['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'] as $name) {
            $value = $name === 'no_proxy' ? '127.0.0.1,localhost,::1' : 'http://'.$address;
            foreach ([$name, strtoupper($name)] as $setting) {
                putenv($setting.'='.$value);
                $_SERVER[$setting] = $_ENV[$setting] = $value;
            }
        }

        // For tests that don't use Tests\TestCase, and anything after the last one.
        register_shutdown_function(function () {
            $hosts = self::taken();
            fclose(self::$pipes[0]);
            proc_close(self::$process);
            unlink(self::$file);
            if ($hosts !== []) {
                fwrite(STDERR, "\n".self::sentence($hosts)."\n");
                exit(1);
            }
        });
    }

    /** The hosts called since the last look. @return list<string> */
    public static function taken(): array
    {
        clearstatcache(true, (string) self::$file);
        if (self::$file === null || filesize(self::$file) === 0) {
            return [];
        }
        $hosts = array_values(array_unique(file(self::$file, FILE_IGNORE_NEW_LINES)));
        file_put_contents(self::$file, '');

        return $hosts;
    }

    /** @param list<string> $hosts */
    public static function sentence(array $hosts): string
    {
        return 'A test tried to contact a real outside service: '.implode(', ', $hosts).'. Use its fake (FakesDcAddresses, UsesFakeStripe, FakeClaudeClient, a fake mailer).';
    }
}
