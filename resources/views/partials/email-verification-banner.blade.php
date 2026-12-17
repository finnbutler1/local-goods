{{-- A new account that hasn't confirmed its email yet (ADR 0047 step 10). Shown only while
     email is on and EmailVerification::mustConfirm() says this login still has to. --}}
@php $mustConfirm = \App\Services\Email\EmailVerification::mustConfirm(auth()->user()); @endphp
@if ($mustConfirm)
    <div role="status" class="print-hide mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl border-2 border-hold bg-surface px-4 py-3" data-email-verification-banner>
        <p><span class="font-semibold">Confirm your email address.</span>
            We sent a link to {{ \App\Services\Email\EmailVerification::masked(auth()->user()->email) }}. Until you open it you can't buy or give credits, invite people, accept the employer terms or set up payouts.</p>
        <form method="POST" action="{{ route('verification.send') }}" data-busy="Sending…">
            @csrf
            <x-button type="submit" variant="secondary" size="sm">Resend the link</x-button>
        </form>
    </div>
@endif
