// Theme choice in a real browser: pick each option, reload, it sticks; with
// "Match my device" the page follows the (emulated) device live; blocked
// storage and old saved values. Local only: `npm run test:e2e`.
import { test, expect } from '@playwright/test';

const bg = (page) => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
const attr = (page) => page.evaluate(() => document.documentElement.dataset.theme ?? null);
const stored = (page) => page.evaluate(() => localStorage.getItem('lg-theme'));
const control = (page) => page.locator('[data-theme-menu]:visible').first();

async function pick(page, label) {
    const menu = control(page);
    await menu.locator('[data-theme-menu-button]').click();
    await menu.getByLabel(label, { exact: true }).check();
}

test.describe('theme choice', () => {
    for (const path of ['/', '/login']) {
        test(`each option is picked, saved and kept after a reload (${path})`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'light' });
            await page.goto(path);
            const button = control(page).locator('[data-theme-menu-button]');
            await expect(button).toHaveAccessibleName('Theme: Match my device');
            const lightBg = await bg(page);

            await pick(page, 'Dark');
            await expect(button).toHaveAccessibleName('Theme: Dark');
            expect(await attr(page)).toBe('dark');
            expect(await stored(page)).toBe('dark');
            expect(await bg(page)).not.toBe(lightBg);
            await expect(control(page).locator('[data-theme-status]')).toHaveText('Theme: Dark');

            await page.reload();
            expect(await attr(page)).toBe('dark');
            await expect(button).toHaveAccessibleName('Theme: Dark');
            await expect(control(page).getByLabel('Dark', { exact: true })).toBeChecked();

            await pick(page, 'Light');
            await page.reload();
            expect(await attr(page)).toBe('light');
            expect(await bg(page)).toBe(lightBg);

            await pick(page, 'Match my device');
            await page.reload();
            expect(await attr(page)).toBeNull();
            expect(await stored(page)).toBe('system');
            await expect(button).toHaveAccessibleName('Theme: Match my device');
        });
    }

    test('Match my device follows the device while the page is open; a choice does not', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' });
        await page.goto('/');
        const light = await bg(page);
        await page.emulateMedia({ colorScheme: 'dark' });
        await expect.poll(() => bg(page)).not.toBe(light);
        const dark = await bg(page);
        await page.emulateMedia({ colorScheme: 'light' });
        await expect.poll(() => bg(page)).toBe(light);

        await pick(page, 'Light');
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.waitForTimeout(200);
        expect(await bg(page)).toBe(light);
        expect(dark).not.toBe(light);
    });

    test('a new visitor with a dark device gets dark on first paint, with no wrong flash', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.addInitScript(() => {
            document.addEventListener('DOMContentLoaded', () => (window.__bgAtParse = getComputedStyle(document.body).backgroundColor), { once: true });
        });
        await page.goto('/');
        expect(await page.evaluate(() => window.__bgAtParse)).toBe(await bg(page));
    });

    test('an old saved light or dark choice still applies; junk means system', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' });
        await page.goto('/');
        await page.evaluate(() => localStorage.setItem('lg-theme', 'dark'));
        await page.reload();
        expect(await attr(page)).toBe('dark');
        await page.evaluate(() => localStorage.setItem('lg-theme', 'purple'));
        await page.reload();
        expect(await attr(page)).toBeNull();
    });

    test('blocked storage: no errors, falls back to Match my device, the choice lasts for the page', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.addInitScript(() => {
            Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('blocked', 'SecurityError'); } });
        });
        await page.goto('/');
        expect(await attr(page)).toBeNull();
        await pick(page, 'Light');
        expect(await attr(page)).toBe('light');
        expect(errors).toEqual([]);
    });

    test('keyboard: Enter opens, arrows pick, Enter closes, Escape closes and returns focus; outside click closes', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' });
        await page.goto('/');
        const menu = control(page);
        const button = menu.locator('[data-theme-menu-button]');
        await button.focus();
        await page.keyboard.press('Enter');
        await expect(button).toHaveAttribute('aria-expanded', 'true');
        await expect(menu.getByLabel('Match my device', { exact: true })).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(menu.getByLabel('Dark', { exact: true })).toBeFocused();
        expect(await attr(page)).toBe('dark');
        await page.keyboard.press('Enter');
        await expect(button).toHaveAttribute('aria-expanded', 'false');
        await expect(button).toBeFocused();

        await page.keyboard.press('Space');
        await expect(button).toHaveAttribute('aria-expanded', 'true');
        await page.keyboard.press('Escape');
        await expect(button).toHaveAttribute('aria-expanded', 'false');
        await expect(button).toBeFocused();

        await button.click();
        await page.mouse.click(5, 400);
        await expect(button).toHaveAttribute('aria-expanded', 'false');
    });

    test('works at 320px wide in both themes: 44px targets, panel on screen', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 640 });
        for (const scheme of ['light', 'dark']) {
            await page.emulateMedia({ colorScheme: scheme });
            await page.goto('/');
            const menu = control(page);
            const button = menu.locator('[data-theme-menu-button]');
            await button.click();
            const panel = menu.locator('[data-theme-menu-panel]');
            const box = await panel.boundingBox();
            expect(box.x).toBeGreaterThanOrEqual(0);
            expect(box.x + box.width).toBeLessThanOrEqual(320);
            expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
            for (const label of await menu.locator('.theme-option').all()) {
                expect((await label.boundingBox()).height).toBeGreaterThanOrEqual(44);
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
        }
    });
});
