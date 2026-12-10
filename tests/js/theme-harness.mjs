// Runs the real resources/js/theme-core.js against a fake page, storage and
// prefers-color-scheme query (no browser, no npm packages). Used by
// tests/Unit/ThemeScriptTest.php.
//
// node theme-harness.mjs <path to theme-core.js> '<scenario JSON>'
//
// Scenario: { saved?: string|null, storage?: "ok"|"throws", systemDark?: bool,
//   steps: [ {set: "light"|"dark"|"system"} | {device: "dark"|"light"} | {sync: true} | {saved: string} ] }
// Prints a JSON report: after creating the theme and after each step, the
// choice, the resolved look, <html data-theme>, <html data-theme-choice>, the
// browser-bar colours and what is in storage; plus how many times it notified.
import { pathToFileURL } from 'node:url';

const [file, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);
const { createTheme } = await import(pathToFileURL(file).href);

const data = {};
if (scenario.saved !== undefined && scenario.saved !== null) data['lg-theme'] = scenario.saved;
const throws = scenario.storage === 'throws';
const storage = {
    getItem: (key) => { if (throws) throw new Error('blocked'); return key in data ? data[key] : null; },
    setItem: (key, value) => { if (throws) throw new Error('blocked'); data[key] = String(value); },
};

const handlers = [];
const media = { matches: !!scenario.systemDark, addEventListener: (type, fn) => type === 'change' && handlers.push(fn) };
const root = { dataset: {} };
const metas = [
    { content: '#ede8da', dataset: {} },
    { content: '#0e1621', dataset: {} },
];

let notified = 0;
const theme = createTheme({ root, storage, media, metas });
theme.onChange(() => notified++);
theme.sync();

const snap = (step) => ({
    step,
    choice: theme.choice(),
    resolved: theme.resolved(),
    dataTheme: root.dataset.theme ?? null,
    themeChoice: root.dataset.themeChoice ?? null,
    bar: metas.map((m) => m.content),
    stored: data['lg-theme'] ?? null,
    notified,
});

const report = [snap('start')];
for (const step of scenario.steps ?? []) {
    if ('set' in step) theme.set(step.set);
    else if ('device' in step) { media.matches = step.device === 'dark'; handlers.forEach((fn) => fn({ matches: media.matches })); }
    else if ('sync' in step) theme.sync();
    else if ('saved' in step) data['lg-theme'] = step.saved;
    report.push(snap(JSON.stringify(step)));
}
console.log(JSON.stringify(report));
