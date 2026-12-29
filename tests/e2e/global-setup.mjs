// Scratch app for the browser tests. Everything lives in a new folder under
// the OS temp directory: the SQLite database, the sandbox folder and the
// server log. Every setting that could reach a real database, a real key or
// a real inbox is set here explicitly, so nothing is read from .env (Laravel
// never overwrites a variable that is already set, even to ""). The demo
// passwords are random per run and never printed.
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { appendFileSync, existsSync, mkdtempSync, openSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { PORT } from '../../playwright.config.mjs';

const ROOT = resolve(import.meta.dirname, '../..');

const newest = (dir) => readdirSync(dir, { recursive: true }).reduce((max, file) => {
    const s = statSync(join(dir, String(file)));
    return s.isFile() ? Math.max(max, s.mtimeMs) : max;
}, 0);

function artisan(env, ...args) {
    const run = spawnSync('php', ['artisan', ...args], { cwd: ROOT, env, encoding: 'utf8' });
    if (run.status !== 0) {
        throw new Error(`php artisan ${args.join(' ')} failed:\n${run.stdout}\n${run.stderr}`);
    }

    return run.stdout;
}

export default async function globalSetup() {
    if (existsSync(join(ROOT, 'bootstrap/cache/config.php'))) {
        throw new Error('Config is cached (bootstrap/cache/config.php): the scratch settings would be ignored. Stopping.');
    }

    const dir = mkdtempSync(join(tmpdir(), 'local-goods-e2e-'));
    const database = join(dir, 'db.sqlite');
    writeFileSync(database, '');

    const password = () => randomBytes(18).toString('base64url');
    const passwords = {
        employee: password(),
        merchant: password(),
        employer: password(),
        bid: password(),
        platform: password(),
    };

    const env = {
        PATH: process.env.PATH,
        HOME: process.env.HOME,
        APP_ENV: 'local',
        APP_DEBUG: 'true',
        APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
        APP_URL: `http://127.0.0.1:${PORT}`,
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: database,
        DB_HOST: '', DB_PORT: '', DB_USERNAME: '', DB_PASSWORD: '',
        SESSION_DRIVER: 'database',
        SESSION_ENCRYPT: 'true',
        SESSION_SECURE_COOKIE: 'false',
        SESSION_DOMAIN: '',
        CACHE_STORE: 'database',
        QUEUE_CONNECTION: 'sync',
        BROADCAST_CONNECTION: 'log',
        FILESYSTEM_DISK: 'local',
        MAIL_MAILER: 'array',
        MAIL_HOST: '', MAIL_USERNAME: '', MAIL_PASSWORD: '',
        LOG_CHANNEL: 'single',
        LOG_STACK: 'single',
        REDIS_PASSWORD: '', REDIS_HOST: '',
        AWS_ACCESS_KEY_ID: '', AWS_SECRET_ACCESS_KEY: '', AWS_BUCKET: '',
        // No AI key: Redemption Fraud Detection fails closed, so every sale is held.
        ANTHROPIC_API_KEY: '',
        STRIPE_KEY: '', STRIPE_SECRET: '', STRIPE_WEBHOOK_SECRET: '',
        SANDBOX_STRIPE_ENABLED: 'false', SANDBOX_STRIPE_SECRET: '', SANDBOX_STRIPE_PUBLISHABLE: '',
        PUBLIC_JUDGE_URL: '',
        PLATFORM_ADMIN_NAME: 'E2E Admin',
        PLATFORM_ADMIN_EMAIL: 'e2e.admin@example.com',
        DEMO_PASSWORD_PLATFORM_ADMIN: passwords.platform,
        DEMO_PASSWORD_BID_ADMIN: passwords.bid,
        DEMO_PASSWORD_EMPLOYER_ADMIN: passwords.employer,
        DEMO_PASSWORD_EMPLOYEE: passwords.employee,
        DEMO_PASSWORD_MERCHANT: passwords.merchant,
        DEMO_PASSWORD_JUDGE: password(),
        DEMO_ACTIVITY_ENABLED: 'false',
        SANDBOX_ENABLED: 'true',
        SANDBOX_PATH: join(dir, 'sandboxes'),
        ORIGIN_VERIFY_ENFORCE: 'false',
    };

    // Stripe test Checkout in a sandbox (opt-in, csp.spec): a sandbox test key pair from the
    // separate sandbox Stripe test account, given in the shell, never read from .env and never
    // printed. Test keys only; otherwise Buy credits stays simulated and that case is skipped.
    const sandboxSecret = process.env.E2E_SANDBOX_STRIPE_SECRET || '';
    const sandboxPublishable = process.env.E2E_SANDBOX_STRIPE_PUBLISHABLE || '';
    if (sandboxSecret || sandboxPublishable) {
        if (!sandboxSecret.startsWith('sk_test_') || !sandboxPublishable.startsWith('pk_test_')) {
            throw new Error('E2E_SANDBOX_STRIPE_SECRET must be sk_test_… and E2E_SANDBOX_STRIPE_PUBLISHABLE pk_test_…. Stopping.');
        }
        Object.assign(env, { SANDBOX_STRIPE_ENABLED: 'true', SANDBOX_STRIPE_SECRET: sandboxSecret, SANDBOX_STRIPE_PUBLISHABLE: sandboxPublishable });
        process.env.E2E_SANDBOX_STRIPE = '1';
    }

    // No outside service (ADR 0057): the scratch app's calls go to a stand-in that refuses each one
    // and writes down the host, and the run fails at the end. Stripe only in the opt-in run above.
    const called = join(dir, 'outside-services');
    const outside = createServer((request, response) => {
        appendFileSync(called, `${new URL(request.url, 'http://unknown').hostname}\n`);
        response.writeHead(403).end();
    }).on('connect', (request, socket) => {
        appendFileSync(called, `${request.url}\n`);
        socket.on('error', () => {}).end('HTTP/1.1 403 Forbidden\r\n\r\n');
    });
    await new Promise((listening) => outside.listen(0, '127.0.0.1', listening));
    outside.unref();
    for (const name of ['http_proxy', 'https_proxy', 'all_proxy']) env[name] = env[name.toUpperCase()] = `http://127.0.0.1:${outside.address().port}`;
    env.no_proxy = env.NO_PROXY = ['127.0.0.1', 'localhost', ...(process.env.E2E_SANDBOX_STRIPE ? ['api.stripe.com'] : [])].join(',');

    // Opt-in (checkout-timing.spec): a stand-in Redemption Fraud Detection on this computer, which
    // clears every payment after E2E_FAKE_AI_MS milliseconds. Not a real key, never the real service.
    if (process.env.E2E_FAKE_AI_MS !== undefined) {
        const verdict = { risk_score: 5, decision: 'clear', explanation: 'Stand-in answer for a browser test.' };
        const ai = createServer((request, response) => {
            request.resume().on('end', () => setTimeout(() => response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({
                id: 'msg_example', type: 'message', role: 'assistant', model: 'claude-example', stop_reason: 'end_turn', stop_sequence: null,
                content: [{ type: 'text', text: JSON.stringify(verdict) }], usage: { input_tokens: 1, output_tokens: 1 },
            })), Number(process.env.E2E_FAKE_AI_MS)));
        });
        await new Promise((listening) => ai.listen(0, '127.0.0.1', listening));
        ai.unref();
        Object.assign(env, { ANTHROPIC_API_KEY: 'fake-not-a-real-key', ANTHROPIC_BASE_URL: `http://127.0.0.1:${ai.address().port}` });
    }

    // Live-like run (opt-in): MySQL, as on Beanstalk (.ebextensions/laravel.config;
    // the app and MySQL are on UTC in config). Only a local server and an empty database whose name
    // starts with e2e_ are accepted. The cache stays in the scratch database: the file store would
    // write into this checkout's storage/ folder.
    const mysql = process.env.E2E_MYSQL_DATABASE;
    if (mysql) {
        if (!/^e2e_[a-z0-9_]+$/.test(mysql)) throw new Error('E2E_MYSQL_DATABASE must start with e2e_. Stopping before any write.');
        Object.assign(env, {
            DB_CONNECTION: 'mysql',
            DB_HOST: '127.0.0.1',
            DB_PORT: process.env.E2E_MYSQL_PORT || '3306',
            DB_DATABASE: mysql,
            DB_USERNAME: process.env.E2E_MYSQL_USER || 'root',
            DB_PASSWORD: process.env.E2E_MYSQL_PASSWORD || '',
            DB_SOCKET: '',
            CACHE_STORE: 'database',
        });
    }

    // Guard: before anything writes, the app must resolve the scratch database.
    const resolved = mysql
        ? artisan(env, 'config:show', 'database.default') + artisan(env, 'config:show', 'database.connections.mysql.database') + artisan(env, 'config:show', 'database.connections.mysql.host')
        : artisan(env, 'config:show', 'database.default') + artisan(env, 'config:show', 'database.connections.sqlite.database');
    if (mysql ? !(resolved.includes('mysql') && resolved.includes(mysql) && resolved.includes('127.0.0.1')) : !(resolved.includes('sqlite') && resolved.includes(database))) {
        throw new Error('The app did not resolve the scratch database. Stopping before any write.');
    }
    if (mysql && JSON.parse(artisan(env, 'db:show', '--json')).tables.some((t) => t.schema === mysql)) {
        throw new Error(`${mysql} is not empty. Stopping before any write.`);
    }

    artisan(env, 'migrate', '--force');
    artisan(env, 'demo:seed-accounts');
    artisan(env, 'demo:seed-if-empty');
    artisan(env, 'sandbox:build-template');

    // choose-membership.spec: the platform admin login also runs the demo district (two
    // memberships, ADR 0047 step 5). Scratch SQLite only, written straight into the file.
    if (!mysql) {
        const add = spawnSync('php', ['-r', `
            $pdo = new PDO('sqlite:' . getenv('E2E_DB'));
            $user = $pdo->query("select user_id from organization_memberships where organization_type = 'platform' and revoked_at is null order by id limit 1")->fetchColumn();
            $district = $pdo->query("select id from districts where is_demo = 1 order by id limit 1")->fetchColumn();
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("insert into organization_memberships (user_id, organization_type, organization_id, role, created_at, updated_at) values (?, 'district', ?, 'bid_admin', ?, ?)")
                ->execute([$user, $district, $now, $now]);
        `], { cwd: ROOT, env: { ...env, E2E_DB: database }, encoding: 'utf8' });
        if (add.status !== 0) throw new Error(`Adding the second membership failed:\n${add.stderr}`);
        process.env.E2E_TWO_MEMBERSHIPS = '1';
    }

    // invitations.spec (ADR 0047 step 6): the shared HR demo login can't invite on the live
    // site, so a scratch HR admin of the demo employer does. Random password, scratch SQLite only.
    if (!mysql) {
        passwords.hr = randomBytes(18).toString('base64url');
        const hr = spawnSync('php', ['-r', `
            $pdo = new PDO('sqlite:' . getenv('E2E_DB'));
            $employer = $pdo->query("select id from employers where is_demo = 1 order by id limit 1")->fetchColumn();
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("insert into users (name, email, password, created_at, updated_at) values ('Harper Scratch', 'e2e.hr@example.com', ?, ?, ?)")
                ->execute([password_hash(getenv('E2E_HR_PASSWORD'), PASSWORD_BCRYPT), $now, $now]);
            $user = $pdo->lastInsertId();
            $pdo->prepare("insert into organization_memberships (user_id, organization_type, organization_id, role, created_at, updated_at) values (?, 'employer', ?, 'employer_admin', ?, ?)")
                ->execute([$user, $employer, $now, $now]);
        `], { cwd: ROOT, env: { ...env, E2E_DB: database, E2E_HR_PASSWORD: passwords.hr }, encoding: 'utf8' });
        if (hr.status !== 0) throw new Error(`Adding the scratch HR admin failed:\n${hr.stderr}`);
    }

    // two-step-setup.spec: a staff login that hasn't set up two-step sign-in yet.
    if (!mysql) {
        passwords.newStaff = password();
        const add = spawnSync('php', ['-r', `
            $pdo = new PDO('sqlite:' . getenv('E2E_DB'));
            $employer = $pdo->query("select id from employers where is_demo = 1 order by id limit 1")->fetchColumn();
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("insert into users (name, email, password, created_at, updated_at) values ('Nia Scratch', 'e2e.new.hr@example.com', ?, ?, ?)")
                ->execute([password_hash(getenv('E2E_NEW_PASSWORD'), PASSWORD_BCRYPT), $now, $now]);
            $pdo->prepare("insert into organization_memberships (user_id, organization_type, organization_id, role, created_at, updated_at) values (?, 'employer', ?, 'employer_admin', ?, ?)")
                ->execute([$pdo->lastInsertId(), $employer, $now, $now]);
        `], { cwd: ROOT, env: { ...env, E2E_DB: database, E2E_NEW_PASSWORD: passwords.newStaff }, encoding: 'utf8' });
        if (add.status !== 0) throw new Error(`Adding the login without two-step failed:\n${add.stderr}`);
        process.env.E2E_NEW_STAFF_PASSWORD = passwords.newStaff;
    }

    // Staff sign in with a code (ADR 0056): the scratch platform admin and HR admin get two-step
    // sign-in with many random recovery codes, encrypted with the scratch key (two-step.mjs uses them).
    const codes = Array.from({ length: 200 }, () => `${randomBytes(5).toString('hex')}-${randomBytes(5).toString('hex')}`);
    const twoStep = spawnSync('php', ['-r', `
        require 'vendor/autoload.php';
        $box = new Illuminate\\Encryption\\Encrypter(base64_decode(substr(getenv('APP_KEY'), 7)), 'AES-256-CBC');
        $pdo = getenv('DB_CONNECTION') === 'mysql'
            ? new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'))
            : new PDO('sqlite:'.getenv('DB_DATABASE'));
        $pdo->prepare("update users set two_factor_secret = ?, two_factor_recovery_codes = ?, two_factor_confirmed_at = ? where email in ('e2e.admin@example.com', 'e2e.hr@example.com')")
            ->execute([$box->encrypt((new PragmaRX\\Google2FA\\Google2FA)->generateSecretKey()), $box->encrypt(getenv('E2E_CODES')), gmdate('Y-m-d H:i:s')]);
    `], { cwd: ROOT, env: { ...env, E2E_CODES: JSON.stringify(codes) }, encoding: 'utf8' });
    if (twoStep.status !== 0) throw new Error(`Turning on two-step sign-in failed:\n${twoStep.stderr}${twoStep.stdout}`);
    process.env.E2E_RECOVERY_CODES = JSON.stringify(codes);

    if (newest(join(ROOT, 'resources/js')) > newest(join(ROOT, 'public/build'))) {
        const build = spawnSync('npm', ['run', 'build'], { cwd: ROOT, encoding: 'utf8' });
        if (build.status !== 0) throw new Error(`npm run build failed:\n${build.stderr}`);
    }

    const log = openSync(join(dir, 'server.log'), 'a');
    // Laravel's router script serves from the current directory, so it runs from public/.
    const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], {
        cwd: join(ROOT, 'public'),
        env: { ...env, PHP_CLI_SERVER_WORKERS: '4' },
        stdio: ['ignore', log, log],
        // Its own process group, so stopping it also stops the PHP_CLI_SERVER_WORKERS children.
        detached: true,
    });
    const stop = () => { try { process.kill(-server.pid, 'SIGTERM'); } catch { /* already gone */ } };
    process.on('exit', stop);

    let ready = false;
    for (let i = 0; i < 50 && !ready; i++) {
        try {
            const response = await fetch(`http://127.0.0.1:${PORT}/login`);
            ready = response.ok && (await response.text()).includes('name="email"');
        } catch {
            // Not listening yet.
        }
        if (!ready) await new Promise((r) => setTimeout(r, 200));
    }
    if (!ready) {
        stop();
        throw new Error(`The scratch app did not answer /login. Log: ${join(dir, 'server.log')}`);
    }

    process.env.E2E_EMPLOYEE_PASSWORD = passwords.employee;
    process.env.E2E_MERCHANT_PASSWORD = passwords.merchant;
    process.env.E2E_EMPLOYER_PASSWORD = passwords.employer;
    process.env.E2E_BID_PASSWORD = passwords.bid;
    process.env.E2E_PLATFORM_PASSWORD = passwords.platform;
    if (passwords.hr) process.env.E2E_HR_PASSWORD = passwords.hr;
    process.env.E2E_SCRATCH_DIR = dir;
    process.env.E2E_APP_KEY = env.APP_KEY;   // this run's own, for age-session.mjs
    console.log(`E2E scratch folder: ${dir}`);

    return async () => {
        stop();
        if (existsSync(called)) {
            throw new Error(`The app tried to contact a real outside service during the browser tests: ${[...new Set(readFileSync(called, 'utf8').trim().split('\n'))].join(', ')}`);
        }
    };
}
