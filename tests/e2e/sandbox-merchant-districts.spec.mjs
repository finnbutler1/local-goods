// A new shop joins Larkspur Row in Try it yourself (ADR 0047 step 9): apply as a new shop in the
// sandbox's current district, approve it as Larkspur Row's BID admin (live at once in a sandbox),
// then the Larkspur Row employee sees it in the wallet, buys something there (the shop's first sale), and the Golden Triangle employee doesn't.
// Run with `npm run test:e2e` (scratch SQLite and sandbox folder only).
//
// The form looks the address up with DC's address service. Nothing may leave this machine, so
// the answers for a Larkspur Row address and a Golden Triangle one are put in the scratch sandbox
// template's address lookup cache first (the same rows a real lookup would store), and the app
// never calls DC. With no AI key, Merchant Eligibility Matching fails closed to "undetermined":
// the person still approves.
import { test, expect } from './csp-guard.mjs';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { join } from 'node:path';

const INSIDE = { typed: '1400 M St NW', matched: '1400 M STREET NW', lat: 38.9057, lng: -77.0322 };     // Larkspur Row
const OUTSIDE = { typed: '1700 K St NW', matched: '1700 K STREET NW', lat: 38.90217607, lng: -77.0398332 }; // Golden Triangle
const SHOP = 'Thistledown Teas';

function cacheTheAddressesInTheTemplates() {
    const folder = join(process.env.E2E_SCRATCH_DIR, 'sandboxes');
    const templates = readdirSync(folder).filter((f) => /^template-.*\.sqlite$/.test(f));
    expect(templates.length).toBeGreaterThan(0);
    const rows = [INSIDE, OUTSIDE].map(({ typed, matched, lat, lng }, i) => {
        const normalized = typed.trim().replace(/\s+/g, ' ').toUpperCase();
        const hash = createHash('sha256').update(normalized).digest('hex');
        return `INSERT OR REPLACE INTO address_lookups (origin, query_hash, query, status, matched_address, latitude, longitude, mar_address_id, source, looked_up_at)
            VALUES ('application', '${hash}', '${normalized}', 'found', '${matched}', ${lat}, ${lng}, ${240100 + i}, 'dc_mar', datetime('now'));`;
    }).join('\n');
    for (const t of templates) execFileSync('sqlite3', [join(folder, t), rows]);
}

const districtNav = (page) => page.getByRole('navigation', { name: 'Sandbox districts' });

async function chooseDistrict(page, name) {
    await districtNav(page).getByRole('button', { name: new RegExp(name) }).click();
    await page.waitForLoadState('load');
    await expect(districtNav(page).getByRole('button', { name: new RegExp(`${name}.*\\(current\\)`) })).toHaveAttribute('aria-pressed', 'true');
}

async function switchRole(page, label) {
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(label) }).click();
    await page.waitForLoadState('load');
}

async function fillShop(page, address) {
    await page.locator('#apply-business_name').fill(SHOP);
    await page.locator('#apply-address').fill(address);
    await page.locator('#apply-category').selectOption('cafe');
    await page.locator('#apply-same_name').check();
    await page.locator('#apply-location_count').fill('1');
    await page.locator('input[name="is_franchise"][value="0"]').check();
    await page.locator('input[name="outside_control"][value="0"]').check();
    await page.locator('input[name="dc_area_based"][value="1"]').check();
    await page.locator('#apply-statement').check();
    await page.locator('#apply-independence_answer').fill('One tea shop, owned by the two people who run it, no franchise.');
    await page.getByRole('button', { name: 'Send the application' }).click();
    await page.waitForLoadState('load');
}

