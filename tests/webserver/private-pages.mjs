// Does any log of a real web server say which shop someone looked at? (ADR 0066)
// Local only, by hand:
//   NGINX=/path/to/nginx PHP_FPM=/path/to/php-fpm node tests/webserver/private-pages.mjs
//
// Runs nginx and php-fpm on a copy of this checkout (git's own files only, so
// never .env) in a new temporary folder with a throwaway SQLite database. The
// main nginx.conf below follows Elastic Beanstalk's for PHP; the files in
// .platform/nginx are the real ones. A real browser signs in and looks around,
// things are broken on purpose, and then every log is searched for the shop's
// number and the searched word. It does that twice: first without our rule,
// when it must find them (so the search works), then with it.
import { chromium } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, realpathSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const ROOT = resolve(import.meta.dirname, '../..');
const { NGINX, PHP_FPM } = process.env;
if (!NGINX || !PHP_FPM) throw new Error('Set NGINX and PHP_FPM to the two programs.');
const SHOP = '918273645';
const WORD = 'zebracanary';
const PORT = 8791;
const at = `http://127.0.0.1:${PORT}`;
const dir = realpathSync(mkdtempSync(join(tmpdir(), 'lg-web-')));
const app = join(dir, 'app');
const wait = (ms) => new Promise((done) => setTimeout(done, ms));

