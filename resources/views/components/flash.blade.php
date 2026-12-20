@props([
    'status' => session('status'),
    'notice' => session('notice'),
    'error' => session('error'),
    'focus' => true,
    // Each layout shows it once, floating at the top of the screen, so it is
    // seen even when the redirect jumps to an #anchor further down. The
    // /styleguide samples pass false to show it in place.
    'floating' => true,
    // The page's one toast area (app-shell): rendered even with no message,
    // with a <template> and a polite status line, so resources/js/toast.js
    // can show toasts made in the page (the merchant sale pop-up) the same way.
    'host' => false,
])

{{-- The result of the last action, as a toast: status (✓ it worked), notice
     (it worked, but something is still waiting, e.g. held for review) or
     error (nothing happened). After the page reloads, resources/js/app.js
     moves focus here (data-flash) so screen readers announce it, unless a
     field has an error, which wins. × or Escape dismisses it; status and
     notice fade out on their own unless reduced motion is on. Toasts made in
     the page (host) never take focus: screen readers hear them through the
     host's polite status line [data-toast-live], present before any text. --}}
@php
    // Fortify flashes a key, not a sentence, after a password change.
    if ($status === 'password-updated') {
        $status = 'Your password was changed. Other devices were logged out.';
    }
    // The same for two-step sign-in (Laravel\Fortify\Fortify constants).
    $status = ! is_string($status) ? $status : [
        'two-factor-authentication-enabled' => 'Now scan the QR code and enter a code from your app to finish.',
        'two-factor-authentication-confirmed' => 'Two-step sign-in is on. Save your recovery codes now.',
        'two-factor-authentication-disabled' => 'Two-step sign-in is off.',
        'recovery-codes-generated' => 'New recovery codes made. The old ones no longer work.',
    ][$status] ?? $status;
    // Error first, so it is the one that gets focus.
    $messages = array_filter(['error' => $error, 'notice' => $notice, 'status' => $status], 'filled');
@endphp

@if ($messages || $host)
    <div data-toasts @if ($host) data-toast-host @endif @class([
        'pointer-events-none fixed inset-x-0 top-[calc(0.75rem+env(safe-area-inset-top))] z-50 flex flex-col items-center gap-2 px-4' => $floating,
        'space-y-3' => ! $floating,
    ])>
        @foreach ($messages as $tone => $text)
            <x-toast :tone="$tone" :text="$text" :focus="$focus" :floating="$floating" {{ $attributes }} />
        @endforeach
        @if ($host)
            <template data-toast-template><x-toast tone="notice" :focus="false" :floating="$floating" /></template>
            <p data-toast-live role="status" aria-live="polite" aria-atomic="true" class="sr-only"></p>
        @endif
    </div>
@endif
