@props(['onDark' => false])

{{-- Theme choice for the header: Light, Dark or Match my device. A button
     (aria-expanded, aria-controls, named "Theme: <choice>" by theme.js) opens a
     panel with a native radio group, so no menu roles are needed. The saved
     choice is localStorage 'lg-theme'; "Match my device" removes data-theme and
     the CSS follows the device live. Hidden without JavaScript (nothing to
     choose then; the page follows the device). on-dark: for a station-sign
     header, which is dark in both modes. data-theme-toggle is what print hides. --}}
<div data-theme-toggle data-theme-menu {{ $attributes->class('theme-menu') }}>
    <button type="button" id="theme-menu-button" data-theme-menu-button aria-expanded="false" aria-controls="theme-menu-panel" aria-label="Theme: Match my device" title="Theme"
        @class(['theme-menu-button grid size-11 shrink-0 place-items-center rounded-full border-2 active:translate-y-px',
            'border-night-muted text-on-night hover:bg-night-soft aria-expanded:bg-night-soft' => $onDark,
            'border-edge bg-surface text-ink hover:border-ink aria-expanded:border-ink' => ! $onDark])>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="ticon ticon-light size-5" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4"/></svg>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="ticon ticon-dark size-5" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z"/></svg>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="ticon ticon-system size-5" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg>
    </button>
    <div id="theme-menu-panel" data-theme-menu-panel class="menu-panel z-40 top-full right-0 mt-2 w-60 max-w-[calc(100vw-1rem)] rounded-2xl border-2 border-frame bg-surface p-1.5 text-ink shadow-[0_8px_24px_-8px_rgb(18_24_32/0.35)]">
        <fieldset>
            <legend class="sr-only">Theme</legend>
            @foreach (['light' => 'Light', 'dark' => 'Dark', 'system' => 'Match my device'] as $value => $label)
                <label class="theme-option"><input type="radio" name="theme-choice" value="{{ $value }}" @checked($value === 'system')>{{ $label }}</label>
            @endforeach
        </fieldset>
    </div>
    <p data-theme-status role="status" aria-live="polite" class="sr-only"></p>
</div>
