<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use App\Services\Alerts\AlertFile;
use App\Services\Alerts\AlertSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

/**
 * Alerts (ADR 0055), platform admin only: what is open, what was fixed, the
 * errors of the last week, and a button that sends a sample. Reads stored rows
 * only. Never shows the address alerts go to.
 */
class AlertController extends Controller
{
    private const SHOWN = 25;

    public function index(): View
    {
        return view('admin.alerts', [
            'on' => AlertSender::on(),
            'open' => AlertProblem::open()->orderBy('first_seen_at')->orderBy('id')->get(),
            'fixed' => AlertProblem::whereNotNull('fixed_at')->latest('fixed_at')->latest('id')->limit(self::SHOWN)->get(),
            'appErrors' => AppError::whereIn('kind', [AlertFile::APP_ERROR, AlertFile::SCHEDULED, AlertFile::WEBHOOK])->where('period_start', '>=', now()->subWeek())
                ->groupBy('fingerprint', 'kind', 'place', 'route')->select('kind', 'place', 'route', DB::raw('SUM(count) as times'), DB::raw('MAX(period_start) as last_at'))
                ->orderByDesc('last_at')->orderBy('place')->limit(self::SHOWN)->toBase()->get(),
            'emails' => AlertSend::latest('attempted_at')->latest('id')->limit(10)->get(),
        ]);
    }

    public function sample(AlertSender $sender): RedirectResponse
    {
        Gate::authorize('send-sample-alert');
        $back = redirect()->route('admin.alerts');
        if (! AlertSender::on()) {
            return $back->with('error', 'Sample not sent: alert emails are off.');
        }

        try {
            $sent = $sender->sendSample();
        } catch (Throwable $e) {
            report($e);
            $sent = false;
        }

        return $sent
            ? $back->with('status', 'Sample alert handed to Amazon SES. Check your inbox (and spam) in a minute.')
            : $back->with('error', 'Sample alert not sent. The email service refused it or did not answer.');
    }
}
