// Browser tests (Playwright, local only; not run in CI). `npm run test:e2e`.
// tests/e2e/global-setup.mjs builds a scratch SQLite database and sandbox
// folder in the OS temp directory and serves the app from it with `php -S`:
// never storage/database.sqlite, never .env's database or keys.
// Live-like (MySQL, cookie sessions): E2E_MYSQL_DATABASE=e2e_<name> (an empty
// database on a local server; E2E_MYSQL_PORT, E2E_MYSQL_USER, E2E_MYSQL_PASSWORD).
import { defineConfig } from '@playwright/test';

export const PORT = Number(process.env.E2E_PORT || 8765);

export default defineConfig({
    testDir: './tests/e2e',
    testMatch: /.*\.spec\.mjs/,
    globalSetup: './tests/e2e/global-setup.mjs',
    // One php -S worker and one shared scratch database: run the cases one after another.
    workers: 1,
    fullyParallel: false,
    timeout: 120_000,
    reporter: [['list']],
    use: {
        baseURL: `http://127.0.0.1:${PORT}`,
        browserName: 'chromium',
        headless: true,
        trace: 'off',
    },
});
