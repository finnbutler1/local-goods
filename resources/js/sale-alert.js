// Merchant sale pop-up ([data-sale-alert], on every page a merchant opens;
// App\Support\SaleAlert). Polls a light JSON endpoint for rows added to the
// merchant's "Redemptions received" list since the last one seen (to-go
// orders and pay-code payments), only while this tab is visible, and shows
// each batch as the app's own toast (resources/js/toast.js): who (initials),
// what, how much, and its status in plain words. Focus never moves; screen
// readers hear it through the toast area's polite status line. An optional
// short sound is off by default and set on the dashboard.
//
// The cursor is the highest id seen plus the database it came from (scope);
// an answer from another database (a sandbox started in another tab, Start
// over) is matched by time instead (OrderAlertCursor). Within one database the
// cursor only moves over sales an answer listed, never to a bare `latest`. The tab keeps its
// cursor from page to page, so moving around never loses a sale. A refused
// poll only slows polling down; only signed out (401) stops it. The tab that
// confirmed a pay-code payment skips that one sale (its own toast already
// said so); other tabs and devices still pop up.
const root = document.querySelector('[data-sale-alert]');

if (root) {
    const url = root.dataset.saleAlertUrl;
    const soundBox = document.querySelector('[data-sale-alert-sound]');
    const BASE = 10000;
    const MAX = 60000;
    // A submit that never leaves the page (a download) must not silence the pop-ups for good.
    const LEAVING_FOR = 10000;
    let after = Number(root.dataset.saleAlertAfter) || 0;
    let scope = root.dataset.saleAlertScope || '';
    let since = Number(root.dataset.saleAlertSince) || 0;
    let delay = BASE;
    let timer = null;
    let busy = false;
    let stopped = false;
    let audio = null;
    let leavingUntil = 0;

    // Per tab (sessionStorage): where this tab got to, so a sale that came in while it moved from
    // one merchant page to the next still pops up on the next one; and the pay-code payments this
    // tab confirmed itself (set on the page shown right after), which never pop up here.
    const CURSOR_KEY = 'lg-sale-alert-cursor';
    const OWN_KEY = 'lg-sale-alert-own';
    const LOOKBACK = 3600;
    let own = [];
    const read = (key) => {
        try { return JSON.parse(window.sessionStorage.getItem(key) || 'null'); } catch { return null; }
    };
    const write = (key, value) => {
        try { window.sessionStorage.setItem(key, JSON.stringify(value)); } catch { /* this page only */ }
    };
    const restore = () => {
        const saved = read(OWN_KEY);
        own = saved && saved.scope === scope && Array.isArray(saved.ids) ? saved.ids.map(Number) : [];
        const mine = Number(root.dataset.saleAlertOwn) || 0;
        if (mine > 0 && !own.includes(mine)) own = [...own, mine].slice(-20);
        write(OWN_KEY, { scope, ids: own });

        const cursor = read(CURSOR_KEY);
        const pageSince = Number(root.dataset.saleAlertSince) || 0;
        if (cursor && cursor.scope === scope && Number(cursor.after) < after && Number(cursor.since) >= pageSince - LOOKBACK) {
            after = Number(cursor.after);
            since = Number(cursor.since);
        }
        write(CURSOR_KEY, { scope, after, since });
    };
    restore();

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

    // Inside a sandbox the visitor can change which merchant they view as in another tab: then say where.
    const pageMerchant = root.dataset.saleAlertMerchant || '';
    const show = (orders, more, merchant) => {
        const last = orders[orders.length - 1];
        const total = orders.length + more;
        const where = merchant && pageMerchant && merchant !== pageMerchant ? ` at ${merchant}` : '';
        const message = (total === 1 ? last.message : `${total} new sales · latest: ${last.message}`) + where;
        window.LocalGoods?.toast?.({ text: message });
        if (soundOn()) beep();
    };

    // How far an answer from this tab's own database lets the cursor move: to the highest sale it
    // listed, or to `latest` when it counted more than it listed (they were in the toast's total).
    // Never to `latest` alone: a sale the answer didn't list must be asked for again, not skipped
    // (live, 2026-12-10: latest 1963 with no orders, and 1963 never popped up).
    const reached = (data) => {
        const ids = (Array.isArray(data.orders) ? data.orders : []).map((order) => Number(order.id)).filter(Number.isInteger);
        if (ids.length === 0) return after;
        if (Number(data.more) > 0 && Number.isInteger(data.latest)) return data.latest;
        return Math.max(...ids);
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
                // Not a merchant here for now: ask again, slowly.
                delay = MAX;
            } else if (!response.ok) {
                delay = Math.min(delay * 2, MAX);
            } else {
                const data = await response.json();
                delay = BASE;
                // Leaving (a form was sent): keep the cursor where it was, so the next page shows these.
                if (Date.now() >= leavingUntil) {
                    const fresh = data.orders.filter((order) => !own.includes(Number(order.id)));
                    if (fresh.length > 0) show(fresh, data.more || 0, data.merchant);
                    if (typeof data.scope === 'string' && data.scope !== scope) {
                        scope = data.scope;
                        own = [];
                        if (Number.isInteger(data.latest)) after = data.latest;
                    } else {
                        after = Math.max(after, reached(data));
                    }
                    if (Number.isInteger(data.now)) since = data.now;
                    write(CURSOR_KEY, { scope, after, since });
                }
            }
        } catch {
            delay = Math.min(delay * 2, MAX);
        } finally {
            busy = false;
            schedule();
        }
    }

    // The counter page took a payment without a reload (counter.js): this tab already shows it.
    document.addEventListener('lg:own-sale', (event) => {
        own = [...own, Number(event.detail)].slice(-20);
        write(OWN_KEY, { scope, ids: own });
    });

    // Leaving the page (taking a payment, any form): a poll that answers meanwhile changes
    // nothing; the next page in this tab carries on from here. Lifted after a while in case
    // the page never left (a download).
    document.addEventListener('submit', (event) => {
        window.setTimeout(() => { if (!event.defaultPrevented) leavingUntil = Date.now() + LEAVING_FOR; }, 0);
    });
    // Back to this page from the browser's cache: pick up a payment this tab took meanwhile.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        leavingUntil = 0;
        restore();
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
