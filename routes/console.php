<?php

use App\Console\Commands\DailyMoneyCheck;
use App\Console\Commands\RetentionPreview;
use App\Models\Bid;
use App\Models\District;
use App\Models\Merchant;
use App\Services\Audit\AuditLog;
use App\Services\DemoResetter;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Support\CurrentOrganization;
use App\Support\RetiredDemoAccounts;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run by the Beanstalk deploy hook. Seeds the demo only into an empty
// database, so deploying never overwrites or duplicates existing data.
Artisan::command('demo:seed-if-empty', function () {
    $seeded = array_diff(DemoResetter::DEMO_TABLES, DemoResetter::EMPTY_AFTER_SEED);
    $filled = array_filter($seeded, fn ($table) => DB::table($table)->exists());

    // The menus came after the live demo was seeded: add only them (ADR 0023).
    $menuless = array_diff($seeded, [DemoResetter::MENUS_TABLE]);
    if (! in_array(DemoResetter::MENUS_TABLE, $filled, true) && count($filled) === count($menuless)
        && Merchant::whereIn('name', array_column(DatabaseSeeder::DEMO_MERCHANTS, 0))->count() === count(DatabaseSeeder::DEMO_MERCHANTS)) {
        DB::transaction(fn () => DatabaseSeeder::seedMenus(collect(DatabaseSeeder::DEMO_MERCHANTS)
            ->map(fn ($m) => Merchant::where('name', $m[0])->firstOrFail())));
        $this->info('Added the demo merchants\' product menus; nothing else changed.');

        return;
    }

    // ADR 0031 came after the live demo was seeded: to a demo that is otherwise
    // there, add the demo partnership and the sample applications, each only if
    // missing. Real applications (sent through /apply) don't stop either.
    $districtless = array_diff($seeded, DemoResetter::DISTRICT_TABLES);
    if (count(array_intersect($districtless, $filled)) === count($districtless)) {
        // The demo district and its BID only (ADR 0047 step 3).
        $demo = CurrentOrganization::demoDistrict() ?? throw new RuntimeException('The demo district is missing.');
        $added = DB::transaction(fn () => DatabaseSeeder::seedMissingDistrictExtras($demo->bid ?? throw new RuntimeException('The demo district has no BID.'), $demo));
        if ($added !== []) {
            $this->info('Added '.implode(' and ', $added).'; nothing else changed.');

            return;
        }
    }

    if ($filled === []) {
        DB::transaction(fn () => (new DatabaseSeeder)->run());
        $this->info('Demo tables were empty: seeded the demo data.');
    } elseif (count($filled) === count($seeded)) {
        $this->info('Demo data already present: nothing changed.');
    } else {
        $this->warn('Some demo tables are empty and some are not ('.implode(', ', $filled).' have rows). Left everything as is; use Reset demo to restore it.');
    }
})->purpose('Seed the demo data only if the demo tables are empty');

// Run by the Beanstalk deploy hook. Creates or updates one login per role.
// Passwords come from DEMO_PASSWORD_* and are never printed. The judge is
// the shared Public judge access reviewer, which has no password.
Artisan::command('demo:seed-accounts', function () {
    $result = AuditLog::duringDeploy(fn () => (new DemoAccountSeeder)->run());

    if ($result['saved'] !== []) {
        $this->info('Demo logins ready for: '.implode(', ', $result['saved']).'.');
    }

    foreach ($result['skipped'] as $role) {
        $this->warn(RetiredDemoAccounts::isRetired(config("demo.accounts.$role.email"))
            ? "Skipped {$role}: that demo login is retired."
            : "Skipped {$role}: DEMO_PASSWORD_".strtoupper($role).' is not set.');
    }

    foreach ($result['needs_email_update'] as $role) {
        $this->warn("Skipped {$role}: still on its previous address; run demo:update-emails.");
    }
})->purpose('Create or update the demo login for each role from DEMO_PASSWORD_* settings');

