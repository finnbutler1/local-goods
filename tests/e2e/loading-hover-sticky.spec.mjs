// Batch B part 3, in a real browser: loading skeleton (and its timeout), busy
// buttons, hover/focus on clickable cards, reduced motion, sticky table
// headers. Local only: `npm run test:e2e`. The Checkout cases serve a small
// fixture page (route-intercepted, nothing is written) that mirrors the
// markup in dashboards/employer.blade.php, with Stripe.js stubbed: the scratch
// app has no Stripe keys, so the real Checkout never shows here.
import { test, expect } from './csp-guard.mjs';
import { giveCode } from './two-step.mjs';
import { readFileSync } from 'node:fs';

const logins = {
    merchant: ['priya.natarajan@farragutgrind.com', () => process.env.E2E_MERCHANT_PASSWORD],
    bid: ['sam.taylor@goldentriangle.uselocalgoods.com', () => process.env.E2E_BID_PASSWORD],
};
const sessions = {};
async function logIn(page, who) {
    if (sessions[who]) {
        await page.context().addCookies(sessions[who].cookies);
        return;
    }
    const [email, password] = logins[who];
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password());
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await giveCode(page);
    sessions[who] = { cookies: (await page.context().storageState()).cookies };
}

const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const appJs = `/build/${manifest['resources/js/app.js'].file}`;
const appCss = `/build/${manifest['resources/css/app.css'].file}`;

const FIXTURE = '/e2e-checkout-fixture';
const STRIPE_JS = `
window.Stripe = () => ({
  createEmbeddedCheckoutPage: async ({ fetchClientSecret }) => {
    await fetchClientSecret();
    return { mount: (el) => el.insertAdjacentHTML('beforeend', '<div data-fake-card style="height:300px">Card form</div>'), destroy() {} };
  },
});`;