const files = execFileSync('git', ['ls-files', '-co', '--exclude-standard', '-z'], { cwd: ROOT, maxBuffer: 1 << 26 }).toString().split('\0')
    .filter((f) => f && !/^(tests|docs|node_modules)\//.test(f) && existsSync(join(ROOT, f)));
mkdirSync(app);
execFileSync('rsync', ['-a', '--from0', '--files-from=-', `${ROOT}/`, `${app}/`], { input: files.join('\0') });
cpSync(join(ROOT, 'vendor'), join(app, 'vendor'), { recursive: true, verbatimSymlinks: true });
if (readdirSync(app).some((f) => f === '.env')) throw new Error('.env was copied. Stopping.');
for (const d of ['storage/framework/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/logs', 'bootstrap/cache', 'logs/healthd']) mkdirSync(join(d.startsWith('logs') ? dir : app, d), { recursive: true });

const password = randomBytes(18).toString('base64url');
const db = join(dir, 'db.sqlite');
writeFileSync(db, '');
const env = {
    APP_ENV: 'local', APP_DEBUG: 'false', APP_KEY: `base64:${randomBytes(32).toString('base64')}`, APP_URL: at,
    DB_CONNECTION: 'sqlite', DB_DATABASE: db, SESSION_DRIVER: 'database', SESSION_ENCRYPT: 'true', SESSION_SECURE_COOKIE: 'false', CACHE_STORE: 'database',
    LOG_CHANNEL: 'single', MAIL_MAILER: 'array', ORIGIN_VERIFY_ENFORCE: 'false', DEMO_PASSWORD_EMPLOYEE: password,
};
const artisan = (...args) => execFileSync('php', ['artisan', ...args], { cwd: app, env: { ...env, PATH: process.env.PATH, HOME: dir }, stdio: 'pipe' });
const sql = (q) => execFileSync('sqlite3', [db, q]).toString().trim();
artisan('migrate', '--force', '--seed');
artisan('demo:seed-accounts');
const old = sql(`select id from merchants where name='Press Room Deli'`);
// One shop with a number nothing else has.
sql(`pragma foreign_keys=off; update merchants set id=${SHOP} where id=${old}; update merchant_products set merchant_id=${SHOP} where merchant_id=${old}; update redemptions set merchant_id=${SHOP} where merchant_id=${old};`);

const block = (text) => text.replace(/^\s*gzip_static on;\n/m, '');   // not in every nginx build; changes nothing here
function configure(withRule) {
    const conf = join(dir, 'conf');
    rmSync(conf, { recursive: true, force: true });
    mkdirSync(join(conf, 'conf.d/elasticbeanstalk'), { recursive: true });
    const from = join(ROOT, '.platform/nginx/conf.d');
    const real = (f) => block(readFileSync(join(from, f), 'utf8')).replaceAll('/var/log/nginx', join(dir, 'logs'));
    writeFileSync(join(conf, 'conf.d/elasticbeanstalk/laravel.conf'), real('elasticbeanstalk/laravel.conf'));
    if (withRule) {
        writeFileSync(join(conf, 'conf.d/private-pages.conf'), real('private-pages.conf'));
        writeFileSync(join(conf, 'conf.d/elasticbeanstalk/private-pages.conf'), real('elasticbeanstalk/private-pages.conf'));
    }
    writeFileSync(join(conf, 'conf.d/php-fpm.conf'), `upstream php-fpm { server unix:${dir}/fpm.sock; }\n`);
    writeFileSync(join(conf, 'fastcgi_params'), ['QUERY_STRING $query_string', 'REQUEST_METHOD $request_method', 'CONTENT_TYPE $content_type', 'CONTENT_LENGTH $content_length', 'REQUEST_URI $request_uri', 'DOCUMENT_ROOT $document_root', 'SERVER_PROTOCOL $server_protocol', 'REMOTE_ADDR $remote_addr', 'SERVER_NAME $server_name', 'SERVER_PORT $server_port', 'SCRIPT_NAME $fastcgi_script_name', 'REDIRECT_STATUS 200'].map((l) => `fastcgi_param ${l};`).join('\n'));
    writeFileSync(join(conf, 'conf.d/elasticbeanstalk/php.conf'), 'location ~ \\.(php|phar)(/.*)?$ {\n fastcgi_split_path_info ^(.+\\.(?:php|phar))(/.*)$;\n fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;\n fastcgi_index index.php;\n include fastcgi_params;\n fastcgi_pass php-fpm;\n}\n');
    writeFileSync(join(conf, 'conf.d/elasticbeanstalk/healthd.conf'), `if ($time_iso8601 ~ "^(\\d{4})-(\\d{2})-(\\d{2})T(\\d{2})") { set $year $1; set $month $2; set $day $3; set $hour $4; }\naccess_log ${dir}/logs/healthd/application.log.$year-$month-$day-$hour healthd;\n`);
    writeFileSync(join(conf, 'nginx.conf'), `daemon off; master_process on; worker_processes 1; pid ${dir}/nginx.pid;
error_log ${dir}/logs/error.log warn;
events { worker_connections 128; }
http {
  types { text/html html; text/css css; application/javascript js; image/svg+xml svg; } default_type application/octet-stream;
  client_body_temp_path ${dir}/t1; proxy_temp_path ${dir}/t2; fastcgi_temp_path ${dir}/t3;
  log_format main '$remote_addr - $remote_user [$time_local] "$request" $status $body_bytes_sent "$http_referer" "$http_user_agent" "$http_x_forwarded_for"';
  log_format healthd '$msec"$uri"' '$status"$request_time"$upstream_response_time"' '$http_x_forwarded_for';
  include conf.d/*.conf;
  server { listen 127.0.0.1:${PORT} default_server; root ${app}/public; index index.php; access_log ${dir}/logs/access.log main; include conf.d/elasticbeanstalk/*.conf; }
}`);
    for (const d of ['logs', 'logs/healthd', 'app/storage/logs']) readdirSync(join(dir, d)).filter((f) => statSync(join(dir, d, f)).isFile()).forEach((f) => rmSync(join(dir, d, f)));
    return conf;
}

const running = [];
const start = (program, args) => { const p = spawn(program, args, { stdio: ['ignore', 'ignore', 'pipe'], env: { PATH: process.env.PATH, HOME: dir } }); p.stderr.resume(); running.push(p); return p; };
const stop = (p) => new Promise((done) => { if (p.exitCode !== null) return done(); p.once('exit', done); p.kill('SIGTERM'); });
const fpmConf = join(dir, 'fpm.conf');
// A page is slow while this file is there.
const slow = join(dir, 'slow');
writeFileSync(join(dir, 'slow.php'), `<?php if (is_file('${slow}')) { usleep(2500000); }`);
writeFileSync(fpmConf, `[global]\ndaemonize = no\nerror_log = ${dir}/logs/php-fpm.log\n[www]\nlisten = ${dir}/fpm.sock\npm = static\npm.max_children = 2\ncatch_workers_output = yes\nphp_admin_value[error_log] = ${dir}/logs/www-error.log\nphp_admin_flag[log_errors] = on\nphp_value[memory_limit] = 256M\nphp_admin_value[auto_prepend_file] = ${dir}/slow.php\n${Object.entries(env).map(([k, v]) => `env[${k}] = "${v}"`).join('\n')}\n`);
const logs = () => ['logs', 'logs/healthd', 'app/storage/logs', 'app/storage/app'].flatMap((d) => (existsSync(join(dir, d)) ? readdirSync(join(dir, d)).map((f) => join(dir, d, f)) : []))
    .filter((f) => statSync(f).isFile()).map((f) => [f.slice(dir.length + 1), readFileSync(f, 'utf8')]);

async function visit(withRule) {
    let fpm = start(PHP_FPM, ['-F', '-y', fpmConf]);
    const nginx = start(NGINX, ['-p', `${dir}/`, '-c', join(dir, 'conf/nginx.conf')]);
    await wait(1200);
    const browser = await chromium.launch();
    const page = await browser.newPage({ extraHTTPHeaders: { 'X-Forwarded-For': '203.0.113.9' } });
    const seen = [];
    const referers = [];
    page.on('request', (r) => { if (r.headers().referer?.match(/\/(shops|explore|pay|wallet)/)) referers.push(r.url()); });
    const go = async (path) => seen.push([path.replace(SHOP, 'N'), (await page.goto(at + path)).status()]);

    // Signed out first: the page asked for waits in the session.
    await go(`/shops/${SHOP}?pay=in-person`);
    await page.locator('#email').fill('jordan.rivera@meridianpolicygroup.com');
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL(/\/(shops|explore)/);
    for (const path of [`/shops/${SHOP}`, '/faq', `/shops/${SHOP}?pay=to-go`, `/employee?merchant=${SHOP}`, `/employee?q=${WORD}`, `/wallet?q=${WORD}`, `/explore?group=food&x=${WORD}`, '/pay', '/wallet', '/shops', '/faq']) await go(path);
    await page.goto(`${at}/shops/${SHOP}`);
    await page.locator('a[href$="/privacy"]').last().click();   // a real click away from the shop's page
    await page.waitForURL(/privacy/);

    // Broken on purpose: a database error that quotes the shop's number, then php-fpm gone.
    sql('alter table merchant_products rename to merchant_products_away');
    await go(`/shops/${SHOP}?pay=to-go`);
    sql('alter table merchant_products_away rename to merchant_products');
    await stop(fpm);
    await go(`/shops/${SHOP}`);
    fpm = start(PHP_FPM, ['-F', '-y', fpmConf]);
    await wait(800);
    await go(`/shops/${SHOP}`);
    // A slow page, and one left before it answered (499).
    writeFileSync(slow, '');
    await go(`/shops/${SHOP}`);
    await page.goto(`${at}/shops/${SHOP}`, { timeout: 700 }).catch(() => {});
    await page.goto('about:blank');
    await wait(2600);
    rmSync(slow);
    if (withRule) await go(`/index.php/shops/${SHOP}`);
    await browser.close();
    await stop(nginx);
    await stop(fpm);

    return { seen, referers };
}

const HEALTH = /^\d+\.\d{3}"([^"]*)"(\d{3})"(\d+\.\d{3})"(\d+\.\d{3}|-)"(203\.0\.113\.9)$/;
const lines = (text) => text.trim().split('\n');
const health = () => logs().filter(([n]) => n.startsWith('logs/healthd/')).sort().flatMap(([, t]) => lines(t));
let before = null;
let failed = false;
const check = (ok, what) => { console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`); failed ||= !ok; };
try {
    for (const withRule of [false, true]) {
        configure(withRule);
        const test = start(NGINX, ['-t', '-p', `${dir}/`, '-c', join(dir, 'conf/nginx.conf')]);
        await new Promise((done) => test.once('exit', done));
        check(test.exitCode === 0, `nginx accepts the configuration (${withRule ? 'with' : 'without'} our rule)`);
        const { seen, referers } = await visit(withRule);
        const found = logs().filter(([, text]) => text.includes(SHOP) || text.includes(WORD)).map(([name]) => name);
        if (!withRule) {
            check(found.includes('logs/access.log'), `without the rule the search finds the shop, in: ${found.join(', ')}`);
            before = health();
            continue;
        }
        console.log(seen.map(([p, s]) => `     ${s} ${p}`).join('\n'));
        check(found.length === 0, `with the rule no log has the shop's number or the search${found.length ? `, but: ${found.join(', ')}` : ''}`);
        check(referers.length === 0, 'the browser never sent one of these pages as the page it came from');
        const all = Object.fromEntries(logs());
        const access = all['logs/access.log'];
        check(/"GET \/shops\/\(not recorded\)" 500 .*php=500/.test(access), 'a failing shop page still shows as a 500');
        check(/"GET \/shops\/\(not recorded\)" 502 .*php=502/.test(access), 'php-fpm being down still shows as a 502');
        check(/An error on an employee.*QueryException.*shops\.show/s.test(all['app/storage/logs/laravel.log'] ?? ''), 'the error log says what broke and where, without the address');
        check(/"GET \/faq HTTP/.test(access), 'other pages are logged as before');
        // Beanstalk's health log: every request, in its own format, as it was without the rule.
        const after = health();
        const pages = (all) => all.map((l) => l.match(HEALTH)).filter((m) => m?.[1] === '/index.php').map((m) => m[2]);
        const bad = [...before, ...after].filter((l) => !HEALTH.test(l));
        check(bad.length === 0, `every line of the health log has Beanstalk's exact format (${before.length} lines without the rule, ${after.length} with)${bad.length ? `, but: ${bad[0]}` : ''}`);
        check(JSON.stringify(pages(before)) === JSON.stringify(pages(after).slice(0, -1)) && pages(after).at(-1) === '404', `the health log counts the same pages with the same results, one by one: ${pages(before).join(' ')}`);
        const inAccess = lines(access).map((l) => l.match(/" (\d{3}) /)[1]);
        check(JSON.stringify(inAccess) === JSON.stringify(after.map((l) => l.match(HEALTH)[2])), `both logs have every request: ${inAccess.length} lines each, the same results in the same order`);
        check(after.some((l) => /"\/index\.php"502"/.test(l)) && after.some((l) => /"\/index\.php"500"/.test(l)), 'the health log has the 500 and the 502');
        check(after.some((l) => { const m = l.match(HEALTH); return m[2] === '200' && Number(m[3]) >= 2.5 && Number(m[4]) >= 2.5; }) && /"GET \/shops\/\(not recorded\)" 200 .*time=2\.[5-9]/.test(access), 'a slow shop page shows its real time in both logs');
        check(after.some((l) => /"\/index\.php"499"/.test(l)), 'a page left before it answered is counted as 499');
        console.log('\nA few lines of the access log:\n' + access.split('\n').filter((l) => l.includes('not recorded')).slice(-4).join('\n'));
        console.log('\nThe health log:\n' + after.slice(-5).join('\n'));
        console.log('\nFiles searched: ' + Object.keys(all).join(', '));
    }
} finally {
    await Promise.all(running.map(stop));
    if (process.env.KEEP) console.log(`Kept: ${dir}`); else rmSync(dir, { recursive: true, force: true });
}
process.exit(failed ? 1 : 0);
