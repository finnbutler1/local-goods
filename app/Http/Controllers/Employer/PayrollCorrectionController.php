<?php

namespace App\Http\Controllers\Employer;

use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Http\Controllers\Controller;
use App\Models\CreditAllocation;
use App\Models\Employer;
use App\Models\PayrollCorrection;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Payroll\GiftTax;
use App\Services\Payroll\PayrollCorrections;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One gift and what payroll should know about it since (ADR 0065). Fixed
 * choices, an amount and a day: there is nowhere to type a note. Another
 * employer's gift or correction is a 404.
 */
class PayrollCorrectionController extends Controller
{
    public function __construct(private PayrollCorrections $corrections) {}

    public function show(Request $request, CreditAllocation $creditAllocation): View
    {
        $employer = $this->own($creditAllocation->employer_id);

        return view('employer.payroll-gift', [
            'employer' => $employer,
            'readOnly' => $request->user()->isReadOnly(),
            'gift' => $creditAllocation->load('employee'),
            'tax' => GiftTax::for($creditAllocation),
        ]);
    }

    public function store(Request $request, CreditAllocation $creditAllocation, FormSubmissions $forms): Response
    {
        $employer = $this->own($creditAllocation->employer_id);
        Gate::authorize('manage-employer-program');
        $kind = PayrollCorrectionKind::from($request->validate(['kind' => ['required', Rule::enum(PayrollCorrectionKind::class)->only(PayrollCorrectionKind::recordable())]])['kind']);
        $data = $request->validateWithBag($kind->value, match ($kind) {
            PayrollCorrectionKind::CoverChanged => ['new_cover' => ['required', Rule::enum(TaxCover::class)]],
            PayrollCorrectionKind::Repaid => ['repaid_amount' => ['required', EmployerDashboardController::DOLLARS, 'not_regex:/^0+(\.0+)?$/'], 'repaid_on' => ['required', 'string', 'date_format:Y-m-d']],
            default => [],
        }, ['new_cover' => EmployerDashboardController::CHOOSE_COVER, 'repaid_amount' => 'Enter dollars like 20 or 20.00.', 'repaid_on' => PayrollCorrections::BAD_DAY]);

        return $forms->once($request, FormSubmissions::PAYROLL_CORRECTION, ['employer' => $employer->id, 'gift' => $creditAllocation->id, 'kind' => $kind->value] + $data,
            function (FormAttempt $attempt) use ($request, $employer, $creditAllocation, $kind, $data) {
                $done = fn (PayrollCorrection $saved) => $attempt->finish(['id' => $saved->id]);
                $by = $request->user();
                try {
                    match ($kind) {
                        PayrollCorrectionKind::CoverChanged => $this->corrections->changeCover($employer, $creditAllocation, TaxCover::from($data['new_cover']), $by, $done),
                        PayrollCorrectionKind::GivenByMistake => $this->corrections->givenByMistake($employer, $creditAllocation, $by, $done),
                        PayrollCorrectionKind::Repaid => $this->corrections->repaid($employer, $creditAllocation, Money::toCents($data['repaid_amount']), $data['repaid_on'], $by, $done),
                    };
                } catch (InvalidArgumentException $e) {
                    $to = redirect()->route('employer.payroll-tax.gift', $creditAllocation);

                    return $kind === PayrollCorrectionKind::Repaid
                        ? $to->withInput($request->only('repaid_amount', 'repaid_on'))->withErrors([$e->getMessage() === PayrollCorrections::BAD_DAY ? 'repaid_on' : 'repaid_amount' => $e->getMessage()], $kind->value)
                        : $to->with('error', $e->getMessage());
                }

                return null;
            });
    }

    public function cancel(Request $request, PayrollCorrection $payrollCorrection): Response
    {
        $employer = $this->own($payrollCorrection->employer_id);
        Gate::authorize('manage-employer-program');
        $back = redirect()->route('employer.payroll-tax.gift', $payrollCorrection->credit_allocation_id);
        // Pressed twice, or by two people: the first one's outcome, never an error or a second line.
        $refused = function () use ($back, $payrollCorrection) {
            $done = PayrollCorrection::where('employer_id', $payrollCorrection->employer_id)->where('cancels_id', $payrollCorrection->id)->first();

            return $done === null ? $back->with('error', PayrollCorrections::CANT_CANCEL) : $this->cancelled($back, $done);
        };
        if (! GiftTax::for($payrollCorrection->gift)->mayCancel($payrollCorrection)) {
            return $refused();
        }
        if ($ask = Confirmations::cancelPayrollCorrection($payrollCorrection)->unconfirmed($request)) {
            return $ask;
        }
        try {
            $row = $this->corrections->cancel($employer, $payrollCorrection, $request->user());
        } catch (InvalidArgumentException) {
            return $refused();
        }

        return $this->cancelled($back, $row);
    }

    private function cancelled(RedirectResponse $back, PayrollCorrection $row): RedirectResponse
    {
        return $back->with('status', 'Cancelled. The new line is in the payroll file for '.$row->recordedOn()->format('F j, Y').'. Files you already handed over don\'t change.');
    }

    private function own(int $employerId): Employer
    {
        $employer = app(CurrentOrganization::class)->employer();
        abort_unless($employer !== null && $employer->id === $employerId, 404);

        return $employer;
    }
}
