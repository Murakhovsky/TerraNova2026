import { chromium } from 'playwright-core';
import AxeBuilder from '@axe-core/playwright';
import { access, mkdir, readFile, writeFile } from 'node:fs/promises';
import { constants as fsConstants } from 'node:fs';
import { resolve } from 'node:path';
import pngjs from 'pngjs';
import { selectWorkspaceTheme, workspaceVisualMetrics } from './tabler_workspace_visual.mjs';

const { PNG } = pngjs;

const baseUrl = process.env.GOLDEN_EIGHT_BASE_URL
  || process.env.SALES_E2E_BASE_URL
  || 'http://127.0.0.1:8081';
const email = process.env.GOLDEN_EIGHT_EMAIL
  || process.env.SALES_E2E_EMAIL
  || '';
const password = process.env.GOLDEN_EIGHT_PASSWORD
  || process.env.SALES_E2E_PASSWORD
  || '';

if (!email || !password) {
  throw new Error('Golden Eight browser QA requires GOLDEN_EIGHT_EMAIL and GOLDEN_EIGHT_PASSWORD.');
}

const candidates = [
  process.env.BROWSER_EXECUTABLE,
  process.env.CHROME_PATH,
  '/usr/bin/google-chrome',
  '/usr/bin/google-chrome-stable',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
].filter(Boolean);

let executablePath = null;
for (const candidate of candidates) {
  try {
    await access(candidate, fsConstants.X_OK);
    executablePath = candidate;
    break;
  } catch {}
}

if (!executablePath) {
  throw new Error('No Chrome/Chromium executable found for Golden Eight browser QA.');
}

const outputDir = resolve(process.env.GOLDEN_EIGHT_OUTPUT_DIR || 'tmp/golden-eight');
await mkdir(outputDir, { recursive: true });

const profiles = [
  { name: 'desktop', viewport: { width: 1440, height: 1000 }, isMobile: false },
  { name: 'mobile', viewport: { width: 390, height: 844 }, isMobile: true },
];

const wcagTags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const absolute = (path) => new URL(path, baseUrl).toString();

const assertVisual = (buffer, label) => {
  const png = PNG.sync.read(buffer);
  const colors = new Set();
  let opaque = 0;
  const step = Math.max(4, Math.floor(Math.sqrt((png.width * png.height) / 14000)));

  for (let y = 0; y < png.height; y += step) {
    for (let x = 0; x < png.width; x += step) {
      const offset = (y * png.width + x) * 4;
      if (png.data[offset + 3] > 10) opaque += 1;
      colors.add(`${png.data[offset] >> 4},${png.data[offset + 1] >> 4},${png.data[offset + 2] >> 4}`);
    }
  }

  if (opaque < 100 || colors.size < 6) {
    throw new Error(`${label}: screenshot looks blank or degenerate (opaque=${opaque}, colors=${colors.size}).`);
  }
};

const browser = await chromium.launch({ headless: true, executablePath });
const failures = [];
let evidenceProvenance = null;
let evidenceFiles = [];
const tablerEvidence = [];

