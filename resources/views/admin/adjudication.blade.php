@php
    $when = fn ($t) => $t ? $t->setTimezone('America/New_York')->format('M j, g:i A') : '—';
    $select = 'block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2.5 focus-visible:border-primary';
    $retired = \App\Models\AdjudicationSet::retired();
@endphp

<x-app-shell title="Adjudication" active="adjudication" context="Local Goods platform">
<div class="mx-auto max-w-6xl space-y-10">
    <header class="max-w-3xl">
        <x-station-sign as="p">Platform admin</x-station-sign>
        <h1 class="page-title">Adjudication</h1>
        <p class="mt-3 text-xl font-semibold text-ink">Blind adjudication</p>
        <p class="mt-3 text-lg text-muted">
            Named BID and contest-judge reviewers vote, blind, on the eval cases where your label and the AI disagree.
            The same number of cases where you agreed are mixed in as controls, so nobody can tell which cases are disputed.
            Adjudicators see only the facts of each case: never your label or note, the AI's call, or anyone else's vote.
            Results are reported on their own and never change your labels or the headline numbers.
        </p>
        @if ($retired)
            <p class="mt-3 text-lg font-semibold text-ink">Retired: voting has closed and this page is read-only. Everything stored is shown below, unchanged (ADR 0041).</p>
        @endif
    </header>

    <div aria-live="polite">
        @if ($errors->any())
            <p class="rounded-2xl border-2 border-hold bg-hold-bg p-4 font-semibold text-hold">Nothing changed: {{ $errors->first() }}</p>
        @endif
    </div>

    @if ($draft)
        <section aria-labelledby="draft-heading" class="space-y-5">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="max-w-2xl">
                    <h2 id="draft-heading" class="text-2xl font-semibold text-primary">Draft: version {{ $draft->version }}</h2>
                    <p class="mt-1 text-muted">
                        {{ $draftCases->where('kind', 'disputed')->count() }} disputed and {{ $draftCases->where('kind', 'control')->count() }} control cases.
                        Facts and labels come from the eval run of {{ $draft->source_run ? \Illuminate\Support\Carbon::parse($draft->source_run)->format('M j, Y g:i A') : 'the latest run' }}
                        (prompt <code>{{ $draft->prompt_version }}</code>).
                    </p>
                </div>
                @unless ($retired)
                    @php $publish = \App\Support\Confirmations::publishAdjudication($draft); @endphp
                    <form method="POST" action="{{ route('admin.adjudication.publish') }}" data-busy="Publishing…" id="{{ $publish->formId() }}">
                        @csrf
                        <x-button type="submit" variant="accent" data-confirm="{{ $publish->dialogId() }}">Publish and lock</x-button>
                    </form>
                    <x-confirm :confirmation="$publish" />
                @endunless
            </div>

            @foreach (['disputed' => 'Disputed cases (your label and the AI disagree)', 'control' => 'Blind controls (you and the AI agree)'] as $kind => $title)
                @php $rows = $draftCases->where('kind', $kind); @endphp
                <div>
                    <h3 class="text-xl font-semibold">{{ $title }} <span class="text-muted">({{ $rows->count() }})</span></h3>
                    @foreach ($kind === 'disputed' ? $rows->groupBy('split')->sortKeys() : ['' => $rows] as $split => $group)
                        @if ($split !== '')
                            <h4 class="mt-3 font-sans text-sm font-semibold uppercase tracking-widest text-muted">{{ $splits[$split] ?? $split }}</h4>
                        @endif
                        <x-rtable sticky :card="false" class="mt-2" label="{{ $title }} table">
                            <table data-rtable="stack" class="tabular w-full min-w-2xl rounded-2xl bg-surface text-left ring-1 ring-line/70">
                                <caption class="sr-only">{{ $title }} {{ $split !== '' ? '('.($splits[$split] ?? $split).')' : '' }}</caption>
                                <thead>
                                    <tr class="bg-band/60 text-sm text-muted">
                                        <th scope="col" class="px-4 py-2">Case</th>
                                        <th scope="col" class="px-4 py-2">Split</th>
                                        <th scope="col" class="px-4 py-2">Redemption</th>
                                        <th scope="col" class="px-4 py-2">Your label</th>
                                        <th scope="col" class="px-4 py-2">AI</th>
                                        <th scope="col" class="px-4 py-2"><span class="sr-only">Remove</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($group as $case)
                                        <tr class="border-t border-line/70">
                                            <th scope="row" data-primary class="px-4 py-2 font-semibold">{{ $case->case_id }}</th>
                                            <td data-label="Split" class="px-4 py-2">{{ $splits[$case->split] ?? $case->split }}</td>
                                            <td data-label="Redemption" class="px-4 py-2">${{ $case->facts['amount'] }} at {{ $case->facts['merchant'] }}, {{ $case->facts['local_time'] }}</td>
                                            <td data-label="Your label" class="px-4 py-2">{{ $case->my_label }}</td>
                                            <td data-label="AI" class="px-4 py-2">{{ $case->ai_label }}</td>
                                            <td data-label="" class="px-4 py-2 text-right">
                                                @unless ($retired)
                                                    @php $removeCase = \App\Support\Confirmations::removeAdjudicationCase($case); @endphp
                                                    <form method="POST" action="{{ route('admin.adjudication.cases.destroy', $case) }}" data-busy="Removing…" id="{{ $removeCase->formId() }}">
                                                        @csrf @method('DELETE')
                                                        <x-button type="submit" variant="ghost" size="sm" data-confirm="{{ $removeCase->dialogId() }}">Remove<span class="sr-only"> {{ $case->case_id }}</span></x-button>
                                                    </form>
                                                    <x-confirm :confirmation="$removeCase" />
                                                @endunless
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" data-label="" class="px-4 py-3 text-muted">None.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </x-rtable>
                    @endforeach
                </div>
            @endforeach

            @if ($addable !== [] && ! $retired)
                <form method="POST" action="{{ route('admin.adjudication.cases.store') }}" data-busy="Adding…" class="flex max-w-xl flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                    @csrf
                    <x-error-summary class="sm:basis-full" :fields="['case_id' => 'Add a case']" />
                    <x-field name="case_id" label="Add a case" class="grow">
                        <select id="case_id" name="case_id" class="{{ $select }}">
                            @foreach ($addable as $c)
                                <option value="{{ $c['case_id'] }}">{{ $c['case_id'] }} ({{ $c['kind'] }}, {{ $splits[$c['split']] ?? $c['split'] }}): ${{ $c['facts']['amount'] }} at {{ $c['facts']['merchant'] }}</option>
                            @endforeach
                        </select>
                    </x-field>
                    <x-button type="submit" variant="secondary">Add</x-button>
                </form>
            @endif
        </section>
    @elseif (! $current && ! $retired)
        <x-card as="section" aria-labelledby="start-heading">
            <h2 id="start-heading" class="text-2xl font-semibold text-primary">Build the adjudication set</h2>
            <p class="mt-2 max-w-2xl text-muted">
                Starts a draft with every eval case where your label and the AI disagree, in every split,
                plus the same number of agreed cases picked at random as blind controls. You can change it before publishing.
            </p>
            <form method="POST" action="{{ route('admin.adjudication.store') }}" data-busy="Building the set…" class="mt-4">
                @csrf
                <x-button type="submit">Build the draft</x-button>
            </form>
        </x-card>
    @endif

    @if ($current)
        <section aria-labelledby="current-heading" class="space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="max-w-2xl">
                    <h2 id="current-heading" class="text-2xl font-semibold text-primary">
                        Version {{ $current->version }}
                        <x-badge :tone="$current->isOpen() ? 'ok' : 'neutral'" class="ml-2 align-middle font-sans">{{ $current->isOpen() ? 'Voting open' : 'Closed' }}</x-badge>
                    </h2>
                    <p class="mt-1 text-muted">
                        Published {{ $when($current->published_at) }}{{ $current->closed_at ? ', closed '.$when($current->closed_at) : '' }}.
                        Locked: {{ $current->cases()->where('kind', 'disputed')->count() }} disputed and {{ $current->cases()->where('kind', 'control')->count() }} control cases.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($current->isOpen())
                        @php $closeVoting = \App\Support\Confirmations::closeVoting(); @endphp
                        <form method="POST" action="{{ route('admin.adjudication.close') }}" data-busy="Closing voting…" id="{{ $closeVoting->formId() }}">
                            @csrf
                            <x-button type="submit" variant="danger" data-confirm="{{ $closeVoting->dialogId() }}">Close voting</x-button>
                        </form>
                        <x-confirm :confirmation="$closeVoting" />
                    @endif
                    @unless ($draft || $retired)
                        <form method="POST" action="{{ route('admin.adjudication.store') }}" data-busy="Building the set…">
                            @csrf
                            <x-button type="submit" variant="secondary">Start version {{ $current->version + 1 }}</x-button>
                        </form>
                    @endunless
                </div>
            </div>

            @include('admin.partials.adjudication-participants')
        </section>

        @if ($adjudication)
            @include('partials.adjudication-results', ['adjudicationSet' => $current, 'showNames' => true, 'showCases' => true])
        @else
            <p class="text-muted">{{ $retired ? 'No reviewer submitted a batch.' : 'Results appear here once a reviewer submits their first batch.' }}</p>
        @endif
    @endif
</div>
</x-app-shell>
