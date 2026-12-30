// Two minutes with a landlord watching (ADR 0062), in a fresh "Try it yourself": the building
// manager gives a move-in gift, the resident spends some of it, and the building's report has it.
// Also what a landlord sees first: The Alderwick's figures, and Fennimore House's hidden ones one
// click away. Everyone here is fictional.
//
// With no AI key (the usual run) Redemption Fraud Detection fails closed, so the payment waits and a
// person approves it, as on the live site when the AI can't be reached. With E2E_FAKE_AI_MS=0 it clears
// by itself, which is the path as a landlord sees it. Pictures go to E2E_SHOTS_DIR when it is set.
import { join } from 'node:path';
import { expect, test } from './csp-guard.mjs';

const money = (text) => Number(text.replace(/[^\d.]/g, ''));

async function shot(page, name) {
    if (!process.env.E2E_SHOTS_DIR) return;
    for (const [suffix, width] of [['', 1280], ['-phone', 375]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.screenshot({ path: join(process.env.E2E_SHOTS_DIR, `${name}${suffix}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 720 });
}

async function be(page, label) {
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(`Switch to ${label}`) }).click();
    await page.waitForLoadState('load');
}

const step = (page, title) => page.getByRole('button', { name: new RegExp(`Go as .*: ${title}`) }).click();
const neutral = (page) => expect(new URL(page.url()).pathname).not.toMatch(/employe[re]/);

test.use({ actionTimeout: 15_000 });

test.beforeEach(async ({ page }) => {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
});

test('give a move-in gift, spend some of it as the resident, open the report', async ({ page }) => {
    // What the report says before.
    await page.goto('/sandbox/home');
    await step(page, "Open the building's report");
    const figure = (label) => page.locator('dl > div', { has: page.getByText(label, { exact: true }) }).locator('dd').first();
    const before = { given: money(await figure('Move-in welcome').count() ? await figure('Move-in welcome').innerText() : '0'), spent: money(await figure('Spending through Local Goods').innerText()) };
    expect(before.spent).toBeGreaterThan(0);

    // 1. The manager gives it.
    await page.goto('/sandbox/home');
    await shot(page, '01-try-this');
    await step(page, 'Give a move-in gift');
    await expect(page).toHaveURL(/\/building\/give$/);
    await page.getByRole('radio', { name: /Move-in welcome/ }).check();
    await page.getByRole('checkbox', { name: /W\.H\./ }).check();
    await shot(page, '02-give-credits');
    await page.getByRole('button', { name: 'Check the list' }).click();
    await expect(page.locator('[data-preview-total]')).toContainText('$100.00 each to 1 resident');
    await shot(page, '03-check-the-list');
    await page.getByRole('button', { name: 'Give $100.00' }).click();
    await expect(page.locator('[data-sandbox-flash]')).toBeVisible();
    neutral(page);

    // 2. The resident spends some of it.
    await be(page, 'Resident');
    await expect(page).toHaveURL(/\/wallet$/);
    await expect(page.getByText('Spend where you live.')).toBeVisible();
    const had = money(await page.getByTestId('balance').innerText());
    expect(had).toBeGreaterThan(100);
    const spentBefore = money(await page.locator('[data-own-spent]').innerText());
    await shot(page, '04-resident-wallet');
    // On a wide screen, the resident's own month sits in the left column, right under the balance.
    const [balance, month, tabs] = await Promise.all(['.wallet-balance', '[data-own-month]', '#wallet-tabs [role=tablist]'].map((css) => page.locator(css).boundingBox()));
    expect(month.x).toBe(balance.x);
    expect(month.width).toBe(balance.width);
    expect(month.y).toBeLessThan(tabs.y);
    await page.locator('#merchant_id').selectOption({ label: 'Thistledown Kitchen (Food & drink)' });
    await page.getByRole('button', { name: 'Show menu' }).click();
    await page.locator('#panel-to-go input[name="amount"]').fill('18.50');
    await page.getByRole('button', { name: 'Confirm redemption' }).click();
    await expect(page.locator('#confirmation-heading')).toBeVisible();
    neutral(page);

    if (process.env.E2E_FAKE_AI_MS === undefined) {
        // The AI can't be reached here, so a person approves it.
        await be(page, 'Local Goods reviewer');
        const waiting = page.locator('form[action$="/approve"]').first();
        await waiting.locator('textarea, input[name="reason"]').first().fill('An ordinary lunch, for this test.');
        await waiting.getByRole('button', { name: /Approve/ }).click();
        await page.waitForLoadState('load');
        await be(page, 'Resident');
    }
    expect(money(await page.getByTestId('balance').innerText())).toBeCloseTo(had - 18.5, 2);
    expect(money(await page.locator('[data-own-spent]').innerText())).toBeCloseTo(spentBefore + 18.5, 2);
    await shot(page, '05-resident-after-paying');

    // 3. The report has both.
    await page.goto('/sandbox/home');
    await step(page, "Open the building's report");
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Building report');
    expect(money(await figure('Move-in welcome').innerText())).toBeCloseTo(before.given + 100, 2);
    expect(money(await figure('Spending through Local Goods').innerText())).toBeCloseTo(before.spent + 18.5, 2);
    neutral(page);
    await shot(page, '06-report-this-month');
});

test('the landing page opens the sandbox as the building manager', async ({ page }) => {
    // A visitor who has no sandbox yet.
    await page.context().clearCookies();
    await page.goto('/');
    const section = page.locator('#residential-buildings');
    await expect(section).toContainText('Never tested on residential payments.');
    if (process.env.E2E_SHOTS_DIR) {
        for (const [suffix, width] of [['', 1280], ['-phone', 375]]) {
            await page.setViewportSize({ width, height: 900 });
            await section.screenshot({ path: join(process.env.E2E_SHOTS_DIR, `00-landing-section${suffix}.png`) });
        }
    }
    await section.getByRole('button', { name: 'Try it as a building manager' }).click();
    await expect(page).toHaveURL(/\/building$/);
    await expect(page.locator('[data-latest-month="shown"]')).toBeVisible();
});

test('The Alderwick opens with its figures, and Fennimore House hides its own one click away', async ({ page }) => {
    await be(page, 'Building manager');
    await expect(page).toHaveURL(/\/building$/);
    await expect(page.getByText('Building · The Alderwick')).toBeVisible();
    await expect(page.locator('[data-latest-month="shown"]')).toContainText(/In \w+ \d{4}, \d+ of \d+ residents spent \$[\d,.]+ at 5 independent shops\./);
    await shot(page, '07-alderwick-home');
    await page.locator('[data-latest-month] a').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
    await expect(page.locator('[data-report-summary]')).toContainText('residents made');
    await shot(page, '08-alderwick-report-last-month');

    await page.goto('/building/residents');
    await expect(page.getByText('Invite pending', { exact: true })).toHaveCount(1);
    await shot(page, '09-alderwick-residents');

    await page.goto('/building');
    await page.getByRole('button', { name: /Fennimore House/ }).click();
    await page.waitForLoadState('load');
    await expect(page.getByText('Building · Fennimore House')).toBeVisible();
    await expect(page.locator('[data-latest-month="hidden"]')).toContainText('what one neighbor bought');
    await shot(page, '10-fennimore-home');
    await page.locator('[data-latest-month] a').click();
    await expect(page.locator('[data-report]')).toContainText('Not shown');
    await shot(page, '11-fennimore-report');
    await page.goto('/building/all');
    await expect(page.locator('[data-left-out]')).toContainText('Fennimore House');
    await shot(page, '12-all-buildings');

    // No page of a building's says "/employer" at the top, wherever its links lead.
    await page.goto('/building');
    for (const name of ['Residents', 'Billing', 'Reports', 'Give Credits']) {
        const menu = page.getByRole('navigation', { name: 'App' });
        const link = menu.getByRole('link', { name, exact: true });
        if (!await link.isVisible()) await menu.getByRole('button', { name: /^More/ }).click();
        await link.click();
        await page.waitForLoadState('load');
        neutral(page);
        await expect(page.getByText('Spend where you live.').first()).toBeAttached();
    }
});
