@php
    use App\Enums\AuditAction;
    use App\Support\AuditLineText;

    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3';
    $filtered = array_filter($filters) !== [];
@endphp

<x-app-shell title="Audit Log" active="audit-log">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Audit Log</x-station-sign>
        <h1 class="page-title">Audit Log</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Who did what, and when</p>
        <p class="page-lede">Money decisions, settings, access, passwords, sign-ins and downloads. Lines are only ever added. Passwords, codes, links, card details, names and emails are never written here; people are shown by initials and account number.</p>
        <p class="mt-3 text-sm text-muted">It starts on the day it was switched on: nothing earlier was filled in. Sign-ins and downloads are deleted after {{ config('retention.audit_sign_in_months') }} months. Everything else is kept {{ config('retention.financial_record_years') }} years.</p>
    </header>

    <section aria-labelledby="lines-heading" class="space-y-4">
        <h2 id="lines-heading" class="text-2xl font-semibold text-primary">What happened</h2>

        <form method="GET" action="{{ route('admin.audit-log') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end" aria-label="Filter the audit log">
            <x-error-summary :fields="['person' => 'Person', 'kind' => 'Kind', 'from' => 'First day', 'to' => 'Last day']" />
            <x-field name="person" label="Person">
                <select id="person" name="person" class="{{ $input }}">
                    <option value="">Everyone</option>
                    @foreach ($people as $id)<option value="{{ $id }}" @selected((int) ($filters['person'] ?? 0) === (int) $id)>{{ AuditLineText::person($users->get($id), (int) $id) }}</option>@endforeach
                </select>
            </x-field>
            <x-field name="kind" label="Kind">
                <select id="kind" name="kind" class="{{ $input }}">
                    <option value="">Everything</option>
                    @foreach (AuditAction::GROUPS as $key => $label)<option value="{{ $key }}" @selected(($filters['kind'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </x-field>
            <x-field name="from" label="First day">
                <input id="from" name="from" type="date" value="{{ $filters['from'] ?? '' }}" class="{{ $input }}">
            </x-field>
            <x-field name="to" label="Last day">
                <input id="to" name="to" type="date" value="{{ $filters['to'] ?? '' }}" class="{{ $input }}">
            </x-field>
            <x-button type="submit" variant="secondary">Show</x-button>
        </form>
        @if ($filtered)
            <p><a href="{{ route('admin.audit-log') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">Clear the filter</a></p>
        @endif

        @if ($lines->isEmpty())
            <x-empty-state>{{ $filtered ? 'Nothing matches that filter.' : 'Nothing yet.' }}</x-empty-state>
        @else
            <x-rtable label="Audit log table">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Audit log, newest first. Times are DC time.</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr><th scope="col" class="px-5 py-3 font-semibold">What</th><th scope="col" class="px-5 py-3 font-semibold">When (DC time)</th><th scope="col" class="px-5 py-3 font-semibold">Who</th><th scope="col" class="px-5 py-3 font-semibold">About</th><th scope="col" class="px-5 py-3 font-semibold">Details</th></tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($lines as $line)
                            <tr data-audit-line="{{ $line->action->value }}">
                                <td data-primary class="px-5 py-3 font-semibold">{{ $line->action->label() }}</td>
                                <td data-label="When (DC time)" class="px-5 py-3 tabular">{{ $line->occurred_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }}</td>
                                <td data-label="Who" class="px-5 py-3">{{ AuditLineText::who($line) }}{{ $line->actor_role ? ' ('.$line->actor_role->label().')' : '' }}</td>
                                <td data-label="About" class="px-5 py-3">
                                    @if ($about = AuditLineText::about($line))
                                        @if ($page = AuditLineText::page($line))
                                            <a href="{{ $page }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">{{ $about }}</a>
                                        @else
                                            {{ $about }}
                                        @endif
                                    @endif
                                    {{ $line->district_id ? ($districts[$line->district_id] ?? 'A district that no longer exists') : ($about ? '' : 'The whole site') }}
                                </td>
                                <td data-label="Details" class="px-5 py-3">{{ AuditLineText::details($line) ?: 'None' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            @if ($lines->hasPages())
                <nav aria-label="Pages of the audit log" class="print-hide flex gap-6">
                    @if ($lines->previousPageUrl())<a href="{{ $lines->previousPageUrl() }}" rel="prev" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">Newer</a>@endif
                    @if ($lines->nextPageUrl())<a href="{{ $lines->nextPageUrl() }}" rel="next" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">Older</a>@endif
                </nav>
            @endif
        @endif
    </section>
</div>
</x-app-shell>
