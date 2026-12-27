<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;
use Tests\Concerns\RealSessions;
use Tests\Support\TestBrowser;
use Tests\TestCase;

/**
 * Getting the only platform admin back in (ADR 0056), from locked out to
 * working again. The commands run as they do on the server: through
 * scripts/artisan-as-webapp.sh, in their own process, on the same database
 * file as the browser here. Only `runuser` and Beanstalk's get-config are
 * stand-ins, as neither exists on this machine.
 */
class StaffLockoutRecoveryTest extends TestCase
{
    use RealSessions;

    private const EMAIL = 'owner.example@inbox.test';

    private const PASSWORD = 'fake-example-password-1';

    private const NEW_PASSWORD = 'fake-example-password-2';

    private const OLD_CODES = ['fake-old-code-one', 'fake-old-code-two', 'fake-old-code-three'];

    private string $tmp;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/lg-lockout-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp);
        File::put($this->tmp.'/db.sqlite', '');

        // A throwaway database file and key, shared with the commands below.
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.connections.lockout' => ['driver' => 'sqlite', 'database' => $this->tmp.'/db.sqlite', 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 5000],
            'database.default' => 'lockout',
            'demo.accounts.platform_admin.email' => self::EMAIL,
        ]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        Artisan::call('migrate', ['--force' => true]);
        $this->useRealSessions();

        $this->admin = User::forceCreate(['name' => 'Owner Example', 'email' => self::EMAIL, 'password' => self::PASSWORD, 'email_verified_at' => now()]);
        OrganizationMembership::ensure($this->admin, Role::PlatformAdmin, null);
        $this->admin->forceFill([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(self::OLD_CODES)),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    protected function tearDown(): void
    {
        DB::purge('lockout');
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** `sudo …/artisan-as-webapp.sh <args>` on the server. */
    private function onTheServer(string ...$args): string
    {
        return $this->process(['bash', base_path('scripts/artisan-as-webapp.sh'), ...$args]);
    }

    /** What applying a changed Beanstalk setting does (.platform/confighooks): the same settings, then demo:seed-accounts. */
    private function applyBeanstalkPassword(string $password): void
    {
        $this->process([PHP_BINARY, 'artisan', 'demo:seed-accounts', '--no-interaction'], ['DEMO_PASSWORD_PLATFORM_ADMIN' => $password] + $this->properties());
    }

    /** @return array<string, string> */
    private function properties(): array
    {
        return ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->tmp.'/db.sqlite', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'database', 'LOG_CHANNEL' => 'null', 'MAIL_MAILER' => 'array', 'PLATFORM_ADMIN_EMAIL' => self::EMAIL,
            'DEMO_PASSWORD_BID_ADMIN' => '', 'DEMO_PASSWORD_EMPLOYER_ADMIN' => '', 'DEMO_PASSWORD_EMPLOYEE' => '', 'DEMO_PASSWORD_MERCHANT' => ''];
    }

    private function process(array $command, array $env = []): string
    {
        File::put($this->tmp.'/get-config', "#!/usr/bin/env bash\ncat <<'JSON'\n".json_encode($this->properties())."\nJSON\n");
        File::put($this->tmp.'/runuser', "#!/usr/bin/env bash\n[ \"$1 $2 $3 $4\" = '-u webapp -m --' ] || exit 9\nshift 4\nexec \"$@\"\n");
        chmod($this->tmp.'/get-config', 0755);
        chmod($this->tmp.'/runuser', 0755);
        $process = new Process($command, base_path(), $env + ['APP_DIR' => base_path(), 'GET_CONFIG' => $this->tmp.'/get-config', 'RUNUSER_PATHS' => $this->tmp.'/runuser']);
        $process->setTimeout(60)->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return $process->getOutput();
    }

    private function logIn(string $password = self::PASSWORD, ?string $recoveryCode = null): TestBrowser
    {
        $browser = $this->browserFor(self::EMAIL, $password);
        if ($recoveryCode !== null) {
            $browser->post('/two-factor-challenge', ['recovery_code' => $recoveryCode])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
        }

        return $browser;
    }

    private function assertGetsIn(TestBrowser $browser): void
    {
        $browser->get('/admin')->assertOk()->assertSee('Audit Log');
    }

    /** From a password sign-in to the platform admin's home page. Returns the new recovery codes, read from the page. */
    private function setUpAgain(TestBrowser $browser): array
    {
        $browser->get('/admin')->assertRedirect(route('account.two-step'));
        $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('Three steps, about two minutes')->assertSee('Start setup')->assertSee('Log out');
        $browser->post('/user/two-factor-authentication')->assertRedirect();
        $page = $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('QR code for your authenticator app')->getContent();

        // As on a phone: the key typed from the page, not read from the database.
        $this->assertSame(1, preg_match('/Setup key<\/p>\s*<p[^>]*>([A-Z2-7 ]+)<\/p>/', $page, $m));
        $code = (new Google2FA)->getCurrentOtp(str_replace(' ', '', $m[1]));
        $browser->get('/admin')->assertRedirect(route('account.two-step'));   // a key alone opens nothing
        $browser->post('/user/confirmed-two-factor-authentication', ['code' => $code])->assertSessionHasNoErrors();

        $codes = $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('Your recovery codes')->assertSee('I have saved these codes')->getContent();
        preg_match_all('/<li class="wrap-anywhere-safe[^>]*>([^<]+)<\/li>/', $codes, $m);
        $this->assertCount(8, $m[1]);
        $this->assertGetsIn($browser);

        return array_map(html_entity_decode(...), $m[1]);
    }

    private function twoStepRow(): array
    {
        return (array) DB::table('users')->where('id', $this->admin->id)->first(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'password']);
    }

    public function test_phone_and_recovery_codes_both_lost(): void
    {
        $stillOpen = $this->logIn(recoveryCode: self::OLD_CODES[2]);
        $this->assertGetsIn($stillOpen);

        // Locked out: the password is right, but there is no code to give.
        $lockedOut = $this->browser();
        $lockedOut->post('/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect(route('two-factor.login'));
        $lockedOut->post('/two-factor-challenge', ['recovery_code' => 'fake-guess'])->assertSessionHasErrors('recovery_code');
        $lockedOut->get('/admin')->assertRedirect(route('login'));

        // The dry run names the account and changes nothing.
        $before = $this->twoStepRow();
        $dry = $this->onTheServer('auth:disable-two-step', self::EMAIL);
        $this->assertStringContainsString("account #{$this->admin->id} (Platform admin)", $dry);
        $this->assertStringContainsString('nothing was changed', $dry);
        $this->assertStringNotContainsString(self::EMAIL, $dry);
        $this->assertSame($before, $this->twoStepRow());
        $this->assertGetsIn($stillOpen);

        // For real: two-step goes off, the password stays, and every open session ends.
        $this->assertStringContainsString('Turned off two-step sign-in', $this->onTheServer('auth:disable-two-step', self::EMAIL, '--apply'));
        $this->assertSame([null, null, null, $before['password']], array_values($this->twoStepRow()));
        $stillOpen->get('/admin')->assertRedirect(route('login'));
        $off = AdminAuditEvent::where('action', AuditAction::TwoStepOff)->sole();
        $this->assertSame([AdminAuditEvent::COMMAND, $this->admin->id, true], [$off->actor_kind, $off->subject_id, $off->details['platform_admin']]);

        // The password alone signs in, but opens only the setup page until the new phone is added.
        $codes = $this->setUpAgain($this->logIn());

        // From here on a code is asked for again: the new ones work, the lost ones don't.
        $next = $this->browser();
        $next->post('/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect(route('two-factor.login'));
        $next->get('/admin')->assertRedirect(route('login'));
        $next->post('/two-factor-challenge', ['recovery_code' => self::OLD_CODES[0]])->assertSessionHasErrors('recovery_code');
        $next->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertSessionHasNoErrors();
        $this->assertGetsIn($next);
    }

    public function test_only_the_phone_lost(): void
    {
        $browser = $this->logIn(recoveryCode: self::OLD_CODES[0]);
        $elsewhere = $this->logIn(recoveryCode: self::OLD_CODES[1]);

        $browser->post('/user/confirm-password', ['password' => self::PASSWORD])->assertSessionHasNoErrors();
        $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('Move to a new phone')->assertDontSee('Turn off two-step sign-in');
        $browser->request('DELETE', '/user/two-factor-authentication', ['move_password' => self::PASSWORD, 'move_code' => self::OLD_CODES[0]])->assertSessionHasErrorsIn('moveTwoStep', 'move_code');
        $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('That code didn\'t work.');
        $this->assertGetsIn($browser);
        $browser->request('DELETE', '/user/two-factor-authentication', ['move_password' => self::PASSWORD, 'move_code' => self::OLD_CODES[2]])->assertSessionHasNoErrors();

        $elsewhere->get('/admin')->assertRedirect(route('login'));
        $this->setUpAgain($browser);
    }

    public function test_the_password_lost_too(): void
    {
        $open = $this->logIn(recoveryCode: self::OLD_CODES[0]);
        $before = $this->twoStepRow();

        $this->applyBeanstalkPassword(self::NEW_PASSWORD);

        $open->get('/admin')->assertRedirect(route('login'));
        $this->browser()->post('/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertSame($before['two_factor_secret'], $this->twoStepRow()['two_factor_secret'], 'A new password never turns two-step off');
        $this->browser()->post('/login', ['email' => self::EMAIL, 'password' => self::NEW_PASSWORD])->assertRedirect(route('two-factor.login'));

        $this->onTheServer('auth:disable-two-step', self::EMAIL, '--apply');
        $this->setUpAgain($this->logIn(self::NEW_PASSWORD));
    }

    public function test_a_stored_key_that_can_no_longer_be_read(): void
    {
        $unreadable = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encrypt('NOTAREALKEYEXAMP');
        DB::table('users')->where('id', $this->admin->id)->update(['two_factor_secret' => $unreadable, 'two_factor_recovery_codes' => $unreadable]);

        $stuck = $this->browser();
        $stuck->post('/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect(route('two-factor.login'));
        $stuck->post('/two-factor-challenge', ['code' => '123456']);
        $stuck->get('/admin')->assertRedirect(route('login'));

        $this->onTheServer('auth:disable-two-step', self::EMAIL, '--apply');
        $browser = $this->logIn();

        // The same with a setup that was never finished: the page offers a new key.
        DB::table('users')->where('id', $this->admin->id)->update(['two_factor_secret' => $unreadable, 'two_factor_recovery_codes' => $unreadable]);
        $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('Make a new setup key');
        $browser->post('/user/two-factor-authentication', ['force' => '1'])->assertRedirect();
        $this->assertNotNull(Fortify::currentEncrypter()->decrypt($this->admin->fresh()->two_factor_secret));
        $browser->get('/account/two-step-sign-in')->assertOk()->assertSee('QR code for your authenticator app');
    }
}
