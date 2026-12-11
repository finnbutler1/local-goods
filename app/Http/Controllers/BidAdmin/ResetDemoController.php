<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\DemoResetter;
use App\Support\Confirmations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ResetDemoController extends Controller
{
    public function __invoke(Request $request, DemoResetter $resetter): Response
    {
        Gate::authorize('reset-demo');

        if ($ask = Confirmations::resetDemo()->unconfirmed($request)) {
            return $ask;
        }

        // Never once a real organization exists (ADR 0047 step 3); reset() refuses too.
        if (DemoResetter::realOrganizationsExist()) {
            return redirect()->route('bid-admin.dashboard')->with('error', DemoResetter::REAL_ORGANIZATIONS_EXIST);
        }

        $resetter->reset();

        return redirect()->route('bid-admin.dashboard')->with('status', 'Demo data has been reset to the seeded starting point.');
    }
}
