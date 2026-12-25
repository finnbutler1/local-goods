<?php

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\FormSubmission;
use App\Services\Forms\FormKey;
use App\Services\Forms\FormResults;
use App\Services\Forms\FormSubmissions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Still being checked" (ADR 0052): where a repeat goes while the first
 * request is still working. Answers at once, never waits, and looks again
 * every few seconds until it can show the first one's result.
 */
class CheckingController extends Controller
{
    /** The same words for "it failed", "it died" and "not yours", so ids can't be probed. */
    public const NOT_THERE = 'That didn\'t finish, so nothing was done. Check below, then send it again if you still want it.';

    public const REFRESH_SECONDS = 3;

    public function __invoke(Request $request, string $action, int $submission, FormResults $results): Response
    {
        abort_unless(in_array($action, FormSubmissions::ROUTES, true), 404);
        $row = FormSubmission::whereKey($submission)->where('action', $action)->where('owner', FormKey::owner())->first();

        if ($row?->looksDead()) {
            // Told to send again, so the first attempt must not be able to save any more: without its row it can't.
            FormSubmission::whereKey($row->id)->where('status', FormSubmission::WORKING)->where('attempt', $row->attempt)->delete();
            $row = $row->fresh();
        }

        abort_if($row?->isDone() && ! $results->maySee($row), 404);

        return match (true) {
            $row === null => $results->home($action)->with('error', self::NOT_THERE),
            $row->isDone() => $results->show($row, repeat: true, sentKey: $request->cookie(FormKey::FIELD)),
            default => response()->view('forms.checking')->header('Refresh', (string) self::REFRESH_SECONDS),
        };
    }
}
