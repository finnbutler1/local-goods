<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * No page anyone can open signed out says TODO: a policy or a public page
 * states its rule or leaves the line out. Sweeps every parameterless GET
 * page, so a new public page is covered automatically.
 */
class NoTodoOnPublicPagesTest extends TestCase
{
    use RefreshDatabase;
    use SweepsPages;

    public function test_no_public_page_says_todo(): void
    {
        $this->seed(DatabaseSeeder::class);
        $found = [];

        $checked = $this->sweepPages(function (string $html, string $where) use (&$found) {
            if (preg_match('/\b(TODO|FIXME)\b/', $html, $m)) {
                $found[] = "{$where}: {$m[0]}";
            }
        }, roles: []);

        $this->assertGreaterThan(5, $checked);
        $this->assertContains('/privacy', $this->pages());
        $this->assertContains('/terms', $this->pages());
        $this->assertSame([], $found);
    }
}