/** The Checkout area, as in dashboards/employer.blade.php, with a spy on every request that could start a Checkout. */
async function openCheckout(page, { secret, timeoutMs = 15000, sandbox = false }) {
    const seen = { secret: 0, tryAgain: 0, hosted: 0 };
    await page.route(`**${FIXTURE}`, (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Fixture</title>
<link rel="stylesheet" href="${appCss}"><script>document.documentElement.classList.add('js')</script></head><body class="bg-page text-ink">
<main class="p-6"><h1>Buy credits</h1>
<div class="mt-4 w-full min-w-0 overflow-hidden rounded-xl" data-embedded-checkout aria-label="Stripe payment form, test mode" role="region"
     data-stripe-key="pk_test_fake" data-secret-url="/e2e-checkout/secret" data-csrf="x" data-timeout-ms="${timeoutMs}">
  <div class="skeleton" aria-hidden="true" data-skeleton style="--skeleton-h: 22rem"><span class="skeleton-line"></span><span class="skeleton-line"></span><span class="skeleton-line"></span></div>
</div>
<div hidden tabindex="-1" role="alert" data-checkout-error><p data-checkout-error-text>Payment didn't start.</p>
  <button type="button" hidden data-checkout-reload>Reload the page</button>
  <form method="POST" action="/e2e-checkout/try-again"><button type="submit">Try again</button></form>
  ${sandbox ? '<form method="POST" action="/e2e-checkout/hosted" data-checkout-fallback><button type="submit">Open Stripe</button></form>' : ''}
</div>
<script src="https://js.stripe.com/endive/stripe.js"></script>
<script type="module" src="${appJs}"></script></main></body></html>`,
    }));
    await page.route('https://js.stripe.com/**', (route) => route.fulfill({ contentType: 'text/javascript', body: STRIPE_JS }));
    await page.route('**/e2e-checkout/secret', async (route) => {
        seen.secret += 1;
        await secret(route);
    });
    await page.route('**/e2e-checkout/try-again', (route) => { seen.tryAgain += 1; route.fulfill({ status: 200, body: 'again' }); });
    await page.route('**/e2e-checkout/hosted', (route) => { seen.hosted += 1; route.fulfill({ status: 200, body: 'hosted' }); });
    await page.goto(FIXTURE);
    return seen;
}

test.describe('loading skeleton', () => {
    test('shows a hidden-from-readers skeleton that reserves the height, then the form replaces it', async ({ page }) => {
        const seen = await openCheckout(page, {
            secret: async (route) => {
                await new Promise((r) => setTimeout(r, 1200));
                await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ client_secret: 'cs_fake' }) });
            },
        });
        const box = page.locator('[data-embedded-checkout]');
        const skeleton = page.locator('[data-skeleton]');
        await expect(skeleton).toBeVisible();
        await expect(skeleton).toHaveAttribute('aria-hidden', 'true');
        await expect(box).toHaveAttribute('aria-busy', 'true');
        expect((await skeleton.boundingBox()).height).toBeGreaterThanOrEqual(350);
        await expect(page.getByRole('status').filter({ hasText: 'Loading…' })).toHaveCount(1);

        await expect(page.locator('[data-fake-card]')).toBeVisible();
        await expect(skeleton).toHaveCount(0);
        await expect(box).not.toHaveAttribute('aria-busy', 'true');
        await expect(page.getByRole('status').filter({ hasText: 'Loading…' })).toHaveCount(0);
        expect(seen.secret).toBe(1);
    });

    test('when the load is blocked it says so, never loops, and never starts a second Checkout by itself', async ({ page }) => {
        const seen = await openCheckout(page, { timeoutMs: 1500, sandbox: true, secret: async () => { /* never answered */ } });
        await expect(page.locator('[data-skeleton]')).toBeVisible();

        const error = page.locator('[data-checkout-error]');
        await expect(error).toBeVisible({ timeout: 5000 });
        await expect(error).toContainText('This is taking longer than usual. Reload the page.');
        await expect(page.locator('[data-skeleton]')).toHaveCount(0);
        await expect(page.locator('[data-checkout-reload]')).toBeVisible();
        await expect(page.locator('[data-embedded-checkout]')).not.toHaveAttribute('aria-busy', 'true');

        // Wait well past the timeout: still one request to start a session, no "Try again", no hosted page.
        await page.waitForTimeout(2500);
        expect(seen).toEqual({ secret: 1, tryAgain: 0, hosted: 0 });
        expect(new URL(page.url()).pathname).toBe(FIXTURE);
    });

    test('a late answer after the timeout does not put a form under the message', async ({ page }) => {
        const seen = await openCheckout(page, {
            timeoutMs: 800,
            secret: async (route) => {
                await new Promise((r) => setTimeout(r, 2000));
                await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ client_secret: 'cs_late' }) }).catch(() => {});
            },
        });
        await expect(page.locator('[data-checkout-error]')).toBeVisible({ timeout: 5000 });
        await page.waitForTimeout(2500);
        await expect(page.locator('[data-fake-card]')).toHaveCount(0);
        expect(seen.secret).toBe(1);
    });

    test('reduced motion: static grey; motion allowed: a sweep', async ({ page }) => {
        await openCheckout(page, { secret: async () => { /* hold */ } });
        const line = page.locator('.skeleton-line').first();
        await page.emulateMedia({ reducedMotion: 'reduce' });
        expect(await line.evaluate((el) => getComputedStyle(el).animationName)).toBe('none');
        await page.emulateMedia({ reducedMotion: 'no-preference' });
        expect(await line.evaluate((el) => getComputedStyle(el).animationName)).toBe('skeleton-sweep');
    });

    test('the skeleton is not printed', async ({ page }) => {
        await openCheckout(page, { secret: async () => { /* hold */ } });
        await page.emulateMedia({ media: 'print' });
        await expect(page.locator('[data-skeleton]')).toBeHidden();
    });
});

test.describe('busy button', () => {
    test('a slow server action shows busy and cannot be sent twice', async ({ page }) => {
        await logIn(page, 'bid');
        let posts = 0;
        await page.route('**/bid-admin/collusion-example', async (route) => {
            posts += 1;
            await new Promise((r) => setTimeout(r, 1500));
            await route.fulfill({ status: 302, headers: { location: '/bid-admin' } });
        });
        await page.goto('/bid-admin');
        // Press it and read the page in the same breath: Playwright's own click() and
        // expect() wait for the slow navigation and would look at the next page.
        const state = await page.evaluate(async () => {
            const form = document.querySelector('form[data-busy^="Asking the AI"]');
            const button = form.querySelector('button');
            button.click();
            const afterPress = {
                form: form.getAttribute('aria-busy'),
                button: button.getAttribute('aria-busy'),
                disabledLooking: button.getAttribute('aria-disabled'),
                text: button.textContent.trim(),
            };
            await new Promise((r) => setTimeout(r, 50));
            const disabledForReal = button.disabled;
            // Two more ways to send it again: the Enter key's requestSubmit and another click.
            form.requestSubmit();
            button.click();
            return { ...afterPress, disabledForReal };
        });
        expect(state).toEqual({
            form: 'true', button: 'true', disabledLooking: 'true', text: 'Asking the AI… this can take a few seconds', disabledForReal: true,
        });
        await page.waitForTimeout(2000);
        expect(posts).toBe(1);
    });
});

test.describe('hover and focus on clickable cards', () => {
    test('a clickable row reacts to hover and keyboard focus; a static card does not', async ({ page }) => {
        await logIn(page, 'bid');
        await page.goto('/bid-admin/applications');
        const row = page.locator('tr.card-link').first();
        await expect(row).toBeVisible();
        const bg = () => row.evaluate((el) => getComputedStyle(el).backgroundColor);
        const before = await bg();
        expect(await row.evaluate((el) => getComputedStyle(el).cursor)).toBe('pointer');
        await row.hover();
        await page.waitForTimeout(300);
        expect(await bg()).not.toBe(before);

        // Keyboard: Tab until the row's link has focus; the whole row shows it.
        await page.mouse.move(0, 0);
        await page.waitForTimeout(300);
        const link = row.locator('a.stretched-link');
        for (let i = 0; i < 80; i++) {
            await page.keyboard.press('Tab');
            if (await link.evaluate((el) => el === document.activeElement)) break;
        }
        await expect(link).toBeFocused();
        await page.waitForTimeout(300);
        expect(await bg()).not.toBe(before);
        expect(await row.evaluate((el) => getComputedStyle(el).outlineWidth)).toBe('3px');
        // One real link, a whole-row click goes where the link goes.
        await expect(row.locator('a')).toHaveCount(1);

        // A static card (the BID admin's Fraud Review cards) never changes on hover.
        await page.goto('/bid-admin');
        const card = page.locator('main [class*="rounded-2xl"]:not(dialog)').filter({ visible: true }).first();
        if (await card.count()) {
            const was = await card.evaluate((el) => [getComputedStyle(el).backgroundColor, getComputedStyle(el).cursor]);
            await card.hover();
            await page.waitForTimeout(300);
            expect(await card.evaluate((el) => [getComputedStyle(el).backgroundColor, getComputedStyle(el).cursor])).toEqual(was);
            expect(was[1]).not.toBe('pointer');
        }
        await expect(page.locator('.card-link')).toHaveCount(0);
    });

    test('admin Home cards: hover tints, reduced motion keeps it instant, nothing moves', async ({ page }) => {
        await logIn(page, 'bid');
        await page.goto('/bid-admin/home');
        const card = page.locator('[data-home-card].card-link').first();
        // Where it sits on the page (not on the screen: hovering may scroll).
        const place = async () => card.evaluate((el) => { const r = el.getBoundingClientRect(); return [r.x, r.y + window.scrollY, r.width, r.height]; });
        const box = await place();
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await card.hover();
        await page.waitForTimeout(100);
        expect(await card.evaluate((el) => getComputedStyle(el).backgroundColor)).not.toBe('rgba(0, 0, 0, 0)');
        expect(await card.evaluate((el) => getComputedStyle(el).transform)).toBe('none');
        expect(await place()).toEqual(box);
        // Pressing is covered by :active; clicking the card body follows the one link.
        await Promise.all([page.waitForURL((u) => u.pathname !== '/bid-admin/home'), card.click({ position: { x: 20, y: 20 } })]);
    });

    test('dark theme: the row tint is a token, not a fixed colour', async ({ page }) => {
        await logIn(page, 'bid');
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.goto('/bid-admin/applications');
        const row = page.locator('tr.card-link').first();
        await row.hover();
        await page.waitForTimeout(300);
        const tint = await row.evaluate((el) => getComputedStyle(el).backgroundColor);
        const token = await page.evaluate(() => {
            const probe = document.createElement('i');
            probe.style.backgroundColor = 'var(--color-primary-tint)';
            document.body.append(probe);
            return getComputedStyle(probe).backgroundColor;
        });
        expect(tint).toBe(token);
    });
});

test.describe('sticky table headers', () => {
    test('desktop: the header row stays just below the top bar while a long table scrolls', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await logIn(page, 'merchant');
        await page.goto('/merchant');
        const more = page.getByRole('button', { name: /Show all/ }).first();
        if (await more.count()) await more.click();
        const region = page.locator('[role="region"][aria-label="Redemptions received"]');
        await expect(region).toHaveAttribute('data-sticky', '');
        const th = region.locator('thead th').first();
        await region.scrollIntoViewIfNeeded();
        const rows = await region.locator('tbody tr:visible').count();
        // Scroll so the table's last row is on screen: the header has to have followed.
        await region.locator('tbody tr:visible').last().scrollIntoViewIfNeeded();
        await page.waitForTimeout(200);
        const headerBottom = (await page.locator('header.sticky').boundingBox()).y + (await page.locator('header.sticky').boundingBox()).height;
        const thBox = await th.boundingBox();
        expect(rows).toBeGreaterThan(5);
        expect(Math.abs(thBox.y - headerBottom)).toBeLessThanOrEqual(1);
        expect(await th.evaluate((el) => getComputedStyle(el).position)).toBe('sticky');
        expect(await th.evaluate((el) => getComputedStyle(el).backgroundColor)).not.toBe('rgba(0, 0, 0, 0)');
        // The variable is the real bar height.
        const varPx = await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--app-header-h')) * parseFloat(getComputedStyle(document.documentElement).fontSize));
        expect(Math.abs(varPx - headerBottom)).toBeLessThanOrEqual(1);
    });

    test('phone: the stacked cards have no sticky header, and nothing is clipped sideways', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await logIn(page, 'merchant');
        await page.goto('/merchant');
        const region = page.locator('[role="region"][aria-label="Redemptions received"]');
        await expect(region).toBeVisible();
        const position = await region.locator('thead th').first().evaluate((el) => getComputedStyle(el).position);
        expect(position).not.toBe('sticky');
        expect(await region.evaluate((el) => getComputedStyle(el).overflowX)).not.toBe('clip');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    });

    test('a table wider than its box keeps its sideways scroll and its header sticks inside the box', async ({ page }) => {
        await page.setViewportSize({ width: 800, height: 700 });
        await page.goto('/eval');
        const region = page.locator('[role="region"][data-sticky]').first();
        await expect(region).toBeVisible();
        await region.scrollIntoViewIfNeeded();
        await expect(region).toHaveAttribute('data-overflows', '');
        expect(await region.evaluate((el) => getComputedStyle(el).overflowX)).toBe('auto');
        expect(await region.evaluate((el) => el.scrollWidth > el.clientWidth)).toBe(true);
        expect(await region.evaluate((el) => { el.scrollLeft = 120; return el.scrollLeft; })).toBeGreaterThan(0);
        expect(await region.locator('thead th').first().evaluate((el) => getComputedStyle(el).position)).toBe('sticky');
    });

    test('print: the header is not sticky', async ({ page }) => {
        await logIn(page, 'merchant');
        await page.goto('/merchant');
        await page.emulateMedia({ media: 'print' });
        const th = page.locator('[role="region"][data-sticky] thead th').first();
        expect(await th.evaluate((el) => getComputedStyle(el).position)).toBe('static');
    });
});
