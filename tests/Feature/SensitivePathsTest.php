<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Nothing outside public/ can be fetched over the web (ADR 0050, item 8).
 *
 * Three layers, each checked here:
 * 1. The web server's root is public/ (.ebextensions), and nginx sends every
 *    request that is not a real file in public/ to Laravel.
 * 2. public/ holds only the files on the list below, so nothing sensitive
 *    can sit there as a "real file".
 * 3. Laravel has no route that hands out project files, so every sensitive
 *    path answers 404.
 */
class SensitivePathsTest extends TestCase
{
    use RefreshDatabase;

    /** Paths an attacker tries first. None may answer anything but 404 (or 403). */
    private const PATHS = [
        '/.env',
        '/.env.backup',
        '/.env.production',
        '/.env.example',
        '/.git/config',
        '/.git/HEAD',
        '/.gitignore',
        '/composer.json',
        '/composer.lock',
        '/package.json',
        '/artisan',
        '/phpunit.xml',
        '/vendor/autoload.php',
        '/vendor/composer/installed.json',
        '/storage/logs/laravel.log',
        '/storage/database.sqlite',
        '/storage/framework/sessions',
        '/storage/oauth-private.key',
        '/database/database.sqlite',
        '/deploy.zip',
        '/backup.zip',
        '/backup.sql',
        '/dump.sql',
        '/index.php.bak',
        '/.deploy-log',
        '/.last-deploy-commit',
        '/config/app.php',
        '/app/Models/User.php',
        '/phpinfo.php',
        '/info.php',
        '/_ignition/health-check',
        '/telescope',
        '/horizon',
        '/log-viewer',
        '/server-status',
        '/.ebextensions/01_app.config',
        '/.platform/hooks/predeploy/01_database.sh',
        '/../.env',
        '/%2e%2e/.env',
        '/public/../.env',
    ];

    /** The only committed files allowed directly in public/ (public/build/ is checked separately). */
    private const PUBLIC_FILES = [
        'public/.htaccess',
        'public/.well-known/security.txt',
        'public/apple-touch-icon.png',
        'public/favicon-16.png',
        'public/favicon-32.png',
        'public/favicon.ico',
        'public/favicon.svg',
        'public/icon-192.png',
        'public/icon-512.png',
        'public/index.php',
        'public/robots.txt',
        'public/site.webmanifest',
    ];

    public function test_every_sensitive_path_answers_not_found(): void
    {
        foreach (self::PATHS as $path) {
            $status = $this->get($path)->getStatusCode();

            $this->assertContains($status, [403, 404], "{$path} answered {$status}.");
        }
    }

    public function test_the_framework_file_routes_are_not_registered(): void
    {
        $uris = array_map(fn ($r) => $r->uri(), Route::getRoutes()->getRoutes());

        $this->assertNotContains('storage/{path}', $uris, 'Private files are never served or received over the web.');
        $this->put('/storage/example.txt', ['file' => 'fake'])->assertNotFound();
    }

    public function test_the_web_root_is_the_public_folder(): void
    {
        $config = implode("\n", array_map('file_get_contents', glob(base_path('.ebextensions/*.config'))));

        $this->assertMatchesRegularExpression('~^\s*document_root:\s*/public\s*$~m', $config);
        $this->assertSame(1, preg_match_all('~document_root:~', $config), 'Exactly one document_root setting.');
    }

    public function test_nginx_only_serves_real_files_in_public_and_sends_the_rest_to_laravel(): void
    {
        $nginx = '';
        foreach (glob(base_path('.platform/nginx/conf.d/elasticbeanstalk/*.conf')) as $file) {
            $nginx .= file_get_contents($file);
        }

        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $nginx);
        $this->assertDoesNotMatchRegularExpression('~\b(alias|root)\s~', $nginx, 'No second folder is served.');
        $this->assertDoesNotMatchRegularExpression('~autoindex\s+on~', $nginx, 'No folder listings.');
    }

    public function test_public_holds_only_the_listed_files(): void
    {
        $committed = $this->committedFiles('public');
        $outsideBuild = array_values(array_filter($committed, fn ($f) => ! str_starts_with($f, 'public/build/')));
        sort($outsideBuild);
        $expected = self::PUBLIC_FILES;
        sort($expected);

        $this->assertSame($expected, $outsideBuild, 'A new file in public/ can be downloaded by anyone: add it here only if that is intended.');

        foreach ($committed as $file) {
            if (str_starts_with($file, 'public/build/')) {
                $this->assertMatchesRegularExpression('~\.(js|css|woff2|json|svg|png)$~', $file, "{$file} is not a front-end file.");
            }
        }
    }

    public function test_public_storage_is_never_linked(): void
    {
        $this->assertNotContains('public/storage', $this->committedFiles('public'));

        $hooks = '';
        foreach (array_merge(glob(base_path('.platform/*/*/*.sh')), glob(base_path('.ebextensions/*.config')), glob(base_path('scripts/*.sh'))) as $file) {
            $hooks .= file_get_contents($file);
        }

        $this->assertStringNotContainsString('storage:link', $hooks, 'Nothing in storage/ is meant to be public.');
    }

    public function test_the_deploy_zip_refuses_secrets_backups_and_databases(): void
    {
        $script = file_get_contents(base_path('scripts/build-deploy-zip.sh'));

        preg_match("~forbidden=\"\\\$\\(grep -E '([^']+)'~", $script, $m);
        $this->assertNotEmpty($m, 'The zip script has a forbidden-files check.');
        $pattern = '~'.$m[1].'~';

        foreach (['.env', '.env.production', 'storage/oauth-private.key', 'cert.pem', 'storage/database.sqlite', 'backup.sql', 'db.dump', 'index.php.bak', 'deploy.zip', 'auth.json'] as $file) {
            $this->assertMatchesRegularExpression($pattern, $file, "The zip check must refuse {$file}.");
        }
        foreach (['app/Models/User.php', 'public/build/manifest.json', 'database/migrations/x.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression($pattern, $file, "{$file} must still ship.");
        }
    }

    /** @return list<string> */
    private function committedFiles(string $folder): array
    {
        $out = [];
        exec('git -C '.escapeshellarg(base_path()).' ls-files -- '.escapeshellarg($folder), $out, $code);
        $this->assertSame(0, $code, 'git ls-files failed.');

        return $out;
    }
}
