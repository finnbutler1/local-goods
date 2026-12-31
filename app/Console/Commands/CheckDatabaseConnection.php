<?php

namespace App\Console\Commands;

use App\Support\DatabaseEncryption;
use App\Support\DatabaseRights;
use Illuminate\Console\Command;
use Throwable;

/**
 * Shows that the app's own connection to the database is encrypted and that
 * the certificate is checked (ADR 0063). Uses the app's own settings, changes
 * nothing, and never prints a password or the server's address. Also says
 * whether its login can change tables (ADR 0064).
 */
class CheckDatabaseConnection extends Command
{
    protected $signature = 'database:check-connection';

    protected $description = 'Show whether the app\'s own database connection is encrypted, and which login it uses (read-only)';

    public function handle(DatabaseRights $rights): int
    {
        try {
            $now = DatabaseEncryption::now();
        } catch (Throwable) {
            $this->error('Could not connect to the database with the app\'s own settings.');

            return self::FAILURE;
        }
        if ($now === null) {
            $this->info('This app isn\'t on MySQL, so there is no connection to encrypt.');

            return self::SUCCESS;
        }
        $this->line('Login: '.$now['login']);
        $changes = $rights->tableChanges() ?? [];
        $this->line('Can this login create, change or drop tables? '.($changes === [] ? 'No.' : 'Yes: '.implode(', ', $changes).'.'));
        if ($now['cipher'] === '') {
            $this->error('Encrypted: NO.'.(config('database.tls_off') === true ? ' DB_TLS is "false": remove it in the Beanstalk console.' : ''));

            return self::FAILURE;
        }
        $this->line("Encrypted: yes ({$now['version']}, {$now['cipher']})");
        if (! DatabaseEncryption::refusesAWrongCertificate()) {
            $this->error('Certificate checked: NO. A made-up certificate was accepted.');

            return self::FAILURE;
        }
        $this->line('Certificate checked: yes (a made-up certificate was refused)');

        return self::SUCCESS;
    }
}
