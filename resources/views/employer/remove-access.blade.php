{{-- An HR admin removes one person's access in their own employer (ADR 0047 step 6). --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary';
    $kind = $membership->employer()->organizationKind();
    $building = $kind === \App\Enums\OrganizationKind::Building;
@endphp
<x-app-shell title="Remove Access" active="people" :context="$membership->organizationName()">
    <div class="admin-desk max-w-2xl space-y-8">
        <header>
            <x-station-sign as="p">{{ $kind->label() }} · {{ $building ? 'Residents' : 'People' }}</x-station-sign>
            <h1 class="page-title">Remove Access</h1>
            <p class="page-lede">{{ $label }} · {{ $membership->role === \App\Enums\Role::EmployerAdmin ? ucfirst($kind->manager()) : ucfirst($kind->person()) }} at {{ $membership->organizationName() }}</p>
        </header>
        @if ($membership->isActive())
            <p>{{ $confirmation->sentence }}</p>
            @if ($wallet !== null && ! $wallet->hasLeft())
                <x-card as="section" aria-labelledby="left-instead" class="space-y-3">
                    <h2 id="left-instead" class="text-xl font-bold">{{ $building ? 'Did they move out?' : 'Did they leave their job?' }}</h2>
                    <p>Then don't remove their access. “{{ $building ? 'Moved out' : 'They\'ve left' }}” stops new credits, and they can still spend what you gave them.</p>
                    <x-button :href="route($kind->page('employer.people')).'#roster-'.$wallet->id" variant="secondary">Go to {{ $label }} on the {{ $building ? 'list' : 'roster' }}</x-button>
                </x-card>
            @endif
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
        <a href="{{ route($kind->page('employer.people')) }}#with-access" class="tap-target font-semibold text-primary underline underline-offset-4">Back to {{ $building ? 'Residents' : 'People' }}</a>
    </div>
</x-app-shell>
