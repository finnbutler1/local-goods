<?php

namespace Tests\Feature;

use App\Enums\TaxCover;
use App\Models\CreditLedgerEntry;
use App\Models\Merchant;
use App\Services\Ai\ClaudeClient;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollNumbers;
use App\Services\RedemptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** Payroll and spending never meet (ADR 0065): the AI reads nothing about payroll, and nothing about payroll reads spending. */
class FraudInputPayrollTaxTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    public function test_the_ai_reads_exactly_the_same_with_and_without_payroll_records(): void
    {
        $this->travelTo($this->dcTime('2026-10-20 12:00'));
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $shop = Merchant::create(['name' => 'Example Shop', 'category' => 'cafe', 'address' => '1 Test St NW', ...$this->inTheDistrict()]);
        $this->makePayrollEmployer();
        $gift = $this->gift($ana = $this->person('Ana Example'), 10000, null);
        $last = CreditLedgerEntry::max('id');
        $plain = app(RedemptionService::class)->redeem($ana->fresh(), $shop, 850);

        DB::table('merchant_payouts')->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $last)->delete();
        DB::table('redemptions')->delete();
        app(PayrollNumbers::class)->set($this->employer, $ana, 'ZQ-777', $this->hr);
        app(PayrollCorrections::class)->changeCover($this->employer, $gift, TaxCover::Employer, $this->hr);
        app(PayrollCorrections::class)->givenByMistake($this->employer, $gift, $this->hr);
        $with = app(RedemptionService::class)->redeem($ana->fresh(), $shop, 850);

        $this->assertCount(2, $claude->calls);
        $this->assertSame([$claude->calls[0]['system'], $claude->calls[0]['user'], $plain->signals], [$claude->calls[1]['system'], $claude->calls[1]['user'], $with->signals]);
        $this->assertStringNotContainsString('ZQ-777', $claude->calls[1]['user']);
    }

    public function test_nothing_about_payroll_reads_a_payment_a_balance_or_returned_credit(): void
    {
        $files = [...iterator_to_array(Finder::create()->files()->in(app_path('Services/Payroll'))->name('*.php'), false),
            ...iterator_to_array(Finder::create()->files()->in(app_path('Http/Controllers/Employer'))->name('Payroll*.php'), false),
            ...iterator_to_array(Finder::create()->files()->in(resource_path('views/employer'))->name('payroll*.php'), false),
            ...iterator_to_array(Finder::create()->files()->in(app_path('Support'))->name('PayrollTax.php'), false)];
        $this->assertGreaterThan(11, count($files));
        foreach ($files as $file) {
            // Without comments: they say what a file must not read.
            $code = preg_replace(['~/\*.*?\*/~s', '~\{\{--.*?--\}\}~s', '~(?<!:)//.*~'], '', $file->getContents());
            $this->assertDoesNotMatchRegularExpression('/Redemption|redemptions|LedgerEntry|ledgerEntries|balanceCents|readyCents|Measures|EmployerSpending|ReturnedCredit|SmallGroups|->group\b|employee_group/', $code, $file->getFilename());
        }
    }
}
