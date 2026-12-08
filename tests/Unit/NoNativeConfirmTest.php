<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The browser's confirm() can't be styled, read well by screen readers or
 * checked on the server. Every "are you sure?" uses <x-confirm> and
 * App\Support\Confirmations instead. Matches confirm( and window.confirm(,
 * not PHP calls like $codes->confirm(.
 */
class NoNativeConfirmTest extends TestCase
{
    private const PATTERN = '/(?<![\w$>:-])confirm\s*\(/';

    public function test_no_view_or_script_calls_the_browsers_confirm(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (['resources/views', 'resources/js'] as $dir) {
            foreach (Finder::create()->files()->in("{$root}/{$dir}") as $file) {
                foreach (preg_split('/\R/', $file->getContents()) as $n => $line) {
                    if (preg_match(self::PATTERN, $line)) {
                        $found[] = "{$dir}/{$file->getRelativePathname()}:".($n + 1);
                    }
                }
            }
        }

        $this->assertSame([], $found, 'Use <x-confirm> (App\Support\Confirmations), not confirm()');
    }

    public function test_the_pattern_catches_what_it_should(): void
    {
        foreach (['onsubmit="return confirm(\'Sure?\')"', 'if (window.confirm("Sure?"))', 'confirm ("x")'] as $caught) {
            $this->assertMatchesRegularExpression(self::PATTERN, $caught);
        }
        foreach (['$codes->confirm($code)', 'PayCodes::confirm(', 'data-confirm="x"', 'two-factor.confirm', 'onConfirm()'] as $allowed) {
            $this->assertDoesNotMatchRegularExpression(self::PATTERN, $allowed);
        }
    }
}
