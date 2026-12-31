<?php

namespace App\Http\Controllers\Employer;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Employer;
use App\Services\Audit\AuditLog;
use App\Services\Payroll\GiftTax;
use App\Services\Payroll\PayrollPeriod;
use App\Support\CurrentOrganization;
use App\Support\PayrollTax;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Payroll & Tax (ADR 0065): the gifts of some days with an estimate of the
 * payroll tax, the file for payroll, and HR's own rates. Never what anyone
 * spent or has left. Local Goods never collects, files or pays this tax.
 */
class PayrollTaxController extends Controller
{
    private const PER_PAGE = 50;

    public function show(Request $request): View
    {
        $employer = $this->employer();
        [$days, $errors] = self::daysFrom($request);
        $period = PayrollPeriod::days($employer, ...$days);
        $gifts = $period->gifts()->with('employee')->orderByDesc('allocated_at')->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('employer.payroll-tax', [
            'employer' => $employer,
            'readOnly' => $request->user()->isReadOnly(),
            'period' => $period,
            'days' => $days,
            'dayErrors' => $errors,
            'choices' => self::choices(),
            'summary' => $period->summary(),
            'gifts' => $gifts->setCollection(GiftTax::of($gifts->getCollection())->values())->appends(['from' => $days[0], 'to' => $days[1]])->fragment('gifts'),
            'corrections' => $period->corrections()->with(['gift.employee', 'cancels'])->orderBy('id')->paginate(self::PER_PAGE, pageName: 'corrections')
                ->appends(['from' => $days[0], 'to' => $days[1]])->fragment('corrections'),
            'ratesByYear' => PayrollTax::ratesBetween($period->from, $period->to),   // each gift is estimated with its own year's
            'outOfDate' => PayrollTax::outOfDate(),
            'numbersMissing' => $period->numbersMissing(),
        ]);
    }

    public function rates(Request $request): RedirectResponse
    {
        Gate::authorize('manage-employer-program');
        $employer = $this->employer();
        $max = PayrollTax::MAX_OTHER_BPS / 100;
        $percent = ['nullable', 'string', 'regex:/^\d{1,2}(\.\d{1,2})?$/', function (string $name, mixed $value, callable $fail) use ($max) {
            if (is_numeric($value) && (float) $value > $max) {
                $fail("Enter {$max}% or less.");
            }
        }];
        $data = Validator::make($request->only('other_employer', 'other_employee'), ['other_employer' => $percent, 'other_employee' => $percent],
            ['regex' => 'Enter a percent like 2.7, or leave it empty.'])->validateWithBag('rates');
        $new = array_map(fn (string $name) => self::bps($data[$name] ?? null), ['employer' => 'other_employer', 'employee' => 'other_employee']);

        DB::transaction(function () use ($employer, $new, $request) {
            $row = Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
            [$was, $wasEmployee] = [$row->other_employer_tax_bps, $row->other_employee_tax_bps];
            $row->forceFill(['other_employer_tax_bps' => $new['employer'], 'other_employee_tax_bps' => $new['employee']]);
            if ($row->isDirty()) {
                $row->save();
                AuditLog::record(AuditAction::PayrollRatesChanged, $request->user(), $row, ['other_employer_bps' => $new['employer'], 'other_employee_bps' => $new['employee'],
                    'previous_other_employer_bps' => $was, 'previous_other_employee_bps' => $wasEmployee]);
            }
        });

        return redirect()->to(route('employer.payroll-tax').'#rates')->with('status', 'Saved. Your estimates use these rates now. Nothing you pay Local Goods changes.');
    }

    /** "2.7" => 270; empty or zero => none. */
    private static function bps(?string $percent): ?int
    {
        return $percent === null || (float) $percent === 0.0 ? null : (int) round((float) $percent * 100);
    }

    /**
     * The days asked for, or this month, and what was wrong with them.
     *
     * @return array{array{string, string}, list<string>}
     */
    private static function daysFrom(Request $request): array
    {
        $now = now()->setTimezone(config('fraud.timezone'));
        $usual = [$now->copy()->startOfMonth()->format('Y-m-d'), $now->copy()->endOfMonth()->format('Y-m-d')];
        $asked = [$request->query('from', $usual[0]), $request->query('to', $usual[1])];
        $check = PayrollReportController::validator($asked[0], $asked[1]);

        return $check->fails() ? [$usual, $check->errors()->all()] : [$asked, []];
    }

    /** @return array<string, array{string, string}> the usual pay periods, in DC time */
    private static function choices(): array
    {
        $today = now()->setTimezone(config('fraud.timezone'));
        $month = $today->copy()->startOfMonth();
        $last = $month->copy()->subMonthNoOverflow();
        $days = fn (Carbon $from, Carbon $to) => [$from->format('Y-m-d'), $to->format('Y-m-d')];

        return [
            'This month' => $days($month, $month->copy()->endOfMonth()),
            'Last month' => $days($last, $last->copy()->endOfMonth()),
            $month->format('F').' 1 to 15' => $days($month, $month->copy()->day(15)),
            $month->format('F').' 16 to '.$month->daysInMonth => $days($month->copy()->day(16), $month->copy()->endOfMonth()),
            'Last two weeks' => $days($today->copy()->subDays(13), $today),
        ];
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
