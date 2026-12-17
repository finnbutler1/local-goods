<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Email is switched on only in Beanstalk (ADR 0047 step 10): no deploy file,
 * workflow or seeder sets MAIL_MAILER, and the example and test settings
 * only ever name mailers that never deliver.
 */
class EmailDeployFilesTest extends TestCase
{
    public function test_no_deploy_file_or_seeder_sets_the_mailer(): void
    {
        $files = collect([
            ...File::allFiles(base_path('.ebextensions')),
            ...File::allFiles(base_path('.platform')),
            ...File::allFiles(base_path('scripts')),
            ...File::allFiles(base_path('database/seeders')),
        ])->merge(File::glob(base_path('.github/workflows/*')));

        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/MAIL_MAILER\s*[:=]\s*["\']?\w/', File::get((string) $file), (string) $file);
            $this->assertDoesNotMatchRegularExpression('/mail\.default/', File::get((string) $file), (string) $file);
        }
    }

    public function test_the_example_and_test_settings_never_send(): void
    {
        $this->assertMatchesRegularExpression('/^MAIL_MAILER=log$/m', File::get(base_path('.env.example')));
        $this->assertStringContainsString('<env name="MAIL_MAILER" value="array"/>', File::get(base_path('phpunit.xml')));
        $this->assertStringContainsString("env('MAIL_MAILER', 'log')", File::get(config_path('mail.php')));
    }

    public function test_ses_uses_the_instance_role_by_default(): void
    {
        $this->assertMatchesRegularExpression('/^AWS_ACCESS_KEY_ID=$/m', File::get(base_path('.env.example')));
        $this->assertMatchesRegularExpression('/^AWS_SECRET_ACCESS_KEY=$/m', File::get(base_path('.env.example')));
    }
}
