{{-- Local Goods is checking this shop (ADR 0058), in plain words. $shop: a Merchant that waits. --}}
@php $note = \App\Services\Districts\ShopConfirmations::noteFor($shop); @endphp
<div class="ledger-note space-y-2" data-shop-being-checked>
    <p>
        <span class="font-semibold">Local Goods is checking your shop.</span>
        @if ($shop->isSettingUp())
            Stripe is ready. Before your shop goes live, a person at Local Goods looks at your details.
        @else
            Your details changed, so a person at Local Goods looks at them again. You can keep taking payments. The money is owed to you, and we send it when the check is done.
        @endif
        @if ($note === null) You don't need to do anything. We may call the shop. @endif
    </p>
    @if ($note !== null)
        <p data-shop-check-note><span class="font-semibold">We need something from you:</span> {{ $note }}</p>
        <p><a href="{{ route('contact') }}" class="font-semibold text-primary underline underline-offset-4">Write to us</a></p>
    @endif
</div>
