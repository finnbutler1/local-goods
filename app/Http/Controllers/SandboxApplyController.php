<?php

namespace App\Http\Controllers;

use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Sandbox\SandboxDistricts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "A new shop joins", inside a sandbox only (ADR 0045 addendum): the
 * sandbox's own Apply to join page. It saves through the same
 * MerchantApplications::applyFromForm as the public form, into the
 * sandbox's file and the sandbox's current district (ADR 0047 step 9: the
 * Golden Triangle or Larkspur Row), whatever the platform admin's switch
 * says. An address DC finds outside it saves nothing.
 * No contact email is asked for (a fixed fictional one is stored, so no
 * visitor's address is kept), nothing is emailed, and there is no status
 * link: the BID admin's Merchant Applications page shows every step.
 * Its routes sit in the sandbox:active group, so they 404 everywhere else.
 */
class SandboxApplyController extends Controller
{
    /** Stored on every sandbox application. Never a login: in a sandbox the shop gets none. */
    public const CONTACT_EMAIL = 'new-shop@example.com';

    public const HONEYPOT = Districts\ApplyController::HONEYPOT;

    public function create(Request $request, SandboxDistricts $districts): View|RedirectResponse
    {
        if (! $request->user()) {
            return redirect()->route('sandbox.home');
        }

        return view('sandbox.apply', ['district' => $districts->current(), 'application' => null]);
    }

    public function store(Request $request, SandboxDistricts $districts, MerchantApplications $applications, FormSubmissions $forms): View|Response
    {
        if (! $request->user()) {
            return redirect()->route('sandbox.home');
        }
        $district = $districts->current();
        // A bot filled the hidden field: answer as if all went well, store nothing.
        if (filled($request->input(self::HONEYPOT))) {
            return view('sandbox.apply', ['district' => $district, 'application' => null, 'sent' => true]);
        }

        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:200'],
            'category' => ['required', Rule::in(array_keys(MerchantApplication::CATEGORIES))],
            'independence_answer' => ['required', 'string', 'min:20', 'max:1000'],
        ], [
            'independence_answer.min' => 'Tell us a little more: at least 20 characters.',
        ]);

        return $forms->once($request, FormSubmissions::SANDBOX_SHOP, ['district' => $district->id] + $data, function (FormAttempt $attempt) use ($applications, $data, $district) {
            try {
                $applications->applyFromForm([...$data, 'contact_email' => self::CONTACT_EMAIL], $district, anyDistrict: true,
                    whenSaved: fn (MerchantApplication $application) => $attempt->finish(['id' => $application->id]));
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['address' => $e->getMessage()]);
            }

            return null;
        });
    }
}
