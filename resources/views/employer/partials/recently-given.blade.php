{{-- What was given lately, on the employer dashboard and a building's home (ADR 0062). Never what anyone spent. --}}
@php use App\Support\Money; @endphp
            @if ($allocationGroups->isEmpty())
                <p class="ledger-note mt-3 border-dashed text-muted">Nothing given yet.</p>
            @else
                <ul id="allocation-rows" class="mt-3 divide-y divide-line border-t-[3px] border-b border-t-ink border-b-line">
                    @foreach ($allocationGroups as $group)
                        @php
                            $count = $group['allocations']->count();
                            $date = $group['at']->setTimezone('America/New_York')->format('M j, Y');
                        @endphp
                        @if ($count === 1)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-3" @if ($loop->index >= \App\Support\ShowMore::GIVEN) data-more @endif>
                                <div>
                                    <p class="tabular font-semibold">{{ $group['allocations']->first()->employee->publicLabel() }}</p>
                                    <p class="text-sm text-muted">{{ $group['occasion']->label() }} · {{ $date }}</p>
                                </div>
                                <p class="ledger-num font-semibold">{{ Money::format($group['amount_cents']) }}</p>
                            </li>
                        @else
                            <li @if ($loop->index >= \App\Support\ShowMore::GIVEN) data-more @endif>
                                <details class="group">
                                    <summary class="flex cursor-pointer list-none items-start justify-between gap-3 py-3 hover:bg-band/50 [&::-webkit-details-marker]:hidden">
                                        <span class="min-w-0">
                                            <span class="flex items-center gap-1.5 font-semibold">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0 text-primary transition-transform group-open:rotate-90" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                                                {{ $group['occasion']->shortLabel() }} · {{ $count }} {{ $employer->organizationKind()->people() }}
                                            </span>
                                            <span class="block pl-5.5 text-sm text-muted">{{ Money::format($group['amount_cents']) }} each · {{ $date }}</span>
                                        </span>
                                        <span class="ledger-num shrink-0 font-semibold">{{ Money::format($group['amount_cents'] * $count) }}</span>
                                    </summary>
                                    <ul class="grid grid-cols-2 gap-x-4 gap-y-1 bg-band/60 px-4 py-3 text-sm sm:grid-cols-3" aria-label="{{ $count }} {{ $employer->organizationKind()->people() }} in this allocation">
                                        @foreach ($group['allocations'] as $allocation)
                                            <li class="tabular">{{ $allocation->employee->publicLabel() }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            </li>
                        @endif
                    @endforeach
                </ul>
                <x-show-more target="allocation-rows" :limit="\App\Support\ShowMore::GIVEN" :loaded="$allocationGroups->count()" :noun="request()->routeIs('building.*') ? 'gifts' : 'allocations'"
                    :total="$showAllGiven ? null : $allocationGroupsTotal" :reload="route($employer->organizationKind()->homeRoute(), ['all_given' => 1]).'#allocations-heading'" />
            @endif
