<?php

/*
 * The work of scripts/database-logins.sh (ADR 0064). No Laravel: only the
 * settings Beanstalk holds, a connection over TLS with Amazon's certificate
 * checked, and fixed words. A database error is never printed, only its
 * number: its text can hold the server's address and a login.
 */

use App\Support\DatabaseRights as Rights;
use Pdo\Mysql;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__.'/../app/Support/DatabaseRights.php';

const LOCKED = 3118;
const REFUSED = 1045;
const NO_RIGHT = [1044, 1142, 1227];
const USAGE = "Use one of: create, test, lock, unlock.\n";

function stop(string $why): never
{
    fwrite(STDERR, "Stopped: {$why}\n");
    exit(1);
}

function ask(string $question, bool $hidden = true): string
{
    echo $question.($hidden ? ' (hidden while you type or paste): ' : ': ');
    $screen = $hidden && stream_isatty(STDIN);
    $screen && shell_exec('stty -echo < /dev/tty');
    $answer = fgets(STDIN);
    $screen && shell_exec('stty echo < /dev/tty');
    $hidden && print "\n";

    return $answer === false ? '' : rtrim($answer, "\r\n");
}

/** Letters, digits, - and _ only, so no console, file or shell can change one on the way. */
function newPassword(string $login): string
{
    $password = ask("New password for {$login}");
    if (preg_match('/^[A-Za-z0-9_-]{24,64}$/', $password) !== 1) {
        stop('a password must be 24 to 64 letters, digits, - or _. Nothing was changed.');
    }
    if ($password !== ask("The same password for {$login} again")) {
        stop('the two were not the same. Nothing was changed.');
    }

    return $password;
}

$settings = json_decode((string) shell_exec(escapeshellarg(getenv('GET_CONFIG') ?: '/opt/elasticbeanstalk/bin/get-config').' environment 2>/dev/null'), true);
if (! is_array($settings) || ($settings['DB_CONNECTION'] ?? '') !== 'mysql' || ! isset($settings['DB_HOST'], $settings['DB_PORT'], $settings['DB_DATABASE'], $settings['DB_USERNAME'])) {
    stop('could not read the Beanstalk settings. Run it on the server, with sudo.');
}
$database = $settings['DB_DATABASE'];
$certificate = ($settings['MYSQL_ATTR_SSL_CA'] ?? '') ?: __DIR__.'/../resources/certs/rds-us-east-1.crt';

$connect = function (string $login, string $password, bool $tls = true) use ($settings, $database, $certificate): PDO {
    return new PDO("mysql:host={$settings['DB_HOST']};port={$settings['DB_PORT']};dbname={$database}", $login, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10,
    ] + ($tls ? [Mysql::ATTR_SSL_CA => $certificate, Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true] : []));
};

/** 0 when it worked, otherwise MySQL's error number. */
$try = function (callable $do): int {
    try {
        $do();

        return 0;
    } catch (PDOException $e) {
        return (int) ($e->errorInfo[1] ?? $e->getCode()) ?: 1;
    }
};

$master = function () use ($settings, $connect): PDO {
    $now = in_array($settings['DB_USERNAME'], [Rights::APP_LOGIN, Rights::MIGRATE_LOGIN], true) ? null : $settings['DB_USERNAME'];
    $login = trim(ask('Name of the master login'.($now === null ? '' : ' (press Enter for the one the website uses now)'), hidden: false)) ?: $now;
    if ($login === null) {
        stop('a name is needed. It is in RDS, on the database\'s Configuration tab. Nothing was changed.');
    }
    $password = ask('Password of the master login');
    try {
        return $connect($login, $password);
    } catch (PDOException $e) {
        stop('the master login could not connect (number '.($e->errorInfo[1] ?? $e->getCode()).'). Nothing was changed.');
    }
};

/** lg_migrate's password as the deploy reads it, or null. */
$stored = function (): ?string {
    $password = rtrim((string) shell_exec(escapeshellarg(getenv('AWS_CLI') ?: 'aws').' ssm get-parameter --region us-east-1 --name /local-goods/db-migrate-password'
        .' --with-decryption --query Parameter.Value --output text --cli-connect-timeout 5 --cli-read-timeout 15 2>/dev/null'), "\n");

    return $password === '' ? null : $password;
};

