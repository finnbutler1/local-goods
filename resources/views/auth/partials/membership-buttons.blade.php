{{-- One button per membership: "Organization · Role". Each posts to choose.store
     (ADR 0047 step 5). $memberships: active OrganizationMembership rows;
     $current: the one in use (marked, still pressable), or null. --}}
<ul class="flex flex-col gap-3" aria-label="{{ $label ?? 'Your organizations' }}" data-membership-choices>
    @foreach ($memberships as $membership)
        @php $isCurrent = $current !== null && $current->id === $membership->id; @endphp
        <li>
            <form method="POST" action="{{ route('choose.store') }}" data-busy="Opening…">
                @csrf
                <input type="hidden" name="membership_id" value="{{ $membership->id }}">
                <x-button type="submit" :variant="$isCurrent ? 'primary' : 'secondary'" size="lg" class="w-full justify-between text-left"
                    data-membership-choice="{{ $membership->id }}">
                    <span class="flex flex-col items-start">
                        <span class="font-bold">{{ $membership->organizationName() }}</span>
                        <span class="text-sm font-normal">{{ $membership->role->label() }}@if ($isCurrent) · in use now @endif</span>
                    </span>
                </x-button>
            </form>
        </li>
    @endforeach
</ul>
