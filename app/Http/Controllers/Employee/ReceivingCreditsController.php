<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\CreditOptOut;
use App\Support\Confirmations;
use App\Support\DemoLogins;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Receiving credits" in the employee's account (ADR 0046): stop receiving
 * credits (asks first) or start again. Credits already in the wallet stay
 * theirs and can still be spent. An employee changes only their own setting;
 * judges see it read-only (BlockJudgeWrites refuses the POST too), and the
 * shared demo employee login can't change it on the live site (it can in a
 * sandbox), like its password.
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

        // A shared demo login, on the live site: refused before anything else, nothing changes.
        if (! DemoLogins::mayChangeCreditSetting($request->user())) {
            return redirect()->route('employee.credits')->with('error', DemoLogins::CREDITS_SETTING_LOCKED);
        }

        $data = $request->validate(['receive' => ['required', Rule::in(['0', '1'])]]);
        $back = redirect()->route('employee.credits');

        if ($data['receive'] === '1') {
            return $optOut->start($employee, $request->user())
                ? $back->with('status', 'You will receive credits again. Your '.$employee->employer->organizationKind()->giver().' can give you credits from now on.')
                : $back->with('status', 'You already receive credits. Nothing changed.');
        }

        if ($ask = Confirmations::stopReceivingCredits($employee->employer->organizationKind()->giver())->unconfirmed($request)) {
            return $ask;
        }

        return $optOut->stop($employee, $request->user())
            ? $back->with('status', 'You have stopped receiving credits. The credits in your wallet are still yours to spend.')
            : $back->with('status', 'You had already stopped receiving credits. Nothing changed.');
    }
}
