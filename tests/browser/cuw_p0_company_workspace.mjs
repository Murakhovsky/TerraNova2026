import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright-core';
import { selectWorkspaceTheme } from './tabler_workspace_visual.mjs';

const base = process.env.CUW_P0_BASE_URL;
assert.ok(base && ['localhost','127.0.0.1'].includes(new URL(base).hostname)
    && process.env.CUW_P0_MUTATION_SAFE === '1', 'Disposable local runtime required.');
const url = path => new URL(path,base).href;
const tag = randomBytes(5).toString('hex');
const password = 'Ci-Company-P0-Abc123!';
const browser = await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})});
async function account(role) {
    const context=await browser.newContext({viewport:{width:1280,height:900},serviceWorkers:'block'});
    const page=await context.newPage();
    const email=role+'-'+tag+'@example.test';
    await page.goto(url('/auth/register'));
    await page.locator('[name=full_name]').fill('P0 '+role);
    await page.locator('[name=email]').fill(email);
    await page.locator('[name=password]').fill(password);
    await page.locator('[name=password_repeat]').fill(password);
    await Promise.all([page.waitForURL(u=>u.pathname==='/cabinet'),page.locator('button[type=submit]').click()]);
    await page.goto(url('/account/access'));
    assert.equal(await page.locator('[data-company-current]').getAttribute('data-company-current'),'default');
    return {context,page,email};
}
const submit = async (page,form,button='button[type=submit]')=>{
    const [response]=await Promise.all([
        page.waitForResponse(r=>new URL(r.url()).pathname==='/account/access'&&r.request().method()==='POST'),
        page.waitForNavigation({waitUntil:'domcontentloaded'}),form.locator(button).click()
    ]);
    assert.equal(response.status(),303);
};
const form=(page,operation)=>page.locator('form').filter({has:page.locator('[name=operation][value="'+operation+'"]')});
try {
    const owner=await account('owner'), employee=await account('employee');
    const create=form(owner.page,'create');
    await create.locator('[name=name]').fill('P0 Company '+tag);
    await submit(owner.page,create);
    const org=await owner.page.locator('[data-company-current]').getAttribute('data-company-current');
    assert.match(org,/^company-[a-f0-9]{24}$/);
    const activeName='P0 Configured '+tag;
    await form(owner.page,'configure').locator('[name=name]').fill(activeName);
    await form(owner.page,'configure').locator('[name=timezone]').selectOption('UTC');
    await submit(owner.page,form(owner.page,'configure'));
    await owner.page.reload();
    assert.equal(await owner.page.locator('#company-name').inputValue(),activeName);
    assert.equal(await owner.page.locator('#company-timezone').inputValue(),'UTC');
    assert.equal(await owner.page.locator('a[href^="/product-management"]').count(),0,'Disabled domain appears in navigation');
    const csrfFor=async page=>form(page,'switch').locator('[name=csrf_token]').inputValue();
    const beforeInvite=await employee.context.request.post(url('/account/access'),{
        form:{operation:'switch',organization_id:org,csrf_token:await csrfFor(employee.page)},maxRedirects:0
    });
    assert.equal(beforeInvite.status(),403,'Nonmember switched into foreign company');
    const module=owner.page.locator('[data-company-module=product_management]');
    assert.equal(await module.getAttribute('data-company-module-active'),'false');
    await submit(owner.page,module,'button[value=enable_module]');
    assert.equal(await module.getAttribute('data-company-module-active'),'true');
    assert.ok(await owner.page.locator('a[href^="/product-management"]').count(),'Enabled domain absent from navigation');
    assert.equal((await owner.context.request.get(url('/product-management'))).status(),200);
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosExperienceRuntime==='assetmapper');
    await selectWorkspaceTheme(owner.page,'dark');
    const changeLocale=async value=>{
        const select=owner.page.locator('#cos-shell-locale');
        if(await select.inputValue()!==value){
            const nav=owner.page.waitForNavigation({waitUntil:'domcontentloaded'});
            await select.selectOption(value);await nav;
        }
        assert.equal(await owner.page.locator('html').getAttribute('lang'),value);
    };
    await changeLocale('en');
    assert.equal(await owner.page.locator('#company-settings h2').innerText(),'Company settings');
    await owner.page.reload();
    assert.equal(await owner.page.locator('html').getAttribute('lang'),'en');
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosTheme==='dark');
    // Preference scope survives tenant switching within the authenticated browser tab.
    await form(owner.page,'switch').locator('[name=organization_id]').selectOption('default');
    await submit(owner.page,form(owner.page,'switch'));
    assert.equal(await owner.page.locator('[data-company-current]').getAttribute('data-company-current'),'default');
    await form(owner.page,'switch').locator('[name=organization_id]').selectOption(org);
    await submit(owner.page,form(owner.page,'switch'));
    assert.equal(await owner.page.locator('html').getAttribute('lang'),'en');
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosTheme==='dark');
    await changeLocale('uk');
    assert.equal(await owner.page.locator('#company-settings h2').innerText(),'Налаштування компанії');

    assert.equal((await owner.context.request.get(url('/admin/engineering'),{maxRedirects:0})).status(),403);
    const invite=form(owner.page,'invite');
    await invite.locator('[name=email]').fill(employee.email);
    await invite.locator('[name=role]').selectOption('manager');
    await submit(owner.page,invite);
    const code=await owner.page.locator('[data-company-invitation-code] input').inputValue();
    assert.match(code,/^[a-f0-9]{64}$/);
    const accept=form(employee.page,'accept');
    await accept.locator('[name=invitation_code]').fill(code);
    await submit(employee.page,accept);
    assert.equal(await employee.page.locator('[data-company-current]').getAttribute('data-company-current'),org);
    assert.equal(await form(employee.page,'configure').count(),0,'Manager can configure company');
    const forbidden=await employee.context.request.post(url('/account/access'),{form:{
        operation:'configure',name:'Unauthorized',timezone:'UTC',csrf_token:await csrfFor(employee.page)},maxRedirects:0});
    assert.equal(forbidden.status(),403,'Manager bypassed company configuration authorization');
    assert.equal((await employee.context.request.get(url('/product-management'))).status(),200);
    await employee.page.goto(url('/account/access'));
    const switcher=form(employee.page,'switch');
    await switcher.locator('[name=organization_id]').selectOption('default');
    await submit(employee.page,switcher);
    assert.equal(await employee.page.locator('[data-company-current]').getAttribute('data-company-current'),'default');
    await employee.page.goto(url('/auth/logout'));
    await employee.page.goto(url('/auth/login'));
    await employee.page.locator('[name=email]').fill(employee.email);
    await employee.page.locator('[name=password]').fill(password);
    await Promise.all([employee.page.waitForURL(u=>u.pathname==='/cabinet'),employee.page.locator('button[type=submit]').click()]);
    await employee.page.goto(url('/account/access'));
    assert.ok(await employee.page.locator('#company-switch option[value="'+org+'"]').count(),'Membership lost after re-login');
    const priorToken=await csrfFor(employee.page);
    await form(employee.page,'switch').locator('[name=organization_id]').selectOption(org);
    await submit(employee.page,form(employee.page,'switch'));
    assert.notEqual(await csrfFor(employee.page),priorToken,'CSRF token reused after tenant switch');
    assert.equal((await employee.context.request.post(url('/account/access'),{form:{
        operation:'switch',organization_id:'default',csrf_token:priorToken},maxRedirects:0})).status(),403,'Previous tenant CSRF token accepted');
    await owner.page.goto(url('/account/access'));
    const member=owner.page.locator('[data-company-member]').filter({hasText:employee.email});
    await member.locator('[name=role]').selectOption('buyer');
    await submit(owner.page,member);
    assert.equal((await employee.context.request.get(url('/product-management'),{maxRedirects:0})).status(),403,'Downgraded role retained manager access');
    await member.locator('[name=status]').selectOption('REVOKED');
    await submit(owner.page,member);
    const revoked=await employee.context.request.get(url('/account/access'),{maxRedirects:0});
    assert.equal(revoked.status(),302,'Revoked session still authorized');
    assert.equal(new URL(revoked.headers()['location'],base).pathname,'/auth/login');
    assert.equal((await employee.context.request.get(url('/auth/login'),{maxRedirects:0})).status(),200,'Revoked session trapped in login redirect');
    await submit(owner.page,module,'button[value=disable_module]');
    assert.equal(await module.getAttribute('data-company-module-active'),'false');
    assert.equal(await owner.page.locator('a[href^="/product-management"]').count(),0,'Disabled domain remains in navigation');
    assert.equal((await owner.context.request.get(url('/product-management'),{maxRedirects:0})).status(),403,'Disabled domain remains directly accessible');
    // A disconnected form is retained in the existing DOM; no auto-replay.
    await owner.page.goto(url('/account/access'));
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosExperienceRuntime==='assetmapper');
    await owner.page.locator('#company-name').fill('Unsaved '+tag);
    await owner.context.setOffline(true);
    await owner.page.waitForFunction(()=>document.querySelector('[data-cos-workspace-recovery]')?.dataset.state==='offline');
    await form(owner.page,'configure').locator('button[type=submit]').click();
    assert.equal(await owner.page.locator('#company-name').inputValue(),'Unsaved '+tag);
    await owner.context.setOffline(false);
    await owner.page.waitForFunction(()=>document.querySelector('[data-cos-workspace-recovery]')?.dataset.state==='reconnected');
    await owner.page.setViewportSize({width:390,height:844});
    assert.equal(await owner.page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),true,'Company page overflows mobile viewport');
    await owner.page.setViewportSize({width:1280,height:900});
    await owner.page.reload();
    assert.equal(await owner.page.locator('#company-name').inputValue(),activeName);
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosExperienceRuntime==='assetmapper');
    await owner.page.route('**/workspace/activity-center?*', async route=>route.fulfill({status:503,contentType:'text/plain',body:'Provider unavailable fixture'}));
    await owner.page.locator('[data-workspace-shell-target=activityButton]').click();
    await owner.page.waitForFunction(()=>document.querySelector('[data-cos-workspace-recovery]')?.dataset.state==='unavailable');
    console.log('P0 company settings, domain lifecycle, invitations, roles, tenant fencing, locale/theme, offline and mobile browser acceptance PASS.');
    await owner.context.close();await employee.context.close();
} finally {await browser.close();}
