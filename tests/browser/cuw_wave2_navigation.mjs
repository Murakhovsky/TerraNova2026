import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';

const env = process.env;
assert.equal(env.CUW_WAVE2_FIXTURE_SAFE, '1', 'Only disposable CI fixtures are supported');
assert.match(env.CUW_WAVE2_BASE_URL || '', /^http:\/\/(?:localhost|127\.0\.0\.1):8081\/?$/);
assert.ok(env.CUW_WAVE2_MANAGER_EMAIL && env.CUW_WAVE2_MANAGER_PASSWORD);
assert.ok(env.CUW_WAVE2_BUYER_EMAIL && env.CUW_WAVE2_BUYER_PASSWORD);
const output = 'tmp/cuw-wave2-navigation';
mkdirSync(output, { recursive: true });
const url = path => new URL(path, env.CUW_WAVE2_BASE_URL).href;
const browser = await chromium.launch({ headless: true,
  ...(env.CHROME_PATH ? { executablePath: env.CHROME_PATH } : {}) });
const findings = [];
const login = async (context, email, password) => {
  const page = await context.newPage();
  for (let attempt = 0; attempt < 2; attempt++) {
    await page.goto(url('/auth/login'));
    await page.locator('input[name="email"]').fill(email);
    await page.locator('input[name="password"]').fill(password);
    const response = page.waitForResponse(r => new URL(r.url()).pathname === '/auth/login'
      && r.request().method() === 'POST');
    await page.locator('button[type=submit]').click();
    const result = await response;
    if ([302, 303].includes(result.status())) {
      await page.waitForURL(u => !u.pathname.startsWith('/auth/login'));
      return page;
    }
    assert.equal(result.status(), 429, 'Disposable CI login was rejected');
    const delay = Number(result.headers()['retry-after']);
    assert.ok(Number.isInteger(delay) && delay >= 1 && delay <= 180);
    await new Promise(resolve => setTimeout(resolve, (delay + 1) * 1000));
  }
  throw new Error('CI login remained rate-limited after one bounded retry');
};
const readOnly = async context => {
  await context.route('**/*', async route => {
    if (!['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
      await route.abort();
      return;
    }
    await route.continue();
  });
};
const visit = async (page, path, status) => {
  const response = await page.goto(url(path), { waitUntil: 'domcontentloaded' });
  assert.equal(response?.status(), status, path + ': unexpected HTTP status');
  return response;
};
try {
  const manager = await browser.newContext({
    viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
  const page = await login(manager, env.CUW_WAVE2_MANAGER_EMAIL, env.CUW_WAVE2_MANAGER_PASSWORD);
  await readOnly(manager);
  await visit(page, '/workspace/unified', 200);
  assert.ok(await page.locator('a[href="/workspace/operations"]').count(),
    'UX-05 Operations not linked from Unified Home');
  assert.ok(await page.locator('a[href="/workspace/goals"]').count(),
    'UX-07 Goals not linked from Unified Home');
  assert.ok(await page.locator('a[href^="/workspace/ai?"]').count(),
    'UX-06 AI not linked from Unified Home');
  findings.push({ case: 'manager_home_navigation', result: 'PASS' });

  for (const mode of ['result', 'process', 'expert']) {
    await visit(page, '/workspace/operations?mode=' + mode, 200);
    assert.equal(await page.locator('[data-controller~="operations-snapshot"]').count(), 1,
      'Operations snapshot missing in '+mode);
    const dimensions = await page.evaluate(() => ({
      width: document.documentElement.scrollWidth, viewport: window.innerWidth }));
    assert.ok(dimensions.width <= dimensions.viewport + 2, '390px Operations overflow: '+mode);
    await page.screenshot({ path: output + '/operations-' + mode + '-390.png', fullPage: true });
    findings.push({ case: 'operations_'+mode, result: 'PASS' });
  }

  const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
  const serious = axe.violations.filter(v => ['critical','serious'].includes(v.impact));
  assert.deepEqual(serious.map(v => v.id), [], 'Operations has serious accessibility violations');
  findings.push({ case: 'operations_wcag', result: 'PASS' });

  await visit(page, '/workspace/goals', 200);
  await visit(page, '/workspace/ai?view=workspace', 200);
  findings.push({ case: 'goals_and_ai_manual_read', result: 'PASS' });
  await manager.close();

  const buyer = await browser.newContext({ viewport: { width: 390, height: 844 },
    serviceWorkers: 'block' });
  const limited = await login(buyer, env.CUW_WAVE2_BUYER_EMAIL, env.CUW_WAVE2_BUYER_PASSWORD);
  await readOnly(buyer);
  for (const route of ['/workspace/operations', '/workspace/ai?view=workspace', '/workspace/goals']) {
    await visit(limited, route, 403);
  }
  findings.push({ case: 'non_manager_three_context_denials', result: 'PASS' });
  await buyer.close();
} finally {
  writeFileSync(output + '/checks.json', JSON.stringify(findings, null, 2) + '\n');
  await browser.close();
}
console.log('CUW Wave 2 Unified/Operations/Goals/AI 390px manager/member browser acceptance PASS');