try {
  const authContext = await browser.newContext({
    viewport: profiles[0].viewport,
    reducedMotion: 'reduce',
    colorScheme: 'light',
  });
  const authPage = await authContext.newPage();

  const visitLogin = async () => {
    const response = await authPage.goto(absolute('/auth/login'), { waitUntil: 'networkidle' });
    if (!response || response.status() !== 200) {
      throw new Error(`Login page returned HTTP ${response?.status() ?? 'no response'}`);
    }
    await authPage.locator('input[name="email"]').fill(email);
    await authPage.locator('input[name="password"]').fill(password);
  };
  const submitLogin = async () => {
    const response = authPage.waitForResponse(
      r => new URL(r.url()).pathname === '/auth/login' && r.request().method() === 'POST',
      { timeout: 30000 },
    );
    await authPage.locator('button[type="submit"]').click();
    return response;
  };
  await visitLogin();
  let loginAttempt = await submitLogin();
  // Existing production limiter is authoritative. Only disposable GitHub
  // localhost CI may honor a bounded server Retry-After, at most once.
  const allowCiRetry = process.env.GITHUB_ACTIONS === 'true'
    && process.env.GOLDEN_EIGHT_CI_RATE_LIMIT_RETRY === '1'
    && /^http:\/\/(?:127\.0\.0\.1|localhost):8081\/?$/.test(baseUrl);
  if (loginAttempt.status() === 429 && allowCiRetry) {
    const retryAfter = Number(loginAttempt.headers()['retry-after']);
    if (!Number.isInteger(retryAfter) || retryAfter < 1 || retryAfter > 300) {
      throw new Error('Golden Eight login limiter sent invalid Retry-After');
    }
    console.log('Golden Eight CI: respecting auth limiter Retry-After=' + retryAfter + ' seconds once');
    await new Promise(resolve => setTimeout(resolve, (retryAfter + 1) * 1000));
    await visitLogin();
    loginAttempt = await submitLogin();
  }
  if (![302, 303].includes(loginAttempt.status())) {
    throw new Error('Golden Eight fixture login failed HTTP ' + loginAttempt.status());
  }
  await authPage.waitForURL(url => !url.pathname.startsWith('/auth/login'), { timeout: 25000 });

  const pipelineResponse = await authPage.goto(absolute('/sales/pipeline'), { waitUntil: 'networkidle' });
  if (!pipelineResponse || pipelineResponse.status() >= 400) {
    throw new Error(`Deal discovery returned HTTP ${pipelineResponse?.status() ?? 'no response'}`);
  }

  const firstDeal = authPage.locator('[data-sales-deal-card]').first();
  if (!await firstDeal.count()) {
    throw new Error('Golden Eight fixture requires at least one Sales Deal card.');
  }

  const dealHref = await firstDeal.getAttribute('href');
  const dealId = await firstDeal.getAttribute('data-deal-id');
  const dealPath = dealHref || (dealId ? `/sales/deals/${dealId}` : '');
  if (!dealPath) {
    throw new Error('Golden Eight Deal fixture must expose href or data-deal-id.');
  }

  const storageState = await authContext.storageState();
  await authContext.close();

  const targets = [
    { name: 'executive-dashboard', path: '/admin', archetype: 'executive_dashboard' },
    { name: 'sales-dashboard', path: '/sales/dashboard', archetype: 'domain_dashboard' },
    { name: 'sales-today', path: '/sales/today', archetype: 'operational_queue' },
    { name: 'sales-leads', path: '/sales/leads', archetype: 'collection' },
    { name: 'sales-deal', path: dealPath, archetype: 'entity_workspace' },
    { name: 'sales-pipeline', path: '/sales/pipeline', archetype: 'process_pipeline' },
    { name: 'growth-overview', path: '/growth', archetype: 'domain_dashboard' },
    { name: 'property-map', path: '/property/map', archetype: 'map_spatial' },
  ];

  for (const profile of profiles) {
    const context = await browser.newContext({
      viewport: profile.viewport,
      isMobile: profile.isMobile,
      hasTouch: profile.isMobile,
      reducedMotion: 'reduce',
      colorScheme: 'light',
      storageState,
    });

    for (const target of targets) {
      const page = await context.newPage();
      const browserErrors = [];

      page.on('pageerror', (error) => browserErrors.push(`pageerror: ${error.stack || error.message}`));
      page.on('console', (message) => {
        if (message.type() === 'error' && !message.text().startsWith('Failed to load resource:')) {
          browserErrors.push(`console: ${message.text()}`);
        }
      });

      const response = await page.goto(absolute(target.path), {
        waitUntil: 'networkidle',
        timeout: 30000,
      });

      if (!response || response.status() >= 400) {
        failures.push(`${profile.name}/${target.name}: HTTP ${response?.status() ?? 'no response'}`);
        await page.close();
        continue;
      }

      const archetype = page.locator(`[data-cos-archetype="${target.archetype}"]`);
      if (!await archetype.count()) {
        failures.push(`${profile.name}/${target.name}: canonical archetype ${target.archetype} marker missing`);
      }

      const overflow = await page.evaluate(() => (
        Math.max(document.documentElement.scrollWidth, document.body.scrollWidth)
        - document.documentElement.clientWidth
      ));
      if (overflow > 3) {
        const offenders = await page.evaluate(() => {
          const viewportWidth = document.documentElement.clientWidth;
          return Array.from(document.querySelectorAll('body *'))
            .map((element) => {
              const rect = element.getBoundingClientRect();
              const excess = Math.max(0, rect.right - viewportWidth);
              return {
                tag: element.tagName.toLowerCase(),
                id: element.id || '',
                className: typeof element.className === 'string' ? element.className : '',
                width: Math.round(rect.width),
                left: Math.round(rect.left),
                right: Math.round(rect.right),
                excess: Math.round(excess),
              };
            })
            .filter((item) => item.excess > 3 && item.width > 0)
            .sort((a, b) => b.excess - a.excess)
            .slice(0, 8);
        });
        failures.push(
          `${profile.name}/${target.name}: horizontal overflow ${overflow}px; offenders=${JSON.stringify(offenders)}`,
        );
      }

      await page.keyboard.press('Tab');
      const focused = await page.evaluate(() => document.activeElement && document.activeElement !== document.body);
      if (!focused) {
        failures.push(`${profile.name}/${target.name}: keyboard focus did not enter document`);
      }

      const axe = await new AxeBuilder({ page }).withTags(wcagTags).analyze();
      await writeFile(
        resolve(outputDir, `${profile.name}-${target.name}.axe.json`),
        JSON.stringify(axe, null, 2),
      );

      if (axe.violations.length) {
        const summary = axe.violations.map((violation) => {
          const nodes = violation.nodes
            .flatMap((node) => node.target)
            .slice(0, 4)
            .join(', ');
          return `${violation.id} [${violation.impact || 'unknown'}] ${nodes}`;
        });
        failures.push(`${profile.name}/${target.name} accessibility:\n- ${summary.join('\n- ')}`);
      }

      if (browserErrors.length) {
        failures.push(`${profile.name}/${target.name} browser errors:\n- ${browserErrors.join('\n- ')}`);
      }

      const screenshot = await page.screenshot({
        path: resolve(outputDir, `${profile.name}-${target.name}.png`),
        fullPage: true,
      });
      assertVisual(screenshot, `${profile.name}/${target.name}`);

      // Only advertise artifacts after both the Axe report and screenshot were written.
      evidenceFiles.push({
        page: target.name,
        route: target.path,
        viewport: profile.name,
        screenshot: `${profile.name}-${target.name}.png`,
        accessibility: `${profile.name}-${target.name}.axe.json`,
      });

      if (['sales-leads','sales-deal'].includes(target.name)) {
        // Keep the original Golden Eight full-page screenshot and keyboard/Axe
        // checks. In mobile emulation that capture may temporarily resize the
        // visual viewport. Do the theme interaction in a freshly loaded tab
        // with identical session cookies, actual touch and mobile dimensions.
        let visualPage = page;
        try {
          const lightMetrics = await workspaceVisualMetrics(page,'light');
          tablerEvidence.push({...lightMetrics,screenshot:profile.name+'-'+target.name+'.png'});
          if(profile.isMobile) {
            visualPage = await context.newPage();
            const visualResponse = await visualPage.goto(absolute(target.path), {waitUntil:'networkidle',timeout:30000});
            if(!visualResponse || visualResponse.status()>=400) throw new Error('Mobile visual tab route failed');
            await workspaceVisualMetrics(visualPage,'light');
          }
          await selectWorkspaceTheme(visualPage,'dark');
          const darkMetrics = await workspaceVisualMetrics(visualPage,'dark');
          const name = profile.name+'-'+target.name+'-dark';
          const darkAxe = await new AxeBuilder({ page: visualPage }).withTags(wcagTags).analyze();
          await writeFile(resolve(outputDir,name+'.axe.json'), JSON.stringify(darkAxe,null,2));
          if(darkAxe.violations.length) failures.push(name+' accessibility: '+darkAxe.violations.map(v=>v.id+' '+v.nodes.flatMap(n=>n.target).slice(0,6).join(', ')).join('; '));
          const darkScreenshot=await visualPage.screenshot({path:resolve(outputDir,name+'.png')});
          assertVisual(darkScreenshot,name);
          tablerEvidence.push({...darkMetrics,screenshot:name+'.png',accessibility:name+'.axe.json'});
        } catch(error) {
          const state = await visualPage.evaluate(()=>({
            theme:document.documentElement.dataset.cosTheme,
            viewport:innerWidth, mobile:matchMedia('(max-width: 650px)').matches, touchPoints:navigator.maxTouchPoints,
            menuExpanded:document.querySelector('.cos-shell__menu')?.getAttribute('aria-expanded'),
            sidebarOpen:document.querySelector('.cos-shell__sidebar')?.classList.contains('is-mobile-open'),
            selectValue:document.querySelector('#cos-shell-theme')?.value
          })).catch(()=>null);
          await visualPage.screenshot({path:resolve(outputDir,profile.name+'-'+target.name+'-tabler-failure.png')}).catch(()=>{});
          failures.push(profile.name+'/'+target.name+' Tabler visual checks: '+error.message+' state='+JSON.stringify(state));
        } finally {
          if(visualPage!==page) await visualPage.close();
        }
      }
      await page.close();
    }

    await context.close();
  }

  let eventPayload = {};
  if (process.env.GITHUB_EVENT_PATH) {
    try {
      eventPayload = JSON.parse(await readFile(process.env.GITHUB_EVENT_PATH, 'utf8'));
    } catch {
      eventPayload = {};
    }
  }

  evidenceProvenance = {
    schema: 1,
    suite: 'COS Experience V1 Golden Eight browser QA',
    source: 'tests/browser/golden_eight_quality.mjs',
    source_commit_sha: eventPayload.pull_request?.head?.sha || process.env.GITHUB_SHA || null,
    tested_checkout_sha: process.env.GITHUB_SHA || null,
    workflow_run_id: process.env.GITHUB_RUN_ID || null,
    workflow_run_attempt: process.env.GITHUB_RUN_ATTEMPT || null,
    workflow: process.env.GITHUB_WORKFLOW || null,
    ref: process.env.GITHUB_REF || null,
    observed_at: new Date().toISOString(),
    base_url: new URL(baseUrl).origin,
    environment: process.env.GITHUB_ACTIONS === 'true' ? 'github-actions' : 'local',
  };

  await writeFile(
    resolve(outputDir, 'summary.json'),
    JSON.stringify({
      ok: failures.length === 0,
      suite: 'COS Experience V1 Golden Eight browser QA',
      evidence_provenance: evidenceProvenance,
      evidence_files: evidenceFiles,
      tabler_visual_evidence: tablerEvidence,
      manual_visual_acceptance: 'NOT_TESTED',
      profiles: profiles.map((profile) => profile.name),
      pages: targets.map((target) => ({
        name: target.name,
        path: target.path,
        archetype: target.archetype,
      })),
      checks: ['http', 'archetype', 'responsive-overflow', 'keyboard', 'axe-wcag-aa', 'screenshot', 'browser-errors'],
      failures,
    }, null, 2),
  );
} finally {
  await browser.close();
}

if (failures.length) {
  throw new Error(`Golden Eight browser QA failed:\n${failures.join('\n')}`);
}

console.log(JSON.stringify({
  ok: true,
  suite: 'COS Experience V1 Golden Eight browser QA',
  evidence_provenance: evidenceProvenance,
  evidence_files: evidenceFiles,
  profiles: profiles.map((profile) => profile.name),
  pages: 8,
  checks: ['http', 'archetype', 'responsive-overflow', 'keyboard', 'axe-wcag-aa', 'screenshot', 'browser-errors'],
}, null, 2));
