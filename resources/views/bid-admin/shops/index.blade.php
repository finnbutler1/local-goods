@php
    use App\Models\MerchantChangeRequest;
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
@endphp
<x-app-shell title="Shops" active="shops">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Shops</x-station-sign>
        <h1 class="page-title">Shops</h1>
        <p class="page-lede">Every shop approved to take Local Goods credits, and where it stands. Open one to suspend it or to open it again.</p>
    </header>

    @if ($shops->isEmpty())
        <p class="ledger-note text-muted">No approved shops yet.</p>
    @else
        <x-rtable sticky label="Shops table">
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Approved shops, suspended ones first</caption>
                <thead class="border-b border-line/70 text-sm text-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 font-semibold sm:px-6">Shop</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Status</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Payouts</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Address</th>
                        <th scope="col" class="px-5 py-3 font-semibold"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line/70">
                    @foreach ($shops as $shop)
                        <tr class="card-link" data-shop-row="{{ $shop->id }}">
                            <td data-primary class="px-5 py-3 sm:px-6"><span class="font-semibold">{{ $shop->name }}</span>@if ($everyDistrict)<span class="block text-sm text-muted">{{ $shop->district?->name }}</span>@endif</td>
                            <td data-label="Status" class="px-5 py-3"><x-badge :tone="$shop->isTakingSales() ? 'ok' : ($shop->suspended_at ? 'hold' : 'neutral')" :wrap="true">{{ $shop->statusLabel() }}</x-badge>@if ($changes->has($shop->id))<span class="mt-1 block text-sm font-semibold text-hold" data-change-waiting>{{ MerchantChangeRequest::KINDS[$changes[$shop->id]] }} waiting for you</span>@endif</td>
                            <td data-label="Payouts" class="px-5 py-3">{{ $shop->payouts_paused_at ? 'Paused' : ($shop->confirmation_needed_at ? 'Wait for a check' : 'Not paused') }}</td>
                            <td data-label="Address" class="px-5 py-3">{{ $shop->address ?? 'None' }}</td>
                            <td data-label="" class="px-5 py-3"><a href="{{ route('bid-admin.shops.show', $shop) }}" class="stretched-link tap-target {{ $link }}">Open<span class="sr-only"> {{ $shop->name }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
    @endif
</div>
</x-app-shell>
