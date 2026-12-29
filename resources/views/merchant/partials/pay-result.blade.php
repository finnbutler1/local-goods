{{-- How a payment just taken at the counter stands, read from the saved payment (App\Support\PaymentStatus). --}}
@php use App\Support\Money; use App\Support\PaymentStatus; $status = PaymentStatus::of($payment); @endphp
<div @class(['rounded-2xl border-2 p-4', $class ?? '', 'border-ok bg-ok-bg text-ok' => $status->isApproved(), 'border-hold bg-hold-bg text-hold' => ! $status->isApproved()]) data-pay-result="{{ $status->key }}" data-pay-result-id="{{ $payment->id }}">
    <p class="font-display text-2xl font-semibold" data-pay-result-heading>{{ $status->heading() }}</p>
    <p class="tabular mt-1 text-lg font-semibold text-ink">{{ Money::format($payment->amount_cents) }} · {{ $payment->employee->initials() }}</p>
    @if ($for = $payment->itemsSummary()) <p class="text-ink" data-items>{{ $for }}</p> @endif
    @include('partials.tax-breakdown', ['tax' => $payment->taxBreakdown(), 'compact' => true, 'class' => 'text-sm text-ink'])
    @if ($status->shopNext() !== '') <p class="mt-2 text-lg font-bold text-ink">{{ $status->shopNext() }}</p> @endif
    <p class="mt-1 text-ink">{{ $status->shopCharged() }}</p>
    @if ($time = $status->reviewTime()) <p class="mt-1 text-ink" data-review-time>{{ $time }}</p> @endif
</div>
