// When an employee buys from a merchant (to go, or with a pay code), every
// open page of that merchant shows a toast within 15 seconds: initials, what
// they bought, the amount. A held sale says "Waiting for a person", never
// "paid". Another merchant's sale never shows. Run with `npm run test:e2e`.
//
// The scratch app has no AI key, so Redemption Fraud Detection fails closed
// and every sale here is held for review.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const GRIND = 'Farragut Grind';
const NOODLE = 'Connecticut Noodle Bar';
const EMPLOYEE_EMAIL = 'jordan.rivera@meridianpolicygroup.com';
const MERCHANT_EMAIL = 'priya.natarajan@farragutgrind.com';
const INITIALS = 'J.R.';
const TOAST_WAIT = 15_000;

/** A toast in the page's toast area whose text contains every part. */
const toastWith = (page, ...parts) => {
    let toasts = page.locator('[data-toasts] [data-toast]');
    for (const part of parts) toasts = toasts.filter({ hasText: part });
    return toasts;
};

/**
 * Records, for the failure report, what the old alert did on this page: the
 * polls it sent and their answers, and whether its banner showed.
 */
function watch(page, label) {
    const polls = [];
    page.on('response', async (response) => {
        if (!response.url().includes('/merchant/orders/new')) return;
        let body = '';
        try { body = (await response.text()).slice(0, 300); } catch { /* navigated away */ }
        polls.push(`${response.status()} ${body}`);
    });
    return {
        async report() {
            const banner = page.locator('[data-order-alert-banner]');
            const bannerText = (await banner.count()) && (await banner.isVisible()) ? await banner.innerText() : '(banner not shown)';
            const mounted = await page.locator('[data-order-alert], [data-sale-alert]').count();
            return `[${label}] url=${page.url()} alert mounted=${mounted > 0} polls=${polls.length}\n  ` + (polls.slice(-4).join('\n  ') || '(no polls)') + `\n  old banner: ${bannerText}`;
        },
    };
}

async function expectToast(page, watcher, parts, absent = ['paid']) {
    const toast = toastWith(page, ...parts);
    try {
        await expect(toast.first()).toBeVisible({ timeout: TOAST_WAIT });
    } catch (error) {
        throw new Error(`No toast with ${JSON.stringify(parts)} within ${TOAST_WAIT / 1000}s.\n${await watcher.report()}`, { cause: error });
    }
    const text = await toast.first().innerText();
    for (const word of absent) expect(text.toLowerCase()).not.toContain(word);
    return text;
}

async function expectNoToast(page, watcher, parts) {
    await page.waitForTimeout(TOAST_WAIT);
    const count = await toastWith(page, ...parts).count();
    if (count > 0) throw new Error(`Unexpected toast with ${JSON.stringify(parts)}.\n${await watcher.report()}`);
}

