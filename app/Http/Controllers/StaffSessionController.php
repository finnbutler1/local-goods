<?php

namespace App\Http\Controllers;

use App\Support\StaffTimeout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a staff page's timer asks (ADR 0056, resources/js/staff-session.js).
 * EndStaffSessions has already signed out a session that is too old and, for
 * stay(), counted the activity.
 */
class StaffSessionController extends Controller
{
    public function __construct(private StaffTimeout $timeout) {}

    /** How long is left. Asking doesn't count as activity. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->timeout->appliesTo($user)) {
            return response()->json(['signed_in' => false])->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'signed_in' => true,
            'who' => $this->timeout->who($user),
            // For the forms of a page left open while its person signed in again in another tab.
            'token' => $request->session()->token(),
        ] + StaffTimeout::left($request->session()))->header('Cache-Control', 'no-store, private');
    }

    /** Someone is typing, clicking or scrolling, or pressed "Stay logged in". */
    public function stay(Request $request): JsonResponse
    {
        return $this->show($request);
    }
}
