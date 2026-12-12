<?php

namespace Tests\Concerns;

use App\Models\Employer;
use App\Models\EmployerTermsAcceptance;
use App\Services\Employers\EmployerTerms;

/**
 * Records an acceptance of the current employer terms (ADR 0047 step 8),
 * for tests whose real employer should behave as one that has accepted.
 */
trait AcceptsEmployerTerms
{
    protected function acceptEmployerTerms(Employer $employer, ?int $userId = null): EmployerTermsAcceptance
    {
        return EmployerTermsAcceptance::create([
            'employer_id' => $employer->id, 'terms_version' => EmployerTerms::version(), 'accepted_by_user_id' => $userId,
            'accepted_by_name' => 'Test Acceptor', 'accepted_by_title' => 'HR Director', 'accepted_at' => now(),
        ]);
    }
}
