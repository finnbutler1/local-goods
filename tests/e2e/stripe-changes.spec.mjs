// Stripe Changes (ADR 0051) in a real browser, on a phone and a wide screen:
// nothing spills off the side, every button is big enough to tap, the "are
// you sure?" dialog says the exact amount and "Keep it" changes nothing, and
// the BID admin sees greyed-out buttons only. The csp-guard fails the test if
// the page needs anything the security policy blocks. The scratch app has no
// Stripe keys, so the missing money is put straight into its scratch SQLite
// database (synthetic), and Pay again and Record from Stripe, which need
// Stripe, are covered by StripeChangesPageTest.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';

const logins = {
    platform: [() => 'e2e.admin@example.com', () => process.env.E2E_PLATFORM_PASSWORD],
    bid: [() => 'sam.taylor@goldentriangle.uselocalgoods.com', () => process.env.E2E_BID_PASSWORD],
    employer: [() => 'alex.morgan@meridianpolicygroup.com', () => process.env.E2E_EMPLOYER_PASSWORD],
};
const PHONE = { width: 320, height: 720 };

async function logIn(page, who) {
    const [email, password] = logins[who];
    await page.goto('/login');
    await page.locator('#email').fill(email());
    await page.locator('#password').fill(password());
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
}

/** A $100.00 purchase paid through Stripe and refunded there, with $70.00 of its credits already given out. */
function seedMissingMoney() {
    const run = spawnSync('php', ['-r', `
        $db = new PDO('sqlite:'.$argv[1]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($db->query("select count(*) from stripe_changes")->fetchColumn() > 0) exit;
        $now = gmdate('Y-m-d H:i:s');
        $add = function (string $table, array $row) use ($db) {
            $db->prepare("insert into $table (".implode(',', array_keys($row)).") values (".implode(',', array_fill(0, count($row), '?')).")")->execute(array_values($row));
            return (int) $db->lastInsertId();
        };
        $employer = (int) $db->query("select id from employers order by id limit 1")->fetchColumn();
        $purchase = $add('credit_purchases', ['employer_id' => $employer, 'amount_cents' => 10000, 'reference' => 'LG-E2E-EXAMPLE', 'status' => 'paid', 'purchased_at' => $now, 'stripe_payment_intent_id' => 'pi_fake_e2e', 'stripe_charge_id' => 'ch_fake_e2e', 'created_at' => $now, 'updated_at' => $now]);
        $add('credit_ledger_entries', ['employer_id' => $employer, 'type' => 'purchase', 'amount_cents' => 10000, 'credit_purchase_id' => $purchase, 'description' => 'Synthetic', 'created_at' => $now]);
        $change = $add('stripe_changes', ['kind' => 'refund', 'stripe_id' => 're_fake_e2e_with_a_long_id_like_stripes', 'stripe_parent_id' => 'pi_fake_e2e', 'credit_purchase_id' => $purchase, 'amount_cents' => 10000, 'currency' => 'usd', 'status' => 'succeeded', 'state' => 'recorded', 'stripe_created_at' => $now, 'read_at_ms' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $movement = $add('stripe_movements', ['stripe_change_id' => $change, 'balance_transaction_id' => 'txn_fake_e2e', 'type' => 'refund', 'amount_cents' => -10000, 'occurred_at' => $now, 'recorded_via' => 'webhook', 'created_at' => $now]);
        $add('credit_ledger_entries', ['employer_id' => $employer, 'type' => 'stripe_credits_taken', 'amount_cents' => -3000, 'credit_purchase_id' => $purchase, 'stripe_movement_id' => $movement, 'description' => 'Synthetic', 'created_at' => $now]);
    `, join(process.env.E2E_SCRATCH_DIR, 'db.sqlite')], { encoding: 'utf8' });
    expect(run.status, run.stderr + run.stdout).toBe(0);
}

