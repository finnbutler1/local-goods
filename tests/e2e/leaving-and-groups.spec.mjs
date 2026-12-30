// Leaving a job and groups (ADR 0061) in a fresh "Try it yourself": HR adds a
// group, moves someone into it, marks the sandbox's own employee as left (the
// dialog asks first), and that employee's wallet still opens and says so. The
// two HR pages and the wallet fit a phone, light and dark.
import { test, expect } from './csp-guard.mjs';
import { join } from 'node:path';

const role = (page, name) => page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name }).first();

async function fitsAPhone(page, name) {
    for (const colorScheme of ['light', 'dark']) {
        await page.setViewportSize({ width: 320, height: 700 });
        await page.emulateMedia({ colorScheme });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `${name} at 320px`).toBe(true);
        await page.waitForTimeout(400); // colors fade between themes
        await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, `${name}-phone-${colorScheme}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.emulateMedia({ colorScheme: 'light' });
}

test('a group, someone who left, and their wallet', async ({ page }) => {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    await role(page, /Employer/).click({ timeout: 10_000 });
    await page.waitForLoadState('load');

    await page.goto('/employer/people');
    await page.getByRole('link', { name: 'Groups: different monthly amounts' }).click();
    await page.locator('#group-name').fill('Night Shift');
    await page.locator('#group-monthly').fill('75');
    await page.getByRole('button', { name: 'Add the group' }).click();
    const added = page.locator('[data-group]').filter({ hasText: 'Night Shift' });
    await expect(added).toContainText('$75.00 a month · 0 people');
    await page.locator('#move-to').selectOption({ label: await page.locator('#move-to option', { hasText: 'Night Shift' }).innerText() });
    await page.locator('#move-people input[type=checkbox]').first().check();
    await page.getByRole('button', { name: 'Move them' }).click();
    await expect(added).toContainText('1 person');
    await fitsAPhone(page, 'groups');

    await page.goto('/employer/people');
    const row = page.locator('[data-roster-row]').first();
    await row.getByRole('button', { name: /They've left/ }).click();
    const dialog = page.getByRole('dialog', { name: /has|left/i }).last();
    await expect(dialog).toContainText('Credits you already gave them stay theirs to spend');
    await dialog.getByRole('button', { name: "They've left" }).click();
    await expect(row).toContainText('Left on ');
    await fitsAPhone(page, 'people');

    await role(page, /Employee/).click();
    await page.waitForLoadState('load');
    await page.goto('/employee');
    await expect(page.locator('[data-left-notice]')).toContainText('The credits here are still yours to spend');
    await fitsAPhone(page, 'wallet-left');

    await role(page, /Employer/).click();
    await page.waitForLoadState('load');
    await page.goto('/employer/people');
    await page.locator('[data-roster-row]').first().getByRole('button', { name: /They're back/ }).click();
    await expect(page.locator('[data-roster-row]').first()).toContainText("They've left");
});
