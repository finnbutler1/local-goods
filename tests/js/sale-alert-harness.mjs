// Runs the real resources/js/sale-alert.js against a tiny fake page, fetch and
// clock (no browser, no npm packages). Used by tests/Unit/SaleAlertScriptTest.php.
//
// node sale-alert-harness.mjs <path to sale-alert.js> '<scenario JSON>'
//
// Scenario: { dataset: {...data-sale-alert-*}, session?: {...},
//   steps: [ {respond: {status, body}} | {visible: bool} | {submit: true} | {pageshow: true} ] }
// Each `respond` step answers the next poll the script sends (after running
// its timer). The page's toast area is window.LocalGoods.toast (resources/js/toast.js),
// recorded here. Prints a JSON report: the URLs asked, the toast shown in each
// step (null for none), whether the script is still polling, and sessionStorage.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const [file, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);

const listeners = {};
const on = (target) => (type, fn) => { (listeners[`${target}:${type}`] ??= []).push(fn); };
const fire = (target, type, event = {}) => (listeners[`${target}:${type}`] ?? []).forEach((fn) => fn(event));

const element = (extra = {}) => ({ hidden: false, textContent: '', href: '', checked: false, dataset: {}, addEventListener: () => {}, ...extra });
const sound = element();
const root = element({ dataset: scenario.dataset });
const toasts = [];

const document = {
    visibilityState: 'visible',
    querySelector: (s) => ({ '[data-sale-alert]': root, '[data-sale-alert-sound]': sound })[s] ?? null,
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
    LocalGoods: { toast: ({ text }) => { toasts.push(text); return {}; } },
};

const context = vm.createContext({
    document, window, fetch, setTimeout, clearTimeout,
    localStorage: store(), sessionStorage, URLSearchParams, Number, Math, JSON, String, Promise, Array, Date, console,
});

const flush = () => new Promise((resolve) => setImmediate(resolve));

// Runs every timer due now (the poll timer).
async function runTimers() {
    for (let round = 0; round < 5; round++) {
        const due = timers;
        timers = [];
        if (due.length === 0) return;
        for (const t of due) t.fn();
        await flush();
    }
}

vm.runInContext(readFileSync(file, 'utf8'), context, { filename: 'sale-alert.js' });
await flush();

const report = [];
for (const step of scenario.steps) {
    const shownBefore = toasts.length;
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
    report.push({ toast: toasts.length > shownBefore ? toasts[toasts.length - 1] : null, shown: toasts.length - shownBefore });
}

// Is anything still scheduled (a poll waiting on its timer)?
const stillPolling = timers.length > 0 || pending !== null;
process.stdout.write(JSON.stringify({ asked, report, stillPolling, session: sessionStorage.data }));
