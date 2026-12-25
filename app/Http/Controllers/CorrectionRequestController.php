<?php

namespace App\Http\Controllers;

use App\Models\Correction;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Services\Corrections\CorrectionRequests;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Support\CorrectionReasons;
use App\Support\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Request a correction" (ADR 0028): an employee or a merchant about a
 * cleared redemption, a merchant about a Stripe payout, HR about unspent
 * credits. Asking moves no money; a platform admin decides. Someone else's
 * item is a 404, so ids can't be probed. Errors go in their own bag with
 * the item's key, so only the form that was sent shows them.
 */
class CorrectionRequestController extends Controller
{
    public const ERRORS = 'correction';

    public function __construct(private CorrectionRequests $requests) {}

    public function employeeRedemption(Request $request, Redemption $redemption): Response
    {
        abort_unless($request->user()->employee?->id === $redemption->employee_id, 404);

        return $this->ask($request, CorrectionReasons::EMPLOYEE_REDEMPTION, 'redemption:'.$redemption->id,
            fn ($reason, $note, $asked) => $this->requests->forRedemption($request->user(), $redemption, $reason, $note, $asked),
            route('employee.wallet').'#recent-heading');
    }

    public function merchantRedemption(Request $request, Redemption $redemption): Response
    {
        abort_unless($request->user()->merchant?->id === $redemption->merchant_id, 404);

        return $this->ask($request, CorrectionReasons::MERCHANT_REDEMPTION, 'redemption:'.$redemption->id,
            fn ($reason, $note, $asked) => $this->requests->forRedemption($request->user(), $redemption, $reason, $note, $asked),
            route('merchant.dashboard').'#received');
    }

    public function merchantPayout(Request $request, MerchantPayout $merchantPayout): Response
    {
        abort_unless($request->user()->merchant?->id === $merchantPayout->merchant_id, 404);

        return $this->ask($request, CorrectionReasons::MERCHANT_PAYOUT, 'payout:'.$merchantPayout->id,
            fn ($reason, $note, $asked) => $this->requests->forPayout($request->user(), $merchantPayout, $reason, $note, $asked),
            route('merchant.dashboard').'#payouts-heading');
    }

    public function employerCredits(Request $request): Response
    {
        $employer = app(CurrentOrganization::class)->employer() ?? abort(404);

        return $this->ask($request, CorrectionReasons::EMPLOYER_CREDITS, 'employer:'.$employer->id,
            fn ($reason, $note, $asked) => $this->requests->forEmployer($request->user(), $employer, $reason, $note, $asked),
            route('employer.dashboard').'#refund-credits');
    }

    private function ask(Request $request, string $context, string $for, callable $make, string $back): Response
    {
        Gate::authorize('request-corrections');

        $data = $request->validateWithBag(self::ERRORS, [
            'reason' => ['required', Rule::in(array_keys(CorrectionReasons::for($context)))],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Choose what went wrong.', 'reason.in' => 'Choose what went wrong.', 'note.max' => 'Keep the note to 500 characters.']);

        // Sent again, even after it was decided, it is still the one request (ADR 0052).
        return app(FormSubmissions::class)->once($request, FormSubmissions::actionOf($request), ['for' => $for] + $data, function (FormAttempt $attempt) use ($make, $data, $for, $back) {
            try {
                $make($data['reason'], $data['note'] ?? null, fn (Correction $correction) => $attempt->finish(['id' => $correction->id]));
            } catch (InvalidArgumentException $e) {
                return redirect()->to($back)->withInput(['correction_for' => $for])->with('error', $e->getMessage());
            }

            return null;
        });
    }
}
