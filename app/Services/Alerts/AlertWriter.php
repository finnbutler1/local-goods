<?php

namespace App\Services\Alerts;

use App\Mail\AlertEmail;
use App\Models\AlertProblem;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The words of the urgent, fixed and sample emails (ADR 0055). The daily summary is DailySummary's. */
class AlertWriter
{
    /** @param  Collection<int, AlertProblem>  $problems */
    public static function started(Collection $problems, int $limit = 0): AlertEmail
    {
        $n = $problems->count();
        $sections = $problems->map(fn (AlertProblem $p) => [
            'heading' => $p->kind->title(),
            'lines' => array_values(array_filter([
                $p->kind->explanation(),
                $p->place === null ? null : 'Where: '.$p->place.'.',
                $p->count > 1 ? 'Times: '.$p->count.'.' : null,
                'Started: '.self::time($p->first_seen_at).'.',
                'What to do: '.$p->kind->whatToDo(),
            ])),
            'link' => route($p->kind->routeName()),
        ])->all();
        $sections[] = ['heading' => null, 'link' => null, 'lines' => [
            self::whatComesNext($problems),
            ...($limit > 0 ? ["This is the last of today's {$limit} emails about app errors. More of them will be in the daily summary. Emails about money or outages have no limit."] : []),
        ]];

        return new AlertEmail($n === 1 ? 'Urgent: '.lcfirst($problems->first()->kind->title()) : "Urgent: {$n} problems",
            'Local Goods found '.$n.' urgent '.Str::plural('problem', $n).'.', $sections);
    }

    /** @param  Collection<int, AlertProblem>  $problems */
    private static function whatComesNext(Collection $problems): string
    {
        $notices = $problems->filter(fn (AlertProblem $p) => $p->kind->isNotice())->count();
        $rest = $problems->count() - $notices;

        return match (true) {
            $rest === 0 => 'This is the only email about '.($notices === 1 ? 'this' : 'these').'. It stays in the daily summary for a day.',
            $notices > 0 => 'You will get one more email about each problem, when it is fixed, but none about the account changes. Until then it is in the daily summary.',
            default => ($rest === 1 ? 'You will get one more email about this, when it is fixed.' : 'You will get one more email about each, when it is fixed.').' Until then it is in the daily summary.',
        };
    }

    /** @param  Collection<int, AlertProblem>  $problems */
    public static function fixed(Collection $problems): AlertEmail
    {
        $n = $problems->count();

        return new AlertEmail($n === 1 ? $problems->first()->kind->fixedSubject() : "Fixed: {$n} problems",
            $n === 1 ? '1 problem is fixed. Nothing for you to do.' : "{$n} problems are fixed. Nothing for you to do.",
            $problems->map(fn (AlertProblem $p) => [
                'heading' => $p->kind->title(),
                'lines' => array_values(array_filter([
                    $p->place === null ? null : 'Where: '.$p->place.'.',
                    'Started: '.self::time($p->first_seen_at).'.',
                    'Clear since: '.self::time($p->clear_since).'.',
                    $p->kind->howFixed(),
                ])),
                'link' => null,
            ])->all());
    }

    public static function sample(): AlertEmail
    {
        return new AlertEmail('Sample alert: nothing is wrong', 'You asked for this sample on the Alerts page. Nothing is wrong.', [
            ['heading' => 'This is where the problem would be', 'lines' => ['A real alert says what is wrong here.', 'Started: '.self::time(now()).'.', 'What to do: nothing. If you can read this, alert emails reach you.'], 'link' => route('admin.alerts')],
        ]);
    }

    /** "Sun, Dec 27, 2:10 PM Eastern" */
    public static function time(CarbonInterface $at): string
    {
        return $at->toImmutable()->setTimezone(config('alerts.timezone'))->format('D, M j, g:i A').' Eastern';
    }
}
