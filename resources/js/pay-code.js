// The employee's pay code screen: [data-pay-code] (ADR 0026, ADR 0059).
// Counts down to data-expires-at (hidden from screen readers; the live region
// speaks only at one minute left and at the end) and asks the server what
// happened until it has a final answer. Only the server says a code expired:
// a shop can confirm in the last second, and the payment is then still being
// checked. Without JavaScript the person refreshes the page.
const card = document.querySelector('[data-pay-code]');

if (card) {
    const expires = card.dataset.expiresAt ? Date.parse(card.dataset.expiresAt) : null;
    const countdown = card.querySelector('[data-countdown]');
    const announce = card.querySelector('[data-countdown-announce]');
    const waiting = card.querySelector('[data-pay-code-waiting]');
    const idle = waiting?.textContent.trim() ?? '';
    const CHECKING = 'Checking your payment. This can take a few seconds.';
    const LOST = "No connection. We don't know the result yet. Still checking…";
    // 2 seconds while the code waits, 1 second once the shop pressed Confirm (the route allows 90 a minute).
    const WAIT = 2000;
    const WAIT_CHECKING = 1000;
    const WAIT_LOST = 3000;
    let failures = 0;
    let checking = card.hasAttribute('data-pay-code-checking');

    const say = (text) => {
        if (waiting && waiting.textContent !== text) waiting.textContent = text;
    };
    const showResult = () => window.location.assign(card.dataset.payCodeResultUrl);

    if (expires !== null && countdown) {
        let warned = false;
        const tick = () => {
            const left = Math.max(0, Math.round((expires - Date.now()) / 1000));
            countdown.textContent = `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
            if (left > 0 && left <= 60 && !warned) {
                warned = true;
                announce.textContent = 'One minute left on your pay code.';
            }
            if (left === 0) clearInterval(timer);
        };
        const timer = setInterval(tick, 1000);
        tick();
    }

    const check = async () => {
        let next = checking ? WAIT_CHECKING : WAIT;
        const stop = new AbortController();
        const slow = setTimeout(() => stop.abort(), 8000);
        try {
            const response = await fetch(card.dataset.payCodeStatusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop.signal });
            if (response.status === 401 || response.status === 419) {
                window.location.reload();   // signed out: the sign-in page comes next
                return;
            }
            if (!response.ok) throw new Error('no answer');
            const { status } = await response.json();
            failures = 0;
            if (status === 'confirming') {
                checking = true;
                next = WAIT_CHECKING;
                say(CHECKING);
            } else if (status === 'active') {
                say(idle);
            } else if (status) {
                if (status === 'expired') announce.textContent = 'Your pay code expired. Nothing was charged.';
                setTimeout(showResult, status === 'expired' ? 1500 : 0);
                return;
            }
        } catch {
            failures += 1;
            next = WAIT_LOST;
            if (failures > 1) say(LOST);
        } finally {
            clearTimeout(slow);
        }
        setTimeout(check, next);
    };
    setTimeout(check, checking ? WAIT_CHECKING : WAIT);
}
