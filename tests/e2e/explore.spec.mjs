// Explore and the shop pages in a real browser (ADR 0066): the search is never
// sent, Back returns to the same place, and every old link still works, also
// for someone who has to sign in first.
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { expect, test } from './csp-guard.mjs';
import { openShop } from './shops.mjs';

const phone = { width: 390, height: 844 };
test.use({ viewport: phone });

async function fillLogin(page) {
    // One account may sign in 5 times a minute; these tests need more (the scratch SQLite database only).
    if (!process.env.E2E_MYSQL_DATABASE) spawnSync('php', ['-r', "$d = new PDO('sqlite:'.$argv[1]); $d->exec('pragma busy_timeout = 5000'); $d->exec('delete from cache');", join(process.env.E2E_SCRATCH_DIR, 'db.sqlite')]);
    await page.locator('#email').fill('jordan.rivera@meridianpolicygroup.com');
    await page.locator('#password').fill(process.env.E2E_EMPLOYEE_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}
async function signIn(page) {
    await page.goto('/login');
    await fillLogin(page);
}
const shown = (page) => page.locator('[data-shop]:visible');
const shopId = async (page, name) => (await page.locator('[data-shop]').filter({ hasText: name }).first().getAttribute('id')).replace('merchant-', '');

test('searching and choosing a kind send nothing, store nothing and say how many', async ({ page, context }) => {
    await signIn(page);
    await expect(page).toHaveURL(/\/explore$/);
    await page.waitForLoadState('networkidle');
    const sent = [];
    page.on('request', (r) => sent.push(`${r.method()} ${r.url()} ${r.postData() ?? ''}`));
    const before = JSON.stringify(await context.storageState());

    const all = await shown(page).count();
    await page.getByLabel('Search shops').pressSequentially('grind');
    await expect(shown(page)).toHaveCount(1);
    await expect(page.locator('[data-shop-count]')).toHaveText('1 place matching your search');
    await expect(page.locator('[data-suggestions]')).toBeHidden();
    await page.getByLabel('Search shops').fill('no such shop at all');
    await expect(page.locator('[data-no-shops]')).toBeVisible();
    await page.getByRole('link', { name: 'Show all shops' }).click();
    await expect(shown(page)).toHaveCount(all);
    await expect(page.getByLabel('Search shops')).toBeFocused();
    await page.getByRole('list', { name: 'Filter by kind of business' }).getByRole('link', { name: 'Services' }).click();
    expect(await shown(page).count()).toBeLessThan(all);
    await page.waitForTimeout(500);

    expect(sent).toEqual([]);
    expect(new URL(page.url()).search + new URL(page.url()).hash).toBe('');
    expect(JSON.stringify(await context.storageState())).toBe(before);
});

test('Back from a shop, and its Explore link, return to the same search, kind and place', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 420 });
    await signIn(page);
    const chips = page.getByRole('list', { name: 'Filter by kind of business' });
    await chips.getByRole('link', { name: 'Food & drink' }).click();
    await page.getByLabel('Search shops').fill('st');
    const names = await shown(page).locator('h3').allInnerTexts();
    expect(names.length).toBeGreaterThan(0);

    for (const way of ['back', 'link']) {
        const last = shown(page).last();
        await last.getByRole('link').hover();   // scrolls it clear of the tab bar, as the click would
        await page.waitForTimeout(400);
        const y = await page.evaluate(() => window.scrollY);
        expect(y).toBeGreaterThan(100);
        await last.getByRole('link').click();
        await page.waitForURL(/\/shops\/\d+$/);   // and nothing left in the address
        way === 'back' ? await page.goBack() : await page.getByRole('link', { name: '‹ Explore' }).click();
        await page.waitForURL(/\/explore$/);
        await expect(page.getByLabel('Search shops')).toHaveValue('st');
        await expect(chips.locator('[aria-current=true]')).toHaveText('Food & drink');
        expect(await shown(page).locator('h3').allInnerTexts()).toEqual(names);
        await expect.poll(async () => Math.abs((await page.evaluate(() => window.scrollY)) - y)).toBeLessThan(5);
    }
});

