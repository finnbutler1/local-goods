// A form sent twice (ADR 0052), in a real browser: a public form comes back filled in when the
// browser has lost its cookies. The same form posted twice at once is in invitations.spec, which is
// already logged in: the specs together use all ten sign-ins a minute and sandboxes an hour. Run with `npm run test:e2e`.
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
