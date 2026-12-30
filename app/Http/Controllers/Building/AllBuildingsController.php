<?php

namespace App\Http\Controllers\Building;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Buildings\AllBuildings;
use App\Services\Buildings\ManagedBuildings;
use App\Services\Reports\Period;
use App\Support\CurrentOrganization;
use App\Support\HonestyLabels;
use App\Support\Money;
use App\Support\SpreadsheetCell;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Every building this person manages, side by side, with a combined total (ADR 0062). Reads only. */
class AllBuildingsController extends Controller
{
    public function show(Request $request, CurrentOrganization $current): View
    {
        [$period, $choices, $all] = $this->read($request->user(), $request->query('period'));

        return view('building.all', compact('period', 'choices', 'all') + ['open' => $period->isOpen(now()), 'honesty' => HonestyLabels::reportNotice($current->employer()?->district)]);
    }

    public function csv(Request $request, CurrentOrganization $current): StreamedResponse
    {
        [$period, , $all] = $this->read($request->user(), $request->query('period'));
        $honesty = HonestyLabels::reportNotice($current->employer()?->district);

        return response()->streamDownload(function () use ($period, $all, $honesty) {
            $out = fopen('php://output', 'w');
            $value = fn (string $figure, int|string|null $v) => $v !== null && AllBuildings::FIGURES[$figure][1] === 'dollars' ? Money::toDollars($v) : AllBuildings::show($figure, $v);
            $rows = [['Period', 'Figure', ...array_column($all['buildings'], 'name'), 'All shown buildings', 'Note'], [$period->label(), 'What this is', $honesty]];
            foreach (AllBuildings::FIGURES as $figure => [$label, , $hides, $note]) {
                $rows[] = [$period->label(), $label, ...array_map(fn (array $b) => $value($figure, $b['values'][$figure]), $all['buildings']), $value($figure, $all['total'][$figure]),
                    trim($note.($hides && $all['left_out'] !== [] ? ' The total leaves out '.implode(', ', $all['left_out']).'.' : ''))];
            }
            foreach ($all['kinds'] as $kind) {
                $rows[] = [$period->label(), 'Spent on: '.$kind['label'], ...array_fill(0, count($all['buildings']), ''), Money::toDollars($kind['cents']), ''];
            }
            foreach ($rows as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }
            fclose($out);
        }, 'all-buildings-'.$period->key.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{Period, list<Period>, array<string, mixed>} */
    private function read(User $user, mixed $asked): array
    {
        $buildings = new AllBuildings(ManagedBuildings::of($user));
        $choices = $buildings->choices();
        $period = Period::pick($asked, $choices, $buildings->clock());

        return [$period, $choices, $buildings->for($period)];
    }
}
