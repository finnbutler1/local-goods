// The counter page with a real (stand-in) camera (ADR 0059): Chromium films a
// picture of the employee's own QR code. Shows that a scan opens the amount
// and never confirms, that the camera really turns off every way it can, and
// that no picture leaves the browser.
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { CAMERA, employeeOf, film, merchantOf, newCode } from './camera.mjs';
import { expect, test } from './csp-guard.mjs';

test.use({
    launchOptions: { args: CAMERA },
    viewport: { width: 390, height: 844 },
});

/** Keeps every camera track the page is given, so the test can ask whether it is still on. */
const watchCamera = (page) => page.addInitScript(() => {
    window.__tracks = [];
    const ask = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = async (want) => {
        const stream = await ask(want);
        window.__tracks.push(...stream.getTracks());
        return stream;
    };
});
const cameras = (page) => page.evaluate(() => window.__tracks.map((t) => `${t.kind} ${t.readyState}`));

test('scan, check, confirm, next customer: no reload, no picture sent, camera off', async ({ browser }) => {
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await watchCamera(merchant);
    await newCode(employee, '5.75');
    await film(employee, employee.locator('[data-pay-code-qr]'));

    await merchant.goto('/merchant/counter');
    await merchant.evaluate(() => { window.__samePage = true; });
    expect(await cameras(merchant)).toEqual([]);

    const sent = [];
    merchant.on('request', (request) => sent.push({ method: request.method(), path: new URL(request.url()).pathname, body: request.postDataBuffer()?.length ?? 0, text: request.postData() ?? '' }));
    await merchant.getByRole('button', { name: 'Scan code' }).click();
    await expect(merchant.getByRole('heading', { name: 'Check the amount' })).toBeVisible({ timeout: 15_000 });
    await expect(merchant.locator('[data-pay-review]')).toContainText('$5.75');
    await expect(merchant.locator('[data-pay-review]')).toContainText('J.R.');
    await expect(merchant.getByRole('heading', { name: 'Check the amount' })).toBeFocused();
    expect(await cameras(merchant)).toEqual(['video ended']);

    // The scan sent one small form with the 6 characters, and nothing else but page checks.
    const posts = sent.filter((r) => r.method !== 'GET');
    expect(posts.map((r) => r.path)).toEqual(['/merchant/pay-code']);
    expect(posts[0].body).toBeLessThan(1500);
    expect(posts[0].text).toMatch(/name="by"\r\n\r\nscan/);
    expect(posts[0].text).not.toMatch(/filename=|image\//i);
    expect(sent.filter((r) => /LG:|[?&]code=/.test(r.path))).toEqual([]);

    // Not confirmed until a person presses it.
    await expect(employee.locator('[data-pay-code-waiting]')).toHaveText(/Waiting for Farragut Grind/);
    await merchant.getByRole('button', { name: 'Confirm payment' }).click();
    // No AI key here, so it waits: never "Hand over the order".
    await expect(merchant.locator('[data-pay-result="waiting"]')).toBeVisible({ timeout: 20_000 });
    await expect(merchant.locator('[data-counter-stage]')).not.toContainText('Hand over');
    await expect(employee.locator('#confirmation-heading')).toHaveText('Waiting for a person', { timeout: 15_000 });

    await merchant.getByRole('button', { name: 'Next customer' }).click();
    await expect(merchant.getByRole('button', { name: 'Scan code' })).toBeVisible();
    expect(await merchant.evaluate(() => window.__samePage)).toBe(true);
});

test('the camera turns off: Stop, Escape, a hidden page, a minute, and leaving', async ({ browser }) => {
    const merchant = await merchantOf(browser);
    await film(merchant, null);
    await watchCamera(merchant);
    await merchant.clock.install();
    await merchant.goto('/merchant/counter');
    const scan = merchant.getByRole('button', { name: 'Scan code' });
    const start = async (n) => {
        await scan.click();
        await expect.poll(async () => (await cameras(merchant)).filter((c) => c === 'video live').length).toBe(1);
        await expect(merchant.locator('[data-scan-video]')).toBeVisible();
        expect(await cameras(merchant)).toHaveLength(n);
    };
    const off = async () => {
        await expect.poll(async () => (await cameras(merchant)).filter((c) => c !== 'video ended').length).toBe(0);
        expect(await merchant.evaluate(() => document.querySelector('[data-scan-video]').srcObject)).toBeNull();
        await expect(scan).toBeVisible();
    };

    await start(1);
    await merchant.getByRole('button', { name: 'Stop camera' }).click();
    await off();
    await expect(scan).toBeFocused();

    await start(2);
    await merchant.keyboard.press('Escape');
    await off();

    await start(3);
    await merchant.evaluate(() => {
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
        document.dispatchEvent(new Event('visibilitychange'));
        delete document.hidden;
    });
    await off();

    await start(4);
    await merchant.clock.runFor(61_000);
    await off();
    await expect(merchant.locator('[data-stage-message]')).toContainText('turned off after a minute');

    await start(5);
    await merchant.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
    await off();
});

test('no other page can turn the camera on', async ({ browser }) => {
    const merchant = await merchantOf(browser);
    const ask = () => merchant.evaluate(() => navigator.mediaDevices.getUserMedia({ video: true }).then((s) => { s.getTracks().forEach((t) => t.stop()); return 'allowed'; }, (e) => e.name));
    await film(merchant, null);
    for (const path of ['/merchant', '/merchant/menu', '/faq', '/no-such-page']) {
        await merchant.goto(path);
        expect(await ask(), path).toBe('NotAllowedError');
    }
    await merchant.goto('/merchant/counter');
    expect(await ask()).toBe('allowed');
});

test('the connection drops during Confirm: it says so, and finds the one real payment', async ({ browser }) => {
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await newCode(employee, '4.25');
    const code = (await employee.locator('[data-pay-code] [aria-hidden="true"].font-display').textContent()).trim();
    await merchant.goto('/merchant/counter');
    await merchant.locator('#pay_code').fill(code);
    await merchant.getByRole('button', { name: 'Check code' }).click();
    const button = merchant.getByRole('button', { name: 'Confirm payment' });

    // Never got there: nothing happened, and it says to press again.
    await merchant.route('**/confirm', (route) => route.abort());
    await button.click();
    await expect(merchant.locator('[data-stage-message]')).toContainText("That didn't get through. Press Confirm payment again.", { timeout: 15_000 });
    await merchant.unroute('**/confirm');

    // Got there, but the answer and every question after it are lost.
    await merchant.route('**/confirm', async (route) => { await route.fetch(); await route.abort(); });
    await merchant.route('**/merchant/counter/now', (route) => route.abort());
    await button.click();
    await expect(merchant.locator('[data-stage-message]')).toHaveText("No connection. Don't take payment again yet. Still checking…", { timeout: 20_000 });
    await expect(merchant.locator('[data-counter-stage]')).not.toContainText('Hand over');
    await merchant.unroute('**/confirm');

    // Confirm again shows the real result.
    await button.click();
    await expect(merchant.locator('[data-pay-result="waiting"]')).toBeVisible({ timeout: 20_000 });
    const count = spawnSync('php', ['-r', "echo (new PDO('sqlite:'.$argv[1]))->query(\"select count(*) from redemptions where amount_cents = 425 and channel = 'in_person' and scored_by != 'seed'\")->fetchColumn();", join(process.env.E2E_SCRATCH_DIR, 'db.sqlite')], { encoding: 'utf8' }).stdout;
    expect(count).toBe('1');
});

/** The typed way, start to finish, on the page the scanner just failed on. */
const payByTyping = async (merchant, code) => {
    await expect(merchant.locator('#pay_code')).toBeEditable();
    await merchant.locator('#pay_code').fill(code);
    await merchant.getByRole('button', { name: 'Check code' }).click();
    await merchant.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(merchant.locator('[data-pay-result]')).toBeVisible({ timeout: 20_000 });
};
const typedCode = async (employee) => (await employee.locator('[data-pay-code] [aria-hidden="true"].font-display').textContent()).trim();

test("the QR reader won't load: the camera stays off and typing the code still pays", async ({ browser }) => {
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await watchCamera(merchant);
    await newCode(employee, '3.10');
    await merchant.route('**/qr-reader-*.js', (route) => route.abort());
    await merchant.goto('/merchant/counter');
    await merchant.getByRole('button', { name: 'Scan code' }).click();
    await expect(merchant.locator('[data-stage-message]')).toHaveText("Scanning isn't working right now. Type the code instead.");
    await expect(merchant.locator('#pay_code')).toBeFocused();
    expect(await cameras(merchant)).toEqual([]);
    await payByTyping(merchant, await typedCode(employee));
});

test('the QR reader breaks on every picture: it says to type, and typing still pays', async ({ browser }) => {
    const [employee, merchant] = [await employeeOf(browser), await merchantOf(browser)];
    await watchCamera(merchant);
    await newCode(employee, '3.20');
    await film(employee, employee.locator('[data-pay-code-qr]'));
    // A broken library: it loads, and never finds a code.
    await merchant.route('**/qr-reader-*.js', async (route) => {
        const name = /export\s*\{\s*\w+ as (\w+)/.exec(await (await route.fetch()).text())?.[1] ?? 'readPayCode';
        await route.fulfill({ contentType: 'text/javascript', body: `const broken = () => ({ code: null, other: false }); export { broken as ${name} };` });
    });
    await merchant.goto('/merchant/counter');
    await merchant.getByRole('button', { name: 'Scan code' }).click();
    await expect(merchant.locator('[data-stage-message]')).toContainText('or type the code below', { timeout: 15_000 });
    await payByTyping(merchant, await typedCode(employee));
    expect(await cameras(merchant)).toEqual(['video ended']);
});

test('the camera is refused: the cursor goes to the typed code', async ({ browser }) => {
    const merchant = await merchantOf(browser);
    await merchant.addInitScript(() => { navigator.mediaDevices.getUserMedia = () => Promise.reject(new DOMException('no', 'NotAllowedError')); });
    await merchant.goto('/merchant/counter');
    await merchant.getByRole('button', { name: 'Scan code' }).click();
    await expect(merchant.locator('[data-stage-message]')).toContainText('type the code instead');
    await expect(merchant.locator('#pay_code')).toBeFocused();
});

for (const colorScheme of ['light', 'dark']) {
    test(`fits a 320px phone (${colorScheme}): nothing sideways, 44px buttons, on every step`, async ({ browser }) => {
        const small = { viewport: { width: 320, height: 640 }, colorScheme };
        const [employee, merchant] = [await employeeOf(browser, small), await merchantOf(browser, small)];
        const fits = async (page, step) => {
            const found = await page.evaluate(() => ({
                wide: document.documentElement.scrollWidth - window.innerWidth,
                low: [...document.querySelectorAll('main button, main input:not([type=hidden]), main select')]
                    .filter((e) => e.getClientRects().length && !['checkbox', 'radio'].includes(e.type) && !e.closest('.sr-only') && !e.matches('.copy-button'))   // the small copy icon is older and inside a line of text
                    .filter((e) => e.getBoundingClientRect().height < 43.5).map((e) => e.outerHTML.slice(0, 120)),
            }));
            expect(found, step).toEqual({ wide: 0, low: [] });
        };
        await newCode(employee, colorScheme === 'dark' ? '1.15' : '1.25');
        await fits(employee, 'the code');
        const code = await typedCode(employee);
        await merchant.goto('/merchant/counter');
        await fits(merchant, 'ready');
        await merchant.locator('#pay_code').fill(code);
        await merchant.getByRole('button', { name: 'Check code' }).click();
        await expect(merchant.getByRole('button', { name: 'Confirm payment' })).toBeVisible();
        await fits(merchant, 'check the amount');
        await merchant.getByRole('button', { name: 'Confirm payment' }).click();
        await expect(merchant.locator('[data-pay-result]')).toBeVisible({ timeout: 20_000 });
        await fits(merchant, 'result');
        await expect(employee.getByRole('heading', { name: 'Waiting for a person' })).toBeVisible({ timeout: 20_000 });
        await fits(employee, 'the wallet, waiting');
    });
}
