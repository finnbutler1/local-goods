<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\CreditAllocation;
use App\Models\Employer;
use App\Services\Employers\EmployerTerms;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\MonthlyGifts;
use App\Support\CurrentOrganization;
use App\Support\PurchaseStory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Repeat last month" (ADR 0061): last month's list with today's amounts, and
 * one button that gives them. ?month=next only looks ahead. Judges look,
 * read-only.
 */
class MonthlyGiftsController extends Controller
{
    public function __construct(private MonthlyGifts $gifts) {}

    public function show(Request $request): View
    {
        $employer = $this->employer();
        $next = $request->query('month') === 'next';
        $month = MonthlyGifts::monthOf(now());

        return view('employer.monthly', [
            'employer' => $employer,
            'plan' => $this->gifts->plan($employer, $next ? $month->addMonthNoOverflow() : $month),
            'next' => $next,
            'readOnly' => $request->user()->isReadOnly(),
            'termsPending' => EmployerTerms::pending($employer),
            'givingPaused' => PurchaseStory::paused($employer),
        ]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-employer-program');
        $employer = $this->employer();
        $data = $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'seen' => ['required', 'string', 'size:64'],
            'employee_ids' => ['required', 'array', 'max:5000'],
            'employee_ids.*' => ['integer'],
        ], ['employee_ids.*' => MonthlyGifts::NOBODY]);
        $ids = collect($data['employee_ids'])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        return $forms->once($request, FormSubmissions::MONTHLY, ['employer' => $employer->id, 'month' => $data['month'], 'seen' => $data['seen'], 'to' => $ids],
            function (FormAttempt $attempt) use ($employer, $data, $ids, $request) {
                try {
                    $this->gifts->approve($employer, $data['month'], $ids, $data['seen'], $request->user(),
                        fn (array $gifts) => $attempt->finish(['allocation_ids' => array_map(fn (CreditAllocation $gift) => $gift->id, $gifts)]));
                } catch (InvalidArgumentException $e) {
                    return redirect()->route('employer.monthly')->with('error', $e->getMessage());
                }

                return null;
            });
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
