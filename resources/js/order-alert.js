// New-order alert on the merchant dashboard ([data-order-alert]).
// Polls a light JSON endpoint for orders newer than the last one seen, only
// while this tab is visible. A banner says who and how much (initials only);
// a separate polite status line tells screen readers once per batch. Focus
// never moves. An optional short sound is off by default and remembered here.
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
    let delay = BASE;
    let timer = null;
    let busy = false;
    let stopped = false;
    let audio = null;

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

    const describe = (order) => `${order.initials} · ${order.amount}${order.status === 'under_review' ? ' (held for review)' : ''}`;

    const show = (orders, more) => {
        const last = orders[orders.length - 1];
        const total = orders.length + more;
        const message = total === 1
            ? `New order from ${describe(last)}`
            : `${total} new orders · latest from ${describe(last)}`;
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
            const response = await fetch(`${url}?after=${after}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.status === 403 || response.status === 404 || response.status === 401) {
                stopped = true;
            } else if (!response.ok) {
                delay = Math.min(delay * 2, MAX);
            } else {
                const data = await response.json();
                delay = BASE;
                if (data.orders.length > 0) show(data.orders, data.more || 0);
                if (Number.isInteger(data.latest) && data.latest > after) after = data.latest;
            }
        } catch {
            delay = Math.min(delay * 2, MAX);
        } finally {
            busy = false;
            schedule();
        }
    }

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
