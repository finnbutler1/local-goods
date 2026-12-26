<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The deploy gate: scripts/build-deploy-zip.sh builds only a pushed, clean,
 * CI-green commit, and the zip is that commit. Each test runs the real scripts
 * in a throwaway repository with a local "origin", a fake gh and a fake npm.
 * PATH holds only the tools listed here, so the real gh can't be reached.
 */
class DeployGateScriptTest extends TestCase
{
    private const CHECKS = [
        'Composer (declared PHP minimum)',
        'Cached boot smoke (general protection)',
        'Tests (SQLite)',
        'Tests (MySQL)',
    ];

    private string $dir;

    private string $repo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/deploy-gate-'.bin2hex(random_bytes(4));
        $this->repo = $this->dir.'/repo';
        mkdir($this->dir.'/bin', 0777, true);
        mkdir($this->repo.'/scripts', 0777, true);

        foreach (['bash', 'git', 'zip', 'unzip', 'awk', 'sed', 'grep', 'sort', 'diff', 'cat', 'tar', 'gzip', 'mktemp', 'rm', 'mv', 'cp', 'ln', 'mkdir', 'date', 'du', 'cut', 'tr', 'tail', 'dirname', 'env'] as $tool) {
            $path = trim((string) shell_exec('command -v '.$tool));
            $this->assertNotSame('', $path, "$tool is needed for this test.");
            symlink($path, $this->dir.'/bin/'.$tool);
        }
        symlink(PHP_BINARY, $this->dir.'/bin/php');

        // gh: signed in unless a test says otherwise; answers from a file.
        $this->fake('gh', <<<'SH'
            if [ "$1" = auth ]; then [ ! -e "$FAKE/signed-out" ]; exit; fi
            cat "$FAKE/check-runs"
            SH);
        // npm run build: the "front end" is made from resources/front.txt.
        $this->fake('npm', <<<'SH'
            mkdir -p public/build/assets
            cp resources/front.txt public/build/assets/app.css
            for f in app.js public-sans-latin-wght-normal-x.woff2 overpass-mono-latin-wght-normal-x.woff2; do echo x > "public/build/assets/$f"; done
            echo '{"resources/css/app.css":{"file":"assets/app.css"},"resources/js/app.js":{"file":"assets/app.js","assets":["assets/public-sans-latin-wght-normal-x.woff2","assets/overpass-mono-latin-wght-normal-x.woff2"]}}' > public/build/manifest.json
            SH);

        foreach (['build-deploy-zip.sh', 'mark-deployed.sh', 'deploy-migrations.sh'] as $script) {
            copy(__DIR__.'/../../scripts/'.$script, $this->repo.'/scripts/'.$script);
            chmod($this->repo.'/scripts/'.$script, 0755);
        }
        $this->write('.gitignore', (string) file_get_contents(__DIR__.'/../../.gitignore')."/bootstrap/cache/*.php\n");
        $this->write('.gitattributes', (string) file_get_contents(__DIR__.'/../../.gitattributes'));
        $this->write('.github/workflows/ci.yml', 'name: CI');
        $this->write('CHANGELOG.md', 'log');
        $this->write('.env.example', '# settings');
        $this->write('.platform/hooks/predeploy/01.sh', '#!/bin/sh');
        chmod($this->repo.'/.platform/hooks/predeploy/01.sh', 0755);
        $this->write('app/Thing.php', '<?php // committed');
        $this->write('tests/ThingTest.php', '<?php');
        $this->write('resources/front.txt', 'body{}');
        $this->write('package-lock.json', '{"packages":{"":{},"node_modules/vite":{"version":"1.0.0"}}}');
        $this->write('node_modules/.package-lock.json', '{"packages":{"node_modules/vite":{"version":"1.0.0"}}}');
        $this->write('vendor/autoload.php', '<?php');
        $this->sh('npm run build');

