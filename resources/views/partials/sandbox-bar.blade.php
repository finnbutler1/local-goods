{{-- On every page inside a "Try it yourself" sandbox (ADR 0045): what this is,
     the role bar (one click, no password) and Start over / Exit. Only rendered
     while Sandbox::active(); the forms' routes are 404 anywhere else. --}}
@php
    $current = \App\Services\Sandbox\SandboxRoutes::keyForRole(auth()->user()?->role);
@endphp
<div data-sandbox-bar class="border-b-2 border-accent bg-surface">
    <div class="wrap flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
        <p role="note" class="font-semibold">
            <x-badge tone="accent">Sandbox</x-badge>
            @if (\App\Services\Sandbox\SandboxStripe::available())
                Sandbox: your own copy. Payments use a separate Stripe test account: no real money, and nothing reaches the live demo. Deleted after 24 hours.
            @else
                Sandbox: your own copy. Nothing here touches the live demo or Stripe. Deleted after 24 hours.
            @endif
        </p>
        <div class="flex flex-wrap gap-2">
            @php
                $startOver = \App\Support\Confirmations::startSandboxOver();
                $exitSandbox = \App\Support\Confirmations::exitSandbox();
            @endphp
            <form method="POST" action="{{ route('sandbox.start') }}" data-busy="Starting over…" id="{{ $startOver->formId() }}">
                @csrf
                <x-button type="submit" variant="secondary" size="sm" data-confirm="{{ $startOver->dialogId() }}">Start over</x-button>
            </form>
            <form method="POST" action="{{ route('sandbox.exit') }}" data-busy="Leaving…" id="{{ $exitSandbox->formId() }}-bar">
                @csrf
                <x-button type="submit" variant="secondary" size="sm" data-confirm="{{ $exitSandbox->dialogId() }}-bar">Exit</x-button>
            </form>
            <x-confirm :confirmation="$startOver" />
            <x-confirm :confirmation="$exitSandbox" :id="$exitSandbox->dialogId().'-bar'" :form="$exitSandbox->formId().'-bar'" />
        </div>
    </div>
    <nav aria-label="Sandbox roles" class="wrap pb-3">
        <p id="sandbox-roles-label" class="mb-1.5 text-sm text-muted">Switch role (no password needed):</p>
        <ul class="flex flex-wrap gap-2" aria-labelledby="sandbox-roles-label">
            @foreach (\App\Services\Sandbox\SandboxRoutes::ROLES as $key => [$label])
                <li>
                    <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Switching…">
                        @csrf
                        <input type="hidden" name="role" value="{{ $key }}">
                        <x-button type="submit" size="sm" :variant="$current === $key ? 'primary' : 'secondary'"
                            aria-pressed="{{ $current === $key ? 'true' : 'false' }}">
                            <span class="sr-only">Switch to </span>{{ $label }}@if ($current === $key)<span class="sr-only"> (current)</span>@endif
                        </x-button>
                    </form>
                </li>
            @endforeach
        </ul>
    </nav>
</div>
