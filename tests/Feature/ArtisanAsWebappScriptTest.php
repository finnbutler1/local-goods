<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * scripts/artisan-as-webapp.sh runs a few approved commands by hand on the
 * Beanstalk instance, as webapp with the environment properties loaded. It
 * refuses anything else before PHP starts and never prints a property value.
 */
class ArtisanAsWebappScriptTest extends TestCase
{
    private const SCRIPT = 'scripts/artisan-as-webapp.sh';

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/lg-artisan-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp.'/fake');
        File::put($this->tmp.'/get-config', "#!/usr/bin/env bash\necho '{\"DB_PASSWORD\":\"not-a-real-password\"}'\n");
        chmod($this->tmp.'/get-config', 0755);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public static function allowed(): array
    {
        return [['demo:check-mail-guard'], ['demo:update-emails'], ['demo:update-emails --apply'],
            ['employer-terms:notify'], ['employer-terms:notify --apply'],
            ['memberships:audit'],
            ['stripe:check-reversals'],
            ['stripe:check-refunds'],
            ['stripe:check-app-refunds'],
            ['credits:check-mixed'],
            ['purchases:check-references'],
            ['payments:limit-preview'],
            ['retention:preview'], ['reviewers:retire'], ['reviewers:retire --apply'], ['reviewers:retire --anonymize'], ['reviewers:retire --anonymize --apply'],
            ['auth:disable-two-step staff.person@example.test'], ['auth:disable-two-step Staff_Person+2fa@mail.example.co.uk --apply'],
            ['admin:change-email old.admin@example.com finn.real@inbox.test'], ['admin:change-email old.admin@example.com finn.real@inbox.test --apply']];
    }

    #[DataProvider('allowed')]
    public function test_it_runs_an_approved_command_as_webapp_with_the_properties(string $command): void
    {
        $process = $this->run_(explode(' ', $command));

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('runuser -u webapp -m -- php artisan '.$command.' --no-interaction|not-a-real-password', trim(File::get($this->tmp.'/ran')));
        $this->assertStringNotContainsString('not-a-real-password', $process->getOutput().$process->getErrorOutput());
    }

    public static function refused(): array
    {
        return [[[]], [['migrate:fresh']], [['db:wipe']], [['tinker']], [['demo:update-emails', '--force']],
            [['demo:check-mail-guard;', 'rm', '-rf', '/']], [['demo:update-emails', '--apply', '--env=local']],
            [['stripe:check-app-refunds', '--apply']], [['credits:check-mixed', '--env=local']], [['purchases:check-references', '--apply']], [['payments:limit-preview', '--apply']],
            [['memberships:purge']], [['memberships:top-up']], [['memberships:top-up', '--apply']], [['memberships:audit', '--apply']], [['memberships:audit', '--env=local']],
            // auth:disable-two-step: exactly one plain email, then optionally --apply.
            [['auth:disable-two-step']], [['auth:disable-two-step', '--apply']],
            [['auth:disable-two-step', 'a@example.test;rm -rf /']], [['auth:disable-two-step', 'a@example.test rm']],
            [['auth:disable-two-step', 'a@example.test', '--env=local']], [['auth:disable-two-step', 'a@example.test', '--apply', '--env=local']],
            [['auth:disable-two-step', 'a@example.test', 'b@example.test']], [['auth:disable-two-step', '--env=local@example.test']],
            [['auth:disable-two-step', '$(id)@example.test']], [['auth:disable-two-step', 'a@*.test']], [['auth:disable-two-step', 'a@example']],
            [['auth:disable-two-step', "a@example.test\nb@example.test"]], [['auth:disable-two-step', '"a"@example.test']],
            [['auth:disable-two-step a@example.test']],
            // admin:change-email: exactly two plain emails, then optionally --apply.
            [['admin:change-email']], [['admin:change-email', 'a@example.test']], [['admin:change-email', 'a@example.test', '--apply']],
            [['admin:change-email', 'a@example.test', 'b@inbox.test;rm -rf /']], [['admin:change-email', 'a@example.test', 'b@inbox.test', '--env=local']],
            [['admin:change-email', 'a@example.test', 'b@inbox.test', '--apply', '--force']], [['admin:change-email', '--apply', 'a@example.test', 'b@inbox.test']],
            [['admin:change-email', '$(id)@example.test', 'b@inbox.test']],
            // Retention: the preview takes no options; reviewers:retire only its two flags, in that order.
            [['retention:preview', '--apply']], [['applications:purge']], [['feedback:purge']], [['reviewers:retire', '--apply', '--anonymize']],
            [['reviewers:retire', '--anonymise']], [['reviewers:retire', '--env=local']]];
    }

    #[DataProvider('refused')]
    public function test_it_refuses_anything_else_before_php_starts(array $args): void
    {
        $process = $this->run_($args);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('Refused', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/ran');
    }

    /** districts:add (ADR 0047 step 7): the dry run and --apply, demo and real, each argument passed on exactly as given. */
    public static function districtsAddAllowed(): array
    {
        $base = ['districts:add', '--slug=dupont-circle', '--name=Dupont Circle Main Streets', '--bid-name=Dupont Circle BID', '--city=Washington, DC',
            '--boundary=database/districts/dupont-circle.geojson'];

        return [[[...$base, '--demo']], [[...$base, '--real']], [[...$base, '--real', '--apply']],
            [['districts:add', '--apply', '--demo', '--boundary=database/districts/ab1.geojson', '--city=Washington, DC', '--bid-name=A.B. BID', '--name=A-B', '--slug=ab1']]];
    }

    #[DataProvider('districtsAddAllowed')]
    public function test_districts_add_passes_each_argument_on_unchanged(array $args): void
    {
        foreach (['runuser' => [], 'su' => ['RUNUSER_PATHS' => $this->tmp.'/missing/runuser', 'SU_PATHS' => $this->tmp.'/fake/su']] as $switcher => $env) {
            File::delete($this->tmp.'/ran');
            $process = $this->runRecordingArguments($args, $env);

            $this->assertSame(0, $process->getExitCode(), $switcher.': '.$process->getErrorOutput());
            $this->assertSame(['artisan', ...$args, '--no-interaction'], explode("\n", trim(File::get($this->tmp.'/ran'))), $switcher);
        }
    }

    public static function districtsAddRefused(): array
    {
        $ok = ['--slug=dupont', '--name=Dupont', '--bid-name=Dupont BID', '--city=Washington, DC', '--boundary=database/districts/dupont.geojson', '--demo'];
        $without = fn (string $prefix) => array_values(array_filter($ok, fn ($a) => ! str_starts_with($a, $prefix)));

        return [
            'no world' => [['districts:add', ...$without('--demo')]],
            'both worlds' => [['districts:add', ...$ok, '--real']],
            'no slug' => [['districts:add', ...$without('--slug')]],
            'no name' => [['districts:add', ...$without('--name')]],
            'no city' => [['districts:add', ...$without('--city')]],
            'no boundary' => [['districts:add', ...$without('--boundary')]],
            'bad slug' => [['districts:add', '--slug=Dupont_Circle', ...array_slice($ok, 1)]],
            'boundary for another slug' => [['districts:add', ...$without('--boundary'), '--boundary=database/districts/other.geojson']],
            'boundary outside the folder' => [['districts:add', ...$without('--boundary'), '--boundary=../../etc/passwd']],
            'boundary path climbing' => [['districts:add', ...$without('--boundary'), '--boundary=database/districts/../dupont.geojson']],
            'repeated flag' => [['districts:add', ...$ok, '--apply', '--apply']],
            'repeated slug' => [['districts:add', ...$ok, '--slug=dupont']],
            'unknown option' => [['districts:add', ...$ok, '--env=local']],
            'shell in a name' => [['districts:add', ...$without('--name'), '--name=$(id)']],
            'quote in a name' => [['districts:add', ...$without('--name'), "--name=O'Hare"]],
            'semicolon in a city' => [['districts:add', ...$without('--city'), '--city=DC; rm -rf /']],
            'newline in a name' => [['districts:add', ...$without('--name'), "--name=A\nB"]],
            'one joined argument' => [['districts:add '.implode(' ', $ok)]],
        ];
    }

    #[DataProvider('districtsAddRefused')]
    public function test_districts_add_refuses_anything_off_the_pattern(array $args): void
    {
        $this->test_it_refuses_anything_else_before_php_starts($args);
    }

    public function test_it_fails_loudly_when_it_cannot_read_the_properties(): void
    {
        $process = $this->run_(['demo:check-mail-guard'], ['GET_CONFIG' => $this->tmp.'/missing']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('run it with sudo', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/ran');
    }

    public function test_it_passes_on_the_command_exit_code(): void
    {
        $process = $this->run_(['demo:check-mail-guard'], [], 3);

        $this->assertSame(3, $process->getExitCode());
    }

    /**
     * Fake runuser and su that run a fake php printing each argument on its
     * own line, so a lost boundary between arguments shows.
     */
    private function runRecordingArguments(array $args, array $env): Process
    {
        $ran = $this->tmp.'/ran';
        File::put($this->tmp.'/fake/php', "#!/usr/bin/env bash\nprintf '%s\\n' \"\$@\" > '{$ran}'\n");
        // The script puts the system folders first on PATH, so each fake puts the fake php before them.
        $fakes = $this->tmp.'/fake';
        File::put($fakes.'/runuser', "#!/usr/bin/env bash\nexport PATH='{$fakes}':\"\$PATH\"\nshift 4\nexec \"\$@\"\n");   // -u webapp -m --
        File::put($fakes.'/su', "#!/usr/bin/env bash\nexport PATH='{$fakes}':\"\$PATH\"\nexec bash -c \"\$5\"\n");      // -m -s /bin/bash -c <command> webapp
        foreach (['php', 'runuser', 'su'] as $fake) {
            chmod($this->tmp.'/fake/'.$fake, 0755);
        }

        $process = new Process(['bash', base_path(self::SCRIPT), ...$args], base_path(), $env + [
            'APP_DIR' => $this->tmp, 'GET_CONFIG' => $this->tmp.'/get-config', 'PATH' => $this->tmp.'/fake:'.getenv('PATH'),
            'RUNUSER_PATHS' => $this->tmp.'/fake/runuser', 'SU_PATHS' => $this->tmp.'/missing/su', 'SUDO_PATHS' => $this->tmp.'/missing/sudo',
        ]);
        $process->run();

        return $process;
    }

    private function run_(array $args, array $env = [], int $exit = 0): Process
    {
        // A fake runuser that records what it was asked to run (and that the property arrived) instead of switching user.
        File::put($this->tmp.'/fake/runuser', "#!/usr/bin/env bash\necho \"runuser \$*|\$DB_PASSWORD\" > '".$this->tmp."/ran'\nexit {$exit}\n");
        chmod($this->tmp.'/fake/runuser', 0755);

        $process = new Process(['bash', base_path(self::SCRIPT), ...$args], base_path(), $env + [
            'APP_DIR' => $this->tmp, 'GET_CONFIG' => $this->tmp.'/get-config', 'PATH' => getenv('PATH'),
            'RUNUSER_PATHS' => $this->tmp.'/fake/runuser', 'SU_PATHS' => $this->tmp.'/missing/su', 'SUDO_PATHS' => $this->tmp.'/missing/sudo',
        ]);
        $process->run();

        return $process;
    }
}
