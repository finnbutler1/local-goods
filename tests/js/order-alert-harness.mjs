// Runs the real resources/js/order-alert.js against a tiny fake page, fetch and
// clock (no browser, no npm packages). Used by tests/Unit/OrderAlertScriptTest.php.
//
// node order-alert-harness.mjs <path to order-alert.js> '<scenario JSON>'
//
// Scenario: { dataset: {...data-order-alert-*}, own?: {...}, session?: {...},
//   steps: [ {respond: {status, body}} | {visible: bool} | {submit: true} | {pageshow: true} ] }
// Each `respond` step answers the next poll the script sends (after running
// its timer). Prints a JSON report: the URLs asked, what the banner and the
// polite line said after each step, and whether the script is still polling.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const [file, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);

const listeners = {};
const on = (target) => (type, fn) => { (listeners[`${target}:${type}`] ??= []).push(fn); };
const fire = (target, type, event = {}) => (listeners[`${target}:${type}`] ?? []).forEach((fn) => fn(event));

const element = (extra = {}) => ({ hidden: false, textContent: '', href: '', checked: false, dataset: {}, addEventListener: () => {}, ...extra });
const banner = element({ hidden: true });
const text = element();
const link = element();
const live = element();
const sound = element();
const dismiss = element({ addEventListener: on('dismiss') });
const parts = {
    '[data-order-alert-banner]': banner,
    '[data-order-alert-text]': text,
    '[data-order-alert-link]': link,
    '[data-order-alert-live]': live,
    '[data-order-alert-sound]': sound,
    '[data-order-alert-dismiss]': dismiss,
};
const root = element({ dataset: scenario.dataset, querySelector: (s) => parts[s] ?? null });

const document = {
    visibilityState: 'visible',
    querySelector: (s) => (s === '[data-order-alert]' ? root : null),
    addEventListener: on('document'),
};

// A clock we drive: timers run only when a step asks for the next poll.
let timers = [];
let nextId = 1;
const setTimeout = (fn, ms) => { const id = nextId++; timers.push({ id, fn, ms }); return id; };
const clearTimeout = (id) => { timers = timers.filter((t) => t.id !== id); };

const store = (initial = {}) => {
    const data = { ...initial };
    return { getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }, removeItem: (k) => { delete data[k]; }, data };
};
const sessionStorage = store(scenario.session ?? {});

const asked = [];
let pending = null;
const fetch = (url) => {
    asked.push(url);
    return new Promise((resolve) => { pending = resolve; });
};

const window = {
    setTimeout, clearTimeout, sessionStorage,
    addEventListener: on('window'),
    AudioContext: undefined,
};

const context = vm.createContext({
    document, window, fetch, setTimeout, clearTimeout,
    localStorage: store(), sessionStorage, URLSearchParams, Number, Math, JSON, String, Promise, console,
});

const flush = () => new Promise((resolve) => setImmediate(resolve));

// Runs every timer due now (the poll timer; the 50 ms live-region timer).
async function runTimers() {
    for (let round = 0; round < 5; round++) {
        const due = timers;
        timers = [];
        if (due.length === 0) return;
        for (const t of due) t.fn();
        await flush();
    }
}

vm.runInContext(readFileSync(file, 'utf8'), context, { filename: 'order-alert.js' });
await flush();

const report = [];
for (const step of scenario.steps) {
    if (step.visible !== undefined) {
        document.visibilityState = step.visible ? 'visible' : 'hidden';
        fire('document', 'visibilitychange');
        await flush();
    } else if (step.submit) {
        fire('document', 'submit', { target: {}, defaultPrevented: Boolean(step.prevented) });
        await runTimers();
    } else if (step.pageshow) {
        fire('window', 'pageshow', { persisted: true });
        await flush();
    } else if (step.respond) {
        if (pending === null) await runTimers();
        if (pending === null) {
            report.push({ step: 'respond', polled: false });
            continue;
        }
        const resolve = pending;
        pending = null;
        const { status, body } = step.respond;
        resolve({ status, ok: status >= 200 && status < 300, json: async () => body });
        await flush();
        await flush();
        await runTimers();
        report.push({ step: 'respond', polled: true, url: asked[asked.length - 1] });
    }
    report.push({ banner: banner.hidden ? null : text.textContent, live: live.textContent, link: link.href });
}

// Is anything still scheduled (a poll waiting on its timer)?
const stillPolling = timers.length > 0 || pending !== null;
process.stdout.write(JSON.stringify({ asked, report, stillPolling, session: sessionStorage.data }));
