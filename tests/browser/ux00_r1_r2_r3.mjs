import { chromium } from 'playwright-core';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { selectWorkspaceTheme, workspaceVisualMetrics } from './tabler_workspace_visual.mjs';

// Isolated COS UX-00 acceptance. This test is deliberately NOT runnable against
// an arbitrary URL or live tenant, because it performs real Property writes.
const base = process.env.UX00_E2E_BASE_URL || '';
const email = process.env.UX00_E2E_EMAIL || '';
const password = process.env.UX00_E2E_PASSWORD || '';
const chrome = process.env.CHROME_PATH || '';
const evidenceDir = 'tmp/ux00-r1-r2-r3';
const uid = String(process.env.GITHUB_RUN_ID || Date.now()).replace(/[^a-zA-Z0-9]/g, '').slice(-16);
const checks = [];
const add = (name, evidence = {}) => checks.push({ name, status: 'PASS', ...evidence });
const assert = (truth, why) => { if (!truth) throw new Error(why); };
const abs = (path) => new URL(path, base).toString();
const json = async (res, label, code = 200) => {
  const text = await res.text();
  assert(res.status() === code, label + ': HTTP ' + res.status() + ': ' + text.slice(0, 800));
  try { return JSON.parse(text); } catch { throw new Error(label + ': invalid JSON'); }
};
const login = async (context, user, pass) => {
  const page = await context.newPage();
  const visit = async () => {
    const response = await page.goto(abs('/auth/login'), { waitUntil: 'domcontentloaded' });
    assert(response?.status() === 200, 'Login form unavailable');
    await page.locator('input[name="email"]').fill(user);
    await page.locator('input[name="password"]').fill(pass);
  };
  const submit = async () => {
    const response = page.waitForResponse(r => new URL(r.url()).pathname === '/auth/login'
      && r.request().method() === 'POST', { timeout: 30000 });
    await page.locator('button[type="submit"]').click();
    return response;
  };
  await visit();
  let attempt = await submit();
  // Never bypass the actual 10-POST/300s auth limiter. Disposable localhost
  // GitHub CI may respect the server's bounded Retry-After exactly ONCE.
  if (attempt.status() === 429
      && process.env.GITHUB_ACTIONS === 'true'
      && process.env.UX00_E2E_MUTATION_SAFE === '1'
      && /^http:\/\/(?:127\.0\.0\.1|localhost):8081\/?$/.test(base)) {
    const seconds = Number(attempt.headers()['retry-after']);
    assert(Number.isInteger(seconds) && seconds >= 1 && seconds <= 300,
      'Unbounded or missing login Retry-After');
    console.log('UX-00 CI login rate-limited; respecting Retry-After=' + seconds + ' once');
    await new Promise(resolve => setTimeout(resolve, (seconds + 1) * 1000));
    await visit();
    attempt = await submit();
  }
  assert([302, 303].includes(attempt.status()),
    'Fixture login rejected HTTP ' + attempt.status() + ' for ' + user);
  await page.waitForURL(url => !url.pathname.startsWith('/auth/login'), { timeout: 30000 });
  return page;
};
const authToken = async page => {
  const value = await page.locator('input[name="csrf_token"]').first().inputValue();
  assert(value.length > 10, 'Missing authenticated session CSRF token');
  return value;
};
const invoke = async (ctx, id, input, csrf, key = '') => json(
  await ctx.request.post(abs('/api/v1/capabilities/' + id + '/invoke'), {
    data: input,
    headers: { 'X-CSRF-Token': csrf, ...(key ? { 'X-Idempotency-Key': key } : {}) },
    maxRedirects: 0,
  }),
  'Capability ' + id,
);
const sqlExecute = (query) => execFileSync('docker', [
  'compose', 'exec', '-T', 'mysql', 'mysql', '-N', '-s',
  '-u' + (process.env.MYSQL_USER || 'cos'),
  '-p' + (process.env.MYSQL_PASSWORD || ''),
  process.env.MYSQL_DATABASE || 'cos', '-e', query,
], { encoding: 'utf8', timeout: 15000 }).trim();

const sqlCount = (assetId) => {
  assert(/^PROP-[A-F0-9]{20}$/.test(assetId), 'Unsafe asset reference');
  const user = process.env.MYSQL_USER || 'cos';
  const pass = process.env.MYSQL_PASSWORD || '';
  const db = process.env.MYSQL_DATABASE || 'cos';
  const query = "SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='default' AND asset_id='" + assetId + "'";
  const stdout = execFileSync('docker', [
    'compose', 'exec', '-T', 'mysql', 'mysql', '-N', '-s',
    '-u' + user, '-p' + pass, db, '-e', query,
  ], { encoding: 'utf8', timeout: 15000 });
  const value = stdout.trim();
  assert(/^\d+$/.test(value), 'Cannot verify exact native Property row count: ' + value);
  return Number(value);
};

if (process.env.UX00_E2E_MUTATION_SAFE !== '1'
  || !/^http:\/\/(127\.0\.0\.1|localhost):8081\/?$/.test(base)
  || !email || !password) {
  throw new Error('UX-00 acceptance requires explicit mutation-safe localhost CI fixtures and a disposable authenticated fixture.');
}

