{{-- Straight to the amount at a shop paid lately (ADR 0059). $short: one row, for Explore. --}}
@php $short ??= false; @endphp
@if ($payAgain->isNotEmpty())
    <nav aria-labelledby="pay-again-heading" data-pay-again>
        <h2 id="pay-again-heading" @class(['font-semibold', 'text-sm whitespace-nowrap' => $short])>Pay in person again at</h2>
        <ul @class(['flex gap-2', $short ? 'mt-1' : 'mt-2 flex-wrap'])>
            @foreach ($payAgain as $place)
                <li><x-button :href="\App\Support\PayPage::form(\App\Support\PayPage::IN_PERSON, $place->id)" variant="secondary" :size="$short ? 'sm' : 'md'" @class(['bg-surface', 'whitespace-nowrap' => $short])><span class="sr-only">Pay in person again at </span>{{ $place->name }}</x-button></li>
            @endforeach
        </ul>
    </nav>
@endif
