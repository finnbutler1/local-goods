// A shop applies on a phone (ADR 0058): the form keeps the answers after a mistake, the private link
// opens the status page, an answer is corrected, and the BID admin decides with the checklist.
// Run with `npm run test:e2e` (scratch SQLite only). DC is never called: the address is put in the
// scratch lookup cache first, and the shop says it doesn't have its license number with it.
import { test, expect } from './csp-guard.mjs';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { giveCode } from './two-step.mjs';

const ADDRESS = '1700 K St NW';

function cacheTheAddress() {
    test.skip(Boolean(process.env.E2E_MYSQL_DATABASE), 'This case writes the lookup cache into the scratch SQLite file.');
    const query = ADDRESS.toUpperCase();
    const hash = createHash('sha256').update(query).digest('hex');
    execFileSync('sqlite3', [join(process.env.E2E_SCRATCH_DIR, 'db.sqlite'), `INSERT OR REPLACE INTO address_lookups (origin, query_hash, query, status, matched_address, latitude, longitude, mar_address_id, source, looked_up_at)
        VALUES ('application', '${hash}', '${query}', 'found', '1700 K STREET NW', 38.90217607, -77.0398332, 240200, 'dc_mar', datetime('now'));`]);
}

const noSidewaysScroll = async (page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

test.use({ actionTimeout: 10_000, navigationTimeout: 15_000 });

test('a shop applies on a phone, corrects an answer, and the BID decides with the checklist', async ({ page, browser }) => {
    cacheTheAddress();
    await page.setViewportSize({ width: 360, height: 740 });
    await page.goto('/apply');
    await noSidewaysScroll(page);

    await page.getByLabel('Trading name', { exact: true }).fill('Juniper Books');
    await page.getByText('Same as the trading name').click();
    await page.getByText("I don't have it with me").click();
    await page.getByLabel('Shop address in DC').fill(ADDRESS);
    await page.getByLabel('Category').selectOption('retail');
    await page.getByLabel('Your name').fill('Robin Example');
    await page.getByRole('group', { name: 'Your role' }).getByText('Owner').click();
    await page.getByLabel('Business email').fill('juniper@example.com');
    await page.getByLabel('Business phone').fill('555-0134');   // no area code
    await page.getByLabel('How many locations are there?').fill('6');
    for (const [question, answer] of [[/franchise\?/, 'No'], [/part of a chain/, 'No'], [/based in the DC area/, 'Yes']]) {
        await page.getByRole('group', { name: question }).getByText(answer, { exact: true }).click();
    }
    await page.getByText('I may act for this business, and these answers are true.').click();
    await page.locator('input[name="prototype"]').check();

    // Every row you tap is at least 44px tall.
    const small = await page.locator('form[action$="/apply"] label:has(input[type="radio"]), form[action$="/apply"] label:has(input[type="checkbox"])').evaluateAll((rows) => rows.filter((r) => r.getBoundingClientRect().height < 44).map((r) => r.innerText));
    expect(small).toEqual([]);

    await page.getByRole('button', { name: 'Send my application' }).click();
    await expect(page.locator('#apply-phone-error')).toContainText('area code');
    await expect(page.locator('#apply-business_name')).toHaveValue('Juniper Books');
    await expect(page.locator('#apply-applicant_role')).toBeChecked();
    await noSidewaysScroll(page);
    await expect(page.locator('#apply-statement')).not.toBeChecked();   // the changed answers are signed for again
    await page.getByLabel('Business phone').fill('202-555-0134');
    await page.getByText('I may act for this business, and these answers are true.').click();
    await page.getByRole('button', { name: 'Send my application' }).click();

    await page.getByRole('link', { name: 'Open my status page' }).click();
    await expect(page.locator('[data-next-step]')).toContainText('The BID');
    await noSidewaysScroll(page);
    await page.getByRole('link', { name: 'Correct them' }).click();
    await expect(page.locator('#apply-statement')).not.toBeChecked();
    await page.getByLabel('How many locations are there?').fill('1');
    await page.getByText('I may act for this business, and these answers are true.').click();
    await page.getByRole('button', { name: 'Sign and send my answers' }).click();
    await expect(page.getByText('Answers corrected')).toBeVisible();

    // The BID admin, in another browser window.
    const desk = await (await browser.newContext()).newPage();
    await desk.goto('/login');
    await desk.locator('#email').fill('sam.taylor@goldentriangle.uselocalgoods.com');
    await desk.locator('#password').fill(process.env.E2E_BID_PASSWORD);
    await desk.getByRole('button', { name: 'Log in', exact: true }).click();
    await desk.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 15_000 });
    await giveCode(desk);
    await desk.goto('/bid-admin/applications');
    await desk.getByRole('link', { name: /Open Juniper Books/ }).click();
    await desk.getByRole('button', { name: 'Run the eligibility check' }).click();
    await expect(desk.locator('[data-check="licence"]')).toContainText('Not checked');
    await expect(desk.locator('[data-check="duplicates"]')).toContainText('Passed');
    for (const tick of ['licence', 'independence', 'duplicates', 'open']) await desk.locator(`#tick-${tick}`).check();
    await desk.locator('#decide-reason').fill('One shop, inside the district.');
    await desk.getByRole('button', { name: 'Approve for the district' }).click();
    await expect(desk.locator('#explain-licence-error')).toContainText('Say why you approve');
    await desk.locator('#explain-licence').fill('I saw the license on the wall.');
    await desk.locator('#explain-email').fill('I called the shop on its public number.');
    await desk.setViewportSize({ width: 360, height: 740 });
    await noSidewaysScroll(desk);
    await desk.getByRole('button', { name: 'Approve for the district' }).click();
    await expect(desk.getByText('Juniper Books approved for the district.').first()).toBeVisible();

    await page.reload();
    await expect(page.getByText('Step 4 of 5: approved.')).toBeVisible();
});

