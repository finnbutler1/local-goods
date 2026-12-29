// Try it yourself with the second demo district (ADR 0047 step 4): choose
// Larkspur Row, pay as its employee, see the sale as its merchant (the
// sale pop-up too), and check that the Golden Triangle's BID admin never
// sees it while Larkspur Row's does. Run with `npm run test:e2e`.
//
// The scratch app has no AI key, so Redemption Fraud Detection fails closed
// and the sale is held for review.
import { test, expect } from './csp-guard.mjs';

const CAFE = 'Kettlewhistle Café';
const INITIALS = 'A.L.';
const TOAST_WAIT = 15_000;

async function startSandbox(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
}

const districtNav = (page) => page.getByRole('navigation', { name: 'Sandbox districts' });
const rolesNav = (page) => page.getByRole('navigation', { name: 'Sandbox roles' });

async function chooseDistrict(page, name) {
    await districtNav(page).getByRole('button', { name: new RegExp(name) }).click();
    await page.waitForLoadState('load');
    await expect(districtNav(page).getByRole('button', { name: new RegExp(`${name}.*\\(current\\)`) })).toHaveAttribute('aria-pressed', 'true');
}

async function switchRole(page, label) {
    await rolesNav(page).getByRole('button', { name: new RegExp(label) }).click();
    await page.waitForLoadState('load');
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
    const qty = form.locator('input[name^="items["]').first();
    const item = (await form.locator(`label[for="${await qty.getAttribute('id')}"]`).innerText()).trim();
    await qty.fill('1');
    await form.getByRole('button', { name: 'Confirm redemption' }).click();
    await page.waitForURL(/\/employee/);
    const answer = page.locator('[data-toasts] [data-toast]').first();
    await expect(answer).toBeVisible();
    return { item, amount: (await answer.innerText()).match(/\$\d[\d,]*\.\d\d/)[0] };
}

test.describe('Try it yourself: the second demo district', () => {
    test('pay in Larkspur Row, see it as its merchant, and only its BID admin sees it', async ({ browser }) => {
        const merchantContext = await browser.newContext();
        const merchant = await merchantContext.newPage();
        await startSandbox(merchant);
        await chooseDistrict(merchant, 'Larkspur Row');
        await switchRole(merchant, 'Merchant');
        await merchant.goto('/merchant');
        await expect(merchant.getByText(`Viewing as ${CAFE}`)).toBeVisible();

        // A second browser in the same sandbox plays the employee.
        const sandboxCookie = (await merchantContext.cookies()).find((c) => c.name === 'lg_sandbox');
        expect(sandboxCookie).toBeTruthy();
        const employeeContext = await browser.newContext();
        await employeeContext.addCookies([sandboxCookie]);
        const employee = await employeeContext.newPage();
        await employee.goto('/sandbox/home');
        await chooseDistrict(employee, 'Larkspur Row');
        await switchRole(employee, 'Employee');
        await expect(employee.locator('#merchant_id option', { hasText: 'Farragut Grind' })).toHaveCount(0);

        const order = await orderToGo(employee, CAFE);

        // The merchant's open page pops up, held for review, never "paid".
        const toast = merchant.locator('[data-toasts] [data-toast]').filter({ hasText: INITIALS }).filter({ hasText: order.amount }).filter({ hasText: 'Waiting for a person' });
        await expect(toast.first()).toBeVisible({ timeout: TOAST_WAIT });
        expect((await toast.first().innerText()).toLowerCase()).not.toContain('paid');
        await merchant.goto('/merchant');
        await expect(merchant.getByText(order.item).first()).toBeVisible();

        // Larkspur Row's BID admin sees the held payment in Fraud Review...
        await switchRole(employee, 'BID admin');
        await employee.goto('/bid-admin');
        await expect(employee.getByText(CAFE).first()).toBeVisible();

        // ...and the Golden Triangle's BID admin doesn't, on Fraud Review or Home.
        await chooseDistrict(employee, 'Golden Triangle');
        await employee.goto('/bid-admin');
        await expect(employee.locator('main')).not.toContainText(CAFE);
        await employee.goto('/bid-admin/home');
        await expect(employee.locator('main')).not.toContainText(CAFE);

        await merchantContext.close();
        await employeeContext.close();
    });

    test('the district buttons work from the keyboard and fit a phone', async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width: 375, height: 760 } });
        const page = await context.newPage();
        await startSandbox(page);

        const second = districtNav(page).getByRole('button', { name: /Larkspur Row/ });
        await expect(second).toBeVisible();
        await expect(second).toHaveAttribute('aria-pressed', 'false');
        await second.focus();
        await page.keyboard.press('Enter');
        await page.waitForLoadState('load');
        await expect(districtNav(page).getByRole('button', { name: /Larkspur Row BID \(current\)/ })).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByText("You're now the Employer (HR) in Larkspur Row BID.")).toBeVisible();

        const box = await districtNav(page).getByRole('button', { name: /Larkspur Row/ }).boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(0);

        await context.close();
    });
});
