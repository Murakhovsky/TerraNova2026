import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright-core';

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
    const module=owner.page.locator('[data-company-module=product_management]');
    assert.equal(await module.getAttribute('data-company-module-active'),'false');
    await submit(owner.page,module,'button[value=enable_module]');
    assert.equal(await module.getAttribute('data-company-module-active'),'true');
    assert.equal((await owner.context.request.get(url('/product-management'))).status(),200);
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
    assert.equal(await owner.page.locator('#company-name').inputValue(),'P0 Company '+tag);
    await owner.page.waitForFunction(()=>document.documentElement.dataset.cosExperienceRuntime==='assetmapper');
    await owner.page.route('**/workspace/activity-center?*', async route=>route.fulfill({status:503,contentType:'text/plain',body:'Provider unavailable fixture'}));
    await owner.page.locator('[data-workspace-shell-target=activityButton]').click();
    await owner.page.waitForFunction(()=>document.querySelector('[data-cos-workspace-recovery]')?.dataset.state==='unavailable');
    console.log('P0 company, activation, invitation, tenant switch, unauthorized system route, offline and mobile browser acceptance PASS.');
    await owner.context.close();await employee.context.close();
} finally {await browser.close();}
