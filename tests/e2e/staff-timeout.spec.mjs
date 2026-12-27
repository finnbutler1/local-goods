// The staff timeout in a real browser (ADR 0056): the warning two minutes before, the covered page
// that keeps a half-filled form, signing in again from another tab and carrying on, both limits,
// someone else signing in, someone reading the live demo, and a browser without JavaScript.
// The page's clock is moved with Playwright and the server's with age-session.mjs.
// Run with `npm run test:e2e` (scratch SQLite only).
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';
import { ageSession } from './age-session.mjs';

const HR = 'e2e.hr@example.com';
const DEMO = 'sam.taylor@goldentriangle.uselocalgoods.com';
const MINUTE = 60;

test.skip(() => !process.env.E2E_HR_PASSWORD, 'Needs the scratch SQLite run.');

async function logIn(page, email = HR, password = process.env.E2E_HR_PASSWORD) {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

/** This much time passes, on the page and on the server, with nobody touching anything. */
async function passes(page, seconds, email = HR) {
    ageSession(email, { active: seconds, signedIn: seconds });
    await page.clock.fastForward(seconds * 1000);
}

const warning = (page) => page.getByRole('dialog', { name: 'You will be logged out soon' });
const cover = (page) => page.getByRole('dialog', { name: 'You are logged out' });

async function fitsAndCanBeTapped(page, dialog) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    for (const button of await dialog.locator('button:visible, a:visible').all()) {
        expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
}

/** The People page with a name typed in and not sent. */
async function halfFilled(page) {
    await page.clock.install();
    await page.goto('/employer/people');
    await page.locator('#roster-name').fill('Wren Halfway');
    await page.waitForTimeout(500);   // the scroll that filling caused, which counts too
    // Typing is told to the server within a minute; from here on, nobody touches anything.
    const told = page.waitForResponse((r) => r.url().endsWith('/staff-session/stay'));
    await page.clock.fastForward(61_000);
    expect((await told).ok()).toBe(true);
}

for (const [width, height] of [[320, 720], [1280, 800]]) {
    test(`warns two minutes before, and "Stay logged in" keeps the page (${width}px)`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await logIn(page);
        await halfFilled(page);
        await passes(page, 27 * MINUTE);
        await expect(warning(page)).toBeHidden();
        await passes(page, 1 * MINUTE + 5);
        await expect(warning(page)).toBeVisible();
        await expect(warning(page)).toContainText('In 2 minutes');
        await fitsAndCanBeTapped(page, warning(page));

        const stayed = page.waitForResponse((r) => r.url().endsWith('/staff-session/stay'));
        await page.getByRole('button', { name: 'Stay logged in' }).click();
        expect((await (await stayed).json()).idle).toBeGreaterThan(29 * MINUTE);
        await expect(warning(page)).toBeHidden();
        await expect(page.locator('#roster-name')).toHaveValue('Wren Halfway');
        await passes(page, 20 * MINUTE);
        await expect(cover(page)).toBeHidden();
    });
}

test('a half-filled form is covered, kept, and sent after logging in again in another tab', async ({ page, context }) => {
    await page.setViewportSize({ width: 320, height: 720 });
    await logIn(page);
    await halfFilled(page);
    const sent = [];
    page.on('request', (r) => { if (r.method() === 'POST') sent.push(r.postData() ?? ''); });

    await passes(page, 31 * MINUTE);
    await expect(cover(page)).toBeVisible();
    await expect(cover(page)).toContainText('What you typed on this page is still here');
    await fitsAndCanBeTapped(page, cover(page));

    // Nothing of the page shows, on screen or in print, and Escape doesn't lift the cover.
    await expect(page.locator('#roster-name')).toBeHidden();
    await expect(page.locator('main')).toBeHidden();
    await page.emulateMedia({ media: 'print' });
    await expect(page.locator('main')).toBeHidden();
    await page.emulateMedia({ media: 'screen' });
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(cover(page)).toBeVisible();
    await expect(page.locator('main')).toBeHidden();
    await page.getByRole('button', { name: 'I have logged in: carry on' }).click();
    await expect(cover(page)).toContainText('You are not logged in yet.');
    expect(sent.join('')).not.toContain('Wren');   // what was typed never left the page

    const [tab] = await Promise.all([context.waitForEvent('page'), page.getByRole('link', { name: 'Log in in a new tab' }).click()]);
    await tab.waitForLoadState();
    await tab.locator('#email').fill(HR);
    await tab.locator('#password').fill(process.env.E2E_HR_PASSWORD);
    await tab.getByRole('button', { name: 'Log in', exact: true }).click();
    await tab.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(tab);
    await tab.close();

    await page.bringToFront();
    if (await cover(page).isVisible()) await page.getByRole('button', { name: 'I have logged in: carry on' }).click();
    await expect(cover(page)).toBeHidden();
    await expect(page.locator('#roster-name')).toHaveValue('Wren Halfway');
    await page.getByRole('button', { name: 'Add to roster' }).click();
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText('W.H.');
});

