// Every browser test imports `test` and `expect` from here instead of
// @playwright/test. Each browser context the test uses (the default one and any
// it opens with browser.newContext) records Content-Security-Policy
// violations: the browser's securitypolicyviolation event in every page, plus
// "Refused to …" console lines. The test fails at the end if the ENFORCED
// policy blocked anything, inline styles included (ADR 0057). It also fails
// if a page asked anything outside this computer (Stripe in the opt-in run).
import { test as base, expect } from '@playwright/test';
import { spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { join } from 'node:path';

/**
 * The app allows ten sign-in posts a minute, and a staff sign-in is two (password, then code), so
 * specs run back to back would be refused. Each test starts with empty counters: the scratch
 * SQLite file's cache table only, never another database. The limits themselves: LoginThrottleTest.
 */
function forgetTries() {
    const database = join(process.env.E2E_SCRATCH_DIR || '', 'db.sqlite');
    if (process.env.E2E_MYSQL_DATABASE || !process.env.E2E_SCRATCH_DIR || !existsSync(database)) return;
    const run = spawnSync('php', ['-r', `$db = new PDO('sqlite:'.$argv[1]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('pragma busy_timeout = 5000'); $db->exec('delete from cache');`, database], { encoding: 'utf8' });
    if (run.status !== 0) throw new Error(`Clearing the scratch cache failed:\n${run.stderr}${run.stdout}`);
}

async function guard(context, blocked) {
    await context.exposeBinding('__lgCspViolation', (_source, v) => {
        if (v.disposition === 'enforce') blocked.push(`${v.directive} blocked ${v.blocked || '(inline)'} on ${v.url}${v.sample ? ` — ${v.sample}` : ''}`);
    });
    // Reached only when the test itself doesn't answer the request (its own page.route comes first).
    if (!process.env.E2E_SANDBOX_STRIPE) {
        await context.route((url) => /^https?:$/.test(url.protocol) && !['127.0.0.1', 'localhost'].includes(url.hostname), (route) => {
            blocked.push(`a request to ${new URL(route.request().url()).hostname}`);
            return route.abort();
        });
    }
    await context.addInitScript(() => {
        document.addEventListener('securitypolicyviolation', (e) => {
            window.__lgCspViolation?.({ disposition: e.disposition, directive: e.effectiveDirective, blocked: e.blockedURI, url: e.documentURI, sample: e.sample });
        });
    });
    const watchConsole = (page) => page.on('console', (message) => {
        const text = message.text();
        if (/Content Security Policy/i.test(text) && /Refused to/i.test(text) && !/\[Report Only\]/i.test(text)) blocked.push(`console: ${text}`);
    });
    context.pages().forEach(watchConsole);
    context.on('page', watchConsole);
}

export const test = base.extend({
    cspGuard: [async ({ browser, context }, use, testInfo) => {
        forgetTries();
        const blocked = [];
        await guard(context, blocked);

        const newContext = browser.newContext.bind(browser);
        browser.newContext = async (...args) => {
            const created = await newContext(...args);
            await guard(created, blocked);
            return created;
        };

        try {
            await use(blocked);
        } finally {
            browser.newContext = newContext;
        }

        if (blocked.length) testInfo.annotations.push({ type: 'csp', description: blocked.join('\n') });
        expect([...new Set(blocked)], 'The enforced Content-Security-Policy blocked something, or a page asked an outside service').toEqual([]);
    }, { auto: true }],
});

export { expect };
