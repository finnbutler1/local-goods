<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\Employer;
use App\Services\Payroll\PayrollYear;
use App\Support\CurrentOrganization;
use App\Support\PayrollTax;
use App\Support\SpreadsheetCell;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The year-end summary, its file, and the one-page tax sheet for the employer's accountant (ADR 0065). Reads only. */
class PayrollYearController extends Controller
{
    private const PER_PAGE = 50;

    public function show(Request $request): View
    {
        $employer = $this->employer();
        $year = new PayrollYear($employer, self::asked($request, $employer) ?? PayrollYear::usual($employer));
        $page = max(1, $request->integer('page', 1));

        return view('employer.payroll-year', [
            'employer' => $employer,
            'summary' => $year,
            'choices' => PayrollYear::choices($employer),
            'totals' => $year->totals(),
            'rows' => (new LengthAwarePaginator($year->rows(($page - 1) * self::PER_PAGE, self::PER_PAGE), count($year->people), self::PER_PAGE, $page, ['path' => route('employer.payroll-tax.year')]))
                ->appends(['year' => $year->year])->fragment('people'),
        ]);
    }

    public function file(Request $request): StreamedResponse|RedirectResponse
    {
        $employer = $this->employer();
        $asked = $request->has('year') ? self::asked($request, $employer) : PayrollYear::usual($employer);
        if ($asked === null) {
            return redirect()->route('employer.payroll-tax.year');
        }
        // Built before the response, so the rows come from this request's database (a sandbox's, inside one).
        $rows = (new PayrollYear($employer, $asked))->file();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, PayrollYear::HEADERS, escape: '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }
            fclose($out);
        }, "local-goods-year-end-{$asked}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function sheet(): View
    {
        return view('employer.tax-sheet', ['employer' => $this->employer(), 'rates' => PayrollTax::rates(), 'outOfDate' => PayrollTax::outOfDate()]);
    }

    /** The year asked for, if this employer has it. */
    private static function asked(Request $request, Employer $employer): ?int
    {
        $year = $request->query('year');

        return is_string($year) && preg_match('/^\d{4}$/', $year) === 1 && in_array((int) $year, PayrollYear::choices($employer), true) ? (int) $year : null;
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
