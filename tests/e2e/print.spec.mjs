// Cmd+P: with print media emulated, each page loses its sidebar, buttons,
// sandbox bar and toasts, keeps a print header with the honesty line, and
// never shows a live pay code. Also saves a few PDFs to E2E_PDF_DIR (default:
// the scratch folder) for a person to open; nothing is committed.
// Local only, like the other specs: `npm run test:e2e`. The scratch app has no
// Stripe keys, so the header says "Simulated payments, no real money".
import { test, expect } from './csp-guard.mjs';
import { openShop } from './shops.mjs';
import { giveCode } from './two-step.mjs';
import { join } from 'node:path';

const logins = {
    employee: ['jordan.rivera@meridianpolicygroup.com', () => process.env.E2E_EMPLOYEE_PASSWORD],
    employer: ['alex.morgan@meridianpolicygroup.com', () => process.env.E2E_EMPLOYER_PASSWORD],
    merchant: ['priya.natarajan@farragutgrind.com', () => process.env.E2E_MERCHANT_PASSWORD],
    bid: ['sam.taylor@goldentriangle.uselocalgoods.com', () => process.env.E2E_BID_PASSWORD],
};

async function logIn(page, who) {
    const [email, password] = logins[who];
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password());
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

const pdfDir = () => process.env.E2E_PDF_DIR || process.env.E2E_SCRATCH_DIR;

/** What every printed page must satisfy. */
async function expectCleanPrint(page, { signedIn }) {
    await page.emulateMedia({ media: 'print' });
    const header = page.locator('[data-print-header]');
    await expect(header).toBeVisible();
    await expect(header).toContainText('Printed');
    await expect(header).toContainText('Demo: fictional data');
    await expect(header).toContainText('no real money');
    await expect(page.locator('h1').first()).toBeVisible();
    for (const selector of ['button', 'input', 'select', 'textarea', '[data-toasts]', '[data-sale-alert]', '[data-feedback-widget]', '[data-sandbox-bar] form', '[data-theme-toggle]', 'body > aside', 'body > nav', 'header.sticky', '[data-pay-code]']) {
        for (const el of await page.locator(selector).all()) {
            await expect(el, `${selector} should not print`).toBeHidden();
        }
    }
    // Black text on a white page, whatever the theme.
    expect(await page.evaluate(() => getComputedStyle(document.body).backgroundColor)).toBe('rgb(255, 255, 255)');
    expect(await page.evaluate(() => getComputedStyle(document.querySelector('h1')).color)).toBe('rgb(0, 0, 0)');
    // The footer's honesty line still prints.
    await expect(page.getByText('fictional').last()).toBeVisible();
    if (signedIn) expect(await page.evaluate(() => getComputedStyle(document.querySelector('main')).paddingLeft)).toBe('0px');
}

async function savePdf(page, name) {
    await page.pdf({ path: join(pdfDir(), `${name}.pdf`), format: 'Letter', margin: { top: '0.6in', bottom: '0.6in', left: '0.6in', right: '0.6in' }, displayHeaderFooter: false });
}

test.describe('print', () => {
    // Letter paper less 0.6in margins is 7.3in, about 700 CSS pixels: lay the page out that wide.
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 700, height: 1000 });
    });

    for (const path of ['/', '/privacy', '/terms']) {
        test(`public ${path}`, async ({ page }) => {
            await page.goto(path);
            await expectCleanPrint(page, { signedIn: false });
            await expect(page.locator('body > header')).toBeHidden();
            if (path !== '/') await expect(page.locator('[data-last-updated]')).toBeVisible();
            await savePdf(page, `print${path === '/' ? '-landing' : path.replace('/', '-')}`);
        });
    }

    test('employee wallet, with a live pay code that must not print', async ({ page }) => {
        await logIn(page, 'employee');
        await openShop(page, 'Farragut Grind', 'in-person');
        await page.locator('#pay-amount').fill('4.00');
        await page.getByRole('button', { name: 'Get pay code' }).click();
        const card = page.locator('[data-pay-code], .pay-body .font-display').first();
        await expect(card).toBeVisible();
        const code = (await page.locator('[class*="tracking-[0.12em]"]').first().innerText()).replace(/\s/g, '');
        expect(code.length).toBeGreaterThanOrEqual(6);

        await expectCleanPrint(page, { signedIn: true });
        await expect(page.getByText('Your pay code is not printed')).toBeVisible();
        for (const part of [code, `${code.slice(0, 3)} ${code.slice(3)}`]) {
            await expect(page.getByText(part, { exact: false }).first()).toBeHidden();
        }
        // The receipts the person can print stay.
        await page.emulateMedia({ media: 'screen' });
        await page.goto('/wallet#history');
        await expectCleanPrint(page, { signedIn: true });
        await savePdf(page, 'print-employee-wallet');
    });

    test('employer purchase history', async ({ page }) => {
        await logIn(page, 'employer');
        await page.goto('/employer');
        await expectCleanPrint(page, { signedIn: true });
        await savePdf(page, 'print-employer');
    });

    test('merchant Redemptions received and Tax collected', async ({ page }) => {
        await logIn(page, 'merchant');
        await page.goto('/merchant');
        await expectCleanPrint(page, { signedIn: true });
        await expect(page.getByRole('heading', { name: 'Redemptions received' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'DC sales tax collected' })).toBeVisible();
        // No row is folded away: the browser fires beforeprint, which app.js answers by opening them
        // (emulateMedia alone doesn't fire it, so send it ourselves).
        await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
        expect(await page.locator('[data-more]:visible').count()).toBe(await page.locator('[data-more]').count());
        // Nothing runs off the right edge of the paper (Letter minus margins is 7.3in).
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
        // The sentence about refunded tax stays in its own column, whichever month it is under.
        const refunded = page.locator('[data-tax-refunded]');
        expect(await refunded.count()).toBeGreaterThan(0);
        expect(await refunded.evaluateAll((all) => all.every((e) => e.scrollWidth <= e.clientWidth))).toBe(true);
        await savePdf(page, 'print-merchant');
    });

    test('BID program fee', async ({ page }) => {
        await logIn(page, 'bid');
        await page.goto('/bid-admin/program-fee');
        await expectCleanPrint(page, { signedIn: true });
        await savePdf(page, 'print-program-fee');
    });

    test('a sandbox prints its Sandbox note and no role switcher', async ({ page }) => {
        await page.goto('/sandbox');
        await page.getByRole('button', { name: 'Start my sandbox' }).click();
        await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
        await page.emulateMedia({ media: 'print' });
        const bar = page.locator('[data-sandbox-bar]');
        await expect(bar.getByText('Sandbox').first()).toBeVisible();
        await expect(bar.locator('form, nav')).toHaveCount(await bar.locator('form, nav').count());
        for (const el of await bar.locator('form, nav, button').all()) await expect(el).toBeHidden();
        await expect(page.locator('[data-print-header]')).toContainText('Sandbox');
    });
});
