{{-- On Pay: every shop, each a link to its own page with that way to pay open (ADR 0066). --}}
<div class="mt-5">
    <h3 id="{{ $id }}-heading" class="font-semibold">{{ $heading }}</h3>
    @if ($error) <p id="{{ $id }}-error" class="mt-1.5 text-sm font-semibold text-hold">{{ $error }}</p> @endif
    <p class="mt-1 text-sm text-muted">{{ \App\Support\PlacesToSpend::ORDER }}</p>
    <ul id="{{ $id }}" tabindex="-1" aria-labelledby="{{ $id }}-heading" class="ruled-rows mt-2 focus:outline-none">
        @forelse ($shops as $place)
            <li class="card-link">
                <a href="{{ \App\Support\PayPage::form($to, $place->id) }}" class="tap-target font-bold text-primary underline decoration-2 underline-offset-4 hover:decoration-accent stretched-link">{{ $place->name }}</a>
                <p class="text-sm text-muted">{{ $place->groupLabel() }}@if (filled($place->address)) · {{ $place->address }}@endif</p>
            </li>
        @empty
            <li class="text-muted">No shops are taking credits right now.</li>
        @endforelse
    </ul>
</div>