// Stripe is never called: the scratch file says this shop finished Stripe's setup and waits.
test('the platform admin compares a waiting shop and confirms it', async ({ page }) => {
    test.skip(Boolean(process.env.E2E_MYSQL_DATABASE), 'This case writes a waiting shop into the scratch SQLite file.');
    execFileSync('sqlite3', [join(process.env.E2E_SCRATCH_DIR, 'db.sqlite'), `
        INSERT INTO merchants (name, legal_name, licence_number, category, address, district_id, district_approved_at, latitude, longitude, is_demo, stripe_account_id, stripe_transfers_active, confirmation_needed_at, created_at, updated_at)
        SELECT 'Hazel Cards', 'Hazel Cards LLC', '400399990009', category, '1700 K St NW', district_id, datetime('now'), latitude, longitude, is_demo, 'acct_test_example_hazel', 1, datetime('now'), datetime('now'), datetime('now') FROM merchants ORDER BY id LIMIT 1;
        INSERT INTO merchant_status_changes (merchant_id, action, reason) SELECT id, 'waiting_for_check', 'Stripe can pay this new shop.' FROM merchants WHERE name = 'Hazel Cards';`]);
    await page.setViewportSize({ width: 360, height: 740 });
    await page.goto('/login');
    await page.locator('#email').fill('e2e.admin@example.com');
    await page.locator('#password').fill(process.env.E2E_PLATFORM_PASSWORD);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 15_000 });
    await giveCode(page);
    await page.getByRole('button', { name: /Local Goods Platform admin/ }).click();
    await page.waitForURL((url) => url.pathname.startsWith('/admin'));

    await page.goto('/admin/shop-checks');
    await noSidewaysScroll(page);
    await page.getByRole('link', { name: 'Check Hazel Cards' }).click();
    await expect(page.locator('[data-legal-name]')).toHaveText('Hazel Cards LLC');
    await expect(page.locator('[data-what-to-compare]')).toContainText('acct_test_example_hazel');
    await noSidewaysScroll(page);

    await page.locator('#tell-note').fill('Please send us your new license.');
    await page.getByRole('button', { name: 'Tell the shop' }).click();
    await expect(page.locator('[data-told]')).toContainText('Please send us your new license.');

    await page.locator('#compared').check();
    await page.locator('#confirm-reason').fill('The owner read out the same legal name.');
    if (process.env.E2E_SHOTS) await page.screenshot({ path: join(process.env.E2E_SHOTS, 'shop-check.png'), fullPage: true });
    await page.getByRole('button', { name: 'Confirm and go live' }).first().click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('input[type="password"]').fill(process.env.E2E_PLATFORM_PASSWORD);
    await dialog.getByRole('button', { name: 'Confirm and go live' }).click();
    await expect(page.getByText('Confirmed and live')).toBeVisible();
    await expect(page.locator('[data-status-change]')).toHaveCount(3);
});
