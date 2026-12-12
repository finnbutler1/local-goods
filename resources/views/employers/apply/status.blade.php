@extends('layouts.app')

@section('title', 'Employer application · Local Goods')

@section('content')
    <div class="mx-auto max-w-3xl space-y-8 px-4 py-12 sm:px-6">
        @include('employers.apply.partials.prototype-notice')

        @if (! $application)
            <header>
                <h1 id="open-heading" class="page-title">Your employer application</h1>
            </header>
            <x-card as="section" aria-labelledby="open-heading">
                <p class="text-muted" id="status-link-intro">
                    Open the private link you saved after applying. If it doesn't open by itself, paste the whole link here.
                </p>
                @include('apply.partials.status-link-form', ['action' => route('employers.apply.status.open')])
            </x-card>
        @else
            @include('employers.apply.partials.application', ['application' => $application, 'signInAction' => route('employers.apply.status.sign-in')])

            <details class="print-hide rounded-2xl bg-band p-4" @if ($errors->has('link')) open @endif>
                <summary class="cursor-pointer font-semibold text-primary">Follow a different application</summary>
                @include('apply.partials.status-link-form', ['action' => route('employers.apply.status.open')])
            </details>
        @endif
    </div>
@endsection