async function fitsAndCanBeTapped(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    for (const button of await page.locator('main button:visible').all()) {
        expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
}

/** Payment Limits (ADR 0053), here because the platform admin is already logged in: the specs share ten sign-ins a minute. */
async function paymentLimits(page) {
    await page.setViewportSize(PHONE);
    await page.goto('/admin/payment-limits');
    await expect(page.getByRole('heading', { level: 1, name: 'Payment Limits' })).toBeVisible();
    await expect(page.locator('[data-current-limits]')).toContainText('$50.00');
    await fitsAndCanBeTapped(page);
    await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, 'payment-limits-phone.png'), fullPage: true });

    const review = async (payment, daily) => {
        await page.getByLabel('One payment, in dollars').fill(payment);
        await page.getByLabel('One employee in 24 hours, in dollars').fill(daily);
        await page.getByLabel('Reason').fill('Example reason (synthetic).');
        await page.getByRole('button', { name: 'Review the change' }).click();
        await expect(page.getByRole('heading', { name: 'Check the change' })).toBeVisible();
    };
    const password = page.locator('#limits-password');

    // Raising: the password, wrong and then right.
    await review('60', '80');
    await fitsAndCanBeTapped(page);
    await page.getByLabel('Change the limits to').check();
    await password.fill('wrong-example');
    await page.getByRole('button', { name: 'Confirm the change' }).click();
    await expect(page.locator('#limits-password-error')).toContainText('Nothing was changed.');
    await expect(password).toHaveValue('');
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, 'payment-limits-wide.png'), fullPage: true });
    await page.getByLabel('Change the limits to').check();
    await password.fill(process.env.E2E_PLATFORM_PASSWORD);
    await page.getByRole('button', { name: 'Confirm the change' }).click();
    await expect(page.locator('[data-current-limits]')).toContainText('$60.00');

    // Lowering: no password.
    await review('50', '75');
    await expect(password).toHaveCount(0);
    await page.getByLabel('Change the limits to').check();
    await page.getByRole('button', { name: 'Confirm the change' }).click();
    await expect(page.locator('[data-current-limits]')).toContainText('$50.00');
    await expect(page.locator('[data-limit-change]')).toHaveCount(3);
}

test.beforeAll(() => {
    test.skip(!!process.env.E2E_MYSQL_DATABASE, 'Writes its example into the scratch SQLite file.');
    seedMissingMoney();
});

test('the BID admin sees the missing money on a phone but can press nothing', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await logIn(page, 'bid');
    await page.goto('/stripe-changes');
    await expect(page.getByRole('heading', { level: 1, name: 'Stripe Changes' })).toBeVisible();
    await expect(page.locator('[data-missing="7000"]')).toContainText('$70.00');
    for (const name of ['Collect', 'Cover']) await expect(page.getByRole('button', { name, exact: true })).toBeDisabled();
    await expect(page.locator('main form')).toHaveCount(0);
    await fitsAndCanBeTapped(page);
});

test('the employer reads why giving is paused, on a phone', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await logIn(page, 'employer');
    await page.goto('/employer');
    await expect(page.locator('[data-giving-paused]')).toContainText('$70.00');
    await expect(page.locator('[data-purchase-story]')).toContainText('$100.00 went back to the card');
    await expect(page.getByRole('button', { name: 'Give credits', exact: true })).toBeDisabled();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
});

test('the platform admin is asked first, "Keep it" changes nothing, and Collect takes exactly the amount shown', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await logIn(page, 'platform');
    // This scratch login has two memberships (choose-membership.spec).
    await page.getByRole('list', { name: 'Your organizations' }).getByRole('button').filter({ hasText: 'Platform admin' }).click();
    await page.waitForURL(/\/admin$/);
    await expect(page.locator('[data-home-card="money-check"]')).toContainText('Not run yet');
    await page.goto('/stripe-changes');
    await expect(page.getByText('Not fully checked').first()).toBeVisible();
    await fitsAndCanBeTapped(page);

    await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, 'stripe-changes-phone.png'), fullPage: true });
    const collect = page.getByRole('button', { name: 'Collect $70.00' }).first();
    await page.getByLabel(/^Reason/).fill('Example reason (synthetic).');
    await collect.click();
    const dialog = page.getByRole('dialog', { name: 'Collect $70.00?' });
    await expect(dialog).toContainText('no money moves in Stripe');
    await expect(dialog.getByRole('button', { name: 'Keep it' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(collect).toBeFocused();
    await expect(page.locator('[data-missing="7000"]')).toBeVisible();

    await page.setViewportSize({ width: 1280, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    await page.screenshot({ path: join(process.env.E2E_SCRATCH_DIR, 'stripe-changes-wide.png'), fullPage: true });
    await collect.click();
    // The password again (ADR 0056): needed, and a wrong one keeps the reason that was typed.
    const passwordBox = dialog.getByLabel('Your password', { exact: true });
    await dialog.getByRole('button', { name: 'Collect $70.00' }).click();
    await expect(dialog).toBeVisible();
    expect(await passwordBox.evaluate((el) => el.validity.valueMissing)).toBe(true);
    await passwordBox.fill('wrong-example');
    await passwordBox.press('Enter');
    await expect(page.getByRole('heading', { level: 1, name: 'Collect $70.00?' })).toBeVisible();
    await expect(page.getByText('That is not your current password. Nothing was changed.').first()).toBeVisible();
    await page.getByLabel('Your password', { exact: true }).fill(process.env.E2E_PLATFORM_PASSWORD);
    await page.getByRole('button', { name: 'Collect $70.00' }).click();
    await expect(page.getByText('$70.00 collected from the employer\'s unspent credits.').first()).toBeVisible();
    await expect(page.getByText('Nothing is missing.')).toBeVisible();
    await expect(page.getByText('“Example reason (synthetic).”')).toBeVisible();

    await paymentLimits(page);
});
