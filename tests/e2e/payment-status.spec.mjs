// The employee's code screen tells the truth when the clock or the connection
// runs out (ADR 0059). The server's answers are stood in for here, so each
// case is exact.
import { employeeOf, login, merchantOf, newCode } from './camera.mjs';
import { expect, test } from './csp-guard.mjs';

async function codeScreen(page) {
    await page.goto('/login');
    await page.locator('#email').fill('jordan.rivera@meridianpolicygroup.com');
    await page.locator('#password').fill(process.env.E2E_EMPLOYEE_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/employee?tab=in-person');
    if (await page.locator('[data-pay-code]').count()) await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.goto('/employee?tab=in-person');
    const value = await page.locator('#pay-merchant option').filter({ hasText: /^\s*Farragut Grind \(/ }).first().getAttribute('value');
    await page.goto(`/employee?tab=in-person&pay_merchant=${value}`);
    await page.locator('#pay-amount').fill('5.75');
    await page.getByRole('button', { name: 'Get pay code' }).click();
    await expect(page.locator('[data-pay-code]')).toBeVisible();
}

test('a lost connection says so, and recovers', async ({ page }) => {
    await codeScreen(page);
    const line = page.locator('[data-pay-code-waiting]');
    await expect(line).toHaveText(/Waiting for Farragut Grind/);
    await page.route('**/employee/pay-code/*/status', (route) => route.abort());
    await expect(line).toHaveText("No connection. We don't know the result yet. Still checking…", { timeout: 15_000 });
    await page.unroute('**/employee/pay-code/*/status');
    await expect(line).toHaveText(/Waiting for Farragut Grind/, { timeout: 15_000 });
});

test('a code confirmed in its last second is never called expired', async ({ page }) => {
    await page.clock.install();
    await codeScreen(page);
    await page.route('**/employee/pay-code/*/status', (route) => route.fulfill({ json: { status: 'confirming' } }));
    await page.clock.runFor(11 * 60 * 1000);
    await expect(page.locator('[data-countdown]')).toHaveText('0:00');
    await expect(page.locator('[data-pay-code-waiting]')).toHaveText('Checking your payment. This can take a few seconds.');
    await expect(page.locator('[data-countdown-announce]')).not.toContainText('Nothing was charged');
    expect(new URL(page.url()).searchParams.has('pay_code')).toBe(false);
});

test('a waiting payment is decided: both open pages say so within about 10 seconds, without moving focus', async ({ browser }) => {
    // No AI key here, so the check fails and the payment waits for a person.
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await newCode(employee, '2.35');
    await merchant.goto('/merchant/counter');
    await merchant.locator('#pay_code').fill((await employee.locator('[data-pay-code] [aria-hidden="true"].font-display').textContent()).trim());
    await merchant.getByRole('button', { name: 'Check code' }).click();
    await merchant.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(merchant.locator('[data-pay-result="waiting"] [data-review-time]')).toContainText('Usual review time:', { timeout: 20_000 });
    await expect(employee.getByRole('heading', { name: 'Waiting for a person' })).toBeVisible({ timeout: 20_000 });
    await expect(employee.locator('[data-decided-now]')).toBeHidden();

    const bid = await login(browser, 'sam.taylor@goldentriangle.uselocalgoods.com', process.env.E2E_BID_PASSWORD);
    await bid.goto('/bid-admin');
    const held = bid.locator('li[id^="redemption-"]').filter({ hasText: '$2.35 at Farragut Grind' }).first();
    await held.locator('textarea[name="reason"]').fill('Checked with the shop.');
    await held.getByRole('button', { name: /^Approve/ }).click();
    await expect(bid.locator('[data-toast]')).toContainText('Approved $2.35');

    for (const [page, words] of [[employee, 'Farragut Grind, $2.35: Approved. You used $2.35 of your credits at Farragut Grind.'], [merchant, "$2.35 from J.R.: Approved. You're owed it on Local Goods."]]) {
        const focused = await page.evaluate(() => document.activeElement?.outerHTML.slice(0, 80));
        await expect(page.locator('[data-decided-now]')).toBeVisible({ timeout: 11_000 });
        await expect(page.locator('[data-toast]').last()).toContainText(words);
        expect(await page.evaluate(() => document.activeElement?.outerHTML.slice(0, 80))).toBe(focused);
        if (page === merchant) await expect(page.locator('[data-toast]').filter({ hasText: 'just paid' })).toHaveCount(0);   // its own sale, already on screen
        await page.locator('[data-decided-now-link]').click();
        await expect(page.locator('[data-decided-recently]')).toContainText(words);
    }
});