$create = function () use ($settings, $database, $master): void {
    $db = $master();
    $passwords = [];
    foreach ([Rights::APP_LOGIN, Rights::MIGRATE_LOGIN] as $login) {
        if ($settings['DB_USERNAME'] === $login) {
            echo "The website is using {$login} now, so its password stays as it is.\n";

            continue;
        }
        $passwords[$login] = newPassword($login);
    }
    if (count(array_unique($passwords)) !== count($passwords)) {
        stop('the two logins need two different passwords. Nothing was changed.');
    }
    // In a database's name, _ stands for any letter unless it is escaped (partial_revokes turns that off).
    $name = $db->query('SELECT @@partial_revokes')->fetchColumn() ? $database : addcslashes($database, '_%');
    foreach ([Rights::APP_LOGIN => Rights::APP, Rights::MIGRATE_LOGIN => Rights::MIGRATE] as $login => $rights) {
        if (isset($passwords[$login])) {
            $db->exec("CREATE USER IF NOT EXISTS '{$login}'@'%' IDENTIFIED BY {$db->quote($passwords[$login])} REQUIRE SSL");
            $db->exec("ALTER USER '{$login}'@'%' IDENTIFIED BY {$db->quote($passwords[$login])} REQUIRE SSL");
        }
        $db->exec('GRANT '.implode(', ', $rights)." ON `{$name}`.* TO '{$login}'@'%'");
        echo "Ready: {$login}\n";
    }
    echo "Done. The website still uses the login it used before.\n";
};

$lock = function (bool $locked) use ($master, $connect, $stored, $try): void {
    $db = $master();
    $db->exec("ALTER USER '".Rights::MIGRATE_LOGIN."'@'%' ACCOUNT ".($locked ? 'LOCK' : 'UNLOCK'));
    $password = $stored();
    if ($password === null) {
        stop('that was done, but it could not be checked: its password could not be read from Parameter Store.');
    }
    // Asked of MySQL itself, the way a deploy will.
    $result = $try(fn () => $connect(Rights::MIGRATE_LOGIN, $password));
    if ($result !== ($locked ? LOCKED : 0)) {
        stop(Rights::MIGRATE_LOGIN.' does not answer as expected (number '.$result.').');
    }
    echo $locked ? "lg_migrate is locked. A deploy with migrations will stop until you unlock it.\n"
        : "lg_migrate is unlocked and signs in. Deploy now, then lock it again.\n";
};

$test = function () use ($connect, $stored, $try): void {
    $bad = 0;
    $say = function (bool $good, string $what) use (&$bad): void {
        echo ($good ? 'OK    ' : 'WRONG ').$what."\n";
        $bad += $good ? 0 : 1;
    };
    // Each names a table or login so that it could never succeed: only the reason for the refusal differs.
    $missing = 'lg_no_such_table';
    $attempts = [
        'create a table' => "CREATE TABLE {$missing}_2 SELECT * FROM {$missing}",
        'change a table' => "ALTER TABLE {$missing} ADD COLUMN x INT",
        'drop a table' => "DROP TABLE {$missing}",
        'make a login' => "CREATE USER '".Rights::APP_LOGIN."'@'%'",
        'read MySQL\'s own list of logins' => 'SELECT COUNT(*) FROM mysql.user',
    ];
    $check = function (string $login, string $password, array $may) use ($connect, $try, $say, $attempts): void {
        $db = $connect($login, $password);
        $say($db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1) !== '', "{$login} signs in, encrypted");
        $say($try(fn () => $connect($login, $password, tls: false)) === REFUSED, "{$login} is refused without encryption");
        $say($try(fn () => $db->query('SELECT COUNT(*) FROM users')) === 0, "{$login} can read the app's tables");
        foreach ($attempts as $what => $sql) {
            $refused = in_array($try(fn () => $db->exec($sql)), NO_RIGHT, true);
            in_array($what, $may, true) ? $say(! $refused, "{$login} can {$what}") : $say($refused, "{$login} can't {$what}");
        }
    };

    $password = ask('Password of '.Rights::APP_LOGIN);
    if (($error = $try(fn () => $connect(Rights::APP_LOGIN, $password))) !== 0) {
        $say(false, Rights::APP_LOGIN.' could not sign in with that password (number '.$error.')');
    } else {
        $check(Rights::APP_LOGIN, $password, []);
    }

    $password = $stored();
    $say($password !== null, 'lg_migrate\'s password can be read from Parameter Store');
    if ($password !== null) {
        $error = $try(fn () => $connect(Rights::MIGRATE_LOGIN, $password));
        if ($error === LOCKED) {
            echo "OK    lg_migrate is locked, so it can't do anything now\n";
        } elseif ($error !== 0) {
            $say(false, "lg_migrate could not sign in with the stored password (number {$error})");
        } else {
            $check(Rights::MIGRATE_LOGIN, $password, ['create a table', 'change a table', 'drop a table']);
        }
    }
    echo $bad === 0 ? "All good. Nothing was changed.\n" : "{$bad} wrong. Don't go on. Nothing was changed.\n";
    exit($bad === 0 ? 0 : 1);
};

try {
    match ($argc === 2 ? $argv[1] : '') {
        'create' => $create(),
        'test' => $test(),
        'lock' => $lock(true),
        'unlock' => $lock(false),
        default => (function () {
            fwrite(STDERR, USAGE);
            exit(2);
        })(),
    };
} catch (PDOException $e) {
    stop('the database refused a step (number '.($e->errorInfo[1] ?? $e->getCode()).').');
}
