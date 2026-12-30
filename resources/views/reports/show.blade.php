{{-- One impact report (ADR 0060): an employer's, the district's or a shop's.
     Everything comes from the Report object, as in its CSV. Made to print on
     one or two pages, in black and white too: every bar has an outline and
     its number in words. --}}
@php
    use App\Services\Reports\Report;
    $key = $report->period->key;
    // A demo report has one notice, its own: on paper the header's, the sandbox bar's and the footer's go.
    $demo = $report->honesty !== \App\Support\HonestyLabels::realLine();
    // A building's report is the whole page: one heading, its own, with the choices under it (ADR 0062).
    $building ??= false;
    [$heading, $subheading] = $building ? ['h1', 'h2'] : ['h2', 'h3'];
@endphp
<x-app-shell :title="$building ? $report->title : 'Reports'" active="reports" :context="$context ?? $report->organization" :print-notice="! $demo">
@unless ($building)
<div class="mx-auto mb-8 max-w-4xl space-y-6 print-hide">
    <header>
        <h1 class="page-title">Reports</h1>
        @if ($district ?? false)
            <x-viewing-district />
        @endif
        <p class="page-lede">{{ $lede }}</p>
    </header>
    @include('reports.partials.controls')
</div>
@endunless

<article @class(['report mx-auto max-w-4xl space-y-8', 'report-building' => $building]) aria-labelledby="report-title" data-report @if ($demo) data-one-notice @endif>
    <header>
        <x-logo class="print-only mb-2" />
        <{{ $heading }} id="report-title" class="report-title text-3xl font-bold tracking-tight text-ink">{{ $report->title }}</{{ $heading }}>
        <p class="mt-1 text-lg font-semibold">{{ $report->organization }} · <span data-report-period>{{ $report->period->label() }}</span></p>
        <p class="mt-3 max-w-[46rem] text-lg text-ink" data-report-summary>{{ $report->summary }}</p>
        <p class="mt-3 inline-block border border-frame px-2 py-1 text-sm font-semibold text-ink" data-report-honesty>{{ $report->honesty }}</p>
        <p class="mt-3 max-w-[46rem] text-sm" data-report-status>{{ $report->status }}</p>
    </header>
    @if ($building)
        <div class="space-y-3 print-hide">
            @include('reports.partials.controls')
            @if ($allBuildings ?? false)
                <p><a href="{{ route('building.all', ['period' => $key]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">All your buildings, side by side</a></p>
            @endif
        </div>
    @endif

    @foreach ($report->sections as $n => $section)
        <section aria-labelledby="report-{{ $n }}" class="report-section" data-report-section>
            <{{ $subheading }} id="report-{{ $n }}" class="stop-subtitle">{{ $section['heading'] }}</{{ $subheading }}>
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
    @if ($building)
        @include('building.partials.ai-notice')
    @endif
</article>
</x-app-shell>
