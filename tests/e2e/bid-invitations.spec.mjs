// District People in Try it yourself (ADR 0047 step 7): the BID admin invites a
// merchant's login and an employer's HR admin; each link is accepted in this same
// browser and lands on its dashboard; a revoked invite's link is "not valid".
// Run with `npm run test:e2e` (scratch SQLite and sandbox folder only).
import { test, expect } from '@playwright/test';

async function startSandbox(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
}

async function switchRole(page, label) {
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(label) }).click();
    await page.waitForLoadState('load');
}

async function makeInvite(page, { kind, email }) {
    await page.goto('/bid-admin/people');
    await page.locator(kind === 'merchant' ? '#invite-kind-merchant' : '#invite-kind-employer').check();
    await page.locator('#invite-email').fill(email);
    await page.getByRole('button', { name: 'Make invite link' }).click();
    await expect(page.locator('[data-invite-send-yourself]')).toContainText('Send this link yourself.');
    return page.locator('#invite-link-made').inputValue();
}

async function accept(page, link, name) {
    await page.goto(link);
    await page.waitForURL(/\/invite\/accept$/);
    expect(page.url()).not.toContain('#');
    await page.locator('#invite-name').fill(name);
    await page.getByRole('button', { name: /Accept|Join|Create/ }).click();
}

test('the BID admin invites a merchant login and an HR admin; a revoked link is not valid', async ({ page }) => {
    await startSandbox(page);
    await switchRole(page, 'BID admin');

    // A merchant login: the first shop offered.
    const shop = (await page.goto('/bid-admin/people'), (await page.locator('#invite-merchant option').first().innerText()).trim());
    const merchantLink = await makeInvite(page, { kind: 'merchant', email: 'shop.owner@sandbox.invalid' });
    expect(merchantLink).toMatch(/\/invite#\d+\.[A-Za-z0-9]{48}$/);
    await accept(page, merchantLink, 'Ola Owner');
    await page.waitForURL(/\/merchant$/);
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText('You now have access as Merchant');
    await expect(page.locator('main')).toContainText(shop);

    // An HR admin for the employer offered first.
    await switchRole(page, 'BID admin');
    const hrLink = await makeInvite(page, { kind: 'employer', email: 'hr.two@sandbox.invalid' });
    await accept(page, hrLink, 'Hana Two');
    await page.waitForURL(/\/employer$/);
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText('You now have access as Employer');

    // A third invite, revoked: its link is not valid.
    await switchRole(page, 'BID admin');
    const revoked = await makeInvite(page, { kind: 'employer', email: 'hr.three@sandbox.invalid' });
    const row = page.locator('[data-pending-invite]').filter({ hasText: 'hr.three@sandbox.invalid' });
    await row.getByRole('button', { name: 'Revoke' }).click();
    await page.locator('dialog[open]').getByRole('button', { name: 'Revoke invite' }).click();
    await expect(page.locator('[data-pending-invite]').filter({ hasText: 'hr.three@sandbox.invalid' })).toHaveCount(0);
    await page.goto(revoked);
    await expect(page.locator('[data-invite-not-valid]')).toContainText("This invite link isn't valid.");
});
