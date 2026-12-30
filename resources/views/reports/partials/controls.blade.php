{{-- Which month or quarter, print, and the same report as a spreadsheet. --}}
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
