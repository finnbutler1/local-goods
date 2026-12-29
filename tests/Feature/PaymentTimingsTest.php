<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** How long paying at a counter takes (ADR 0059): what is written down, and payments:timings, which only reads. */
class PaymentTimingsTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private Employee $jordan;

    private Merchant $grind;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->jordan = Employee::orderBy('id')->firstOrFail();
        $this->grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
    }

    public function test_the_first_look_and_the_check_are_timed(): void
    {
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $codes = app(PayCodes::class);
        $code = $codes->issue($this->jordan, $this->grind, 850);
        $this->assertSame([null, null, null], [$code->fresh()->looked_up_at, $code->fresh()->looked_up_by, $code->fresh()->check_ms]);

        $codes->lookup($this->grind, $code->code, PayCode::BY_SCAN);
        $first = now();
        $this->travel(20)->seconds();
        $codes->lookup($this->grind, $code->code);
        $codes->confirm($code->fresh(), $this->grind);

        $code->refresh();
        $this->assertTrue($code->looked_up_at->equalTo($first), 'the first look only');
        $this->assertSame(PayCode::BY_SCAN, $code->looked_up_by);
        $this->assertIsInt($code->check_ms);
        // How the code was entered never reaches the AI.
        $this->assertDoesNotMatchRegularExpression('/\bscan|typed|looked|camera|check_ms|\bQR\b/i', $claude->calls[0]['user']);
    }

    public function test_a_wrong_code_writes_nothing(): void
    {
        $code = app(PayCodes::class)->issue($this->jordan, $this->grind, 850);
        try {
            app(PayCodes::class)->lookup($this->grind, $code->code === 'ZZZZZZ' ? 'YYYYYY' : 'ZZZZZZ', PayCode::BY_SCAN);
            $this->fail('A wrong code was accepted.');
        } catch (ValidationException) {
            $this->assertNull($code->fresh()->looked_up_at);
        }
    }

    public function test_the_report_counts_and_changes_nothing(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->assertSame(0, Artisan::call('payments:timings'));
        $this->assertStringContainsString('Payments made with a pay code: 0.', Artisan::output());

        // Checks of 2, 3 and 14 seconds.
        foreach ([[2, 'scan'], [3, 'scan'], [14, 'typed']] as [$seconds, $by]) {
            $code = app(PayCodes::class)->issue($this->jordan, $this->grind, 500);
            $paid = app(PayCodes::class)->confirm($code, $this->grind);
            DB::table('pay_codes')->where('id', $code->id)->update(['used_at' => '2026-10-24 16:00:10', 'looked_up_at' => '2026-10-24 16:00:06', 'looked_up_by' => $by, 'check_ms' => $seconds * 1000 + 500]);
            DB::table('redemptions')->where('id', $paid->id)->update(['created_at' => '2026-10-24 16:00:'.(10 + $seconds)]);
        }
        $before = DB::table('pay_codes')->get()->toJson().DB::table('redemptions')->get()->toJson();
        DB::enableQueryLog();

        $this->assertSame(0, Artisan::call('payments:timings'));

        $output = Artisan::output();
        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => ! str_starts_with(strtolower($q), 'select')));
        $this->assertSame($before, DB::table('pay_codes')->get()->toJson().DB::table('redemptions')->get()->toJson());
        $this->assertStringContainsString('Payments made with a pay code: 3.', $output);
        foreach ([
            '| The check (to about a second) | 3 | 3.0 | 14.0 | 14.0 | 1 |',
            '| Confirm, start to finish | 3 | 3.5 | 14.5 | 14.5 | 1 |',
            '| Code opened to saved, scanned | 2 | 6.5 | 7.0 | 7.0 | 0 |',
            '| Code opened to saved, typed | 1 | 18.0 | 18.0 | 18.0 | 1 |',
        ] as $row) {
            $this->assertStringContainsString($row, preg_replace('/ +/', ' ', $output));
        }
        foreach ([$this->jordan->display_name, $this->grind->name, '$'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
    }
}
