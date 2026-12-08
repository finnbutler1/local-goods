@props(['id', 'name' => null])

{{-- A password input with a Show/Hide button. Use it inside <x-field> in place
     of a raw type="password" input (PasswordToggleTest fails otherwise).
     Everything else you pass (autocomplete, required, class) lands on the one
     input, so name, value and autocomplete are exactly what you wrote. The
     button is a real button whose name is its visible text: "Show" or "Hide"
     plus " password" for screen readers. It only shows once JavaScript runs
     (.js on <html>); without it this is a normal password field. app.js flips
     the type, says "Your password is shown/hidden." in the status line and
     hides it again after a submit or when the page is restored. --}}
<div class="password-field relative" data-password-field>
    <input id="{{ $id }}" name="{{ $name ?? $id }}" type="password" {{ $attributes }}>
    <button type="button" data-password-toggle aria-controls="{{ $id }}"
        class="password-toggle absolute inset-y-0 right-0 min-h-11 min-w-11 items-center justify-center gap-1.5 rounded-xl px-3 text-sm font-semibold text-primary hover:underline">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 password-icon-show" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 password-icon-hide" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.1M6.6 6.6A17 17 0 0 0 2 12s3.5 7 10 7a10 10 0 0 0 4.4-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
        <span><span data-password-word>Show</span><span class="sr-only"> password</span></span>
    </button>
    <span id="{{ $id }}-visibility" role="status" aria-live="polite" data-password-status class="sr-only"></span>
</div>
