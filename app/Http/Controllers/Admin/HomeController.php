<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FeedbackStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Models\Feedback;
use App\Models\MoneyCheck;
use App\Models\SolvencyCheckRun;
use App\Services\DemoActivity\ActivityStatus;
use App\Services\Payments\StripeFunding;
use App\Support\CurrentOrganization;
use App\Support\DatabaseEncryption;
use App\Support\EmailCard;
use App\Support\PublicJudgeLink;
use App\Support\RecentActivity;
use App\Support\ShowMore;
use App\Support\StripeMode;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Home for the platform admin (/admin) and the BID admin (/bid-admin/home;
 * judges see it as the BID admin, read-only). Each card is a short status
 * from stored data and links to its page. Nothing here calls Stripe or the
 * AI, and the reconciliation card never runs a reconciliation.
 *
 * A BID admin's cards count only their own district (ADR 0047 step 2);
 * the platform admin's count every district.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request, ActivityStatus $activity, PublicJudgeLink $publicJudgeLink, CurrentOrganization $current): View
    {
        $platform = $request->user()->hasRole(Role::PlatformAdmin);
        $summary = $activity->summary();
        $district = $current->listDistrict();

        return view('dashboards.admin-home', [
            'platform' => $platform,
            'run' => SolvencyCheckRun::latest(),
            // The daily money check (ADR 0051), platform admin only. On a computer with no scheduler, "none yet" is no alarm.
            'moneyCheck' => $platform ? MoneyCheck::latestFinished() : null,
            'moneyCheckLast' => $platform ? MoneyCheck::latest('ran_on')->first() : null,
            'moneyCheckOverdue' => $platform && MoneyCheck::isOverdue() && (MoneyCheck::exists() || app()->isProduction()),
            'activity' => $summary,
            'showsDemoActivity' => $current->seesDemoActivity(),
            'recent' => RecentActivity::for($platform, ShowMore::CAP, $district),
            'unreadFeedback' => $platform ? Feedback::where('status', FeedbackStatus::New)->count() : 0,
            'unreadContact' => $platform ? ContactMessage::unread()->count() : 0,
            'publicJudgeUrl' => $platform ? $publicJudgeLink->url() : null,
            // Payments blocked (ADR 0051): which setting, never its value, and what is waiting.
            'blocked' => $platform && StripeMode::blocked() ? StripeMode::settingProblems() : null,
            // The database connection (ADR 0063): never left off by accident.
            'databaseOff' => $platform && DatabaseEncryption::isOff(),
            'waitingSales' => $platform ? StripeFunding::waiting()->selectRaw('count(*) as sales, coalesce(sum(amount_cents), 0) as cents')->reorder()->toBase()->first() : null,
            'email' => $platform ? EmailCard::summary() : null,
        ]);
    }
}
