<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Mail\AlertEmail;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use App\Models\User;
use App\Services\Email\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/** The Alerts page and its sample button (ADR 0055): platform admin only, and the setting stays out of the repository. */
class AlertsPageTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SendsEmail;

    private function admin(): User
    {
        return User::factory()->role(Role::PlatformAdmin)->create(['email' => 'the-admin@inbox.test']);
    }

    private function on(): void
    {
        $this->emailOn();
        config(['alerts.email' => 'alerts.owner@inbox.test']);
    }

    public function test_it_shows_what_is_wrong_what_to_do_and_never_the_address(): void
    {
        $this->on();
        AlertProblem::create(['kind' => AlertKind::AppError, 'open_key' => 'x', 'level' => 'urgent', 'place' => 'TypeError at app/Example.php:4', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        AlertProblem::create(['kind' => AlertKind::DiskFull, 'level' => 'urgent', 'first_seen_at' => now(), 'last_seen_at' => now(), 'clear_since' => now(), 'fixed_at' => now()]);
        foreach ([5, 10] as $minutes) {
            AppError::create(['fingerprint' => str_repeat('a', 64), 'period_start' => now()->subMinutes($minutes), 'kind' => 'app_error', 'place' => 'TypeError at app/Example.php:4', 'route' => 'home', 'count' => 3]);
        }
        $this->actingAs($this->admin())->get(route('admin.alerts'))->assertOk()
            ->assertSee(AlertKind::AppError->title())->assertSee(AlertKind::AppError->whatToDo())
            ->assertSee('>6</td>', false)->assertSee(AlertKind::DiskFull->title())->assertDontSee('alerts.owner@inbox.test');
    }

    public function test_the_sample_goes_to_the_alert_address_and_says_nothing_is_wrong(): void
    {
        $this->on();
        $this->actingAs($this->admin())->post(route('admin.alerts.sample'))->assertRedirect(route('admin.alerts'))->assertSessionHas('status');
        Mail::assertSentCount(1);
        Mail::assertSent(AlertEmail::class, fn (AlertEmail $m) => $m->hasTo('alerts.owner@inbox.test') && $m->envelope()->subject === 'Sample alert: nothing is wrong');
        $this->assertSame(['sample', 'sent'], [AlertSend::sole()->kind, AlertSend::sole()->status]);
        $this->assertSame(0, AlertProblem::count());
    }

    public function test_off_or_failing_it_says_so(): void
    {
        $this->emailOn();
        $this->actingAs($this->admin())->post(route('admin.alerts.sample'))->assertSessionHas('error', 'Sample alert not sent. ALERT_EMAIL is not set in Beanstalk.');
        Mail::assertNothingSent();

        $this->on();
        $this->mock(Outbox::class)->shouldReceive('send')->andReturn(EmailSendStatus::Failed);
        $this->post(route('admin.alerts.sample'))->assertRedirect(route('admin.alerts'))->assertSessionHas('error', 'Sample alert: not sent. The email service refused it or did not answer.');
        $this->get(route('admin.alerts'))->assertSee('Not sent. The email service refused it or did not answer.')->assertDontSee('alerts.owner@inbox.test');
    }

    public function test_it_says_when_the_app_refused_the_address_and_why_and_never_the_address(): void
    {
        $this->on();
        config(['alerts.email' => 'someone@farragutgrind.com']);
        $this->actingAs($this->admin())->post(route('admin.alerts.sample'));
        $this->assertStringContainsString('The app refused the address in ALERT_EMAIL: its domain is on the list', session('error'));
        $this->assertStringNotContainsString('email service', session('error'));
        $this->assertStringNotContainsString('farragutgrind.com', session('error'));
        $this->assertSame('refused', AlertSend::sole()->status);
        $this->get(route('admin.alerts'))->assertSee('The app refused the address in ALERT_EMAIL: its domain')->assertDontSee('someone@farragutgrind.com');

        config(['alerts.email' => 'one@inbox.test, two@inbox.test']);
        $this->post(route('admin.alerts.sample'))->assertSessionHas('error', 'Sample alert not sent. The app refused the address in ALERT_EMAIL: it is not one plain email address.');
        $this->get(route('admin.alerts'))->assertSee('it is not one plain email address')->assertDontSee('one@inbox.test');

        config(['alerts.email' => 'alerts.owner@inbox.test', 'mail.default' => 'log']);
        $this->post(route('admin.alerts.sample'))->assertSessionHas('error', 'Sample alert not sent. Email is off: MAIL_MAILER is not set to "ses" in Beanstalk.');
        Mail::assertNothingSent();
    }

    /** A row from before the reasons were saved must not blame the email service. */
    public function test_an_older_failure_blames_no_one(): void
    {
        $this->on();
        AlertSend::create(['key' => 'old', 'kind' => 'sample', 'status' => 'failed', 'attempted_at' => now()]);
        $this->actingAs($this->admin())->get(route('admin.alerts'))->assertSee('Not sent. Something went wrong in the app')->assertDontSee('The email service refused');
    }

    public function test_no_one_else_can_see_or_send(): void
    {
        $this->on();
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Merchant, Role::Employee, Role::Judge] as $role) {
            $this->signIn($role);
            $this->get(route('admin.alerts'))->assertForbidden();
            $this->post(route('admin.alerts.sample'))->assertForbidden();
        }
        auth()->logout();
        $this->post(route('admin.alerts.sample'))->assertRedirect(route('login'));
        Mail::assertNothingSent();
    }

    public function test_no_deploy_file_or_seeder_sets_the_address(): void
    {
        $files = collect([...File::allFiles(base_path('.ebextensions')), ...File::allFiles(base_path('.platform')), ...File::allFiles(base_path('scripts')), ...File::allFiles(database_path('seeders'))])
            ->merge(File::glob(base_path('.github/workflows/*')))->merge([base_path('.env.example'), base_path('phpunit.xml')]);
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/ALERT_EMAIL[ \t]*[:=][ \t]*["\']?\w/', File::get((string) $file), (string) $file);
            $this->assertDoesNotMatchRegularExpression('/ALERT_EMAIL" value="[^"]/', File::get((string) $file), (string) $file);
        }
    }
}
