<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Pdo\Mysql;
use Throwable;

/**
 * The app's own connection to MySQL (ADR 0063): in production it uses TLS and
 * checks that the server's certificate is Amazon's and has the server's name
 * (config/database.php). The website, the scheduler and the migrations share
 * that one setting. DB_TLS "false" in Beanstalk is the switch for an
 * emergency; while it is off, Admin Home and an alert say so.
 */
final class DatabaseEncryption
{
    /**
     * Why the deploy must stop, or null. Connects for real, before anything
     * is migrated, and never repeats an error's own words: they can hold the
     * server's address and the login.
     */
    public static function problem(): ?string
    {
        $settings = self::settings();
        if ($settings === null || ! $settings['tls']) {
            return null;
        }
        if (! self::isReadable((string) $settings['tls_ca'])) {
            return 'Amazon\'s database certificate is missing from this version of the app, or can\'t be read (resources/certs). Nothing was changed.';
        }
        try {
            $now = self::now();
        } catch (Throwable) {
            return 'The database did not accept an encrypted connection with its certificate checked. The certificate, DB_HOST, or the login (DB_USERNAME and DB_PASSWORD) is wrong, or the database can\'t be reached.';
        }

        return $now['cipher'] === '' ? 'The connection to the database is not encrypted, although it should be.' : null;
    }

    /** Switched off on purpose, or simply not encrypted on the live site. */
    public static function isOff(): bool
    {
        if (config('database.tls_off') === true) {
            return true;
        }

        return app()->isProduction() && self::settings() !== null && self::now()['cipher'] === '';
    }

    /**
     * This process's own connection, as the server sees it. Null when the app
     * isn't on MySQL (a computer, a sandbox).
     *
     * @return array{login: string, version: string, cipher: string}|null
     */
    public static function now(): ?array
    {
        if (self::settings() === null) {
            return null;
        }
        $status = fn (string $name) => (string) (DB::selectOne("SHOW SESSION STATUS LIKE '{$name}'")->Value ?? '');

        return ['login' => explode('@', (string) DB::scalar('SELECT CURRENT_USER()'))[0], 'version' => $status('Ssl_version'), 'cipher' => $status('Ssl_cipher')];
    }

    /**
     * Is the certificate really checked? Tries once with a certificate made up
     * on the spot, which has to be refused. Only after a good connection, so a
     * refusal means the certificate and nothing else.
     */
    public static function refusesAWrongCertificate(): bool
    {
        $file = tempnam(sys_get_temp_dir(), 'lg-wrong-ca-');
        try {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $request = openssl_csr_new(['commonName' => 'Not the database\'s certificate'], $key);
            openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
            file_put_contents($file, $certificate);
            $settings = self::settings();
            $settings['options'][Mysql::ATTR_SSL_CA] = $file;
            app('db.factory')->make($settings, 'wrong-certificate')->getPdo();

            return false;
        } catch (Throwable) {
            return true;
        } finally {
            @unlink($file);
        }
    }

    /** @return array<string, mixed>|null the default connection's settings when it is MySQL */
    private static function settings(): ?array
    {
        $settings = config('database.connections.'.config('database.default'));

        return ($settings['driver'] ?? null) === 'mysql' ? $settings + ['tls' => false, 'tls_ca' => null] : null;
    }

    private static function isReadable(string $file): bool
    {
        return is_file($file) && is_readable($file) && @openssl_x509_read((string) file_get_contents($file)) !== false;
    }
}
