// How long paying at a counter takes (ADR 0059), 20 times in a row, on the
// 10-second clock: wallet and counter page open, price known, until both
// screens show the result. A browser presses at once, so this is the app's own
// time; a person's reading and tapping, and the real AI's time, come on top.
// Opt-in: E2E_FAKE_AI_MS=0 npx playwright test checkout-timing
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { CAMERA, employeeOf, film, merchantOf } from './camera.mjs';
import { expect, test } from './csp-guard.mjs';

const RUNS = 20;
test.use({ launchOptions: { args: CAMERA } });
test.skip(process.env.E2E_FAKE_AI_MS === undefined, 'Set E2E_FAKE_AI_MS to run it.');

test('20 payments, scanned', async ({ browser }) => {
    test.setTimeout(170_000);
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await merchant.goto('/merchant/counter');
    const rows = [];
    for (let i = 0; i < RUNS; i++) {
        // Ten codes a minute is the limit for a person; this is faster.
        spawnSync('php', ['-r', "$d = new PDO('sqlite:'.$argv[1]); $d->exec('pragma busy_timeout = 5000'); $d->exec('delete from cache');", join(process.env.E2E_SCRATCH_DIR, 'db.sqlite')]);
        await employee.goto('/employee');

        let from = performance.now();
        await employee.locator('[data-pay-again] a').filter({ hasText: 'Farragut Grind' }).click();
        await employee.locator('#pay-amount').fill('1.00');
        await employee.getByRole('button', { name: 'Get pay code' }).click();
        await expect(employee.locator('[data-pay-code-qr]')).toBeVisible();
        const code = performance.now() - from;

        // Pointing the phone isn't timed: making the film takes the test's own time.
        await film(employee, employee.locator('[data-pay-code-qr]'));
        from = performance.now();
        await merchant.getByRole('button', { name: 'Scan code' }).click();
        await expect(merchant.locator('[data-pay-review]')).toBeVisible({ timeout: 10_000 });
        const scan = performance.now() - from;

        from = performance.now();
        await merchant.getByRole('button', { name: 'Confirm payment' }).click();
        const [shop, wallet] = await Promise.all([
            expect(merchant.locator('[data-pay-result="approved"]')).toBeVisible({ timeout: 20_000 }).then(() => performance.now() - from),
            expect(employee.locator('#confirmation-heading')).toHaveText('Approved', { timeout: 20_000 }).then(() => performance.now() - from),
        ]);
        rows.push({ code, scan, shop, wallet, total: code + scan + Math.max(shop, wallet) });
        await merchant.getByRole('button', { name: 'Next customer' }).click();
        await expect(merchant.getByRole('button', { name: 'Scan code' })).toBeVisible();
    }
    const show = (key) => {
        const all = rows.map((r) => r[key] / 1000).sort((a, b) => a - b);
        return `${key}: middle ${((all[9] + all[10]) / 2).toFixed(2)} s, 18 of 20 within ${all[17].toFixed(2)} s, slowest ${all.at(-1).toFixed(2)} s`;
    };
    console.log(`Stand-in AI: ${process.env.E2E_FAKE_AI_MS} ms\n${['code', 'scan', 'shop', 'wallet', 'total'].map(show).join('\n')}`);
    expect(rows).toHaveLength(RUNS);
});
