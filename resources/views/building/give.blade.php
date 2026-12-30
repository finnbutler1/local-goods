{{-- Give credits, step 1 of 2 (ADR 0062): what for, and who. The next page is the list to check. --}}
@php
    use App\Support\Money;
    $why = fn ($r) => match (true) { $r->hasOptedOutOfCredits() => 'opted out', ! $receiving->has($r->id) => 'no access', default => null };
    $picked = array_map('strval', old('resident_ids', []));
@endphp
<x-app-shell title="Give Credits" active="give" :context="collect([$building->name, $building->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Building · {{ $building->name }}</x-station-sign>
        <h1 class="page-title">Give Credits</h1>
        <p class="page-lede">Choose what for and who. You check the list on the next page: nobody gets anything until you approve it.</p>
        <p class="mt-2"><a href="{{ route('building.monthly') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Repeat last month's credits instead</a></p>
    </header>

    @if ($givingPaused)
        <p class="ledger-note text-sm" data-giving-paused><span class="font-semibold">Giving credits is paused.</span> {{ $givingPaused }}</p>
    @elseif ($residents->isEmpty())
        <p class="ledger-note border-dashed text-muted">No residents yet. <a href="{{ route('building.residents') }}" class="font-semibold text-primary underline underline-offset-4">Add residents</a></p>
    @else
        <form method="POST" action="{{ route('building.give.preview') }}" data-busy="Checking…" class="max-w-2xl space-y-8">
            @csrf
            <x-error-summary :fields="['occasion' => ['What for', 'give-occasion'], 'who' => ['Who', 'give-who'], 'resident_ids' => ['Who', 'give-who']]" />
            <fieldset id="give-occasion" class="space-y-2">
                <legend class="text-xl font-bold tracking-tight">What for?</legend>
                @foreach ($occasions as $occasion)
                    <label class="flex min-h-11 items-center gap-3">
                        <input type="radio" name="occasion" value="{{ $occasion->value }}" required class="size-5 accent-primary" @checked(old('occasion', $asked?->value) === $occasion->value)>
                        <span>{{ $occasion->label() }}: <strong class="tabular">{{ Money::format($building->occasionCents($occasion)) }}</strong> each</span>
                    </label>
                @endforeach
                <p class="text-sm text-muted">Everyone gets the same amount for the same occasion. <a href="{{ route('building.home') }}#amounts" class="font-semibold text-primary underline underline-offset-4">Change the amounts</a></p>
            </fieldset>
            <fieldset id="give-who" class="space-y-2">
                <legend class="text-xl font-bold tracking-tight">Who?</legend>
                <label class="flex min-h-11 items-center gap-3">
                    <input type="radio" name="who" value="some" required class="size-5 accent-primary" @checked(old('who', 'some') === 'some')>
                    <span>Only the residents I tick (the newest are first)</span>
                </label>
                <ul class="grid max-h-72 grid-cols-1 gap-1 overflow-y-auto rounded-xl border-2 border-edge px-3 py-2 sm:grid-cols-2" aria-label="Residents">
                    @foreach ($residents as $resident)
                        <li>
                            <label class="flex min-h-11 items-center gap-3 @if ($why($resident)) text-muted @endif">
                                <input type="checkbox" name="resident_ids[]" value="{{ $resident->id }}" class="size-5 accent-primary" @checked(! $why($resident) && in_array((string) $resident->id, $picked, true)) @disabled($why($resident))>
                                <span class="tabular">{{ $resident->publicLabel() }}@if ($why($resident)) · {{ $why($resident) }}@endif</span>
                            </label>
                        </li>
                    @endforeach
                </ul>
                <label class="flex min-h-11 items-center gap-3">
                    <input type="radio" name="who" value="all" class="size-5 accent-primary" @checked(old('who') === 'all')>
                    <span>Everyone who can receive credits ({{ $receiving->count() }})</span>
                </label>
            </fieldset>
            <x-button type="submit" variant="accent" class="max-sm:w-full">Check the list</x-button>
        </form>
    @endif
</div>
</x-app-shell>
