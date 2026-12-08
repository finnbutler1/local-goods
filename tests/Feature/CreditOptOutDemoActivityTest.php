<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Models\CreditAllocation;
use App\Models\DemoActivityAction;
use App\Models\Employee;
use App\Models\User;
use App\Services\CreditOptOut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\RunsDemoActivity;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * The live demo activity generator (ADR 0032) gives monthly allowances and
 * recognition awards through CreditLedger. It leaves out anyone who chose to
 * stop receiving credits (ADR 0046), so one opt-out never fails a batch and
 * never stops the day.
 */
class CreditOptOutDemoActivityTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use RunsDemoActivity;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDemoActivity();
    }

    public function test_allowances_and_awards_leave_out_opted_out_employees_and_the_day_carries_on(): void
    {
        $optedOut = Employee::orderBy('id')->skip(1)->take(3)->get();
        $by = User::orderBy('id')->firstOrFail();
        foreach ($optedOut as $employee) {
            app(CreditOptOut::class)->stop($employee, $by);
        }

        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            $this->runDay($date);
        }

        $november = CreditAllocation::where('allocated_at', '>=', '2026-11-01');
        $this->assertSame(Employee::count() - 3, (clone $november)->where('occasion', Occasion::Monthly->value)->count());
        $this->assertSame(0, (clone $november)->whereIn('employee_id', $optedOut->pluck('id'))->count());
        $this->assertSame([], DemoActivityAction::where('status', DemoActivityAction::STATUS_FAILED)->pluck('error', 'slot')->all());
        $this->assertLedgerInvariant();
    }
}
