{{-- Payments a person still has to look at, oldest first (ADR 0059). Never why. --}}
@if ($waiting->isNotEmpty())
<section aria-labelledby="waiting-heading" data-waiting-payments>
    <x-station-sign heading-id="waiting-heading">Waiting for a person</x-station-sign>
    <ul class="ruled-rows mt-3 border-t-0">
        @foreach ($waiting as $payment)
            @php $status = \App\Support\PaymentStatus::of($payment); @endphp
            <li data-waiting="{{ $payment->id }}">
                <p class="font-bold break-words">{{ $payment->merchant->name }} · <span class="tabular">{{ \App\Support\Money::format($payment->amount_cents) }}</span></p>
                <p class="text-sm">{{ $status->employeeCharged() }}</p>
                @if ($time = $status->reviewTime()) <p class="text-sm text-muted" data-review-time>{{ $time }}</p> @endif
            </li>
        @endforeach
    </ul>
</section>
@endif
