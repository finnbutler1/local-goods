<?php

namespace Tests\Feature;

use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\PayrollCorrection;
use App\Services\Payroll\PayrollFile;
use App\Services\Payroll\PayrollPeriod;
use App\Support\Money;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** Payroll & Tax for a large employer (ADR 0065): 1,000 people, a gift each month for a year, and corrections. */
class PayrollLargeEmployerTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    /** Rows straight into the tables: only the reading is tested here. */
    private function largeEmployer(int $people, int $months): void
    {
        $this->travelTo($this->dcTime('2026-12-31 12:00'));
        $id = $this->makePayrollEmployer('Large Example Employer')->id;
        foreach (array_chunk(range(1, $people), 200) as $some) {
            DB::table('employees')->insert(array_map(fn (int $n) => ['employer_id' => $id, 'display_name' => "Person {$n}", 'payroll_number' => $n % 3 ? sprintf('%05d', $n) : null,
                'created_at' => now(), 'updated_at' => now()], $some));
        }
        $ids = Employee::where('employer_id', $id)->orderBy('id')->pluck('id');
        foreach (range(1, $months) as $month) {
            foreach ($ids->chunk(100) as $some) {
                DB::table('credit_allocations')->insert($some->values()->map(fn (int $person, int $n) => ['employer_id' => $id, 'employee_id' => $person, 'amount_cents' => 5000, 'occasion' => 'monthly',
                    'tax_cover' => [null, 'employee', 'employer'][$n % 3], 'allocated_at' => $this->dcTime(sprintf('2026-%02d-01 10:00', $month)), 'created_at' => now(), 'updated_at' => now()])->all());
            }
        }
        $corrected = CreditAllocation::where('employer_id', $id)->orderBy('id')->pluck('id')->nth(7);
        foreach ($corrected->chunk(100) as $some) {
            DB::table('payroll_corrections')->insert($some->map(fn (int $gift) => ['employer_id' => $id, 'credit_allocation_id' => $gift, 'kind' => 'repaid', 'amount_cents' => 100, 'repaid_on' => '2026-12-30',
                'created_at' => $this->dcTime('2026-12-30 12:00')])->values()->all());
        }
        $this->actingAs($this->hr);
    }

    public function test_the_file_has_every_row_and_the_pages_show_some_at_a_time(): void
    {
        $this->largeEmployer(1000, 12);
        $year = ['from' => '2026-01-01', 'to' => '2026-12-31'];

        $lines = explode("\n", trim($this->get(route('employer.payroll.csv', $year))->assertOk()->streamedContent()));
        $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_slice($lines, 1));
        $gifts = array_values(array_filter($rows, fn (array $r) => $r[0] === 'Gift'));
        $this->assertCount(12000, $gifts);
        $this->assertCount(PayrollCorrection::count(), array_filter($rows, fn (array $r) => $r[0] === 'Correction'));
        $this->assertSame(1715, PayrollCorrection::count());
        $this->assertCount(12000, array_unique(array_column($gifts, 5)), 'Each gift once');
        $this->assertSame((int) CreditAllocation::where('employer_id', $this->employer->id)->sum('amount_cents'), array_sum(array_map(fn (array $r) => Money::toCents($r[8]), $gifts)));

        // Person by person: nobody's rows are in two places, even across the batches they are read in.
        $order = array_column($rows, 3);
        $changes = count(array_filter(array_keys($order), fn (int $i) => $i === 0 || $order[$i] !== $order[$i - 1]));
        $this->assertSame(1000, $changes);

        $page = $this->get(route('employer.payroll-tax', $year))->assertOk()->assertSee('1000 people')->assertSee('$600,000.00')->assertSee('333 people');
        $this->assertSame([50, 50], [substr_count($page->getContent(), 'data-gift>'), substr_count($page->getContent(), 'data-correction=')]);
        $last = $this->get(route('employer.payroll-tax', $year + ['page' => 240, 'corrections' => 35]))->assertOk();
        $this->assertSame([50, 15], [substr_count($last->getContent(), 'data-gift>'), substr_count($last->getContent(), 'data-correction=')]);
        $this->get(route('employer.payroll-tax', $year + ['page' => 999]))->assertOk()->assertDontSee('No credits were given');

        // Payroll numbers: pages too, and saving goes back to the person's own page.
        $this->assertSame(50, substr_count($this->get(route('employer.payroll-tax.numbers'))->assertOk()->getContent(), 'id="person-'));
        $person = Employee::where('employer_id', $this->employer->id)->orderByDesc('id')->firstOrFail();
        $to = $this->post(route('employer.payroll-tax.number.update', $person), ['payroll_number' => 'X-77'])->assertSessionHas('status')->headers->get('Location');
        $this->assertSame(route('employer.payroll-tax.numbers', ['page' => 20]).'#person-'.$person->id, $to);
        $this->get($to)->assertSee('X-77');
    }

    public function test_a_file_that_is_missing_a_row_is_never_sent(): void
    {
        $this->largeEmployer(5, 2);
        $period = PayrollPeriod::days($this->employer, '2026-01-01', '2026-12-31');
        $this->assertCount($period->countRows() + 1, explode("\n", trim(stream_get_contents(PayrollFile::write($period)))));

        // One more gift after the rows were counted, and before they are read.
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done) {
            if (! $done && str_contains($query->sql, 'count(*)') && str_contains($query->sql, 'payroll_corrections')) {
                $done = true;
                CreditAllocation::orderBy('id')->firstOrFail()->replicate()->save();
            }
        });
        $this->expectExceptionObject(new RuntimeException(PayrollFile::NOT_WHOLE));
        PayrollFile::write($period);
    }
}
