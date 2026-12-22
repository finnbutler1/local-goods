// Every browser test imports `test` and `expect` from here instead of
// @playwright/test. Each browser context the test uses (the default one and any
// it opens with browser.newContext) records Content-Security-Policy
// violations: the browser's securitypolicyviolation event in every page, plus
// "Refused to …" console lines. The test fails at the end if the ENFORCED
// policy blocked anything. The report-only copy (no inline styles, ADR 0050
// addendum) is expected to report and never fails a test.
import { test as base, expect } from '@playwright/test';

async function guard(context, blocked) {
    await context.exposeBinding('__lgCspViolation', (_source, v) => {
        if (v.disposition === 'enforce') blocked.push(`${v.directive} blocked ${v.blocked || '(inline)'} on ${v.url}${v.sample ? ` — ${v.sample}` : ''}`);
    });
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
        expect([...new Set(blocked)], 'The enforced Content-Security-Policy blocked something').toEqual([]);
    }, { auto: true }],
});

export { expect };
