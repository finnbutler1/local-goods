// Payroll & Tax (ADR 0065) in a fresh "Try it yourself": the estimate follows what HR types with the
// server's own sums, giving needs a choice, a correction and its cancellation, and the payroll file.
// Each page fits a 320px phone, light and dark.
import { test, expect } from './csp-guard.mjs';
import { join } from 'node:path';
import { readFileSync } from 'node:fs';

const shot = (name) => join(process.env.E2E_SCRATCH_DIR, `${name}.png`);
const way = (box, cover, line) => box.locator(`[data-tax-way="${cover}"] [data-tax="${line}"]`);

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
        await page.screenshot({ path: shot(`${name}-phone-${colorScheme}`), fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.emulateMedia({ colorScheme: 'light' });
}

/** The two ways sit side by side only when there's room: no label in them takes three lines, at any width. */
async function labelsFit(page, name) {
    for (const width of [320, 390, 640, 768, 1024, 1280]) {
        await page.setViewportSize({ width, height: 900 });
        const long = await page.locator('[data-tax-way] dt, [data-tax-way] label > span').evaluateAll((all) => all.filter((el) => el.getClientRects().length)
            .filter((el) => el.getBoundingClientRect().height > 2.2 * parseFloat(getComputedStyle(el).lineHeight)).map((el) => el.textContent));
        expect(long, `${name} at ${width}px`).toEqual([]);
        const boxes = await page.locator('[data-tax-way]').evaluateAll((all) => all.slice(0, 2).map((el) => el.getBoundingClientRect().top));
        if (width <= 390) expect(boxes[1], `${name} stacked at ${width}px`).toBeGreaterThan(boxes[0]);
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

test('the estimate follows what HR types, and giving needs a choice', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer');

    // Buy Credits: only an estimate, nothing to choose.
    const buy = page.locator('[data-tax-mode="buy"]');
    await page.locator('input[name=purchase_amount]').fill('50');
    await expect(way(buy, 'employee', 'total')).toHaveText('$53.83');
    await expect(way(buy, 'employer', 'total')).toHaveText('$76.51');
    await expect(way(buy, 'employer', 'extra').first()).toHaveText('$21.07');
    await expect(way(buy, 'employer', 'wages')).toHaveText('$71.07');
    await labelsFit(page, 'dashboard');
    await expect(buy.locator('[data-tax-over="employee"]')).toHaveText('$50.73');
    await expect(buy.locator('input[type=radio]')).toHaveCount(0);
    await page.locator('input[name=purchase_amount]').fill('');
    await expect(way(buy, 'employee', 'total')).toHaveText('$0.00');
    await page.locator('input[name=purchase_amount]').fill('500');
    await buy.screenshot({ path: shot('estimate-buy') });

    // One person: no choice made for HR, and none sent without one.
    const give = page.locator('form:has([data-tax-mode="individual"])');
    const box = give.locator('[data-tax-mode="individual"]');
    await expect(give.locator('input[name=tax_cover]:checked')).toHaveCount(0);
    await give.locator('select[name=employee_id]').selectOption({ index: 1 });
    await give.locator('input[name=amount]').fill('50');
    await expect(way(box, 'employer', 'total')).toHaveText('$76.51');
    await give.getByRole('button', { name: 'Give credits' }).click();
    expect(await give.locator('input[name=tax_cover]').first().evaluate((el) => el.validity.valueMissing), 'the browser asks for a choice').toBe(true);
    await give.getByRole('radio', { name: /Employer covers/i }).check();
    await box.screenshot({ path: shot('two-ways-give') });

    // Several people: each person's tax is rounded, then added up, as payroll does.
    const many = page.locator('form:has([data-tax-mode="bulk"])');
    const bulk = many.locator('[data-tax-mode="bulk"]');
    const people = Number(await bulk.getAttribute('data-tax-everyone'));
    await many.locator('input[name=amount]').fill('33.33');
    await many.locator('input[name=recipients][value=all]').check();
    const dollars = (cents) => (cents / 100).toLocaleString('en-US', { style: 'currency', currency: 'USD' });
    await expect(way(bulk, 'employee', 'total')).toHaveText(dollars(people * (3333 + 207 + 48)));
});

test('the script and the server work out the same numbers', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/monthly');
    // The server wrote these for everyone ticked; a change that ends where it began must give the same.
    const read = () => page.locator('[data-tax], [data-tax-over]').allInnerTexts();
    const html = await (await page.request.get('/employer/monthly')).text();
    const written = await page.evaluate((text) => [...new DOMParser().parseFromString(text, 'text/html').querySelectorAll('[data-tax], [data-tax-over]')].map((el) => el.textContent.trim()), html);
    const boxes = page.locator('[data-monthly] input[data-cents]');
    await boxes.first().uncheck();
    expect(await read()).not.toEqual(written);
    await boxes.first().check();
    expect(await read()).toEqual(written);
    await expect(page.locator('[data-last-cover]')).toHaveAttribute('data-last-cover', 'employee');
    await expect(page.locator('input[name=tax_cover]:checked')).toHaveValue('employee');
    await page.locator('[data-tax-mode="monthly"]').screenshot({ path: shot('two-ways-monthly') });
    await labelsFit(page, 'monthly');
    await fitsAPhone(page, 'monthly-tax');
});

test('the year-end summary fits a phone, the tax sheet prints on one page, and an employee reads about their pay', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/payroll-tax');
    await page.getByRole('link', { name: 'Year-end summary' }).click();
    await expect(page.locator('[data-not-the-w2]')).toContainText('not the W-2 amount');
    await page.screenshot({ path: shot('year-end'), fullPage: true });
    await fitsAPhone(page, 'year-end');
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download the summary (CSV)' }).click()]);
    expect(readFileSync(await download.path(), 'utf8')).toContain('Not the W-2 amount');

    await page.goto('/employer/payroll-tax/tax-sheet');
    await fitsAPhone(page, 'tax-sheet');
    await page.screenshot({ path: shot('tax-sheet'), fullPage: true });
    const pdf = await page.pdf({ path: join(process.env.E2E_SCRATCH_DIR, 'tax-sheet.pdf'), preferCSSPageSize: true, printBackground: true });
    expect((pdf.toString('latin1').match(/\/Type\s*\/Page(?!s)/g) || []).length).toBe(1);

    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: /Employee/ }).first().click();
    await page.waitForLoadState('load');
    await page.goto('/employee');
    await expect(page.locator('[data-paycheck]')).toContainText('Your employer\'s payroll decides how');
    await expect(page.locator('[data-pay-note]').first()).toContainText('Your employer can change this.');
    await fitsAPhone(page, 'wallet');
    await page.locator('#history').screenshot({ path: shot('employee-wording') });
});

