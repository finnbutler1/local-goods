<?php

namespace App\Console\Commands;

use App\Enums\EmailSendStatus;
use App\Enums\EmailType;
use App\Enums\Role;
use App\Mail\EmployerTermsChangedEmail;
use App\Models\EmailSend;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Email\Outbox;
use App\Services\Employers\EmployerTerms;
use App\Support\EmailDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * After the employer terms version is bumped (config employer_signup.
 * terms_version), emails each active HR admin of every employer that had
 * accepted an older version (ADR 0047 step 10; optional, "terms_updates").
 * By hand only, never scheduled: a dry run unless --apply. Skips anyone
 * already emailed about this version (email_sends), so running it twice
 * sends nothing new. Prints counts only, never a name or address.
 */
class NotifyEmployerTermsChanged extends Command
{
    protected $signature = 'employer-terms:notify
        {--apply : Send the emails (without it, only count)}';

    protected $description = 'Email HR admins that the employer terms changed (dry run unless --apply)';

    public function handle(Outbox $outbox): int
    {
        $version = EmployerTerms::version();
        $reference = 'terms:'.$version;
        $date = CarbonImmutable::parse($version)->format('F j, Y');

        $recipients = [];
        foreach (Employer::orderBy('id')->get() as $employer) {
            if (! EmployerTerms::pending($employer) || EmployerTerms::latest($employer) === null) {
                continue;   // accepted the current terms, exempt, or never accepted any (the dashboard asks them anyway)
            }
            $admins = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
                ->where('organization_id', $employer->id)->where('role', Role::EmployerAdmin->value)->active()
                ->orderBy('id')->pluck('user_id');
            foreach (User::whereIn('id', $admins)->orderBy('id')->get() as $user) {
                $already = EmailSend::where('type', EmailType::EmployerTermsChanged->value)->where('user_id', $user->id)
                    ->where('reference', $reference)->where('status', EmailSendStatus::Sent->value)->exists();
                if (! $already) {
                    $recipients[] = [$employer, $user];
                }
            }
        }

        if (! $this->option('apply')) {
            $this->info('Dry run: would email '.count($recipients).' HR admin(s) about the terms of '.$date.'. Nothing was sent.');

            return self::SUCCESS;
        }
        if (! EmailDelivery::active()) {
            $this->error('Email is off (MAIL_MAILER is not "ses"). Nothing was sent.');

            return self::FAILURE;
        }

        $counts = [];
        foreach ($recipients as [$employer, $user]) {
            $status = $outbox->send(new EmployerTermsChangedEmail($employer->name, $date, route('employer.dashboard').'#terms'), $user->email, $user, $reference);
            $counts[$status->value] = ($counts[$status->value] ?? 0) + 1;
        }
        $summary = collect($counts)->map(fn ($n, $status) => "{$n} ".EmailSendStatus::from($status)->label())->implode(', ');
        $this->info('Terms of '.$date.': '.($summary === '' ? 'nobody to email' : $summary).'.');

        return self::SUCCESS;
    }
}
