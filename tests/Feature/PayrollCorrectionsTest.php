<?php

namespace Tests\Feature;

use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\PayrollCorrection;
use App\Services\Payroll\GiftTax;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollPeriod;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SubmitsRealForms;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** What HR records for payroll after a gift (ADR 0065): new rows only, dated when recorded, and no credits move. */
class PayrollCorrectionsTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase, SubmitsRealForms;

    private CreditAllocation $gift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dcTime('2026-11-10 12:00'));
        $this->makePayrollEmployer();
        $this->gift = $this->gift($this->person('Ana Example'));
    }

    private function corrections(): PayrollCorrections
    {
        return app(PayrollCorrections::class);
    }

    private function tax(): GiftTax
    {
        return GiftTax::for($this->gift->fresh());
    }

    private function assertRefused(string $why, callable $do): void
    {
        $before = PayrollCorrection::count();
        try {
            $do();
            $this->fail('It was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($why, $e->getMessage());
        }
        $this->assertSame($before, PayrollCorrection::count());
    }

    /** @return list<list<string>> */
    private function file(string $from, string $to): array
    {
        return iterator_to_array(PayrollPeriod::days($this->employer, $from, $to)->rows(), false);
    }

    public function test_cancelling_adds_a_row_and_never_touches_the_original(): void
    {
        $repaid = $this->corrections()->repaid($this->employer, $this->gift, 2000, '2026-11-10', $this->hr);
        $original = $repaid->fresh()->getAttributes();
        $november = $this->file('2026-11-01', '2026-11-30');

        $this->travelTo($this->dcTime('2026-12-03 09:00'));
        $cancel = $this->corrections()->cancel($this->employer, $repaid, $this->hr);

        $this->assertSame([PayrollCorrectionKind::Cancelled, $repaid->id, '2026-12-03'], [$cancel->kind, $cancel->cancels_id, $cancel->recordedOn()->format('Y-m-d')]);
        $this->assertSame($original, $repaid->fresh()->getAttributes());
        $this->assertSame(0, $this->tax()->repaidCents());
        $this->assertSame($november, $this->file('2026-11-01', '2026-11-30'), 'A file already handed over stays the same');
        $december = $this->file('2026-12-01', '2026-12-31');
        $this->assertSame(['Correction', '-20.00'], [$december[0][0], $december[0][13]]);
        $this->assertStringContainsString('Cancels the correction recorded on 2026-11-10 (repaid outside Local Goods)', $december[0][11]);
    }

    public function test_a_correction_is_cancelled_once_and_a_cancellation_never(): void
    {
        $mistake = $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr);
        $cancel = $this->corrections()->cancel($this->employer, $mistake, $this->hr);

        $this->assertRefused(PayrollCorrections::CANT_CANCEL, fn () => $this->corrections()->cancel($this->employer, $mistake, $this->hr));
        $this->assertRefused(PayrollCorrections::CANT_CANCEL, fn () => $this->corrections()->cancel($this->employer, $cancel, $this->hr));
    }

    public function test_a_mistake_can_be_marked_again_after_it_was_cancelled_but_not_before(): void
    {
        $first = $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr);
        $this->assertRefused(PayrollCorrections::ALREADY_A_MISTAKE, fn () => $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr));
        $this->corrections()->cancel($this->employer, $first, $this->hr);
        $this->assertFalse($this->tax()->isMistake());

        $second = $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr);
        $this->assertSame(["mistake:{$this->gift->id}:1", "mistake:{$this->gift->id}:2"], [$first->once_ref, $second->once_ref]);
        $this->assertTrue($this->tax()->isMistake());
    }

    public function test_repayments_that_count_never_add_up_to_more_than_the_gift(): void
    {
        $first = $this->corrections()->repaid($this->employer, $this->gift, 3000, '2026-11-10', $this->hr);
        $this->assertRefused(PayrollCorrections::tooMuch(2000), fn () => $this->corrections()->repaid($this->employer, $this->gift, 2001, '2026-11-10', $this->hr));
        $this->corrections()->repaid($this->employer, $this->gift, 2000, '2026-11-10', $this->hr);
        $this->assertRefused(PayrollCorrections::NOTHING_LEFT, fn () => $this->corrections()->repaid($this->employer, $this->gift, 1, '2026-11-10', $this->hr));

        // Only what isn't cancelled counts.
        $this->corrections()->cancel($this->employer, $first, $this->hr);
        $this->assertRefused(PayrollCorrections::tooMuch(3000), fn () => $this->corrections()->repaid($this->employer, $this->gift, 3001, '2026-11-10', $this->hr));
        $this->corrections()->repaid($this->employer, $this->gift, 3000, '2026-11-10', $this->hr);
        $this->assertSame(5000, $this->tax()->repaidCents());
    }

    public function test_a_change_starts_from_the_choice_as_it_is_now(): void
    {
        $this->assertRefused(PayrollCorrections::SAME, fn () => $this->corrections()->changeCover($this->employer, $this->gift, TaxCover::Employee, $this->hr));
        $one = $this->corrections()->changeCover($this->employer, $this->gift, TaxCover::Employer, $this->hr);
        $two = $this->corrections()->changeCover($this->employer, $this->gift, TaxCover::Employee, $this->hr);
        $this->assertSame([TaxCover::Employee, TaxCover::Employer, TaxCover::Employer, TaxCover::Employee], [$one->old_cover, $one->new_cover, $two->old_cover, $two->new_cover]);

        // The newest change first; then the one before counts again.
        $this->assertRefused(PayrollCorrections::CANT_CANCEL, fn () => $this->corrections()->cancel($this->employer, $one, $this->hr));
        $this->corrections()->cancel($this->employer, $two, $this->hr);
        $this->assertSame(TaxCover::Employer, $this->tax()->cover());
        $this->corrections()->cancel($this->employer, $one, $this->hr);
        $this->assertSame(TaxCover::Employee, $this->tax()->cover());
        $this->assertSame(TaxCover::Employee, $this->gift->fresh()->tax_cover, 'The gift itself never changes');
    }

    public function test_a_choice_can_be_recorded_for_an_older_gift(): void
    {
        $this->gift = $this->gift($this->person('Ben Example'), cover: null);
        $this->actingAs($this->hr)->get(route('employer.payroll-tax.gift', $this->gift))->assertOk()->assertSee('Choose who covers the tax')->assertSee('not recorded');

        $change = $this->corrections()->changeCover($this->employer, $this->gift, TaxCover::Employer, $this->hr);
        $this->assertSame([null, TaxCover::Employer], [$change->old_cover, $this->tax()->cover()]);
        $this->assertSame('Who covers the tax changed: Not recorded to Employer (gross-up)', PayrollPeriod::detail($change));

        $this->corrections()->cancel($this->employer, $change, $this->hr);
        $this->assertNull($this->tax()->cover());
    }

    public function test_a_gift_late_on_december_31_belongs_to_that_year_in_dc(): void
    {
        $this->travelTo($this->dcTime('2026-12-31 23:30'));   // already January 1 in UTC
        $this->gift = $this->gift($this->person('Cy Example'));
        $this->assertSame('2027-01-01', $this->gift->allocated_at->utc()->format('Y-m-d'));
        $this->assertSame('2026-12-31', $this->file('2026-12-31', '2026-12-31')[0][4]);
        $this->assertSame([], $this->file('2027-01-01', '2027-01-01'));

        $same = $this->corrections()->repaid($this->employer, $this->gift, 1000, '2026-12-31', $this->hr);
        $this->travelTo($this->dcTime('2027-01-01 00:10'));
        $later = $this->corrections()->repaid($this->employer, $this->gift, 1000, '2027-01-01', $this->hr);

        $this->assertSame([true, false], [$this->tax()->sameYear($same), $this->tax()->sameYear($later)]);
        $this->assertStringContainsString('Repaid in the same year as the gift.', $this->file('2026-12-31', '2026-12-31')[1][11]);
        $this->assertStringContainsString('Repaid in a later year than the gift.', $this->file('2027-01-01', '2027-01-01')[0][11]);
        // The day before the gift, in DC, and tomorrow, are refused.
        foreach (['2026-12-30', '2027-01-02', '2027-02-30', 'soon'] as $day) {
            $this->assertRefused(PayrollCorrections::BAD_DAY, fn () => $this->corrections()->repaid($this->employer, $this->gift, 100, $day, $this->hr));
        }
    }

    public function test_the_forms_work_a_double_click_records_one_and_no_credits_move(): void
    {
        $ledger = [CreditLedgerEntry::count(), $this->employer->balanceCents()];
        $page = route('employer.payroll-tax.gift', $this->gift);
        $to = route('employer.payroll-tax.corrections.store', $this->gift);
        $this->actingAs($this->hr);

        $form = ['repaid_amount' => '20.00', 'repaid_on' => '2026-11-10'] + $this->formOn($page, $to, ['kind' => 'repaid']);
        foreach (['', ' You had already sent this, so nothing more was done.'] as $again) {
            $this->post($to, $form)->assertRedirect($page)->assertSessionHas('status', 'Recorded: repaid outside Local Goods. It is in the payroll file for November 10, 2026. No credits moved.'.$again);
        }
        $this->assertSame(1, PayrollCorrection::count());
        $this->post($to, ['repaid_amount' => '30.01', 'repaid_on' => '2026-11-10'] + $this->formOn($page, $to, ['kind' => 'repaid']))
            ->assertSessionHasErrors(['repaid_amount' => PayrollCorrections::tooMuch(3000)], errorBag: 'repaid');
        $this->post($to, ['new_cover' => 'employer'] + $this->formOn($page, $to, ['kind' => 'cover_changed']))->assertSessionHas('status');
        $this->post($to, $this->formOn($page, $to, ['kind' => 'given_by_mistake']))->assertSessionHas('status');
        $this->assertSame([3, 3000, TaxCover::Employer, true], [PayrollCorrection::count(), $this->tax()->leftToRepayCents(), $this->tax()->cover(), $this->tax()->isMistake()]);
        $this->post($to, ['kind' => 'cancelled'])->assertSessionHasErrors('kind');

        // Cancelling asks first, and pressing twice shows the first outcome.
        $cancel = route('employer.payroll-tax.corrections.cancel', PayrollCorrection::orderBy('id')->firstOrFail());
        $this->post($cancel)->assertSee('Cancel this correction?');
        $this->assertSame(3, PayrollCorrection::count());
        foreach (range(1, 2) as $_) {
            $this->post($cancel, ['confirmed' => Confirmations::CANCEL_PAYROLL_CORRECTION])->assertRedirect($page)->assertSessionHas('status')->assertSessionMissing('error');
        }
        $this->assertSame([4, 5000], [PayrollCorrection::count(), $this->tax()->leftToRepayCents()]);
        $this->assertSame($ledger, [CreditLedgerEntry::count(), $this->employer->balanceCents()]);
        $this->get($page)->assertOk()->assertSee('Counts')->assertSee('Cancelled');
    }

    /** The sweep of every page skips the ones about one record. */
    public function test_the_gift_and_number_pages_pass_the_accessibility_audit_with_and_without_errors(): void
    {
        $row = $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr);
        $page = route('employer.payroll-tax.gift', $this->gift);
        $number = route('employer.payroll-tax.number', $this->gift->employee);
        $this->actingAs($this->hr);
        $audit = function (string $where, string $html): void {
            $this->assertSame([], AccessibilityAudit::problems($html), $where);
        };
        $audit('gift', $this->get($page)->assertOk()->getContent());
        $audit('number', $this->get($number)->assertOk()->getContent());
        $audit('numbers', $this->get(route('employer.payroll-tax.numbers'))->assertOk()->getContent());
        $store = route('employer.payroll-tax.corrections.store', $this->gift);
        $audit('bad repayment', $this->from($page)->followingRedirects()->post($store, ['kind' => 'repaid', 'repaid_amount' => 'x'])->getContent());
        $audit('no choice', $this->from($page)->followingRedirects()->post($store, ['kind' => 'cover_changed'])->getContent());
        $audit('bad number', $this->from($number)->followingRedirects()->post(route('employer.payroll-tax.number.update', $this->gift->employee), ['payroll_number' => '='])->getContent());
        $audit('cancel, asked', $this->post(route('employer.payroll-tax.corrections.cancel', $row))->getContent());
        $audit('bad rate', $this->from(route('employer.payroll-tax'))->followingRedirects()->post(route('employer.payroll-tax.rates'), ['other_employer' => 'x'])->getContent());
        $audit('no choice, giving', $this->from(route('employer.dashboard'))->followingRedirects()->post(route('employer.allocations.store'), ['mode' => 'individual', 'occasion' => 'recognition', 'amount' => '5', 'employee_id' => $this->gift->employee_id])->getContent());
    }

    public function test_another_employers_gift_or_correction_is_not_found_and_rows_are_never_edited(): void
    {
        $row = $this->corrections()->givenByMistake($this->employer, $this->gift, $this->hr);
        $gift = $this->gift;
        $mine = $this->employer;
        $this->makePayrollEmployer('Second Example Employer');
        $this->actingAs($this->hr);
        $this->get(route('employer.payroll-tax.gift', $gift))->assertNotFound();
        $this->post(route('employer.payroll-tax.corrections.store', $gift), ['kind' => 'given_by_mistake'])->assertNotFound();
        $this->post(route('employer.payroll-tax.corrections.cancel', $row), ['confirmed' => Confirmations::CANCEL_PAYROLL_CORRECTION])->assertNotFound();
        $this->assertRefused(PayrollCorrections::NOT_FOUND, fn () => $this->corrections()->givenByMistake($this->employer, $gift, $this->hr));
        $this->assertNotSame($mine->id, $this->employer->id);

        foreach ([fn () => $row->update(['amount_cents' => 1]), fn () => $row->delete()] as $change) {
            try {
                $change();
                $this->fail('A correction was changed');
            } catch (LogicException) {
                $this->assertSame(1, PayrollCorrection::count());
            }
        }
    }
}
