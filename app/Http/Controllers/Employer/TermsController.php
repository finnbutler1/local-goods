<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Services\Employers\EmployerTerms;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * An HR admin accepts the employer terms for the employer they act for now
 * (ADR 0047 step 8): full name, job title and "I can act for this
 * organization", stored with the time, the terms version and the login.
 */
class TermsController extends Controller
{
    public const AUTHORITY = 'I can act for this organization';

    public function accept(Request $request, EmployerTerms $terms): RedirectResponse
    {
        Gate::authorize('manage-employer-program');
        $employer = app(CurrentOrganization::class)->employer($request->user()) ?? abort(404);
        $back = redirect()->to(route('employer.dashboard').'#terms');

        if (EmployerTerms::accepted($employer)) {
            return $back->with('status', 'The current employer terms are already accepted. Nothing changed.');
        }

        $data = $request->validateWithBag('terms', [
            'full_name' => ['required', 'string', 'min:2', 'max:120'],
            'job_title' => ['required', 'string', 'min:2', 'max:120'],
            'authority' => ['accepted'],
        ], [
            'full_name.required' => 'Enter your full name.',
            'job_title.required' => 'Enter your job title.',
            'authority.accepted' => 'Tick "'.self::AUTHORITY.'" to accept the terms.',
        ]);

        try {
            $terms->accept($employer, $request->user(), $data['full_name'], $data['job_title']);
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return redirect()->route('employer.dashboard')->with('status', EmployerTerms::ACCEPTED);
    }
}
