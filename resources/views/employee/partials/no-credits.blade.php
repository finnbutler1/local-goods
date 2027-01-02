@if (\App\Services\Sandbox\Sandbox::active() && $balance < 500)
    {{-- Sandbox only: credits come from the employer role, not this one. --}}
    <section data-sandbox-no-credits aria-label="Getting credits" class="rounded-2xl border-2 border-accent bg-band p-4">
        <p class="font-semibold">{{ $building ? 'Credits come from your building. Switch to Building manager and press Give credits.' : 'Credits come from your employer. Switch to Employer (HR) and use Give credits to send some to Jordan.' }}</p>
        <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Switching…" class="mt-3">
            @csrf
            <input type="hidden" name="role" value="{{ $building ? 'building_manager' : 'employer' }}">
            @unless ($building)<input type="hidden" name="step" value="1">@endunless
            <x-button type="submit" variant="secondary" class="bg-surface">Switch to {{ $building ? 'Building manager' : 'Employer (HR)' }}</x-button>
        </form>
    </section>
@endif
