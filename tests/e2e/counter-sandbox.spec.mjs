// Try it yourself on one device, without a camera (ADR 0059): make a code as
// the employee, switch to the merchant, press "Use the code I just made".
import { expect, test } from './csp-guard.mjs';

test.use({ viewport: { width: 390, height: 844 } });

test('one browser, no camera: from Pay again to the result on both sides', async ({ page }) => {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    const as = async (role) => {
        await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(role) }).click();
        await page.waitForLoadState('load');
    };
    await as('Employee');
    await page.goto('/employee');
    const shop = page.locator('[data-pay-again] a').filter({ hasText: 'Farragut Grind' });
    await shop.click();
    await page.locator('#pay-amount').fill('3.50');
    await page.getByRole('button', { name: 'Get pay code' }).click();
    await expect(page.locator('[data-pay-code-qr]')).toBeVisible();

    await as('Merchant');
    await page.goto('/merchant/counter');
    await page.getByRole('button', { name: 'Use the code I just made' }).click();
    await expect(page.locator('[data-pay-review]')).toContainText('$3.50');
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.locator('[data-pay-result]')).toBeVisible({ timeout: 20_000 });
    await as('Employee');
    await expect(page.locator('main')).toContainText('$3.50');
});
