import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { chromium } from 'playwright-core';
import AxeBuilder from '@axe-core/playwright';
import { selectWorkspaceTheme, workspaceVisualMetrics } from './tabler_workspace_visual.mjs';

const env = process.env;
assert.equal(env.GITHUB_ACTIONS, 'true');
assert.equal(env.COS_G3_UI_FIXTURE_SAFE, '1');
assert.match(env.G3_BASE_URL || '', /^http:\/\/(?:127\.0\.0\.1|localhost):8081\/?$/);
assert.ok(env.COS_G3_UI_PASSWORD && env.G3_FOREIGN_EMAIL && env.G3_FOREIGN_PASSWORD && env.G3_BUYER_EMAIL && env.G3_BUYER_PASSWORD);
const fixture = JSON.parse(readFileSync(env.G3_FIXTURE_PATH, 'utf8'));
assert.match(fixture.organization, /^fed-e2e-[a-f0-9]{14}$/);
for (const [key,prefix] of [['goal','goal'],['plan','plan'],['run','run'],['evaluation','eval']]) {
  assert.match(fixture[key], new RegExp('^'+prefix+'-[a-f0-9]{14}$'));
}
assert.match(fixture.action, /^[a-f0-9]{32}$/);
assert.match(fixture.case_id, /^[1-9][0-9]*$/);
assert.match(fixture.native_task_id, /^[1-9][0-9]*$/);
assert.equal(fixture.receipt, 'action:'+fixture.action);
assert.equal(fixture.outcome, 'satisfied');
assert.equal(fixture.observed, 1);
const output = 'tmp/cuw-gate3-goal-modes';
mkdirSync(output,{recursive:true});
const checks = [], visual = [], projections = [];
const event=env.GITHUB_EVENT_PATH?JSON.parse(readFileSync(env.GITHUB_EVENT_PATH,'utf8')):{};
const {email,reviewer_email,...safeFixture}=fixture;
let ok=false, phase='initial', failure=null, browser;
const evidencePath=output+'/gate3-goal-modes.json';
const persist=()=>{
  writeFileSync(evidencePath+'.tmp', JSON.stringify({ok,source_commit_sha:event.pull_request?.head?.sha||env.GITHUB_SHA||null,
    tested_checkout_sha:env.GITHUB_SHA||null,run_id:env.GITHUB_RUN_ID||null,
    fixture:safeFixture,checks,projections,visual,phase,failure,manual_acceptance:'NOT_TESTED',
    external_execution:'BLOCKED (not attempted)',native_boundary:fixture.crm_boundary},null,2)+'\n');
  renameSync(evidencePath+'.tmp',evidencePath);
};
const checkpoint=name=>{
  phase=name;
  console.log('G3 checkpoint: '+name);
  persist();
};
const add = (name, detail = {}) => {
  checks.push({name,status:'PASS',...detail});
  persist();
};
const bounded=async (name, operation, timeout=30000)=>{
  checkpoint(name);
  let timer;
  try {
    return await Promise.race([Promise.resolve().then(operation),new Promise((_,reject)=>{
      timer=setTimeout(()=>reject(new Error('G3 deadline exceeded: '+name)),timeout);
    })]);
  } finally { clearTimeout(timer); }
};
const capture=(page,name,fullPage=true)=>bounded('screenshot:'+name,()=>page.screenshot({
  path:output+'/'+name,fullPage,animations:'disabled',timeout:20000
}));
const interrupted=(reason,code)=>{
  if(!ok){failure={phase,reason};persist();}
  process.exit(code);
};
// Independent of Playwright/CDP timeouts, so a stuck renderer cannot consume
// the entire 75-minute Runtime job. Partial proof survives cancellation.
const watchdog=setTimeout(()=>interrupted('browser acceptance deadline exceeded',1),18*60*1000);
process.once('SIGTERM',()=>interrupted('SIGTERM',143));
process.once('SIGINT',()=>interrupted('SIGINT',130));
checkpoint('initial');
const abs = p => new URL(p,env.G3_BASE_URL).href;
const runUrl = '/workspace/goals?run='+fixture.run;
const opsUrl = '/workspace/operations?operation=workflow%3A'+fixture.run;

