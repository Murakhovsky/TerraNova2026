import { chromium } from 'playwright-core';

// EPIC 2 browser contract. This suite intentionally mutates Sales state and must
// run only against a disposable, mutation-safe fixture environment.
const baseUrl = process.argv[2] || process.env.SALES_E2E_BASE_URL || '';
const storageStatePath = process.argv[3] || process.env.SALES_E2E_STORAGE_STATE || '';
const email = process.env.SALES_E2E_EMAIL || '';
const password = process.env.SALES_E2E_PASSWORD || '';
const executablePath = process.env.CHROME_PATH || '';
const mutationSafe = process.env.SALES_E2E_MUTATION_SAFE === '1';

if (!baseUrl) throw new Error('SALES_E2E_BASE_URL is required. Browser E2E must not silently SKIP.');
if (!storageStatePath && (!email || !password)) throw new Error('Provide SALES_E2E_STORAGE_STATE or SALES_E2E_EMAIL + SALES_E2E_PASSWORD.');
if (!mutationSafe) throw new Error('Set SALES_E2E_MUTATION_SAFE=1 only for a disposable Sales fixture environment.');

const browser = await chromium.launch({
  headless: true,
  ...(executablePath ? { executablePath } : {}),
});

const absolute = (path) => new URL(path, baseUrl).toString();

let storageState = storageStatePath || null;
if (!storageStatePath) {
  const loginContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const loginPage = await loginContext.newPage();
  const submitLogin = async () => {
    const loginResponse = await loginPage.goto(absolute('/auth/login'), { waitUntil: 'domcontentloaded' });
    if (!loginResponse || loginResponse.status() !== 200) {
      throw new Error(`Sales E2E login page returned ${loginResponse?.status() ?? 'no response'}`);
    }
    await loginPage.locator('input[name="email"]').fill(email);
    await loginPage.locator('input[name="password"]').fill(password);
    const pending = loginPage.waitForResponse(r => new URL(r.url()).pathname === '/auth/login'
      && r.request().method() === 'POST', { timeout: 25000 });
    await loginPage.locator('button[type="submit"]').click();
    return pending;
  };
  let loginAttempt = await submitLogin();
  // The complete runtime suite shares the real IP-based 10 / 300s login
  // limiter. Respect only the server's bounded Retry-After, once, and
  // only in this explicitly disposable localhost GitHub Actions fixture.
  if (loginAttempt.status() === 429 && process.env.GITHUB_ACTIONS === 'true'
      && mutationSafe && /^http:\/\/(?:127\.0\.0\.1|localhost):8081\/?$/.test(baseUrl)) {
    const seconds = Number(loginAttempt.headers()['retry-after']);
    if (!Number.isInteger(seconds) || seconds < 1 || seconds > 300) {
      throw new Error('Sales E2E login returned missing or invalid Retry-After');
    }
    console.log('Sales CI login rate-limited; respecting Retry-After=' + seconds + ' once');
    await new Promise(resolve => setTimeout(resolve, (seconds + 1) * 1000));
    loginAttempt = await submitLogin();
  }
  if (![302, 303].includes(loginAttempt.status())) {
    throw new Error('Sales E2E authenticated login rejected: HTTP ' + loginAttempt.status());
  }
  await loginPage.waitForURL((url) => !url.pathname.startsWith('/auth/login'), { timeout: 25000 });
  storageState = await loginContext.storageState();
  await loginContext.close();
}
const assertOk = (response, label) => {
  if (!response || response.status() >= 400) throw new Error(`${label} returned ${response?.status() ?? 'no response'}`);
};
const waitMutation = (page, fragment, action, label, method = 'POST') => Promise.all([
  page.waitForResponse((response) => response.url().includes(fragment) && response.request().method() === method),
  action(),
]).then(async ([response]) => {
  if (!response || response.status() >= 400) {
    const body = response ? await response.text().catch(() => '') : '';
    throw new Error(`${label} returned ${response?.status() ?? 'no response'}: ${body.slice(0, 2000)}`);
  }
  return response;
});
const assertCount = async (locator, expected, label) => {
  const actual = await locator.count();
  if (actual !== expected) throw new Error(`${label}: expected ${expected}, got ${actual}`);
};
const eventually = async (check, label, timeoutMs = 20000, intervalMs = 500) => {
  const deadline = Date.now() + timeoutMs;
  let lastError = null;
  while (Date.now() < deadline) {
    try {
      if (await check()) return;
    } catch (error) {
      lastError = error;
    }
    await new Promise((resolve) => setTimeout(resolve, intervalMs));
  }
  throw new Error(label + (lastError ? ': ' + lastError.message : ''));
};