test('a shop opened from somewhere else: its Explore link is a plain link', async ({ page }) => {
    await signIn(page);
    await openShop(page, 'Farragut Grind', 'in-person');
    await page.getByRole('link', { name: '‹ Explore' }).click();
    await expect(page).toHaveURL(/\/explore$/);
});

test('only the sign-in forms carry the part after # on: no other form is touched', async ({ page }) => {
    await signIn(page);
    await page.goto('/pay?tab=to-go#redeem');
    expect(await page.evaluate(() => [...document.forms].filter((form) => form.getAttribute('action')?.includes('#')).length)).toBe(0);
});

test('old links, signed in and signed out', async ({ page, browser }) => {
    test.skip(!!process.env.E2E_MYSQL_DATABASE, 'Signs in more often than the limit allows');
    test.setTimeout(150_000);
    await signIn(page);
    const shop = await shopId(page, 'Farragut Grind');
    const links = [
        ['/employee', /\/explore$/],
        ['/employee#history', /\/wallet#history$/],
        ['/employee#recent-heading', /\/wallet#recent-heading$/],
        ['/employee#decided-heading', /\/wallet#decided-heading$/],
        ['/employee?tab=in-person#pay', /\/pay\?tab=in-person#pay$/],
        ['/employee#redeem', /\/pay\?tab=to-go#redeem$/],
        [`/employee?merchant=${shop}#redeem`, new RegExp(`/shops/${shop}\\?pay=to-go`)],
        [`/employee?tab=in-person&pay_merchant=${shop}`, new RegExp(`/shops/${shop}\\?pay=in-person`)],
        ['/employee?history=1#history', /\/wallet\?history=1#history$/],
        ['/employee?all_recent=1', /\/wallet\?all_recent=1/],
        ['/wallet#browse', /\/explore#browse$/],
        [`/wallet?merchant=${shop}`, new RegExp(`/shops/${shop}\\?pay=to-go`)],
    ];
    const searches = [['/employee?q=grind', 'grind', 'All'], ['/employee?group=services', '', 'Services'], ['/employee?group=food&q=grind', 'grind', 'Food & drink']];
    const check = async (p, first) => {
        for (const [from, to] of links) {
            await p.goto('about:blank');
            await p.goto(from);
            if (first) await fillLogin(p);
            await expect(p, from).toHaveURL(to);
            await expect(p.getByRole('heading', { level: 1 }), from).toBeVisible();
            if (first) await p.context().clearCookies();
        }
        for (const [from, search, kind] of searches) {
            await p.goto('about:blank');
            await p.goto(from);
            if (first) await fillLogin(p);
            await expect(p, from).toHaveURL(/\/explore$/);
            await expect(p.getByLabel('Search shops')).toHaveValue(search);
            await expect(p.getByRole('list', { name: 'Filter by kind of business' }).locator('[aria-current=true]')).toHaveText(kind);
            if (first) await p.context().clearCookies();
        }
    };
    await check(page, false);
    const other = await (await browser.newContext({ viewport: phone })).newPage();
    await check(other, true);
});

test('from the keyboard alone: find a shop and get to its amount box', async ({ page }) => {
    await signIn(page);
    await page.getByLabel('Search shops').focus();
    await page.keyboard.type('grind');
    await expect(shown(page)).toHaveCount(1);
    for (let i = 0; i < 12; i++) {
        await page.keyboard.press('Tab');
        if (await page.evaluate(() => document.activeElement.closest('[data-shop]') !== null)) break;
    }
    await page.keyboard.press('Enter');
    await page.waitForURL(/\/shops\/\d+/);
    await page.getByRole('tab', { name: /Order to go/ }).focus();
    await page.keyboard.press('ArrowRight');
    await expect(page.getByRole('tab', { name: /Pay in person/ })).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('#panel-in-person')).toBeVisible();
});

test('without JavaScript: the whole list, the kinds as links, a shop and its forms', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false, viewport: phone })).newPage();
    await signIn(page);
    await expect(page.getByLabel('Search shops')).toBeHidden();
    const all = await shown(page).count();
    await page.getByRole('link', { name: 'Services', exact: true }).click();
    expect(await shown(page).count()).toBeLessThan(all);
    await page.getByRole('link', { name: 'All', exact: true }).click();
    await page.locator('[data-shop]').filter({ hasText: 'Farragut Grind' }).getByRole('link').click();
    await expect(page.getByRole('button', { name: 'Confirm redemption' })).toBeVisible();
    await page.getByRole('tab', { name: /Pay in person/ }).click();
    await expect(page.getByRole('button', { name: 'Get pay code' })).toBeVisible();
});

/** With a payment waiting and one decided: the search, every kind and the first shop sit above the tab bar. In the sandbox, measured from below its banner. */
async function shopsComeFirst(page, decided) {
    await page.goto('/explore');
    await page.evaluate(() => document.fonts.ready);
    const card = page.locator('[data-payments-in-short]');
    await expect(card.getByRole('link')).toHaveText([/^1 payment waiting · \$4\.25$/, decided]);
    const at = await page.evaluate(() => {
        const box = (e) => e.getBoundingClientRect();
        const banner = document.querySelector('[data-sandbox-bar]');
        const from = banner ? box(banner).bottom : 0;
        const tabs = [...document.querySelectorAll('nav[aria-label="App"]')].map((n) => box(n)).filter((r) => r.height > 0 && r.top > 400).at(-1);
        const shop = document.querySelector('[data-shop]:not([hidden])');
        return {
            room: tabs.top, wide: document.documentElement.scrollWidth - window.innerWidth,
            search: box(document.querySelector('[data-shop-search]')).bottom - from,
            kinds: Math.max(...[...document.querySelectorAll('[data-group]')].map((e) => box(e).bottom)) - from,
            shop: box(shop).bottom - from,
            beside: Math.abs(box(document.querySelector('[data-shop-count]')).top - box(document.querySelector('[data-explore-map] summary')).top),
            lines: [...document.querySelectorAll('[data-payments-in-short] a')].map((a) => { const range = document.createRange(); range.selectNodeContents(a); return new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size; }),
        };
    });
    expect(at.search).toBeLessThan(at.room);
    expect(at.kinds).toBeLessThan(at.room);
    expect(at.shop).toBeLessThanOrEqual(at.room);
    expect(at.wide).toBe(0);
    expect(at.beside).toBeLessThan(2);
    expect(at.lines).toEqual([1, 1]);
    for (const [line, heading] of [[0, 'Waiting for a person'], [1, 'Decided recently']]) {
        await page.goto('/explore');
        await card.getByRole('link').nth(line).click();
        await expect(page).toHaveURL(/\/wallet#(waiting|decided)-heading$/);
        await expect(page.getByRole('heading', { name: heading })).toBeInViewport();
    }
}
async function order(page, shop, amount) {
    const form = await openShop(page, shop, 'to-go');
    await form.locator('input[name=amount]').fill(amount);
    await page.getByRole('button', { name: 'Confirm redemption' }).click();
    await expect(page.locator('#confirmation-heading')).toBeVisible();
}

test('shops come first, with a payment waiting and one not approved', async ({ page, browser }) => {
    await signIn(page);
    await order(page, 'Farragut Grind', '6.50');
    const bid = await (await browser.newContext()).newPage();
    await bid.goto('/login');
    await bid.locator('#email').fill('sam.taylor@goldentriangle.uselocalgoods.com');
    await bid.locator('#password').fill(process.env.E2E_BID_PASSWORD);
    await bid.getByRole('button', { name: 'Log in' }).click();
    await bid.waitForURL((url) => !url.pathname.startsWith('/login'));
    await bid.goto('/bid-admin');
    const held = bid.locator('li[id^="redemption-"]').filter({ has: bid.getByRole('button', { name: 'Deny $6.50 at Farragut Grind' }) }).first();
    await held.locator('textarea[name=reason]').fill('An example, for this test.');
    await held.locator('input[name=denial]').first().check();
    await held.getByRole('button', { name: 'Deny $6.50 at Farragut Grind' }).click();
    await bid.locator('dialog[open] [data-confirm-button]').click();
    await bid.waitForLoadState('load');
    await order(page, 'Farragut Grind', '4.25');
    await shopsComeFirst(page, '1 payment not approved · $6.50');
});

test('shops come first for a resident too, below the sandbox\'s banner, with a payment approved', async ({ page }) => {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
    const be = async (who) => {
        await page.goto('/sandbox/home');
        await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: new RegExp(`Switch to ${who}`) }).click();
        await page.waitForURL((url) => !url.pathname.endsWith('/sandbox/home'));
    };
    await be('Resident');
    await order(page, 'Thistledown Kitchen', '6.50');
    await be('Local Goods reviewer');
    await page.goto('/bid-admin');
    const held = page.locator('li[id^="redemption-"]').filter({ has: page.getByRole('button', { name: 'Approve $6.50 at Thistledown Kitchen' }) }).first();
    await held.locator('textarea[name=reason]').fill('An example, for this test.');
    await held.getByRole('button', { name: 'Approve $6.50 at Thistledown Kitchen' }).click();
    await page.waitForLoadState('load');
    await be('Resident');
    await order(page, 'Thistledown Kitchen', '4.25');
    await shopsComeFirst(page, '1 payment approved · $6.50');
});

test('the map shows what the list shows, opens the stop that was pressed, and is still open on the way back', async ({ page }) => {
    await signIn(page);
    await page.getByText('Map', { exact: true }).click();
    const stops = page.locator('[data-stop-link]:visible');
    await expect(stops).toHaveCount(await shown(page).count());
    await page.getByRole('list', { name: 'Filter by kind of business' }).getByRole('link', { name: 'Food & drink' }).click();
    await expect(stops).toHaveCount(await shown(page).count());
    const last = shown(page).last().getByRole('link');
    await last.hover();
    await page.waitForTimeout(400);
    const y = await page.evaluate(() => window.scrollY);
    await last.click();
    await page.waitForURL(/\/shops\/\d+$/);
    await page.goBack();
    await expect(stops).toHaveCount(await shown(page).count());
    await expect.poll(async () => Math.abs((await page.evaluate(() => window.scrollY)) - y)).toBeLessThan(5);

    const name = await stops.first().getAttribute('aria-label');
    await stops.first().locator('[data-stop]').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
});

for (const colorScheme of ['light', 'dark']) {
    test(`fits a 320px phone (${colorScheme}): nothing sideways, 44px to press`, async ({ browser }) => {
        const page = await (await browser.newContext({ viewport: { width: 320, height: 640 }, colorScheme })).newPage();
        await signIn(page);
        const shop = await shopId(page, 'Farragut Grind');
        for (const path of ['/explore', `/shops/${shop}`, `/shops/${shop}?pay=in-person`, '/shops/999999', '/pay', '/pay?tab=to-go', '/wallet']) {
            await page.goto(path);
            expect(await page.evaluate(() => ({
                wide: document.documentElement.scrollWidth - window.innerWidth,
                low: [...document.querySelectorAll('main button, main input:not([type=hidden]), main select, main [role=tab], main [data-group]')]
                    .filter((e) => e.getClientRects().length && !['checkbox', 'radio'].includes(e.type) && !e.closest('.sr-only'))
                    .filter((e) => e.getBoundingClientRect().height < 43.5 && !e.matches('.tap-target')).map((e) => e.outerHTML.slice(0, 120)),
            })), path).toEqual({ wide: 0, low: [] });
        }
    });
}
