// A form sent twice (ADR 0052), in a real browser: the page's own form posted twice at the same
// moment makes one record, and a public form comes back filled in when the browser has lost its
// cookies. Run with `npm run test:e2e`.
import { test, expect } from './csp-guard.mjs';

const typed = { name: 'Riley Example', email: 'riley@example.com', message: 'Could we try Local Goods at our office?' };

async function fillContact(page) {
    await page.goto('/contact');
    await page.locator('#contact-name').fill(typed.name);
    await page.locator('#contact-email').fill(typed.email);
    await page.locator('#contact-sender_type').selectOption('employer');
    await page.locator('#contact-message').fill(typed.message);
    await page.waitForTimeout(3200);   // faster than this looks like a bot
}

test('the contact form comes back filled in when the cookies are gone, and then works', async ({ page, context }) => {
    await fillContact(page);
    await context.clearCookies();
    await page.getByRole('button', { name: 'Send message' }).click();

    await expect(page.locator('[data-error-summary]')).toContainText('Nothing was sent. This page was open too long, or your browser blocks cookies.');
    await expect(page.locator('#contact-name')).toHaveValue(typed.name);
    await expect(page.locator('#contact-message')).toHaveValue(typed.message);
    await expect(page.locator('#contact-sender_type')).toHaveValue('employer');

    await page.getByRole('button', { name: 'Send message' }).click();
    await expect(page.locator('[data-contact-sent]')).toBeVisible();
});

test('a browser that always loses its cookies is told so', async ({ page, context }) => {
    await fillContact(page);
    for (const says of ['your browser blocks cookies', 'Your browser blocks cookies, and this form needs one.']) {
        await context.clearCookies();
        await page.getByRole('button', { name: 'Send message' }).click();
        await expect(page.locator('[data-error-summary]')).toContainText(says);
        await expect(page.locator('#contact-message')).toHaveValue(typed.message);
    }
});

test('the roster form posted twice at once adds one person', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill('e2e.hr@example.com');
    await page.locator('#password').fill(process.env.E2E_HR_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/employer/people');
    const before = await page.locator('[data-roster-row]').count();

    const landed = await page.evaluate(async () => {
        const form = document.querySelector('form[action$="/employer/roster"]');
        const body = new FormData(form);
        body.set('display_name', 'Wren Twicesent');
        const send = () => fetch(form.action, { method: 'POST', body }).then((r) => new URL(r.url).pathname);
        return Promise.all([send(), send()]);
    });
    expect(landed.some((path) => path === '/employer/people')).toBe(true);

    await page.goto('/employer/people');
    expect(await page.locator('[data-roster-row]').count()).toBe(before + 1);
});
