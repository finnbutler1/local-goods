@extends('layouts.app')

@section('title', 'Apply to join · Local Goods')

@php
    use App\Http\Controllers\Districts\ApplyController;
    use App\Services\Districts\ApplicantAnswers;

    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2.5 focus-visible:border-primary';
    $previous ??= null;
    $typed ??= [];
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $readOnly = auth()->user()?->isReadOnly() ?? false;
    // The districts open to merchant applications (ADR 0047 step 9): one = no choice shown, as before.
    $choose = $districts->count() > 1;
    $only = $districts->count() === 1 ? $districts->first() : null;
@endphp

@section('content')
    <div class="wrap grid-12 pt-6 pb-12">
        <div class="col-span-12">@include('apply.partials.prototype-notice')</div>

        <header class="page-head col-span-12 pt-8 lg:col-span-8">
            <x-station-sign as="p">Apply to join</x-station-sign>
            <h1 class="page-title">Independent shops in {{ $only ? 'the '.$only->name : 'DC\'s business improvement districts' }}</h1>
            <p class="page-lede">
                Local Goods credits are spent only at independent businesses inside the district. Tell us about your shop. A person at
                the BID decides; an AI check only suggests. No account needed, and nothing to upload.
            </p>
            <ol class="tour-line mt-8">
                @foreach ([
                    'You apply. You get a private link to follow your application.',
                    null,
                    'A BID admin approves or declines, with a reason you can see.',
                    'You sign in from your link and set up payouts with Stripe (test mode).',
                    'A person at Local Goods does a last check. Then you\'re live, and employees can spend credits at your shop.',
                ] as $i => $text)
                    <li class="!py-3">
                        <x-stop-number :n="$i + 1" />
                        <p class="self-center">
                            @if ($text === null)
                                We check your license, and that your address is inside the <a href="{{ route('district') }}" class="{{ $link }}">district boundary</a>, and ask Merchant Eligibility Matching (AI) for a suggestion.
                            @else
                                {{ $text }}
                            @endif
                        </p>
                    </li>
                @endforeach
            </ol>
        </header>

        @if ($districts->isEmpty())
            <p class="col-span-12 mt-8 rounded-2xl bg-band p-4 lg:col-span-8" data-no-open-districts>{{ ApplyController::NONE_OPEN }} You can also <a href="{{ route('contact') }}" class="{{ $link }}">contact us</a>.</p>
        @else
        @if ($readOnly)
            <p id="apply-read-only" class="col-span-12 mt-8 border-t-[3px] border-ink bg-band px-4 py-3 text-sm lg:col-span-8"><span class="font-semibold">Read-only.</span> Reviewers can see the form but not send it.</p>
        @endif

        <section aria-labelledby="form-heading" class="col-span-12 mt-12 lg:col-span-8">
            <x-station-sign heading-id="form-heading">Your shop</x-station-sign>
            <form method="POST" action="{{ route('apply.store') }}" data-busy="Sending your application…" class="mt-6 grid gap-6" novalidate>
                @csrf
                <x-request-key action="shop-application" />
                @if ($previous)
                    <input type="hidden" name="again" value="1">
                    <p class="rounded-2xl bg-band p-4" data-apply-again>Your answers from last time are filled in. It was declined because: “{{ $previous->decline_reason }}” Correct what was wrong, then sign and send it as a new application.</p>
                @endif
                <x-error-summary prefix="apply-" :others="true" :fields="[...($choose ? ['district_id' => 'District'] : []), ...ApplicantAnswers::LABELS, 'prototype' => 'Prototype acknowledgement']" />
                <fieldset class="contents" @disabled($readOnly)>
                    @if ($choose)
                        <x-field name="district_id" id="apply-district_id" label="District" hint="The business improvement district your shop is in.">
                            <select id="apply-district_id" name="district_id" required class="{{ $input }}">
                                <option value="">Choose one</option>
                                @foreach ($districts as $d)
                                    <option value="{{ $d->id }}" @selected((string) old('district_id', $previous?->district_id) === (string) $d->id)>{{ $d->name }}</option>
                                @endforeach
                            </select>
                        </x-field>
                    @else
                        <input type="hidden" name="district_id" value="{{ $only->id }}">
                    @endif
                    @include('apply.partials.fields')

                    {{-- Honeypot: hidden from people and screen readers; only a bot fills it in. --}}
                    <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                        <label for="apply-{{ ApplyController::HONEYPOT }}">Leave this empty</label>
                        <input id="apply-{{ ApplyController::HONEYPOT }}" name="{{ ApplyController::HONEYPOT }}" type="text" tabindex="-1" autocomplete="off" value="">
                    </div>

                    <section aria-labelledby="privacy-heading" class="rule-heavy bg-band px-5 pb-4 text-sm" data-privacy-note>
                        <h3 id="privacy-heading" class="text-base font-bold">Your information</h3>
                        <ul class="mt-2 [&>li]:border-b [&>li]:border-line [&>li]:py-2 [&>li:last-child]:border-b-0">
                            <li>We store what you type here and what our checks found. The people who review applications see it.</li>
                            <li>The trading name, address and category go to an AI model (Anthropic's Claude) for an eligibility suggestion. Nothing else you type goes to it.</li>
                            <li>The address and the license number are looked up in DC's public records. We save whether the license matches, not what else DC has on it.</li>
                            <li>Please don't enter Social Security numbers, tax IDs or bank details. Stripe asks for what it needs on its own page.</li>
                            <li>Nothing else is shared, and nothing is sold.</li>
                            <li>If you don't join, your application is deleted {{ config('retention.application_months') }} months after its last step. If you join, we keep it with your shop, and for {{ config('retention.financial_record_years') }} years after you leave. You can ask us to delete it sooner.</li>
                        </ul>
                    </section>

                    <div>
                        <label class="flex min-h-11 items-center gap-3 font-semibold">
                            <input id="apply-prototype" type="checkbox" name="prototype" value="1" required class="size-5 accent-primary" @checked(old('prototype'))
                                   @error('prototype') aria-invalid="true" aria-describedby="apply-prototype-error" @enderror>
                            {{ ApplyController::ACKNOWLEDGEMENT }}
                        </label>
                        @error('prototype')<p id="apply-prototype-error" class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span>{{ $message }}</p>@enderror
                    </div>

                    @include('partials.agree-terms')

                    <div><x-button type="submit" :disabled="$readOnly">Send my application</x-button></div>
                </fieldset>
            </form>
        </section>

        @endif

        <p class="col-span-12 mt-8 text-sm text-muted lg:col-span-8">Already applied? Open the private link you saved, or <a href="{{ route('apply.status') }}" class="{{ $link }}">paste it here</a>.</p>
    </div>
@endsection
