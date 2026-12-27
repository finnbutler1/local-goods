// Old logins end on the server (ADR 0049), in a real browser: cookies copied before logging out,
// changing the password or "Log out of all other devices" no longer work. Changing role in one
// sandbox tab while another tab's sale pop-up keeps polling doesn't end the sandbox's session.
// Run with `npm run test:e2e`.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const ADMIN = 'e2e.admin@example.com';
const HR = 'e2e.hr@example.com';

async function logIn(browser, email, password) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
    return { context, page };
}

/** Another browser holding these cookies: does Your account open, or does it ask for a login? */
async function opensAccount(browser, cookies) {
    const context = await browser.newContext();
    await context.addCookies(cookies);
    const page = await context.newPage();
    await page.goto('/account');
    const open = new URL(page.url()).pathname === '/account';
    await context.close();
    return open;
}

test('a cookie copied before logging out no longer works', async ({ browser }) => {
    const { context, page } = await logIn(browser, ADMIN, process.env.E2E_PLATFORM_PASSWORD);
    const copied = await context.cookies();
    expect(copied.some((c) => c.name.endsWith('-session') && c.httpOnly && c.sameSite === 'Lax')).toBe(true);
    expect(await opensAccount(browser, copied)).toBe(true);

    await page.evaluate(() => document.querySelector('form[action$="/logout"]').requestSubmit());
    await page.waitForURL((url) => url.pathname === '/' || url.pathname === '/login');

    expect(await opensAccount(browser, copied)).toBe(false);
    await context.close();
});

test('logging out of all other devices ends them and any copied cookie, and keeps this one', async ({ browser }) => {
    const here = await logIn(browser, ADMIN, process.env.E2E_PLATFORM_PASSWORD);
    const there = await logIn(browser, ADMIN, process.env.E2E_PLATFORM_PASSWORD);
    const copied = await here.context.cookies();

    await here.page.goto('/account');
    await here.page.locator('#other_devices_password').fill('not-the-password');
    await here.page.getByRole('button', { name: 'Log out of all other devices' }).click();
    await expect(here.page.locator('#other_devices_password-error')).toContainText('That is not your current password.');

    await here.page.locator('#other_devices_password').fill(process.env.E2E_PLATFORM_PASSWORD);
    await here.page.getByRole('button', { name: 'Log out of all other devices' }).click();
    await expect(here.page.locator('[data-toasts] [data-toast]').first()).toContainText('You are still logged in here.');

    await here.page.reload();
    expect(new URL(here.page.url()).pathname).toBe('/account');
    await there.page.goto('/account');
    expect(new URL(there.page.url()).pathname).toBe('/login');
    expect(await opensAccount(browser, copied)).toBe(false);
    await here.context.close();
    await there.context.close();
});

test('changing the password ends the other logins', async ({ browser }) => {
    test.skip(!process.env.E2E_HR_PASSWORD, 'Needs the scratch SQLite run (global-setup adds the HR admin).');
    const first = process.env.E2E_HR_PASSWORD;
    const second = 'e2e-another-made-up-password';
    const here = await logIn(browser, HR, first);
    const there = await logIn(browser, HR, first);
    const copied = await here.context.cookies();

    const change = async (from, to) => {
        await here.page.goto('/account');
        await here.page.locator('#current_password').fill(from);
        await here.page.locator('#password').fill(to);
        await here.page.locator('#password_confirmation').fill(to);
        await here.page.getByRole('button', { name: 'Change password' }).click();
        await expect(here.page.locator('[data-toasts] [data-toast]').first()).toContainText('Your password was changed.');
    };
    await change(first, second);

    await there.page.goto('/account');
    expect(new URL(there.page.url()).pathname).toBe('/login');
    expect(await opensAccount(browser, copied)).toBe(false);

    await change(second, first);   // as the other specs expect
    await here.context.close();
    await there.context.close();
});

test('switching role while another tab polls for sales keeps the sandbox open', async ({ page, context }) => {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    const switchTo = (role) => page.evaluate((value) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.content ?? document.querySelector('input[name="_token"]').value;
        const form = Object.assign(document.createElement('form'), { method: 'POST', action: '/sandbox/role' });
        for (const [name, val] of Object.entries({ _token: token, role: value })) form.append(Object.assign(document.createElement('input'), { type: 'hidden', name, value: val }));
        document.body.append(form);
        form.submit();
    }, role);

    await switchTo('merchant');
    await page.waitForURL(/\/merchant/);
    const second = await context.newPage();
    let polls = 0;
    second.on('response', (r) => { if (r.url().includes('/merchant/orders/new')) polls++; });
    await second.goto('/merchant');
    await second.waitForResponse((r) => r.url().includes('/merchant/orders/new'), { timeout: 30_000 });

    for (const [role, path] of [['employee', /\/employee/], ['merchant', /\/merchant/], ['employer', /\/employer/], ['merchant', /\/merchant/]]) {
        await switchTo(role);
        await page.waitForURL(path);
        await page.waitForTimeout(3000);
    }
    await page.reload();
    expect(new URL(page.url()).pathname).toBe('/merchant');
    expect(polls).toBeGreaterThan(0);
});
