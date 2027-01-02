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
