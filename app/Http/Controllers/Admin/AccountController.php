<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Platform admin accounts: every login with its role, memberships (each
 * active one with a Remove link, ADR 0047 step 5) and status. Revoked
 * accounts are hidden unless "Show revoked" is on (?revoked=1).
 */
class AccountController extends Controller
{
    public function __invoke(Request $request): View
    {
        $showRevoked = $request->boolean('revoked');

        return view('admin.accounts', [
            'users' => User::orderBy('id')->when(! $showRevoked, fn ($q) => $q->whereNull('revoked_at'))
                ->with(['memberships' => fn ($q) => $q->orderBy('id')])->get(),
            'showRevoked' => $showRevoked,
            'revokedCount' => User::whereNotNull('revoked_at')->count(),
        ]);
    }
}
