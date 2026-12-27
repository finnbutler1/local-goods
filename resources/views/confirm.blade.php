{{-- Shown instead of doing an action that can't be undone, when the request came
     without its confirmation (App\Support\Confirmation::page): JavaScript off, or a
     stray request. Same words as the <x-confirm> dialog. Nothing has changed yet.

     The form sends the same fields again (never tokens, passwords, codes or
     secrets) with confirmed=<key>. rel="noreferrer": a controller that answers
     with back() then returns to the page you started on, not to this POST URL. --}}
<x-dynamic-component :component="auth()->check() ? 'app-shell' : 'guest-shell'" :title="$confirmation->title">
<div class="max-w-2xl" data-confirm-page>
    <header>
        <x-station-sign as="p">Check before you go on</x-station-sign>
        <h1 class="page-title" id="confirm-page-title">{{ $confirmation->title }}</h1>
    </header>

    <x-card as="section" aria-labelledby="confirm-page-title" class="mt-6">
        <p id="confirm-page-sentence">{{ $confirmation->sentence }}</p>
        <p class="mt-2 text-sm text-muted">Nothing has changed yet.</p>

        <form method="POST" action="{{ $action }}" rel="noreferrer" data-busy="Working…" aria-describedby="confirm-page-sentence"
              class="mt-6 space-y-5">
            @csrf
            @unless ($method === 'POST') @method($method) @endunless
            @foreach ($fields as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <x-password-again :confirmation="$confirmation" :error="$passwordProblem" />
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <x-button :href="$back" variant="secondary">{{ \App\Support\Confirmation::KEEP_LABEL }}</x-button>
            <x-button type="submit" variant="danger" name="{{ \App\Support\Confirmation::FIELD }}" value="{{ $confirmation->key }}">{{ $confirmation->confirmLabel }}</x-button>
            </div>
        </form>
    </x-card>
</div>
</x-dynamic-component>
