// Invite links (ADR 0047 step 6): a scratch HR admin (global-setup) adds someone to the
// roster, makes an employee invite and copies the link; a second browser accepts it and
// lands on the new employee's wallet. A revoked invite's link shows the plain "not valid"
// page. Run with `npm run test:e2e` (scratch SQLite only).
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

test.skip(() => !process.env.E2E_HR_PASSWORD, 'Needs the scratch SQLite run (global-setup adds the HR admin).');

async function logInAsHr(page) {
    await page.goto('/login');
    await page.locator('#email').fill('e2e.hr@example.com');
    await page.locator('#password').fill(process.env.E2E_HR_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

async function makeInvite(page, { role, email, rosterLabel }) {
    await page.goto('/employer/people');
    await page.locator('#invite-role').selectOption(role);
    await page.locator('#invite-email').fill(email);
    if (rosterLabel) await page.locator('#invite-employee').selectOption({ label: rosterLabel });
    else await page.locator('#invite-employee').selectOption('');
    await page.getByRole('button', { name: 'Make invite link' }).click();
    await expect(page.locator('[data-invite-send-yourself]')).toContainText('Send this link yourself. It works once, for this email, until');
    // Focusing the box selects the whole link (data-select-on-focus in app.js; no inline handler under the CSP).
    const box = page.locator('#invite-link-made');
    await box.focus();
    expect(await box.evaluate((el) => el.selectionStart === 0 && el.selectionEnd === el.value.length && el.value.length > 0)).toBe(true);
    return box.inputValue();
}

test('an employee invite is accepted in another browser; a revoked link is not valid', async ({ page, browser, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await logInAsHr(page);

    // Add someone to the roster; the page names them by initials and staff number only.
    await page.goto('/employer/people');
    await page.locator('#roster-name').fill('Rowan Testcase');
    await page.getByRole('button', { name: 'Add to roster' }).click();
    const added = page.locator('[data-roster-row]').filter({ hasText: 'R.T.' }).last();
    await expect(added).toBeVisible();
    const label = (await added.locator('[data-primary]').innerText()).trim();

    // The page's own roster form posted twice at the same moment adds one person (ADR 0052).
    const rows = await page.locator('[data-roster-row]').count();
    await page.evaluate(() => {
        const form = document.querySelector('form[action$="/employer/roster"]');
        const body = new FormData(form);
        body.set('display_name', 'Tobin Twicesent');
        return Promise.all([1, 2].map(() => fetch(form.action, { method: 'POST', body })));
    });
    await page.goto('/employer/people');
    expect(await page.locator('[data-roster-row]').count()).toBe(rows + 1);

    const link = await makeInvite(page, { role: 'employee', email: 'rowan.e2e@example.com', rosterLabel: label });
    expect(link).toMatch(/\/invite#\d+\.[A-Za-z0-9]{48}$/);
    await page.getByRole('button', { name: /Copy invite link/ }).click();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(link);

    // A second browser (no shared cookies) opens the link and makes the account.
    const other = await browser.newContext();
    const invitee = await other.newPage();
    await invitee.goto(link);
    await invitee.waitForURL(/\/invite\/accept$/);
    expect(invitee.url()).not.toContain('#');
    await invitee.locator('#invite-name').fill('Rowan Testcase');
    await invitee.locator('#invite-email').fill('rowan.e2e@example.com');
    await invitee.locator('#invite-password').fill('e2e-a-long-made-up-password');
    await invitee.locator('#invite-password-confirmation').fill('e2e-a-long-made-up-password');
    await invitee.getByRole('button', { name: 'Create my account' }).click();
    await invitee.waitForURL(/\/employee$/);
    await expect(invitee.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(invitee.locator('[data-toasts] [data-toast]').first()).toContainText('You now have access as Employee');

    // The same link a second time: used.
    const third = await (await browser.newContext()).newPage();
    await third.goto(link);
    await expect(third.locator('[data-invite-not-valid]')).toContainText("This invite link isn't valid.");

    // An HR admin invite, revoked: its link is not valid either.
    const revokedLink = await makeInvite(page, { role: 'employer_admin', email: 'second.hr.e2e@example.com' });
    const row = page.locator('[data-pending-invite]').filter({ hasText: 'second.hr.e2e@example.com' });
    await row.getByRole('button', { name: 'Revoke' }).click();
    await page.locator('dialog[open]').getByRole('button', { name: 'Revoke invite' }).click();
    await expect(page.locator('[data-pending-invite]').filter({ hasText: 'second.hr.e2e@example.com' })).toHaveCount(0);
    const fourth = await (await browser.newContext()).newPage();
    await fourth.goto(revokedLink);
    await expect(fourth.locator('[data-invite-not-valid]')).toContainText("This invite link isn't valid.");
    await other.close();
});
