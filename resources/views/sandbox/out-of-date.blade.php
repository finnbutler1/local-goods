{{-- UseSandbox: this sandbox was copied from a template made before a deploy
     that changed the database (Sandbox::isOutOfDate). Nothing in it can open,
     so only Start over and Exit are offered. Reads nothing from the sandbox. --}}
@php
    $startOver = \App\Support\Confirmations::startSandboxOver();
    $exitSandbox = \App\Support\Confirmations::exitSandbox();
@endphp
<x-guest-shell title="Sandbox out of date">
    <h1 class="guest-title">This sandbox is out of date</h1>
    <p class="mt-2 text-muted">
        We updated Local Goods since you started this sandbox, so it can't open any more.
        Start over to get a fresh copy of the demo. Nothing here ever touched the live demo.
    </p>
    <div class="mt-6 flex flex-col gap-3">
        <form method="POST" action="{{ route('sandbox.start') }}" data-busy="Starting over…" id="{{ $startOver->formId() }}">
            @csrf
            <x-button type="submit" size="lg" class="w-full" data-confirm="{{ $startOver->dialogId() }}">Start over</x-button>
        </form>
        <form method="POST" action="{{ route('sandbox.exit') }}" data-busy="Leaving…" id="{{ $exitSandbox->formId() }}">
            @csrf
            <x-button type="submit" variant="secondary" size="lg" class="w-full" data-confirm="{{ $exitSandbox->dialogId() }}">Exit the sandbox</x-button>
        </form>
    </div>
    <x-confirm :confirmation="$startOver" />
    <x-confirm :confirmation="$exitSandbox" />
</x-guest-shell>