test('a new shop joins Larkspur Row, goes live and makes its first sale and shows only in its wallet', async ({ page }) => {
    cacheTheAddressesInTheTemplates();

    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    await switchRole(page, 'BID admin');
    await chooseDistrict(page, 'Larkspur Row');

    // Larkspur Row's BID admin gets the Apply button too; no "joins Golden Triangle only" line.
    await page.goto('/bid-admin/applications');
    await expect(page.getByText(/new shops join/)).toHaveCount(0);
    await page.locator('[data-sandbox-apply]').click();
    await expect(page.getByText('asking to join the Larkspur Row BID')).toBeVisible();

    // A Golden Triangle address is outside Larkspur Row: refused, nothing saved.
    await fillShop(page, OUTSIDE.typed);
    await expect(page.locator('#apply-address-error')).toContainText('outside the district you chose');

    await fillShop(page, INSIDE.typed);
    await expect(page.locator('[data-sandbox-application-sent]')).toContainText(`Application sent for ${SHOP}.`);

    // Check and approve as Larkspur Row's BID admin: live at once in a sandbox.
    await page.getByRole('button', { name: 'Go as BID admin: Merchant Applications' }).click();
    await page.waitForURL(/\/bid-admin\/applications$/);
    await page.getByRole('link', { name: new RegExp(`Open ${SHOP}`) }).click();
    await page.getByRole('button', { name: 'Run the eligibility check' }).click();
    await page.waitForLoadState('load');
    // What a sandbox can't check says so, and never looks like a pass.
    await expect(page.locator('[data-not-checked-in-sandbox]')).toContainText('Not checked in the sandbox: the license and the email address.');
    for (const line of ['licence', 'licence_address', 'licence_name', 'email']) {
        await expect(page.locator(`[data-check="${line}"]`)).toContainText('Not checked in the sandbox');
        await expect(page.locator(`[data-check="${line}"]`)).toHaveAttribute('data-result', 'not_checked');
    }
    await expect(page.locator('[data-check="address"]')).toHaveAttribute('data-result', 'passed');
    for (const tick of ['licence', 'independence', 'duplicates', 'open']) {
        await page.locator(`#tick-${tick}`).check();
    }
    await page.locator('#decide-reason').fill('Independent, inside the district.');
    await page.getByRole('button', { name: 'Approve for the district' }).click();
    await page.waitForLoadState('load');
    await expect(page.getByText(`${SHOP} approved for the district and live in this sandbox.`).first()).toBeVisible();

    // Larkspur Row's employee can spend there; the Golden Triangle's can't see it.
    await switchRole(page, 'Employee');
    await page.goto('/employee');
    await expect(page.locator('#merchant_id option').filter({ hasText: SHOP })).toHaveCount(1);

    // The first sale. With no AI key the fraud check fails closed, so a person approves it, and the shop sees it.
    const option = page.locator('#merchant_id option').filter({ hasText: SHOP });
    await page.locator('#merchant_id').selectOption(await option.getAttribute('value'));
    await page.getByRole('button', { name: 'Show menu' }).click();
    await page.waitForLoadState('load');
    await page.locator('form[data-basket] input[name="amount"]').fill('4.25');
    await page.locator('form[data-basket]').getByRole('button', { name: 'Confirm redemption' }).click();
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText(`$4.25 at ${SHOP} held for a quick review`);
    await switchRole(page, 'BID admin');
    await page.goto('/bid-admin');
    const held = page.locator('[id^="redemption-"]').filter({ hasText: SHOP }).first();
    await held.locator('textarea[name="reason"]').fill('First sale, checked with the shop.');
    await held.getByRole('button', { name: /^Approve/ }).click();
    await page.waitForLoadState('load');
    await expect(page.locator('[data-toasts] [data-toast]').first()).toContainText(`Approved $4.25 at ${SHOP}`);
    await switchRole(page, 'Merchant');
    await page.goto('/merchant');
    await expect(page.locator('main')).toContainText(SHOP);
    await expect(page.locator('main')).toContainText('$4.25');

    await switchRole(page, 'Employee');
    await chooseDistrict(page, 'Golden Triangle');
    await page.goto('/employee');
    await expect(page.locator('#merchant_id option').filter({ hasText: SHOP })).toHaveCount(0);
    await expect(page.locator('#merchant_id option').filter({ hasText: 'Farragut Grind' })).toHaveCount(1);
});
