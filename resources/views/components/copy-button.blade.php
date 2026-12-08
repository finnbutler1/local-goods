@props(['target', 'what'])

{{-- A "Copy <what>" button for a reference or link a person would paste somewhere
     else. `target` is the id (no #) of an input (its value is copied) or of any
     element (its text is copied). `what` completes the name: "Copy purchase
     reference". The button is a real button named by its visible text (no
     aria-label); app.js changes only the visible word to "Copied" and says
     "Copied." in the polite status line next to it. It only shows once
     JavaScript runs (.js on <html>). Never use it for passwords, recovery codes
     or pay codes. Anything else secret needs Finn's say-so (CopyButtonTest). --}}
<span {{ $attributes->class('copy-wrap') }} data-copy-wrap>
    <x-button variant="secondary" size="sm" type="button" data-copy="#{{ $target }}" data-copy-status="#{{ $target }}-copy-status" aria-controls="{{ $target }}" class="shrink-0">
        <span data-copy-word>Copy</span><span class="sr-only"> {{ $what }}</span>
    </x-button>
    <span id="{{ $target }}-copy-status" role="status" aria-live="polite" class="sr-only"></span>
</span>
