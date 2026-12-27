// Back to top and the FAQ, at 390x844. The button shows after about 1.5 screens
// of scrolling, moves focus to <main> (not only the scroll), never sits on the
// tab bar, the Feedback button or a toast, is gone in print and while a phone
// menu sheet is open. FAQ questions open with Enter and Space. Local only:
// `npm run test:e2e` (build first: `npm run build`).
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const employee = ['jordan.rivera@meridianpolicygroup.com', () => process.env.E2E_EMPLOYEE_PASSWORD];

async function logInAsEmployee(page) {
    await page.goto('/login');
    await page.locator('#email').fill(employee[0]);
    await page.locator('#password').fill(employee[1]());
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

const tall = (page) => page.evaluate(() => (document.body.style.minHeight = '4000px'));
const scrollTo = async (page, y) => {
    await page.evaluate((top) => window.scrollTo({ top, behavior: 'instant' }), y);
    await page.waitForTimeout(150);
};
const overlaps = (a, b) => a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height;

test.describe('back to top (phone)', () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
    });

    test('appears only after 1.5 screens, is named, 44px, and moves focus to the top', async ({ page }) => {
        await page.goto('/');
        await tall(page);
        const button = page.getByRole('link', { name: 'Back to top' });
        await expect(button).toBeHidden();

        await scrollTo(page, 600);
        await expect(button).toBeHidden();

        await scrollTo(page, 844 * 1.5 + 200);
        await expect(button).toBeVisible();
        const box = await button.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);

        await button.click();
        await expect.poll(() => page.evaluate(() => window.scrollY)).toBeLessThan(5);
        expect(await page.evaluate(() => document.activeElement?.id)).toBe('main');
        await expect(button).toBeHidden();
    });

    test('works from the keyboard', async ({ page }) => {
        await page.goto('/');
        await tall(page);
        await scrollTo(page, 2000);
        const button = page.getByRole('link', { name: 'Back to top' });
        await button.focus();
        await page.keyboard.press('Enter');
        await expect.poll(() => page.evaluate(() => window.scrollY)).toBeLessThan(5);
        expect(await page.evaluate(() => document.activeElement?.id)).toBe('main');
    });

    test('does not overlap the tab bar, the Feedback button or a toast, signed in', async ({ page }) => {
        await logInAsEmployee(page);
        await tall(page);
        await page.evaluate(() => window.LocalGoods.toast({ text: 'Pretend sale: 1x coffee' }));
        await scrollTo(page, 2000);
        const button = page.getByRole('link', { name: 'Back to top' });
        await expect(button).toBeVisible();
        const mine = await button.boundingBox();

        for (const selector of ['nav[aria-label="App"]', '[data-feedback-widget]', '[data-toasts] [role="status"], [data-toasts] > *']) {
            for (const other of await page.locator(selector).all()) {
                if (!(await other.isVisible())) continue;
                const box = await other.boundingBox();
                if (box && box.width > 0) expect(overlaps(mine, box), `overlaps ${selector}`).toBe(false);
            }
        }
        expect(mine.y + mine.height).toBeLessThanOrEqual(844);
    });

    test('is hidden in print', async ({ page }) => {
        await page.goto('/');
        await tall(page);
        await scrollTo(page, 2000);
        await expect(page.getByRole('link', { name: 'Back to top' })).toBeVisible();
        await page.emulateMedia({ media: 'print' });
        await expect(page.locator('[data-back-to-top]')).toBeHidden();
    });

    test('is hidden while a phone menu sheet is open and returns after it closes', async ({ page }) => {
        await page.goto('/');
        await tall(page);
        await scrollTo(page, 2000);
        const button = page.getByRole('link', { name: 'Back to top' });
        await expect(button).toBeVisible();

        await page.locator('#site-menu-button').click();
        await expect(page.getByRole('dialog', { name: 'Site menu' })).toBeVisible();
        await expect(button).toBeHidden();

        await page.keyboard.press('Escape');
        await expect(page.locator('[data-menu-backdrop]')).toHaveCount(0);
        await scrollTo(page, 2000);
        await expect(button).toBeVisible();
    });
});

test.describe('FAQ', () => {
    test('questions open and close with Enter and Space', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/faq');
        const first = page.locator('details > summary').first();
        const details = page.locator('details').first();

        await first.focus();
        await expect(details).not.toHaveAttribute('open', '');
        await page.keyboard.press('Enter');
        await expect(details).toHaveAttribute('open', '');
        await page.keyboard.press('Enter');
        await expect(details).not.toHaveAttribute('open', '');
        await page.keyboard.press('Space');
        await expect(details).toHaveAttribute('open', '');
    });
});
