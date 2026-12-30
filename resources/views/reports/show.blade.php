{{-- One impact report (ADR 0060): an employer's, the district's or a shop's.
     Everything comes from the Report object, as in its CSV. Made to print on
     one or two pages, in black and white too: every bar has an outline and
     its number in words. --}}
@php
    use App\Services\Reports\Report;
    $key = $report->period->key;
    // A demo report has one notice, its own: on paper the header's, the sandbox bar's and the footer's go.
    $demo = $report->honesty !== \App\Support\HonestyLabels::realLine();
@endphp
<x-app-shell title="Reports" active="reports" :context="$context ?? $report->organization" :print-notice="! $demo">
<div class="mx-auto mb-8 max-w-4xl space-y-6 print-hide">
    <header>
        <h1 class="page-title">Reports</h1>
        @if ($district ?? false)
            <x-viewing-district />
        @endif
        <p class="page-lede">{{ $lede }}</p>
        @if ($allBuildings ?? false)
            <p class="mt-2"><a href="{{ route('building.all', ['period' => $key]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">All your buildings, side by side</a></p>
        @endif
    </header>
    <div class="flex flex-wrap items-end gap-3">
        <form method="GET" action="{{ route($route) }}" class="flex max-w-full flex-wrap items-end gap-3">
            <div class="min-w-0 max-w-full">
                <label for="period" class="block text-sm font-semibold">Month or quarter</label>
                <select id="period" name="period" class="mt-1 block min-h-11 w-full max-w-full rounded-xl border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary">
                    @foreach (['Months' => false, 'Quarters' => true] as $group => $quarter)
                        <optgroup label="{{ $group }}">
                            @foreach ($choices as $choice)
                                @if ($choice->quarter === $quarter)
                                    <option value="{{ $choice->key }}" @selected($choice->key === $key)>{{ $choice->label() }}{{ $choice->isOpen(now()) ? '' : ', so far' }}</option>
                                @endif
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </div>
            <x-button type="submit" variant="secondary">Show</x-button>
        </form>
        <x-button data-print>Print or save as PDF</x-button>
        <a href="{{ route($route.'.csv', ['period' => $key]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Download as a spreadsheet (CSV)</a>
    </div>
</div>

<article class="report mx-auto max-w-4xl space-y-8" aria-labelledby="report-title" data-report @if ($demo) data-one-notice @endif>
    <header>
        <x-logo class="print-only mb-2" />
        <h2 id="report-title" class="report-title text-3xl font-bold tracking-tight text-ink">{{ $report->title }}</h2>
        <p class="mt-1 text-lg font-semibold">{{ $report->organization }} · <span data-report-period>{{ $report->period->label() }}</span></p>
        <p class="mt-3 max-w-[46rem] text-lg text-ink" data-report-summary>{{ $report->summary }}</p>
        <p class="mt-3 inline-block border border-frame px-2 py-1 text-sm font-semibold text-ink" data-report-honesty>{{ $report->honesty }}</p>
        <p class="mt-3 max-w-[46rem] text-sm" data-report-status>{{ $report->status }}</p>
    </header>

    @foreach ($report->sections as $n => $section)
        <section aria-labelledby="report-{{ $n }}" class="report-section" data-report-section>
            <h3 id="report-{{ $n }}" class="stop-subtitle">{{ $section['heading'] }}</h3>
            @if ($section['intro'])
                <p class="mt-1 max-w-[46rem] text-sm text-muted">{{ $section['intro'] }}</p>
            @endif

            @if ($section['lines'] === [])
            @elseif ($section['type'] === 'figures')
                <dl class="report-figures mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($section['lines'] as $line)
                        <div class="border border-frame p-4">
                            <dt class="text-sm font-semibold text-muted">{{ $line['label'] }}</dt>
                            <dd class="mt-1 text-2xl font-bold tabular">{{ Report::show($line) }}</dd>
                            @if ($line['note'])<dd class="mt-1 text-sm text-muted">{{ $line['note'] }}</dd>@endif
                        </div>
                    @endforeach
                </dl>
            @elseif ($section['type'] === 'bars')
                @php $most = max(1, ...array_map(fn ($line) => (int) $line['value'], $section['lines'])); @endphp
                <dl class="mt-3 space-y-3">
                    @foreach ($section['lines'] as $line)
                        <div>
                            <div class="flex flex-wrap justify-between gap-x-4">
                                <dt class="font-semibold">{{ $line['label'] }}</dt>
                                <dd class="tabular">{{ Report::show($line) }}</dd>
                            </div>
                            @if ((int) $line['value'] > 0)
                                <div aria-hidden="true" class="report-bar mt-1 h-4 border-2 border-ink bg-primary w-[{{ max(2, (int) round(100 * $line['value'] / $most)) }}%]"></div>
                            @endif
                            @if ($line['note'])<dd class="mt-1 text-sm text-muted">{{ $line['note'] }}</dd>@endif
                        </div>
                    @endforeach
                </dl>
            @else
                <dl class="mt-3 divide-y divide-line border-y border-frame">
                    @foreach ($section['lines'] as $line)
                        <div class="grid gap-x-6 py-2 sm:grid-cols-[1fr_auto]">
                            <dt class="font-semibold">{{ $line['label'] }}</dt>
                            <dd class="tabular sm:text-right">{{ Report::show($line) }}</dd>
                            @if ($line['note'])<dd class="text-sm text-muted sm:col-span-2">{{ $line['note'] }}</dd>@endif
                        </div>
                    @endforeach
                </dl>
            @endif
        </section>
    @endforeach
    @if ($building ?? false)
        @include('building.partials.ai-notice')
    @endif
</article>
</x-app-shell>
