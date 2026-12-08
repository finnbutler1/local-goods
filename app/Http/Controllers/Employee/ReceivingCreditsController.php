<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\CreditOptOut;
use App\Support\Confirmations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Receiving credits" in the employee's account (ADR 0046): stop receiving
 * credits (asks first) or start again. Credits already in the wallet stay
 * theirs and can still be spent. An employee changes only their own setting;
 * judges see it read-only (BlockJudgeWrites refuses the POST too).
 */
class ReceivingCreditsController extends Controller
{
    use ResolvesEmployee;

    public function show(Request $request): View
    {
        return view('employee.receiving-credits', ['employee' => $this->employee($request)]);
    }

    public function update(Request $request, CreditOptOut $optOut): Response
    {
        abort_if($request->user()->isReadOnly(), 403);
        $employee = $this->employee($request);

        $data = $request->validate(['receive' => ['required', Rule::in(['0', '1'])]]);
        $back = redirect()->route('employee.credits');

        if ($data['receive'] === '1') {
            return $optOut->start($employee, $request->user())
                ? $back->with('status', 'You will receive credits again. Your employer can give you credits from now on.')
                : $back->with('status', 'You already receive credits. Nothing changed.');
        }

        if ($ask = Confirmations::stopReceivingCredits()->unconfirmed($request)) {
            return $ask;
        }

        return $optOut->stop($employee, $request->user())
            ? $back->with('status', 'You have stopped receiving credits. The credits in your wallet are still yours to spend.')
            : $back->with('status', 'You had already stopped receiving credits. Nothing changed.');
    }
}
