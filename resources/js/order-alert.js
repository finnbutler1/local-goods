// New-order alert on the merchant dashboard ([data-order-alert]).
// Polls a light JSON endpoint for sales newer than the last one seen (to-go
// orders and pay-code payments), only while this tab is visible. A banner says
// which kind, who and how much (initials only); a separate polite status line
// tells screen readers once per batch. Focus never moves. An optional short
// sound is off by default and remembered here.
//
// The cursor is the highest id seen plus the database it came from (scope);
// an answer from another database (a sandbox started in another tab, Start
// over) is matched by time instead (OrderAlertCursor). A refused poll (the
// shared sandbox session is another role for a while) only slows polling down.
// The tab that took a pay-code payment moves its own cursor past it, so it
// never alerts for its own sale; other tabs and devices still do.
const root = document.querySelector('[data-order-alert]');

if (root) {
    const url = root.dataset.orderAlertUrl;
    const banner = root.querySelector('[data-order-alert-banner]');
    const text = root.querySelector('[data-order-alert-text]');
    const link = root.querySelector('[data-order-alert-link]');
    const live = root.querySelector('[data-order-alert-live]');
    const soundBox = root.querySelector('[data-order-alert-sound]');
    const BASE = 10000;
    const MAX = 60000;
    let after = Number(root.dataset.orderAlertAfter) || 0;
    let scope = root.dataset.orderAlertScope || '';
    let since = Number(root.dataset.orderAlertSince) || 0;
    let delay = BASE;
    let timer = null;
    let busy = false;
    let stopped = false;
    let audio = null;
    let leaving = false;

    // This tab's own pay-code payment (set on the page shown right after it), kept per tab.
    const OWN_KEY = 'lg-order-alert-own';
    const passOwnSale = () => {
        try {
            const own = Number(root.dataset.orderAlertOwn) || 0;
            if (own > 0) window.sessionStorage.setItem(OWN_KEY, JSON.stringify({ scope, id: own }));
            const saved = JSON.parse(window.sessionStorage.getItem(OWN_KEY) || 'null');
            if (saved && saved.scope === scope && Number(saved.id) > after) after = Number(saved.id);
        } catch {
            // Without storage the page's own cursor already starts past it.
        }
    };
    passOwnSale();

    const SOUND_KEY = 'lg-order-sound';
    const soundOn = () => {
        try { return localStorage.getItem(SOUND_KEY) === 'on'; } catch { return false; }
    };
    const audioContext = () => {
        const Context = window.AudioContext || window.webkitAudioContext;
        if (!Context) return null;
        audio = audio || new Context();
        return audio;
    };
    const beep = () => {
        try {
            const context = audioContext();
            if (!context) return;
            if (context.state === 'suspended') context.resume();
            const tone = context.createOscillator();
            const volume = context.createGain();
            tone.frequency.value = 880;
            volume.gain.setValueAtTime(0.0001, context.currentTime);
            volume.gain.exponentialRampToValueAtTime(0.15, context.currentTime + 0.02);
            volume.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.35);
            tone.connect(volume).connect(context.destination);
            tone.start();
            tone.stop(context.currentTime + 0.4);
        } catch {
            // No sound is fine.
        }
    };

    if (soundBox) {
        soundBox.checked = soundOn();
        soundBox.addEventListener('change', () => {
            try { localStorage.setItem(SOUND_KEY, soundBox.checked ? 'on' : 'off'); } catch { /* lasts for this page */ }
            if (soundBox.checked) { audioContext(); beep(); }
        });
    }

    root.querySelector('[data-order-alert-dismiss]')?.addEventListener('click', () => { banner.hidden = true; });

    const show = (orders, more) => {
        const last = orders[orders.length - 1];
        const total = orders.length + more;
        const message = total === 1 ? last.message : `${total} new sales · latest: ${last.message}`;
        text.textContent = message;
        link.href = last.url;
        banner.hidden = false;
        live.textContent = '';
        window.setTimeout(() => { live.textContent = message; }, 50);
        if (soundOn()) beep();
    };

    const schedule = () => {
        window.clearTimeout(timer);
        timer = null;
        if (!stopped && document.visibilityState === 'visible') timer = window.setTimeout(check, delay);
    };

    async function check() {
        if (busy || stopped) return;
        busy = true;
        try {
            const query = new URLSearchParams({ after: String(after) });
            if (scope) query.set('scope', scope);
            if (since) query.set('since', String(since));
            const response = await fetch(`${url}?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.status === 401) {
                stopped = true;
            } else if (response.status === 403 || response.status === 404) {
                // Signed in as another role for now (the sandbox's shared session): ask again, slowly.
                delay = MAX;
            } else if (!response.ok) {
                delay = Math.min(delay * 2, MAX);
            } else {
                const data = await response.json();
                delay = BASE;
                if (data.orders.length > 0 && !leaving) show(data.orders, data.more || 0);
                if (typeof data.scope === 'string' && data.scope !== scope) {
                    scope = data.scope;
                    if (Number.isInteger(data.latest)) after = data.latest;
                } else if (Number.isInteger(data.latest) && data.latest > after) {
                    after = data.latest;
                }
                if (Number.isInteger(data.now)) since = data.now;
            }
        } catch {
            delay = Math.min(delay * 2, MAX);
        } finally {
            busy = false;
            schedule();
        }
    }

    // Leaving the page (taking a payment, any form): a poll that answers meanwhile shows nothing.
    document.addEventListener('submit', (event) => {
        window.setTimeout(() => { if (!event.defaultPrevented) leaving = true; }, 0);
    });
    // Back to this page from the browser's cache: pick up a payment this tab took meanwhile.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        leaving = false;
        passOwnSale();
        window.clearTimeout(timer);
        if (document.visibilityState === 'visible') check();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            window.clearTimeout(timer);
            check();
        } else {
            window.clearTimeout(timer);
            timer = null;
        }
    });

    schedule();
}
