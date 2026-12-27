// Two-step sign-in for the scratch staff logins (ADR 0056): global-setup gives each one a pile of
// random recovery codes; every sign-in uses the next one, as each works once.
import { createHmac } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

/** After the password: if the page asks for a code, gives one. Other logins aren't asked, and nothing happens. */
export async function giveCode(page) {
    if (!new URL(page.url()).pathname.startsWith('/two-factor-challenge')) return;
    const used = join(process.env.E2E_SCRATCH_DIR, 'codes-used');
    const next = existsSync(used) ? Number(readFileSync(used, 'utf8')) : 0;
    writeFileSync(used, String(next + 1));
    await page.getByText('Use a recovery code instead').click();
    await page.locator('#recovery_code').fill(JSON.parse(process.env.E2E_RECOVERY_CODES)[next]);
    await page.getByRole('button', { name: 'Log in with a recovery code' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/two-factor-challenge'));
}

/** What an authenticator app shows now for this setup key (RFC 6238). */
export function appCode(key) {
    const bits = [...key.replace(/\s/g, '')].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
    const secret = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
    const hash = createHmac('sha1', secret).update(counter).digest();
    return String((hash.readUInt32BE(hash[19] & 15) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}
