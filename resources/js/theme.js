import { createTheme, KEY, LABELS } from './theme-core.js';

// Theme control: <x-theme-toggle> ([data-theme-menu]). A button (aria-expanded,
// aria-controls) opens a panel with a native radio group: Light, Dark, Match
// my device. Arrow keys move and pick (native radios), Enter closes, Escape
// closes and returns focus to the button, a click or Tab outside closes.
const theme = createTheme({
    root: document.documentElement,
    storage: {
        getItem: (key) => window.localStorage.getItem(key),
        setItem: (key, value) => window.localStorage.setItem(key, value),
    },
    media: window.matchMedia('(prefers-color-scheme: dark)'),
    metas: [...document.querySelectorAll('meta[name="theme-color"]')],
});

const menus = [...document.querySelectorAll('[data-theme-menu]')];

const show = () => menus.forEach((menu) => {
    const choice = theme.choice();
    menu.querySelector('[data-theme-menu-button]').setAttribute('aria-label', `Theme: ${LABELS[choice]}`);
    menu.querySelectorAll('input[type="radio"]').forEach((radio) => (radio.checked = radio.value === choice));
});
theme.onChange(show);
theme.sync();
window.addEventListener('storage', (event) => {
    if (event.key === KEY) theme.sync();
});

menus.forEach((menu) => {
    const button = menu.querySelector('[data-theme-menu-button]');
    const panel = menu.querySelector('[data-theme-menu-panel]');
    const status = menu.querySelector('[data-theme-status]');
    const isOpen = () => button.getAttribute('aria-expanded') === 'true';

    // Keep the panel inside the screen (it is right-aligned under the button).
    const keepOnScreen = () => {
        panel.style.translate = '';
        const box = panel.getBoundingClientRect();
        const room = document.documentElement.clientWidth - 8;
        if (box.left < 8) panel.style.translate = `${8 - box.left}px 0`;
        else if (box.right > room) panel.style.translate = `${room - box.right}px 0`;
    };
    const open = () => {
        button.setAttribute('aria-expanded', 'true');
        panel.dataset.open = '';
        keepOnScreen();
        (panel.querySelector('input:checked') ?? panel.querySelector('input'))?.focus();
    };
    const close = (returnFocus) => {
        if (!isOpen()) return;
        button.setAttribute('aria-expanded', 'false');
        delete panel.dataset.open;
        if (returnFocus) button.focus();
    };

    button.addEventListener('click', () => (isOpen() ? close(true) : open()));
    menu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen()) {
            event.preventDefault();
            event.stopPropagation();
            close(true);
        } else if (event.key === 'Enter' && event.target.matches('input[type="radio"]')) {
            event.preventDefault();
            close(true);
        }
    });
    panel.addEventListener('change', (event) => {
        theme.set(event.target.value);
        // One polite announcement per change.
        status.textContent = '';
        status.textContent = `Theme: ${LABELS[theme.choice()]}`;
    });

    // Safari doesn't focus a clicked control, so focus can leave on mouse-down:
    // ignore that while the pointer is pressed inside.
    let pressing = false;
    menu.addEventListener('pointerdown', () => (pressing = true));
    document.addEventListener('pointerup', () => setTimeout(() => (pressing = false)));
    menu.addEventListener('focusout', (event) => {
        if (!pressing && !menu.contains(event.relatedTarget)) close(false);
    });
    document.addEventListener('click', (event) => {
        if (!menu.contains(event.target)) close(false);
    });
    window.addEventListener('resize', () => isOpen() && keepOnScreen());
});
