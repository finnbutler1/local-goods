@props([
    'id',
    // Where the list opens: below the button (down) or above it (up, for the phone tab bar).
    'direction' => 'down',
    'align' => 'right',
    'buttonClass' => '',
    'panelClass' => '',
    'width' => 'w-64',
    // A phone menu that opens as a dialog sheet (resources/js/modal-menu.js):
    // the title names it, direction "up" slides it from the bottom, "down" from the top.
    'modal' => false,
    'title' => null,
])

{{-- Disclosure menu (ADR 0025): a real button with aria-expanded and
     aria-controls, and a list of links and buttons. resources/js/app.js adds
     the keyboard: Enter/Space open, arrows and Home/End move, Escape closes
     and returns focus to the button, clicking or tabbing away closes.
     Without JavaScript the list simply shows, so nothing is out of reach. --}}
<div data-menu @if ($modal) data-menu-modal @endif {{ $attributes->class('relative') }}>
    <button type="button" id="{{ $id }}-button" aria-expanded="false" aria-controls="{{ $id }}" data-menu-button @class([$buttonClass])>{{ $trigger }}</button>
    @if ($modal)
        {{-- Phone sheet: a dialog. While open, modal-menu.js moves it to the end of <body>
             with a backdrop, makes the rest of the page inert, traps Tab, locks the
             scroll and puts focus back on the button when it closes. --}}
        <div id="{{ $id }}" data-menu-panel data-sheet="{{ $direction === 'up' ? 'bottom' : 'top' }}" role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title" @class([
            'menu-panel menu-sheet z-40 rounded-2xl border-2 border-frame bg-surface p-1.5 text-ink shadow-[0_8px_24px_-8px_rgb(18_24_32/0.35)]',
            'top-full mt-2' => $direction === 'down',
            'bottom-full mb-2' => $direction === 'up',
            'right-0' => $align === 'right',
            'left-0' => $align === 'left',
            $width,
            $panelClass,
        ])>
            <div class="menu-sheet-head">
                <h2 id="{{ $id }}-title" class="text-base font-bold">{{ $title }}</h2>
                <button type="button" data-menu-close class="menu-sheet-close">Close<span class="sr-only"> {{ $title }}</span></button>
            </div>
            {{ $slot }}
        </div>
    @else
    <div id="{{ $id }}" data-menu-panel @class([
        'menu-panel z-40 max-w-[calc(100vw-2rem)] rounded-2xl border-2 border-frame bg-surface p-1.5 text-ink shadow-[0_8px_24px_-8px_rgb(18_24_32/0.35)]',
        'top-full mt-2' => $direction === 'down',
        'bottom-full mb-2' => $direction === 'up',
        'right-0' => $align === 'right',
        'left-0' => $align === 'left',
        $width,
        $panelClass,
    ])>
        {{ $slot }}
    </div>
    @endif
</div>
