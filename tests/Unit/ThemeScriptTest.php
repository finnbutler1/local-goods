<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * resources/js/theme-core.js (the theme choice: light, dark, "Match my
 * device"), run with node against a fake page, storage and device setting
 * (tests/js/theme-harness.mjs). The wiring is resources/js/theme.js; the real
 * browser check is tests/e2e/theme.spec.mjs.
 */
class ThemeScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../resources/js/theme-core.js';

    private const HARNESS = __DIR__.'/../js/theme-harness.mjs';

    /** @return list<array<string, mixed>> */
    private function play(array $scenario): array
    {
        exec('command -v node', $found, $missing);
        if ($missing !== 0) {
            $this->markTestSkipped('node is not installed.');
        }

        exec('node '.escapeshellarg(self::HARNESS).' '.escapeshellarg(self::SCRIPT).' '.escapeshellarg(json_encode($scenario)).' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));

        return json_decode(implode("\n", $out), true);
    }

    public function test_a_new_visitor_matches_the_device(): void
    {
        foreach ([null, '', 'system', 'purple', '1'] as $saved) {
            $start = $this->play(['saved' => $saved])[0];
            $this->assertSame('system', $start['choice'], var_export($saved, true));
            $this->assertNull($start['dataTheme'], 'system must leave data-theme off so CSS follows the device');
            $this->assertSame('system', $start['themeChoice']);
        }
    }

    public function test_saved_light_and_dark_from_before_still_work(): void
    {
        $light = $this->play(['saved' => 'light', 'systemDark' => true])[0];
        $this->assertSame(['light', 'light', 'light'], [$light['choice'], $light['resolved'], $light['dataTheme']]);
        $this->assertSame(['#ede8da', '#ede8da'], $light['bar']);

        $dark = $this->play(['saved' => 'dark', 'systemDark' => false])[0];
        $this->assertSame(['dark', 'dark', 'dark'], [$dark['choice'], $dark['resolved'], $dark['dataTheme']]);
        $this->assertSame(['#0e1621', '#0e1621'], $dark['bar']);
    }

    public function test_picking_each_choice_saves_it_and_changes_the_page(): void
    {
        $run = $this->play(['systemDark' => true, 'steps' => [['set' => 'light'], ['set' => 'dark'], ['set' => 'system']]]);

        $this->assertSame(['light', 'light'], [$run[1]['stored'], $run[1]['dataTheme']]);
        $this->assertSame(['dark', 'dark'], [$run[2]['stored'], $run[2]['dataTheme']]);
        $this->assertSame(['system', null, 'dark'], [$run[3]['stored'], $run[3]['dataTheme'], $run[3]['resolved']]);
        $this->assertSame(['#ede8da', '#0e1621'], $run[3]['bar'], 'The browser bar gets its two device-following colours back.');
    }

    public function test_match_my_device_follows_the_device_while_open_but_a_choice_does_not(): void
    {
        $run = $this->play(['systemDark' => false, 'steps' => [['device' => 'dark'], ['device' => 'light'], ['set' => 'light'], ['device' => 'dark']]]);

        $this->assertSame('light', $run[0]['resolved']);
        $this->assertSame('dark', $run[1]['resolved']);
        $this->assertGreaterThan($run[0]['notified'], $run[1]['notified'], 'The page is told when the device changes.');
        $this->assertSame('light', $run[2]['resolved']);
        $notified = $run[4]['notified'];
        $this->assertSame($run[3]['notified'], $notified, 'A device change is ignored once a choice is made.');
        $this->assertSame('light', $run[4]['resolved']);
    }

    public function test_blocked_storage_falls_back_to_system_without_errors(): void
    {
        $run = $this->play(['storage' => 'throws', 'systemDark' => true, 'steps' => [['set' => 'light']]]);

        $this->assertSame('system', $run[0]['choice']);
        $this->assertSame('dark', $run[0]['resolved']);
        $this->assertSame(['light', 'light', null], [$run[1]['choice'], $run[1]['dataTheme'], $run[1]['stored']], 'The choice lasts for this page even if it cannot be saved.');
    }

    public function test_another_tab_changing_it_is_picked_up(): void
    {
        $run = $this->play(['saved' => 'light', 'steps' => [['saved' => 'dark'], ['sync' => true]]]);

        $this->assertSame('dark', $run[2]['choice']);
        $this->assertSame('dark', $run[2]['dataTheme']);
    }
}
