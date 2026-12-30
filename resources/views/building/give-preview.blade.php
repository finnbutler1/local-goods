{{-- Give credits, step 2 of 2 (ADR 0062): exactly who gets what. Approving gives this list or nothing. --}}
@php
    use App\Services\Buildings\BuildingGifts;
    use App\Support\Money;
    $gets = fn (array $row) => in_array($row['status'], BuildingGifts::GETS_IT, true);
    $says = [
        BuildingGifts::READY => 'Ready',
        BuildingGifts::AGAIN => 'Already got one this month',
        BuildingGifts::HAD_MOVE_IN => 'Already had a move-in gift: gets nothing',
        BuildingGifts::HAD_MONTH => 'Already got this month\'s: gets nothing',
        BuildingGifts::LEFT => 'Moved out: gets nothing',
        BuildingGifts::OPTED_OUT => 'Opted out: gets nothing',
        BuildingGifts::NO_ACCESS => 'No access to their wallet: gets nothing',
    ];
    $short = max(0, $list['total'] - $list['ready_cents']);
    $mayGive = $list['people'] > 0 && $short === 0 && ! $givingPaused;
@endphp
<x-app-shell title="Check the List" active="give" :context="collect([$building->name, $building->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-8">
    <header>
        <x-station-sign as="p">Building · {{ $building->name }}</x-station-sign>
        <h1 class="page-title">Check the List</h1>
        <p class="page-lede" data-preview-total>
            {{ $list['occasion']->label() }}: {{ Money::format($list['cents']) }} each to {{ $list['people'] === 1 ? '1 resident' : $list['people'].' residents' }}, {{ Money::format($list['total']) }} in all.
            Nothing has been given yet.
        </p>
    </header>

    <x-rtable label="Who gets credits" sticky>
        <table data-rtable="stack" class="w-full text-left sm:[&_td]:border-b sm:[&_td]:border-line sm:[&_td]:py-3">
            <caption class="sr-only">Who gets credits</caption>
            <thead><tr><th scope="col">Resident</th><th scope="col">Gets</th><th scope="col">Note</th></tr></thead>
            <tbody>
                @foreach ($list['rows'] as $row)
                    <tr data-gift-row="{{ $row['status'] }}">
                        <td data-primary class="tabular">{{ $row['resident']->publicLabel() }}</td>
                        <td data-label="Gets" class="tabular">{{ $gets($row) ? Money::format($list['cents']) : '—' }}</td>
                        <td data-label="Note">@if ($row['status'] === BuildingGifts::AGAIN)<x-badge tone="hold" :wrap="true">{{ $says[$row['status']] }}</x-badge>@else{{ $says[$row['status']] }}@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-rtable>

    <x-card class="max-w-xl space-y-4">
        <dl class="space-y-2">
            <div class="flex justify-between gap-4"><dt>In all</dt><dd class="money tabular font-bold">{{ Money::format($list['total']) }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Left to give now</dt><dd class="tabular">{{ Money::format($list['ready_cents']) }}</dd></div>
        </dl>
        @if ($list['people'] === 0)
            <p class="rounded-lg bg-hold-bg px-3 py-2 text-hold">{{ BuildingGifts::NOBODY_LEFT }}</p>
        @elseif ($givingPaused)
            <p class="rounded-lg bg-hold-bg px-3 py-2 text-hold">{{ $givingPaused }}</p>
        @elseif ($short > 0)
            <p class="rounded-lg bg-hold-bg px-3 py-2 text-hold">You need {{ Money::format($short) }} more in credits. <a href="{{ route('building.home', ['buy' => Money::toDollars($short)]) }}#buy" class="font-semibold underline underline-offset-4">Buy the missing {{ Money::format($short) }}</a>. It only fills in the form: you decide there.</p>
        @endif
        @if ($mayGive)
            <form method="POST" action="{{ route('building.give.store') }}" data-busy="Giving credits…" class="space-y-4">
                @csrf
                <x-request-key action="building-gift" />
                <input type="hidden" name="occasion" value="{{ $list['occasion']->value }}">
                <input type="hidden" name="seen" value="{{ $list['seen'] }}">
                @foreach ($list['rows'] as $row)<input type="hidden" name="resident_ids[]" value="{{ $row['resident']->id }}">@endforeach
                @if ($list['again'] > 0)
                    <label class="flex min-h-11 items-center gap-3 font-semibold">
                        <input type="checkbox" name="again" value="1" required class="size-5 accent-primary">
                        <span>Yes, give {{ $list['again'] === 1 ? '1 resident' : $list['again'].' residents' }} another {{ strtolower($list['occasion']->shortLabel()) }} gift this month</span>
                    </label>
                @endif
                <x-button type="submit" variant="accent" class="max-sm:w-full">Give {{ Money::format($list['total']) }}</x-button>
                <p class="text-sm text-muted">Everyone on the list gets their credits at once, or nobody does.</p>
            </form>
        @endif
        <p><a href="{{ route('building.give', ['for' => $list['occasion']->value]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Go back and change it</a></p>
    </x-card>
</div>
</x-app-shell>
