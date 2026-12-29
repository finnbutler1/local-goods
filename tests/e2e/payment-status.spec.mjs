// The employee's code screen tells the truth when the clock or the connection
// runs out (ADR 0059). The server's answers are stood in for here, so each
// case is exact.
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
