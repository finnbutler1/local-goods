<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OrganizationMembership;
use App\Services\Memberships\RevokeMembership;
use App\Support\Confirmations;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform admin removes one membership (ADR 0047 step 5): a short page
 * with the reason, "are you sure?", then RevokeMembership. Reached from
 * Accounts (role:platform_admin on the routes).
 */
class MembershipController extends Controller
{
    public function edit(OrganizationMembership $membership): View
    {
        $membership->load('user');

        return view('admin.memberships.remove', [
            'membership' => $membership,
            'confirmation' => Confirmations::removeMembership($membership),
        ]);
    }

    public function revoke(Request $request, OrganizationMembership $membership, RevokeMembership $revoke): Response
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        if ($membership->isActive() && ($ask = Confirmations::removeMembership($membership)->unconfirmed($request))) {
            return $ask;
        }

        try {
            $revoke->revoke($membership, $request->user(), $reason);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('admin.memberships.edit', $membership)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.accounts')->with('status',
            'Removed '.$membership->user->adminLabel().'\'s access as '.$membership->role->label().' at '.$membership->organizationName().'. It ends on their next page.');
    }
}
