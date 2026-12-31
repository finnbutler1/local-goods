@php
    use App\Models\AlertSend;
    use App\Services\Alerts\AlertFile;
    use App\Services\Alerts\AlertWriter;
    use Illuminate\Support\Carbon;

    $emailKinds = [AlertSend::URGENT => 'Urgent', AlertSend::APP_ERRORS => 'App errors', AlertSend::FIXED => 'Fixed', AlertSend::SUMMARY => 'Daily summary', AlertSend::SAMPLE => 'Sample'];
    $errorKinds = [AlertFile::APP_ERROR => 'App error', AlertFile::SCHEDULED => 'Scheduled command', AlertFile::WEBHOOK => 'Message from Stripe', AlertFile::CLASH => 'Message from Stripe'];
@endphp

<x-app-shell title="Alerts" active="alerts">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Alerts</x-station-sign>
        <h1 class="page-title">Alerts</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">What is wrong now, and what was emailed</p>
        <p class="page-lede">Checked every five minutes. Urgent problems are emailed once when they start and once when they are fixed. A change to a platform admin's sign-in or access is emailed once. Everything else is in one summary a day, from 8:00 AM in DC.</p>
    </header>

    <section aria-labelledby="open-heading" class="space-y-4">
        <h2 id="open-heading" class="text-2xl font-semibold text-primary">Open problems</h2>
        @forelse ($open as $problem)
            <x-card as="article" data-open-problem="{{ $problem->kind->value }}">
                <h3 class="text-xl font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ $problem->kind->title() }}</h3>
                <p class="mt-2">{{ $problem->kind->explanation() }}</p>
                @if ($problem->place)
                    <p class="mt-2 wrap-anywhere">Where: {{ $problem->place }}</p>
                @endif
                <p class="mt-2"><strong>What to do:</strong> {{ $problem->kind->whatToDo() }}</p>
                <p class="mt-2 text-sm text-muted">Started {{ AlertWriter::time($problem->first_seen_at) }}.{{ $problem->kind->isNotice() ? ' Shown here for a day.' : '' }}{{ $problem->clear_since && ! $problem->kind->isNotice() ? ' Clear since '.AlertWriter::time($problem->clear_since).'; fixed once it stays clear for 30 minutes.' : '' }}</p>
                @if ($problem->kind->routeName() !== 'admin.alerts')
                    <p class="mt-2"><a href="{{ route($problem->kind->routeName()) }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">Open the page for this<span class="sr-only">: {{ $problem->kind->title() }}</span></a></p>
                @endif
            </x-card>
        @empty
            <x-empty-state>No urgent problem is open.</x-empty-state>
        @endforelse
    </section>

    <section aria-labelledby="database-heading">
        <h2 id="database-heading" class="text-2xl font-semibold text-primary">Database connection</h2>
        <p class="mt-2" data-database-connection>
            @if ($database === null)
                This copy of the app isn't on MySQL, so there is no connection to encrypt.
            @elseif ($database['cipher'] === '')
                The website's own connection is <strong>not encrypted</strong>.
            @else
                The website's own connection is <strong>encrypted</strong> ({{ $database['version'] }}, {{ $database['cipher'] }}).
            @endif
            @if ($tableChanges !== null)
                Its login @if ($tableChanges === []) <strong>can't</strong> @else <strong>can</strong> @endif create, change or drop tables.
            @endif
        </p>
    </section>

    <section aria-labelledby="sample-heading">
        <h2 id="sample-heading" class="text-2xl font-semibold text-primary">Alert emails</h2>
        <p class="mt-2">Alert emails are <strong data-alerts-on>{{ $whyOff === null ? 'on' : 'off' }}</strong>.</p>
        @if ($whyOff !== null)
            <p class="mt-2 text-sm text-muted">{{ $whyOff }} Alert emails need two settings in Beanstalk: ALERT_EMAIL, and MAIL_MAILER set to "ses". Problems are still listed here.</p>
        @endif
        <form method="POST" action="{{ route('admin.alerts.sample') }}" class="print-hide mt-3" data-busy="Sending the sample alert…">
            @csrf
            <x-button type="submit" :disabled="$whyOff !== null">Send a sample alert</x-button>
        </form>
        @if ($emails->isNotEmpty())
            <x-rtable label="Alert emails table" class="mt-4">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">The last alert emails, newest first</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr><th scope="col" class="px-5 py-3 font-semibold">When</th><th scope="col" class="px-5 py-3 font-semibold">Email</th><th scope="col" class="px-5 py-3 font-semibold">Result</th></tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($emails as $email)
                            <tr>
                                <td data-primary class="px-5 py-3 tabular">{{ AlertWriter::time($email->attempted_at) }}</td>
                                <td data-label="Email" class="px-5 py-3">{{ $emailKinds[$email->kind] ?? 'Alert' }}</td>
                                <td data-label="Result" class="px-5 py-3">{{ $email->outcome() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>

    <section aria-labelledby="errors-heading" class="space-y-3">
        <h2 id="errors-heading" class="text-2xl font-semibold text-primary">Errors in the last 7 days</h2>
        <p class="text-sm text-muted">Where they happened, never what they said: an error's message can hold personal data. It is in the server's log.</p>
        @if ($appErrors->isEmpty())
            <x-empty-state>No errors.</x-empty-state>
        @else
            <x-rtable label="Errors table">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Errors in the last 7 days, newest first</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr><th scope="col" class="px-5 py-3 font-semibold">Where</th><th scope="col" class="px-5 py-3 font-semibold">Kind</th><th scope="col" class="px-5 py-3 font-semibold">Page</th><th scope="col" class="px-5 py-3 font-semibold">Times</th><th scope="col" class="px-5 py-3 font-semibold">Last</th></tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($appErrors as $error)
                            <tr>
                                <td data-primary class="px-5 py-3 wrap-anywhere">{{ $error->place }}</td>
                                <td data-label="Kind" class="px-5 py-3">{{ $errorKinds[$error->kind] }}</td>
                                <td data-label="Page" class="px-5 py-3">{{ $error->route ?? 'None' }}</td>
                                <td data-label="Times" class="px-5 py-3 tabular">{{ $error->times }}</td>
                                <td data-label="Last" class="px-5 py-3 tabular">{{ AlertWriter::time(Carbon::parse($error->last_at, 'UTC')) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>

    <section aria-labelledby="fixed-heading" class="space-y-3">
        <h2 id="fixed-heading" class="text-2xl font-semibold text-primary">Fixed</h2>
        @if ($fixed->isEmpty())
            <x-empty-state>Nothing yet. Fixed problems stay here for a year.</x-empty-state>
        @else
            <x-rtable label="Fixed problems table">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Fixed problems, newest first</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr><th scope="col" class="px-5 py-3 font-semibold">Problem</th><th scope="col" class="px-5 py-3 font-semibold">Started</th><th scope="col" class="px-5 py-3 font-semibold">Clear since</th></tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($fixed as $problem)
                            <tr>
                                <td data-primary class="px-5 py-3 wrap-anywhere">{{ $problem->kind->title() }}{{ $problem->place ? ': '.$problem->place : '' }}</td>
                                <td data-label="Started" class="px-5 py-3 tabular">{{ AlertWriter::time($problem->first_seen_at) }}</td>
                                <td data-label="Clear since" class="px-5 py-3 tabular">{{ AlertWriter::time($problem->clear_since ?? $problem->fixed_at) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>
</div>
</x-app-shell>
