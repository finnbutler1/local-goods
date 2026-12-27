// One sign-in, two memberships (ADR 0047 step 5): the scratch platform admin
// login also runs the demo district (global-setup adds that membership).
// After sign-in "Choose where to go" appears; it works by keyboard; the
// Account menu's "Switch to …" moves between the two, on a phone width and
// in dark mode too. Run with `npm run test:e2e` (scratch SQLite only).
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const EMAIL = 'e2e.admin@example.com';   // global-setup's PLATFORM_ADMIN_EMAIL

test.skip(() => !process.env.E2E_TWO_MEMBERSHIPS, 'Needs the scratch SQLite run (global-setup adds the second membership).');

async function logIn(page) {
    await page.goto('/login');
    await page.locator('#email').fill(EMAIL);
    await page.locator('#password').fill(process.env.E2E_PLATFORM_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

test.describe('Choose where to go', () => {
    test('two memberships choose after sign-in, by keyboard', async ({ page }) => {
        await logIn(page);
        await expect(page).toHaveURL(/\/choose$/);
        await expect(page.getByRole('heading', { level: 1, name: 'Choose where to go' })).toBeVisible();
        await expect(page.getByText('Your sign-in belongs to more than one organization.')).toBeVisible();

        const choices = page.getByRole('list', { name: 'Your organizations' }).getByRole('button');
        await expect(choices).toHaveCount(2);

        // Keyboard only: Tab until the district's button has focus, then Enter.
        const district = choices.filter({ hasText: 'BID admin' });
        for (let i = 0; i < 20 && !(await district.evaluate((el) => el === document.activeElement)); i++) {
            await page.keyboard.press('Tab');
        }
        await expect(district).toBeFocused();
        await page.keyboard.press('Enter');

        await page.waitForURL(/\/bid-admin\/home$/);
        await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText('Now working as BID admin');
    });

    test('switch from the Account menu on a phone, in dark mode', async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: 'dark', hasTouch: true });
        const page = await context.newPage();
        await logIn(page);
        await page.getByRole('list', { name: 'Your organizations' }).getByRole('button').filter({ hasText: 'Platform admin' }).click();
        await page.waitForURL(/\/admin$/);

        // No horizontal scroll on /choose or the page it opens.
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

        await page.locator('#account-menu-button').click();
        const switchTo = page.getByRole('button', { name: /^Switch to .*\(BID admin\)$/ });
        await expect(switchTo).toBeVisible();
        await expect(page.getByRole('button', { name: /^Switch to .*\(Platform admin\)$/ })).toHaveCount(0);
        const box = await switchTo.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        await switchTo.click();

        await page.waitForURL(/\/bid-admin\/home$/);
        await page.locator('#account-menu-button').click();
        await expect(page.getByRole('button', { name: /^Switch to .*\(Platform admin\)$/ })).toBeVisible();

        // The platform pages now ask to switch instead of opening.
        await page.goto('/admin/accounts');
        await expect(page.getByRole('heading', { level: 1, name: 'Switch to open this page' })).toBeVisible();
        await context.close();
    });
});
