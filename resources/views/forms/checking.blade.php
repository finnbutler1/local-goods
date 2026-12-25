{{-- A repeat of a form whose first copy is still being checked (ADR 0052). It
     looks again by itself (a Refresh header, no JavaScript) and starts nothing. --}}
<x-dynamic-component :component="auth()->check() ? 'app-shell' : 'guest-shell'" title="Still being checked">
    <div class="max-w-2xl">
        <h1 class="page-title">Still being checked</h1>
        <x-card class="mt-6">
            <p role="status">You already sent this, and the first one is still being checked. Don't send it again: it is only done once.</p>
            <p class="mt-2 text-muted">This page looks again every few seconds and then shows you the result.</p>
            <x-button :href="url()->current()" variant="secondary" class="mt-5">Check now</x-button>
        </x-card>
    </div>
</x-dynamic-component>