// The demo activity generator (ADR 0032): every five minutes on weekdays,
// 07:00–19:00 DC time. Cron on the instance runs the scheduler
// (scripts/run-scheduler.sh); the tick itself does nothing unless
// DEMO_ACTIVITY_ENABLED is true and Stripe is in test mode.
Schedule::command('demo-activity:tick')
    ->when(fn () => (bool) config('demo_activity.enabled'))
    ->everyFiveMinutes()
    ->weekdays()
    ->timezone('America/New_York')
    ->between('07:00', '19:00')
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/demo-activity.log'));

// "Try it yourself" sandboxes (ADR 0045). Builds today's template: a fresh
// SQLite file with the demo seed and one login per role. Run by the
// postdeploy hook (scripts/build-sandbox-template.sh) and below; never during
// a web request. Does nothing while sandboxes are off, unless --force.
Artisan::command('sandbox:build-template {--force : Build even if today\'s exists or sandboxes are off}', function (SandboxTemplateBuilder $builder) {
    if (! Sandbox::enabled() && ! $this->option('force')) {
        $this->info('Sandboxes are off (SANDBOX_ENABLED, or no SQLite driver): nothing built.');

        return 0;
    }

    $result = $builder->build((bool) $this->option('force'));
    $size = number_format($result['bytes'] / 1048576, 1).' MB';
    $this->info($result['built']
        ? "Built today's sandbox template in {$result['seconds']} s ({$size})."
        : "Today's sandbox template is already there ({$size}).");

    return 0;
})->purpose('Build today\'s sandbox template from the demo seed (never touches the live database)');

// Deletes expired sandboxes and old templates. Only lists and deletes files.
Artisan::command('sandbox:prune', function (SandboxFiles $files) {
    $result = $files->prune();
    $this->info("Deleted {$result['sandboxes']} expired sandbox(es) and {$result['templates']} old template(s).");

    return 0;
})->purpose('Delete expired sandboxes and old sandbox templates');

Schedule::command('sandbox:prune')->hourly()->withoutOverlapping(30);
// Every five minutes so a new day's template appears soon after midnight (a no-op once it exists).
Schedule::command('sandbox:build-template')->when(fn () => Sandbox::enabled())->everyFiveMinutes()->withoutOverlapping(10);

// The daily money check (ADR 0051): the whole ledger, and Stripe next to it.
// Every day whatever the demo switch says, at a fixed UTC time so the clock
// change never makes a gap longer than 24 hours. The hourly line does nothing
// unless today's check was missed, crashed or couldn't finish.
Schedule::command('money:daily-check')->dailyAt(DailyMoneyCheck::HOUR_UTC.':00')->timezone('UTC')
    ->withoutOverlapping(30)->appendOutputTo(storage_path('logs/money-check.log'));
Schedule::command('money:daily-check --if-needed')->hourlyAt(20)->timezone('UTC')
    ->withoutOverlapping(30)->appendOutputTo(storage_path('logs/money-check.log'));

// Alerts (ADR 0055): looks for problems and sends what is due. Also how /health
// knows the scheduler is alive. After the money check, so it sees its result.
Schedule::command('alerts:check')->everyFiveMinutes()->withoutOverlapping(10)->appendOutputTo(storage_path('logs/alerts.log'));

// Payments waiting for a person (ADR 0059): reminds the people who decide, 8 AM to
// 8 PM DC time. Only reads and sends; it never decides one. ReviewReminders keeps
// the pace, so a late or repeated run never sends more.
Schedule::command('payments:remind-reviewers')->everyFiveMinutes()->withoutOverlapping(10)->appendOutputTo(storage_path('logs/reminders.log'));

// Retention (/privacy "How long we keep things"): each purge deletes only
// rows past their date and prints counts, never personal data. Every day at
// 03:30 DC time; scripts/run-scheduler.sh runs the scheduler whatever the
// demo and sandbox switches say. To see the counts without deleting:
// `php artisan retention:preview`.
foreach (RetentionPreview::DAILY_PURGES as $i => $purge) {
    Schedule::command($purge)
        ->dailyAt('03:'.str_pad((string) (30 + $i), 2, '0', STR_PAD_LEFT))
        ->timezone('America/New_York')
        ->withoutOverlapping(30)
        ->appendOutputTo(storage_path('logs/retention.log'));
}
