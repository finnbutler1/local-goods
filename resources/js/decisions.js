// Tells an open wallet or shop page that a payment that waited has been
// decided (ADR 0059; [data-decisions], App\Services\Reviews\PaymentDecisions).
// Asks every 8 seconds, only while the page is on screen. It says so in a
// pop-up that never moves focus (toast.js), and in a line that stays, with a
// link to "Decided recently". The words come from the server.
const root = document.querySelector('[data-decisions]');

if (root) {
    const EVERY = 8000;
    const SLOWEST = 60000;
    const line = document.querySelector('[data-decided-now]');
    let after = Number(root.dataset.decisionsAfter) || 0;
    let scope = root.dataset.decisionsScope;
    let delay = EVERY;
    let timer = null;
    let busy = false;
    let stopped = false;

    const schedule = () => {
        clearTimeout(timer);
        if (!stopped && !document.hidden) timer = setTimeout(check, delay);
    };

    async function check() {
        if (busy || stopped) return;
        busy = true;
        try {
            const query = new URLSearchParams({ after: String(after), scope });
            const response = await fetch(`${root.dataset.decisionsUrl}?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.status === 401) {
                stopped = true;
            } else if (!response.ok) {
                delay = Math.min(delay * 2, SLOWEST);
            } else {
                const answer = await response.json();
                delay = EVERY;
                after = answer.latest;
                scope = answer.scope;
                if (answer.count > 0) {
                    window.LocalGoods?.toast?.({ text: answer.text });
                    if (line) line.hidden = false;
                }
            }
        } catch {
            delay = Math.min(delay * 2, SLOWEST);
        } finally {
            busy = false;
            schedule();
        }
    }

    document.addEventListener('visibilitychange', () => {
        clearTimeout(timer);
        if (!document.hidden) check();
    });
    // The same page with a new #part only scrolls: load it, so the list is fresh.
    line?.querySelector('[data-decided-now-link]')?.addEventListener('click', (event) => {
        const to = new URL(event.currentTarget.href);
        if (to.pathname !== window.location.pathname || to.search !== window.location.search) return;
        event.preventDefault();
        window.history.replaceState(null, '', to);
        window.location.reload();
    });
    schedule();
}
