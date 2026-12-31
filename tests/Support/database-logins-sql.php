<?php

/*
 * Prints the SQL that makes the two logins the tests on MySQL run as (ADR 0064),
 * with the same rights as on the live site, on a throwaway server only:
 *
 *   php tests/Support/database-logins-sql.php testing password | mysql -h 127.0.0.1 -uroot -p…
 */

use App\Support\DatabaseRights;

require __DIR__.'/../../app/Support/DatabaseRights.php';

[, $database, $password] = $argv;
foreach ([DatabaseRights::APP_LOGIN => DatabaseRights::APP, DatabaseRights::MIGRATE_LOGIN => DatabaseRights::MIGRATE] as $login => $rights) {
    echo "CREATE USER '{$login}'@'%' IDENTIFIED BY '{$password}';\n";
    // The second is the shared copies of the demo data (Tests\Concerns\LoadsDemoDataOnce).
    foreach ([$database, $database.'\_demo\_%'] as $on) {
        echo 'GRANT '.implode(', ', $rights)." ON `{$on}`.* TO '{$login}'@'%';\n";
    }
}
