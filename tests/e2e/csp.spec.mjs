// The enforced Content-Security-Policy in a real browser (ADR 0050 addendum).
// Every spec fails on a blocked item through csp-guard.mjs; this one opens the
// pages and flows the others don't: each role's main pages, the two-step
// sign-in QR code, print and theme on a busy page, and (opt-in, with sandbox
// Stripe test keys in the shell) Stripe's embedded Checkout inside a sandbox.
// Run with `npm run test:e2e`.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';

const LOGINS = {
    employee: ['jordan.rivera@meridianpolicygroup.com', 'E2E_EMPLOYEE_PASSWORD', ['/explore', '/pay', '/pay?tab=to-go', '/wallet', '/employee', '/account', '/account/credits']],
    merchant: ['priya.natarajan@farragutgrind.com', 'E2E_MERCHANT_PASSWORD', ['/merchant', '/merchant/menu', '/account']],
    employer: ['alex.morgan@meridianpolicygroup.com', 'E2E_EMPLOYER_PASSWORD', ['/employer', '/employer/people', '/account']],
    bid: ['sam.taylor@goldentriangle.uselocalgoods.com', 'E2E_BID_PASSWORD', ['/bid-admin', '/bid-admin/home', '/bid-admin/impact', '/bid-admin/corrections', '/where-the-money-is']],
    platform: ['e2e.admin@example.com', 'E2E_PLATFORM_PASSWORD', ['/admin', '/admin/reviewers', '/admin/reconciliation', '/admin/accounts', '/account/two-step-sign-in', '/business-model']],
};

const PUBLIC_PAGES = ['/', '/login', '/faq', '/security', '/privacy', '/terms', '/projection', '/eval', '/eval/merchants', '/sandbox', '/no-such-page'];

async function logIn(page, email, passwordVariable) {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(process.env[passwordVariable]);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
    // Two memberships (choose-membership.spec): pick the first one.
    if (new URL(page.url()).pathname.startsWith('/choose')) {
        await page.getByRole('button').first().click();
        await page.waitForLoadState('load');
    }
}

/** Opens a page and checks our own scripts ran (the theme script marks <html class="js">). */
async function open(page, path) {
    await page.goto(path);
    await page.waitForLoadState('load');
    expect(await page.evaluate(() => document.documentElement.classList.contains('js')), `theme script ran on ${path}`).toBe(true);
}

test('public pages, the sign-in form and an error page', async ({ page }) => {
    for (const path of PUBLIC_PAGES) await open(page, path);
});

// Sign-in counts every try, per account and per IP address (FortifyServiceProvider): one
// sign-in per role here, then let the minute pass so the next spec's sign-ins aren't refused.
test.afterAll(async () => {
    await new Promise((resolve) => setTimeout(resolve, 61_000));
});

for (const [role, [email, passwordVariable, paths]] of Object.entries(LOGINS)) {
    test(`${role}: sign in and open the main pages`, async ({ page }) => {
        await logIn(page, email, passwordVariable);
        for (const path of paths) await open(page, path);

        if (role === 'employer') {
            // Theme and print on a busy page.
            for (const scheme of ['dark', 'light']) {
                await page.emulateMedia({ colorScheme: scheme });
                await open(page, '/employer');
            }
            await page.emulateMedia({ media: 'print' });
            await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
            await page.emulateMedia({ media: 'screen' });
        }
    });
}

test('sandbox: Stripe embedded Checkout loads its card form', async ({ page }) => {
    test.skip(!process.env.E2E_SANDBOX_STRIPE, 'Needs E2E_SANDBOX_STRIPE_SECRET and E2E_SANDBOX_STRIPE_PUBLISHABLE (sandbox Stripe test account) in the shell.');

    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: /Employer \(HR\)/ }).click();
    await page.waitForURL(/\/employer/);

    await page.locator('#purchase_amount').fill('100');
    await page.getByRole('button', { name: /Buy credits/ }).click();
    await page.waitForURL(/\/employer/);

    // Stripe.js loads, asks our server for the session and mounts Checkout's frame from checkout.stripe.com.
    const frame = page.locator('[data-embedded-checkout] iframe');
    await expect(frame.first()).toBeVisible({ timeout: 30_000 });
    expect(await frame.first().getAttribute('src')).toMatch(/^https:\/\/(checkout|js)\.stripe\.com\//);
    await expect(page.locator('[data-checkout-error]')).toBeHidden();

    // Fill the test card where Stripe's form allows it (its fields can change; the CSP check above is what matters).
    const checkout = page.frameLocator('[data-embedded-checkout] iframe').first();
    const card = checkout.locator('#cardNumber');
    // With several ways to pay, the card fields open from their own row.
    await checkout.getByTestId('card-accordion-item-button').dispatchEvent('click', {}, { timeout: 15_000 }).catch(() => {});
    if (await card.isVisible({ timeout: 10_000 }).catch(() => false)) {
        await checkout.locator('#email').fill('e2e.buyer@example.com').catch(() => {});
        await card.fill('4242424242424242');
        await checkout.locator('#cardExpiry').fill('12 / 34');
        await checkout.locator('#cardCvc').fill('123');
        await checkout.locator('#billingName').fill('Test Buyer').catch(() => {});
        await checkout.locator('#billingPostalCode').fill('20006').catch(() => {});
        await checkout.locator('button[type="submit"]').click();
        // A sandbox has no webhook: the page says it is confirming, or returns to the employer page.
        await page.waitForLoadState('load');
    }
});
