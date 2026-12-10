// Theme choice logic with no page code in it, so tests can run it in node
// (tests/js/theme-harness.mjs). resources/js/theme.js wires it to the page.
//
// Three choices are saved in localStorage 'lg-theme': light, dark, system
// ("Match my device"). 'system' removes <html data-theme>, so the CSS
// prefers-color-scheme rule decides and follows the device live. Anything else
// saved, or storage that is empty or throws, counts as 'system'.
export const KEY = 'lg-theme';
export const LABELS = { light: 'Light', dark: 'Dark', system: 'Match my device' };
const BROWSER_COLORS = { light: '#ede8da', dark: '#0e1621' };

export const normalize = (value) => (value === 'light' || value === 'dark' ? value : 'system');

export function createTheme({ root, storage, media, metas = [] }) {
    const listeners = [];
    const read = () => {
        try {
            return normalize(storage.getItem(KEY));
        } catch {
            return 'system';
        }
    };
    let choice = read();

    const resolved = () => (choice === 'system' ? (media.matches ? 'dark' : 'light') : choice);

    const apply = () => {
        if (choice === 'system') delete root.dataset.theme;
        else root.dataset.theme = choice;
        root.dataset.themeChoice = choice;
        // The browser's own bar colour: follow an explicit choice, or give
        // back the two device-following values the page came with.
        metas.forEach((meta) => {
            meta.dataset.original ??= meta.content;
            meta.content = choice === 'system' ? meta.dataset.original : BROWSER_COLORS[choice];
        });
        listeners.forEach((fn) => fn({ choice, resolved: resolved() }));
    };

    media.addEventListener('change', () => {
        if (choice === 'system') apply();
    });

    return {
        choice: () => choice,
        resolved,
        onChange: (fn) => listeners.push(fn),
        // A person picked one. Blocked storage: it lasts until the next page.
        set(value) {
            choice = normalize(value);
            try {
                storage.setItem(KEY, choice);
            } catch {
                // Private mode or blocked storage.
            }
            apply();
        },
        // Another tab changed it, or the page just loaded.
        sync() {
            choice = read();
            apply();
        },
    };
}
