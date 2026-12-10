// Phone menus as dialogs: <x-menu :modal="true"> (data-menu-modal). One script
// for the public Site menu and the app's Menu and More. Opening moves the
// sheet to the end of <body> (so it can sit above a backdrop whatever its
// parents' stacking is), dims the page, makes everything else inert, traps
// Tab, locks the page scroll and moves focus in. Closing (Close, the backdrop,
// Escape, choosing a link, or the menu button disappearing because the window
// grew to desktop width) puts all of it back and returns focus to the button.
//
// Live regions (toasts, role="status", aria-live, role="alert") are never made
// inert, so screen readers still hear announcements while a sheet is open.
const LIVE = '[data-toasts], [data-toast-live], [role="status"], [role="alert"], [aria-live]';
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

let current = null;

const isLive = (el) => el.matches(LIVE);
const holdsLive = (el) => el.querySelector(LIVE) !== null;

// Make everything outside `keep` inert, except live regions and the branches
// that lead to one (those are walked into instead).
function inertAround(keep, inerted) {
    const walk = (parent) => {
        for (const child of parent.children) {
            if (child === keep || child.contains(keep) || child.tagName === 'SCRIPT') continue;
            if (isLive(child)) continue;
            if (holdsLive(child)) {
                walk(child);
            } else if (!child.inert) {
                child.inert = true;
                inerted.push(child);
            }
        }
    };
    walk(document.body);
}

function openSheet(menu) {
    const button = menu.querySelector('[data-menu-button]');
    const panel = menu.querySelector('[data-menu-panel]');
    const marker = document.createComment('menu-sheet');
    const backdrop = document.createElement('div');
    backdrop.className = 'menu-backdrop';
    backdrop.dataset.menuBackdrop = '';
    backdrop.setAttribute('aria-hidden', 'true');

    const scrollY = window.scrollY;
    const inerted = [];

    panel.before(marker);
    document.body.append(panel);
    panel.dataset.open = '';
    inertAround(panel, inerted);
    // After the inert pass, so the backdrop can be tapped.
    document.body.append(backdrop);
    Object.assign(document.body.style, { position: 'fixed', top: `-${scrollY}px`, left: '0', right: '0', width: '100%' });
    button.setAttribute('aria-expanded', 'true');

    const items = () => [...panel.querySelectorAll(FOCUSABLE)].filter((el) => el.getClientRects().length > 0);
    const first = panel.querySelector('a[href]') ?? items()[0];
    first?.focus();

    current = { menu, button, panel, marker, backdrop, scrollY, inerted, items };
}

function closeSheet({ returnFocus = true } = {}) {
    if (!current) return;
    const { button, panel, marker, backdrop, scrollY, inerted } = current;
    current = null;

    delete panel.dataset.open;
    marker.replaceWith(panel);
    backdrop.remove();
    inerted.forEach((el) => (el.inert = false));
    Object.assign(document.body.style, { position: '', top: '', left: '', right: '', width: '' });
    window.scrollTo({ top: scrollY, left: 0, behavior: 'instant' });
    button.setAttribute('aria-expanded', 'false');
    if (returnFocus && button.getClientRects().length > 0) button.focus({ preventScroll: true });
}

document.querySelectorAll('[data-menu][data-menu-modal]').forEach((menu) => {
    menu.querySelector('[data-menu-button]').addEventListener('click', () => {
        if (current) closeSheet({ returnFocus: false });
        else openSheet(menu);
    });
});

document.addEventListener('click', (event) => {
    if (!current) return;
    if (event.target.closest('[data-menu-backdrop]') || event.target.closest('[data-menu-close]')) {
        closeSheet();
    } else if (current.panel.contains(event.target) && event.target.closest('a[href]')) {
        // Choosing a link (also one that stays on this page, like #how-it-works).
        closeSheet();
    }
});

document.addEventListener('keydown', (event) => {
    if (!current) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        closeSheet();
    } else if (event.key === 'Tab') {
        const list = current.items();
        if (list.length === 0) return event.preventDefault();
        const at = list.indexOf(document.activeElement);
        if (event.shiftKey && at <= 0) {
            event.preventDefault();
            list.at(-1).focus();
        } else if (!event.shiftKey && (at === -1 || at === list.length - 1)) {
            event.preventDefault();
            list[0].focus();
        }
    }
});

// Grown to desktop width (or rotated) while open: the phone button is gone, so
// close cleanly, with nothing left inert, locked or dimmed.
window.addEventListener('resize', () => {
    if (current && current.button.getClientRects().length === 0) closeSheet({ returnFocus: false });
});
// Leaving the page (or the back/forward cache keeping it): never stay open.
window.addEventListener('pagehide', () => closeSheet({ returnFocus: false }));
