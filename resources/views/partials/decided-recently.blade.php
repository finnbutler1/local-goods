{{-- Payments that waited for a person and were decided in the last 7 days (App\Services\Reviews\PaymentDecisions). Nothing when there are none. --}}
@if ($decided->isNotEmpty())
<section aria-labelledby="decided-heading" class="{{ $class ?? '' }} scroll-mt-24" data-decided-recently>
    <x-station-sign heading-id="decided-heading">Decided recently</x-station-sign>
    <p class="mt-2 text-sm text-muted">Payments that waited for a person, from the last {{ \App\Services\Reviews\PaymentDecisions::RECENT_DAYS }} days.</p>
    <ul class="ruled-rows mt-3 border-t-0">
        @foreach ($decided as $row)
            <li data-decided="{{ $row['id'] }}">
                <p class="break-words">{{ $row['text'] }}</p>
                <p class="text-sm text-muted">Decided {{ $row['at'] }}</p>
            </li>
        @endforeach
    </ul>
</section>
@endif
