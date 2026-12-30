<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Auth\UserSessions;
use App\Support\DemoLogins;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Log out of all other devices" on Your account (ADR 0049). Asks for the
 * current password each time. Not for a login several people share (the four
 * demo logins, judges): one of them would sign out all the others.
 */
class OtherDevicesController extends Controller
{
    public static function mayUse(User $user): bool
    {
        return ! $user->isReadOnly() && ! DemoLogins::isSharedLogin($user);
    }

    public function __invoke(Request $request, UserSessions $sessions): RedirectResponse
    {
        abort_unless(self::mayUse($request->user()), 403, 'This login is shared, so it can\'t be logged out on other devices.');

        $request->validateWithBag('otherDevices', [
            'other_devices_password' => ['required', 'string', 'current_password:web'],
        ], [
            'other_devices_password.required' => 'Enter your current password.',
            'other_devices_password.current_password' => 'That is not your current password.',
        ]);

        $sessions->endOthers($request->user(), $request);
        if ($request->user()->isStaff()) {
            AuditLog::record(AuditAction::OtherDevicesSignedOut, $request->user(), $request->user());
        }

        // From the wallet of someone who left their job (ADR 0061), back to the wallet.
        return redirect()->route($request->input('from') === 'wallet' ? 'employee.wallet' : 'account')->with('status', 'Logged out of all other devices. You are still logged in here.');
    }
}
