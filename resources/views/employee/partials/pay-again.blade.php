{{-- Straight to the amount at a shop paid lately (ADR 0059). --}}
@if ($payAgain->isNotEmpty())
    <nav aria-labelledby="pay-again-heading" data-pay-again>
        <h2 id="pay-again-heading" class="font-semibold">Pay in person again at</h2>
        <ul class="mt-2 flex flex-wrap gap-2">
            @foreach ($payAgain as $place)
                <li><x-button :href="\App\Support\PayPage::form(\App\Support\PayPage::IN_PERSON, $place->id)" variant="secondary" class="bg-surface"><span class="sr-only">Pay in person again at </span>{{ $place->name }}</x-button></li>
            @endforeach
        </ul>
    </nav>
@endif