const salesPerformanceBudget = {
  navigationMs: 4500,
  transferBytes: 5 * 1024 * 1024,
  domNodes: 5000,
};

const assertPerformance = async (page, label) => {
  const metrics = await page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    const resources = performance.getEntriesByType('resource');
    return {
      navigationMs: Math.round(nav?.duration || 0),
      transferBytes: Math.round(
        (nav?.transferSize || 0)
        + resources.reduce((total, item) => total + (item.transferSize || 0), 0),
      ),
      domNodes: document.querySelectorAll('*').length,
    };
  });

  for (const [metric, limit] of Object.entries(salesPerformanceBudget)) {
    if (metrics[metric] > limit) {
      throw new Error(`${label}: ${metric}=${metrics[metric]} exceeds Sales cutover budget ${limit}`);
    }
  }
};

try {
  for (const profile of [
    { name: 'desktop', viewport: { width: 1440, height: 1000 }, mobile: false },
    { name: 'mobile', viewport: { width: 390, height: 844 }, mobile: true },
  ]) {
    const context = await browser.newContext({ viewport: profile.viewport, isMobile: profile.mobile, storageState });
    const page = await context.newPage();

    for (const path of ['/sales/dashboard', '/sales/leads']) {
      const response = await page.goto(absolute(path), { waitUntil: 'networkidle' });
      assertOk(response, `${profile.name}: ${path}`);
      await page.locator('.cos-shell[data-controller="workspace-shell"]').waitFor({ state: 'visible' });
      await assertPerformance(page, `${profile.name}: ${path}`);
    }

    for (const path of ['/sales/today', '/sales/pipeline']) {
      const response = await page.goto(absolute(path), { waitUntil: 'networkidle' });
      assertOk(response, `${profile.name}: ${path}`);
      await page.locator('.cos-shell[data-controller="workspace-shell"]').waitFor({ state: 'visible' });
      await assertPerformance(page, `${profile.name}: ${path}`);
    }

    await page.locator('[data-action="click->workspace-shell#openPalette"]').first().click();
    const canonicalInput = page.locator('[data-workspace-shell-target="paletteInput"]').first();
    await canonicalInput.fill('test');
    const searchResponse = page.waitForResponse((response) => response.url().includes('/workspace/search'));
    await canonicalInput.dispatchEvent('input');
    assertOk(await searchResponse, `${profile.name}: canonical workspace search`);
    await page.locator('[data-workspace-shell-target="searchFrame"]').waitFor({ state: 'visible' });

    const leadsResponse = await page.goto(absolute('/sales/leads'), { waitUntil: 'networkidle' });
    assertOk(leadsResponse, `${profile.name}: /sales/leads`);
    await page.locator('.cos-shell[data-controller="workspace-shell"]').waitFor({ state: 'visible' });
    await page.locator('[data-sales-surface="lead-list"]').waitFor({ state: 'visible' });
    await context.close();
  }

  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, storageState });
  const page = await context.newPage();

  assertOk(await page.goto(absolute('/sales/leads?status=new'), { waitUntil: 'networkidle' }), 'Lead Inbox');
  const leadQualify = page.locator('[data-lead-id] [data-sales-lead-status][data-status="qualified"]').first();
  if (!await leadQualify.count()) throw new Error('Mutation fixture requires at least one NEW lead.');
  const leadCard = leadQualify.locator('xpath=ancestor::*[@data-lead-id][1]');
  const leadId = await leadCard.getAttribute('data-lead-id');
  if (!leadId) throw new Error('Qualify fixture lead must expose data-lead-id.');
  // networkidle is not the same as a connected Stimulus controller. A click
  // before deferred AssetMapper modules initialize produces no PATCH request.
  await page.locator(`[data-lead-id="${leadId}"][data-sales-lead-ready="1"]`)
    .waitFor({ state: 'visible', timeout: 20000 });
  await waitMutation(page, `/api/v1/sales/leads/${leadId}`, () => leadQualify.click(), 'Qualify Lead', 'PATCH');
  assertOk(await page.goto(absolute('/sales/leads?status=qualified'), { waitUntil: 'networkidle' }), 'Qualified Lead postcondition');
  await assertCount(page.locator(`[data-lead-id="${leadId}"]`), 1, 'Qualified Lead must persist after reload');

  assertOk(await page.goto(absolute(`/sales/leads/${leadId}`), { waitUntil: 'networkidle' }), 'Lead Workspace');
  await page.locator('[data-sales-surface="lead-workspace"]').waitFor({ state: 'visible' });
  await assertPerformance(page, 'Lead Workspace');

  assertOk(await page.goto(absolute('/sales/today'), { waitUntil: 'networkidle' }), 'Sales Today');
  const complete = page.locator('[data-sales-activity-complete]').first();
  if (!await complete.count()) throw new Error('Mutation fixture requires at least one completable Sales activity.');
  const activityPanel = complete.locator('xpath=ancestor::*[@data-activity-id][1]');
  const activityId = await activityPanel.getAttribute('data-activity-id');
  if (!activityId) throw new Error('Completable activity must expose data-activity-id.');
  await waitMutation(page, '/activities/', () => complete.click(), 'Complete activity');
  assertOk(await page.reload({ waitUntil: 'networkidle' }), 'Completed activity postcondition');
  await assertCount(page.locator(`[data-activity-id="${activityId}"]`), 0, 'Completed activity must leave Today after reload');

  const approval = page.locator('[data-sales-approval] [data-decision="approve"]').first();
  if (!await approval.count()) throw new Error('Mutation fixture requires at least one pending approval assigned to the E2E user.');
  const approvalPanel = approval.locator('xpath=ancestor::*[@data-sales-approval][1]');
  const approvalId = await approvalPanel.getAttribute('data-approval-id');
  if (!approvalId) throw new Error('Pending approval must expose data-approval-id.');
  await waitMutation(page, `/api/v1/sales/approvals/${approvalId}/approve`, () => approval.click(), 'Approve COS action');
  assertOk(await page.reload({ waitUntil: 'networkidle' }), 'Approval postcondition');
  await assertCount(page.locator(`[data-sales-approval][data-approval-id="${approvalId}"]`), 0, 'Approved action must leave pending approvals after reload');

  assertOk(await page.goto(absolute('/sales/pipeline'), { waitUntil: 'networkidle' }), 'Sales Pipeline');
  const card = page.locator('[data-sales-deal-card]').filter({ hasText: 'UI Acceptance Deal' }).first();
  if (!await card.count()) throw new Error('Mutation fixture requires at least one Deal card.');
  const dealId = await card.getAttribute('data-deal-id');
  const sourceStage = await card.getAttribute('data-stage-id');
  if (!dealId || !sourceStage) throw new Error('Deal card must expose deal and stage ids.');
  const zones = page.locator('[data-sales-stage-dropzone]');
  let sourceIndex = -1;
  for (let index = 0; index < await zones.count(); index += 1) {
    if ((await zones.nth(index).getAttribute('data-stage-id')) === sourceStage) {
      sourceIndex = index;
      break;
    }
  }
  if (sourceIndex < 0 || sourceIndex + 1 >= await zones.count()) {
    throw new Error('Mutation fixture requires a non-terminal Deal stage with a next Pipeline stage.');
  }
  const targetZone = zones.nth(sourceIndex + 1);
  const targetStage = await targetZone.getAttribute('data-stage-id');
  if (!targetStage) throw new Error('Target Pipeline stage must expose data-stage-id.');
  await waitMutation(page, `/api/v1/sales/opportunities/${dealId}/stage`, () => card.dragTo(targetZone), 'Change Deal stage');
  assertOk(await page.reload({ waitUntil: 'networkidle' }), 'Deal stage postcondition');
  const movedCard = page.locator(`[data-sales-deal-card][data-deal-id="${dealId}"]`);
  await assertCount(movedCard, 1, 'Moved Deal must remain in Pipeline after reload');
  if ((await movedCard.getAttribute('data-stage-id')) !== targetStage) {
    throw new Error(`Deal ${dealId} did not persist target stage ${targetStage}.`);
  }

  const dealHref = await movedCard.locator('a[href^="/sales/deals/"]').first().getAttribute('href');
  if (!dealHref) throw new Error('Mutation fixture requires a Deal workspace link.');
  assertOk(await page.goto(absolute(dealHref), { waitUntil: 'networkidle' }), 'Deal workspace');
  await page.locator('[data-sales-deal-workspace]').waitFor({ state: 'visible' });

  const messageBody = `Sales E2E ${Date.now()}`;
  const messageForm = page.locator('form[data-sales-operation-form][data-operation="message"]');
  await messageForm.locator('select[name="channel"]').selectOption('WEB');
  await messageForm.locator('textarea[name="body"]').fill(messageBody);
  await waitMutation(page, `/api/v1/sales/opportunities/${dealId}/communications`, () => messageForm.locator('button').filter({ hasText: 'Send Message' }).click(), 'Send Message');
  await eventually(async () => {
    assertOk(await page.goto(absolute(dealHref), { waitUntil: 'networkidle' }), 'Message postcondition');
    return await page.locator('.cos-sales-message').filter({ hasText: messageBody }).count() === 1;
  }, 'Sent canonical WEB message must persist after async projection');

  await page.locator('#intelligence').waitFor({ state: 'visible' });
  // S5 security acceptance: a proposed AI action is observable but cannot
  // be executed/dismissed by bypassing Platform Workflow. Positive governed
  // execution is a separate S6 release gate, not an S5 success claim.
  const actionId = '33333333333333333333333333333333';
  const actionPanel = page.locator('[data-sales-action][data-action-id="' + actionId + '"]');
  await actionPanel.waitFor({ state: 'visible', timeout: 15000 });
  await assertCount(actionPanel.locator('[data-decision="execute"]'), 0, 'Unsafe direct execution control exposed');
  await assertCount(actionPanel.locator('[data-sales-governed-required]'), 1, 'Governed execution boundary missing');
  const csrf = await page.locator('[data-sales-deal-csrf-value]').first().getAttribute('data-sales-deal-csrf-value');
  if (!csrf) throw new Error('Authenticated fixture must expose CSRF token.');
  for (const decision of ['execute','dismiss']) {
    const denied = await page.request.post(absolute('/api/v1/sales/actions/' + actionId + '/' + decision), {
      headers: {'X-CSRF-Token': csrf, 'X-Idempotency-Key': 's5-denied-' + decision},
      data: {},
    });
    if (denied.status() !== 403) throw new Error('Ungoverned action ' + decision + ' was not denied: ' + denied.status());
  }
  assertOk(await page.reload({waitUntil:'networkidle'}), 'Denied action postcondition');
  await actionPanel.waitFor({state:'visible'});
  if (!(await actionPanel.innerText()).includes('PROPOSED')) throw new Error('Denied action changed native status.');

  await context.close();
  console.log(JSON.stringify({ ok: true, suite: 'Sales V0.6.8 Epic 2 Closure mutation E2E' }, null, 2));
} finally {
  await browser.close();
}
