@php
    use App\Support\WaitingForAPerson;
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
@endphp
<x-app-shell title="Shops" active="shops">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Shops</x-station-sign>
        <h1 class="page-title">Shops</h1>
        <p class="page-lede">Every shop approved to take Local Goods credits, and where it stands. Open one to suspend it or to open it again.</p>
    </header>

    {{-- Every undecided one, however old: never cut off (WaitingForAPerson::changes). --}}
    <section aria-labelledby="waiting-changes-heading" data-waiting-changes="{{ $changes->count() }}">
        <h2 id="waiting-changes-heading" class="stop-subtitle text-2xl">New names and addresses waiting</h2>
        @if ($changes->isEmpty())
            <p class="mt-2 text-muted">None. When a shop asks to change its name or address, it waits here until a person decides.</p>
        @else
            <p class="mt-2 text-sm text-muted">{{ $changes->count() }} in all, the longest wait first. The shop keeps its old details until a BID or platform admin approves the new ones.</p>
            <ul class="entry-list mt-4">
                @foreach ($changes as $change)
                    <li class="card-link flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 px-1 py-3" data-change-waiting="{{ $change->id }}">
                        <span class="min-w-0"><span class="wrap-anywhere-safe font-semibold">{{ $change->merchant->name }}</span>@if ($everyDistrict)<span class="block text-sm text-muted">{{ $change->merchant->district?->name }}</span>@endif
                            <span class="block text-sm text-hold">{{ $change->kindLabel() }}, waiting {{ WaitingForAPerson::age($change->created_at) }}</span></span>
                        <a href="{{ route('bid-admin.shops.show', $change->merchant_id) }}#request-heading" class="stretched-link tap-target {{ $link }}">Look at it<span class="sr-only">: {{ $change->merchant->name }}, {{ mb_strtolower($change->kindLabel()) }}</span></a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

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
                            <td data-label="Status" class="px-5 py-3"><x-badge :tone="$shop->isTakingSales() ? 'ok' : ($shop->suspended_at ? 'hold' : 'neutral')" :wrap="true">{{ $shop->statusLabel() }}</x-badge>@if ($open = $changes->firstWhere('merchant_id', $shop->id))<span class="mt-1 block text-sm font-semibold text-hold">{{ $open->kindLabel() }} waiting, see above</span>@endif</td>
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
