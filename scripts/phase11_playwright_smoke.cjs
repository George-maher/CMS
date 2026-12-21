/**
 * Phase 11 — browser-level Playwright smoke against the isolated production
 * stack (https://localhost:8443, self-signed edge certificate) and the
 * development stack (http://localhost:8000).
 *
 * Secrets are read from a file path supplied via P11_LOGIN_PASSWORD_FILE and
 * are never printed. Only statuses, paths, counts and header names are logged.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, '..', 'frontend', 'node_modules', 'playwright'));

const PROD_BASE = process.env.P11_PROD_BASE || 'https://localhost:8443';
const DEV_BASE = process.env.P11_DEV_BASE || 'http://localhost:3000';
const TEST_EMAIL = 'prodtest-admin@example.invalid';
const passwordFile = process.env.P11_LOGIN_PASSWORD_FILE;
const password = passwordFile ? fs.readFileSync(passwordFile, 'utf8').trim() : '';

function sanitize(text) {
  let out = String(text || '').split('\n')[0];
  if (password) out = out.split(password).join('***');
  return out.slice(0, 300);
}

async function launch() {
  return chromium.launch({ headless: true });
}

async function prodProbe(browser) {
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 800 },
  });
  const page = await context.newPage();
  const consoleErrors = [];
  const pageErrors = [];
  const failedRequests = [];
  const apiErrors = [];
  page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(`${msg.text()} @ ${msg.location().url || 'unknown'}`); });
  page.on('pageerror', (err) => pageErrors.push(err.message));
  page.on('requestfailed', (req) => failedRequests.push(`${req.method()} ${new URL(req.url()).pathname}`));
  page.on('response', (resp) => {
    const p = new URL(resp.url()).pathname;
    if (p.startsWith('/api/') && resp.status() >= 400) apiErrors.push(`${resp.status()} ${p}`);
  });

  const checks = [];
  const assert = (name, cond, detail = '') => {
    checks.push(`${cond ? 'PASS' : 'FAIL'} ${name}${detail ? ' ' + detail : ''}`);
    if (!cond) throw new Error(`${name} failed: ${detail}`);
  };

  // Landing page at the production edge
  const landingResp = await page.goto(`${PROD_BASE}/`, { waitUntil: 'networkidle', timeout: 60000 });
  const landingHeaders = landingResp ? await landingResp.headers() : {};
  assert('prod landing HTTP 200', landingResp && landingResp.status() === 200, `status=${landingResp && landingResp.status()}`);
  assert('prod landing HSTS header', !!landingHeaders['strict-transport-security']);
  assert('prod landing CSP header', !!landingHeaders['content-security-policy']);
  assert('prod landing XFO header', !!landingHeaders['x-frame-options']);
  assert('prod root mounted', (await page.locator('#root').count()) === 1);
  const title = await page.title();
  assert('prod title present', title.length > 0, `title="${title}"`);
  const signInCount = await page.getByRole('button', { name: /sign in/i }).count() + await page.getByRole('link', { name: /sign in/i }).count();
  assert('prod landing has sign-in entry point', signInCount > 0, `count=${signInCount}`);

  // Login form
  const loginResp = await page.goto(`${PROD_BASE}/login`, { waitUntil: 'networkidle', timeout: 60000 });
  assert('prod /login HTTP 200', loginResp && loginResp.status() === 200, `status=${loginResp && loginResp.status()}`);
  assert('prod login email input visible', await page.locator('input[type="email"]').isVisible());
  assert('prod login password input visible', await page.locator('input[type="password"]').isVisible());
  assert('prod login submit visible', await page.locator('form button[type="submit"]').isVisible());
  const htmlLang = await page.locator('html').getAttribute('lang');
  const htmlDir = await page.locator('html').getAttribute('dir');
  checks.push(`INFO prod login document lang=${htmlLang} dir=${htmlDir}`);

  // Positive login with the seeded isolated verification identity
  if (!password) throw new Error('P11_LOGIN_PASSWORD_FILE is required for the production login probe');
  await page.locator('input[type="email"]').fill(TEST_EMAIL);
  await page.locator('input[type="password"]').fill(password);
  const statsPromise = page.waitForResponse(
    (r) => r.url().includes('/api/v1/dashboard/stats') && r.request().method() === 'GET',
    { timeout: 30000 },
  );
  const [loginApiResp] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('/api/v1/auth/login') && r.request().method() === 'POST', { timeout: 30000 }),
    page.locator('form button[type="submit"]').click(),
  ]);
  assert('prod UI login API 200', loginApiResp.status() === 200, `status=${loginApiResp.status()}`);
  await page.waitForURL((url) => url.pathname === '/admin', { timeout: 30000 });
  const statsResp = await statsPromise;
  assert('prod admin dashboard API 200', statsResp.status() === 200, `status=${statsResp.status()}`);
  await page.getByText('Dashboard').first().waitFor({ state: 'visible', timeout: 15000 });
  const postLoginPath = new URL(page.url()).pathname;
  assert('prod redirects to admin dashboard', postLoginPath === '/admin', `path=${postLoginPath}`);
  assert('prod dashboard root still mounted', (await page.locator('#root').count()) === 1);
  const navLinks = await page.locator('a').count();
  const buttons = await page.locator('button').count();
  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').trim();
  assert('prod dashboard rendered content', bodyText.length > 200 && navLinks > 0, `text_len=${bodyText.length} links=${navLinks}`);
  assert('prod admin API calls succeeded', apiErrors.length === 0, `api_errors=${apiErrors.join(',')}`);
  checks.push(`INFO prod dashboard links=${navLinks} buttons=${buttons} text_len=${bodyText.length}`);

  // Cookies metadata only (never values)
  const cookies = await context.cookies();
  checks.push(`INFO prod cookies count=${cookies.length} secure=${cookies.filter((c) => c.secure).length} httpOnly=${cookies.filter((c) => c.httpOnly).length}`);
  checks.push(`INFO prod console_errors=${consoleErrors.length} page_errors=${pageErrors.length} failed_requests=${failedRequests.length}`);
  for (const line of [...new Set(consoleErrors)].slice(0, 4)) checks.push(`INFO prod console_error=${sanitize(line)}`);
  if (pageErrors.length) checks.push(`INFO prod first_page_error=${sanitize(pageErrors[0])}`);
  for (const line of [...new Set(failedRequests)].slice(0, 4)) checks.push(`INFO prod failed_request=${line}`);

  await context.close();
  return checks;
}

async function devProbe(browser) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror', (err) => pageErrors.push(err.message));
  const checks = [];
  const assert = (name, cond, detail = '') => {
    checks.push(`${cond ? 'PASS' : 'FAIL'} ${name}${detail ? ' ' + detail : ''}`);
    if (!cond) throw new Error(`${name} failed: ${detail}`);
  };

  const resp = await page.goto(`${DEV_BASE}/login`, { waitUntil: 'networkidle', timeout: 60000 });
  assert('dev /login HTTP 200', resp && resp.status() === 200, `status=${resp && resp.status()}`);
  assert('dev root mounted', (await page.locator('#root').count()) === 1);
  assert('dev login email input visible', await page.locator('input[type="email"]').isVisible());
  assert('dev login password input visible', await page.locator('input[type="password"]').isVisible());
  assert('dev login submit visible', await page.locator('form button[type="submit"]').isVisible());
  checks.push(`INFO dev console/page_errors=${pageErrors.length}`);
  await context.close();
  return checks;
}

(async () => {
  const browser = await launch();
  let failed = false;
  try {
    console.log('=== prodtest production edge Playwright smoke ===');
    for (const line of await prodProbe(browser)) console.log(line);
    console.log('=== development stack Playwright smoke ===');
    for (const line of await devProbe(browser)) console.log(line);
    console.log('PLAYWRIGHT_SMOKE_RESULT=PASS');
  } catch (err) {
    failed = true;
    console.log(`PLAYWRIGHT_SMOKE_RESULT=FAIL error=${sanitize(err && err.message)}`);
  } finally {
    await browser.close();
  }
  process.exit(failed ? 1 : 0);
})();
