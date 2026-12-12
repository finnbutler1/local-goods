<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\District;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform admin's district picker on one-district BID pages (ADR 0047
 * step 7): a GET with ?district=<slug> of a district that exists is
 * remembered for the session (CurrentOrganization::PLATFORM_DISTRICT_KEY).
 * For anyone else ?district= does nothing: a BID admin always sees its own
 * district and judges the demo one. An unknown slug is ignored.
 */
class RememberPlatformDistrict
{
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->query('district');
        $user = $request->user();
        if (is_string($slug) && $request->isMethodSafe() && $request->hasSession()
            && $user !== null && ! $user->isReadOnly() && $user->hasRole(Role::PlatformAdmin)
            && ($district = District::where('slug', $slug)->first()) !== null) {
            app(CurrentOrganization::class)->choosePlatformDistrict($district);
        }

        return $next($request);
    }
}
