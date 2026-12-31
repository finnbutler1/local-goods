<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Http\Controllers\Merchant\ResolvesMerchant;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes a download in the audit log before any of the file leaves (ADR
 * 0056): `record-download:<report>` on every route that sends one. Only a
 * file that is really sent counts, not a form error or a refusal.
 * DownloadsAreRecordedTest finds a route that sends a file without this.
 */
class RecordDownload
{
    use ResolvesMerchant;

    /** Report => whose data it holds. */
    public const REPORTS = ['payroll' => Role::EmployerAdmin, 'payroll-year' => Role::EmployerAdmin, 'employer-report' => Role::EmployerAdmin, 'building-report' => Role::EmployerAdmin, 'buildings-report' => Role::EmployerAdmin, 'redemptions' => Role::Merchant, 'shop-report' => Role::Merchant, 'impact' => Role::BidAdmin, 'district-report' => Role::BidAdmin, 'business-model' => null];

    public function __construct(private CurrentOrganization $organization) {}

    public function handle(Request $request, Closure $next, string $report): Response
    {
        $response = $next($request);

        if ($response->isSuccessful() && str_starts_with((string) $response->headers->get('Content-Disposition'), 'attachment')) {
            AuditLog::download($request->user(), $report, match (self::REPORTS[$report]) {
                Role::EmployerAdmin => $this->organization->employer(),
                Role::Merchant => $this->merchant($request),
                Role::BidAdmin => $this->organization->pageDistrict(),
                default => null,
            });
        }

        return $response;
    }
}
