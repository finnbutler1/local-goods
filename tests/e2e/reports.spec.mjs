// The impact reports (ADR 0060, and a residential building's, ADR 0062) in a fresh "Try it yourself": each
// month and quarter prints on at most two pages, nothing runs off a phone,
// and the print button opens the browser's print window. PDFs go to
// E2E_PDF_DIR (default: the scratch folder), in color and in black and white.
import { test, expect } from './csp-guard.mjs';
import { join } from 'node:path';

const dir = () => process.env.E2E_PDF_DIR || process.env.E2E_SCRATCH_DIR;
const reports = { employer: [/Employer/, '/employer/reports'], bid: [/BID admin/, '/bid-admin/reports'], shop: [/Merchant/, '/merchant/reports'], building: [/Building manager/, '/building/reports'] };
const pages = (pdf) => (pdf.toString('latin1').match(/\/Type\s*\/Page(?!s)/g) || []).length;

async function openSandbox(page) {
    await page.goto('/sandbox');
    await page.getByRole('button', { name: 'Start my sandbox' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/sandbox'));
}

test.describe('impact reports', () => {
    for (const [name, [role, path]] of Object.entries(reports)) {
        test(`${name}: every period prints on two pages or fewer`, async ({ page }) => {
            await openSandbox(page);
            await page.getByRole('navigation', { name: 'Sandbox roles' }).getByRole('button', { name: role }).first().click({ timeout: 10_000 });
            await page.waitForLoadState('load');
            await page.goto(path);
            const periods = await page.locator('#period option').evaluateAll((all) => all.map((o) => o.value));
            expect(periods.length).toBeGreaterThan(6);

            // Phone width: nothing wider than the screen, in both themes.
            for (const colorScheme of ['light', 'dark']) {
                await page.setViewportSize({ width: 320, height: 700 });
                await page.emulateMedia({ colorScheme });
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
                await page.waitForTimeout(400); // colors fade between themes
                await page.screenshot({ path: join(dir(), `report-${name}-phone-${colorScheme}.png`), fullPage: true });
            }
            await page.setViewportSize({ width: 1280, height: 900 });
            await page.emulateMedia({ colorScheme: 'light' });
            await page.waitForTimeout(400);
            await page.screenshot({ path: join(dir(), `report-${name}-screen.png`), fullPage: true });

            await page.evaluate(() => { window.print = () => { window.printed = true; }; });
            await page.getByRole('button', { name: 'Print or save as PDF' }).click();
            expect(await page.evaluate(() => window.printed)).toBe(true);

            for (const period of periods) {
                await page.goto(`${path}?period=${period}`);
                const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: false });
                expect(pages(pdf), `${name} ${period}`).toBeGreaterThan(0);
                expect(pages(pdf), `${name} ${period}`).toBeLessThanOrEqual(2);
            }
            // The samples: the last finished quarter.
            const quarter = await page.locator('#period option').evaluateAll((all) => all.map((o) => [o.value, o.textContent]).find(([v, t]) => v.includes('Q') && !t.includes('so far'))?.[0]);
            await page.goto(`${path}?period=${quarter}`);
            await page.pdf({ path: join(dir(), `${name}-report-color.pdf`), preferCSSPageSize: true, printBackground: true });
            // A black and white printer: the bars, the only color, in grey.
            await page.evaluate(() => document.querySelectorAll('.report-bar').forEach((bar) => { bar.style.filter = 'grayscale(1)'; }));
            await page.pdf({ path: join(dir(), `${name}-report-black-and-white.pdf`), preferCSSPageSize: true, printBackground: true });
        });
    }
});