async function logIn(page, email, password) {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

/** The first menu item, one of it. Returns its name. */
async function pickFirstItem(form) {
    const qty = form.locator('input[name^="items["]').first();
    const id = await qty.getAttribute('id');
    const name = (await form.locator(`label[for="${id}"]`).innerText()).trim();
    await qty.fill('1');
    return name;
}

/** The amount in the employee's answer toast ("$4.40 (Cold brew) at …"). */
async function amountFromAnswer(page) {
    const answer = page.locator('[data-toasts] [data-toast]').first();
    await expect(answer).toBeVisible();
    const match = (await answer.innerText()).match(/\$\d[\d,]*\.\d\d/);
    expect(match, 'the employee answer names the amount').not.toBeNull();
    return match[0];
}

/** Options read "Name (category)": pick the one for this merchant. */
async function selectMerchant(select, name) {
    const value = await select.locator('option').filter({ hasText: new RegExp(`^\\s*${name} \\(`) }).first().getAttribute('value');
    await select.selectOption(value);
}

/** Employee: order to go at `merchant` with one menu item. */
async function orderToGo(page, merchant) {
    await page.goto('/employee');
    await selectMerchant(page.locator('#merchant_id'), merchant);
    await page.getByRole('button', { name: 'Show menu' }).click();
    const form = page.locator('form[data-basket]').filter({ has: page.locator('input[name="merchant_id"]') });
    const item = await pickFirstItem(form);
    await form.getByRole('button', { name: 'Confirm redemption' }).click();
    await page.waitForURL(/\/employee/);
    return { item, amount: await amountFromAnswer(page) };
}

/** Employee: a pay code for one menu item at `merchant`. Returns the code. */
async function getPayCode(page, merchant) {
    await page.goto('/employee?tab=in-person');
    await selectMerchant(page.locator('#pay-merchant'), merchant);
    await page.getByRole('button', { name: 'Next' }).click();
    const form = page.locator('form[data-basket]').filter({ has: page.locator('input[name="pay_merchant_id"]') });
    const item = await pickFirstItem(form);
    await form.getByRole('button', { name: 'Get pay code' }).click();
    const code = (await page.locator('[data-expires-at] p[aria-hidden="true"]').first().innerText()).replace(/\s/g, '');
    return { item, code };
}

/** Merchant: type the code in on the dashboard and confirm it. Returns the confirm answer. */
async function takePayCode(page, code) {
    await page.goto('/merchant');
    await page.locator('#pay_code').fill(code);
    await page.getByRole('button', { name: 'Check code' }).click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await page.waitForURL(/\/merchant/);
    const answer = page.locator('[data-toasts] [data-toast]').first();
    await expect(answer).toBeVisible();
    return answer.innerText();
}

/** Sandbox: start one in this page's browser. */
async function startSandbox(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
}

/** Sandbox: switch the shared session's role with the role bar. */
async function switchRole(page, label) {
    await page.locator('[data-sandbox-bar] nav').getByRole('button', { name: new RegExp(`${label}`) }).click();
    await page.waitForLoadState('load');
}

/** Sandbox: Change merchant to `name` on the merchant dashboard. */
async function changeMerchant(page, name) {
    await page.locator('[data-sandbox-merchant-picker] summary').click();
    await page.locator('[data-sandbox-merchant-picker]').getByLabel(name).check();
    await page.getByRole('button', { name: 'Switch merchant' }).click();
    await expect(page.getByText(`Viewing as ${name}`)).toBeVisible();
}

test.describe('Live demo logins, separate browsers', () => {
    test('to-go order and pay code both pop up on every open merchant page', async ({ browser }) => {
        const merchantContext = await browser.newContext();
        const employeeContext = await browser.newContext();
        const dashboard = await merchantContext.newPage();
        const employee = await employeeContext.newPage();
        const dashboardWatch = watch(dashboard, 'merchant dashboard');

        await logIn(dashboard, MERCHANT_EMAIL, process.env.E2E_MERCHANT_PASSWORD);
        await dashboard.goto('/merchant');
        await logIn(employee, EMPLOYEE_EMAIL, process.env.E2E_EMPLOYEE_PASSWORD);

        // 1. To go, merchant on the dashboard.
        const order = await orderToGo(employee, GRIND);
        await expectToast(dashboard, dashboardWatch, [INITIALS, order.item, order.amount, 'Waiting for a person']);

        // 2. Pay code: the merchant has the menu page open in one tab and confirms in another.
        const menu = await merchantContext.newPage();
        const menuWatch = watch(menu, 'merchant menu');
        await menu.goto('/merchant/menu');
        const { item, code } = await getPayCode(employee, GRIND);
        const confirmed = await takePayCode(dashboard, code);
        expect(confirmed).toContain(INITIALS);
        expect(confirmed).toContain('Waiting for a person');
        const amount = confirmed.match(/\$\d[\d,]*\.\d\d/)[0];
        await expectToast(menu, menuWatch, [INITIALS, item, amount, 'Waiting for a person']);

        // 3. Own sales only: a sale at another merchant never shows here.
        const other = await orderToGo(employee, NOODLE);
        await expectNoToast(menu, menuWatch, [INITIALS, other.amount, NOODLE]);
        await expectNoToast(dashboard, dashboardWatch, [other.item, other.amount]);

        await merchantContext.close();
        await employeeContext.close();
    });
});

test.describe('Try it yourself', () => {
    test('one browser, two tabs: the merchant tab pops up while the session is the employee', async ({ browser }) => {
        const context = await browser.newContext();
        const merchantTab = await context.newPage();
        const employeeTab = await context.newPage();
        const watcher = watch(merchantTab, 'sandbox merchant tab');

        await startSandbox(merchantTab);
        await switchRole(merchantTab, 'Merchant');
        await merchantTab.goto('/merchant');
        await expect(merchantTab.getByText(`Viewing as ${GRIND}`)).toBeVisible();

        await employeeTab.goto('/sandbox/home');
        await switchRole(employeeTab, 'Employee');
        const order = await orderToGo(employeeTab, GRIND);
        await expectToast(merchantTab, watcher, [INITIALS, order.item, order.amount, 'Waiting for a person']);

        const { item, code } = await getPayCode(employeeTab, GRIND);
        await switchRole(employeeTab, 'Merchant');
        const confirmed = await takePayCode(employeeTab, code);
        const amount = confirmed.match(/\$\d[\d,]*\.\d\d/)[0];
        await expectToast(merchantTab, watcher, [INITIALS, item, amount, 'Waiting for a person']);

        await context.close();
    });

    test('separate browsers in one sandbox: to go and pay code', async ({ browser }) => {
        const merchantContext = await browser.newContext();
        const merchant = await merchantContext.newPage();
        const watcher = watch(merchant, 'sandbox merchant browser');
        await startSandbox(merchant);

        // The second browser joins the same sandbox file with its own session.
        const sandboxCookie = (await merchantContext.cookies()).find((c) => c.name === 'lg_sandbox');
        expect(sandboxCookie).toBeTruthy();
        const employeeContext = await browser.newContext();
        await employeeContext.addCookies([sandboxCookie]);
        const employee = await employeeContext.newPage();

        await switchRole(merchant, 'Merchant');
        await merchant.goto('/merchant');
        await employee.goto('/sandbox/home');
        await switchRole(employee, 'Employee');

        const order = await orderToGo(employee, GRIND);
        await expectToast(merchant, watcher, [INITIALS, order.item, order.amount, 'Waiting for a person']);

        // The merchant browser takes the pay code on its dashboard; its menu tab pops up.
        const menu = await merchantContext.newPage();
        const menuWatch = watch(menu, 'sandbox merchant menu');
        await menu.goto('/merchant/menu');
        const { item, code } = await getPayCode(employee, GRIND);
        const confirmed = await takePayCode(merchant, code);
        const amount = confirmed.match(/\$\d[\d,]*\.\d\d/)[0];
        await expectToast(menu, menuWatch, [INITIALS, item, amount, 'Waiting for a person']);

        await merchantContext.close();
        await employeeContext.close();
    });

    test('Change merchant: alerts follow the merchant being viewed', async ({ browser }) => {
        const context = await browser.newContext();
        const merchantTab = await context.newPage();
        const employeeTab = await context.newPage();
        const watcher = watch(merchantTab, 'sandbox merchant tab (changed)');

        await startSandbox(merchantTab);
        await switchRole(merchantTab, 'Merchant');
        await merchantTab.goto('/merchant');
        await changeMerchant(merchantTab, NOODLE);

        await employeeTab.goto('/sandbox/home');
        await switchRole(employeeTab, 'Employee');
        const atNoodle = await orderToGo(employeeTab, NOODLE);
        await expectToast(merchantTab, watcher, [INITIALS, atNoodle.item, atNoodle.amount, 'Waiting for a person']);

        const atGrind = await orderToGo(employeeTab, GRIND);
        await expectNoToast(merchantTab, watcher, [atGrind.item, atGrind.amount]);

        await context.close();
    });
});
