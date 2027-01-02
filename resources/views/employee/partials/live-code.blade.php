{{-- The live pay code, wherever the person is when they need it: Explore, Pay and every shop page. --}}
<p class="print-only">Your pay code is not printed. Open the page on your phone to show it.</p>
@include('employee.partials.pay-code-card', [
    'code' => $liveCode->displayCode(),
    'spoken' => $liveCode->spokenCode(),
    'merchantName' => $liveCode->merchant->name,
    'amountCents' => $liveCode->amount_cents,
    'items' => $liveCode->itemsSummary(),
    'tax' => $liveCode->taxBreakdown(),
    'expiresAt' => $liveCode->expires_at,
    'statusUrl' => route('employee.pay-code.status', $liveCode),
    'resultUrl' => route('pay', ['pay_code' => $liveCode->id]),
    'cancelUrl' => route('employee.pay-code.cancel', $liveCode),
    'sample' => false,
])
