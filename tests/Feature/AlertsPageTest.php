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
        $this->actingAs($this->admin())->post(route('admin.alerts.sample'))->assertSessionHas('error', 'Sample not sent: alert emails are off.');
        Mail::assertNothingSent();

        $this->on();
        $this->mock(Outbox::class)->shouldReceive('send')->andReturn(EmailSendStatus::Failed);
        $this->post(route('admin.alerts.sample'))->assertRedirect(route('admin.alerts'))->assertSessionHas('error');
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