mkdirSync(evidenceDir, { recursive: true });
const browser = await chromium.launch({ headless: true, ...(chrome ? { executablePath: chrome } : {}) });
let admin, page;
let assetId = '', batchId = '', planId = '';
try {
  const componentEvidence=JSON.parse(execFileSync('docker',[
    'compose','exec','-T','-e','UX04_COMPONENT_FIXTURE_SAFE=1','php','php','tests/cuw_adaptive_page_contract.php',
  ],{encoding:'utf8',timeout:45000}).trim());
  assert(componentEvidence.checks?.length===4
    && componentEvidence.checks.every(check=>check.status==='PASS'),
    'UX04: real SSR component contract did not pass');
  writeFileSync(evidenceDir+'/ux04-component.json',JSON.stringify(componentEvidence,null,2)+'\n');
  add('UX04.ssr_component_contract',{checks:componentEvidence.checks});
  admin = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  page = await login(admin, email, password);

  // R1. The authenticated capability QueryBus exists and is tenant-scoped.
  const capabilityPage = await page.goto(abs('/workspace/capabilities'), { waitUntil: 'networkidle' });
  if (capabilityPage?.status() !== 200) {
    const responseText = (await page.locator('body').innerText().catch(() => '')).slice(0, 1300);
    throw new Error('R1/R2 Capability workspace HTTP ' + (capabilityPage?.status() ?? 'none')
      + ' URL ' + page.url() + ' BODY ' + responseText);
  }
  const csrf = await authToken(page);

  // The current AccountAuthenticationService is explicitly pinned to
  // COS_ORGANIZATION_ID=default, so a second tenant CANNOT log into this
  // one-host fixture. Seed a native *foreign* Asset+available Inventory
  // instead, and demand that all authenticated default-tenant reads deny it.
  // This is a real two-tenant DB boundary test, not a two-login UI claim.
  const foreignAssetId = 'PROP-' + uid.padStart(20, '0').slice(-20);
  const foreignInventoryId = 'INV-' + uid.padStart(20, '0').slice(-20);
  sqlExecute("INSERT INTO tn_property_assets (organization_id,asset_id,kind,type_code,lifecycle) "
    + "VALUES ('foreign-tenant','" + foreignAssetId + "','residential','house','unknown')");
  sqlExecute("INSERT INTO tn_property_inventory_items "
    + "(organization_id,inventory_id,asset_id,transaction_type,status,price_amount,price_currency) "
    + "VALUES ('foreign-tenant','" + foreignInventoryId + "','" + foreignAssetId
    + "','sale','available',100000,'USD')");
  const initialSearch = await invoke(admin, 'property.asset.search', { q: 'ux00-nothing-' + uid }, csrf);
  assert(initialSearch.ok === true && Array.isArray(initialSearch.data?.items)
    && initialSearch.data?.pagination?.total === 0, 'R1: empty typed Property Query is broken');
  const forge = await admin.request.post(abs('/api/v1/capabilities/property.asset.search/invoke'), {
    data: { q: foreignAssetId, organization_id: 'foreign-tenant' },
    headers: { 'X-CSRF-Token': csrf }, maxRedirects: 0,
  });
  assert(forge.status() === 422, 'R1: tenant override was accepted by Search');
  add('R1.empty_query_and_scope_override_denied', { mode: 'real tenant-scoped QueryBus' });

  // R2. The only UI writer is the manager form calling the canonical Domain Gateway.
  const form = page.locator('form[action="/workspace/capabilities/property/create"]');
  assert(await form.count() === 1, 'R2: Property UI create form is missing');
  const key = await form.locator('input[name="idempotency_key"]').inputValue();
  const badCsrf = await admin.request.post(abs('/workspace/capabilities/property/create'), {
    form: { csrf_token: 'bad-token', idempotency_key: 'ux00-invalid-' + uid,
      type_code: 'house', city: 'Львів', address: 'UX00 invalid ' + uid },
    maxRedirects: 0,
  });
  assert([400, 403].includes(badCsrf.status()),
    'R2: invalid CSRF did not fail closed: HTTP ' + badCsrf.status()
      + ' body=' + (await badCsrf.text()).slice(0, 300));
  add('R2.csrf_fail_closed', { denied_status: badCsrf.status() });

  const city = 'Львів';
  const address = 'UX00 browser ' + uid;
  const input = { csrf_token: csrf, idempotency_key: key,
    type_code: 'house', city, address, region: 'Львівська', area_total: '85.5' };
  await form.locator('input[name="type_code"]').fill(input.type_code);
  await form.locator('input[name="city"]').fill(city);
  await form.locator('input[name="address"]').fill(address);
  await form.locator('input[name="region"]').fill(input.region);
  await form.locator('input[name="area_total"]').fill(input.area_total);
  const nativeCommandResponse = page.waitForResponse(r =>
    new URL(r.url()).pathname === '/workspace/capabilities/property/create'
    && r.request().method() === 'POST');
  await Promise.all([
    page.waitForURL((url) => url.pathname === '/workspace/capabilities'
      && url.searchParams.has('reference'), { timeout: 30000 }),
    form.locator('button[type="submit"]').click(),
  ]);
  assetId = new URL(page.url()).searchParams.get('reference') || '';
  assert(/^PROP-[A-F0-9]{20}$/.test(assetId), 'R2: invalid created Property Asset ID');
  await page.locator('.cos-alert--success').first().waitFor({ state: 'visible', timeout: 15000 });
  const read = await invoke(admin, 'property.asset.get', { reference: assetId }, csrf);
  assert(read.ok === true && read.data?.property?.asset_id === assetId
    && read.data.property.type_code === 'house', 'R2: independent native readback failed');
  assert(sqlCount(assetId) === 1, 'R2: initial create produced !=1 native Property row');
  const httpCorrelation=(await nativeCommandResponse).headers()['x-correlation-id'] || '';
  assert(/^[a-f0-9]{32}$/.test(httpCorrelation),'S5: missing command request correlation');
  assert(Number(sqlExecute("SELECT COUNT(*) FROM cos_audit_log WHERE organization_id='default' AND subject_id='"+assetId+"' AND correlation_id='"+httpCorrelation+"'"))>=1,
    'S5: HTTP command correlation did not reach native audit');
  add('S5.http_command_native_audit_correlation',{asset_id:assetId,correlation_id:httpCorrelation});
  add('R2.browser_create_native_readback', { asset_id: assetId });

  // Same idempotency key MUST NOT create a second row and must keep visible
  // independent-read confirmation, including on the replay response shape.
  const replay = await admin.request.post(abs('/workspace/capabilities/property/create'), {
    form: input, maxRedirects: 0,
  });
  assert(replay.status() === 303, 'R2: replay unexpected HTTP ' + replay.status());
  const replayUrl = new URL(replay.headers()['location'] || '', base);
  assert(replayUrl.searchParams.get('reference') === assetId,
    'R2: same-key replay lost verified original Property reference');
  assert(sqlCount(assetId) === 1, 'R2: replay wrote duplicate native Property row');
  add('R2.replay_exactly_once', { asset_id: assetId, native_rows: 1 });

  // R1 positive read and search. Property Assets only enter the canonical
  // search when an Inventory item is available; do not fake a search result.
  const inventoryCreate = await json(
    await admin.request.post(abs('/api/v1/properties/' + assetId + '/inventory'), {
      data: { transaction_type: 'sale', status: 'available',
        price_amount: 100000, price_currency: 'USD' },
      headers: { 'X-CSRF-Token': csrf, 'X-Idempotency-Key': 'ux00-inventory-' + uid },
      maxRedirects: 0,
    }), 'R1 available inventory fixture', 201,
  );
  assert(inventoryCreate.ok === true && inventoryCreate.data?.property_asset_id === assetId,
    'R1: cannot register searchable available Inventory');
  const found = await invoke(admin, 'property.asset.search', { q: assetId, page: 1, per_page: 10 }, csrf);
  assert(found.ok === true && found.data.pagination.total === 1
    && found.data.items.length === 1
    && found.data.items[0].property.asset_id === assetId,
  'R1: typed tenant search cannot find newly created available Property');
  const direct = await json(await admin.request.get(abs('/api/v1/properties/' + assetId)),
    'R1 direct Property API read');
  assert(direct.ok && direct.data?.property?.asset_id === assetId,
    'R1: native Property API read mismatch');
  const foreignGet = await invoke(admin, 'property.asset.get', { reference: foreignAssetId }, csrf);
  assert(foreignGet.ok && foreignGet.data === null, 'R1: typed Get leaked another tenant Property');
  const foreignSearch = await invoke(admin, 'property.asset.search', { q: foreignAssetId }, csrf);
  assert(foreignSearch.ok && foreignSearch.data?.pagination?.total === 0,
    'R1: typed Search leaked another tenant available Inventory');
  const foreignDirect = await admin.request.get(abs('/api/v1/properties/' + foreignAssetId));
  assert(foreignDirect.status() === 404, 'R1: direct API leaked foreign tenant Asset');
  await page.goto(abs('/workspace/capabilities?reference=' + foreignAssetId));
  assert(await page.locator('.cos-alert--success').count() === 0,
    'R1: browser displayed verified Property belonging to another tenant');
  add('R1.positive_search_read_and_foreign_tenant_db_denial',
    { asset_id: assetId, foreign_asset: foreignAssetId });

  // S1-M: Mobile is a real read-only Property UI, not merely a resized
  // desktop screenshot. No new Command, Action, Run, or native write.
  await page.setViewportSize({ width: 390, height: 844 });
  const mobileRead = await page.goto(abs('/workspace/capabilities?reference=' + assetId),
    { waitUntil: 'networkidle' });
  assert(mobileRead?.status() === 200, 'S1-M: native Property mobile read unavailable');
  const mobileVerified = page.locator('.cos-alert--success').first();
  assert(await mobileVerified.isVisible()
    && (await mobileVerified.innerText()).includes(assetId),
    'S1-M: mobile read lacks actual tenant-scoped Property evidence');
  const mobileForm = page.locator('form[action="/workspace/capabilities/property/create"]');
  const mobileSubmit = mobileForm.locator('button[type="submit"]');
  assert(await mobileForm.isVisible() && await mobileSubmit.isVisible(),
    'S1-M: mobile Property action entry cannot be reached');
  const mobileGeometry = await mobileSubmit.evaluate((element) => {
    const rect = element.getBoundingClientRect();
    return { left: rect.left, right: rect.right, width: window.innerWidth };
  });
  assert(mobileGeometry.left >= -1 && mobileGeometry.right <= mobileGeometry.width + 1,
    'S1-M: primary action is horizontally clipped on mobile');
  assert(sqlCount(assetId) === 1, 'S1-M: mobile reading created a native Property duplicate');
  await page.screenshot({ path: evidenceDir + '/property-mobile-read.png',
    animations: 'disabled' });
  add('S1.mobile_verified_property_read_and_action_access', {
    asset_id: assetId, viewport: '390x844', native_rows: 1,
  });
  await page.setViewportSize({ width: 1440, height: 1000 });

  // S2-N: An authenticated non-manager with a legitimate session and valid
  // CSRF must not reach the manager-only UI/API or write native Property.
  const restrictedEmail = process.env.UX00_E2E_RESTRICTED_EMAIL || '';
  const restrictedPassword = process.env.UX00_E2E_RESTRICTED_PASSWORD || '';
  assert(restrictedEmail && restrictedPassword, 'S2-N: missing restricted fixture');
  let restrictedStorage, restrictedCsrf;
  const restrictedCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
  try {
    const restrictedPage = await login(restrictedCtx, restrictedEmail, restrictedPassword);
    const access = await restrictedPage.goto(abs('/account/access'), { waitUntil: 'networkidle' });
    assert(access?.status() === 200, 'S2-N: buyer account lacks legitimate account access');
    const buyerToken = await restrictedPage.locator('input[name="csrf_token"]').first().inputValue();
    assert(buyerToken.length > 10, 'S2-N: no valid buyer-session CSRF token');
    restrictedStorage=await restrictedCtx.storageState();
    restrictedCsrf=buyerToken;
    const deniedPage = await restrictedCtx.request.get(abs('/workspace/capabilities'));
    const deniedCatalog = await restrictedCtx.request.get(abs('/api/v1/capabilities'));
    assert(deniedPage.status() === 403 && deniedCatalog.status() === 403,
      'S2-N: buyer can read restricted Capability inventory/UI');
    add('S2.restricted_buyer_inventory_and_workspace_denied', {
      role: 'buyer', html: deniedPage.status(), api: deniedCatalog.status(),
    });

    const nativeBefore = Number(sqlExecute(
      "SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='default'"));
    assert(Number.isInteger(nativeBefore) && nativeBefore >= 1,
      'S2-N: native Property baseline invalid');
    const deniedMutation = await restrictedCtx.request.post(
      abs('/api/v1/capabilities/property.asset.create/invoke'), {
        data: { type_code: 'house', city: 'Львів', address: 'UX00 forbidden ' + uid },
        headers: {
          'X-CSRF-Token': buyerToken, 'X-Idempotency-Key': 'ux00-restricted-' + uid,
        },
        maxRedirects: 0,
      });
    const deniedResult = await deniedMutation.json();
    // /api/v1 is guarded by ROLE_MANAGER at Symfony access_control,
    // while the human Web form independently checks Domain Gateway policy.
    assert(deniedMutation.status() === 403
      && deniedResult.ok === false,
      'S2-N: buyer API mutation escaped Symfony role access control');
    const deniedForm = await restrictedCtx.request.post(
      abs('/workspace/capabilities/property/create'), {
        form: {
          csrf_token: buyerToken, idempotency_key: 'ux00-restricted-ui-' + uid,
          type_code: 'house', city: 'Львів', address: 'UX00 forbidden UI ' + uid,
        },
        maxRedirects: 0,
      });
    assert(deniedForm.status() === 303
      && (deniedForm.headers()['location'] || '').includes('notice=invalid'),
      'S2-N: buyer UI mutation did not fail closed through canonical Gateway');
    const nativeAfter = Number(sqlExecute(
      "SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='default'"));
    assert(nativeAfter === nativeBefore,
      'S2-N: restricted buyer wrote Property despite authenticated denial');
    add('S2.restricted_buyer_valid_csrf_no_native_write', {
      role: 'buyer', api_status: 403, form_status: 303, native_delta: 0,
    });

    // UX03 negative UI+saved view: valid buyer session and valid CSRF do not
    // gain manager Workspace or session preference write authority.
    const deniedUx03 = await restrictedCtx.request.get(
      abs('/workspace/unified/business/property.asset'));
    const deniedSavedView = await restrictedCtx.request.post(
      abs('/workspace/unified/business/property.asset/views'), {
        form:{csrf_token:buyerToken,operation:'save',name:'Forbidden buyer view',
          q:assetId,view:'cards',sort:'relevance'},
        maxRedirects:0,
      });
    const deniedAdaptive=await restrictedCtx.request.post(abs('/workspace/unified'),{
      form:{csrf_token:buyerToken,mode:'expert'},maxRedirects:0,
    });
    assert(deniedAdaptive.status()===403,'UX04: buyer preference write escaped Workspace authorization');
    assert(deniedUx03.status()===403 && deniedSavedView.status()===403,
      'UX03: buyer role escaped Business Workspace or saved-view ACL');
    assert(Number(sqlExecute(
      "SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='default'"))
      === nativeBefore,
      'UX03: denied buyer view mutated native Property rows');
    add('UX03.restricted_buyer_workspace_and_view_denied',
      {html_status:403,preference_post_status:403,native_delta:0});
  } finally {
    await restrictedCtx.close();
  }

  // UX-01 uses the existing authenticated shell and true Application-backed
  // global search; visiting it must be read-only and tenant-scoped.
  const home = await page.goto(abs('/workspace/unified?q=' + assetId),
    { waitUntil: 'networkidle' });
  assert(home?.status() === 200, 'UX01: unified Home not accessible to manager');
  assert(await page.locator('[data-cos-unified-home]').count() === 1,
    'UX01: no canonical Unified Workspace shell');
  assert(await page.locator('[data-cos-provider-workspaces] [data-cos-provider-workspace]').count() > 0,
    'UX01: no active registered Domain Workspace context');
  const sourceHit = page.locator('.cos-uw__result').filter({ hasText: assetId });
  assert(await sourceHit.count() > 0,
    'UX01: real tenant-bound Property Query not visible in Unified Home');
  assert(sqlCount(assetId) === 1,
    'UX01: read-only unified Home unexpectedly wrote native Property');
  add('UX01.real_provider_search_and_canonical_shell', { asset_id: assetId, native_delta: 0 });

  // UX-01 real responsive/dark/density UI, using the already-installed
  // Appearance Stimulus controller rather than another frontend app.
  await page.setViewportSize({width:390,height:844});
  const ux01mobile=await page.goto(abs('/workspace/unified?q='+assetId),
    {waitUntil:'networkidle'});
  assert(ux01mobile?.status()===200
    && await page.locator('[data-cos-unified-home]').count()===1,
    'UX01: mobile canonical Shell unavailable');
  const ux01Overflow=await page.evaluate(()=>Math.max(
    document.documentElement.scrollWidth,document.body.scrollWidth,
  )-document.documentElement.clientWidth);
  assert(ux01Overflow<=2,'UX01: mobile Shell overflow '+ux01Overflow);
  await page.locator('button[data-action="click->appearance#setTheme"][data-theme="dark"]').click();
  await page.waitForFunction(()=>document.documentElement.dataset.cosTheme==='dark');
  await page.locator('button[data-action="click->appearance#setDensity"][data-density="compact"]').click();
  await page.waitForFunction(()=>document.documentElement.dataset.cosDensity==='compact');
  await page.screenshot({path:evidenceDir+'/ux01-mobile-dark-compact.png',animations:'disabled'});
  add('UX01.mobile_dark_compact_real_shell',
    {viewport:'390x844',overflow:ux01Overflow,theme:'dark',density:'compact'});
  // Canonical global keyboard palette: keyboard open, input focus,
  // Escape closes and restores focus to the invoking control.
  await page.setViewportSize({width:1440,height:1000});
  const paletteTrigger=page.locator('.cos-shell__search-trigger');
  await paletteTrigger.focus();
  await page.keyboard.press('Control+k');
  const palette=page.locator('#cos-command-palette');
  await page.waitForFunction(()=>document.querySelector('.cos-command__input')===document.activeElement);
  assert(!(await palette.isHidden())
    && await page.locator('.cos-command__input').evaluate(
      el => el === document.activeElement),
    'UX01: global keyboard palette did not focus search input');
  await page.keyboard.press('Escape');
  assert(await palette.isHidden()
    && await paletteTrigger.evaluate(el => el === document.activeElement),
    'UX01: global palette did not close and restore focus');
  add('UX01.keyboard_palette_focus_restoration',{shortcut:'Ctrl+K',escape:true});
  const locale=page.locator('#cos-shell-locale');
  await locale.selectOption('en');
  await page.waitForFunction(()=>document.documentElement.lang==='en');
  assert((await page.locator('[data-cos-unified-home] h1').innerText()).trim()==='My Workspaces',
    'UX01: server locale changed but Unified screen stayed Ukrainian');
  assert((await page.locator('[data-cos-provider-workspaces]').innerText())
    .includes('Property Workspace'),'UX01: Domain Workspace label not localized');
  assert((await page.locator('[data-cos-adaptive-mode] button[value="expert"]').innerText()).trim()==='Expert',
    'UX04: separate English translation catalog not resolved');
  assert(await page.locator('link[rel="stylesheet"][href*="cuw-adaptive"]').count()===1,
    'UX04: dedicated stylesheet missing');
  await page.locator('#cos-shell-locale').selectOption('uk');
  await page.waitForFunction(()=>document.documentElement.lang==='uk');
  assert((await page.locator('[data-cos-unified-home] h1').innerText()).trim()==='Мої робочі простори',
    'UX01: Ukrainian locale not restored');
  assert((await page.locator('[data-cos-adaptive-mode] button[value="expert"]').innerText()).trim()==='Експерт',
    'UX04: separate Ukrainian translation catalog not resolved');
  add('UX04.dedicated_localized_assets',{locales:['en','uk']});
  add('UX01.english_ukrainian_locale_real_server_switch',{locales:['en','uk']});
  await page.locator('button[data-action="click->appearance#setTheme"][data-theme="light"]').click();
  await page.waitForFunction(()=>document.documentElement.dataset.cosTheme==='light');
  await page.setViewportSize({width:1440,height:1000});
  await page.goto(abs('/workspace/capabilities'), { waitUntil: 'networkidle' });

  // UX02: read-only typed Query through canonical Gateway and a human
  // action form that POSTs exclusively to the existing CSRF writer.
  const queryPage = await page.goto(abs('/workspace/unified/property?q=' + assetId),
    { waitUntil: 'networkidle' });
  assert(queryPage?.status() === 200, 'UX02: typed Property search page unavailable');
  assert(await page.locator('[data-cos-property-results]').count() === 1
      && await page.locator('[data-cos-property-results] a[href*="reference=' + assetId + '"]').count() === 1,
      'UX02: actual typed Property Query item missing');
  const detailPage = await page.goto(abs('/workspace/unified/property?reference=' + assetId),
    { waitUntil: 'networkidle' });
  assert(detailPage?.status() === 200
      && await page.locator('[data-cos-native-property="' + assetId + '"]').count() === 1,
      'UX02: tenant-bound native Property Get readback absent');
  // UX-04: canonical readback must survive mode changes, reload and a
  // persisted per-section expansion; no Property mutation or implicit Run.
  const ux04Detail='/workspace/unified/property?reference='+assetId;
  const modeForm=page.locator('[data-cos-adaptive-mode]');
  const invalidMode=await admin.request.post(abs(ux04Detail),{
    form:{csrf_token:csrf,mode:'administrator'},maxRedirects:0,
  });
  const invalidCsrf=await admin.request.post(abs(ux04Detail),{
    form:{csrf_token:'invalid',mode:'expert'},maxRedirects:0,
  });
  const spoofedSection=await admin.request.post(abs(ux04Detail),{
    form:{csrf_token:csrf,section:'ux.private',expand:'1'},maxRedirects:0,
  });
  const forgedIdentity=await admin.request.post(abs(ux04Detail),{
    form:{csrf_token:csrf,mode:'expert',organization_id:'foreign-tenant',user_id:'other'},maxRedirects:0,
  });
  assert(invalidMode.status()===422 && invalidCsrf.status()===403 && spoofedSection.status()===422
      && forgedIdentity.status()===422,
    'UX04: invalid mode, CSRF or unauthorized section accepted');
  for (const mode of ['result','process','expert','result']) {
    const modeButton=modeForm.locator('button[name="mode"][value="'+mode+'"]');
    await modeButton.focus();
    await page.keyboard.press('Enter');
    await page.waitForURL(url=>url.hash==='#cos-adaptive-mode-'+mode);
    await page.waitForLoadState('networkidle');
    assert(await modeButton.getAttribute('aria-pressed')==='true'
      && await modeButton.evaluate(el=>document.activeElement===el),
      'UX04: keyboard mode activation did not restore focus or selected state');
    assert(await page.locator('[data-cos-adaptive][data-experience-mode="'+mode+'"]').count()===1,
      'UX04: mode was not persisted');
    assert(await page.locator('[data-cos-native-property="'+assetId+'"]').count()===1 && sqlCount(assetId)===1,
      'UX04: mode changed canonical entity or wrote Property');
    assert((await page.locator('[data-cos-expert-ids]').count()>0)===(mode==='expert'),
      'UX04: query diagnostic disclosure incorrect');
  }
  // Same actor IDs in another tenant must never affect the active tenant.
  // Clone only identities from disposable CI, not their actual preferences.
  const ux04ForeignTenant='ux04-isolation-'+uid;
  const scopedProfiles=" FROM cos_experience_profiles WHERE organization_id='"+ux04ForeignTenant+"'";
  sqlExecute("INSERT INTO cos_experience_profiles (organization_id,user_id,default_mode,profile_version,settings_json,updated_at) "
    + "SELECT '"+ux04ForeignTenant+"',user_id,'expert',1,JSON_OBJECT('schema_version','1.0.0'),NOW(6) "
    + "FROM cos_experience_profiles WHERE organization_id='default'");
  const foreignProfiles=sqlExecute("SELECT COUNT(*)"+scopedProfiles);
  assert(Number(foreignProfiles)>0,'UX04: missing real profile fixture');
  sqlExecute("INSERT INTO cos_workspace_experience_states "
    + "(organization_id,user_id,workspace_key,entity_key,selected_mode,state_version,state_json,updated_at) "
    + "SELECT organization_id,user_id,'unified.property','"+assetId+"','expert',1,"
    + "JSON_OBJECT('schema_version','1.0.0','expanded_sections',JSON_ARRAY('property.identifier')),NOW(6)"+scopedProfiles);
  await page.reload({waitUntil:'networkidle'});
  assert(await page.locator('[data-cos-adaptive][data-experience-mode="result"]').count()===1
    && await page.locator('[data-cos-expert-ids]').count()===0,
    'UX04: same actor ID leaked foreign tenant profile or entity expansion');
  const resultButton=modeForm.locator('button[value="result"]');
  await resultButton.click();
  await page.waitForLoadState('networkidle');
  const expand=page.locator('[data-cos-section-toggle="property.identifier"]');
  await expand.focus();
  await page.keyboard.press('Space');
  await page.waitForURL(url=>url.hash==='#cos-adaptive-section-property.identifier');
  await page.waitForLoadState('networkidle');
  assert(await expand.getAttribute('aria-expanded')==='true'
    && await expand.evaluate(el=>document.activeElement===el),
    'UX04: keyboard section expansion did not restore focus or expansion state');
  await page.screenshot({path:evidenceDir+'/ux04-keyboard-expansion.png',fullPage:true});
  await page.reload({waitUntil:'networkidle'});
  assert(await page.locator('[data-cos-adaptive][data-experience-mode="result"]').count()===1
    && await page.locator('[data-cos-expert-ids]').count()===1,
    'UX04: explicit expansion did not persist independently of mode');
  await expand.click();
  await page.waitForLoadState('networkidle');
  assert(await page.locator('[data-cos-expert-ids]').count()===0,
    'UX04: expansion collapse failed');
  assert(sqlExecute("SELECT COUNT(*)"+scopedProfiles+" AND default_mode='expert' AND profile_version=1")===foreignProfiles
    && sqlExecute("SELECT COUNT(*) FROM cos_workspace_experience_states WHERE organization_id='"+ux04ForeignTenant
      +"' AND selected_mode='expert' AND state_version=1 AND JSON_CONTAINS(state_json,JSON_QUOTE('property.identifier'),'$.expanded_sections')")===foreignProfiles,
    'UX04: active actor changed another tenant preference rows');
  sqlExecute("DELETE FROM cos_workspace_experience_states WHERE organization_id='"+ux04ForeignTenant+"'");
  sqlExecute("DELETE FROM cos_experience_profiles WHERE organization_id='"+ux04ForeignTenant+"'");
  add('UX04.same_actor_id_tenant_preference_isolation',{foreign_profiles:Number(foreignProfiles)});
  add('UX04.keyboard_focus_and_aria',{mode:'Enter',section:'Space'});
  add('UX04.query_modes_preference_expansion_security',{asset_id:assetId,native_rows:1});

  const actionPage = await page.goto(abs('/workspace/unified/actions'), { waitUntil: 'networkidle' });
  assert(actionPage?.status() === 200
      && await page.locator('form[action="/workspace/capabilities/property/create"]').count() === 1,
      'UX02: human Action not mapped to existing canonical form');
  assert(sqlCount(assetId)===1, 'UX02: reads mutated native Property');
  add('UX02.typed_read_and_canonical_human_form', {asset_id:assetId,native_rows:1});

  // R2 through the Unified form and the EXISTING canonical human Command,
  // with genuine native Domain readback and same idempotency key replay.
  for (const mode of ['process','expert','result']) {
    await page.locator('[data-cos-adaptive-mode] button[value="'+mode+'"]').click();
    await page.waitForLoadState('networkidle');
    assert(await page.locator('[data-cos-adaptive][data-experience-mode="'+mode+'"]').count()===1
      && await page.locator('form[action="/workspace/capabilities/property/create"]').count()===1,
      'UX04: presentation mode changed authorized human action availability');
    assert(await page.locator('[data-cos-adaptive-trigger="approval_required"]').isVisible(),
      'UX04: approval gate disappeared in '+mode);
    await page.screenshot({path:evidenceDir+'/ux04-actions-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
  const unifiedForm = page.locator('form[action="/workspace/capabilities/property/create"]');
  const unifiedKey = await unifiedForm.locator('input[name="idempotency_key"]').inputValue();
  const unifiedAddress = 'UX02 human form '+uid;
  await unifiedForm.locator('input[name="type_code"]').fill('house');
  await unifiedForm.locator('input[name="city"]').fill('Львів');
  await unifiedForm.locator('input[name="address"]').fill(unifiedAddress);
  await Promise.all([
    page.waitForURL(url => url.pathname==='/workspace/unified/property'
      && url.searchParams.has('reference'),{timeout:30000}),
    unifiedForm.locator('button[type="submit"]').click(),
  ]);
  const unifiedAssetId=new URL(page.url()).searchParams.get('reference')||'';
  assert(/^PROP-[A-F0-9]{20}$/.test(unifiedAssetId)
    && await page.locator('[data-cos-native-property="'+unifiedAssetId+'"]').count()===1
    && sqlCount(unifiedAssetId)===1,
    'UX02: human Command lacked verified native Domain readback');
  const unifiedReplay=await admin.request.post(
    abs('/workspace/capabilities/property/create'),{
      form:{csrf_token:csrf,idempotency_key:unifiedKey,return_to:'unified',
        type_code:'house',city:'Львів',address:unifiedAddress},maxRedirects:0,
    });
  assert(unifiedReplay.status()===303
    && new URL(unifiedReplay.headers()['location']||'',base)
       .searchParams.get('reference')===unifiedAssetId
    && sqlCount(unifiedAssetId)===1,
    'UX02: same key replay duplicated or lost Property reference');
  add('UX02.human_unified_form_native_receipt_and_replay',
    {asset_id:unifiedAssetId,native_rows:1});
  await page.locator('#cos-shell-locale').selectOption('en');
  await page.waitForFunction(()=>document.documentElement.lang==='en');
  assert((await page.locator('[data-cos-unified-property-query] h1').innerText())
      .trim()==='Find a property',
      'UX02: actual Property Query page not localized EN');
  await page.locator('#cos-shell-locale').selectOption('uk');
  await page.waitForFunction(()=>document.documentElement.lang==='uk');
  add('UX02.english_property_query_and_restore_uk',{locales:['en','uk']});
  await page.goto(abs('/workspace/capabilities'), { waitUntil: 'networkidle' });

  const checkLocalWorkspaceNavigation=async(workspace,expectedCount)=>{
    const nav=page.locator('[data-cos-local-workspaces]');
    assert(await nav.count()===1,'Local Domain navigation missing: '+workspace);
    const ids=await nav.locator('[data-cos-local-workspace]').evaluateAll(links=>links.map(a=>a.dataset.cosLocalWorkspace));
    const prefix=workspace.split('.')[0]+'.';
    assert(ids.length===expectedCount&&new Set(ids).size===ids.length&&ids.every(id=>id.startsWith(prefix)),
      'Unscoped/duplicate Domain tabs: '+workspace+' '+ids.join(','));
    assert(await nav.locator('[aria-current="page"][data-cos-local-workspace="'+workspace+'"]').count()===1,
      'Local navigation current page missing: '+workspace);
    const directory=page.locator('[data-cos-unified-business] header a[href="/workspace/unified"]');
    assert(await directory.count()===1,'Global context directory inaccessible: '+workspace);
    const disclosure=page.locator('[data-cos-local-workspaces-disclosure]');
    if(expectedCount>8){
      assert(await disclosure.count()===1&&!(await nav.isVisible()),'Long Domain index must be collapsed: '+workspace);
      await disclosure.locator('summary').click();
      assert(await nav.isVisible(),'Domain index cannot be opened: '+workspace);
      await disclosure.locator('summary').click();
      assert(!(await nav.isVisible()),'Domain index cannot be collapsed: '+workspace);
    }else assert(await nav.isVisible(),'Short local navigation is hidden: '+workspace);
    add('G3.local_domain_navigation.'+workspace,{workspaces:ids,collapsed:expectedCount>8});
  };

  // UX-03: registered provider composed Sales and Property, no entity
  // accepted from client until a tenant-bound SearchResult proves ownership.
  const business = await page.goto(abs('/workspace/unified/business/property.asset?q=' + assetId),
    { waitUntil: 'networkidle' });
  assert(business?.status() === 200
      && await page.locator('[data-cos-unified-business][data-workspace-id="property.asset"]').count() === 1,
      'UX03: Property provider composition unavailable');
  await checkLocalWorkspaceNavigation('property.asset',4);
  const nativeEntity = page.locator('[data-entity-ref="property.asset:' + assetId + '"]');
  assert(await nativeEntity.count() === 1,
      'UX03: canonical tenant-bound Property EntityRef missing');
  const selectedBusiness = await page.goto(abs('/workspace/unified/business/property.asset?q='
      + assetId + '&selected=property.asset:' + assetId), { waitUntil: 'networkidle' });
  assert(selectedBusiness?.status() === 200
      && await page.locator('[data-cos-selected-entity="property.asset:' + assetId + '"]').count() === 1,
      'UX03: verified Property entity detail cannot compose');
  assert(await page.locator('[data-cos-selected-entity] [data-cos-business-summary] .cos-entity-summary__item').count()>0,
    'UX03: selected real Property Asset has no verified canonical summary');
  add('UX03.real_tenant_property_entity_summary',{asset_id:assetId});
  const foreignBusiness = await page.goto(abs('/workspace/unified/business/property.asset?q='
      + assetId + '&selected=property.asset:' + foreignAssetId), { waitUntil: 'networkidle' });
  assert(foreignBusiness?.status() === 200
      && await page.locator('[data-cos-selected-entity]').count() === 0
      && await page.locator('[role="alert"]').count() > 0,
      'UX03: unverified foreign Property EntityRef displayed');
  const salesBusiness = await page.goto(abs('/workspace/unified/business/sales.deal'),
    { waitUntil: 'networkidle' });
  assert(salesBusiness?.status() === 200
      && await page.locator('[data-cos-unified-business][data-workspace-id="sales.deal"]').count() === 1,
      'UX03: Sales Workspace provider not available');
  assert(sqlCount(assetId) === 1, 'UX03: Workspace reads mutated native Property');
  add('UX03.sales_property_composition_and_entity_fencing', {asset_id:assetId,foreign_asset:foreignAssetId});

  // Positive Sales deal readback uses an existing real pipeline fixture.
  // The canonical Sales read model, not client-provided entity IDs, must
  // resolve it before Workspace composition and Business Summary.
  const pipelineRead=await page.goto(abs('/sales/pipeline'),{waitUntil:'networkidle'});
  assert(pipelineRead?.status()===200,'UX03: Sales pipeline read unavailable');
  const firstDeal=page.locator('[data-sales-deal-card]').first();
  assert(await firstDeal.count()===1,'UX03: Sales fixture has no canonical Deal');
  const salesId=await firstDeal.getAttribute('data-deal-id');
  const salesTitle=(await firstDeal.locator('.cos-sales-pipeline-card__subtitle').innerText()).trim();
  assert(/^[1-9][0-9]{0,9}$/.test(salesId||'') && salesTitle.length>0,
    'UX03: Sales fixture lacks verified Deal search identity');
  const salesQuery=encodeURIComponent(salesTitle.slice(0,120));
  const salesList=await page.goto(abs('/workspace/unified/business/sales.deal?q='+salesQuery),
    {waitUntil:'networkidle'});
  assert(salesList?.status()===200
    && await page.locator('[data-entity-ref="sales.deal:'+salesId+'"]').count()===1,
    'UX03: actual Sales Deal is not discoverable through tenant Domain search');
  const selectedSales=await page.goto(abs(
    '/workspace/unified/business/sales.deal?q='+salesQuery+'&selected=sales.deal:'+salesId),
    {waitUntil:'networkidle'});
  assert(selectedSales?.status()===200
    && await page.locator('[data-cos-selected-entity="sales.deal:'+salesId+'"]').count()===1
    && await page.locator('[data-cos-business-summary] .cos-entity-summary__item').count()>0,
    'UX03: real Sales Deal fails verified detail and summary');
  add('UX03.real_sales_deal_query_context_and_summary',{deal_id:salesId});


  // UX-03 server-session user filter state: same-name replay is idempotent,
  // no new Domain/Action/Asset mutation, deletion scoped to current session.
  const savedName='UX03 CI '+uid;
  const saveFirst=await admin.request.post(
    abs('/workspace/unified/business/property.asset/views'), {
      form:{csrf_token:csrf,operation:'save',name:savedName,q:assetId,
        view:'cards',sort:'label'},maxRedirects:0,
    });
  assert(saveFirst.status()===303,'UX03 saved view refused authorized CSRF');
  const reopened=await page.goto(abs('/workspace/unified/business/property.asset'),
    {waitUntil:'networkidle'});
  assert(reopened?.status()===200
    && await page.locator('[data-cos-saved-views] [data-cos-saved-view]').count()===1,
    'UX03 persisted session view not readable');
  const saved=page.locator('[data-cos-saved-view]').first();
  const id=await saved.getAttribute('data-cos-saved-view');
  assert(/^[a-f0-9]{16}$/.test(id||''),'UX03 invalid stable saved view ID');
  const replayView=await admin.request.post(
    abs('/workspace/unified/business/property.asset/views'), {
      form:{csrf_token:csrf,operation:'save',name:savedName,q:assetId,
        view:'cards',sort:'label'},maxRedirects:0,
    });
  assert(replayView.status()===303,'UX03 saved view replay failed');
  await page.reload({waitUntil:'networkidle'});
  assert(await page.locator('[data-cos-saved-view]').count()===1,
    'UX03 duplicate saved view produced on replay');
  add('UX03.saved_query_session_scoped_replay',{id,number:1});
  const deleteView=await admin.request.post(
    abs('/workspace/unified/business/property.asset/views'), {
      form:{csrf_token:csrf,operation:'delete',view_id:id},maxRedirects:0,
    });
  assert(deleteView.status()===303,'UX03 saved view delete refused');
  await page.reload({waitUntil:'networkidle'});
  assert(await page.locator('[data-cos-saved-view]').count()===0
    && sqlCount(assetId)===1,'UX03 delete leaked view or touched business Domain');
  add('UX03.saved_query_remove_no_domain_write',{native_rows:1});
  // UX-03 translated domain labels from provider names and UI-only content.
  await page.locator('#cos-shell-locale').selectOption('en');
  await page.waitForFunction(()=>document.documentElement.lang==='en');
  assert((await page.locator('[data-cos-unified-business] h1').innerText()).trim()
      ==='Property Workspace','UX03: Workspace heading not localized in English');
  assert((await page.locator('#cos-uw-business-search').innerText()).trim()
      ==='Records and search','UX03: business query controls not translated');
  await page.locator('#cos-shell-locale').selectOption('uk');
  await page.waitForFunction(()=>document.documentElement.lang==='uk');
  add('UX03.business_workspace_uk_en_locale',{locales:['en','uk']});

  // UX-03 mobile parity: real Property and Sales workspaces at phone width,
  // no horizontal document clipping and no implicit Action/Domain mutation.
  await page.setViewportSize({ width: 390, height: 844 });
  const mobileBusiness = await page.goto(abs('/workspace/unified/business/property.asset?q='
      + assetId + '&view=cards'), { waitUntil: 'networkidle' });
  assert(mobileBusiness?.status()===200
      && await page.locator('[data-cos-business-results] [data-entity-ref="property.asset:'
      +assetId+'"]').count()===1, 'UX03 mobile: actual Property card unavailable');
  const mobileOverflow = await page.evaluate(() => Math.max(
    document.documentElement.scrollWidth, document.body.scrollWidth,
  ) - document.documentElement.clientWidth);
  assert(mobileOverflow<=2, 'UX03 mobile: horizontal viewport overflow '+mobileOverflow);
  await page.screenshot({path:evidenceDir+'/ux03-property-mobile.png',
    animations:'disabled'});
  add('UX03.mobile_property_card_and_responsive_layout',
      {asset_id:assetId,viewport:'390x844',document_overflow:mobileOverflow});
  const mobileSales = await page.goto(abs('/workspace/unified/business/sales.deal'),
    {waitUntil:'networkidle'});
  assert(mobileSales?.status()===200
      && await page.locator('[data-workspace-id="sales.deal"]').count()===1,
      'UX03 mobile: Sales provider workspace unavailable');
  await page.screenshot({path:evidenceDir+'/ux03-sales-mobile.png',
    animations:'disabled'});
  assert(sqlCount(assetId)===1,'UX03 mobile: read mutated Property');
  add('UX03.mobile_sales_provider_no_native_write',{viewport:'390x844',native_rows:1});
  // Accessibility + navigation performance on genuine authenticated
  // Unified pages, in the same 390px browser environment. Results are
  // recorded independently per surface to prevent a decorative CI PASS.
  const uxA11y=[
    {id:'home',path:'/workspace/unified'},
    {id:'actions',path:'/workspace/unified/actions'},
    {id:'property',path:'/workspace/unified/property?q='+assetId},
    {id:'business',path:'/workspace/unified/business/property.asset?q='+assetId},
  ];
  for(const target of uxA11y) {
    const res=await page.goto(abs(target.path),{waitUntil:'networkidle'});
    assert(res?.status()===200,'UX03 a11y page missing '+target.id);
    const scan=await new AxeBuilder({page}).withTags(
      ['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']).analyze();
    const critical=scan.violations.filter(v=>['critical','serious'].includes(v.impact));
    assert(critical.length===0,'UX03 '+target.id+' WCAG serious violations: '
      +JSON.stringify(critical.map(v=>({
        id:v.id,impact:v.impact,
        nodes:v.nodes.slice(0,4).map(n=>({target:n.target,reason:n.failureSummary}))
      }))));
    const duration=await page.evaluate(
      ()=>performance.getEntriesByType('navigation')[0]?.duration ?? 0);
    assert(Number.isFinite(duration)&&duration>=0&&duration<15000,
      'UX03 '+target.id+' navigation exceeded 15s basic performance guard');
    add('UX03.a11y_and_navigation_'+target.id,{
      viewport:'390x844',serious_violations:0,nav_duration_ms:Math.round(duration),
    });
  }
  await page.setViewportSize({width:1440,height:1000});
  await page.goto(abs('/workspace/capabilities'), { waitUntil: 'networkidle' });

  // R3 UI. Upload rejects duplicate identities, then stages a bounded
  // real CSV, projects an immutable digest, proposes a Goal/Plan and remains
  // fail-closed without two independent approvals and worker admission.
  assert((await page.goto(abs('/workspace/property/bulk'), { waitUntil: 'networkidle' }))?.status() === 200,
    'R3: bulk review workspace missing');
  const csvHeader = 'type_code,city,address,area_total\n';
  const lineA = 'house,Львів,UX00 bulk ' + uid + ' A,100\n';
  const lineB = 'apartment,Львів,UX00 bulk ' + uid + ' B,60\n';
  const duplicate = await admin.request.post(abs('/workspace/property/bulk/upload'), {
    multipart: {
      csrf_token: csrf,
      file: { name: 'ux00-duplicate.csv', mimeType: 'text/csv',
        buffer: Buffer.from(csvHeader + lineA + lineA, 'utf8') },
    },
    maxRedirects: 0,
  });
  assert(duplicate.status() === 422, 'R3: duplicate CSV accepted');
  add('R3.duplicate_csv_rejected');

  const uploader = page.locator('form[action="/workspace/property/bulk/upload"]');
  await uploader.locator('input[type="file"]').setInputFiles({
    name: 'ux00-property.csv', mimeType: 'text/csv',
    buffer: Buffer.from(csvHeader + lineA + lineB, 'utf8'),
  });
  await Promise.all([
    page.waitForURL(url => url.pathname === '/workspace/property/bulk'
      && url.searchParams.has('batch'), { timeout: 30000 }),
    uploader.locator('button[type="submit"]').click(),
  ]);
  batchId = new URL(page.url()).searchParams.get('batch') || '';
  assert(/^bulk-[a-f0-9]{24}$/.test(batchId), 'R3: invalid staged batch ID');
  const staged = await json(await admin.request.get(abs('/api/v1/property/bulk/' + batchId)),
    'R3 staged native read');
  assert(staged.state === 'staged' && staged.count === 2
    && /^[a-f0-9]{64}$/.test(staged.digest)
    && staged.items.every(item => item.native_asset_id === null),
    'R3: staged batch must contain exactly 2 unexecuted items');
  const anonymous = await browser.newContext();
  try {
    const anonymousBatch = await anonymous.request.get(abs('/api/v1/property/bulk/' + batchId));
    assert([401, 403, 404].includes(anonymousBatch.status()),
      'R3: unauthenticated client can read Property batch');
  } finally {
    await anonymous.close();
  }
  add('R3.browser_csv_stage_preview_guest_denial', { batch_id: batchId, items: 2 });

  const badDigest = await admin.request.post(
    abs('/workspace/property/bulk/' + batchId + '/propose'),
    { form: { csrf_token: csrf, digest: '0'.repeat(64) }, maxRedirects: 0 },
  );
  assert(badDigest.status() === 422, 'R3: proposal with forged digest succeeded');
  const propose = page.locator('form[action="/workspace/property/bulk/' + batchId + '/propose"]');
  assert(await propose.count() === 1, 'R3: operator proposal form missing');
  await Promise.all([
    page.waitForURL(url => url.pathname === '/workspace/property/bulk'
      && url.searchParams.get('batch') === batchId
      && url.searchParams.get('notice') === 'planned', { timeout: 30000 }),
    propose.locator('button[type="submit"]').click(),
  ]);
  const planned = await json(await admin.request.get(abs('/api/v1/property/bulk/' + batchId)),
    'R3 planned native read');
  planId = planned.plan_id || '';
  assert(planned.state === 'planned' && /^goal-[a-z0-9]{24}$/.test(planned.goal_id || '')
    && /^plan-[a-z0-9]{24}$/.test(planId)
    && planned.items.every(item => item.native_asset_id === null),
    'R3: Plan proposal must not execute Property writes');
  const earlyStart = await admin.request.post(abs('/workspace/goals/plans/' + planId + '/start'), {
    form: { csrf_token: csrf }, maxRedirects: 0,
  });
  assert(earlyStart.status() === 303
    && (earlyStart.headers()['location'] || '').includes('blocker='),
    'R3: unapproved Goal/Plan start must remain blocked');
  const untouched = await json(await admin.request.get(abs('/api/v1/property/bulk/' + batchId)),
    'R3 blocked execution readback');
  assert(untouched.state === 'planned'
    && untouched.items.every(item => item.native_asset_id === null),
    'R3: a Plan started work without independent approvals');
  add('R3.browser_plan_proposal_and_fail_closed_run', {
    batch_id: batchId, plan_id: planId, native_writes_before_approval: 0,
  });

  // S4. One and the same real Goal/Plan must remain truthful in each mode.
  // Changing the presentation mode is NEVER a command/admission or an
  // implicit approval; verify persisted native/Action/Run cardinality.
  const goalId = planned.goal_id;
  const planActionsSql = "SELECT COUNT(*) FROM cos_actions WHERE organization_id='default'"
    + " AND target_id='" + planId + "'";
  const planRunsSql = "SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='default'"
    + " AND source_plan_id='" + planId + "'";
  const initialActions = Number(sqlExecute(planActionsSql));
  const initialRuns = Number(sqlExecute(planRunsSql));
  assert(initialActions === 0 && initialRuns === 0,
    'S4: unapproved Property Goal already has an Action or canonical Run');

  const blockerUrl = new URL(earlyStart.headers()['location'] || '', base);
  assert(blockerUrl.searchParams.get('goal') === goalId && blockerUrl.searchParams.get('plan') === planId,
    'S4: denied start lost the exact Goal/Plan focus');
  const blockerCode = blockerUrl.searchParams.get('blocker') || '';
  assert(/^[a-z_]+$/.test(blockerCode), 'S4: missing safe typed denial code');
  assert((await page.goto(blockerUrl.toString(), { waitUntil: 'networkidle' }))?.status() === 200,
    'S4: Goals cannot render a real denial');
  await page.locator('[data-goal-blocker="' + blockerCode + '"]')
    .waitFor({ state: 'visible', timeout: 15000 });
  add('S4.real_workflow_blocker_rendered', { blocker_code: blockerCode });

  for (const mode of ['result', 'process', 'expert']) {
    const button = page.locator('form[action="/workspace/goals/mode"] button[name="mode"][value="' + mode + '"]');
    assert(await button.count() === 1, 'S4: missing mode button ' + mode);
    const [post, rendered] = await Promise.all([
      page.waitForResponse((response) => {
        const url = new URL(response.url());
        return url.pathname === '/workspace/goals/mode' && response.request().method() === 'POST';
      }),
      page.waitForResponse((response) => {
        const url = new URL(response.url());
        return url.pathname === '/workspace/goals' && response.request().method() === 'GET';
      }),
      button.click(),
    ]);
    assert(post.status() === 303 && rendered.status() === 200,
      'S4: mode ' + mode + ' failed: POST ' + post.status() + ' GET ' + rendered.status());
    // HTTP response headers precede the browser's document swap. Ensure the
    // redirected document is stable before inspecting and capturing evidence.
    await page.waitForLoadState('networkidle');
    const focusUrl = new URL(page.url());
    assert(focusUrl.searchParams.get('goal') === goalId && focusUrl.searchParams.get('plan') === planId,
      'S4: switching to ' + mode + ' lost exact Goal/Plan focus');
    const surface = page.locator('[data-cos-federation-goals][data-experience-mode="' + mode + '"]');
    await surface.waitFor({ state: 'visible', timeout: 15000 });
    const goal = surface.locator('[data-goal-id="' + goalId + '"]');
    const plan = goal.locator('[data-goal-plan="' + planId + '"]');
    await plan.waitFor({ state: 'visible', timeout: 15000 });
    assert((await plan.innerText()).includes('Очікує погодження'),
      'S4: unapproved Plan silently changed state in ' + mode + ' mode');
    assert((await plan.innerText()).includes('Імпорт об’єктів нерухомості'),
      'S4: human business operation missing from Plan in ' + mode + ' mode');
    assert((await plan.innerText()).includes('property.bulk.create') === (mode === 'expert'),
      'S4: machine capability disclosed outside Expert');
    assert(await plan.locator('form[action="/workspace/goals/plans/' + planId
      + '/request-approval"]').count() === 1,
      'S4: independent approval entry missing in ' + mode + ' mode');
    assert((await goal.locator('[data-goal-expert]').count() > 0) === (mode === 'expert'),
      'S4: Expert-only diagnostics incorrectly disclosed/hidden in ' + mode + ' mode');
    // A page screenshot is stable even if Stimulus replaces a Goal card while
    // applying progressive enhancement; a detached-element screenshot is not.
    await page.screenshot({ path: evidenceDir + '/goal-' + mode + '.png',
      fullPage: true, animations: 'disabled' });
    add('S4.' + mode + '_same_goal_pending_plan', { goal_id: goalId, plan_id: planId });
  }

  const afterModes = await json(await admin.request.get(abs('/api/v1/property/bulk/' + batchId)),
    'S4 native batch read after mode changes');
  assert(afterModes.state === 'planned' && afterModes.plan_id === planId
    && afterModes.items.every(item => item.native_asset_id === null)
    && Number(sqlExecute(planActionsSql)) === initialActions
    && Number(sqlExecute(planRunsSql)) === initialRuns,
    'S4: reading/changing Experience modes mutated a Plan, Action, Run or native Property');
  add('S4.modes_cannot_execute_or_mutate', {
    batch_id: batchId, goal_id: goalId, plan_id: planId,
    plan_actions: initialActions, workflow_runs: initialRuns,
    native_writes: 0,
  });

  // UX-07: real Goal draft creation, semantic metric choice and replay fence.
  {
  await page.setViewportSize({ width: 390, height: 844 });
  const modeForm = page.locator('form[action="/workspace/goals/mode"]');
  await Promise.all([
    page.waitForResponse(r => new URL(r.url()).pathname === '/workspace/goals/mode'
      && r.request().method() === 'POST'),
    page.waitForResponse(r => new URL(r.url()).pathname === '/workspace/goals'
      && r.request().method() === 'GET'),
    modeForm.locator('button[value="result"]').click(),
  ]);
  await page.waitForLoadState('networkidle');
  await page.locator('[data-cos-federation-goals][data-experience-mode="result"]').waitFor({state:'visible'});
  const draftForm = page.locator('form[action="/workspace/goals/create"]');
  await draftForm.locator('xpath=ancestor::details/summary').click();
  const picker = draftForm.locator('[data-goal-metric-picker]');
  assert(await picker.locator('input[name="criterion"][type="radio"]').count() >= 1,
    'UX07: no human metric picker');
  assert(await picker.locator('input[name="criterion"]:not([type="radio"])').count() === 0
    && !(await picker.innerText()).includes('sales.local_tasks_created'),
    'UX07: ordinary user must not enter machine metric code');
  await draftForm.locator('textarea[name="desired_result"]').fill('UX07 CRM tasks ' + uid);
  await picker.locator('[value="sales.local_tasks_created"]').check();
  await draftForm.locator('input[name="target"]').fill('1');
  const date = '2099-11-27';
  await draftForm.locator('input[name="deadline"]').fill(date);
  const goalDraftKey = await draftForm.locator('input[name="draft_key"]').inputValue();
  const payload = {csrf_token:csrf, draft_key:goalDraftKey, desired_result:'UX07 CRM tasks '+uid,
    criterion:'sales.local_tasks_created', target:'1', deadline:date};
  const deniedDraft = await admin.request.post(abs('/workspace/goals/create'), {
    form:{...payload, csrf_token:'invalid'}, maxRedirects:0,
  });
  assert([400,403].includes(deniedDraft.status()), 'UX07: draft creation did not reject invalid CSRF: HTTP '+deniedDraft.status()
    +' '+(await deniedDraft.text()).slice(0,200));
  const unknownMetric = await admin.request.post(abs('/workspace/goals/create'), {
    form:{...payload, criterion:'fake.metric'}, maxRedirects:0,
  });
  assert(unknownMetric.status() === 303 && (unknownMetric.headers()['location'] || '').includes('error=invalid_input'),
    'UX07: arbitrary metric accepted');
  const negativeDraftCount = Number(sqlExecute("SELECT COUNT(*) FROM cos_federation_goal_specs WHERE organization_id='default' AND JSON_UNQUOTE(JSON_EXTRACT(specification,'$.desired_result'))='UX07 CRM tasks "+uid+"'"));
  assert(negativeDraftCount===0,'UX07: denied draft mutated business state');
  await page.screenshot({path:evidenceDir+'/goals-metric-picker-mobile.png', fullPage:true, animations:'disabled'});
  const goalScan = await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
  assert(goalScan.violations.filter(v=>['critical','serious'].includes(v.impact)).length===0,
    'UX07: critical/serious accessibility violation '+JSON.stringify(goalScan.violations.filter(v=>['critical','serious'].includes(v.impact)).map(v=>({id:v.id,nodes:v.nodes.slice(0,4).map(n=>({target:n.target,reason:n.failureSummary}))}))));
  const actionsBeforeDraft = Number(sqlExecute("SELECT COUNT(*) FROM cos_actions WHERE organization_id='default'"));
  const runsBeforeDraft = Number(sqlExecute("SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='default'"));
  const saved = await admin.request.post(abs('/workspace/goals/create'), {form:payload,maxRedirects:0});
  const replay = await admin.request.post(abs('/workspace/goals/create'), {form:payload,maxRedirects:0});
  assert([saved,replay].every(r=>r.status()===303 && (r.headers()['location']||'').includes('created=1')),
    'UX07: valid draft or idempotent replay failed');
  const draftCount = Number(sqlExecute("SELECT COUNT(*) FROM cos_federation_goal_specs WHERE organization_id='default' AND JSON_UNQUOTE(JSON_EXTRACT(specification,'$.desired_result'))='UX07 CRM tasks "+uid+"'"));
  assert(draftCount === 1 && Number(sqlExecute("SELECT COUNT(*) FROM cos_actions WHERE organization_id='default'"))===actionsBeforeDraft
    && Number(sqlExecute("SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='default'"))===runsBeforeDraft,
    'UX07: draft replay duplicated a Goal or performed a side effect');
  await page.goto(abs('/workspace/goals'), {waitUntil:'networkidle'});
  const renderedDraft=page.locator('[data-goal-id]').filter({hasText:'UX07 CRM tasks '+uid});
  assert(await renderedDraft.count()===1 && (await renderedDraft.innerText()).includes(date),
    'UX07: persisted draft or deadline missing');
  add('UX07.semantic_picker_draft_replay_and_mobile',{goal_drafts:1,actions_created:0,runs_created:0});
  await page.setViewportSize({width:1440,height:1000});

  }

  // AC-08: The operation must be bookmarkable; pending items are not
  // announced as verified native assets until independent receipts exist.
  const pendingPage = await page.goto(abs('/workspace/property/bulk?batch=' + batchId),
    { waitUntil: 'networkidle' });
  assert(pendingPage?.status() === 200, 'R3: deep-linked batch is not readable');
  for (const mode of ['result','process','expert','result']) {
    await page.locator('[data-cos-adaptive-mode] button[value="'+mode+'"]').click();
    await page.waitForLoadState('networkidle');
    assert(await page.locator('[data-cos-adaptive][data-experience-mode="'+mode+'"]').count()===1
      && await page.locator('[data-property-bulk-operation="'+batchId+'"]').count()===1
      && await page.locator('[data-cos-adaptive-trigger="approval_required"]').isVisible()
      && await page.locator('[data-cos-adaptive-trigger="external_outcome_unknown"]').isVisible(),
      'UX04: pending batch lost identity or critical approval/outcome in '+mode);
    assert((await page.locator('[data-cos-expert-ids]').count()>0)===(mode==='expert')
      && (await page.locator('[data-cos-bulk-process]').count()>0)===(mode!=='result'),
      'UX04: batch diagnostic/process disclosure incorrect');
    await page.screenshot({path:evidenceDir+'/ux04-bulk-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
  const readAfterUx04=await json(await admin.request.get(abs('/api/v1/property/bulk/'+batchId)),'UX04 batch parity');
  assert(readAfterUx04.state==='planned' && readAfterUx04.plan_id===planId
    && readAfterUx04.items.every(item=>item.native_asset_id===null)
    && Number(sqlExecute(planActionsSql))===initialActions
    && Number(sqlExecute(planRunsSql))===initialRuns,
    'UX04: preference changes mutated batch, Action, or Run');
  add('UX04.bulk_modes_critical_visibility_no_execution',{batch_id:batchId,plan_id:planId});
  const operation = page.locator('[data-property-bulk-operation="' + batchId + '"]');
  await operation.waitFor({ state: 'visible', timeout: 15000 });
  assert(await operation.locator('[data-property-bulk-progress="0/2"]').count() === 1,
    'R3: pending batch progress incorrectly reports verified Assets');
  assert(await operation.locator('[data-property-bulk-item]').count() === 2,
    'R3: per-item status cardinality differs from staged CSV');
  assert(await operation.locator('[data-property-bulk-item-verified]').count() === 0
    && await operation.locator('[data-property-bulk-item-pending]').count() === 2
    && await operation.locator('[data-property-bulk-verified]').count() === 0
    && await operation.locator('[data-property-bulk-awaiting-verification]').count() === 1,
  'R3: pending batch falsely claims native per-item verification');
  const deepLink = await operation.locator('[data-property-bulk-deep-link]').getAttribute('href');
  assert(deepLink === '/workspace/property/bulk?batch=' + batchId,
    'R3: operation deep link was not stable and tenant-scoped');
  add('R3.pending_deep_link_and_per_item_truth', {
    batch_id: batchId, items: 2, verified: 0, deep_link: deepLink,
  });

  // S3-M: a narrow-screen operator can reopen a pending batch, inspect
  // both native item statuses and navigate its canonical, tenant-scoped link.
  await page.setViewportSize({ width: 390, height: 844 });
  const mobileBatch = await page.goto(abs('/workspace/property/bulk?batch=' + batchId),
    { waitUntil: 'networkidle' });
  assert(mobileBatch?.status() === 200, 'S3-M: Property Bulk mobile detail unavailable');
  for (const mode of ['process','expert','result']) {
    await page.locator('[data-cos-adaptive-mode] button[value="'+mode+'"]').click();
    await page.waitForLoadState('networkidle');
    assert(await page.locator('[data-cos-adaptive][data-experience-mode="'+mode+'"]').count()===1
      && await page.locator('[data-cos-adaptive-trigger="external_outcome_unknown"]').isVisible(),
      'UX04: mobile mode lost critical outcome');
    assert(await page.evaluate(()=>Math.max(document.documentElement.scrollWidth,document.body.scrollWidth)
      -document.documentElement.clientWidth)<=2,'UX04: mobile mode horizontal overflow '+mode);
    await page.screenshot({path:evidenceDir+'/ux04-mobile-bulk-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
  const mobileOperation = page.locator('[data-property-bulk-operation="' + batchId + '"]');
  await mobileOperation.waitFor({ state: 'visible', timeout: 15000 });
  assert(await mobileOperation.locator('[data-property-bulk-item-pending]').count() === 2
    && await mobileOperation.locator('[data-property-bulk-item-verified]').count() === 0,
    'S3-M: mobile view fabricated success or lost item details');
  const mobileLink = mobileOperation.locator('[data-property-bulk-deep-link]');
  assert(await mobileLink.isVisible(), 'S3-M: persistent operation link hidden on mobile');
  await page.screenshot({ path: evidenceDir + '/property-mobile-pending.png',
    animations: 'disabled' });
  await mobileLink.click();
  await page.waitForLoadState('networkidle');
  const mobileUrl = new URL(page.url());
  assert(mobileUrl.pathname === '/workspace/property/bulk'
    && mobileUrl.searchParams.get('batch') === batchId
    && await page.locator('[data-property-bulk-item-pending]').count() === 2,
    'S3-M: mobile batch link lost persisted item readback');
  add('S3.mobile_pending_items_and_deep_link', {
    batch_id: batchId, viewport: '390x844', pending: 2, verified: 0,
  });
  await page.setViewportSize({ width: 1440, height: 1000 });

  // R3-P: real two-user Plan approval through the canonical UI + Policy
  // + Approval queue + Federation Action handler. No external Property Action
  // permission is enabled; the native batch must stay at zero verified.
  const reviewerEmail = process.env.UX00_E2E_REVIEWER_EMAIL || '';
  const reviewerPassword = process.env.UX00_E2E_REVIEWER_PASSWORD || '';
  assert(reviewerEmail && reviewerPassword, 'R3-P needs independent CI manager identity');
  let r6ReviewerStorage, r6ReviewerId;
  const reviewerCtx = await browser.newContext({ viewport: { width: 1200, height: 900 } });
  try {
    const reviewerPage = await login(reviewerCtx, reviewerEmail, reviewerPassword);
    // Distinct authenticated user, same tenant: preferences must not bleed
    // across profiles, nor can Expert mode confer approval authority.
    await reviewerPage.goto(abs('/workspace/unified'),{waitUntil:'networkidle'});
    await reviewerPage.locator('[data-cos-adaptive-mode] button[value="expert"]').click();
    await reviewerPage.waitForLoadState('networkidle');
    assert(await reviewerPage.locator('[data-cos-adaptive][data-experience-mode="expert"]').count()===1,
      'UX04: reviewer mode did not persist');
    await page.goto(abs('/workspace/unified'),{waitUntil:'networkidle'});
    assert(await page.locator('[data-cos-adaptive][data-experience-mode="result"]').count()===1,
      'UX04: reviewer preference leaked to owner in same organization');
    // New authenticated session, not a copied cookie/localStorage. The
    // same actor sees the mode saved from desktop and can persist changes
    // from a phone without modifying the owner's session or canonical data.
    const secondSession=await browser.newContext({viewport:{width:390,height:844}});
    try {
      const mobile=await login(secondSession,reviewerEmail,reviewerPassword);
      const detail=await mobile.goto(abs(ux04Detail),{waitUntil:'networkidle'});
      assert(detail?.status()===200
        && await mobile.locator('[data-cos-adaptive][data-experience-mode="expert"]').count()===1
        && await mobile.locator('[data-cos-native-property="'+assetId+'"]').count()===1
        && await mobile.locator('[data-cos-expert-ids]').count()===1,
        'UX04: independent authenticated session did not restore server mode and entity');
      const modeButton=mobile.locator('[data-cos-adaptive-mode] button[value="result"]');
      const targetHeight=await modeButton.evaluate(el=>el.getBoundingClientRect().height);
      assert(targetHeight>=40,'UX04: dedicated mobile control lost token-based touch target');
      await modeButton.click();
      await mobile.waitForLoadState('networkidle');
      await mobile.locator('[data-cos-section-toggle="property.identifier"]').click();
      await mobile.waitForLoadState('networkidle');
      assert(await mobile.locator('[data-cos-expert-ids]').count()===1
        && await mobile.evaluate(()=>Math.max(document.documentElement.scrollWidth,document.body.scrollWidth)
          -document.documentElement.clientWidth)<=2,'UX04: mobile explicit expansion or layout regressed');
      await mobile.screenshot({path:evidenceDir+'/ux04-independent-mobile-session.png',fullPage:true,animations:'disabled'});
      await reviewerPage.goto(abs(ux04Detail),{waitUntil:'networkidle'});
      assert(await reviewerPage.locator('[data-cos-adaptive][data-experience-mode="result"]').count()===1
        && await reviewerPage.locator('[data-cos-expert-ids]').count()===1,
        'UX04: mobile mode and section preferences did not reach desktop session');
      await reviewerPage.locator('[data-cos-section-toggle="property.identifier"]').click();
      await reviewerPage.waitForLoadState('networkidle');
      await mobile.reload({waitUntil:'networkidle'});
      assert(await mobile.locator('[data-cos-expert-ids]').count()===0 && sqlCount(assetId)===1,
        'UX04: desktop collapse not reflected on phone or Property changed');
      add('UX04.cross_session_desktop_mobile_preferences',{sessions:2,viewport:'390x844',native_rows:1});
    } finally { await secondSession.close(); }
    add('UX04.authenticated_actor_profile_isolation',{users:2});

    assert((await page.goto(abs('/workspace/goals'), { waitUntil: 'networkidle' }))?.status()===200,
      'R3-P: Goal owner cannot open Approval workspace');
    const planApprovalForm = page.locator('form[action="/workspace/goals/plans/' + planId
      + '/request-approval"]');
    assert(await planApprovalForm.count()===1, 'R3-P: Plan approval request UI missing');
    await Promise.all([
      page.waitForURL(url => url.pathname === '/workspace/goals'
        && url.searchParams.get('notice') === 'approval_requested', { timeout: 30000 }),
      planApprovalForm.locator('button[type="submit"]').click(),
    ]);
    add('R3.plan_owner_requested_real_policy_approval', { plan_id:planId });

    const actionResult = sqlExecute("SELECT CONCAT(id,'|',status) FROM cos_actions "
      + "WHERE organization_id='default' AND type='cos.federation.plan.approval' "
      + "AND target_id='" + planId + "'");
    const actionParts = actionResult.split('|');
    assert(actionParts.length===2 && /^[a-f0-9]{32}$/.test(actionParts[0])
      && actionParts[1]==='PENDING_APPROVAL',
      'R3-P: Policy did not produce one pending canonical Plan Action: ' + actionResult);
    const planActionId=actionParts[0];
    const approvalResult=sqlExecute("SELECT CONCAT(id,'|',status) FROM cos_approvals "
      + "WHERE organization_id='default' AND action_id='" + planActionId + "'");
    const approvalParts=approvalResult.split('|');
    assert(approvalParts.length===2 && /^[a-f0-9]{32}$/.test(approvalParts[0])
      && approvalParts[1]==='PENDING',
      'R3-P: no single pending human approval record: ' + approvalResult);
    const approvalId=approvalParts[0];
    add('R3.plan_policy_pending_human_approval', {action_id:planActionId, approval_id:approvalId});
    await page.goto(abs('/workspace/my-work'), {waitUntil:'domcontentloaded'});
    const workApproval=page.locator('[data-my-work-approval="'+approvalId+'"]');
    assert(await workApproval.count()===1,'G3 My Work lost the real pending approval');
    assert(await workApproval.locator('form').count()===0,'My Work duplicated decision mutation');
    const approvalLink=workApproval.locator('a');
    assert(new URL(await approvalLink.getAttribute('href'),base).searchParams.get('operation')==='approval:'+approvalId,
      'G3 My Work did not resolve the canonical approval reference');
    await page.screenshot({path:evidenceDir+'/gate3-my-work-approval.png'});
    add('G3.my_work_real_pending_approval',{approval_id:approvalId,action_id:planActionId});


    // Owner cannot self-approve. The database MUST remain pending.
    const ownerControl=await page.goto(abs('/cos/control-center#approval-' + approvalId),
      {waitUntil:'networkidle'});
    assert(ownerControl?.status()===200,'R3-P: owner Control Center unavailable');
    const ownerApprove=page.locator('form[action="/cos/approval/' + approvalId + '/approve"]');
    assert(await ownerApprove.count()===1,'R3-P: canonical owner approval control absent');
    await Promise.all([
      page.waitForURL(url=>url.pathname==='/cos/control-center'
        && url.searchParams.has('status_message'),{timeout:30000}),
      ownerApprove.locator('button[type="submit"]').click(),
    ]);
    assert(sqlExecute("SELECT status FROM cos_approvals WHERE organization_id='default' AND id='"
      +approvalId+"'")==='PENDING',
      'R3-P: owner self-approved independent Plan');
    add('R3.plan_owner_self_approval_denied', {approval_id:approvalId});

    // Authenticated second manager, same organization, distinct user/session.
    const control=await reviewerPage.goto(abs('/cos/control-center#approval-'+approvalId),
      {waitUntil:'networkidle'});
    assert(control?.status()===200,'R3-P: independent reviewer cannot open Control Center');
    const independentApprove=reviewerPage.locator('form[action="/cos/approval/'
      +approvalId+'/approve"]');
    assert(await independentApprove.count()===1,
      'R3-P: independent reviewer cannot access the Approval');
    await Promise.all([
      reviewerPage.waitForURL(url=>url.pathname==='/cos/control-center'
        && url.searchParams.get('status_message')==='APPROVED',{timeout:30000}),
      independentApprove.locator('button[type="submit"]').click(),
    ]);
    const reviewEvidence=sqlExecute("SELECT CONCAT(status,'|',decided_by_type,'|',decided_by_id) "
      +"FROM cos_approvals WHERE organization_id='default' AND id='"+approvalId+"'");
    const reviewerId=sqlExecute("SELECT id FROM tn_users WHERE organization_id='default' AND email='"
      +reviewerEmail+"'");
    assert(reviewEvidence==='APPROVED|USER|'+reviewerId,
      'R3-P: canonical Approval did not record independent manager: '+reviewEvidence);
    add('R3.independent_manager_approved_via_web',{approval_id:approvalId});

    // The existing canonical queue worker, not a direct handler/SQL update.
    const queueOutput=execFileSync('docker',[
      'compose','exec','-T','php','php','bin/console','cos:queue:run',
      '--worker-id=ux00-plan-'+uid,'--limit=20',
    ],{encoding:'utf8',timeout:30000});
    assert(queueOutput.includes('"processed"'), 'R3-P: canonical queue worker failed: '+queueOutput);
    const finalAction=sqlExecute("SELECT status FROM cos_actions WHERE organization_id='default'"
      +" AND id='"+planActionId+"'");
    const finalPlan=sqlExecute("SELECT state FROM cos_federation_plans WHERE organization_id='default'"
      +" AND plan_id='"+planId+"'");
    assert(finalAction==='COMPLETED' && finalPlan==='approved',
      'R3-P: trusted Plan handler did not complete: Action='+finalAction+' Plan='+finalPlan);
    assert(Number(sqlExecute("SELECT COUNT(*) FROM cos_action_attempts WHERE organization_id='default'"
      +" AND action_id='"+planActionId+"'"))===1,
      'R3-P: duplicate or absent Action receipt attempt');
    add('R3.canonical_plan_worker_receipt_completed',
      {action_id:planActionId,plan_id:planId,attempts:1});

    // Current deployment intentionally has *no* external Workflow admission.
    const noRun=await admin.request.post(abs('/workspace/goals/plans/'+planId+'/start'),{
      form:{csrf_token:csrf},maxRedirects:0,
    });
    assert(noRun.status()===303 && (noRun.headers()['location']||'').includes('blocker='),
      'R3-P: non-allowlisted Property Workflow began from an approved Plan');
    const nativePending=await json(await admin.request.get(abs('/api/v1/property/bulk/'+batchId)),
      'R3-P immutable native Property readback');
    assert(nativePending.state==='planned'
      && nativePending.items.every(item=>item.native_asset_id===null)
      && Number(sqlExecute(planRunsSql))===0,
      'R3-P: unadmitted external Property writes escaped after Plan approval');
    add('R3.approved_plan_external_workflow_still_fail_closed',
      {plan_id:planId,run_count:0,native_writes:0});
    r6ReviewerStorage=await reviewerCtx.storageState();
    r6ReviewerId=reviewerId;
  } finally {
    await reviewerCtx.close();
  }

  // CUW-E: activate the three optional domains only in this disposable CI
  // database, exercise the actual Domain APIs and UI, and restore overrides.
  const optionalModules = ['finance','marketing','product_management','growth'];
  const previousModules = new Map();
  for (const module of optionalModules) {
    const state = sqlExecute("SELECT enabled FROM cos_organization_modules WHERE organization_id='default' AND module_id='"+module+"'");
    assert(['','0','1'].includes(state),'Unexpected module override');
    previousModules.set(module,state);
    sqlExecute("INSERT INTO cos_organization_modules(organization_id,module_id,enabled) VALUES ('default','"+module+"',1) ON DUPLICATE KEY UPDATE enabled=1");
  }
  try {
    await page.setViewportSize({width:1440,height:1000});
    // Use the existing native Product and Marketing forms from the canonical
    // Workspace routes, then read the results independently through Capability.
    const productPage=await page.goto(abs('/product-management'),{waitUntil:'domcontentloaded'});
    assert(productPage?.status()===200,'CUW-E native Product catalog unavailable');
    const productForm=page.locator('form[method="post"][action="/product-management/products"]');
    assert(await productForm.count()===1,'CUW-E native Product create form unavailable');
    const productCreate=await admin.request.post(abs('/product-management/products'),{form:{
      csrf_token:await productForm.locator('input[name="csrf_token"]').inputValue(),
      idempotency_key:await productForm.locator('input[name="idempotency_key"]').inputValue(),
      name:'CUW E Product '+uid,sku:'CUWE-'+uid,type:'stock',uom:'pcs',track_inventory:'1'
    },maxRedirects:0});
    const productId=(productCreate.headers()['location']||'').match(/products\/([a-f0-9]{32})/)?.[1];
    assert(productCreate.status()===303&&productId,'CUW-E native Product form failed');
    const product=await invoke(admin,'product_management.product.get',{product_id:productId},csrf);
    assert(product.data?.product?.product_id===productId,'CUW-E native product independent readback failed');
    // Local manual Growth evidence (fixture, not an external market observation).
    // Use the existing Growth lifecycle, not direct SQL to invent a qualified state.
    const growthPost=async(path,data,suffix,status=200)=>{
      const res=await admin.request.post(abs('/api/v1/growth/'+path),{
        data,headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'r6-growth-'+uid+'-'+suffix},maxRedirects:0});
      return (await json(res,'R6 Growth '+suffix,status)).data;
    };
    const subject={subject_type:'product',subject_id:productId};
    const signal=await growthPost('signals',{...subject,signal_type:'pilot_manual_observation',
      source_reference:'ci-fixture:'+uid,facts:{observed:'local pilot fixture'},confidence:0.8,
      occurred_at:new Date(Date.now()-60000).toISOString()},'signal',201);
    const signalId=signal.signal_id;
    assert(/^GSIG-[A-F0-9]{20}$/.test(signalId||''),'R6 native signal missing');
    const candidate=await growthPost('candidates',{...subject,opportunity_type:'customer_acquisition',
      growth_mode:'acquire',target_domain:'marketing',signal_ids:[signalId]},'candidate',201);
    const candidateId=candidate.candidate_id;
    assert(/^GCND-[A-F0-9]{20}$/.test(candidateId||'')&&candidate.status==='detected','R6 candidate not detected');
    const premature=await page.goto(abs('/marketing/campaigns?growth_candidate='+candidateId),{waitUntil:'domcontentloaded'});
    assert(premature?.status()===200&&await page.locator('[data-growth-source-unavailable]').count()===1,
      'R6 unqualified candidate offered as verified');
    const initialForm=page.locator('form[method="post"][action="/marketing/campaigns"]');
    const invalidCampaign=await admin.request.post(abs('/marketing/campaigns'),{form:{
      csrf_token:await initialForm.locator('[name="csrf_token"]').inputValue(),
      idempotency_key:'r6-unqualified-'+uid,name:'Invalid Growth draft '+uid,
      business_objective:'No unqualified source',growth_candidate_id:candidateId},maxRedirects:0});
    assert(invalidCampaign.status()===422,'R6 unqualified source accepted');
    await growthPost('candidates/'+candidateId+'/research/manual',{why_it_matters:'Pilot local demand',
      problem_hypothesis:'Product demand to be tested',why_now:'Local acceptance fixture',
      evidence_ids:[signalId],confidence:0.8},'research');
    const dimension={score:70,reason:'Fixture planning evidence',evidence_ids:[signalId],model_version:'ci-fixture-v1'};
    await growthPost('candidates/'+candidateId+'/score',{fit:dimension,need:dimension,timing:dimension,
      access:dimension,value:dimension,confidence:0.8},'score');
    const growthQualified=await growthPost('candidates/'+candidateId+'/qualify',{reason:'Local pilot review'},'qualify');
    assert(growthQualified.status==='qualified','R6 Growth candidate not qualified');
    const opportunityPage=await page.goto(abs('/growth/candidates/'+candidateId),{waitUntil:'domcontentloaded'});
    assert(opportunityPage?.status()===200,'R6 Growth opportunity page unavailable');
    const growthLink=page.locator('[data-growth-marketing-draft] a');
    assert(await growthLink.count()===1,'R6 Growth to Marketing draft link missing');
    const growthPath=await growthLink.getAttribute('href');
    assert(new URL(growthPath,base).searchParams.get('growth_candidate')===candidateId,'R6 wrong Growth source');
    const nativeMarketing=await page.goto(abs(growthPath),{waitUntil:'domcontentloaded'});
    assert(nativeMarketing?.status()===200&&new URL(page.url()).pathname==='/marketing/campaigns','CUW-E native Marketing authentication/route unavailable');
    assert(await page.locator('[data-growth-source-preview="'+candidateId+'"]').count()===1,'R6 native Growth source preview unavailable');
    const campaignForm=page.locator('form[method="post"][action="/marketing/campaigns"]');
    assert(await campaignForm.count()===1,'CUW-E native Marketing create form unavailable');
    const campaignPost={
      csrf_token:await campaignForm.locator('input[name="csrf_token"]').inputValue(),
      idempotency_key:await campaignForm.locator('input[name="idempotency_key"]').inputValue(),
      name:'CUW E Campaign '+uid,business_objective:'CI local read projection',brief:'No provider execution',product_refs:productId,
      growth_candidate_id:await campaignForm.locator('[name="growth_candidate_id"]').inputValue()
    };
    assert(campaignPost.growth_candidate_id===candidateId,'R6 candidate was not prefilled');
    const invalidSource=await admin.request.post(abs('/marketing/campaigns'),{form:{...campaignPost,
      growth_candidate_id:'GCND-'+'F'.repeat(20)},maxRedirects:0});
    assert(invalidSource.status()===422,'R6 missing Growth source accepted');
    const campaignCreate=await admin.request.post(abs('/marketing/campaigns'),{form:campaignPost,maxRedirects:0});
    const campaignId=(campaignCreate.headers()['location']||'').match(/campaigns\/(mkt-[a-f0-9]{24})/)?.[1];
    assert(campaignCreate.status()===303&&campaignId,'CUW-E native Marketing form failed');
    const campaign=await invoke(admin,'marketing.campaign.get',{id:campaignId},csrf);
    assert(campaign.data?.campaign?.id===campaignId,'CUW-E native campaign independent readback failed');
    const growthSource=campaign.data.campaign.growth_source;
    assert(growthSource?.candidate_id===candidateId&&growthSource.candidate_status==='qualified'
      &&growthSource.signal_ids.length===1&&growthSource.signal_ids[0]===signalId
      &&/^[a-f0-9]{64}$/.test(growthSource.evidence_sha256||'')&&!('facts' in growthSource),
      'R6 verified Growth source not persisted or raw facts escaped owner');
    const replayCampaign=await admin.request.post(abs('/marketing/campaigns'),{form:campaignPost,maxRedirects:0});
    assert(replayCampaign.status()===303&&replayCampaign.headers()['location']===campaignCreate.headers()['location'],
      'R6 campaign replay duplicated');
    const savedSnapshot=sqlExecute("SELECT JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.growth_source.evidence_sha256')) FROM marketing_campaign_revisions WHERE organization_id='default' AND campaign_id='"+campaignId+"' AND revision=1");
    assert(savedSnapshot===growthSource.evidence_sha256,'R6 immutable source revision differs');
    add('CUWE.native_product_marketing_forms',{product_id:productId,campaign_id:campaignId});
    add('R6.growth_marketing_provenance',{candidate_id:candidateId,signal_id:signalId,campaign_id:campaignId,
      evidence_hash:growthSource.evidence_sha256,unqualified:'denied',missing:'denied',replay:'verified',source:'LOCAL_FIXTURE'});

    await page.goto(abs('/workspace/unified/business/finance.budget'),{waitUntil:'domcontentloaded'});
    const budgetPath='/workspace/unified/business/finance.budget/new';
    const draftLink=page.locator('a[href="'+budgetPath+'"]');
    assert(await draftLink.count()===1,'CUW-E Finance draft link missing');
    await page.goto(abs('/marketing/campaigns/'+campaignId),{waitUntil:'domcontentloaded'});
    const budgetDraftLink=page.locator('[data-r6-budget-draft]');
    assert(await budgetDraftLink.count()===1,'R6 native Marketing to Finance draft link missing');
    const budgetDraftHref=await budgetDraftLink.getAttribute('href');
    assert(new URL(budgetDraftHref,base).searchParams.get('campaign')===campaignId,'R6 wrong budget source');
    await page.goto(abs(budgetDraftHref),{waitUntil:'domcontentloaded'});
    const budgetForm=page.locator('[data-cos-budget-draft-form]');
    assert(await budgetForm.locator('[name="source_ref"]').inputValue()===campaignId,'R6 budget source not prefilled');
    await budgetForm.waitFor({state:'visible'});
    const budgetPost={csrf_token:await budgetForm.locator('input[name="csrf_token"]').inputValue(),
      idempotency_key:await budgetForm.locator('input[name="idempotency_key"]').inputValue(),
      name:'CUW E Budget '+uid,source_ref:campaignId,currency:'EUR',period_start:'2026-11-01',
      period_end:'2026-12-31',limit_minor:'10000'};
    const budgetBad=await admin.request.post(abs(budgetPath),{form:{...budgetPost,csrf_token:'bad'},maxRedirects:0});
    assert(budgetBad.status()===403,'CUW-E Finance draft accepted invalid CSRF');
    const budgetWrong=await admin.request.post(abs(budgetPath),{form:{...budgetPost,source_ref:'mkt-'+'f'.repeat(24)},maxRedirects:0});
    assert(budgetWrong.status()===422,'CUW-E Finance draft accepted unavailable source');
    const budgetInvalid=await admin.request.post(abs(budgetPath),{form:{...budgetPost,limit_minor:'-1'},maxRedirects:0});
    assert(budgetInvalid.status()===422,'CUW-E Finance accepted negative budget');
    for(const field of ['name','source_ref','currency','period_start','period_end','limit_minor']){
      await budgetForm.locator('input[name="'+field+'"]').fill(budgetPost[field]);
    }
    const [budgetResponse]=await Promise.all([
      page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===budgetPath),
      budgetForm.locator('button[type="submit"]').click()
    ]);
    assert(budgetResponse.status()===200,'CUW-E Finance draft returned '+budgetResponse.status());
    const budgetReceipt=page.locator('[data-cos-budget-draft-verified]');
    await budgetReceipt.waitFor({state:'visible'});
    const budgetId=await budgetReceipt.getAttribute('data-cos-budget-draft-verified');
    assert(/^finb-[a-f0-9]{24}$/.test(budgetId||''),'CUW-E verified native budget missing');
    const budget=await invoke(admin,'finance.budget.envelope.get',{id:budgetId},csrf);
    assert(budget.data?.envelope?.state==='DRAFT'&&budget.data.envelope.revision===1
      &&budget.data.envelope.reserved_minor===0&&budget.data.envelope.committed_minor===0,
      'CUW-E draft activated, reserved or committed a budget');
    const budgetReplay=await admin.request.post(abs(budgetPath),{form:budgetPost,maxRedirects:0});
    assert(budgetReplay.status()===200&&(await budgetReplay.text()).includes('data-cos-budget-draft-verified="'+budgetId+'"'),
      'CUW-E Finance draft replay did not reconcile original receipt');
    assert(sqlExecute("SELECT COUNT(*) FROM cos_finance_budget_envelopes WHERE organization_id='default' AND name='"+budgetPost.name+"'")==='1',
      'CUW-E Finance duplicate budget draft or invalid submission wrote');
    add('CUWE.finance_human_draft_and_receipt',{budget_id:budgetId,revision:1,csrf:'denied',invalid:'denied',replay:'verified',reserved:0,committed:0});
    const order=await invoke(admin,'sales.order.create',
      {currency:'EUR',lines:[{sku:'CUWE-'+uid,title:'CI native order',quantity:1,unit_price:'12.00'}],total:'12.00',
        attribution:{utm_source:'website',utm_medium:'organic',utm_campaign:campaignId}},
      csrf,'cuwe-order-'+uid);
    const orderId=order.data?.order?.order_id;
    assert(order.ok&&/^[a-f0-9]{32}$/.test(orderId||''),'CUW-E native order draft missing');
    // R6 bounded, same-Campaign native journey. The Shopify/Meta/Hermes
    // live edges and actual business outcome remain BLOCKED. Never assert
    // a SKU-only native Order proves provider or Product-line identity.
    const variantId=product.data.product.variants?.[0]?.variant_id;
    assert(/^[a-f0-9]{32}$/.test(variantId||''),'R6 native Product variant missing');
    const campaignPath='/marketing/campaigns/'+campaignId;
    const r6Query=new URLSearchParams({product_id:productId,variant_id:variantId,currency:'EUR',r6_budget:budgetId,r6_order:orderId});
    const r6Path=campaignPath+'?'+r6Query;
    const r6Visit=async (p,path=r6Path)=>{
      const response=await p.goto(abs(path),{waitUntil:'domcontentloaded'});
      assert(response?.status()===200,'R6 native Campaign read failed HTTP '+response?.status());
    };
    const stage=(p,name)=>p.locator('[data-r6-commercial-journey] [data-r6-stage="'+name+'"]');
    const boundary=async(p,name,status,reference=null)=>{
      const el=stage(p,name);
      assert(await el.count()===1&&await el.getAttribute('data-r6-boundary')===status
        &&await el.getAttribute('data-r6-reference')===reference,'R6 wrong boundary/reference: '+name);
      return el;
    };
    const formValues=async(form,keys)=>Object.fromEntries(await Promise.all(keys.map(async k=>[
      k,await form.locator('input[name="'+k+'"]').inputValue()
    ])));
    await r6Visit(page);
    assert(await page.locator('[data-r6-commercial-journey][data-r6-campaign="'+campaignId+'"]').count()===1,
      'R6 same Campaign projection missing');
    await boundary(page,'product','READ_ONLY',productId);
    const financeStage=await boundary(page,'finance','READ_ONLY',budgetId);
    assert(await financeStage.getAttribute('data-r6-budget-state')==='DRAFT','R6 budget not draft');
    const salesStage=await boundary(page,'sales','READ_ONLY',orderId);
    const evidenceHash=await salesStage.getAttribute('data-r6-evidence');
    assert(await salesStage.getAttribute('data-r6-basis')==='OPERATOR_RECORDED_UTM'
      &&/^[a-f0-9]{64}$/.test(evidenceHash||''),'R6 native placement evidence not exact');
    const growthStage=await boundary(page,'growth','READ_ONLY',candidateId);
    assert(await growthStage.getAttribute('data-growth-evidence')===growthSource.evidence_sha256,'R6 Growth source digest mismatch');
    // An inactive Growth Domain must not present the historical source as current.
    sqlExecute("UPDATE cos_organization_modules SET enabled=0 WHERE organization_id='default' AND module_id='growth'");
    try {
      await r6Visit(page);
      const stale=await boundary(page,'growth','BLOCKED',candidateId);
      assert(await stale.getAttribute('data-growth-evidence')===growthSource.evidence_sha256,'R6 historical source lost');
    } finally {sqlExecute("UPDATE cos_organization_modules SET enabled=1 WHERE organization_id='default' AND module_id='growth'");}
    await r6Visit(page);
    await boundary(page,'growth','READ_ONLY',candidateId);
    for(const name of ['shopify','proposal','meta','outcome','operations'])await boundary(page,name,'BLOCKED');
    const inspect=await invoke(admin,'marketing.attribution.commerce.inspect',
      {campaign_id:campaignId,plan_id:null,order_id:orderId},csrf);
    const placement=inspect.data?.evidence;
    assert(inspect.data?.state==='MATCHED'&&placement?.evidence_hash===evidenceHash
      &&placement.order_id===orderId&&placement.utm_campaign===campaignId
      &&placement.currency==='EUR'&&placement.placed_total_minor===1200,
      'R6 independent canonical Sales evidence readback mismatch');
    for(const [name,prefix,selection] of [
      ['product','/product-management/products/',productId],
      ['finance','/workspace/unified/business/finance.budget','finance.budget:'+budgetId],
      ['sales','/workspace/unified/business/sales.order','sales.order:'+orderId]
    ]){
      // Match the record-opening URL, not the separate draft-creation route.
      const ownerLink=stage(page,name).locator('a[href^="'+prefix+(name==='product'?'':'?')+'"]');
      assert(await ownerLink.count()===1,'R6 owner record link missing or ambiguous: '+name);
      const destination=await ownerLink.getAttribute('href');
      const destUrl=new URL(destination,base);
      assert(name==='product'?destUrl.pathname===prefix+selection:destUrl.searchParams.get('selected')===selection,
        'R6 wrong owner deep link: '+name);
      const evidencePage=await admin.newPage();
      try{
        const detailResponse=await evidencePage.goto(destUrl.toString(),{waitUntil:'domcontentloaded'});
        assert(detailResponse?.status()===200,'R6 owner link failed '+name);
        if(name!=='product')assert(await evidencePage.locator('[data-cos-selected-entity="'+selection+'"]').count()===1,
          'R6 owner link did not open exact record '+name);
      }finally{await evidencePage.close();}
    }
    add('R6.native_same_campaign_readbacks',{product_id:productId,variant_id:variantId,campaign_id:campaignId,
      budget_id:budgetId,order_id:orderId,placement_event_id:placement.placement_event_id,evidence_hash:evidenceHash,
      source:'native_operator',currency:'EUR',provider_execution:'BLOCKED'});

    const creativeForm=page.locator('form[action="'+campaignPath+'/creatives"]');
    const creativePost=await formValues(creativeForm,['csrf_token','idempotency_key']);
    const creativeResponse=await admin.request.post(abs(campaignPath+'/creatives'),{form:{...creativePost,
      headline:'R6 local creative '+uid,primary_text:'Manual bounded draft for native CI review.',
      call_to_action:'Learn more',destination_url:'https://example.com/item',language:'uk',
      product_ref:productId,variant_ref:variantId},maxRedirects:0});
    assert(creativeResponse.status()===303,'R6 native creative failed '+creativeResponse.status());
    await r6Visit(page);
    const proposalForm=page.locator('form[action="'+campaignPath+'/proposals"]');
    const proposalPost=await formValues(proposalForm,['csrf_token','idempotency_key','campaign_revision','creative_id','creative_revision','evidence_ref']);
    const proposalResponse=await admin.request.post(abs(campaignPath+'/proposals'),{form:{...proposalPost,
      recommendation:'Review a bounded native draft only.',rationale:'No media or commercial outcome is verified.',
      evidence_note:'CI manual hypothesis, not a provider fact.'},maxRedirects:0});
    assert(proposalResponse.status()===303,'R6 native human proposal failed '+proposalResponse.status());
    await r6Visit(page);
    const proposal=page.locator('[data-r6-proposal]');
    const proposalId=await proposal.getAttribute('data-r6-proposal');
    assert(proposalId&&await proposal.getAttribute('data-r6-proposal-state')==='PROPOSED','R6 proposal not persisted');
    const reviewPath=campaignPath+'/proposals/'+proposalId+'/review';
    assert(await page.locator('form[action="'+reviewPath+'"]').count()===0,'R6 self-review enabled in UI');
    const selfReview=await admin.request.post(abs(reviewPath),{form:{
      csrf_token:creativePost.csrf_token,idempotency_key:'r6-self-'+uid,expected_revision:'1',
      decision:'ACCEPT',reason:'Forbidden author review.'},maxRedirects:0});
    assert(selfReview.status()===422,'R6 self-review not denied: '+selfReview.status());
    await r6Visit(page);
    assert(await proposal.getAttribute('data-r6-proposal-state')==='PROPOSED','R6 denied review changed proposal');
    const independent=await browser.newContext({storageState:r6ReviewerStorage});
    try{
      const reviewerPage=await independent.newPage();
      await r6Visit(reviewerPage,campaignPath);
      const reviewForm=reviewerPage.locator('form[action="'+reviewPath+'"]');
      assert(await reviewForm.count()===1,'R6 independent reviewer UI unavailable');
      const reviewPost=await formValues(reviewForm,['csrf_token','idempotency_key','expected_revision']);
      const reviewed=await independent.request.post(abs(reviewPath),{form:{...reviewPost,
        decision:'ACCEPT',reason:'Independent CI manager accepts recommendation only.'},maxRedirects:0});
      assert(reviewed.status()===303,'R6 independent review failed '+reviewed.status());
    }finally{await independent.close();}
    await r6Visit(page);
    assert(await proposal.getAttribute('data-r6-proposal-state')==='ACCEPTED','R6 accepted proposal readback missing');
    await boundary(page,'proposal','READ_ONLY');
    const nativeReview=sqlExecute("SELECT CONCAT(status,'|',reviewed_by) FROM marketing_analyst_proposals WHERE organization_id='default' AND id='"+proposalId+"'");
    assert(nativeReview==='ACCEPTED|'+r6ReviewerId,'R6 native reviewer not independently recorded');
    const latestCampaign=await invoke(admin,'marketing.campaign.get',{id:campaignId},csrf);
    assert(latestCampaign.data?.campaign?.status===campaign.data.campaign.status,
      'R6 recommendation acceptance changed Campaign activation');
    add('R6.human_creative_independent_review',{campaign_id:campaignId,creative_id:proposalPost.creative_id,
      proposal_id:proposalId,reviewer_id:r6ReviewerId,self_review:'denied',proposal_state:'ACCEPTED',activation:'BLOCKED'});

    // Capture native screenshots of the selected read-only evidence, not
    // fabricated design mockups, with both persisted shell themes.
    for(const theme of ['dark','light']){
      await page.setViewportSize({width:1440,height:1000});
      await selectWorkspaceTheme(page,theme);
      await r6Visit(page);
      for(const width of [1440,390]){
        await page.setViewportSize({width,height:900});
        const panel=page.locator('[data-r6-commercial-journey]');
        assert(await panel.locator('[data-r6-disclosure]').getAttribute('open')!==null,'R6 evidence disclosure closed');
        const overflow=await panel.evaluate(el=>el.scrollWidth-el.clientWidth);
        assert(overflow<=2,'R6 evidence panel overflow '+width+': '+overflow);
        const screenshot='g4-r6-'+theme+'-'+width+'.png';
        await panel.screenshot({path:evidenceDir+'/'+screenshot,animations:'disabled'});
        // Tall element captures can overlap with sticky Shell chrome.
        // Keep an actual viewport screenshot as separate review evidence.
        await panel.locator('h3').scrollIntoViewIfNeeded();
        const viewportScreenshot='g4-r6-viewport-'+theme+'-'+width+'.png';
        await page.screenshot({path:evidenceDir+'/'+viewportScreenshot,animations:'disabled'});
        add('R6.native_visual.'+theme+'.'+width,{screenshot,viewport_screenshot:viewportScreenshot,document_width:width,panel_overflow:overflow});
      }
    }
    await page.setViewportSize({width:1440,height:1000});
    const analyticsHref=await page.locator('[data-r6-analytics-link]').getAttribute('href');
    const analyticsUrl=new URL(analyticsHref,base);
    assert(analyticsUrl.pathname==='/marketing/performance'&&analyticsUrl.searchParams.get('analytics_campaign')===campaignId
      &&analyticsUrl.searchParams.get('commerce_order_id')===orderId,'R6 incorrect analytics link scope');
    const analyticsResponse=await page.goto(analyticsUrl.toString(),{waitUntil:'domcontentloaded'});
    assert(analyticsResponse?.status()===200
      &&await page.locator('[data-r6-order-inspection="MATCHED"]').count()===1
      &&await page.locator('[data-r6-commerce-report="'+campaignId+'"]').count()===1,'R6 exact analytics scope unavailable');
    const captureForm=page.locator('form[action^="/marketing/attribution/commerce/capture?"]');
    assert(await captureForm.getAttribute('data-turbo')==='false','R6 direct receipt-producing POST must disable Turbo redirect interception');
    const capturePost={...await formValues(captureForm,['csrf_token','idempotency_key','campaign_id','plan_id']),order_ids:orderId};
    const captureUrl=new URL(await captureForm.getAttribute('action'),base).toString();
    await captureForm.locator('textarea[name="order_ids"]').fill(orderId);
    const [captureResponse]=await Promise.all([
      page.waitForResponse(r=>r.request().method()==='POST'&&r.url()===captureUrl),
      captureForm.locator('button').click()
    ]);
    assert(captureResponse.status()===200,'R6 native attribution capture HTTP '+captureResponse.status());
    const captureHtml=await captureResponse.text();
    assert(captureHtml.includes('data-r6-commerce-capture="'+orderId+'"'),
      'R6 response did not contain native capture receipt (not merely a 200)');
    const captured=page.locator('[data-r6-commerce-capture="'+orderId+'"]');
    await captured.waitFor({state:'visible'});
    const captureId=await captured.getAttribute('data-r6-capture-evidence');
    assert(captureId&&await captured.getAttribute('data-r6-capture-state')==='RECORDED','R6 attribution receipt missing');
    const r6Replay=await admin.request.post(captureUrl,{form:capturePost,maxRedirects:0});
    assert(r6Replay.status()===200&&(await r6Replay.text()).includes('data-r6-capture-evidence="'+captureId+'"'),
      'R6 capture replay did not reconcile same evidence');
    const reportInput={campaign_id:campaignId,plan_id:null,window_start:analyticsUrl.searchParams.get('analytics_from'),
      window_end:analyticsUrl.searchParams.get('analytics_to')};
    const report=await invoke(admin,'marketing.analytics.commerce.report',reportInput,csrf);
    const commerce=report.data;
    assert(commerce?.placed_orders===1&&commerce.placed_order_value?.length===1
      &&commerce.placed_order_value[0].currency==='EUR'&&commerce.placed_order_value[0].minor===1200
      &&commerce.net_cash_received===null&&commerce.recognized_revenue===null&&commerce.roas===null
      &&commerce.causal_attribution===false&&commerce.financial_evidence_status==='NO_EVIDENCE',
      'R6 report invented money, causality or incomplete source scope');
    await page.screenshot({path:evidenceDir+'/g4-r6-attribution-receipt.png',fullPage:true,animations:'disabled'});
    const latestBudget=await invoke(admin,'finance.budget.envelope.get',{id:budgetId},csrf);
    assert(latestBudget.data?.envelope?.state==='DRAFT'&&latestBudget.data.envelope.reserved_minor===0
      &&latestBudget.data.envelope.committed_minor===0,'R6 evidence or review moved money');
    add('R6.native_attribution_capture_replay_no_money',{campaign_id:campaignId,order_id:orderId,
      capture_id:captureId,financial_evidence_status:commerce.financial_evidence_status,
      placed_orders:1,placed_total_minor:1200,currency:'EUR',causal_attribution:false});

    // A same-tenant but different Campaign must not expose evidence as
    // related; a non-existent paid plan must not fall back to Campaign.
    await page.goto(abs('/marketing/campaigns'),{waitUntil:'domcontentloaded'});
    const otherForm=page.locator('form[action="/marketing/campaigns"]');
    const otherPost=await formValues(otherForm,['csrf_token','idempotency_key']);
    const otherCreate=await admin.request.post(abs('/marketing/campaigns'),{form:{...otherPost,
      name:'R6 unrelated campaign '+uid,business_objective:'Scope isolation',brief:'No external work'},maxRedirects:0});
    const otherId=(otherCreate.headers()['location']||'').match(/campaigns\/(mkt-[a-f0-9]{24})/)?.[1];
    assert(otherCreate.status()===303&&otherId&&otherId!==campaignId,'R6 unrelated native Campaign missing');
    await r6Visit(page,'/marketing/campaigns/'+otherId+'?'+r6Query);
    for(const name of ['product','finance','sales'])await boundary(page,name,'BLOCKED');
    await r6Visit(page,r6Path+'&paid_plan=mkpl-'+'f'.repeat(24));
    for(const name of ['finance','sales'])await boundary(page,name,'BLOCKED');
    assert(await page.locator('[data-r6-analytics-link]').count()===0
      &&await page.locator('[data-r6-scope-form]').count()===0,'R6 invalid plan silently fell back to Campaign');
    const r6Buyer=await browser.newContext({storageState:restrictedStorage});
    try{
      const denied=await r6Buyer.request.get(abs(r6Path),{maxRedirects:0});
      assert(denied.status()===403,'R6 buyer was not denied: '+denied.status());
    }finally{await r6Buyer.close();}
    add('R6.scope_and_role_negative',{unrelated_campaign:'denied',invalid_paid_plan:'denied',buyer:403});
    const sourceHead=JSON.parse(readFileSync(process.env.GITHUB_EVENT_PATH,'utf8')).pull_request?.head?.sha||process.env.GITHUB_SHA;
    assert(/^[a-f0-9]{40}$/.test(sourceHead||''),'R6 exact CI source missing');
    const r6Evidence={schema:1,environment:'disposable GitHub Actions tenant',tenant:'default',
      source_head_sha:sourceHead,checkout_commit:execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim(),
      checkout_tree:execFileSync('git',['rev-parse','HEAD^{tree}'],{encoding:'utf8'}).trim(),run_id:process.env.GITHUB_RUN_ID,
      tested_at:new Date().toISOString(),actor_id:sqlExecute("SELECT id FROM tn_users WHERE organization_id='default' AND email='"+email+"'"),
      reviewer_id:r6ReviewerId,product_id:productId,variant_id:variantId,campaign_id:campaignId,
      growth_candidate_id:candidateId,growth_signal_id:signalId,growth_evidence_sha256:growthSource.evidence_sha256,
      growth_source_kind:'LOCAL_FIXTURE',
      creative_id:proposalPost.creative_id,proposal_id:proposalId,budget_id:budgetId,order_id:orderId,
      placement_event_id:placement.placement_event_id,evidence_hash:evidenceHash,capture_id:captureId,
      occurred_at:placement.occurred_at,currency:'EUR',placed_total_minor:1200,
      boundaries:{shopify:'BLOCKED',product:'READ_ONLY',growth:'READ_ONLY',marketing:'READ_ONLY',manual_proposal:'SIMULATED',
        hermes:'BLOCKED',budget_draft:'SIMULATED',external_provider:'BLOCKED',native_sales_placement:'SIMULATED',
        attribution_capture:'SIMULATED',finance_actual_payment:'BLOCKED',operations_goal_correlation:'BLOCKED',business_outcome:'BLOCKED'},
      budget:{state:'DRAFT',reserved_minor:0,committed_minor:0},financial_evidence_status:'NO_EVIDENCE',
      causal_attribution:false,recognized_revenue:null,roas:null,manual_acceptance:'NOT_TESTED',
      gaps:['Shopify store and Product/Order provider provenance','Live independently sourced Growth market observation','native Product-line activation and identity',
        'certified live Hermes/Meta worker and independent paid approval','actual Finance payment/settlement','same journey Goal/Run correlation','independent staging review']};
    writeFileSync(evidenceDir+'/r6-commercial-journey.json',JSON.stringify(r6Evidence,null,2)+'\n');
    const samples=[
      ['pm.catalog','product_management.product',productId,'CUWE-'+uid],
      ['marketing.campaigns','marketing.campaign',campaignId,'CUW E Campaign '+uid],
      ['finance.budget','finance.budget',budgetId,'CUW E Budget '+uid],
      ['sales.order','sales.order',orderId,orderId],
      ['finance.payments','finance.order_payment',orderId,orderId]
    ];
    for(const [workspace,type,id,query] of samples){
      const locator='[data-entity-ref="'+type+':'+id+'"]';
      const search=await page.goto(abs('/workspace/unified/business/'+workspace+'?q='+encodeURIComponent(query)),{waitUntil:'domcontentloaded'});
      assert(search?.status()===200&&await page.locator(locator).count()===1,'CUW-E native list unavailable: '+workspace);
      await checkLocalWorkspaceNavigation(workspace,{'pm.catalog':7,'marketing.campaigns':5,'finance.budget':2,'sales.order':4,'finance.payments':2}[workspace]);
      const selected=await page.goto(abs('/workspace/unified/business/'+workspace+'?q='+encodeURIComponent(query)+'&selected='+encodeURIComponent(type+':'+id)),{waitUntil:'domcontentloaded'});
      assert(selected?.status()===200&&await page.locator('[data-cos-selected-entity="'+type+':'+id+'"] [data-cos-business-summary] .cos-entity-summary__item').count()>0,
        'CUW-E exact detail unavailable: '+workspace);
      await page.setViewportSize({width:390,height:844});
      assert(await page.locator(locator).evaluate(el=>getComputedStyle(el).display)==='grid','CUW-E mobile list is not laid out as entity cards: '+workspace);
      const overflow=await page.evaluate(()=>Math.max(document.documentElement.scrollWidth,document.body.scrollWidth)-document.documentElement.clientWidth);
      assert(overflow<=2,'CUW-E mobile overflow for '+workspace+': '+overflow);
      await page.screenshot({path:evidenceDir+'/cuw-e-'+workspace.replace('.','-')+'-mobile.png',animations:'disabled'});
      for(const theme of ['dark','light']){
        await page.setViewportSize({width:1440,height:1000});
        await selectWorkspaceTheme(page,theme);
        for(const width of [1440,390]){
          await page.setViewportSize({width,height:900});
          const visual=await workspaceVisualMetrics(page,theme);
          const screenshot='g3-'+workspace.replace('.','-')+'-'+theme+'-'+width+'.png';
          await page.screenshot({path:evidenceDir+'/'+screenshot,animations:'disabled'});
          add('G3.domain_visual.'+workspace+'.'+theme+'.'+width,{...visual,screenshot});
        }
      }
      await page.setViewportSize({width:1440,height:1000});
      const unavailable=type+':'+(type==='finance.budget'?'finb-'+'f'.repeat(24):type==='marketing.campaign'?'mkt-'+'f'.repeat(24):'f'.repeat(32));
      const forbidden=await page.goto(abs('/workspace/unified/business/'+workspace+'?q='+encodeURIComponent(query)+'&selected='+encodeURIComponent(unavailable)),{waitUntil:'domcontentloaded'});
      assert(forbidden?.status()===200&&await page.locator('[data-cos-selected-entity]').count()===0&&await page.locator('[data-cos-order-confirm]').count()===0,
        'CUW-E unavailable selection exposed detail or mutation: '+workspace);
      add('CUWE.native_list_detail_mobile.'+workspace,{entity_id:id,document_overflow:overflow,unavailable_selection:'denied'});
    }
    // Regression of the remaining active provider groups; no cross-domain
    // mega-menu or hidden global context directory.
    for(const [workspace,count] of [['growth.overview',10],['capital_markets.overview',23]]){
      const result=await page.goto(abs('/workspace/unified/business/'+workspace),{waitUntil:'domcontentloaded'});
      assert(result?.status()===200,'Active Domain overview unavailable: '+workspace);
      await checkLocalWorkspaceNavigation(workspace,count);
      await page.setViewportSize({width:390,height:900});
      const overflow=await page.evaluate(()=>Math.max(document.documentElement.scrollWidth,document.body.scrollWidth)-document.documentElement.clientWidth);
      assert(overflow<=2,'Domain navigation mobile overflow: '+workspace);
      await page.screenshot({path:evidenceDir+'/g3-local-'+workspace.replace('.','-')+'-390.png',animations:'disabled'});
      await page.setViewportSize({width:1440,height:1000});
    }
    // Explicit human confirmation, not payment, stock/fulfillment or provider execution.
    await page.goto(abs('/workspace/unified/business/sales.order?q='+orderId+'&selected=sales.order:'+orderId),{waitUntil:'domcontentloaded'});
    const confirmForm=page.locator('form[data-cos-order-confirm]');
    assert(await confirmForm.count()===1,'CUW-E controlled Sales order command form missing');
    const post={
      csrf_token:await confirmForm.locator('input[name="csrf_token"]').inputValue(),
      order_id:orderId,expected_revision:await confirmForm.locator('input[name="expected_revision"]').inputValue(),
      idempotency_key:await confirmForm.locator('input[name="idempotency_key"]').inputValue(),confirm:'yes'
    };
    const confirmationUrl=abs('/workspace/unified/business/sales.order/confirm');
    const bad=await admin.request.post(confirmationUrl,{form:{...post,csrf_token:'bad'},maxRedirects:0});
    assert(bad.status()===403,'CUW-E order confirmation accepted invalid CSRF');
    const guest=await browser.newContext();
    try {
      const anonymousMarketing=await guest.request.get(abs('/marketing/campaigns'),{maxRedirects:0});
      assert(anonymousMarketing.status()===302&&(anonymousMarketing.headers()['location']||'').includes('/auth/login'),
        'CUW-E unauthenticated Marketing route escaped firewall');
    } finally {await guest.close();}
    const buyer=await browser.newContext({storageState:restrictedStorage});
    try {
      for(const [workspace,type,id] of samples){
        const forbidden=await buyer.request.get(abs('/workspace/unified/business/'+workspace+'?selected='+encodeURIComponent(type+':'+id)),{maxRedirects:0});
        assert(forbidden.status()===403,'CUW-E buyer accessed active workspace '+workspace);
      }
      const buyerMarketing=await buyer.request.get(abs('/marketing/campaigns'),{maxRedirects:0});
      assert(buyerMarketing.status()===403,'CUW-E buyer escaped native Marketing gate');
      const deniedCampaign=await buyer.request.post(abs('/marketing/campaigns'),{form:{
        csrf_token:restrictedCsrf,idempotency_key:'cuwe-buyer-'+uid,name:'Blocked buyer '+uid,business_objective:'Forbidden'
      },maxRedirects:0});
      assert(deniedCampaign.status()===403,'CUW-E buyer created native Marketing campaign');
      const deniedBudget=await buyer.request.post(abs(budgetPath),{form:{...budgetPost,csrf_token:restrictedCsrf,idempotency_key:'cuw-'+'d'.repeat(32)},maxRedirects:0});
      const deniedOrder=await buyer.request.post(confirmationUrl,{form:{...post,csrf_token:restrictedCsrf},maxRedirects:0});
      assert(deniedBudget.status()===403&&deniedOrder.status()===403,'CUW-E buyer executed a controlled command');
      const beforeConfirm=await invoke(admin,'sales.order.lifecycle.read',{order_id:orderId},csrf);
      assert(beforeConfirm.data?.status==='placed'&&beforeConfirm.data.revision===1,'CUW-E denied buyer changed order');
      add('CUWE.active_workspace_and_commands_buyer_denied',{role:'buyer',workspaces:samples.length,budget:403,order:403});
    } finally {await buyer.close();}
    await confirmForm.locator('input[name="confirm"]').check();
    const [confirmationResponse]=await Promise.all([
      page.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).pathname.endsWith('/sales.order/confirm')),
      confirmForm.locator('button[type="submit"]').click()
    ]);
    assert(confirmationResponse.status()===200,'CUW-E human confirmation returned non-success response');
    await page.locator('[data-cos-order-confirmed]').waitFor({state:'visible'});
    assert(new URL(page.url()).pathname.endsWith('/sales.order/confirm'),'CUW-E confirmation receipt is not displayed on its native page');
    const verified=await invoke(admin,'sales.order.lifecycle.read',{order_id:orderId},csrf);
    assert(verified.data?.status==='confirmed'&&verified.data?.revision===2&&verified.data?.fulfilled_quantity===0,'CUW-E confirmation did not preserve native lifecycle/fulfillment');
    const replay=await admin.request.post(confirmationUrl,{form:post,maxRedirects:0});
    assert(replay.status()===200,'CUW-E duplicate confirmation did not reconcile original receipt');
    const stale=await admin.request.post(confirmationUrl,{form:{...post,idempotency_key:'cuw-'+(orderId==='f'.repeat(32)?'e':'f').repeat(32)},maxRedirects:0});
    assert(stale.status()===503,'CUW-E stale revision unexpectedly accepted');
    const after=await invoke(admin,'sales.order.lifecycle.read',{order_id:orderId},csrf);
    assert(after.data?.revision===2&&after.data?.fulfilled_quantity===0,'CUW-E replay/stale confirmation changed native order');
    add('CUWE.sales_order_human_command_and_receipt',{order_id:orderId,revision:2,csrf:'denied',replay:'verified',stale:'unverified'});
    // P1 native commercial journey: real UI commands and independent native readbacks.
    // No bank payment, provider request, production credentials or approval bypass.
    await page.goto(abs('/sales/leads'),{waitUntil:'domcontentloaded'});
    const leadCreate=page.locator('[data-cos-lead-create]');
    await leadCreate.locator('summary').click();
    const leadForm=leadCreate.locator('form');
    const leadPost={...await formValues(leadForm,['csrf_token','idempotency_key']),
      full_name:'P1 Pilot '+uid,email:'p1-'+uid+'@example.com',phone:'',message:'CI commercial intake'};
    const leadBad=await admin.request.post(abs('/sales/leads'),{form:{...leadPost,csrf_token:'invalid'},maxRedirects:0});
    assert(leadBad.status()===403,'P1 lead CSRF not denied');
    const leadCreated=await admin.request.post(abs('/sales/leads'),{form:leadPost,maxRedirects:0});
    const leadPath=leadCreated.headers()['location'];
    assert(leadCreated.status()===303&&/^\/sales\/leads\/[1-9][0-9]*$/.test(leadPath||''),'P1 lead native receipt missing');
    const leadReplay=await admin.request.post(abs('/sales/leads'),{form:leadPost,maxRedirects:0});
    assert(leadReplay.status()===303&&leadReplay.headers()['location']===leadPath,'P1 lead replay duplicated lead');
    await page.goto(abs(leadPath),{waitUntil:'domcontentloaded'});
    await page.locator('[data-sales-lead-ready="1"]').waitFor({state:'visible'});
    assert(await page.locator('[data-sales-surface="lead-workspace"]').count()===1&&
      (await page.locator('[data-sales-surface="lead-workspace"]').innerText()).includes(leadPost.full_name),'P1 native lead missing');
    const leadNumber=leadPath.split('/').pop();
    const leadRead=async(id=leadNumber)=> (await (await admin.request.get(abs('/api/v1/sales/leads/'+id))).json()).data;
    assert((await leadRead()).full_name===leadPost.full_name,'P1 canonical lead name missing');
    const editedName='P1 Edited '+uid;
    const editForm=page.locator('[data-sales-lead-contact-edit]');
    await editForm.locator('[name="full_name"]').fill(editedName);
    await editForm.locator('[name="message"]').fill('Updated pilot inquiry');
    await Promise.all([page.waitForResponse(r=>r.request().method()==='PATCH'&&new URL(r.url()).pathname==='/api/v1/sales/leads/'+leadNumber),
      editForm.locator('button[type="submit"]').click()]);
    await page.waitForLoadState('domcontentloaded');
    assert((await leadRead()).full_name===editedName&&(await leadRead()).message==='Updated pilot inquiry',
      'P1 contact edit did not persist');
    const deniedContact=await admin.request.patch(abs('/api/v1/sales/leads/'+leadNumber),{
      data:{email:'',phone:''},headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'p1-invalid-contact-'+uid}});
    assert(!deniedContact.ok()&&(await leadRead()).email===leadPost.email,'P1 invalid empty contact was persisted');
    const qualified=await admin.request.patch(abs('/api/v1/sales/leads/'+leadNumber),{
      data:{status:'qualified'},headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'p1-qualify-'+uid},maxRedirects:0});
    assert(qualified.ok(),'P1 lead qualification failed');
    const convert=await admin.request.post(abs('/api/v1/sales/leads/'+leadNumber+'/opportunity'),{
      data:{},headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'p1-convert-'+uid},maxRedirects:0});
    const converted=await convert.json();
    const dealNumber=converted.data?.case_id||converted.data?.deal_id;
    assert(convert.ok()&&converted.ok&&Number(dealNumber)>0,'P1 native lead conversion missing CRM customer/deal');
    const linkedLead=await leadRead();
    assert(Number(linkedLead.person_id)>0,'P1 conversion did not link native customer');
    const linkedEdit=await admin.request.patch(abs('/api/v1/sales/leads/'+leadNumber),{
      data:{full_name:'Invalid historical rewrite'},headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'p1-linked-contact-'+uid}});
    assert(!linkedEdit.ok()&&(await leadRead()).full_name===editedName,'P1 linked lead rewrote customer identity');
    const secondLead=await admin.request.post(abs('/sales/leads'),{form:{...leadPost,full_name:editedName,
      idempotency_key:leadPost.idempotency_key.slice(0,-1)+(leadPost.idempotency_key.endsWith('d')?'e':'d')},maxRedirects:0});
    const secondLeadPath=secondLead.headers()['location'];
    assert(secondLead.status()===303&&secondLeadPath!==leadPath,'P1 repeat inquiry should have a separate lead');
    const secondNumber=secondLeadPath.split('/').pop();
    const secondConversion=await admin.request.post(abs('/api/v1/sales/leads/'+secondNumber+'/opportunity'),{
      data:{},headers:{'X-CSRF-Token':csrf,'X-Idempotency-Key':'p1-second-convert-'+uid}});
    assert(secondConversion.ok()&&Number((await leadRead(secondNumber)).person_id)===Number(linkedLead.person_id),
      'P1 duplicate contact created a second customer');
    add('P1.crm_contact_edit_and_customer_reuse',{lead_id:leadNumber,second_lead_id:secondNumber,person_id:linkedLead.person_id,linked_edit:'denied'});
    // Plan revisions are immutable proposals, never additional runs.
    const goalRevisionId=sqlExecute("SELECT goal_id FROM cos_federation_goal_specs WHERE organization_id='default' AND JSON_UNQUOTE(JSON_EXTRACT(specification,'$.desired_result'))='UX07 CRM tasks "+uid+"' ORDER BY spec_version DESC LIMIT 1");
    assert(/^goal-[a-f0-9]{24}$/.test(goalRevisionId),'P1 original manual Goal missing');
    const buildPath='/workspace/goals/'+goalRevisionId+'/plans/build';
    const build={csrf_token:csrf,scenario:'small-tasks',task_count:'1',deal_1:String(dealNumber),title_1:'Call pilot customer',minutes_1:'60'};
    const firstPlan=await admin.request.post(abs(buildPath),{form:build,maxRedirects:0});
    const firstPlanUrl=new URL(firstPlan.headers()['location']||'/',base);
    const firstPlanId=firstPlanUrl.searchParams.get('plan');
    assert(firstPlan.status()===303&&/^plan-[a-f0-9]{24}$/.test(firstPlanId||''),'P1 manual plan proposal not saved');
    await page.goto(firstPlanUrl.toString(),{waitUntil:'domcontentloaded'});
    const planEdit=page.locator('form[action="'+buildPath+'"]');
    assert(await planEdit.locator('[name="title_1"]').inputValue()===build.title_1&&
      await planEdit.locator('[name="deal_1"]').inputValue()===build.deal_1,'P1 plan revision does not prefill prior operations');
    const secondPlan=await admin.request.post(abs(buildPath),{form:{...build,title_1:'Confirm pilot requirements',minutes_1:'120'},maxRedirects:0});
    const secondPlanId=new URL(secondPlan.headers()['location']||'/',base).searchParams.get('plan');
    assert(secondPlan.status()===303&&/^plan-[a-f0-9]{24}$/.test(secondPlanId||'')&&secondPlanId!==firstPlanId,'P1 plan edit did not create a new version');
    assert(sqlExecute("SELECT CONCAT(plan_version,'|',state) FROM cos_federation_plans WHERE organization_id='default' AND plan_id='"+firstPlanId+"'")==='1|proposed'&&
      sqlExecute("SELECT CONCAT(plan_version,'|',state) FROM cos_federation_plans WHERE organization_id='default' AND plan_id='"+secondPlanId+"'")==='2|proposed'&&
      Number(sqlExecute("SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='default' AND source_plan_id IN ('"+firstPlanId+"','"+secondPlanId+"')"))===0,
      'P1 revision mutated an old plan or executed');
    add('P1.immutable_manual_plan_revision',{goal_id:goalRevisionId,first_plan:firstPlanId,second_plan:secondPlanId,runs:0});
    // Commercial KPI is a real period read; building and revising a Plan never creates a Run.
    await page.goto(abs('/workspace/goals'),{waitUntil:'domcontentloaded'});
    const commercialDraftKey=await page.locator('form[action="/workspace/goals/create"] input[name="draft_key"]').inputValue();
    const commercialDraft={csrf_token:csrf,draft_key:commercialDraftKey,desired_result:'P1 confirmed sales '+uid,
      criterion:'finance.confirmed_sales',target:'10',deadline:'2099-11-27'};
    const commercialCreated=await admin.request.post(abs('/workspace/goals/create'),{form:commercialDraft,maxRedirects:0});
    const commercialUrl=new URL(commercialCreated.headers()['location']||'/',base);
    const commercialGoal=commercialUrl.searchParams.get('goal');
    assert(commercialCreated.status()===303&&/^goal-[a-f0-9]{24}$/.test(commercialGoal||''),'Commercial KPI Goal not created');
    const commercialReplay=await admin.request.post(abs('/workspace/goals/create'),{form:commercialDraft,maxRedirects:0});
    assert(commercialReplay.headers()['location']===commercialCreated.headers()['location'],'Commercial Goal replay created another Goal');
    await page.goto(commercialUrl.toString(),{waitUntil:'domcontentloaded'});
    const commercialCard=page.locator('[data-goal-id="'+commercialGoal+'"]');
    assert(await commercialCard.locator('[data-confirmed-sales-value="0"]').count()===1,'Commercial KPI did not show verified zero for new Goal');
    const commercialForm=commercialCard.locator('[data-commercial-plan-form]');
    assert(await commercialForm.locator('select[name="deal_id"] option[value="'+dealNumber+'"]').count()===1,'Native deal not available in commercial planner');
    const commercialBuild='/workspace/goals/'+commercialGoal+'/plans/build';
    const cp={csrf_token:csrf,scenario:'commercial',deal_id:String(dealNumber),title:'Commercial follow up',due_in_minutes:'60'};
    const badCP=await admin.request.post(abs(commercialBuild),{form:{...cp,deal_id:'999999999'},maxRedirects:0});
    assert((badCP.headers()['location']||'').includes('blocker='),'Unavailable commercial target was accepted');
    const commercialPlan=await admin.request.post(abs(commercialBuild),{form:cp,maxRedirects:0});
    const commercialPlanUrl=new URL(commercialPlan.headers()['location']||'/',base);
    const commercialPlanId=commercialPlanUrl.searchParams.get('plan');
    assert(commercialPlan.status()===303&&/^plan-[a-f0-9]{24}$/.test(commercialPlanId||''),'Native commercial Plan was not proposed');
    const commercialPlanReplay=await admin.request.post(abs(commercialBuild),{form:cp,maxRedirects:0});
    assert(commercialPlanReplay.headers()['location']===commercialPlan.headers()['location'],'Commercial Plan replay duplicated');
    await page.goto(commercialPlanUrl.toString(),{waitUntil:'domcontentloaded'});
    const commercialEdit=page.locator('[data-commercial-plan-form]');
    assert(await commercialEdit.locator('[name="title"]').inputValue()===cp.title &&
      await commercialEdit.locator('[name="deal_id"]').inputValue()===cp.deal_id,'Commercial Plan revision did not preload');
    const editedCommercial=await admin.request.post(abs(commercialBuild),{form:{...cp,title:'Edited commercial follow up'},maxRedirects:0});
    const cp2=new URL(editedCommercial.headers()['location']||'/',base).searchParams.get('plan');
    assert(/^plan-[a-f0-9]{24}$/.test(cp2||'')&&cp2!==commercialPlanId&&
      sqlExecute("SELECT CONCAT(plan_version,'|',state) FROM cos_federation_plans WHERE organization_id='default' AND plan_id='"+cp2+"'")==='2|proposed'&&
      Number(sqlExecute("SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='default' AND source_plan_id IN ('"+commercialPlanId+"','"+cp2+"')"))===0,
      'Commercial Plan revision was not immutable or executed');
    const unsignedAI=await admin.request.post(abs('/api/v1/capability-intents/commercial-goal'),{
      data:{kind:'federation.commercial_plan.v1',goal_id:commercialGoal,goal_version:1,rationale:'Unsigned',discovery:null,task:{deal_id:String(dealNumber),title:'Unsafe',due_in_minutes:60}}});
    assert(unsignedAI.status()===403,'Unsigned commercial AI proposal accepted or misrouted');
    assert(Number(sqlExecute("SELECT COUNT(*) FROM cos_capability_automation_intents WHERE organization_id='default' AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.goal_id'))='"+commercialGoal+"'"))===0,
      'Unsigned AI proposal created a durable intent');
    add('P1.commercial_kpi_and_manual_fallback',{goal_id:commercialGoal,observed:0,plan_id:commercialPlanId,new_plan:cp2,runs:0,unsigned_ai:'denied'});
    await page.goto(abs('/sales/deals/'+dealNumber),{waitUntil:'domcontentloaded'});
    const createHref=await page.locator('a[href^="/workspace/unified/business/sales.order/new"]').getAttribute('href');
    assert(new URL(createHref,base).searchParams.get('deal_id')===String(dealNumber),'P1 missing linked CRM order intake');
    // Activate the native draft; verify through Product's own read contract.
    await page.goto(abs('/product-management/products/'+productId),{waitUntil:'domcontentloaded'});
    const activateForm=page.locator('form[action="/product-management/products/'+productId+'/update"]');
    const activatePost={...await formValues(activateForm,['csrf_token','idempotency_key','expected_revision']),
      name:await activateForm.locator('[name="name"]').inputValue(),
      brand:await activateForm.locator('[name="brand"]').inputValue(),
      description:await activateForm.locator('[name="description"]').inputValue(),status:'active'};
    const activated=await admin.request.post(abs('/product-management/products/'+productId+'/update'),{form:activatePost,maxRedirects:0});
    assert(activated.status()===303,'P1 local activation failed '+activated.status());
    const activeProduct=await invoke(admin,'product_management.product.get',{product_id:productId},csrf);
    assert(activeProduct.data?.product?.status==='active','P1 Product did not become active');
    const locationResult=await invoke(admin,'product_management.location.create',{code:'P1'+uid.slice(0,12),name:'P1 pilot '+uid},csrf,'p1-location-'+uid);
    const locationId=locationResult.data?.location_id;
    assert(/^[a-f0-9]{32}$/.test(locationId||''),'P1 stock location missing');
    await invoke(admin,'product_management.stock.receive',{variant_id:variantId,location_id:locationId,quantity:'5',source_ref:'p1-receive-'+uid},csrf,'p1-receive-'+uid);
    const balance=async()=> (await invoke(admin,'product_management.stock.balance.get',{variant_id:variantId,location_id:locationId},csrf)).data;
    const stockBefore=await balance();
    assert(Number(stockBefore.on_hand)===5&&Number(stockBefore.reserved)===0,'P1 unexpected initial native balance');
    const orderNew='/workspace/unified/business/sales.order/new';
    await page.goto(abs(orderNew+'?deal_id='+dealNumber+'&q='+encodeURIComponent('CUWE-'+uid)),{waitUntil:'domcontentloaded'});
    const orderForm=page.locator('[data-cos-order-create-form]');
    const orderPost={...await formValues(orderForm,['csrf_token','idempotency_key','deal_id']),
      variant:productId+':'+variantId,quantity:'2',unit_price:'12.00',currency:'EUR',confirm:'yes',
      'extra[0][variant]':productId+':'+variantId,'extra[0][quantity]':'1','extra[0][unit_price]':'12.00'};
    assert(await orderForm.locator('select[name="variant"] option[value="'+orderPost.variant+'"]').count()===1,'P1 catalog SKU unavailable in human form');
    const orderBad=await admin.request.post(abs(orderNew),{form:{...orderPost,csrf_token:'bad'},maxRedirects:0});
    assert(orderBad.status()===403,'P1 order CSRF not denied');
    for(const field of ['quantity','unit_price'])await orderForm.locator('[name="'+field+'"]').fill(orderPost[field]);
    await orderForm.locator('[name="variant"]').selectOption(orderPost.variant);
    await orderForm.locator('details summary').click();
    await orderForm.locator('[name="extra[0][variant]"]').selectOption(orderPost['extra[0][variant]']);
    for(const field of ['extra[0][quantity]','extra[0][unit_price]']) await orderForm.locator('[name="'+field+'"]').fill(orderPost[field]);
    await orderForm.locator('[name="currency"]').selectOption(orderPost.currency);
    await orderForm.locator('[name="confirm"]').check();
    const [orderCreatedResponse]=await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===orderNew),
      orderForm.locator('button[type="submit"]').click()]);
    assert(orderCreatedResponse.status()===200,'P1 native order submission failed '+orderCreatedResponse.status());
    const orderCreated=page.locator('[data-cos-order-created]');
    await orderCreated.waitFor({state:'visible'});
    const p1OrderId=await orderCreated.getAttribute('data-cos-order-created');
    assert(/^[a-f0-9]{32}$/.test(p1OrderId||''),'P1 no verified order receipt');
    const p1Order=await invoke(admin,'sales.order.read',{order_id:p1OrderId},csrf);
    assert(p1Order.data?.order?.deal_id===Number(dealNumber)&&p1Order.data.order.customer_id>0&&
      p1Order.data.order.lines.length===2&&p1Order.data.order.lines[0].variant_id===variantId&&
      p1Order.data.order.lines[1].variant_id===variantId&&p1Order.data.order.lines[1].quantity===1&&p1Order.data.order.total==='36.00','P1 order terms or CRM relationship mismatch');
    const p1Replay=await admin.request.post(abs(orderNew),{form:orderPost,maxRedirects:0});
    assert(p1Replay.status()===200&&(await p1Replay.text()).includes('data-cos-order-created="'+p1OrderId+'"'),'P1 order replay did not recover same receipt');
    const selectedOrder='/workspace/unified/business/sales.order?q='+p1OrderId+'&selected=sales.order%3A'+p1OrderId;
    await page.goto(abs(selectedOrder),{waitUntil:'domcontentloaded'});
    const p1Confirm=page.locator('[data-cos-order-confirm]');
    const p1ConfirmPost={...await formValues(p1Confirm,['csrf_token','idempotency_key','order_id','expected_revision']),confirm:'yes'};
    assert((await admin.request.post(confirmationUrl,{form:p1ConfirmPost,maxRedirects:0})).status()===200,'P1 native confirmation failed');
    await page.goto(abs(selectedOrder),{waitUntil:'domcontentloaded'});
    const allocateForm=page.locator('[data-cos-order-lifecycle="allocate"]');
    const allocatePost={...await formValues(allocateForm,['csrf_token','idempotency_key','order_id','expected_revision','operation']),
      line_no:'1',quantity:'2',location_id:locationId,confirm:'yes'};
    assert(await allocateForm.locator('select[name="location_id"] option[value="'+locationId+'"]').count()===1,'P1 active location unavailable');
    const operationPath='/workspace/unified/business/sales.order/lifecycle';
    const allocated=await admin.request.post(abs(operationPath),{form:allocatePost,maxRedirects:0});
    assert(allocated.status()===200,'P1 allocation failed '+allocated.status());
    const allocatedBalance=await balance();
    assert(Number(allocatedBalance.reserved)===2&&Number(allocatedBalance.on_hand)===5,'P1 actual Product stock did not reserve');
    assert((await admin.request.post(abs(operationPath),{form:allocatePost,maxRedirects:0})).status()===200&&
      Number((await balance()).reserved)===2,'P1 allocation replay duplicated reserve');
    await page.goto(abs(selectedOrder),{waitUntil:'domcontentloaded'});
    const cancelForm=page.locator('[data-cos-order-lifecycle="cancel"]');
    const cancelPost={...await formValues(cancelForm,['csrf_token','idempotency_key','order_id','expected_revision','operation']),confirm:'yes'};
    assert((await admin.request.post(abs(operationPath),{form:cancelPost,maxRedirects:0})).status()===200,'P1 cancellation failed');
    const cancelled=await invoke(admin,'sales.order.lifecycle.read',{order_id:p1OrderId},csrf);
    assert(cancelled.data?.status==='cancelled'&&cancelled.data.allocated_pending_quantity===0&&Number((await balance()).reserved)===0,
      'P1 cancellation failed to release native Product stock');
    add('P1.native_lead_deal_order_reserve_cancel',{lead_id:leadNumber,deal_id:dealNumber,order_id:p1OrderId,variant_id:variantId,
      stock_location:locationId,reserved:2,released:2,lead_replay:'verified',order_replay:'verified',allocation_replay:'verified'});
    // Budget actions use independent human decisions and the canonical queue;
    // no paid provider is called and committed spend must remain zero.
    const budgetSelected='/workspace/unified/business/finance.budget?q='+budgetId+'&selected=finance.budget%3A'+budgetId;
    const budgetApprovalPath='/workspace/unified/business/finance.budget/propose';
    const readBudget=async()=> (await invoke(admin,'finance.budget.envelope.get',{id:budgetId},csrf)).data.envelope;
    const budgetReviewer=await browser.newContext({storageState:r6ReviewerStorage});
    try{
      const reviewerPage=await budgetReviewer.newPage();
      async function budgetApprove(op,fields={}){
        await page.goto(abs(budgetSelected),{waitUntil:'domcontentloaded'});
        const form=page.locator('[data-cos-budget-approval="'+op+'"]');
        await form.waitFor({state:'visible'});
        const payload={...await formValues(form,['csrf_token','idempotency_key','envelope_id','expected_revision','operation']),...fields,confirm:'yes'};
        assert((await admin.request.post(abs(budgetApprovalPath),{form:{...payload,csrf_token:'invalid'}})).status()===403,'P1 budget CSRF bypass');
        const before=await readBudget();
        if(op==='reserve'){
          const over=await admin.request.post(abs(budgetApprovalPath),{form:{...payload,amount_minor:String(before.available_minor+1)}});
          assert(over.status()===422&&(await readBudget()).revision===before.revision,'P1 exceeded budget accepted');
        }
        const submitted=await admin.request.post(abs(budgetApprovalPath),{form:payload,maxRedirects:0});
        const receiptText=await submitted.text();
        const actionId=receiptText.match(/data-cos-budget-proposal="([a-f0-9]{32})"/)?.[1];
        assert(submitted.status()===200&&actionId,'P1 budget approval request failed '+submitted.status()+' '+receiptText.slice(0,160));
        const replay=await admin.request.post(abs(budgetApprovalPath),{form:payload,maxRedirects:0});
        assert(replay.status()===200&&(await replay.text()).includes('data-cos-budget-proposal="'+actionId+'"'),'P1 budget proposal replay created different action');
        const approvalId=sqlExecute("SELECT id FROM cos_approvals WHERE organization_id='default' AND action_id='"+actionId+"' AND status='PENDING'");
        assert(/^[a-f0-9]{32}$/.test(approvalId)&&(await readBudget()).revision===before.revision,'P1 budget proposal mutated Finance or missing approval');
        await page.goto(abs('/cos/control-center#approval-'+approvalId),{waitUntil:'domcontentloaded'});
        const own=page.locator('form[action="/cos/approval/'+approvalId+'/approve"]');
        await Promise.all([page.waitForURL(url=>url.pathname==='/cos/control-center'&&url.searchParams.has('status_message')),
          own.locator('button[type="submit"]').click()]);
        assert(sqlExecute("SELECT status FROM cos_approvals WHERE organization_id='default' AND id='"+approvalId+"'")==='PENDING',
          'P1 requester self-approved budget');
        await reviewerPage.goto(abs('/cos/control-center#approval-'+approvalId),{waitUntil:'domcontentloaded'});
        await Promise.all([reviewerPage.waitForURL(url=>url.pathname==='/cos/control-center'&&url.searchParams.get('status_message')==='APPROVED'),
          reviewerPage.locator('form[action="/cos/approval/'+approvalId+'/approve"] button[type="submit"]').click()]);
        execFileSync('docker',['compose','exec','-T','php','php','bin/console','cos:queue:run','--worker-id=p1-budget-'+uid,'--limit=20'],
          {encoding:'utf8',timeout:30000});
        assert(sqlExecute("SELECT status FROM cos_actions WHERE organization_id='default' AND id='"+actionId+"'")==='COMPLETED',
          'P1 independently approved budget action failed');
        const after=await readBudget();
        assert(after.revision===before.revision+1&&after.committed_minor===0,'P1 approved budget native readback mismatch');
        return after;
      }
      const active=await budgetApprove('activate');
      assert(active.state==='ACTIVE'&&active.reserved_minor===0,'P1 activation changed monetary reservation');
      const reserved=await budgetApprove('reserve',{amount_minor:'1000',reason:'Local CI planning reserve'});
      assert(reserved.state==='ACTIVE'&&reserved.reserved_minor===1000&&reserved.available_minor===9000,
        'P1 native reservation/available budget mismatch');
      add('P1.finance_budget_independent_activation_reserve_cap',{budget_id:budgetId,reserved_minor:1000,available_minor:9000,committed_minor:0});
    }finally{await budgetReviewer.close();}

    // Finance surface submits a one-step proposal only. No native payment
    // record may appear before independently approved Action execution.
    await page.goto(abs('/workspace/unified/business/finance.payments?q='+p1OrderId+'&selected=finance.order_payment%3A'+p1OrderId),{waitUntil:'domcontentloaded'});
    const paymentForm=page.locator('[data-cos-payment-proposal="register"]');
    const configuredOrg=execFileSync('docker',['compose','exec','-T','php','sh','-c','printf %s "$COS_FEDERATION_CANONICAL_ORGANIZATION"'],{encoding:'utf8',timeout:15000}).trim();
    if(configuredOrg==='default'){
      await paymentForm.waitFor({state:'visible'});
      const paymentPost={...await formValues(paymentForm,['csrf_token','idempotency_key','order_id','operation']),
        kind:'capture',amount:'24.00',source_account:'p1-ci',source_reference:'ci-payment-'+uid,parent_id:'',confirm:'yes'};
      const paymentPath='/workspace/unified/business/finance.payments/propose';
      assert((await admin.request.post(abs(paymentPath),{form:{...paymentPost,csrf_token:'bad'},maxRedirects:0})).status()===403,'P1 payment proposal CSRF not denied');
      const payment=await admin.request.post(abs(paymentPath),{form:paymentPost,maxRedirects:0});
      assert(payment.status()===303,'P1 Finance proposal failed '+payment.status());
      const goalUrl=new URL(payment.headers()['location'],base);
      const paymentGoal=goalUrl.searchParams.get('goal'),paymentPlan=goalUrl.searchParams.get('plan');
      assert(/^goal-[a-f0-9]{24}$/.test(paymentGoal||'')&&/^plan-[a-f0-9]{24}$/.test(paymentPlan||''),'P1 proposal Goal or Plan missing');
      const paymentReplay=await admin.request.post(abs(paymentPath),{form:paymentPost,maxRedirects:0});
      assert(paymentReplay.status()===303&&paymentReplay.headers()['location']===payment.headers()['location'],'P1 Finance replay duplicated proposal');
      const operationRead=await invoke(admin,'finance.order.payment.operations.read',{order_id:p1OrderId,offset:0,limit:50},csrf);
      assert(operationRead.data?.operations?.length===0,'P1 proposal directly mutated native Finance');
      await page.goto(goalUrl.toString(),{waitUntil:'domcontentloaded'});
      assert(new URL(page.url()).searchParams.get('plan')===paymentPlan,'P1 proposal did not open canonical Goal');
      add('P1.finance_documentary_proposal_only',{order_id:p1OrderId,goal_id:paymentGoal,plan_id:paymentPlan,payment_operations:0,approval:'required'});
    }else{
      assert(await paymentForm.count()===0,'P1 Workflow gate off yet payment proposal form exposed');
      const deniedPayment=await admin.request.post(abs('/workspace/unified/business/finance.payments/propose'),{form:{
        csrf_token:cancelPost.csrf_token,idempotency_key:cancelPost.idempotency_key,order_id:p1OrderId,operation:'register',
        kind:'capture',amount:'24.00',source_account:'p1-ci',source_reference:'ci-payment-'+uid,confirm:'yes'},maxRedirects:0});
      assert(deniedPayment.status()===403,'P1 unconfigured Workflow allowed documentary proposal');
      const operationRead=await invoke(admin,'finance.order.payment.operations.read',{order_id:p1OrderId,offset:0,limit:50},csrf);
      assert(operationRead.data?.operations?.length===0,'P1 blocked request mutated Finance');
      add('P1.finance_documentary_proposal_blocked',{order_id:p1OrderId,reason:'Canonical Workflow admission off',payment_operations:0});
    }
  } finally {
    for(const [module,state] of previousModules){
      if(state==='')sqlExecute("DELETE FROM cos_organization_modules WHERE organization_id='default' AND module_id='"+module+"'");
      else sqlExecute("UPDATE cos_organization_modules SET enabled="+state+" WHERE organization_id='default' AND module_id='"+module+"'");
    }
  }

  const report = { schema: 1, suite: 'COS UX-00 R1/R2/R3 browser acceptance',
    environment: 'GitHub Actions disposable localhost MySQL', run_id: uid,
    tenant_scope: 'Authenticated default browser tenant vs foreign native and same-actor-ID preference fixtures; independent configured-tenant password/identity/SSR component test; multi-org switch not offered by this web host',
    checks, tested_at: new Date().toISOString(),
    remaining_gate: 'External Property Step approval, production fail-closed worker admission and completed Run UI staging remain unverified' };
  writeFileSync(evidenceDir + '/results.json', JSON.stringify(report, null, 2) + '\n');
  console.log(JSON.stringify({ ok: true, ...report }, null, 2));
} catch (error) {
  if (page) {
    await page.screenshot({ path: evidenceDir + '/failure.png', fullPage: true }).catch(() => {});
  }
  writeFileSync(evidenceDir + '/failure.json', JSON.stringify({
    ok: false, run_id: uid, asset_id: assetId, batch_id: batchId,
    checks, error: String(error?.stack || error),
  }, null, 2) + '\n');
  throw error;
} finally {
  await browser.close();
}
