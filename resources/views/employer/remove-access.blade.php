{{-- An HR admin removes one person's access in their own employer (ADR 0047 step 6). --}}
@php $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary'; @endphp
<x-app-shell title="Remove Access" active="people" :context="$membership->organizationName()">
    <div class="admin-desk max-w-2xl space-y-8">
        <header>
            <x-station-sign as="p">Employer · People</x-station-sign>
            <h1 class="page-title">Remove Access</h1>
            <p class="page-lede">{{ $label }} · {{ $membership->role === \App\Enums\Role::EmployerAdmin ? 'HR admin' : 'Employee' }} at {{ $membership->organizationName() }}</p>
        </header>
        @if ($membership->isActive())
            <p>{{ $confirmation->sentence }}</p>
            <form method="POST" action="{{ route('employer.memberships.revoke', $membership) }}" data-busy="Removing…" class="space-y-4" id="{{ $confirmation->formId() }}">
                @csrf
                <x-error-summary :fields="['reason' => ['Reason', 'remove-reason']]" />
                <x-field name="reason" id="remove-reason" label="Reason" hint="Short and factual. Don't include sensitive personal details. The person sees this." :error="$errors->first('reason') ?: null">
                    <textarea id="remove-reason" name="reason" rows="2" required minlength="3" maxlength="500" class="{{ $input }}">{{ old('reason') }}</textarea>
                </x-field>
                <x-button type="submit" variant="secondary" data-confirm="{{ $confirmation->dialogId() }}">Remove access</x-button>
            </form>
            <x-confirm :confirmation="$confirmation" />
        @else
            <p class="text-muted">This access was already removed on {{ $membership->revoked_at->timezone('America/New_York')->format('M j, Y') }}.</p>
        @endif
        <a href="{{ route('employer.people') }}#with-access" class="tap-target font-semibold text-primary underline underline-offset-4">Back to People</a>
    </div>
</x-app-shell>
