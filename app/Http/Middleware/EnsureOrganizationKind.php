<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationKind;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `kind:employer` or `kind:building` on the few pages only one of them has
 * (ADR 0062). A building's manager who opens an employer page goes to the
 * building's address for it, with the message on its way kept: the shared
 * forms come back to the employer's. So a building never has "/employer" at
 * the top of a page. Anything else of the other kind is a 404.
 */
class EnsureOrganizationKind
{
    /** An employer's page => the building's own. */
    public const INSTEAD = [
        'employer.dashboard' => 'building.home', 'employer.reports' => 'building.reports',
        // The same pages, at an address of the building's own.
        'employer.people' => 'building.residents', 'employer.memberships.edit' => 'building.residents.access',
        'employer.upload' => 'building.upload', 'employer.upload.sample' => 'building.upload.sample',
        'employer.monthly' => 'building.monthly', 'employer.billing' => 'building.billing', 'employer.billing.receipt' => 'building.billing.receipt',
    ];

    public function handle(Request $request, Closure $next, string $kind): Response
    {
        $here = app(CurrentOrganization::class)->employer($request->user())?->organizationKind() ?? OrganizationKind::Employer;
        if ($here === OrganizationKind::from($kind)) {
            return $next($request);
        }

        $instead = $here === OrganizationKind::Building ? self::INSTEAD[$request->route()->getName()] ?? null : null;
        abort_if($instead === null, 404);
        $request->session()->reflash();

        return redirect()->route($instead, $request->route()->originalParameters() + $request->query());
    }
}
