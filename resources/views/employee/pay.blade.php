{{-- Pay (ADR 0066): the live pay code or the payment just made, then where to pay. --}}
@php use App\Support\PayPage; @endphp
<x-app-shell title="Pay" active="pay" :balance="$balance"
             :context="collect([$employee->employer->name, $employee->employer->district?->name])->filter()->implode(' · ')">
<header class="pb-6">
    <x-station-sign as="p">{{ $building ? 'Resident' : 'Employee' }}</x-station-sign>
    <h1 class="page-title">Pay</h1>
</header>
<div class="max-w-3xl space-y-6">
    <div class="wallet-live space-y-6">
        @include('partials.decided-now', ['url' => route('wallet').'#decided-heading'])
        @include('employee.partials.payment-result')
    </div>
    @include('employee.partials.no-credits')
    @include('employee.partials.pay-again')
    <div id="wallet-tabs" class="scroll-mt-24" data-tabs>
        @include('employee.partials.pay-tabs', ['tabUrl' => fn ($key) => route('pay', ['tab' => $key])])
        <div role="tabpanel" id="panel-in-person" aria-labelledby="tab-in-person" tabindex="0" class="mt-6" @if ($way !== PayPage::IN_PERSON) hidden @endif>
            @include('employee.partials.pay-in-person', ['shop' => null, 'menu' => collect()])
        </div>
        <div role="tabpanel" id="panel-to-go" aria-labelledby="tab-to-go" tabindex="0" class="mt-6" @if ($way !== PayPage::TO_GO) hidden @endif>
            <x-card as="section" id="redeem" aria-labelledby="redeem-heading" class="scroll-mt-24">
                <x-station-sign heading-id="redeem-heading" class="-mx-5 -mt-5 mb-4 rounded-none rounded-t-[4px] sm:-mx-6 sm:-mt-6 sm:mb-5">Order to go</x-station-sign>
                <p class="mt-2 text-[0.9375rem]">Order ahead from a shop's menu, then pick it up.</p>
                <x-error-summary :others="true" :fields="['merchant_id' => ['Merchant', 'order-shops']]" />
                @include('employee.partials.shop-links', ['id' => 'order-shops', 'heading' => 'Where are you ordering?', 'to' => PayPage::TO_GO, 'error' => $errors->first('merchant_id')])
            </x-card>
        </div>
    </div>
</div>
@if ($building)
    <div class="mt-10">@include('building.partials.ai-notice')</div>
@endif
</x-app-shell>
