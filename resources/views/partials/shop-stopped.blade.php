{{-- Suspended, closed, or payouts paused (ADR 0058), for the shop itself. $shop: a Merchant. Employees never see the reason. --}}
@php
    use App\Models\MerchantStatusChange as Change;
    use App\Services\Districts\ShopStatus;
@endphp
@if ($shop->left_at !== null || $shop->suspended_at !== null)
    <div class="ledger-note max-w-3xl space-y-2" data-shop-stopped>
        <p><span class="font-semibold">{{ $shop->left_at !== null ? 'Your shop is closed on Local Goods.' : 'Your shop is suspended.' }}</span>
            Employees can't spend credits here, and pay codes don't work.</p>
        <p><span class="font-semibold">Why:</span> {{ ShopStatus::reasonFor($shop, $shop->left_at !== null ? Change::CLOSED : Change::SUSPENDED) }}</p>
        <p>What you have already earned is still owed to you{{ $shop->payouts_paused_at === null ? ' and still paid' : '' }}. A payment waiting for a person is still decided by a person. You can still see your sales and ask for refunds.</p>
        <p><a href="{{ route('contact') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Write to us</a>{{ $shop->left_at !== null ? '' : ' if you think this is wrong' }}.</p>
    </div>
@endif
@if ($shop->payouts_paused_at !== null)
    <div class="ledger-note max-w-3xl space-y-2" data-payouts-paused>
        <p><span class="font-semibold">Payouts to you are paused.</span> Nothing is lost: everything you earned is written down as owed to you, and we send it when payouts start again.</p>
        <p><span class="font-semibold">Why:</span> {{ ShopStatus::reasonFor($shop, Change::PAYOUTS_PAUSED) }}</p>
    </div>
@endif