const sql = query => execFileSync('docker',['compose','exec','-T','mysql','mysql','-N','-s',
  '-u'+env.MYSQL_USER,'-p'+env.MYSQL_PASSWORD,env.MYSQL_DATABASE,'-e',query],{encoding:'utf8',timeout:20000}).trim();
const org = fixture.organization;
const state = () => ({
  goals: sql("SELECT COUNT(*) FROM cos_federation_goals WHERE organization_id='"+org+"'"),
  plans: sql("SELECT COUNT(*) FROM cos_federation_plans WHERE organization_id='"+org+"'"),
  runs: sql("SELECT COUNT(*) FROM cos_workflow_runs WHERE organization_id='"+org+"'"),
  steps: sql("SELECT CONCAT(COUNT(*),'|',MAX(state),'|',MAX(result_reference)) FROM cos_workflow_steps WHERE organization_id='"+org+"'"),
  actions: sql("SELECT COUNT(*) FROM cos_actions WHERE organization_id='"+org+"'"),
  attempts: sql("SELECT COUNT(*) FROM cos_action_attempts WHERE organization_id='"+org+"'"),
  evaluation: sql("SELECT COUNT(*) FROM cos_federation_evaluations WHERE organization_id='"+org+"'"),
  native: sql("SELECT CONCAT(COUNT(*),'|',MAX(id)) FROM tn_client_case_activities WHERE organization_id='"+org+"' AND activity_type='task'")
});
const visit = async (page, path, status=200) => {
  const result=await page.goto(abs(path),{waitUntil:'domcontentloaded'});
  assert.equal(result?.status(),status,path);
};
const login=async (ctx,email,password)=>{
  ctx.setDefaultTimeout(20000);
  ctx.setDefaultNavigationTimeout(25000);
  const page=await ctx.newPage();
  for(let attempt=0;attempt<2;attempt++){
    await visit(page,'/auth/login');
    await page.locator('input[name=email]').fill(email);
    await page.locator('input[name=password]').fill(password);
    const response=page.waitForResponse(r=>new URL(r.url()).pathname==='/auth/login'&&r.request().method()==='POST');
    await page.locator('button[type=submit]').click();
    const result=await response;
    if([302,303].includes(result.status())){
      await page.waitForURL(u=>!u.pathname.startsWith('/auth/login'));
      return page;
    }
    assert.equal(result.status(),429,'Fixture login failed');
    const seconds=Number(result.headers()['retry-after']);
    assert.ok(Number.isInteger(seconds)&&seconds>=1&&seconds<=300,'Invalid Retry-After');
    await new Promise(resolve=>setTimeout(resolve,(seconds+1)*1000));
  }
  throw new Error('Fixture rate limit persisted');
};
const readOnly=async(ctx, allowMode=false)=>{
  await ctx.route('**/*',async route=>{
    const request=route.request(), url=new URL(request.url());
    if(['GET','HEAD','OPTIONS'].includes(request.method()) ||
      (allowMode&&url.origin===new URL(env.G3_BASE_URL).origin&&url.pathname==='/workspace/goals/mode'&&request.method()==='POST')){
      await route.continue();return;
    }
    await route.abort();
  });
};
const snapshot=async(page,mode)=>{
  const goal=page.locator('[data-goal-id="'+fixture.goal+'"]');
  const plan=goal.locator('[data-goal-plan="'+fixture.plan+'"]');
  const run=page.locator('[data-run-id="'+fixture.run+'"]');
  const proof=run.locator('[data-goal-run-proof]');
  await proof.waitFor({state:'visible'});
  assert.equal(await plan.getAttribute('data-goal-plan-version'),String(fixture.plan_version));
  const data={
    goal:await proof.getAttribute('data-goal-id-ref'),
    plan:await proof.getAttribute('data-plan-id-ref'),
    version:await proof.getAttribute('data-plan-version'),
    run:await run.getAttribute('data-run-id'),
    state:await proof.getAttribute('data-run-state'),
    receipt_state:await proof.getAttribute('data-receipt-state'),
    evaluation:await proof.getAttribute('data-evaluation-id'),
    outcome:await run.locator('[data-goal-outcome-result]').getAttribute('data-goal-outcome-result'),
    receipt:await proof.locator('[data-goal-step-receipt]').textContent(),
    evidence:await proof.locator('[data-goal-evidence-ref]').allTextContents(),
    forms:await run.locator('form[method=post]').evaluateAll(forms=>forms.map(f=>new URL(f.action).pathname).sort())
  };
  assert.equal(data.goal,fixture.goal);
  assert.equal(data.plan,fixture.plan);
  assert.equal(data.version,'1');
  assert.equal(data.run,fixture.run);
  assert.equal(data.state,'completed');
  assert.equal(data.receipt_state,'verified');
  assert.equal(data.evaluation,fixture.evaluation);
  assert.equal(data.outcome,fixture.outcome);
  assert.equal(data.receipt,fixture.receipt);
  assert.deepEqual(data.evidence,fixture.evidence);
  assert.ok(data.forms.includes('/workspace/goals/runs/'+fixture.run+'/evaluate'));
  assert.ok(!data.forms.some(p=>p.endsWith('/advance')),'Completed Run offers repeated dispatch');
  assert.equal(await page.locator('[data-cos-federation-goals]').getAttribute('data-experience-mode'),mode);
  return data;
};
try {
  browser=await bounded('launch_chromium',()=>chromium.launch({headless:true,timeout:20000,...(env.CHROME_PATH?{executablePath:env.CHROME_PATH}:{})}));
  checkpoint('independent_sql_before');
  const before=state();
  assert.deepEqual(before,{goals:'1',plans:'1',runs:'1',steps:'1|completed|'+fixture.receipt,actions:'2',attempts:'1',evaluation:'1',native:'1|'+fixture.native_task_id});
  const manager=await browser.newContext({viewport:{width:1440,height:900},serviceWorkers:'block'});
  checkpoint('owner_login');
  const page=await login(manager,fixture.email,env.COS_G3_UI_PASSWORD);
  await readOnly(manager,true);
  // Expert: start with the real native record readback of the executed action.
  await visit(page,'/client-case/show/'+fixture.case_id);
  assert.ok(await page.getByText('Canonical Goal MySQL acceptance task',{exact:true}).count(),'Native Sales task not in existing case history');
  await capture(page,'expert-native-sales.png');
  add('expert_native_sales_read',{case_id:fixture.case_id,task_id:fixture.native_task_id});
  await visit(page,runUrl);
  const modeForm=page.locator('form[action="/workspace/goals/mode"]');
  checkpoint('authenticated_invalid_csrf');
  const csrfRejected=await manager.request.post(abs('/workspace/goals/mode'),{form:{csrf_token:'invalid',mode:'expert',run:fixture.run},maxRedirects:0});
  assert.equal(csrfRejected.status(),403);
  assert.equal(await csrfRejected.text(),'Invalid CSRF token.');
  add('authenticated_invalid_csrf_denied',{status:403});
  for(const mode of ['expert','process','result']){
    checkpoint('mode:'+mode);
    const button=modeForm.locator('button[value="'+mode+'"]');
    const [post,rendered]=await Promise.all([
      page.waitForResponse(r=>new URL(r.url()).pathname==='/workspace/goals/mode'&&r.request().method()==='POST'),
      page.waitForResponse(r=>new URL(r.url()).pathname==='/workspace/goals'&&r.request().method()==='GET'),
      button.click()
    ]);
    assert.equal(post.status(),303);
    assert.equal(rendered.status(),200);
    await page.waitForLoadState('domcontentloaded');
    await page.locator('[data-cos-federation-goals][data-experience-mode="'+mode+'"]').waitFor();
    assert.equal(new URL(page.url()).searchParams.get('run'),fixture.run);
    const data=await snapshot(page,mode);
    if(projections.length)assert.deepEqual(data,projections[0].data,'Mode changed business identity, evidence or permitted forms');
    projections.push({mode,data});
    checkpoint('operations_backlink:'+mode);
    const ops=page.locator('[data-goal-run-proof] a[href*="operation=workflow"]').first();
    await ops.click();
    const item=page.locator('[data-ux05-detail="workflow:'+fixture.run+'"]');
    await item.waitFor();
    assert.equal(await item.locator('[data-operation-status]').getAttribute('data-operation-status'),'completed_verified');
    assert.ok((await item.innerText()).includes(fixture.evaluation),'Operations lost evaluation');
    await capture(page,'operations-'+mode+'.png');
    const back=item.locator('a[href*="/workspace/goals?run="]');
    assert.equal(await back.count(),1);
    await back.click();
    await page.locator('[data-goal-run-proof]').waitFor();
    assert.equal(new URL(page.url()).searchParams.get('run'),fixture.run);
    assert.deepEqual(await snapshot(page,mode),data);
    for(const theme of ['light','dark']){
      await bounded('desktop:'+mode+':'+theme,()=>page.setViewportSize({width:1440,height:900}));
      await bounded('theme:'+mode+':'+theme,()=>selectWorkspaceTheme(page,theme));
      for(const width of [1440,390]){
        const label=mode+':'+theme+':'+width;
        await bounded('viewport:'+label,()=>page.setViewportSize({width,height:900}));
        const metrics=await bounded('metrics:'+label,()=>workspaceVisualMetrics(page,theme));
        const screenshot='goal-'+mode+'-'+theme+'-'+width+'.png';
        // Full-page capture can resize the renderer a second time (the two
        // interrupted runs stopped at dark/mobile). Use the already verified
        // viewport capture pattern, retaining a separate focus on native proof.
        await bounded('scroll_top:'+label,()=>page.evaluate(()=>window.scrollTo(0,0)));
        await capture(page,screenshot,false);
        const proofScreenshot='goal-proof-'+mode+'-'+theme+'-'+width+'.png';
        await bounded('scroll_proof:'+label,()=>page.locator('[data-goal-run-proof]').scrollIntoViewIfNeeded({timeout:10000}));
        await capture(page,proofScreenshot,false);
        visual.push({...metrics,mode,screenshot,proofScreenshot,capture:'viewport'});
        persist();
      }
    }
    add('same_completed_goal_'+mode,{goal:fixture.goal,plan:fixture.plan,run:fixture.run,receipt:fixture.receipt,evaluation:fixture.evaluation});
  }
  const axe=await bounded('axe',()=>new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze(),60000);
  writeFileSync(output+'/goals-axe.json',JSON.stringify(axe.violations,null,2));
  assert.deepEqual(axe.violations.filter(v=>['critical','serious'].includes(v.impact)).map(v=>v.id),[]);
  // Keep an explicit non-default preference for the owner. The second
  // manager in the same tenant can see the canonical Goal but must neither
  // inherit the mode nor gain access to the owner's native Sales case.
  checkpoint('owner_preference_readback');
  const selected=await manager.request.post(abs('/workspace/goals/mode'),{
    form:{csrf_token:await modeForm.locator('input[name=csrf_token]').inputValue(),mode:'process',run:fixture.run},maxRedirects:0
  });
  assert.equal(selected.status(),303);
  await visit(page,runUrl);
  assert.deepEqual(await snapshot(page,'process'),projections[0].data);
  // Disposable CI fixture only: corrupt the persisted reference, not the
  // real native task. Both HTML and API must fail closed and keep history.
  checkpoint('receipt_drift_blocks_new_goal_evaluation');
  const token=await modeForm.locator('input[name=csrf_token]').inputValue();
  const stepScope=" WHERE organization_id='"+org+"' AND run_id='"+fixture.run+"'";
  const forged='action:'+'0'.repeat(32);
  assert.notEqual(forged,fixture.receipt);
  try {
    sql("UPDATE cos_workflow_steps SET result_reference='"+forged+"'"+stepScope);
    await visit(page,runUrl);
    const run=page.locator('[data-run-id="'+fixture.run+'"]');
    assert.equal(await run.locator('[data-goal-run-proof]').getAttribute('data-receipt-state'),'drift');
    assert.equal(await run.locator('form[action$="/evaluate"]').count(),0);
    const html=await manager.request.post(abs('/workspace/goals/runs/'+fixture.run+'/evaluate'),{
      form:{csrf_token:token},maxRedirects:0
    });
    assert.equal(html.status(),303);
    const deniedUrl=new URL(html.headers().location,env.G3_BASE_URL);
    assert.equal(deniedUrl.searchParams.get('outcome_error'),'unavailable');
    assert.equal(deniedUrl.searchParams.get('run'),fixture.run);
    const api=await manager.request.post(abs('/api/v1/federation/runs/'+fixture.run+'/evaluate'),{
      headers:{'X-CSRF-Token':token},form:{csrf_token:token}
    });
    assert.equal(api.status(),422);
    assert.equal((await api.json()).error,'outcome_not_evaluable');
    assert.equal(state().evaluation,before.evaluation);
  } finally {
    sql("UPDATE cos_workflow_steps SET result_reference='"+fixture.receipt+"'"+stepScope);
  }
  await visit(page,runUrl);
  assert.deepEqual(await snapshot(page,'process'),projections[0].data);
  add('receipt_drift_blocks_new_evaluation_and_preserves_history');
  await manager.close();
  checkpoint('same_tenant_reviewer');
  const reviewer=await browser.newContext({serviceWorkers:'block'});
  const reviewerPage=await login(reviewer,fixture.reviewer_email,env.COS_G3_UI_PASSWORD);
  await readOnly(reviewer);
  await visit(reviewerPage,'/client-case/show/'+fixture.case_id,404);
  await visit(reviewerPage,runUrl);
  assert.deepEqual(await snapshot(reviewerPage,'result'),projections[0].data);
  await reviewer.close();
  add('same_tenant_owner_scope_and_actor_mode_isolation');
  checkpoint('foreign_tenant');
  const foreign=await browser.newContext({serviceWorkers:'block'});
  const foreignPage=await login(foreign,env.G3_FOREIGN_EMAIL,env.G3_FOREIGN_PASSWORD);
  await readOnly(foreign);
  await visit(foreignPage,'/client-case/show/'+fixture.case_id,404);
  await visit(foreignPage,runUrl,404);
  await visit(foreignPage,opsUrl);
  assert.equal(await foreignPage.locator('[data-ux05-detail="workflow:'+fixture.run+'"]').count(),0);
  await visit(foreignPage,'/workspace/my-work');
  assert.equal(await foreignPage.locator('[data-cos-my-work]').count(),1);
  assert.ok(!(await foreignPage.locator('main').innerText()).includes(fixture.run));
  await foreign.close();
  checkpoint('buyer_scope');
  const buyer=await browser.newContext({serviceWorkers:'block'});
  const buyerPage=await login(buyer,env.G3_BUYER_EMAIL,env.G3_BUYER_PASSWORD);
  await readOnly(buyer);
  await visit(buyerPage,'/account/access');
  const buyerCsrf=await buyerPage.locator('input[name=csrf_token]').first().inputValue();
  assert.ok(buyerCsrf.length>10,'Missing authenticated buyer CSRF token');
  for(const path of [runUrl,opsUrl,'/workspace/my-work']) await visit(buyerPage,path,403);
  const denied=await buyer.request.post(abs('/workspace/goals/mode'),{form:{csrf_token:buyerCsrf,mode:'expert',run:fixture.run},maxRedirects:0});
  assert.equal(denied.status(),403);
  assert.equal(await denied.text(),'Manager authorization required.');
  await buyer.close();
  add('tenant_role_csrf_denial');
  checkpoint('independent_sql_after');
  const after=state();
  assert.deepEqual(after,before,'Mode/card/read navigation mutated native or canonical execution state');
  add('no_redispatch_independent_sql',{before,after});
  // Closing the browser is also bounded; never publish a false-green JSON
  // if the renderer or test process cannot shut down cleanly.
  await bounded('close_browser',()=>browser.close(),15000);
  browser=undefined;
  ok=true;
  checkpoint('complete');
} catch(error) {
  const redact=value=>[env.COS_G3_UI_PASSWORD,env.G3_FOREIGN_PASSWORD,env.G3_BUYER_PASSWORD,env.MYSQL_PASSWORD]
    .filter(Boolean).reduce((message,secret)=>message.split(secret).join('[redacted]'),String(value));
  failure={phase,reason:redact(error?.message||error)};
  persist();
  console.error('G3 acceptance failed at '+phase+': '+failure.reason);
  // Leave the failed step visible. A best-effort browser close must not
  // prevent artifact upload or turn a failed check into a successful exit.
  if(browser){
    let timer;
    try{await Promise.race([browser.close(),new Promise(resolve=>{timer=setTimeout(resolve,5000)})]);}
    catch{} finally{clearTimeout(timer);}
  }
  clearTimeout(watchdog);
  process.exit(1);
} finally {
  clearTimeout(watchdog);
}
console.log('G3 same real canonical Goal/Run/Evaluation, Expert→Process→Result PASS');