test('someone else logging in leaves the page covered', async ({ page, context }) => {
    await logIn(page);
    await halfFilled(page);
    await passes(page, 31 * MINUTE);
    await expect(cover(page)).toBeVisible();

    const tab = await context.newPage();
    await logIn(tab, DEMO, process.env.E2E_BID_PASSWORD);
    await tab.close();
    await page.bringToFront();
    await page.getByRole('button', { name: 'I have logged in: carry on' }).click();
    await expect(cover(page)).toContainText('Someone else is logged in');
    await expect(page.locator('main')).toBeHidden();
});

test('twelve hours after logging in: the same warning, and the form is kept', async ({ page, context }) => {
    await logIn(page);
    await halfFilled(page);
    // Busy all day: active a moment ago, but logged in 11 hours 57 minutes ago.
    ageSession(HR, { signedIn: 12 * 60 * MINUTE - 3 * MINUTE });
    await page.reload();
    await page.locator('#roster-name').fill('Lee Twelvehours');

    await passes(page, 1 * MINUTE + 5);
    await expect(warning(page)).toContainText('It is nearly 12 hours since you logged in');
    await expect(page.getByRole('button', { name: 'Stay logged in' })).toBeHidden();
    await page.getByRole('button', { name: 'Carry on until then' }).click();
    await page.locator('#roster-name').press('End');   // still being used
    await passes(page, 2 * MINUTE);
    await expect(cover(page)).toBeVisible();

    const tab = await context.newPage();
    await logIn(tab);
    await tab.close();
    await page.bringToFront();
    if (await cover(page).isVisible()) await page.getByRole('button', { name: 'I have logged in: carry on' }).click();
    await expect(cover(page)).toBeHidden();
    await expect(page.locator('#roster-name')).toHaveValue('Lee Twelvehours');
});

test('another tab in use keeps this one open without a warning', async ({ page, context }) => {
    await logIn(page);
    await halfFilled(page);
    await passes(page, 20 * MINUTE);
    const tab = await context.newPage();
    await tab.goto('/employer');
    await tab.close();
    await page.clock.fastForward(9 * MINUTE * 1000);
    await page.waitForTimeout(500);
    await expect(warning(page)).toBeHidden();
    await expect(cover(page)).toBeHidden();
});

test('reading the live demo by scrolling never logs out; walking away ends with a friendly page', async ({ page }) => {
    await logIn(page, DEMO, process.env.E2E_BID_PASSWORD);
    await page.clock.install();
    await page.goto('/bid-admin/impact');

    for (let i = 0; i < 5; i++) {   // fifty minutes on one page
        await passes(page, 10 * MINUTE, DEMO);
        const told = page.waitForResponse((r) => r.url().endsWith('/staff-session/stay'));
        await page.mouse.wheel(0, i % 2 ? -400 : 400);
        expect((await (await told).json()).signed_in).toBe(true);
        await expect(warning(page)).toBeHidden();
        await expect(cover(page)).toBeHidden();
    }

    await passes(page, 31 * MINUTE, DEMO);
    await expect(cover(page)).toBeVisible();
    await page.goto('/bid-admin/impact');
    await expect(page).toHaveURL(/\/login$/);
});

test('without JavaScript a form sent too late says that nothing was sent', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 320, height: 720 } });
    const page = await context.newPage();
    await logIn(page);
    await page.goto('/employer/people');
    await page.locator('#roster-name').fill('Too Late');
    ageSession(HR, { active: 31 * MINUTE, signedIn: 31 * MINUTE });
    await page.getByRole('button', { name: 'Add to roster' }).click();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('main p.font-semibold[role=status]')).toContainText('You were logged out after 30 minutes without activity');
    await expect(page.locator('main p.font-semibold[role=status]')).toContainText('Nothing was sent or saved.');
    await context.close();
});
