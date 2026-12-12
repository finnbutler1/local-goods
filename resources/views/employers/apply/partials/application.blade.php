{{--
    One employer application as its applicant sees it (ADR 0047 step 8): steps, the decision, "Set up
    your sign-in" once approved, and the history. Shared by the public status page and the sandbox.
    $application, $signInAction (the POST for "Set up your sign-in").
--}}
@php
    use App\Models\EmployerApplication;
@endphp
<header>
    <x-station-sign as="p">Your application</x-station-sign>
    <h1 class="page-title">{{ $application->organization_name }}</h1>
    <p class="mt-1 text-muted">{{ $application->office_address }} · {{ $application->district->name }}</p>
    <p class="mt-4 text-xl font-semibold" data-step-sentence>{{ $application->stepSentence() }}</p>
</header>

<x-card as="section" aria-labelledby="steps-heading">
    <h2 id="steps-heading" class="text-xl font-semibold text-primary">Steps</h2>
    <ol class="mt-4 space-y-3" data-step-tracker>
        @foreach (array_values(EmployerApplication::STEPS) as $i => $label)
            @php
                $number = $i + 1;
                $current = $application->stepNumber();
                $declined = $application->status === EmployerApplication::DECLINED;
                $declinedHere = $declined && $number === 2;
                $done = $application->status === EmployerApplication::ACTIVE ? true : $number < $current;
                $state = $declinedHere ? 'Declined' : ($done ? 'Done' : ($number === $current ? 'Now' : ($declined ? 'Not reached' : 'Next')));
            @endphp
            <li class="flex items-center gap-3" @if ($number === $current && ! $done) aria-current="step" @endif>
                <span @class(['grid size-9 shrink-0 place-items-center rounded-full font-semibold',
                    'bg-ok-bg text-ok' => $done, 'bg-hold-bg text-hold' => $declinedHere,
                    'bg-primary text-on-primary' => ! $done && ! $declinedHere && $number === $current,
                    'bg-band text-muted' => ! $done && ! $declinedHere && $number !== $current]) aria-hidden="true">{{ $done ? '✓' : ($declinedHere ? '✕' : $number) }}</span>
                <span><span class="font-semibold">Step {{ $number }}: {{ $label }}</span> <span class="text-muted">· {{ $state }}</span></span>
            </li>
        @endforeach
    </ol>
</x-card>

@if ($application->status === EmployerApplication::DECLINED)
    <x-card as="section" aria-labelledby="declined-heading">
        <h2 id="declined-heading" class="text-xl font-semibold text-primary">Why it was declined</h2>
        <p class="mt-2" data-decline-reason>{{ $application->decline_reason }}</p>
        <p class="mt-2 text-sm text-muted">Nothing was created. If something here is wrong, you can apply again with the details corrected.</p>
    </x-card>
@elseif ($application->status === EmployerApplication::APPROVED)
    <x-card as="section" aria-labelledby="sign-in-heading">
        <h2 id="sign-in-heading" class="text-xl font-semibold text-primary">Set up your sign-in</h2>
        <p class="mt-2">
            {{ $application->organization_name }} is set up. Make the HR admin sign-in for {{ $application->contact_email }}: your
            name and a password. Then accept the employer terms before buying or giving credits. This is Stripe test mode: no real money.
        </p>
        <form method="POST" action="{{ $signInAction }}" data-busy="Opening…" class="mt-4">
            @csrf
            <x-button type="submit" data-set-up-sign-in>Set up your sign-in</x-button>
        </form>
    </x-card>
@elseif ($application->status === EmployerApplication::ACTIVE)
    <x-card as="section" aria-labelledby="active-heading">
        <h2 id="active-heading" class="text-xl font-semibold text-primary">Your sign-in is set up</h2>
        <p class="mt-2">Sign in with {{ $application->contact_email }} to carry on. Your HR admins can invite more people from the People page.</p>
    </x-card>
@endif

<section aria-labelledby="history-heading" class="space-y-3">
    <h2 id="history-heading" class="text-2xl font-semibold text-primary">History</h2>
    <ol class="space-y-3">
        @foreach ($application->events as $event)
            <li class="rounded-2xl bg-surface p-4 ring-1 ring-line" data-application-event>
                <p class="font-semibold">{{ $event->to_status === EmployerApplication::DECLINED ? 'Declined' : (EmployerApplication::STEPS[$event->to_status] ?? $event->to_status) }}</p>
                <p class="text-sm text-muted">{{ $event->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }} (DC time) · {{ $event->actorLabel() }}</p>
                <p class="mt-1">{{ $event->reason }}</p>
            </li>
        @endforeach
    </ol>
</section>
