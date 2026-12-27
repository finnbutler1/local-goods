// The phone menus as dialogs, at 390x844: the public Site menu and the signed-in
// tab bar's Menu (the More sheet is the same markup and script, but only judges
// get it and they need a magic link, so it is not driven here). Open: focus goes in, Tab stays inside, the page behind
// is inert (but live regions are not), the page can't scroll. Close (Escape,
// Close, backdrop, a link, or growing to desktop width): everything is put back
// and focus returns to the button. Local only: `npm run test:e2e`.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const logins = {
    employee: ['jordan.rivera@meridianpolicygroup.com', () => process.env.E2E_EMPLOYEE_PASSWORD],
    merchant: ['priya.natarajan@farragutgrind.com', () => process.env.E2E_MERCHANT_PASSWORD],
    bid: ['sam.taylor@goldentriangle.uselocalgoods.com', () => process.env.E2E_BID_PASSWORD],
};

// Signing in is limited to 10 form posts a minute per address, so sign in once
// per role and give every later test a copy of that session's cookies.
const sessions = {};
async function logIn(page, who) {
    if (sessions[who]) {
        await page.context().addCookies(sessions[who].cookies);
        await page.goto(sessions[who].url);
        return;
    }
    const [email, password] = logins[who];
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password());
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
    sessions[who] = { cookies: (await page.context().storageState()).cookies, url: page.url() };
}

const cases = [
    { name: 'public Site menu', who: null, button: '#site-menu-button', sheet: '#site-menu', title: 'Site menu' },
    { name: 'BID admin Menu', who: 'bid', button: '#tab-menu-button', sheet: '#tab-menu', title: 'Menu' },
];

const nothingLeftBehind = async (page, button) => {
    expect(await page.evaluate(() => document.querySelectorAll('[inert]').length)).toBe(0);
    expect(await page.locator('[data-menu-backdrop]').count()).toBe(0);
    expect(await page.evaluate(() => document.body.style.position)).toBe('');
    await expect(button).toHaveAttribute('aria-expanded', 'false');
};

