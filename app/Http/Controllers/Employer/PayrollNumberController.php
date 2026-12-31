<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Employer;
use App\Services\Payroll\FormerEmployeeHasNumber;
use App\Services\Payroll\PayrollNumbers;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** Payroll numbers (ADR 0065): optional, typed by HR, one person at a time. Another employer's person is a 404. */
class PayrollNumberController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): View
    {
        $employer = $this->employer();

        return view('employer.payroll-numbers', [
            'employer' => $employer,
            'readOnly' => $request->user()->isReadOnly(),
            'people' => $employer->employees()->orderBy('id')->paginate(self::PER_PAGE),
        ]);
    }

    public function edit(Request $request, Employee $employee): View
    {
        $employer = $this->own($employee);

        return view('employer.payroll-number', ['employer' => $employer, 'employee' => $employee, 'readOnly' => $request->user()->isReadOnly()]);
    }

    public function update(Request $request, Employee $employee, PayrollNumbers $numbers): Response
    {
        $employer = $this->own($employee);
        Gate::authorize('manage-employer-program');
        $number = $request->validate(['payroll_number' => ['nullable', 'string', 'max:40']], ['payroll_number' => PayrollNumbers::FORMAT])['payroll_number'] ?? null;
        $ask = Confirmations::shareFormerNumber($employee);

        try {
            $changed = $numbers->set($employer, $employee, $number, $request->user(), $ask->isConfirmedBy($request));
        } catch (FormerEmployeeHasNumber) {
            return $ask->unconfirmed($request);
        } catch (InvalidArgumentException $e) {
            // Never put what looks like a Social Security number back on the page or in the session.
            $to = redirect()->route('employer.payroll-tax.number', $employee)->withErrors(['payroll_number' => $e->getMessage()]);

            return $e->getMessage() === PayrollNumbers::TAKEN ? $to->withInput($request->only('payroll_number')) : $to;
        }

        // Back to the person's own page of the list.
        $page = intdiv($employer->employees()->where('id', '<', $employee->id)->count(), self::PER_PAGE) + 1;

        return redirect()->to(route('employer.payroll-tax.numbers', $page === 1 ? [] : ['page' => $page]).'#person-'.$employee->id)->with('status', match (true) {
            ! $changed => $employee->publicLabel().': nothing changed.',
            $employee->refresh()->payroll_number === null => $employee->publicLabel().': payroll number removed.',
            default => $employee->publicLabel().': payroll number saved.',
        });
    }

    private function own(Employee $employee): Employer
    {
        $employer = $this->employer();
        abort_unless($employee->employer_id === $employer->id, 404);

        return $employer;
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
