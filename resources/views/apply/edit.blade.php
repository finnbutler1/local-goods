@extends('layouts.app')

@section('title', 'Correct your application · Local Goods')

@section('content')
    <div class="mx-auto max-w-3xl space-y-8 px-4 py-12 sm:px-6">
        @include('apply.partials.prototype-notice')
        <header>
            <p class="mb-4"><a href="{{ route('apply.status') }}" class="tap-target font-semibold text-primary underline underline-offset-4"><span aria-hidden="true">←</span> Back to my application</a></p>
            <h1 class="page-title">{{ $application->lacksAnswers() ? 'Finish your application' : 'Correct your answers' }}</h1>
            <p class="page-lede">You can change anything until the BID decides. When you send this, you sign again and the checks start over.</p>
        </header>
        @if ($application->correction_note)
            <x-card as="section" aria-labelledby="note-heading">
                <h2 id="note-heading" class="text-xl font-semibold text-primary">What we asked you to correct</h2>
                <p class="mt-2 whitespace-pre-line">{{ $application->correction_note }}</p>
            </x-card>
        @endif
        <form method="POST" action="{{ route('apply.correct') }}" data-busy="Saving your answers…" class="grid gap-6" novalidate>
            @csrf
            <x-error-summary prefix="apply-" :others="true" :fields="\App\Services\Districts\ApplicantAnswers::LABELS" />
            @include('apply.partials.fields')
            <p class="text-sm text-muted">Your answers are stored and shared the same way as when you first applied: see <a href="{{ route('privacy') }}" class="font-semibold text-primary underline underline-offset-4">Privacy</a>.</p>
            <div><x-button type="submit">Sign and send my answers</x-button></div>
        </form>
    </div>
@endsection
