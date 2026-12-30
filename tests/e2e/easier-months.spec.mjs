// HR's month (ADR 0061) in a fresh "Try it yourself", by keyboard where it matters: repeat last
// month (the total follows the ticks), people from the sample file, and a receipt that prints on
// one page. Each page fits a 320px phone, light and dark.
import { test, expect } from './csp-guard.mjs';
import { join } from 'node:path';
import { readFileSync } from 'node:fs';

const pages = (pdf) => (pdf.toString('latin1').match(/\/Type\s*\/Page(?!s)/g) || []).length;
const cents = (text) => Math.round(Number(text.replace(/[^\d.]/g, '')) * 100);

async function openAsHr(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: /Employer/ }).first().click({ timeout: 10_000 });
    await page.waitForLoadState('load');
}

async function fitsAPhone(page, name) {
    for (const colorScheme of ['light', 'dark']) {
        await page.setViewportSize({ width: 320, height: 700 });
        await page.emulateMedia({ colorScheme });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `${name} at 320px`).toBe(true);
        await page.waitForTimeout(400); // colors fade between themes
        await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, `${name}-phone-${colorScheme}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.emulateMedia({ colorScheme: 'light' });
}

test('repeat last month: the total follows the ticks, and approving gives it once', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/monthly');
    await fitsAPhone(page, 'monthly');

    const boxes = page.locator('[data-monthly] input[data-cents]');
    expect(await boxes.count()).toBeGreaterThan(1);
    for (const box of await boxes.all()) {
        await box.uncheck();
    }
    const total = page.locator('[data-monthly-total]');
    await expect(total).toHaveText('$0.00');
    // By keyboard.
    await boxes.first().focus();
    await page.keyboard.press('Space');
    const amount = Number(await boxes.first().getAttribute('data-cents'));
    await expect.poll(async () => cents(await total.innerText())).toBe(amount);
    await expect(page.locator('[data-monthly-people]')).toHaveText('1 person ticked');

    if (await page.locator('[data-monthly-short]').isVisible()) {
        await page.locator('[data-monthly-buy]').click();
        await expect(page.locator('input[name=purchase_amount]')).not.toHaveValue('');
        await page.locator('input[name=purchase_amount]').press('Enter');
        await page.waitForLoadState('load');
        await page.goto('/employer/monthly');
        for (const box of await boxes.all()) {
            await box.uncheck();
        }
        await boxes.first().check();
    }
    const before = await page.locator('[data-monthly-row="done"]').count();
    await page.getByRole('button', { name: 'Approve and give the credits' }).press('Enter');
    await expect(page.locator('[data-monthly-row="done"]')).toHaveCount(before + 1);
});

test('people from the sample file: checked, then added', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/roster/upload');
    await fitsAPhone(page, 'upload');
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download a sample file' }).click()]);
    const buffer = readFileSync(await download.path());
    await page.locator('#list-file').setInputFiles({ name: 'people.csv', mimeType: 'text/csv', buffer });
    await page.getByRole('button', { name: 'Check the file' }).press('Enter');
    await expect(page.locator('[data-checked]')).toContainText('3 ready');
    await expect(page.locator('[data-checked]')).toContainText('Interns');
    await fitsAPhone(page, 'upload-checked');
    await page.getByRole('button', { name: 'Add the people ticked' }).press('Enter');
    await page.waitForLoadState('load');
    await page.goto('/employer/people');
    await expect(page.locator('[data-roster-row]').filter({ hasText: 'A.S.' })).not.toHaveCount(0);
});

test('a receipt prints on one page', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/billing');
    await fitsAPhone(page, 'billing');
    await page.getByRole('link', { name: /^Receipt/ }).first().click();
    await fitsAPhone(page, 'receipt');
    await page.evaluate(() => { window.print = () => { window.printed = true; }; });
    await page.getByRole('button', { name: 'Print or save as PDF' }).press('Enter');
    expect(await page.evaluate(() => window.printed)).toBe(true);
    const pdf = await page.pdf({ path: join(process.env.E2E_SCRATCH_DIR, 'receipt.pdf'), preferCSSPageSize: true, printBackground: false });
    expect(pages(pdf)).toBe(1);
});
