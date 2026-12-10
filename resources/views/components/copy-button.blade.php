@props(['target', 'what'])

{{-- A copy icon button for a reference or link a person would paste somewhere
     else. `target` is the id (no #) of an input (its value is copied) or of any
     element (its text is copied). `what` completes the name: "Copy purchase
     reference". The button is a real button named by visually hidden text (no
     aria-label, no title); the two icons and the small "Copy"/"Copied" tooltip
     are aria-hidden. app.js sets data-copied for 2 seconds (checkmark, tooltip
     "Copied") and says "Copied." in the polite status line next to it. It only
     shows once JavaScript runs (.js on <html>). Put it right after the text it
     copies; add class="copy-wrap-field" beside an input to make it a full 44px
     box. Never use it for passwords, recovery codes or pay codes. Anything else
     secret needs Finn's say-so (CopyButtonTest). --}}
<span {{ $attributes->class('print-hide copy-wrap') }} data-copy-wrap>
    <button type="button" class="copy-button" data-copy="#{{ $target }}" data-copy-status="#{{ $target }}-copy-status" aria-controls="{{ $target }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="copy-icon copy-icon-copy" aria-hidden="true" focusable="false" data-copy-icon="copy"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="copy-icon copy-icon-done" aria-hidden="true" focusable="false" data-copy-icon="done"><path d="M20 6 9 17l-5-5"/></svg>
        <span class="sr-only">Copy {{ $what }}</span>
        <span class="copy-tip" aria-hidden="true" data-copy-tip>Copy</span>
    </button>
    <span id="{{ $target }}-copy-status" role="status" aria-live="polite" class="sr-only"></span>
</span>
