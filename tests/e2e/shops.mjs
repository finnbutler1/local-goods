// Opens a shop's page the way a person does: Pay, the way to pay, then the shop's name (ADR 0066).
import { expect } from './csp-guard.mjs';

const WAYS = { 'to-go': ['#panel-to-go', '#order-shops'], 'in-person': ['#panel-in-person', '#pay-merchant'] };

export async function openShop(page, name, way) {
    await page.goto(`/pay?tab=${way}`);
    const [panel, list] = WAYS[way];
    await page.locator(list).getByRole('link', { name, exact: true }).click();
    await page.waitForURL(/\/shops\/\d+/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    const form = page.locator(`${panel} form[data-basket]`);
    await expect(form).toBeVisible();
    return form;
}

/** A live code on screen is cancelled first, so a new one can be made. */
export async function noLiveCode(page) {
    await page.goto('/pay?tab=in-person');
    if (await page.locator('[data-pay-code]').count()) await page.getByRole('button', { name: 'Cancel', exact: true }).click();
}