test('a gift is corrected, the correction is cancelled, and the file says so', async ({ page }) => {
    await openAsHr(page);
    await page.goto('/employer/payroll-tax');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Payroll & Tax');
    await expect(page.locator('[data-dont-pay-again]')).toContainText('don\'t pay this amount again in cash');
    await page.getByRole('link', { name: 'Last month' }).click();
    await page.screenshot({ path: shot('payroll-tax'), fullPage: true });
    await fitsAPhone(page, 'payroll-tax');

    await page.locator('[data-gift]').first().getByRole('link', { name: /^Open/ }).click();
    await fitsAPhone(page, 'payroll-gift');
    await page.locator('input[name=repaid_amount]').fill('10');
    await page.locator('input[name=repaid_on]').fill(await page.locator('input[name=repaid_on]').getAttribute('max'));
    await page.getByRole('button', { name: 'Record the repayment' }).press('Enter');
    await expect(page.locator('[data-correction="repaid"]')).toContainText('Counts');

    // Cancelling asks first.
    await page.getByRole('button', { name: /^Cancel this correction/ }).press('Enter');
    const dialog = page.locator('dialog[open]');
    await expect(dialog).toContainText('Cancel this correction?');
    await dialog.getByRole('button', { name: 'Cancel the correction' }).press('Enter');
    await expect(page.locator('[data-correction="cancelled"]')).toHaveCount(1);
    await expect(page.locator('[data-correction="repaid"]')).toContainText('Cancelled');
    await page.screenshot({ path: shot('payroll-gift'), fullPage: true });

    await page.goto('/employer/payroll-tax');
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download the payroll file (CSV)' }).click()]);
    const file = readFileSync(await download.path(), 'utf8');
    expect(file.split('\n')[0]).toContain('"Already given as credits"');
    expect(file).toContain('Correction cancelled');

    await page.goto('/employer/payroll-tax/numbers');
    await fitsAPhone(page, 'payroll-numbers');
    await page.getByRole('link', { name: /^Add/ }).first().click();
    await page.getByLabel('Number in your payroll system').fill('00123');
    await page.getByRole('button', { name: 'Save' }).press('Enter');
    await expect(page.locator('tbody')).toContainText('00123');
});
