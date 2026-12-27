// Required two-step sign-in in a real browser, on a phone (ADR 0056): a staff login without it goes
// from its password to the setup page and nowhere else, adds a phone, sees its recovery codes once,
// and later moves to a new phone. Run with `npm run test:e2e` (scratch SQLite only).
import { test, expect } from './csp-guard.mjs';
import { appCode } from './two-step.mjs';

test.skip(() => !process.env.E2E_NEW_STAFF_PASSWORD, 'Needs the scratch SQLite run (global-setup adds the login).');

async function fits(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
}

async function addPhone(page) {
    await page.getByRole('button', { name: 'Start setup' }).click();
    await expect(page.getByRole('img', { name: /QR code/ })).toBeVisible();
    await fits(page);
    const key = await page.locator('p:text-is("Setup key") + p').innerText();
    await page.locator('#code').fill(appCode(key));
    await page.getByRole('button', { name: 'Turn on two-step sign-in' }).click();
    await expect(page.getByRole('heading', { name: 'Your recovery codes' })).toBeVisible();
    await fits(page);
    const codes = await page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem').allInnerTexts();
    expect(codes).toHaveLength(8);

    return codes;
}

test('new staff set it up before anything else opens, then move to a new phone', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 720 });
    await page.goto('/login');
    await page.locator('#email').fill('e2e.new.hr@example.com');
    await page.locator('#password').fill(process.env.E2E_NEW_STAFF_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL(/\/account\/two-step-sign-in$/);
    await expect(page.getByRole('heading', { level: 1, name: 'Set up two-step sign-in' })).toBeVisible();
    await fits(page);

    await page.goto('/employer');
    await expect(page).toHaveURL(/\/account\/two-step-sign-in$/);

    const codes = await addPhone(page);
    await page.getByRole('link', { name: 'I have saved these codes' }).click();
    await page.waitForURL(/\/employer$/);

    // Shown once only.
    await page.goto('/account/two-step-sign-in');
    await expect(page.getByRole('heading', { name: 'Your recovery codes' })).toHaveCount(0);

    // New recovery codes: the password and one of the old codes, which then all stop working.
    await page.locator('#codes_password').fill(process.env.E2E_NEW_STAFF_PASSWORD);
    await page.locator('#codes_code').fill(codes[1].trim());
    await page.getByRole('button', { name: 'Get new recovery codes' }).click();
    await expect(page.getByRole('heading', { name: 'Your recovery codes' })).toBeVisible();
    const newer = await page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem').allInnerTexts();
    expect(newer.filter((c) => codes.includes(c))).toEqual([]);
    await fits(page);

    await page.locator('#move_password').fill(process.env.E2E_NEW_STAFF_PASSWORD);
    await page.locator('#move_code').fill(codes[0].trim());
    await page.getByRole('button', { name: 'Move to a new phone' }).click();
    await expect(page.locator('#move_code-error')).toContainText("That code didn't work.");
    await page.locator('#move_password').fill(process.env.E2E_NEW_STAFF_PASSWORD);
    await page.locator('#move_code').fill(newer[0].trim());
    await page.getByRole('button', { name: 'Move to a new phone' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Set up two-step sign-in' })).toBeVisible();
    expect(await addPhone(page)).not.toContain(newer[1]);
});
