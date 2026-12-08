{{-- Contact asked for from inside a sandbox: messages are sent from the live site. --}}
@extends('layouts.app')

@section('title', 'Contact Is on the Live Site · Local Goods')

@section('content')
    <section aria-labelledby="error-heading" class="mx-auto max-w-2xl px-4 py-16 sm:px-6 sm:py-24">
        <x-station-sign as="p">Contact</x-station-sign>
        <h1 id="error-heading" class="page-title">Contact isn't available in the sandbox</h1>
        <p class="page-lede text-muted">
            Your sandbox is a private copy, so a message sent from it would never reach us. To contact Local Goods, exit the
            sandbox: you land on the live site, where Contact is in the menu and at the bottom of every page. Exiting deletes
            this sandbox.
        </p>
        <div class="mt-8 flex flex-wrap gap-3">
            @php $exitSandbox = \App\Support\Confirmations::exitSandbox(); @endphp
            <form method="POST" action="{{ route('sandbox.exit') }}" data-busy="Leaving…" id="{{ $exitSandbox->formId() }}-page">
                @csrf
                <x-button type="submit" data-confirm="{{ $exitSandbox->dialogId() }}-page">Exit to the live site</x-button>
            </form>
            <x-confirm :confirmation="$exitSandbox" :id="$exitSandbox->dialogId().'-page'" :form="$exitSandbox->formId().'-page'" />
            <x-button :href="route('sandbox.home')" variant="secondary">Back to my sandbox</x-button>
        </div>
        <p class="mt-6 text-sm text-muted">
            or email <a href="mailto:{{ config('localgoods.contact_email') }}" class="font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4">{{ config('localgoods.contact_email') }}</a>
        </p>
    </section>
@endsection
