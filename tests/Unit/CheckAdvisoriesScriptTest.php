<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * scripts/check-advisories.sh, with a fake composer and npm (the real ones need
 * the internet), and the CI job that runs it before the tests. The script also
 * runs that job's quick checks, so they can be caught before a push.
 */
class CheckAdvisoriesScriptTest extends TestCase
{
    /** The Composer job's quick checks, as composer is asked. */
    private const QUICK = ['composer validate --strict', 'composer why-not --locked php', 'composer check-platform-reqs --lock'];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/check-advisories-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /** @return array{0: int, 1: string} */
    private function check(string $composer, string $npm, string $script = __DIR__.'/../../scripts/check-advisories.sh'): array
    {
        foreach (['composer' => $composer, 'npm' => $npm] as $name => $body) {
            file_put_contents($this->dir.'/'.$name, "#!/bin/sh\necho \"$name \$*\"\n$body\n");
            chmod($this->dir.'/'.$name, 0755);
        }

        exec('PATH='.escapeshellarg($this->dir).':"$PATH" NPM_AUDIT_SECONDS=1 GITHUB_ACTIONS=true bash '
            .escapeshellarg($script).' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    public function test_it_passes_only_when_everything_passes_and_always_runs_everything(): void
    {
        foreach ([['exit 0', 'exit 0', 0], ['exit 1', 'exit 0', 1], ['exit 0', 'exit 1', 1], ['exit 1', 'exit 1', 1]] as [$composer, $npm, $expected]) {
            [$code, $out] = $this->check($composer, $npm);

            $this->assertSame($expected, $code, $out);
            foreach (self::QUICK as $command) {
                $this->assertStringContainsString($command, $out);
            }
            $this->assertStringContainsString('composer audit --locked', $out);
            $this->assertStringContainsString('npm audit --package-lock-only --omit=dev --audit-level=high', $out);
            $this->assertSame($expected === 0, str_contains($out, 'All checks passed.'), $out);
        }
    }

    public function test_each_quick_check_alone_fails_it(): void
    {
        foreach (['validate', 'why-not', 'check-platform-reqs', 'audit'] as $command) {
            [$code, $out] = $this->check("[ \"\$1\" != {$command} ]", 'exit 0');
            $this->assertSame(1, $code, $command);
            $this->assertStringNotContainsString('All checks passed', $out);
        }
    }

    public function test_a_php_minimum_that_disagrees_fails_it(): void
    {
        mkdir($this->dir.'/scripts');
        copy(__DIR__.'/../../scripts/check-advisories.sh', $script = $this->dir.'/scripts/check-advisories.sh');
        foreach (['^8.4.1' => 0, '^8.3' => 1] as $minimum => $expected) {
            file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['php' => $minimum], 'config' => ['platform' => ['php' => '8.4.1']]]));
            [$code, $out] = $this->check('exit 0', 'exit 0', $script);
            $this->assertSame($expected, $code, $out);
            $this->assertSame($expected === 1, str_contains($out, 'config.platform.php says ^8.4.1'), $out);
        }
    }

    public function test_npm_not_answering_warns_and_never_says_all_passed(): void
    {
        [$code, $out] = $this->check('exit 0', 'exec sleep 20');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('::warning::', $out);
        $this->assertStringContainsString('were NOT checked', $out);
        $this->assertStringNotContainsString('All checks passed', $out);

        // It doesn't hide a PHP advisory.
        $this->assertSame(1, $this->check('exit 1', 'exec sleep 20')[0]);
    }

    public function test_ci_runs_it_in_the_composer_job_and_both_test_jobs_wait_for_it(): void
    {
        $ci = (string) file_get_contents(__DIR__.'/../../.github/workflows/ci.yml');
        $parts = preg_split('/^  ([a-z-]+):$/m', substr($ci, (int) strpos($ci, "\njobs:\n")), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $jobs = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $jobs[$parts[$i]] = $parts[$i + 1];
        }

        $this->assertStringContainsString("        run: scripts/check-advisories.sh\n", $jobs['composer-platform']);
        // The quick checks stay steps of their own in CI, and the script runs the same ones.
        $script = (string) file_get_contents(__DIR__.'/../../scripts/check-advisories.sh');
        foreach ([...self::QUICK, '["config"]["platform"]["php"]'] as $check) {
            $this->assertStringContainsString($check, $jobs['composer-platform']);
            $this->assertStringContainsString($check, $script);
        }
        foreach (['tests-sqlite', 'tests-mysql'] as $job) {
            $this->assertStringContainsString("\n    needs: composer-platform\n", $jobs[$job]);
            // A job-level `if:` (such as always()) would run it although the Composer job failed.
            $this->assertDoesNotMatchRegularExpression('/^    if:/m', $jobs[$job]);
        }
        $this->assertStringNotContainsString('continue-on-error', $ci);
    }
}
