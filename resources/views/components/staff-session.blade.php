@props(['quiet' => false])
{{-- The staff timeout on the page (ADR 0056, App\Support\StaffTimeout, resources/js/staff-session.js):
     says when someone is typing or scrolling, warns two minutes before, then covers the page. What was
     typed stays in this page only, never on the server: sign in again in another tab and carry on.
     Draws nothing for anyone but staff. :quiet="true" (public pages): only counts activity.
     Without JavaScript the server signs out by itself and says that nothing was sent. --}}
@php
    $timeout = app(\App\Support\StaffTimeout::class);
    $applies = $timeout->appliesTo(auth()->user());
@endphp
@if ($applies)
    @php $left = \App\Support\StaffTimeout::left(session()->driver()); @endphp
    <div hidden data-staff-session @if ($quiet) data-quiet @endif data-status-url="{{ route('staff-session.show') }}" data-stay-url="{{ route('staff-session.stay') }}"
         data-token="{{ csrf_token() }}" data-who="{{ $timeout->who(auth()->user()) }}" data-idle="{{ $left['idle'] }}" data-max="{{ $left['max'] }}" data-warn="{{ (int) config('staff_session.warn_seconds') }}"></div>
    @unless ($quiet)
        @php $box = 'm-auto w-[min(100%-2rem,32rem)] rounded-2xl border-2 border-frame bg-surface p-0 text-ink focus:outline-none'; @endphp
        <dialog tabindex="-1" autofocus data-staff-warning aria-labelledby="staff-warning-title" aria-describedby="staff-warning-text" class="print-hide {{ $box }} backdrop:bg-night/60">
            <div class="space-y-4 p-6">
                <h2 id="staff-warning-title" class="text-2xl font-extrabold tracking-tight">You will be logged out soon</h2>
                <div id="staff-warning-text" class="space-y-2">
                    <p>In <strong data-staff-minutes>2 minutes</strong>.
                        <span data-when="idle">You haven't used this page for a while. Press the button to stay.</span>
                        <span data-when="max">It is nearly {{ (int) config('staff_session.max_hours') }} hours since you logged in, and staff accounts log in again after that.</span></p>
                    <p>What you have typed stays on this page, even if you are logged out.</p>
                </div>
                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <x-button type="button" data-when="idle" data-staff-stay>Stay logged in</x-button>
                    <x-button type="button" data-when="max" data-staff-dismiss>Carry on until then</x-button>
                </div>
            </div>
        </dialog>
        <dialog tabindex="-1" autofocus data-staff-cover aria-labelledby="staff-cover-title" aria-describedby="staff-cover-text" class="{{ $box }} backdrop:bg-page">
            <div class="space-y-4 p-6">
                <h2 id="staff-cover-title" class="text-2xl font-extrabold tracking-tight">You are logged out</h2>
                <div id="staff-cover-text" class="space-y-2">
                    <p>This keeps the account safe while nobody is here. <strong>What you typed on this page is still here</strong>, and nothing was sent.</p>
                    <p>Log in again in a new tab, then come back to this one and carry on.</p>
                </div>
                <p role="status" data-staff-cover-status class="font-semibold text-hold empty:hidden"></p>
                <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button type="button" variant="secondary" data-staff-resume>I have logged in: carry on</x-button>
                    <x-button :href="route('login')" target="_blank" rel="noopener">Log in in a new tab</x-button>
                </div>
            </div>
        </dialog>
    @endunless
@endif
