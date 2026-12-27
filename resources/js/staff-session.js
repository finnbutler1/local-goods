// The staff timeout on the page (ADR 0056, components/staff-session.blade.php). The server signs
// staff out by itself; this only counts activity, warns two minutes before, and covers the page so
// that a half-filled form survives. Nothing typed is ever sent or stored: the page stays open under
// the cover, and opens again once the same person, for the same organization, has logged in again.
const root = document.querySelector('[data-staff-session]');
if (root) start(root);

function start({ dataset }) {
    const PING_EVERY = 60_000;
    const warning = document.querySelector('[data-staff-warning]');
    const cover = document.querySelector('[data-staff-cover]');
    const coverStatus = document.querySelector('[data-staff-cover-status]');
    const quiet = 'quiet' in dataset;
    const warnMs = Number(dataset.warn) * 1000;

    let idleEnds, maxEnds, timer, waitingPing;
    let lastPing = Date.now();
    let covered = false;
    let maxWarned = false;

    const learn = ({ idle, max }) => { idleEnds = Date.now() + idle * 1000; maxEnds = Date.now() + max * 1000; };
    const ends = () => Math.min(idleEnds, maxEnds);
    const later = (ms) => { clearTimeout(timer); timer = setTimeout(tick, Math.max(1000, ms)); };

    // What the server says; null when it can't be reached or can't answer.
    async function ask(url, method) {
        try {
            const response = await fetch(url, { method, cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': dataset.token } });
            if ([401, 403, 419].includes(response.status)) return { signed_in: false };
            return response.ok ? await response.json() : null;
        } catch {
            return null;
        }
    }
    const isUs = (answer) => answer.signed_in && answer.who === dataset.who;

    async function tick() {
        clearTimeout(timer);
        if (covered || quiet) return;
        if (Date.now() < ends() - warnMs) return later(ends() - warnMs - Date.now());

        const answer = await ask(dataset.statusUrl, 'GET');   // another tab may have been used meanwhile
        if (covered) return;
        if (answer === null) return Date.now() >= ends() ? coverPage() : later(10_000);
        if (!isUs(answer)) return coverPage();
        learn(answer);
        const left = ends() - Date.now();
        if (left > warnMs) {
            warning.close();
            return later(left - warnMs);
        }
        warn(left);
        later(Math.min(left, 15_000));
    }

    function warn(left) {
        const kind = maxEnds <= idleEnds ? 'max' : 'idle';
        const minutes = Math.ceil(left / 60_000);
        warning.querySelector('[data-staff-minutes]').textContent = left < 60_000 ? 'less than a minute' : `${minutes} minute${minutes === 1 ? '' : 's'}`;
        if (warning.open || (kind === 'max' && maxWarned)) return;
        maxWarned ||= kind === 'max';
        warning.querySelectorAll('[data-when]').forEach((el) => { el.hidden = el.dataset.when !== kind; });
        warning.showModal();
    }

    async function ping() {
        clearTimeout(waitingPing);
        waitingPing = undefined;
        lastPing = Date.now();
        const answer = await ask(dataset.stayUrl, 'POST');
        if (answer === null || covered) return;
        if (!isUs(answer)) return coverPage();
        learn(answer);
        later(ends() - warnMs - Date.now());
    }

    // Typing, clicking, scrolling: told to the server at most once a minute.
    function active() {
        if (covered || warning?.open || waitingPing !== undefined) return;
        const since = Date.now() - lastPing;
        if (since >= PING_EVERY) ping();
        else waitingPing = setTimeout(ping, PING_EVERY - since);
    }
    ['keydown', 'input', 'pointerdown', 'scroll', 'wheel', 'touchmove'].forEach((type) => document.addEventListener(type, active, { passive: true, capture: true }));

    function coverPage() {
        if (covered || quiet) return;
        covered = true;
        clearTimeout(timer);
        clearTimeout(waitingPing);
        waitingPing = undefined;
        warning.close();
        coverStatus.textContent = '';
        document.documentElement.classList.add('staff-covered');
        cover.showModal();
    }

    async function uncover(asked) {
        const answer = await ask(dataset.statusUrl, 'GET');
        if (!covered) return;
        if (answer === null || !isUs(answer)) {
            if (answer?.signed_in) coverStatus.textContent = 'Someone else is logged in, or it is another organization. Log in as before to open this page.';
            else if (asked) coverStatus.textContent = answer === null ? 'No connection right now. Try again in a moment.' : 'You are not logged in yet.';
            return;
        }
        // The new session has a new form token; what was typed is as it was.
        dataset.token = answer.token;
        document.querySelectorAll('input[name="_token"]').forEach((input) => { input.value = answer.token; });
        covered = false;
        maxWarned = false;
        lastPing = Date.now();
        document.documentElement.classList.remove('staff-covered');
        cover.close();
        learn(answer);
        tick();
    }

    // Coming back to the tab, or a computer waking up: its timers slept.
    const back = () => {
        if (document.visibilityState !== 'visible') return;
        if (covered) uncover(false);
        else tick();
    };
    document.addEventListener('visibilitychange', back);
    window.addEventListener('focus', back);
    window.addEventListener('pageshow', (event) => { if (event.persisted && !quiet) checkNow(); });
    async function checkNow() {
        const answer = await ask(dataset.statusUrl, 'GET');
        if (answer === null || covered) return;
        if (!isUs(answer)) return coverPage();
        learn(answer);
        tick();
    }

    if (!quiet) {
        // A form sent after the time is up would only be lost: cover the page instead.
        window.addEventListener('submit', (event) => {
            if (!covered && Date.now() < ends()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            tick();
        }, true);
        warning.querySelector('[data-staff-stay]').addEventListener('click', () => { warning.close(); ping(); });
        warning.querySelector('[data-staff-dismiss]').addEventListener('click', () => warning.close());
        // Escape on the warning means "I'm here".
        warning.addEventListener('cancel', () => { if (idleEnds < maxEnds) ping(); });
        cover.querySelector('[data-staff-resume]').addEventListener('click', () => uncover(true));
        cover.addEventListener('cancel', (event) => event.preventDefault());
        cover.addEventListener('close', () => { if (covered) cover.showModal(); });   // some browsers let a second Escape through
    }

    learn({ idle: Number(dataset.idle), max: Number(dataset.max) });
    tick();
}
