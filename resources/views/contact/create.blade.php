@extends('layouts.app')

@section('title', 'Contact · Local Goods')

@php
    use App\Enums\ContactSenderType;
    use App\Http\Controllers\ContactController;

    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2.5 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $readOnly = auth()->user()?->isReadOnly() ?? false;
    $described = fn (string $field, bool $hint = true) => trim(($hint ? "contact-{$field}-hint" : '').($errors->has($field) ? " contact-{$field}-error" : '')) ?: null;
    $fields = ['name' => 'Your name', 'email' => 'Email', 'organisation' => 'Organisation', 'sender_type' => 'I\'m a…', 'message' => 'Message'];
    $contactEmail = config('localgoods.contact_email');
@endphp

@section('content')
    <div class="wrap grid-12 pt-6 pb-12">
        <header class="page-head col-span-12 pt-8 lg:col-span-8">
            <x-station-sign as="p">Contact</x-station-sign>
            <h1 class="page-title">Contact</h1>
            <p class="page-lede">
                Questions about Local Goods for your district, your staff or your shop? Send us a note and we'll reply by email.
            </p>
        </header>

        @if ($readOnly)
            <p id="contact-read-only" class="col-span-12 mt-8 border-t-[3px] border-ink bg-band px-4 py-3 text-sm lg:col-span-8"><span class="font-semibold">Read-only.</span> Reviewers can see the form but not send it. Please use the Feedback button instead.</p>
        @endif

        <section aria-labelledby="contact-form-heading" class="col-span-12 mt-10 lg:col-span-8">
            <h2 id="contact-form-heading" class="sr-only">Send a message</h2>

            @if (session('status') === ContactController::SENT)
                <p class="rounded-2xl border-2 border-ok bg-ok-bg p-4 font-semibold text-ok" data-contact-sent>
                    Message sent. Thanks, we'll reply by email. You can send another below.
                </p>
            @endif

            @if ($errors->any())
                <div class="mt-4 rounded-2xl border-2 border-hold bg-hold-bg p-4 text-hold" role="alert" data-error-summary data-flash tabindex="-1">
                    <p class="font-bold">Your message wasn't sent. Please fix {{ $errors->count() === 1 ? 'this' : 'these '.$errors->count().' things' }}:</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        @foreach ($errors->messages() as $field => $messages)
                            <li>
                                @if (array_key_exists($field, $fields))
                                    <a href="#contact-{{ $field }}" class="font-semibold underline underline-offset-4">{{ $fields[$field] }}: {{ $messages[0] }}</a>
                                @else
                                    {{ $messages[0] }}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('contact.store') }}" data-busy="Sending your message…" class="mt-6 grid gap-6" novalidate>
                @csrf
                <input type="hidden" name="{{ ContactController::STARTED }}" value="{{ $started }}">
                @foreach ($utm as $field => $value)
                    @if ($value !== null)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endif
                @endforeach

                <fieldset class="contents" @disabled($readOnly)>
                    <x-field name="name" id="contact-name" label="Your name">
                        <input id="contact-name" name="name" type="text" required maxlength="100" autocomplete="name" value="{{ old('name') }}" class="{{ $input }}"
                               @if ($described('name', false)) aria-describedby="{{ $described('name', false) }}" @endif @error('name') aria-invalid="true" @enderror>
                    </x-field>
                    <x-field name="email" id="contact-email" label="Email" hint="We'll only use it to reply to you.">
                        <input id="contact-email" name="email" type="email" required maxlength="254" autocomplete="email" value="{{ old('email') }}" class="{{ $input }}"
                               aria-describedby="{{ $described('email') }}" @error('email') aria-invalid="true" @enderror>
                    </x-field>
                    <x-field name="organisation" id="contact-organisation" label="Organisation (optional)" hint="Your company, shop or district.">
                        <input id="contact-organisation" name="organisation" type="text" maxlength="150" autocomplete="organization" value="{{ old('organisation') }}" class="{{ $input }}"
                               aria-describedby="{{ $described('organisation') }}" @error('organisation') aria-invalid="true" @enderror>
                    </x-field>
                    <x-field name="sender_type" id="contact-sender_type" label="I'm a…" hint="The closest fit.">
                        <select id="contact-sender_type" name="sender_type" required class="{{ $input }}" aria-describedby="{{ $described('sender_type') }}" @error('sender_type') aria-invalid="true" @enderror>
                            <option value="">Choose one</option>
                            @foreach (ContactSenderType::cases() as $type)
                                <option value="{{ $type->value }}" @selected(old('sender_type') === $type->value)>{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </x-field>
                    <x-field name="message" id="contact-message" label="Message" hint="Plain text, 10 to 2,000 characters.">
                        <textarea id="contact-message" name="message" rows="6" required minlength="10" maxlength="2000" class="{{ $input }}"
                                  aria-describedby="{{ $described('message') }}" @error('message') aria-invalid="true" @enderror>{{ old('message') }}</textarea>
                    </x-field>

                    {{-- Honeypot: hidden from people and screen readers; only a bot fills it in. --}}
                    <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                        <label for="contact-{{ ContactController::HONEYPOT }}">Leave this empty</label>
                        <input id="contact-{{ ContactController::HONEYPOT }}" name="{{ ContactController::HONEYPOT }}" type="text" tabindex="-1" autocomplete="off" value="">
                    </div>

                    <p class="text-sm text-muted" data-privacy-note>
                        We store your name, email, organisation and message only so we can reply. Nothing is shared or emailed from this form, and messages are deleted after {{ config('localgoods.contact_retention_months') }} months.
                    </p>

                    <div><x-button type="submit" :disabled="$readOnly">Send message</x-button></div>
                </fieldset>
            </form>

            <p class="mt-6 text-sm text-muted">or email <a href="mailto:{{ $contactEmail }}" class="{{ $link }}">{{ $contactEmail }}</a></p>
        </section>
    </div>
@endsection
