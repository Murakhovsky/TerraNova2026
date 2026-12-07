import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { selectWorkspaceTheme, workspaceVisualMetrics } from './tabler_workspace_visual.mjs';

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
const visualEvidence = [];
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
    assert.ok(Number.isInteger(delay) && delay >= 1 && delay <= 300);
    await new Promise(resolve => setTimeout(resolve, (delay + 1) * 1000));
  }
  throw new Error('CI login remained rate-limited after one bounded retry');
};
const readOnly = async (context, allowLocale = false) => {
  await context.route('**/*', async route => {
    // The only non-read after login is a CSRF-protected session locale preference
    // in the disposable manager fixture; no domain mutations.
    const localePreference = allowLocale && route.request().method() === 'POST'
      && new URL(route.request().url()).origin === new URL(env.CUW_WAVE2_BASE_URL).origin
      && new URL(route.request().url()).pathname === '/workspace/locale';
    if (!localePreference && !['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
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
  await readOnly(manager, true);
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

  await visit(page, '/workspace/my-work', 200);
  assert.equal(await page.locator('[data-cos-my-work]').count(),1);
  assert.ok(await page.locator('a[href="/workspace/operations"]').count());
  assert.ok(await page.locator('a[href*="source=approval"][href*="status=waiting_approval"]').count());
  assert.equal(await page.locator('main form[method="post"]').count(),0);
  findings.push({ case:'my_work_canonical_navigation_read_only',result:'PASS' });
  await visit(page, '/workspace/goals', 200);
  await visit(page, '/workspace/ai?view=workspace', 200);
  findings.push({ case: 'goals_and_ai_manual_read', result: 'PASS' });
  // Exact-SHA evidence: genuine manager route and dynamically reloaded palette.
  for (const width of [320, 390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await visit(page, '/workspace/navigation', 200);
    assert.ok(await page.locator('.cos-navigation-grid a[href="/workspace/operations"]').count());
    assert.ok(await page.locator('.cos-navigation-grid a[href="/workspace/unified"]').count());
    const fits = await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2);
    assert.ok(fits, 'Workspace map horizontal overflow at '+width);
    await page.screenshot({ path: output + '/workspace-navigation-'+width+'.png', fullPage: true });
    findings.push({ case: 'workspace_navigation_'+width, result: 'PASS' });
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await visit(page, '/workspace/navigation', 200);
  const more = page.locator('[data-workspace-shell-target="mobileMenuButton"]');
  await more.click();
  await page.waitForFunction(() => document.querySelector('.cos-shell__sidebar').classList.contains('is-mobile-open'));
  assert.equal(await more.getAttribute('aria-expanded'), 'true');
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => document.activeElement.matches('[data-workspace-shell-target="mobileMenuButton"]'));
  assert.equal(await more.getAttribute('aria-expanded'), 'false');
  findings.push({ case: 'mobile_navigation_focus_return', result: 'PASS' });
  const skip = page.locator('.cos-skip-link');
  await skip.focus();
  const touchGeometry = await page.evaluate(() => {
    const link = document.querySelector('.cos-skip-link').getBoundingClientRect();
    const menu = document.querySelector('.cos-shell__menu').getBoundingClientRect();
    return { linkBottom: link.bottom, menuTop: menu.top, menuHeight: menu.height };
  });
  assert.ok(touchGeometry.linkBottom <= touchGeometry.menuTop && touchGeometry.menuHeight >= 44,
    'Focused skip link obscures the mobile menu target: '+JSON.stringify(touchGeometry));
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement.id === 'cos-main-content');
  findings.push({ case: 'mobile_skip_link_target_size_and_focus', result: 'PASS' });
  await page.setViewportSize({ width: 1440, height: 900 });
  await visit(page, '/workspace/navigation', 200);
  const theme = page.locator('#cos-shell-theme');
  for (const value of ['dark', 'system', 'light']) {
    await theme.selectOption(value);
    await page.waitForFunction(value => document.documentElement.dataset.cosTheme === value, value);
    await page.screenshot({ path: output + '/workspace-theme-'+value+'-1440.png', fullPage: true });
  }
  await theme.selectOption('dark');
  await visit(page, '/workspace/navigation', 200);
  await page.waitForFunction(() => document.documentElement.dataset.cosTheme === 'dark');
  await theme.selectOption('light');
  findings.push({ case: 'workspace_theme_light_dark_system', result: 'PASS' });
  // Desktop sidebar collapse is the existing Shell controller, not a second menu.
  await page.waitForFunction(() => document.querySelector('.cos-shell__menu').getAttribute('aria-expanded') === 'true');
  const desktopMenu = page.locator('.cos-shell__menu');
  await desktopMenu.click();
  await page.waitForFunction(() => document.querySelector('.cos-shell').classList.contains('is-desktop-collapsed'));
  assert.equal(await desktopMenu.getAttribute('aria-expanded'), 'false');
  assert.equal(await page.locator('.cos-shell__sidebar').evaluate(el => getComputedStyle(el).visibility), 'hidden');
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => !document.querySelector('.cos-shell').classList.contains('is-desktop-collapsed'));
  assert.equal(await desktopMenu.getAttribute('aria-expanded'), 'true');
  findings.push({ case: 'tabler_desktop_sidebar_collapse_keyboard', result: 'PASS' });
  // Exact route coverage: full My Work overview plus the separate Activity drawer.
  for (const appearance of ['light', 'dark']) {
    await page.setViewportSize({ width: 1440, height: 900 });
    await selectWorkspaceTheme(page, appearance);
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 900 });
      for (const [name, route] of [['home', '/workspace/unified'], ['my-work', '/workspace/my-work'], ['goals', '/workspace/goals'], ['operations', '/workspace/operations'], ['ai', '/workspace/ai?view=workspace']]) {
        await visit(page, route, 200);
        await page.waitForFunction(value => document.documentElement.dataset.cosTheme === value, appearance);
        const metrics = await workspaceVisualMetrics(page, appearance);
        const screenshot = 'tabler-'+name+'-'+appearance+'-'+width+'.png';
        await page.screenshot({ path: output + '/' + screenshot });
        visualEvidence.push({ ...metrics, screenshot, result: 'PASS (automated metrics only)' });
      }
      // Actual Activity Center drawer is still a bounded feed, not another My Work destination.
      await page.locator('[data-workspace-shell-target="activityButton"]').click();
      await page.locator('#cos-activity-center-panel').waitFor({ state: 'visible' });
      await page.locator('#cos-activity-center-frame [data-activity-center-meta]').waitFor({ state: 'attached' });
      const screenshot = 'tabler-activity-center-'+appearance+'-'+width+'.png';
      await page.screenshot({ path: output + '/' + screenshot });
      visualEvidence.push({ route: '/workspace/activity-center', theme: appearance, viewport: width, screenshot, result: 'OBSERVED (partial My Work)' });
      await page.keyboard.press('Escape');
      await page.locator('#cos-activity-center-panel').waitFor({ state: 'hidden' });
    }
  }
  await page.setViewportSize({ width: 1440, height: 900 });
  await selectWorkspaceTheme(page, 'light');
  findings.push({ case: 'tabler_real_home_goals_operations_visual_metrics', result: 'PASS' });

  for (const locale of ['en', 'uk']) {
    const actual = page.locator('#cos-shell-locale');
    if (await actual.inputValue() !== locale) {
      const nextPage = page.waitForNavigation({ waitUntil: 'domcontentloaded' });
      await actual.selectOption(locale);
      await nextPage;
    }
    assert.equal(await page.locator('html').getAttribute('lang'), locale);
    await page.screenshot({ path: output + '/workspace-locale-'+locale+'-1440.png', fullPage: true });
    findings.push({ case: 'workspace_locale_'+locale, result: 'PASS' });
  }
  await page.emulateMedia({ reducedMotion: 'reduce' });
  assert.equal(await page.locator('.cos-shell__sidebar').evaluate(el => getComputedStyle(el).transitionDuration), '0s');
  findings.push({ case: 'workspace_reduced_motion', result: 'PASS' });
  await visit(page, '/workspace/search?q=workspace-map', 200);
  assert.ok(await page.locator('a[href="/workspace/navigation"]').count(), 'Reloaded palette omitted workspace map');
  findings.push({ case: 'canonical_palette_reload', result: 'PASS' });
  await manager.close();

  const buyer = await browser.newContext({ viewport: { width: 390, height: 844 },
    serviceWorkers: 'block' });
  const limited = await login(buyer, env.CUW_WAVE2_BUYER_EMAIL, env.CUW_WAVE2_BUYER_PASSWORD);
  await readOnly(buyer);
  for (const route of ['/workspace/my-work', '/workspace/operations', '/workspace/ai?view=workspace', '/workspace/goals']) {
    await visit(limited, route, 403);
    if (route === '/workspace/goals') await limited.screenshot({path: output + '/tabler-goals-denied-390.png'});
  }
  findings.push({ case: 'non_manager_three_context_denials', result: 'PASS' });
  await visit(limited, '/workspace/navigation', 403);
  for (const q of ['', 'workspace-map', 'operations']) {
    await visit(limited, '/workspace/search?q='+q, 200);
    assert.equal(await limited.locator('a[href="/workspace/navigation"],a[href="/workspace/operations"],a[href="/workspace/my-work"]').count(), 0,
      'Member palette exposed a managed destination');
  }
  findings.push({ case: 'member_navigation_and_palette_denial', result: 'PASS' });
  await buyer.close();

  const visitor = await browser.newContext({ viewport: { width: 320, height: 900 }, serviceWorkers: 'block' });
  const publicPage = await visitor.newPage();
  await readOnly(visitor);
  for (const width of [320, 390, 768, 1440]) {
    await publicPage.setViewportSize({ width, height: 900 });
    await visit(publicPage, '/', 200);
    const landing = publicPage.locator('[data-cos-public="home"]');
    assert.equal(await landing.count(), 1, 'Public home composition is missing');
    assert.equal(await landing.locator('h1').count(), 1, 'Expected one semantic hero heading');
    for (const route of ['/cos/uk', '/cabinet', '/property/catalog', '/property/submit', '/services', '/partners', '/contacts']) {
      assert.ok(await landing.locator('a[href="' + route + '"]').count(), 'Missing public journey ' + route);
    }
    const cases = ['sales', 'finance', 'operations', 'procurement'];
    assert.ok(await landing.locator('#cos-home-case-sales').isChecked(), 'Default case must be Sales');
    for (const selected of cases) {
      await landing.locator('label[for="cos-home-case-' + selected + '"]').click();
      assert.ok(await landing.locator('#cos-home-case-' + selected).isChecked());
      for (const other of cases) {
        assert.equal(await landing.locator('[data-scenario="' + other + '"]').isVisible(),
          other === selected, 'Unexpected scenario visibility: ' + other);
      }
    }
    await landing.locator('label[for="cos-home-case-sales"]').click();
    for (const section of ['why-cos', 'domains', 'how-it-works', 'outcomes']) {
      assert.equal(await publicPage.locator('#' + section).count(), 1);
      assert.ok(await publicPage.locator('.cos-home-nav-links a[href="#' + section + '"]').count());
    }
    assert.equal(await publicPage.locator('[data-cos-visual="tabler"]').count(), 0);
    const geometry = await publicPage.evaluate(() => ({
      viewport: innerWidth,
      document: document.documentElement.scrollWidth,
      hero: document.querySelector('.cos-home-hero').getBoundingClientRect().width
    }));
    assert.ok(geometry.document <= width + 2 && geometry.hero <= width + 2,
      'Public home horizontal overflow: ' + JSON.stringify(geometry));
    if (width === 320 || width === 1440) {
      const audit = await new AxeBuilder({ page: publicPage }).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze();
      const serious = audit.violations.filter(v => ['critical','serious'].includes(v.impact));
      assert.deepEqual(serious.map(v => ({id:v.id,targets:v.nodes.map(n=>n.target)})), [], 'Public homepage accessibility');
    }
    await publicPage.screenshot({ path: output + '/public-home-'+width+'.png', fullPage: true });
    findings.push({ case: 'public_home_'+width, result: 'PASS' });
  }
  for (const width of [320, 1440]) {
    await publicPage.setViewportSize({ width, height: 900 });
    await visit(publicPage, '/sitemap', 200);
    assert.equal(await publicPage.locator('main a[href^="/workspace"],main a[href^="/admin"]').count(), 0);
    assert.equal(await publicPage.locator('[data-cos-visual="tabler"]').count(), 0, 'Workspace skin leaked into Public');
    await publicPage.screenshot({ path: output + '/public-sitemap-'+width+'.png', fullPage: true });
    findings.push({ case: 'public_navigation_'+width, result: 'PASS' });
  }
  await visitor.close();
} finally {
  writeFileSync(output + '/checks.json', JSON.stringify(findings, null, 2) + '\n');
  const event = env.GITHUB_EVENT_PATH ? JSON.parse(readFileSync(env.GITHUB_EVENT_PATH,'utf8')) : {};
  writeFileSync(output + '/tabler-visual.json', JSON.stringify({
    source_commit_sha: event.pull_request?.head?.sha || env.GITHUB_SHA || null,
    tested_checkout_sha: env.GITHUB_SHA || null, reference: 'tabler/core@1.7.5',
    run_id: env.GITHUB_RUN_ID || null, evidence: visualEvidence, manual_acceptance: 'NOT_TESTED'
  }, null, 2) + '\n');
  await browser.close();
}
console.log('CUW Wave 2 Unified/Operations/Goals/AI 390px manager/member browser acceptance PASS');
