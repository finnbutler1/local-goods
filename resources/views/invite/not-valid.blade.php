{{-- Every kind of miss (unknown, wrong, used, revoked, expired): the same words, no detail. --}}
<x-guest-shell title="Invite link not valid">
    <h1 class="guest-title">This invite link isn't valid</h1>
    <p class="mt-3 text-muted" data-invite-not-valid>{{ \App\Services\Invitations\InvitationNotValid::MESSAGE }}</p>
    <p class="mt-6"><a href="{{ route('home') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Go to the Local Goods home page</a></p>
</x-guest-shell>
