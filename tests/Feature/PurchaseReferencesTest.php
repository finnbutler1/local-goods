<?php

namespace Tests\Feature;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\CreditLedger;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** One reference per purchase (ADR 0052), and purchases:check-references, which only reads. */
class PurchaseReferencesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    private Employer $employer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::orderBy('id')->firstOrFail();
    }

    public function test_purchases_are_numbered_one_after_another(): void
    {
        $made = array_map(fn () => app(CreditLedger::class)->requestPurchase($this->employer, 1000)->reference, range(1, 3));

        $this->assertSame(['MPG-20261024-1', 'MPG-20261024-2', 'MPG-20261024-3'], $made);
    }

    public function test_the_check_finds_a_shared_reference_and_writes_nothing(): void
    {
        $this->artisan('purchases:check-references')->expectsOutputToContain('No employer has two purchases with the same reference.')->assertExitCode(0);

        $ledger = app(CreditLedger::class);
        $one = $ledger->requestPurchase($this->employer, 1000, 'MPG-EXAMPLE-7');
        $two = $ledger->requestPurchase($this->employer, 2000, 'MPG-EXAMPLE-7');
        $before = CreditPurchase::orderBy('id')->get()->toArray();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });

        $this->artisan('purchases:check-references')
            ->expectsOutputToContain('Purchases that share a reference with another purchase of the same employer: 2.')
            ->expectsOutputToContain('#'.$one->id)->expectsOutputToContain('#'.$two->id)
            ->expectsOutputToContain('Read-only: nothing was changed.')->assertExitCode(1);

        $this->assertSame([[], $before], [$writes, CreditPurchase::orderBy('id')->get()->toArray()]);
    }

    public function test_two_employers_sharing_one_is_not_a_fault(): void
    {
        $other = Employer::create(['name' => 'Example Employer', 'district_id' => $this->employer->district_id, 'monthly_allowance_cents' => 0]);
        foreach ([$this->employer, $other] as $employer) {
            app(CreditLedger::class)->requestPurchase($employer, 1000, 'EXAMPLE-1');
        }

        $this->artisan('purchases:check-references')->expectsOutputToContain('References used by more than one employer: 1. That is not a fault.')->assertExitCode(0);
    }
}
