<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards scripts/build-deploy-zip.sh. A deploy.zip that carried public/hot
 * made the live site load with no CSS, because Laravel pointed every page at
 * the Vite dev server on 127.0.0.1:5173.
 */
class DeployZipScriptTest extends TestCase
{
    private function script(): string
    {
        return file_get_contents(__DIR__.'/../../scripts/build-deploy-zip.sh');
    }

    public function test_script_zips_the_commit_and_never_the_working_folder(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('git archive --format=zip -o deploy.zip "$commit"', $script);
        $this->assertDoesNotMatchRegularExpression('/zip -r\b/', $script);
        $this->assertStringContainsString('public/hot', $script, 'The finished zip is checked for public/hot too.');
    }

    public function test_script_checks_a_clean_build_manifest_and_fonts(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('(cd "$work/src" && npm run build)', $script);
        $this->assertStringContainsString('public/build/manifest.json is missing', $script);
        $this->assertStringContainsString('self-hosted font $font.woff2 is not in the build', $script);
        $this->assertDoesNotMatchRegularExpression('/^\s*rm -rf public\/build\s*$/m', $script, 'The working folder is never rebuilt.');
    }

    public function test_script_requires_the_latin_file_of_every_font_the_site_imports(): void
    {
        $script = $this->script();
        preg_match_all("#@import '@fontsource-variable/([a-z0-9-]+)/wght\.css';#", file_get_contents(__DIR__.'/../../resources/css/app.css'), $m);

        $this->assertSame(['public-sans', 'overpass-mono'], $m[1], 'The fonts in app.css changed: update the deploy check too.');
        preg_match('/foreach \(\[([^\]]*)\] as \$font\)/', $script, $list);
        foreach ($m[1] as $font) {
            $this->assertStringContainsString("\"{$font}-latin-wght-normal\"", $list[1] ?? '', "The deploy check must require {$font}'s latin file.");
        }
        foreach (['fraunces', 'atkinson-hyperlegible-next', '"overpass-latin-wght-normal"'] as $retired) {
            $this->assertStringNotContainsString($retired, $script, "{$retired} was replaced in ADR 0038.");
        }
    }
}
