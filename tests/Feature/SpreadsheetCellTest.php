<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Support\SpreadsheetCell;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * No CSV export can make a spreadsheet run a formula (ADR 0050, item 4).
 *
 * Names and item names are set to formulas, then each export is downloaded:
 * no cell may start with = + @ a tab or a return, and a cell starting with -
 * must be a plain number. Every fputcsv of rows in app/ goes through
 * SpreadsheetCell::safe, so a new export can't forget.
 */
class SpreadsheetCellTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate;

    private const FORMULA = '=HYPERLINK("https://example.test","fake")';

    private const AT_FORMULA = '@SUM(1+1)';

    public function test_a_cell_that_would_run_as_a_formula_becomes_text(): void
    {
        foreach (['=1+1', '+1', '-1+1', '-A1', '@SUM(A1)', "\t=1", "\r=1", "\n=1", ' =1+1', "\u{FEFF}=1", "\u{00A0}@SUM(A1)", '＝1+1', '＠SUM(A1)', "=1\xFF"] as $value) {
            $this->assertSame("'".$value, SpreadsheetCell::safe($value), json_encode($value));
        }
        foreach (['-4.13', '-4', '12.50', 'Latte', '1× Latte', '', 'J.R.', '00123', ' Latte', 'Ａ1', 'A-1'] as $value) {
            $this->assertSame($value, SpreadsheetCell::safe($value), json_encode($value));
        }
        $this->assertSame('-4.13', SpreadsheetCell::safe(-4.13));
        $this->assertSame('', SpreadsheetCell::safe(null));
    }

    public function test_every_export_writes_its_rows_through_the_safe_cell(): void
    {
        $found = 0;
        // Exports are web downloads; console commands write the eligibility data files, which are not opened as spreadsheets here.
        foreach (Finder::create()->files()->in(app_path('Http'))->name('*.php') as $file) {
            preg_match_all('~fputcsv\(\$\w+,\s*([^;]+?),\s*escape~', $file->getContents(), $m);
            foreach ($m[1] as $cells) {
                $found++;
                if (str_contains($cells, 'HEADERS')) {
                    continue;
                }
                $this->assertStringContainsString('SpreadsheetCell::safe', $cells, "{$file->getRelativePathname()}: {$cells}");
            }
        }

        $this->assertGreaterThanOrEqual(7, $found, 'The four exports were found.');
    }

    public function test_no_export_hands_a_spreadsheet_a_formula(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        DB::table('employees')->update(['display_name' => self::FORMULA]);
        DB::table('redemption_items')->update(['name' => self::AT_FORMULA]);

        $payroll = $this->cells($this->actingAs($this->signIn(Role::EmployerAdmin))->get('/employer/payroll.csv?from=2026-01-01&to=2026-12-31'), 'payroll');
        $this->flushSession();
        $merchant = $this->cells($this->actingAs($this->signIn(Role::Merchant))->get('/merchant/redemptions.csv'), 'merchant');
        $this->flushSession();
        $impact = $this->cells($this->actingAs($this->signIn(Role::BidAdmin))->get('/bid-admin/impact.csv'), 'impact');
        $this->flushSession();
        $model = $this->cells($this->actingAs($this->signIn(Role::PlatformAdmin))->get('/business-model.csv'), 'business model');

        foreach (['payroll' => $payroll, 'merchant' => $merchant, 'impact' => $impact, 'business model' => $model] as $export => $cells) {
            $this->assertNotSame([], $cells, "{$export} is empty");
            foreach ($cells as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', $cell, "{$export}: {$cell}");
                if (str_starts_with($cell, '-')) {
                    $this->assertMatchesRegularExpression('/^-\d+(\.\d+)?$/', $cell, "{$export}: {$cell}");
                }
            }
        }

        // The formula item names were in the merchant's file, as text: the check had something to catch.
        // (Payroll names employees by initials and number only, so no typed text reaches it.)
        $this->assertTrue((bool) array_filter($merchant, fn ($c) => str_contains($c, self::AT_FORMULA)));
    }

    /** @return list<string> every cell of the CSV, header row included */
    private function cells(TestResponse $response, string $export): array
    {
        $this->assertSame(200, $response->getStatusCode(), "{$export} answered {$response->getStatusCode()}");
        $rows = array_map(str_getcsv(...), array_values(array_filter(explode("\n", $response->streamedContent()))));

        return array_merge(...$rows);
    }
}
