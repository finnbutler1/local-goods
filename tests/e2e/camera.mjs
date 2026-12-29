// A stand-in camera for the counter page's browser tests: Chromium plays a
// short film, made from a picture of the employee's own code screen.
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect } from './csp-guard.mjs';

const FILM = join(tmpdir(), `lg-e2e-camera-${process.env.E2E_PORT || 8765}.y4m`);
export const CAMERA = ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', `--use-file-for-fake-video-capture=${FILM}`];

/** A short silent film of a page: a grey desk, and the picture in the middle. */
export async function film(page, locator) {
    const png = locator ? (await locator.screenshot()).toString('base64') : null;
    const luma = Buffer.from(await page.evaluate(async (image) => {
        const canvas = new OffscreenCanvas(640, 480);
        const g = canvas.getContext('2d');
        g.fillStyle = '#777';
        g.fillRect(0, 0, 640, 480);
        if (image) {
            const bytes = Uint8Array.from(atob(image), (c) => c.charCodeAt(0));
            g.drawImage(await createImageBitmap(new Blob([bytes])), 170, 90, 300, 300);
        }
        const { data } = g.getImageData(0, 0, 640, 480);
        let out = '';
        for (let i = 0; i < data.length; i += 4) out += String.fromCharCode(Math.round(16 + (data[i] * 219) / 255));
        return btoa(out);
    }, png), 'base64');
    const frame = Buffer.concat([Buffer.from('FRAME\n'), luma, Buffer.alloc(320 * 240 * 2, 128)]);
    writeFileSync(FILM, Buffer.concat([Buffer.from('YUV4MPEG2 W640 H480 F10:1 Ip A1:1 C420jpeg\n'), frame, frame, frame]));
}

export async function login(browser, email, password, options = {}) {
    const page = await (await browser.newContext({ viewport: { width: 390, height: 844 }, ...options })).newPage();
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    return page;
}

export const merchantOf = (browser, options) => login(browser, 'priya.natarajan@farragutgrind.com', process.env.E2E_MERCHANT_PASSWORD, options);
export const employeeOf = (browser, options) => login(browser, 'jordan.rivera@meridianpolicygroup.com', process.env.E2E_EMPLOYEE_PASSWORD, options);

export async function newCode(employee, amount) {
    await employee.goto('/employee?tab=in-person');
    if (await employee.locator('[data-pay-code]').count()) await employee.getByRole('button', { name: 'Cancel', exact: true }).click();
    await employee.goto('/employee?tab=in-person');
    const value = await employee.locator('#pay-merchant option').filter({ hasText: /^\s*Farragut Grind \(/ }).first().getAttribute('value');
    await employee.goto(`/employee?tab=in-person&pay_merchant=${value}`);
    await employee.locator('#pay-amount').fill(amount);
    await employee.getByRole('button', { name: 'Get pay code' }).click();
    await expect(employee.locator('[data-pay-code-qr]')).toBeVisible();
}
