<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Services\Payroll\PayrollPeriod;
use App\Support\CurrentOrganization;
use App\Support\SpreadsheetCell;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The payroll file (ADR 0065): a CSV with one row for each gift given, and
 * each correction recorded, in a date range (both days included, DC time).
 * What each row holds is in PayrollPeriod. Reads only.
 *
 * Credits bought and not yet given, refunds and returned credit never appear.
 * Employees by initials and number, as the dashboard shows them (ADR 0014),
 * and by payroll number if HR added one. Judges get the demo employer's file;
 * inside a sandbox it reads only that sandbox's file (ADR 0045).
 */
class PayrollReportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse|RedirectResponse
    {
        $employer = app(CurrentOrganization::class)->employer() ?? abort(404);
        $now = now()->setTimezone(config('fraud.timezone'));
        $from = $request->query('from', $now->copy()->startOfMonth()->format('Y-m-d'));
        $to = $request->query('to', $now->copy()->endOfMonth()->format('Y-m-d'));

        if (self::validator($from, $to)->fails()) {
            // The page checks them again and says what is wrong.
            return redirect()->to(route('employer.payroll-tax', array_filter(['from' => $from, 'to' => $to], is_string(...))));
        }

        // Built before the response, so the rows come from this request's database (a sandbox's, inside one).
        $rows = PayrollPeriod::days($employer, $from, $to)->rows();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, PayrollPeriod::HEADERS, escape: '');

            foreach ($rows as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }

            fclose($out);
        }, 'local-goods-payroll-'.$from.'-to-'.$to.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Two real calendar days, in order. */
    public static function validator(mixed $from, mixed $to): \Illuminate\Validation\Validator
    {
        $day = ['bail', 'required', 'string', 'date_format:Y-m-d'];
        $validator = Validator::make(['from' => $from, 'to' => $to], ['from' => $day, 'to' => $day], [
            'from.*' => 'Enter the first day as a date.',
            'to.date_format' => 'Enter the last day as a date.',
            'to.required' => 'Enter the last day as a date.',
            'to.after_or_equal' => 'The last day must be on or after the first day.',
        ]);

        // Comparing reads "First day" as a date, so only once it is one.
        return $validator->sometimes('to', 'after_or_equal:from', fn () => Validator::make(['from' => $from], ['from' => $day])->passes());
    }
}
