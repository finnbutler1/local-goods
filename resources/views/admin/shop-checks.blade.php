@php
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $when = fn ($time) => $time->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A');
@endphp
<x-app-shell title="Shop Checks" active="shop-checks">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Shop Checks</x-station-sign>
        <h1 class="page-title">Shop Checks</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">You confirm each shop before it goes live</p>
        <p class="page-lede">The BID approved these shops, and Stripe can pay them. Local Goods can't read the business name a shop gave Stripe, so a person compares it.</p>
    </header>

    <section aria-labelledby="waiting-heading" class="space-y-4">
        <h2 id="waiting-heading" class="stop-subtitle">Waiting for you</h2>
        @forelse ($waiting as $shop)
            <x-card class="space-y-1" data-shop-waiting>
                <h3 class="text-xl font-bold">{{ $shop->name }}</h3>
                <p>{{ $shop->address }}</p>
                <p class="text-sm text-muted">{{ $shop->isSettingUp() ? 'New shop, not live yet.' : 'Live shop. It can keep selling, but its payouts wait.' }} Waiting since {{ $when($shop->confirmation_needed_at) }} (DC time).</p>
                <p><a href="{{ route('admin.shop-checks.show', $shop) }}" class="tap-target {{ $link }}">Check {{ $shop->name }}</a></p>
            </x-card>
        @empty
            <p class="text-muted">No shop is waiting.</p>
        @endforelse
    </section>

    @if ($done->isNotEmpty())
        <section aria-labelledby="done-heading" class="space-y-3">
            <h2 id="done-heading" class="stop-subtitle">Confirmed lately</h2>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($done as $change)
                    <li><a href="{{ route('admin.shop-checks.show', $change->merchant) }}" class="{{ $link }}">{{ $change->merchant->name }}</a>, {{ $when($change->created_at) }} (DC time), by {{ $change->who() }}</li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
</x-app-shell>