        $this->git('init -q -b main');
        $this->write('.last-deploy-commit', $this->commit('first')."\n"); // ignored by git; live runs the first commit
        $this->git('init -q --bare '.escapeshellarg($this->dir.'/origin.git'));
        $this->git('remote add origin '.escapeshellarg($this->dir.'/origin.git'));
        $this->push();
        $this->ci();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function fake(string $name, string $body): void
    {
        file_put_contents($this->dir.'/bin/'.$name, "#!/usr/bin/env bash\n".$body."\n");
        chmod($this->dir.'/bin/'.$name, 0755);
    }

    /** @return array{0: int, 1: string} */
    private function sh(string $command): array
    {
        $env = 'env -i PATH='.escapeshellarg($this->dir.'/bin').' FAKE='.escapeshellarg($this->dir).' HOME='.escapeshellarg($this->dir).' TMPDIR='.escapeshellarg($this->dir);
        exec('cd '.escapeshellarg($this->repo).' && '.$env.' bash -c '.escapeshellarg($command).' 2>&1 < /dev/null', $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function git(string $args): string
    {
        [$code, $out] = $this->sh('git -c user.email=t@example.test -c user.name=Test '.$args);
        $this->assertSame(0, $code, $out);

        return trim($out);
    }

    private function write(string $path, string $body): void
    {
        $full = $this->repo.'/'.$path;
        is_dir(dirname($full)) || mkdir(dirname($full), 0777, true);
        file_put_contents($full, $body);
    }

    private function commit(string $message): string
    {
        $this->git('add -A');
        $this->git('commit -q -m '.escapeshellarg($message));

        return $this->git('rev-parse HEAD');
    }

    private function push(): void
    {
        $this->git('push -q origin HEAD:main');
    }

    /** @param array<string, array{0: string, 1: string}|null> $changes null = no run */
    private function ci(array $changes = []): void
    {
        $lines = '';
        foreach (self::CHECKS as $name) {
            $run = array_key_exists($name, $changes) ? $changes[$name] : ['completed', 'success'];
            $lines .= $run === null ? '' : "$name\t{$run[0]}\t{$run[1]}\tgithub-actions\n";
        }
        file_put_contents($this->dir.'/check-runs', $lines);
    }

    /** @return array{0: int, 1: string} */
    private function build(string $args = ''): array
    {
        return $this->sh('scripts/build-deploy-zip.sh '.$args);
    }

    private function assertRefused(string $expected, string $args = ''): void
    {
        // An older zip must not survive a refusal.
        file_put_contents($this->repo.'/deploy.zip', 'old');

        [$code, $out] = $this->build($args);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString($expected, $out);
        $this->assertFileDoesNotExist($this->repo.'/deploy.zip');
    }

    /** @return array<string, string> file name => contents, directories left out */
    private function zipped(): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->repo.'/deploy.zip'));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! str_ends_with($name, '/')) {
                $files[$name] = $zip->getFromIndex($i);
            }
        }
        $zip->close();
        ksort($files);

        return $files;
    }

    public function test_the_required_checks_are_the_ci_job_names(): void
    {
        preg_match_all('/^    name: (.+)$/m', (string) file_get_contents(__DIR__.'/../../.github/workflows/ci.yml'), $jobs);
        $script = (string) file_get_contents(__DIR__.'/../../scripts/build-deploy-zip.sh');

        $this->assertSame(self::CHECKS, $jobs[1]);
        foreach (self::CHECKS as $name) {
            $this->assertStringContainsString("    \"$name\"\n", $script);
        }
    }

    public function test_clean_and_green_builds_a_zip_that_equals_head(): void
    {
        $head = $this->git('rev-parse HEAD');
        // Ignored files in the working folder must not get in.
        $this->write('.env', 'APP_KEY=not-a-real-key');
        $this->write('public/hot', 'http://127.0.0.1:5173');
        $this->write('bootstrap/cache/packages.php', '<?php');

        [$code, $out] = $this->build();

        $this->assertSame(0, $code, $out);
        $files = $this->zipped();
        $expected = [];
        foreach (explode("\n", $this->git('ls-tree -r --name-only HEAD')) as $path) {
            if (! str_starts_with($path, 'tests/')) {
                $expected[$path] = (string) file_get_contents($this->repo.'/'.$path);
            }
        }
        $expected['.deploy-zip-commit'] = $head."\n";
        $expected['.deploy-zip-time'] = $files['.deploy-zip-time'] ?? 'missing';
        ksort($expected);
        $this->assertSame($expected, $files);
        $this->assertArrayHasKey('.github/workflows/ci.yml', $files);
        $this->assertArrayHasKey('CHANGELOG.md', $files);

        exec('unzip -Z '.escapeshellarg($this->repo.'/deploy.zip').' .platform/hooks/predeploy/01.sh', $mode);
        $this->assertStringStartsWith('-rwx', implode('', $mode), 'Beanstalk hooks must stay executable.');
        $this->assertFileDoesNotExist($this->repo.'/.deploy-log');
    }

    public function test_a_changed_or_untracked_file_refuses(): void
    {
        $this->write('app/Thing.php', '<?php // edited, not committed');
        $this->assertRefused('The working tree is not clean');
        $this->assertRefused('The working tree is not clean', '--skip-ci-check "urgent"');

        $this->git('checkout -q app/Thing.php');
        $this->write('app/New.php', '<?php');
        $this->assertRefused('app/New.php');
    }

    public function test_an_unpushed_commit_refuses_and_an_older_pushed_one_builds(): void
    {
        $first = $this->git('rev-parse HEAD');
        $this->write('app/Thing.php', '<?php // two');
        $this->commit('second');
        $this->assertRefused('is not pushed to origin/main');
        $this->assertRefused('is not pushed to origin/main', '--skip-ci-check "urgent"');

        $this->push();
        $this->git('checkout -q '.$first);
        [$code, $out] = $this->build();
        $this->assertSame(0, $code, $out);
        $this->assertSame($first."\n", $this->zipped()['.deploy-zip-commit']);
    }

    public function test_pending_failed_skipped_and_missing_checks_refuse_by_name(): void
    {
        $this->ci(['Tests (MySQL)' => ['in_progress', '']]);
        $this->assertRefused('CI still running');

        $this->ci(['Tests (SQLite)' => ['completed', 'failure'], 'Tests (MySQL)' => ['queued', '']]);
        $this->assertRefused('Tests (SQLite) (failure)');

        $this->ci(['Tests (MySQL)' => ['completed', 'skipped']]);
        $this->assertRefused('Tests (MySQL) (skipped)');

        $this->ci(['Composer (declared PHP minimum)' => null]);
        $this->assertRefused('CI has no result');
    }

    public function test_test_jobs_skipped_because_the_composer_job_failed_refuse(): void
    {
        $skipped = ['Tests (SQLite)' => ['completed', 'skipped'], 'Tests (MySQL)' => ['completed', 'skipped']];

        $this->ci(['Composer (declared PHP minimum)' => ['completed', 'failure']] + $skipped);
        $this->assertRefused('Composer (declared PHP minimum) (failure)');

        // Even if every other job is green, a skipped one is not.
        $this->ci($skipped);
        $this->assertRefused('Tests (SQLite) (skipped)');
        $this->assertRefused('Tests (MySQL) (skipped)');
    }

    public function test_gh_signed_out_or_missing_refuses_with_instructions(): void
    {
        touch($this->dir.'/signed-out');
        $this->assertRefused('gh auth login');

        unlink($this->dir.'/bin/gh');
        $this->assertRefused('brew install gh');
    }

    public function test_an_out_of_date_build_or_wrong_node_modules_refuses(): void
    {
        $this->write('resources/front.txt', 'body{color:red}');
        $this->commit('source changed, public/build not rebuilt');
        $this->push();
        $this->assertRefused('public/build is out of date');
        $this->assertRefused('public/build is out of date', '--skip-ci-check "urgent"');
        $this->assertSame('', $this->git('status --porcelain'), 'The working folder is never rebuilt.');

        $this->write('node_modules/.package-lock.json', '{"packages":{"node_modules/vite":{"version":"0.9.0"}}}');
        $this->assertRefused('Run: npm ci');
    }

    public function test_the_override_needs_a_reason_and_is_logged(): void
    {
        unlink($this->dir.'/bin/gh');
        $this->assertRefused('needs one reason', '--skip-ci-check');
        $this->assertRefused('needs one reason', '--skip-ci-check "  "');
        $this->assertRefused('Unknown option', '--force');

        [$code, $out] = $this->build('--skip-ci-check "GitHub is down"');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('CI WAS NOT CHECKED', $out);
        $head = $this->git('rev-parse HEAD');
        $this->assertStringContainsString("\tskip-ci\t$head\tGitHub is down\n", (string) file_get_contents($this->repo.'/.deploy-log'));
        $this->assertSame('', $this->git('status --porcelain'), 'The log is ignored by git.');
    }

    /** A pushed commit with these migrations, so the next build needs a snapshot. */
    private function migration(string ...$files): string
    {
        foreach ($files as $file) {
            $this->write('database/migrations/'.$file, '<?php');
        }
        $commit = $this->commit('migrations');
        $this->push();

        return $commit;
    }

    public function test_a_migration_stops_the_build_until_its_snapshot_is_named(): void
    {
        $commit = $this->migration('2026_12_26_000001_add_payment_limits.php', '2026_12_20_000001_older_one.php');
        $name = 'before-add-payment-limits-'.substr($commit, 0, 7);

        foreach (['', '--skip-ci-check "GitHub is down"'] as $args) {
            $this->assertRefused('Name it exactly:  '.$name, $args);
            $this->assertRefused('scripts/build-deploy-zip.sh --snapshot-available '.$name, $args);
            $this->assertRefused('database/migrations/2026_12_20_000001_older_one.php', $args);
        }
        foreach (['yes', 'before-add-payment-limits', strtoupper($name), $name.'x'] as $wrong) {
            $this->assertRefused('The name must be exactly: '.$name, '--snapshot-available '.$wrong);
        }
        $this->assertRefused('needs the snapshot\'s name', '--snapshot-available');
        $this->assertFileDoesNotExist($this->repo.'/.deploy-log', 'Nothing is recorded for a build that stopped.');

        [$code, $out] = $this->build('--snapshot-available '.$name);

        $this->assertSame(0, $code, $out);
        $this->assertArrayHasKey('database/migrations/2026_12_26_000001_add_payment_limits.php', $this->zipped());
        $this->assertStringContainsString("\tsnapshot\t$commit\t$name\n", (string) file_get_contents($this->repo.'/.deploy-log'));

        // Once deployed, the next build needs none; an old confirmation isn't accepted for it either.
        $this->assertSame(0, $this->sh('scripts/mark-deployed.sh')[0]);
        [$code, $out] = $this->build();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('No migrations in this deploy.', $out);
        $this->assertRefused('needs no snapshot', '--snapshot-available '.$name);
    }

    public function test_both_options_together_work_in_either_order_and_both_are_logged(): void
    {
        $name = 'before-one-'.substr($this->migration('2026_12_26_000001_one.php'), 0, 7);

        foreach (['--skip-ci-check "GitHub is down" --snapshot-available '.$name, '--snapshot-available '.$name.' --skip-ci-check "GitHub is down"'] as $args) {
            [$code, $out] = $this->build($args);
            $this->assertSame(0, $code, $out);
        }
        $log = (string) file_get_contents($this->repo.'/.deploy-log');
        $this->assertSame([2, 2], [substr_count($log, "\tsnapshot\t"), substr_count($log, "\tskip-ci\t")]);
        // Never swallows the other option as its reason.
        $this->assertRefused('needs one reason', '--skip-ci-check --snapshot-available '.$name);
    }

    public function test_when_it_cannot_tell_it_asks_for_a_snapshot_too(): void
    {
        $name = 'before-deploy-'.substr($this->git('rev-parse HEAD'), 0, 7);

        foreach (['', str_repeat('a', 40), 'not a commit'] as $record) {
            $this->write('.last-deploy-commit', $record);
            $this->assertRefused("can't tell whether the deploy has new database migrations");
        }
        unlink($this->repo.'/.last-deploy-commit');
        $this->assertRefused('Name it exactly:  '.$name);
        $this->assertSame(0, $this->build('--snapshot-available '.$name)[0]);
    }

    public function test_at_the_keyboard_only_the_exact_name_continues(): void
    {
        $name = 'before-one-'.substr($this->migration('2026_12_26_000001_one.php'), 0, 7);

        foreach (['y' => 1, '' => 1, $name => 0] as $typed => $expected) {
            file_put_contents($this->repo.'/deploy.zip', 'old');
            $build = @proc_open(['env', '-i', 'PATH='.$this->dir.'/bin', 'FAKE='.$this->dir, 'HOME='.$this->dir, 'TMPDIR='.$this->dir, 'bash', 'scripts/build-deploy-zip.sh'],
                [['pty'], ['file', $this->dir.'/out', 'w'], ['file', $this->dir.'/out', 'a']], $pipes, $this->repo);
            if (! is_resource($build)) {
                $this->markTestSkipped('This PHP has no terminal support (pty).');
            }
            fwrite($pipes[0], $typed."\n");
            $code = proc_close($build);

            $this->assertSame($expected, $code, (string) file_get_contents($this->dir.'/out'));
            $this->assertStringContainsString('type its name to continue', (string) file_get_contents($this->dir.'/out'));
            $this->assertSame($expected === 0, file_exists($this->repo.'/deploy.zip'));
        }
    }

    public function test_mark_deployed_records_only_the_commit_in_the_zip(): void
    {
        $live = $this->git('rev-parse HEAD');
        $this->write('app/Thing.php', '<?php // two');
        $head = $this->commit('second');
        $this->push();
        $this->assertSame(1, $this->sh('scripts/mark-deployed.sh')[0], 'No zip yet.');
        $this->assertSame(0, $this->build()[0]);

        $this->write('app/Thing.php', '<?php // later');
        $later = $this->commit('after the build');
        [$code, $out] = $this->sh('scripts/mark-deployed.sh '.$later);
        $this->assertSame(1, $code, $out);

        $this->write('.deploy-zip-commit', $later."\n");
        $this->assertSame(1, $this->sh('scripts/mark-deployed.sh')[0], 'Marker and zip disagree.');
        $this->assertSame($live."\n", file_get_contents($this->repo.'/.last-deploy-commit'));

        $this->write('.deploy-zip-commit', $head."\n");
        [$code, $out] = $this->sh('scripts/mark-deployed.sh');
        $this->assertSame(0, $code, $out);
        $this->assertSame($head."\n", file_get_contents($this->repo.'/.last-deploy-commit'));
    }

    public function test_rollback_accepts_only_a_commit_recorded_as_deployed(): void
    {
        $first = $this->git('rev-parse HEAD');
        $this->write('.last-deploy-commit', $first."\n"); // recorded before the log existed
        $this->write('app/Thing.php', '<?php // two');
        $second = $this->commit('second');
        $this->push();
        $this->assertSame(0, $this->build()[0]);
        $this->assertSame(0, $this->sh('scripts/mark-deployed.sh')[0]);
        $this->write('app/Thing.php', '<?php // three');
        $never = $this->commit('never deployed');

        foreach ([$never, str_repeat('a', 40)] as $refused) {
            $this->assertSame(1, $this->sh("scripts/mark-deployed.sh --rollback $refused \"bad\"")[0]);
        }
        $this->assertSame(1, $this->sh("scripts/mark-deployed.sh --rollback $first")[0], 'A reason is required.');
        $this->assertSame($second."\n", file_get_contents($this->repo.'/.last-deploy-commit'));

        [$code, $out] = $this->sh("scripts/mark-deployed.sh --rollback $first \"checkout broke\"");

        $this->assertSame(0, $code, $out);
        $this->assertSame($first."\n", file_get_contents($this->repo.'/.last-deploy-commit'));
        $this->assertStringContainsString("\trollback\t$first\tcheckout broke\n", (string) file_get_contents($this->repo.'/.deploy-log'));
        // And forward again: the second one was recorded as deployed.
        $this->assertSame(0, $this->sh("scripts/mark-deployed.sh --rollback $second \"fixed\"")[0]);
    }
}
