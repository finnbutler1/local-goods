{{-- Groups (ADR 0061): names, amounts and who is in each. Never spending, participation or what is left:
     a small group would give one person away. --}}
@php
    use App\Support\Money;
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $mayAdd = $mayArchive && ! $termsPending;
    $dollars = fn (int $cents) => number_format($cents / 100, 2, '.', '');
    $nameHint = 'Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it. Don\'t name a private reason, such as medical leave.';
@endphp
<x-app-shell title="Groups" active="people" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Groups</h1>
        <p class="page-lede">Give some people a different monthly amount. Everyone else has your standard amount, {{ Money::format($employer->monthly_allowance_cents) }}.</p>
        <p class="mt-2 text-muted">A group gives nobody credits by itself. <a href="{{ route('employer.monthly') }}" class="font-semibold text-primary underline underline-offset-4">Repeat last month</a> uses its amount, once you approve. We never show spending by group.</p>
        <p class="mt-2"><a href="{{ route('employer.people') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to People</a></p>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't change groups.</p>
    @elseif ($refusal !== null)
        <p class="ledger-note text-sm">{{ $refusal }}</p>
    @elseif ($termsPending)
        <p class="ledger-note text-sm" data-terms-pending-note>{{ \App\Services\Employers\EmployerTerms::message($employer) }} <a href="{{ route('employer.dashboard') }}#terms" class="font-semibold text-primary underline underline-offset-4">Go to the terms</a></p>
    @endif

    <section id="groups" aria-labelledby="groups-heading" class="scroll-mt-24 space-y-4">
        <h2 id="groups-heading" class="text-2xl font-semibold text-primary">Your groups</h2>
        @forelse ($groups as $group)
            @php $members = $inGroup->get($group->id, collect()); $bag = 'group'.$group->id; @endphp
            <x-card class="space-y-3" data-group>
                <h3 class="text-xl font-bold"><x-breakable :value="$group->name" /></h3>
                <p>{{ Money::format($group->monthly_cents) }} a month · {{ $members->count() === 1 ? '1 person' : $members->count().' people' }}</p>
                @if ($members->isNotEmpty())
                    <details>
                        <summary class="tap-target cursor-pointer font-semibold text-primary">Who is in it<span class="sr-only">: {{ $group->name }}</span></summary>
                        <p class="mt-2">{{ $members->map->publicLabel()->implode(', ') }}</p>
                    </details>
                @endif
                @if ($mayAdd)
                    <details class="print-hide" @if ($errors->getBag($bag)->any()) open @endif>
                        <summary class="tap-target cursor-pointer font-semibold text-primary">Change<span class="sr-only"> {{ $group->name }}</span></summary>
                        <form method="POST" action="{{ route('employer.groups.update', $group) }}" data-busy="Saving…" class="mt-3 max-w-xl space-y-4">
                            @csrf
                            <x-error-summary :bag="$bag" :fields="['group_name' => ['Name', 'name-'.$group->id], 'monthly' => ['Each month', 'monthly-'.$group->id]]" />
                            <x-field name="group_name" :id="'name-'.$group->id" label="Name" :hint="$nameHint" :error="$errors->getBag($bag)->first('group_name') ?: null">
                                <input id="name-{{ $group->id }}" name="group_name" type="text" required minlength="2" maxlength="60" autocomplete="off" value="{{ $group->name }}" class="{{ $input }}">
                            </x-field>
                            <x-field name="monthly" :id="'monthly-'.$group->id" label="Each month, in dollars" :error="$errors->getBag($bag)->first('monthly') ?: null">
                                <input id="monthly-{{ $group->id }}" name="monthly" type="text" inputmode="decimal" required maxlength="10" autocomplete="off" value="{{ $dollars($group->monthly_cents) }}" class="{{ $input }}">
                            </x-field>
                            <x-button type="submit" size="sm">Save<span class="sr-only"> {{ $group->name }}</span></x-button>
                        </form>
                    </details>
                @endif
                @if ($mayArchive && $members->isEmpty())
                    <form method="POST" action="{{ route('employer.groups.archive', $group) }}" data-busy="Archiving…" class="print-hide">
                        @csrf
                        <x-button type="submit" size="sm" variant="secondary">Archive<span class="sr-only"> {{ $group->name }}</span></x-button>
                    </form>
                @endif
            </x-card>
        @empty
            <p class="text-muted">No groups yet. Everyone has the standard amount.</p>
        @endforelse
    </section>

    @if ($mayAdd)
        <section id="add" aria-labelledby="add-heading" class="max-w-xl scroll-mt-24 space-y-4">
            <h2 id="add-heading" class="text-2xl font-semibold text-primary">Add a group</h2>
            <form method="POST" action="{{ route('employer.groups.store') }}" data-busy="Adding…" class="space-y-4">
                @csrf
                <x-request-key action="group" />
                <x-error-summary bag="group" :fields="['group_name' => ['Name', 'group-name'], 'monthly' => ['Each month', 'group-monthly']]" />
                <x-field name="group_name" id="group-name" label="Name" :hint="$nameHint" :error="$errors->getBag('group')->first('group_name') ?: null">
                    <input id="group-name" name="group_name" type="text" required minlength="2" maxlength="60" autocomplete="off" value="{{ old('group_name') }}" class="{{ $input }}">
                </x-field>
                <x-field name="monthly" id="group-monthly" label="Each month, in dollars" :error="$errors->getBag('group')->first('monthly') ?: null">
                    <input id="group-monthly" name="monthly" type="text" inputmode="decimal" required maxlength="10" autocomplete="off" value="{{ old('monthly') }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit">Add the group</x-button>
            </form>
        </section>

        @if ($people->isNotEmpty() && $groups->isNotEmpty())
            <section id="move" aria-labelledby="move-heading" class="max-w-xl scroll-mt-24 space-y-4">
                <h2 id="move-heading" class="text-2xl font-semibold text-primary">Put people in a group</h2>
                <p class="text-muted">Each person is in one group, or none. People who left aren't listed.</p>
                <form method="POST" action="{{ route('employer.groups.move') }}" data-busy="Moving…" class="space-y-4">
                    @csrf
                    <x-error-summary bag="move" :fields="['to' => ['Move to', 'move-to'], 'employee_ids' => ['People', 'move-people']]" />
                    <x-field name="to" id="move-to" label="Move to" :error="$errors->getBag('move')->first('to') ?: null">
                        <select id="move-to" name="to" required class="{{ $input }}">
                            <option value="">Choose</option>
                            @foreach ($groups as $group)
                                <option value="{{ $group->id }}">{{ $group->name }} ({{ Money::format($group->monthly_cents) }})</option>
                            @endforeach
                            <option value="0">No group: the standard amount ({{ Money::format($employer->monthly_allowance_cents) }})</option>
                        </select>
                    </x-field>
                    <fieldset id="move-people" tabindex="-1">
                        <legend class="font-semibold">People</legend>
                        <div class="mt-2 max-h-96 overflow-y-auto rounded-xl border-2 border-edge px-3 py-2" role="region" tabindex="0" aria-label="People to move">
                            @foreach ($people as $person)
                                <label class="flex min-h-11 items-center gap-3">
                                    <input type="checkbox" name="employee_ids[]" value="{{ $person->id }}" class="size-5">
                                    <span>{{ $person->publicLabel() }}@if ($person->employee_group_id) <span class="text-sm text-muted">· {{ $groups->firstWhere('id', $person->employee_group_id)?->name }}</span>@endif</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <x-button type="submit">Move them</x-button>
                </form>
            </section>
        @endif
    @endif

    @if ($archived->isNotEmpty())
        <section aria-labelledby="archived-heading" class="space-y-4">
            <h2 id="archived-heading" class="text-2xl font-semibold text-primary">Archived</h2>
            <ul class="space-y-3">
                @foreach ($archived as $group)
                    <li class="flex flex-wrap items-center gap-3">
                        <span><x-breakable :value="$group->name" /> · {{ Money::format($group->monthly_cents) }} a month</span>
                        @if ($mayAdd)
                            <form method="POST" action="{{ route('employer.groups.restore', $group) }}" data-busy="Bringing back…" class="print-hide">
                                @csrf
                                <x-button type="submit" size="sm" variant="secondary">Bring back<span class="sr-only"> {{ $group->name }}</span></x-button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
</x-app-shell>
