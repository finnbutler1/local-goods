// Employer self sign-up in Try it yourself (ADR 0047 step 8), with the public form switched off:
// sign up a new employer, approve it as the BID admin, set up the HR admin sign-in from the
// sandbox's status view in this same browser, accept the employer terms, then buy credits.
// Run with `npm run test:e2e` (scratch SQLite and sandbox folder only).
//
// The sign-up form checks the office address with DC's address service. Nothing may leave this
// machine, so the answer for 1700 K St NW is put in the scratch sandbox template's address
// lookup cache first (the same row a real lookup would store), and the app never calls DC.
import { test, expect } from '@playwright/test';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { join } from 'node:path';

const ADDRESS = '1700 K St NW';

function cacheTheAddressInTheTemplates() {
    const folder = join(process.env.E2E_SCRATCH_DIR, 'sandboxes');
    const templates = readdirSync(folder).filter((f) => /^template-.*\.sqlite$/.test(f));
    expect(templates.length).toBeGreaterThan(0);
    const normalized = ADDRESS.trim().replace(/\s+/g, ' ').toUpperCase();
    const hash = createHash('sha256').update(normalized).digest('hex');
    const sql = `INSERT OR REPLACE INTO address_lookups (origin, query_hash, query, status, matched_address, latitude, longitude, mar_address_id, source, looked_up_at)
        VALUES ('application', '${hash}', '${normalized}', 'found', '1700 K STREET NW', 38.90217607, -77.0398332, 240000, 'dc_mar', datetime('now'));`;
    for (const t of templates) execFileSync('sqlite3', [join(folder, t), sql]);
}

async function startSandbox(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
}

async function switchRole(page, label) {
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(label) }).click();
    await page.waitForLoadState('load');
}

test('a new employer signs up, is approved, sets up its sign-in, accepts the terms and buys credits', async ({ page }) => {
    cacheTheAddressInTheTemplates();

    // The public form is off.
    expect((await page.goto('/employers/apply')).status()).toBe(404);

    await startSandbox(page);
    await switchRole(page, 'BID admin');
    await page.goto('/bid-admin/employer-applications');
    await page.locator('[data-sandbox-employer-apply]').click();
    await expect(page.getByRole('heading', { level: 1, name: 'Sign Up as a New Employer' })).toBeVisible();

    await page.locator('#employer-organization_name').fill('Calloway & Finch LLP');
    await page.locator('#employer-office_address').fill(ADDRESS);
    await page.locator('#employer-headcount').fill('140');
    await page.locator('#employer-contact_name').fill('Jordan Ellis');
    await page.locator('#employer-contact_title').fill('HR Director');
    await expect(page.locator('[data-bid-sees]')).toContainText("participation figures");
    await page.locator('#employer-prototype').check();
    await page.locator('#employer-authority').check();
    await page.getByRole('button', { name: 'Send the application' }).click();
    await expect(page.locator('[data-step-sentence]')).toHaveText('Step 2 of 3: waiting for the district to review it.');

    // Approve it as the BID admin (the confirm dialog asks first).
    await page.getByRole('button', { name: 'Go as BID admin: Employer Applications' }).click();
    await page.waitForURL(/\/bid-admin\/employer-applications$/);
    await page.getByRole('link', { name: /Open Calloway & Finch LLP/ }).click();
    await page.locator('#approve-reason').fill('Office checked against the district.');
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.locator('dialog[open]').getByRole('button', { name: 'Approve and create the employer' }).click();
    await expect(page.locator('[data-new-invite-link]')).toBeVisible();
    await expect(page.locator('[data-decided]')).toContainText('Calloway & Finch LLP is created');

    // Back on the sandbox's status view: set up the sign-in in this browser.
    await page.goto('/sandbox/employers/apply');
    await page.locator('[data-set-up-sign-in]').click();
    await page.waitForURL(/\/invite\/accept$/);
    expect(page.url()).not.toContain('#');
    await page.locator('#invite-name').fill('Jordan Ellis');
    await page.getByRole('button', { name: /Accept|Join|Create/ }).click();
    await page.waitForURL(/\/employer$/);

    // Read-only until the terms are accepted.
    await expect(page.locator('[data-terms-step]')).toBeVisible();
    await expect(page.locator('#buy').getByRole('button', { name: /Buy credits/ })).toBeDisabled();
    await page.locator('#terms-full_name').fill('Jordan Ellis');
    await page.locator('#terms-job_title').fill('HR Director');
    await page.locator('#terms-authority').check();
    await page.getByRole('button', { name: 'Accept the employer terms' }).click();
    await page.waitForURL(/\/employer$/);
    await expect(page.locator('[data-terms-step]')).toHaveCount(0);
    await expect(page.locator('[data-terms-accepted]')).toContainText('accepted by Jordan Ellis, HR Director');

    // Buy credits (simulated in the scratch sandbox).
    await page.locator('#purchase_amount').fill('100');
    await page.getByRole('button', { name: /Buy credits/ }).click();
    await page.waitForURL(/\/employer/);
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText('$100.00');
});