test.describe('phone menus are dialogs', () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
    });

    for (const c of cases) {
        test.describe(c.name, () => {
            test.beforeEach(async ({ page }) => {
                if (c.who) await logIn(page, c.who);
                else await page.goto('/');
                // Always start on a page long enough to scroll.
                await page.evaluate(() => (document.body.style.minHeight = '3000px'));
            });

            test('opens as a named dialog: focus inside, Tab and Shift+Tab stay inside, the page behind is inert', async ({ page }) => {
                const button = page.locator(c.button);
                await expect(button).toHaveAttribute('aria-controls', c.sheet.slice(1));
                await expect(button).toHaveAttribute('aria-expanded', 'false');
                await button.click();
                await expect(button).toHaveAttribute('aria-expanded', 'true');

                const sheet = page.getByRole('dialog', { name: c.title });
                await expect(sheet).toBeVisible();
                await expect(sheet).toHaveAttribute('aria-modal', 'true');
                await expect(page.locator('[data-menu-backdrop]')).toBeVisible();
                expect(await sheet.evaluate((el) => el.contains(document.activeElement))).toBe(true);

                const insideAfterEveryTab = async (key) => {
                    for (let i = 0; i < 40; i++) {
                        await page.keyboard.press(key);
                        expect(await sheet.evaluate((el) => el.contains(document.activeElement)), `${key} #${i}`).toBe(true);
                    }
                };
                await insideAfterEveryTab('Tab');
                await insideAfterEveryTab('Shift+Tab');

                // Everything outside the sheet is inert, except live regions.
                const report = await page.evaluate(() => {
                    const sheet = document.querySelector('[role="dialog"][data-open]');
                    const live = '[data-toasts], [data-toast-live], [role="status"], [role="alert"], [aria-live]';
                    const stray = [...document.querySelectorAll('body *')].filter((el) => {
                        if (el.closest('[inert]') || sheet.contains(el) || el.contains(sheet) || el.matches('script, template, style')) return false;
                        if (el.closest(live) || el.querySelector(live)) return false;
                        return el.matches('a[href], button, input, select, textarea, main, h1');
                    });
                    return stray.map((el) => el.tagName + (el.id ? `#${el.id}` : ''));
                });
                expect(report, 'reachable things outside the sheet').toEqual([]);
                expect(await page.evaluate(() => document.querySelector('main, #main')?.closest('[inert], [inert] *') !== null)).toBe(true);
            });

            test('the page does not scroll while open and comes back to the same place', async ({ page }) => {
                await page.evaluate(() => window.scrollTo(0, 400));
                const before = await page.evaluate(() => window.scrollY);
                expect(before).toBeGreaterThan(300);
                // A script click: Playwright's own click would scroll a header button into view first.
                await page.locator(c.button).evaluate((el) => el.click());
                expect(await page.evaluate(() => getComputedStyle(document.body).position)).toBe('fixed');
                await page.mouse.move(195, 300);
                await page.mouse.wheel(0, 600);
                await page.waitForTimeout(150);
                const top = await page.evaluate(() => Math.round(document.body.getBoundingClientRect().top));
                expect(top).toBe(-before);
                await page.keyboard.press('Escape');
                await nothingLeftBehind(page, page.locator(c.button));
                expect(await page.evaluate(() => window.scrollY)).toBe(before);
            });

            test('Escape closes and focus returns to the button', async ({ page }) => {
                const button = page.locator(c.button);
                await button.click();
                await page.keyboard.press('Escape');
                await nothingLeftBehind(page, button);
                await expect(button).toBeFocused();
            });

            test('the Close button closes and focus returns to the button', async ({ page }) => {
                const button = page.locator(c.button);
                await button.click();
                await page.getByRole('dialog', { name: c.title }).getByRole('button', { name: 'Close' }).click();
                await nothingLeftBehind(page, button);
                await expect(button).toBeFocused();
            });

            test('tapping the backdrop closes it', async ({ page }) => {
                const button = page.locator(c.button);
                await button.click();
                const box = await page.getByRole('dialog', { name: c.title }).boundingBox();
                const y = box.y > 400 ? 60 : 830; // above a bottom sheet, below a top sheet
                await page.mouse.click(195, y);
                await nothingLeftBehind(page, button);
                await expect(button).toBeFocused();
            });

            test('choosing a link closes it', async ({ page }) => {
                const button = page.locator(c.button);
                await button.click();
                const link = page.getByRole('dialog', { name: c.title }).locator('a[href]').first();
                // Stay on this page so the state can be checked (a link away would leave it).
                await link.evaluate((a) => a.addEventListener('click', (e) => e.preventDefault()));
                await link.click();
                await nothingLeftBehind(page, button);
            });

            test('growing to desktop width while open leaves nothing inert, dimmed or locked', async ({ page }) => {
                await page.locator(c.button).click();
                await expect(page.locator('[data-menu-backdrop]')).toBeVisible();
                await page.setViewportSize({ width: 1280, height: 800 });
                await expect(page.locator('[data-menu-backdrop]')).toHaveCount(0);
                expect(await page.evaluate(() => document.querySelectorAll('[inert]').length)).toBe(0);
                expect(await page.evaluate(() => document.body.style.position)).toBe('');
                await expect(page.locator(c.sheet)).toBeHidden();
            });

            test('reduced motion: no slide animation', async ({ page }) => {
                await page.emulateMedia({ reducedMotion: 'reduce' });
                await page.locator(c.button).click();
                const names = await page.evaluate(() => {
                    const sheet = document.querySelector('[role="dialog"][data-open]');
                    return [getComputedStyle(sheet).animationName, getComputedStyle(document.querySelector('[data-menu-backdrop]')).animationName];
                });
                expect(names).toEqual(['none', 'none']);
            });

            test('with motion allowed the sheet slides', async ({ page }) => {
                await page.emulateMedia({ reducedMotion: 'no-preference' });
                await page.locator(c.button).click();
                const name = await page.evaluate(() => getComputedStyle(document.querySelector('[role="dialog"][data-open]')).animationName);
                expect(name).toMatch(/menu-slide/);
            });
        });
    }

    test('live regions keep working while a sheet is open: they are not inert and still announce', async ({ page }) => {
        await logIn(page, 'bid');
        await page.locator('#tab-menu-button').click();
        const state = await page.evaluate(() => {
            const live = document.querySelector('[data-toast-live]');
            return { exists: !!live, inert: !!live?.closest('[inert]'), toastsInert: !!document.querySelector('[data-toasts]')?.closest('[inert]') };
        });
        expect(state).toEqual({ exists: true, inert: false, toastsInert: false });
        await page.evaluate(() => window.LocalGoods.toast({ text: 'Pretend sale: 1× coffee' }));
        await expect(page.locator('[data-toast-live]')).toContainText('Pretend sale');
        await expect(page.locator('[data-toast-text]').filter({ hasText: 'Pretend sale' })).toBeVisible();
        // Everything else is still inert.
        expect(await page.evaluate(() => document.querySelector('main').closest('[inert]') !== null)).toBe(true);
    });

    test('the theme control in the top bar still works on a phone when the menu is closed', async ({ page }) => {
        await logIn(page, 'employee');
        const menu = page.locator('[data-theme-menu]:visible').first();
        await menu.locator('[data-theme-menu-button]').click();
        await menu.getByLabel('Dark', { exact: true }).check();
        expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe('dark');
    });
});
