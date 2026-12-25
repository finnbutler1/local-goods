@extends('layouts.app')

@section('title', 'Employer sign-up · Local Goods')

@php
    use App\Support\FormTimingToken;

    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $readOnly = auth()->user()?->isReadOnly() ?? false;
    $fields = ['organization_name' => 'Organization name', 'district_id' => 'District', 'office_address' => 'Office address in DC',
        'headcount' => 'How many people work there', 'contact_name' => 'Your full name', 'contact_title' => 'Your job title',
        'contact_email' => 'Work email', 'prototype' => 'Prototype acknowledgement', 'authority' => 'Authority to act'];
@endphp

@section('content')
    <div class="wrap grid-12 pt-6 pb-12">
        <div class="col-span-12">@include('employers.apply.partials.prototype-notice')</div>

        <header class="page-head col-span-12 pt-8 lg:col-span-8">
            <x-station-sign as="p">Employer sign-up</x-station-sign>
            <h1 class="page-title">Offer Local Goods credits to your staff</h1>
            <p class="page-lede">
                For employers with an office inside a participating business improvement district. Tell us about your organization; a person at
                the district or at Local Goods decides. No account needed to apply.
            </p>
        </header>

        @if ($readOnly)
            <p class="col-span-12 mt-8 border-t-[3px] border-ink bg-band px-4 py-3 text-sm lg:col-span-8"><span class="font-semibold">Read-only.</span> Reviewers can see the form but not send it.</p>
        @endif

        <section aria-labelledby="form-heading" class="col-span-12 mt-12 lg:col-span-8">
            <x-station-sign heading-id="form-heading">Your organization</x-station-sign>
            @if ($districts->isEmpty())
                <p class="mt-6 rounded-2xl bg-band p-4" data-no-open-districts>No district is open to employer sign-up right now. Please check back later, or <a href="{{ route('contact') }}" class="{{ $link }}">contact us</a>.</p>
            @else
                <form method="POST" action="{{ route('employers.apply.store') }}" data-busy="Sending your application…" class="mt-6 grid gap-6" novalidate>
                    @csrf
                    <x-request-key action="employer-application" />
                    <x-error-summary prefix="employer-" :others="true" :fields="$fields" />
                    <input type="hidden" name="{{ FormTimingToken::FIELD }}" value="{{ $started }}">
                    <fieldset class="contents" @disabled($readOnly)>
                        @include('employers.apply.partials.fields', ['districts' => $districts, 'askEmail' => true])
                        @include('partials.agree-terms')
                        <div><x-button type="submit" :disabled="$readOnly">Send my application</x-button></div>
                    </fieldset>
                </form>
            @endif
        </section>

        <p class="col-span-12 mt-8 text-sm text-muted lg:col-span-8">Already applied? Open the private link you saved, or <a href="{{ route('employers.apply.status') }}" class="{{ $link }}">paste it here</a>.</p>
    </div>
@endsection
