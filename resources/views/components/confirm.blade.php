@props(['confirmation', 'id' => null, 'form' => null, 'formaction' => null])
{{-- "Are you sure?" for an action that can't be undone (App\Support\Confirmation).

     Usage: the action's form gets id="{{ $c->formId() }}", its submit button gets
     data-confirm="{{ $c->dialogId() }}", and this dialog goes anywhere on the page
     (outside a menu panel that hides). With JavaScript, pressing the button opens
     the dialog instead of sending (app.js); the dialog's own button sends the
     form with confirmed=<key>. Without JavaScript the form is sent as it is and
     the server shows the same words on a page (confirm.blade.php). The server
     refuses the action without confirmed=<key> either way.

     Focus starts on "Keep it"; Escape and "Keep it" close the dialog and focus
     goes back to the button that opened it. --}}
@php
    $dialogId = $id ?? $confirmation->dialogId();
    $formId = $form ?? $confirmation->formId();
@endphp
<dialog id="{{ $dialogId }}" data-confirm-dialog aria-labelledby="{{ $dialogId }}-title" aria-describedby="{{ $dialogId }}-sentence"
        class="m-auto w-[min(100%-2rem,32rem)] rounded-2xl border-2 border-frame bg-surface p-0 text-ink backdrop:bg-night/60">
    <div class="space-y-4 p-6">
        <h2 id="{{ $dialogId }}-title" class="text-2xl font-extrabold tracking-tight text-ink">{{ $confirmation->title }}</h2>
        <p id="{{ $dialogId }}-sentence">{{ $confirmation->sentence }}</p>
        <x-password-again :confirmation="$confirmation" :form="$formId" :required="false" />
        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <x-button type="button" variant="secondary" data-dialog-close autofocus>{{ \App\Support\Confirmation::KEEP_LABEL }}</x-button>
            <x-button type="submit" variant="danger" form="{{ $formId }}" name="{{ \App\Support\Confirmation::FIELD }}" value="{{ $confirmation->key }}"
                      :formaction="$formaction" data-confirm-button>{{ $confirmation->confirmLabel }}</x-button>
        </div>
    </div>
</dialog>
