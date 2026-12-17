{{-- The invite link, once, right after it was made (ADR 0047 step 6). Only a fingerprint
     is kept, so it can't be shown again. Never printed (print-hide; PrintSecretsTest). --}}
@php $made = session('new_invitation_link'); @endphp
<div aria-live="polite" id="new-invite-link" tabindex="-1">
    @if (is_array($made))
        <x-card class="print-hide border-2 border-ok" data-new-invite-link>
            <p class="font-semibold text-ok">Invite link for {{ $made['email'] }}. Copy it now: it can't be shown again.</p>
            @if (! empty($made['emailed']))
                <p class="mt-1 text-sm" data-invite-emailed>{{ $made['emailed'] }} It works once, for this email, until {{ $made['until'] }} Eastern.</p>
            @else
                <p class="mt-1 text-sm" data-invite-send-yourself>Send this link yourself. It works once, for this email, until {{ $made['until'] }} Eastern.</p>
            @endif
            <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                <label for="invite-link-made" class="sr-only">Invite link</label>
                <input id="invite-link-made" type="text" readonly value="{{ $made['url'] }}"
                       class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 font-mono text-sm" onfocus="this.select()">
                <x-copy-button target="invite-link-made" what="invite link" class="copy-wrap-field" />
            </div>
        </x-card>
    @endif
</div>
