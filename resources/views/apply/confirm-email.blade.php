{{-- The link in the confirmation email (ADR 0058). It says nothing about the application: whoever has the email may not be the applicant. --}}
<x-guest-shell title="Confirm your email">
    <h1 class="guest-title">Confirm your email</h1>
    @if ($done === null)
        <p class="mt-2 text-muted">Press the button to confirm that this email address is yours. If you didn't apply to join Local Goods, just close this page.</p>
        <form method="POST" action="{{ $action }}" data-busy="Confirming…" class="print-hide mt-6">
            @csrf
            <x-button type="submit">Confirm my email address</x-button>
        </form>
    @elseif ($done)
        <p role="status" class="mt-5 rounded-2xl border-2 border-ok bg-ok-bg p-4 font-semibold text-ok" data-email-confirmed>Thank you. Your email address is confirmed.</p>
        <p class="mt-4 text-muted">You can close this page. To follow your application, open the private link you saved when you applied.</p>
    @else
        <p role="status" class="mt-5 rounded-2xl border-2 border-hold bg-hold-bg p-4 font-semibold text-hold">This link is for an address that is no longer on the application, so nothing was confirmed.</p>
        <p class="mt-4 text-muted">Open your private status link and send a new email from there.</p>
    @endif
</x-guest-shell>
