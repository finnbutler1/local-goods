<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationKind;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `kind:employer` or `kind:building` on the few pages only one of them has
 * (ADR 0062). A page the two share carries neither. A building's manager who
 * opens an employer page that has a building's version goes there, with the
 * message on its way kept: the shared buy, pay and refund forms come back to
 * employer.dashboard. Anything else of the other kind is a 404.
 */
class EnsureOrganizationKind
{
    /** An employer's page => the building's own. */
    private const INSTEAD = ['employer.dashboard' => 'building.home', 'employer.reports' => 'building.reports'];

    public function handle(Request $request, Closure $next, string $kind): Response
    {
        $here = app(CurrentOrganization::class)->employer($request->user())?->organizationKind() ?? OrganizationKind::Employer;
        if ($here === OrganizationKind::from($kind)) {
            return $next($request);
        }

        $instead = $here === OrganizationKind::Building ? self::INSTEAD[$request->route()->getName()] ?? null : null;
        abort_if($instead === null, 404);
        $request->session()->reflash();

        return redirect()->route($instead, $request->query());
    }
}
