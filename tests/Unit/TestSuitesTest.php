<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Tests that rebuild the database run together, last (ADR 0054). Every test file is in exactly
 * one suite of phpunit.xml: a file in none would never run, and nothing else would say so.
 */
class TestSuitesTest extends TestCase
{
    public function test_every_test_file_is_in_exactly_one_suite_and_the_rebuilding_ones_are_last(): void
    {
        $root = dirname(__DIR__, 2);
        $suites = [];
        foreach (simplexml_load_file($root.'/phpunit.xml')->testsuites->testsuite as $suite) {
            $files = array_map('strval', iterator_to_array($suite->file, false));
            foreach ($suite->directory as $directory) {
                foreach ((new Finder)->files()->in($root.'/'.$directory)->name('*Test.php') as $file) {
                    $files[] = $directory.'/'.str_replace('\\', '/', $file->getRelativePathname());
                }
            }
            $suites[(string) $suite['name']] = array_values(array_diff($files, array_map('strval', iterator_to_array($suite->exclude, false))));
        }
        $this->assertSame(['Unit', 'Feature', 'OwnDatabase'], array_keys($suites));

        $all = $rebuild = [];
        foreach ((new Finder)->files()->in($root.'/tests')->name('*Test.php') as $file) {
            $all[] = $path = 'tests/'.str_replace('\\', '/', $file->getRelativePathname());
            if (preg_match('/^\s+use [^;]*\bDatabaseMigrations\b/m', $file->getContents())) {
                $rebuild[] = $path;
            }
        }

        $listed = array_merge(...array_values($suites));
        $this->assertSame([], array_diff_assoc($listed, array_unique($listed)), 'In two suites.');
        $this->assertEqualsCanonicalizing($all, $listed, 'A test file is in no suite of phpunit.xml.');
        $this->assertEqualsCanonicalizing($rebuild, $suites['OwnDatabase'], 'A test that uses DatabaseMigrations belongs in OwnDatabase, and only those do (phpunit.xml).');
    }
}
