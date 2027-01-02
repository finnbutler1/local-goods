{{-- Two ways to pay (ADR 0026), on Pay and on a shop's page. Real tabs with arrow keys when JavaScript runs; plain links without it. $tabUrl: way => address. --}}
<div role="tablist" aria-label="How to pay" class="grid grid-cols-2 overflow-hidden rounded-2xl border-2 border-frame bg-surface">
    @foreach ([
        'to-go' => ['Order to go', 'Order ahead, pick it up', '<path d="M6 8h12l-1 12H7L6 8Z"/><path d="M9 8a3 3 0 0 1 6 0"/>'],
        'in-person' => ['Pay in person', 'Show a code at the counter', '<rect x="7" y="3" width="10" height="18" rx="2"/><path d="M10 7h4M10 12h4M10 16h4"/>'],
    ] as $key => [$label, $description, $icon])
        <a role="tab" id="tab-{{ $key }}" href="{{ $tabUrl($key) }}#wallet-tabs"
           aria-controls="panel-{{ $key }}" aria-selected="{{ $way === $key ? 'true' : 'false' }}" tabindex="{{ $way === $key ? '0' : '-1' }}"
           class="group relative flex min-h-20 flex-col items-start justify-center gap-0.5 px-3.5 py-3 text-left text-ink not-first:border-l-2 not-first:border-frame hover:bg-primary-tint aria-selected:bg-primary aria-selected:text-on-primary aria-selected:shadow-[inset_0_-6px_0_0_var(--color-on-primary)] sm:min-h-22 sm:px-4">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-6" aria-hidden="true">{!! $icon !!}</svg>
            <span class="mt-1 text-[1.0625rem] leading-tight font-extrabold group-aria-selected:underline group-aria-selected:decoration-2 group-aria-selected:underline-offset-4">{{ $label }}</span>
            <span class="text-[0.8125rem] leading-snug font-normal">{{ $description }}</span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" class="absolute top-2.5 right-2.5 hidden size-5 group-aria-selected:block" aria-hidden="true" data-selected-mark><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="m7.5 12.5 3 3 6-7"/></svg>
        </a>
    @endforeach
</div>
