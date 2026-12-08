<?php

namespace Tests\Feature;

use App\Services\Sandbox\SandboxFiles;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesSandboxes;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Start over and Exit delete the sandbox, so both ask first (Confirmations),
 * on the server as well as in the dialog. The very first Start deletes
 * nothing and is never asked.
 */
class SandboxConfirmTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    private function liveFiles(): int
    {
        return count(glob($this->sandboxDir.'/sb-*.sqlite') ?: []);
    }

    public function test_the_first_start_is_not_asked(): void
    {
        $this->sandboxPost(route('sandbox.start'))->assertRedirect(route('sandbox.home'));
        $this->assertSame(1, $this->liveFiles());
    }

    public function test_start_over_asks_first_and_keeps_the_sandbox_until_confirmed(): void
    {
        $this->startSandbox();
        $id = $this->sandboxId();

        foreach ([[], ['confirmed' => Confirmations::EXIT_SANDBOX]] as $data) {
            $this->sandboxPost(route('sandbox.start'), $data)->assertOk()
                ->assertSee('data-confirm-page', false)
                ->assertSee('Start over with a fresh copy of the demo?')
                ->assertSee('value="'.Confirmations::START_SANDBOX_OVER.'"', false);
            $this->assertSame($id, $this->sandboxId(), 'Same sandbox');
            $this->assertTrue(app(SandboxFiles::class)->exists($id));
        }

        $this->sandboxPost(route('sandbox.start'), ['confirmed' => Confirmations::START_SANDBOX_OVER])->assertRedirect(route('sandbox.home'));
        $this->assertNotSame($id, $this->sandboxId());
        $this->assertFalse(app(SandboxFiles::class)->exists($id));
        $this->assertSame(1, $this->liveFiles());
    }

    public function test_exit_asks_first_and_deletes_only_once_confirmed(): void
    {
        $this->startSandbox();
        $id = $this->sandboxId();

        $this->sandboxPost(route('sandbox.exit'))->assertOk()
            ->assertSee('data-confirm-page', false)
            ->assertSee('Exit and delete this sandbox?');
        $this->assertTrue(app(SandboxFiles::class)->exists($id));

        $this->sandboxPost(route('sandbox.exit'), ['confirmed' => Confirmations::EXIT_SANDBOX])->assertRedirect(route('home'));
        $this->assertFalse(app(SandboxFiles::class)->exists($id));
    }

    public function test_the_sandbox_pages_carry_the_dialogs(): void
    {
        $this->startSandbox();
        $html = $this->sandboxGet(route('sandbox.home'))->assertOk()->getContent();

        $start = Confirmations::startSandboxOver();
        $exit = Confirmations::exitSandbox();
        foreach ([$start->dialogId(), $exit->dialogId().'-bar', $exit->dialogId().'-menu', $exit->dialogId().'-judges'] as $dialog) {
            $this->assertStringContainsString('data-confirm="'.$dialog.'"', $html);
            $this->assertStringContainsString('<dialog id="'.$dialog.'"', $html);
        }
        $this->assertSame([], AccessibilityAudit::problems($html));
    }
}
