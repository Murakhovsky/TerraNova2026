import { chromium } from 'playwright-core';
import { mkdir, writeFile, readFile } from 'node:fs/promises';
import { selectWorkspaceTheme, workspaceVisualMetrics } from './tabler_workspace_visual.mjs';
import { randomBytes, createHash } from 'node:crypto';

const base = process.env.PM_E2E_BASE_URL;
const email = process.env.PM_E2E_EMAIL;
const password = process.env.PM_E2E_PASSWORD;
const foreignEmail = process.env.PM_E2E_FOREIGN_EMAIL;
const buyerEmail = process.env.PM_E2E_BUYER_EMAIL;
if (!base || !email || !password || !foreignEmail || !buyerEmail || !['localhost','127.0.0.1'].includes(new URL(base).hostname) || process.env.PM_E2E_MUTATION_SAFE !== '1') {
  throw new Error('Product browser acceptance requires a disposable authenticated fixture.');
}
const browser = await chromium.launch({headless:true, ...(process.env.CHROME_PATH ? {executablePath:process.env.CHROME_PATH} : {})});
const tag = randomBytes(5).toString('hex').toUpperCase();
const dir = process.env.PM_E2E_OUTPUT_DIR || 'tmp/product-management-browser';
await mkdir(dir,{recursive:true});
const url = path => new URL(path,base).href;
const check = (ok,msg) => {if(!ok)throw new Error(msg);};
const context = await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'});
const page = await context.newPage();
const go = async path => {
  const r = await page.goto(url(path),{waitUntil:'domcontentloaded'});
  const actual=new URL(page.url()).pathname;
  check(r && r.status()<400 && actual===new URL(url(path)).pathname, 'Navigation failed: '+path+' status='+r?.status()+' final='+actual+' title='+await page.title());
  check(await page.locator('.cos-page__stack').count()>0,'Workspace shell missing: '+actual+' title='+await page.title()+' body='+(await page.locator('body').innerText()).slice(0,600));
};
const submit = async (form, path) => {
  // All successful mutations use POST/303/GET, frequently returning to the
  // exact same URL (notice=updated). Register the navigation waiter before
  // click so old DOM and old URL cannot satisfy a subsequent assertion.
  const [r] = await Promise.all([
    page.waitForResponse(r => new URL(r.url()).pathname===path && r.request().method()==='POST'),
    page.waitForNavigation({waitUntil:'domcontentloaded'}),
    form.locator('button[type="submit"], button:not([type])').last().click()
  ]);
  check(r.status()===303,'Expected 303 for '+path+', got '+r.status()+' '+(await r.text().catch(()=>'' )).slice(0,500));
  await page.waitForLoadState('domcontentloaded');
  return r;
};
try {
  await page.goto(url('/auth/login'));
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(password);
  await Promise.all([page.waitForURL(u=>!u.pathname.startsWith('/auth/login')),page.locator('button[type=submit]').click()]);
  await go('/product-management');
  const inventoryResponse=await context.request.get(url('/api/v1/capabilities'));
  check(inventoryResponse.ok(),'Authenticated Capability Library unavailable: '+inventoryResponse.status());
  const inventory=(await inventoryResponse.json()).capabilities.filter(c=>c.owner_domain==='product_management');
  check(inventory.length===98,'Product Capability Library must expose 98 typed capabilities');
  const counts={};
  for(const c of inventory){
    counts[c.status]=(counts[c.status]||0)+1;
    check(c.contract&&c.status!=='unavailable','Unavailable Product binding: '+c.id+' '+c.reason);
  }
  check(counts.read_only===31&&counts.direct_human===31&&counts.workflow_approval_required===36,'Unexpected Product execution modes: '+JSON.stringify(counts));
  const csrf=await page.locator('form[action="/product-management/products"] [name=csrf_token]').getAttribute('value');
  const headers={'X-CSRF-Token':csrf,'X-Idempotency-Key':'pm-browser-'+tag};
  const summary=await context.request.post(url('/api/v1/capabilities/product_management.analytics.summary.get/invoke'),{headers,data:{currency:'UAH'}});
  check(summary.ok()&&(await summary.json()).data.currency==='UAH','Canonical read API unavailable');
  const denied=await context.request.post(url('/api/v1/capabilities/product_management.governed.product.create/invoke'),{headers,data:{target_type:'product_governed_operation',target_id:'a'.repeat(32),parameters:{name:'Denied',sku:'DENIED'+tag}}});
  check(denied.status()===422,'Governed Action direct invocation was not denied');
  const anonymous=await browser.newContext({serviceWorkers:'block'});
  try{
    const rejected=await anonymous.request.post(url('/api/v1/capability-intents/product-business'),{data:{kind:'product_management.governed_plan.v1',description:'Unsigned',operations:[]}});
    check(rejected.status()===403,'Unsigned machine endpoint not denied');
    const inaccessible=await anonymous.request.get(url('/api/v1/capabilities'));
    check(inaccessible.status()===403||inaccessible.status()===401,'Anonymous capability inventory not denied');
  }finally{await anonymous.close();}
  const products=[];
  for (const suffix of ['A','B']) {
    await go('/product-management');
    const form=page.locator('form[action="/product-management/products"]');
    check(await form.count()===1,'Expected catalog create form missing: '+page.url()+' title='+await page.title()+' body='+(await page.locator('body').innerText()).slice(0,800));
    await form.locator('[name=name]').fill('PM Browser '+tag+suffix);
    await form.locator('[name=sku]').fill('PM'+tag+suffix);
    await submit(form,'/product-management/products');
    await page.waitForURL(u=>/^\/product-management\/products\/[a-f0-9]{32}$/.test(u.pathname));
    const productId=new URL(page.url()).pathname.split('/').pop();
    const variant=await page.locator('form[action="/product-management/products/'+productId+'/price"] input[name=variant_id]').first().getAttribute('value');
    check(/^[a-f0-9]{32}$/.test(variant||''),'Product variant missing');
    products.push({productId,variant,sku:'PM'+tag+suffix});
  }
  const mediaProduct=products[0];
  const mediaPath='/product-management/products/'+mediaProduct.productId;
  await go(mediaPath);
  const upload=page.locator('form[action="'+mediaPath+'/media/upload"]');
  const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==','base64');
  await upload.locator('[name=image]').setInputFiles({name:'QA-'+tag+'.png',mimeType:'image/png',buffer:png});
  await submit(upload,mediaPath+'/media/upload');
  await page.waitForURL(u=>u.searchParams.get('notice')==='image_uploaded');
  const imageId=new URL(page.url()).searchParams.get('media_file');
  check(!!imageId,'Uploaded Documents file not selected');
  const preview=await context.request.get(url('/product-management/media/images/'+imageId));
  check(preview.ok()&&preview.headers()['content-type']==='image/png'&&(await preview.body()).equals(png),'Verified image preview mismatch');
  const attach=page.locator('form[action="'+mediaPath+'/media"]');
  await attach.locator('[name=role]').selectOption('cover');
  await submit(attach,mediaPath+'/media');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const detach=page.locator('form[action^="'+mediaPath+'/media/"][action$="/detach"]');
  check(await detach.count()===1,'Attached image link missing');
  await page.screenshot({path:dir+'/media-desktop.png',fullPage:true});
  await submit(detach,new URL(await detach.getAttribute('action'),base).pathname);
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  check(await detach.count()===0,'Detached image still linked');
  check((await context.request.get(url('/product-management/media/images/'+imageId))).ok(),'Detach deleted Documents image');
  await go('/product-management/categories');
  const cat=page.locator('form[action="/product-management/categories"]');
  const slug='qa-'+tag.toLowerCase();
  await cat.locator('[name=name]').fill('QA Category '+tag);
  await cat.locator('[name=slug]').fill(slug);
  await submit(cat,'/product-management/categories');
  await page.waitForURL(u=>u.searchParams.get('notice')==='created');
  await go('/product-management/attributes');
  const definition=page.locator('form[action="/product-management/attributes"]').filter({has:page.locator('[name=action][value=define]')});
  const attrCode='finish_'+tag.toLowerCase();
  await definition.locator('[name=code]').fill(attrCode);
  await definition.locator('[name=name]').fill('Finish '+tag);
  await definition.locator('[name=value_type]').selectOption('enum');
  await definition.locator('[name=choices]').fill('oak,walnut');
  await submit(definition,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const lifecycleForm=(operation)=>page.locator('form[action="/product-management/attributes"]').filter({has:page.locator('[name=operation][value="'+operation+'"]')}).filter({has:page.locator('[name=code][value="'+attrCode+'"]')});
  const rename=lifecycleForm('rename');
  await rename.locator('[name=name]').fill('Renamed finish '+tag);
  await submit(rename,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const archive=lifecycleForm('archive');
  await archive.locator('[name=confirm_lifecycle]').check();
  await submit(archive,'/product-management/attributes');
  await go('/product-management/attributes?dictionary_status=archived');
  const restore=lifecycleForm('restore');
  check(await restore.count()===1,'Archived attribute not independently visible');
  await restore.locator('[name=confirm_lifecycle]').check();
  await submit(restore,'/product-management/attributes');
  await go('/product-management/attributes');
  check(await lifecycleForm('rename').locator('[name=name]').inputValue()==='Renamed finish '+tag,'Restored definition readback missing');
  const catSelect=page.locator('select[name=category]');
  const catId=await catSelect.locator('option').filter({hasText:'QA Category '+tag}).getAttribute('value');
  check(/^[a-f0-9]{32}$/.test(catId||''),'Attribute category missing');
  await go('/product-management/attributes?category='+catId);
  const binding=page.locator('form[action="/product-management/attributes"]').filter({has:page.locator('[name=action][value=bind]')});
  await binding.locator('[name=code]').fill(attrCode);
  await binding.locator('[name=is_axis]').check();
  await submit(binding,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const changeBinding=lifecycleForm('binding.update');
  await changeBinding.locator('[name=is_required]').check();
  await changeBinding.locator('[name=confirm_lifecycle]').check();
  await submit(changeBinding,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  check(await lifecycleForm('binding.update').locator('[name=expected_is_required]').getAttribute('value')==='1','Binding update readback missing');
  const removeBinding=lifecycleForm('binding.remove');
  await removeBinding.locator('[name=confirm_lifecycle]').check();
  await submit(removeBinding,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  check(await lifecycleForm('binding.update').count()===0,'Removed binding still visible');
  await binding.locator('[name=code]').fill(attrCode);
  await binding.locator('[name=is_axis]').check();
  await submit(binding,'/product-management/attributes');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const attrProduct=products[0];
  const productPath='/product-management/products/'+attrProduct.productId;
  await go(productPath);
  const assign=page.locator('form').filter({has:page.locator('select[name=category_id]')});
  await assign.locator('select[name=category_id]').selectOption(catId);
  const assignPath=new URL(await assign.getAttribute('action'),base).pathname;
  await submit(assign,assignPath);
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const attrPath=productPath+'/attributes';
  await go(attrPath);
  const patch=page.locator('form[action="'+attrPath+'"]').filter({has:page.locator('[name=action][value=set]')});
  check(await patch.locator('textarea[name=values]').count()===0,'Raw JSON editor must not be exposed for product attributes');
  await patch.locator('[name="attribute_mode['+attrCode+']"]').selectOption('set');
  await patch.locator('[name="attribute_value['+attrCode+']"]').selectOption('oak');
  await submit(patch,attrPath);
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const matrix=page.locator('form[action="'+attrPath+'"]').filter({has:page.locator('[name=action][value=preview]')});
  await matrix.locator('[name=sku_prefix]').fill('QAM'+tag);
  check(await matrix.locator('textarea[name=axes]').count()===0,'Matrix preview must not require JSON');
  await matrix.locator('[name="axis_choices['+attrCode+'][]"][value="oak"]').check();
  await matrix.locator('[name="axis_choices['+attrCode+'][]"][value="walnut"]').check();
  const originalVariants=await page.locator('#matrix-existing-variants tbody tr').allTextContents();
  const [previewResponse]=await Promise.all([
    page.waitForResponse(r=>new URL(r.url()).pathname===attrPath && r.request().method()==='POST'),
    matrix.locator('button[type=submit]').click()
  ]);
  check(previewResponse.status()===200,'Matrix preview expected HTTP 200, got '+previewResponse.status()+' '+(await previewResponse.text().catch(()=>'' )).slice(0,500));
  const previewRows=page.locator('#matrix-preview tbody tr');
  await previewRows.first().waitFor({state:'visible'});
  check(await previewRows.count()===2,'Expected two matrix preview combinations');
  check((await previewRows.allTextContents()).every(row=>row.includes('ready')&&row.includes('QAM'+tag)),'Preview SKU/status mismatch');
  check(JSON.stringify(await page.locator('#matrix-existing-variants tbody tr').allTextContents())===JSON.stringify(originalVariants),'Preview mutated native variants');
  const apply=page.locator('form[action="'+attrPath+'"]').filter({has:page.locator('[name=action][value=matrix]')});
  await apply.locator('[name=confirm_matrix]').check();
  await submit(apply,attrPath);
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  const createdRows=await page.locator('#matrix-existing-variants tbody tr').allTextContents();
  check(createdRows.filter(row=>row.includes('QAM'+tag)).length===2,'Expected two persisted matrix SKUs');
  await page.screenshot({path:dir+'/attributes-desktop.png',fullPage:true});
  await go('/product-management/attributes?filter_code='+attrCode);
  const filter=page.locator('select[name=filter_value]');
  await filter.selectOption('oak');
  await Promise.all([page.waitForURL(u=>u.searchParams.get('filter_value')==='oak'),filter.locator('xpath=ancestor::form').locator('button[type=submit]').click()]);
  const bulk=page.locator('form[action="/product-management/attributes"]').filter({has:page.locator('[name=action][value=bulk]')});
  const selected=bulk.locator('input[name="selected[]"][value="'+attrProduct.productId+'"]');
  check(await selected.count()===1,'Typed filter result missing');
  await selected.check();
  await bulk.locator('[name="attribute_mode['+attrCode+']"]').selectOption('set');
  await bulk.locator('[name="attribute_value['+attrCode+']"]').selectOption('walnut');
  await bulk.locator('[name=confirm_bulk]').check();
  await submit(bulk,'/product-management/attributes');
  await go('/product-management/attributes?filter_code='+attrCode+'&filter_value=walnut');
  check(await page.locator('input[name="selected[]"][value="'+attrProduct.productId+'"]').count()===1,'Bulk edit readback missing');
  await go('/product-management/stock');
  const locForm=page.locator('form[action="/product-management/stock/locations"]');
  await locForm.locator('[name=code]').fill('WH'+tag);
  await locForm.locator('[name=name]').fill('PM QA warehouse '+tag);
  await submit(locForm,'/product-management/stock/locations');
  await page.waitForURL(u=>u.searchParams.get('notice')==='created');
  const location=await page.locator('#stock-session select[name=location] option').filter({hasText:'WH'+tag}).getAttribute('value');
  check(/^[a-f0-9]{32}$/.test(location||''),'Warehouse missing');
  for(const p of products){
    await go('/product-management/stock?variant='+p.variant+'&location='+location);
    const form=page.locator('form[action="/product-management/stock/post"]');
    await form.locator('[name=kind]').selectOption('receive');
    await form.locator('[name=variant_id]').selectOption(p.variant);
    await form.locator('[name=from_location_id]').selectOption(location);
    await form.locator('[name=quantity]').fill('5');
    await form.locator('[name=source_ref]').fill('qa:'+tag+':'+p.sku);
    await submit(form,'/product-management/stock/post');
    await page.waitForURL(u=>u.searchParams.get('notice')==='posted');
  }
  const p=products[0];
  await go('/product-management/stock?variant='+p.variant+'&location='+location);
  const reserve=page.locator('form[action="/product-management/stock/reservation"]').filter({has:page.locator('[name=action][value=reserve]')});
  await reserve.locator('[name=quantity]').fill('1');
  await reserve.locator('[name=source_ref]').fill('manual:'+tag);
  await submit(reserve,'/product-management/stock/reservation');
  await page.waitForURL(u=>u.searchParams.get('notice')==='posted');
  const release=page.locator('form[action="/product-management/stock/reservation"]').filter({has:page.locator('[name=action][value=release]')});
  const releasedId=await release.locator('[name=reservation_id]').getAttribute('value');
  check(/^[a-f0-9]{32}$/.test(releasedId||''),'Reservation identity missing');
  await release.locator('[name=reason]').fill('QA release');
  await release.locator('[name=confirm_release]').check();
  await submit(release,'/product-management/stock/reservation');
  await page.waitForURL(u=>u.searchParams.get('notice')==='posted');
  const released=page.locator('[data-reservation-id="'+releasedId+'"]');
  await released.getByText('QA release',{exact:true}).waitFor({state:'visible'});
  check((await released.locator('td').nth(2).innerText()).trim()==='released','Reservation not released');

  await go('/product-management/price-lists');
  const list=page.locator('form[action="/product-management/price-lists"]');
  const code='QA'+tag;
  await list.locator('[name=code]').fill(code);
  await list.locator('[name=name]').fill('QA Wholesale '+tag);
  await list.locator('[name=kind]').selectOption('wholesale');
  await submit(list,'/product-management/price-lists');
  await page.waitForURL(u=>u.searchParams.get('notice')==='created');
  const path='/product-management/products/'+p.productId;
  const query='?list_code='+code+'&list_variant='+p.variant;
  await go(path+query);
  const tier=page.locator('form[action="'+path+'/list-price"]').filter({has:page.locator('[name=price_action][value=tier_set]')}).filter({has:page.locator('[name=expected_revision][value="0"]')});
  await tier.locator('[name=min_quantity]').fill('10');
  await tier.locator('[name=amount]').fill('12.5');
  await submit(tier,path+'/list-price');
  await page.waitForURL(u=>u.searchParams.get('notice')==='updated');
  await go(path+query+'&quote_qty=10&tier_history_min=10#tier-history');
  check((await page.locator('#tier-history').innerText()).includes('12.5000'),'Tier history missing');
  check((await page.locator('#list-price').innerText()).includes('(tier)'),'Quantity quote did not resolve');
  await page.screenshot({path:dir+'/pricing-desktop.png',fullPage:true});

  await go('/product-management/stock?location='+location);
  const session=page.locator('form[action="/product-management/stock/count/session/propose"]');
  await session.locator('[name=source_ref]').fill('count:'+tag);
  for(const [i,item] of products.entries()){
    const row=session.locator('[data-count-variant="'+item.variant+'"]');
    check((await row.innerText()).includes('5.000000'),'Before count balance missing');
    await row.locator('input[inputmode=decimal]').fill(i===0?'3':'5');
  }
  await submit(session,'/product-management/stock/count/session/propose');
  await page.waitForURL(u=>u.searchParams.get('notice')==='session_proposed');
  check(/^[a-f0-9]{32}$/.test(new URL(page.url()).searchParams.get('session_id')||''),'Session identity missing');
  check((await page.locator('#stock-session').innerText()).includes('Залишки не змінено'),'Proposal acknowledgement missing');
  check((await page.locator('[data-count-variant="'+p.variant+'"]').innerText()).includes('5.000000'),'Proposal mutated stock');
  await page.screenshot({path:dir+'/session-desktop.png',fullPage:true});
  await go('/product-management/dashboard?tab=stock&risk=all&location='+location);
  check(await page.locator('#pm-dashboard').isVisible(),'Dashboard KPIs missing');
  check(await page.locator('#pm-dashboard .cos-metric__value').count()===8,'Dashboard must render the eight canonical metric components');
  check((await page.locator('#pm-report').innerText()).includes(p.sku),'Dashboard stock drilldown missing seeded SKU');
  await page.screenshot({path:dir+'/dashboard-desktop.png',fullPage:true});
  await go('/product-management/dashboard?tab=movement');
  check((await page.locator('#pm-report').innerText()).includes('Фізична оборотність'),'Movement basis missing');
  await go('/product-management/dashboard?tab=quality&kind=no_media');
  check(await page.locator('#pm-report table').isVisible(),'Catalog quality report missing');
  await go('/product-management/dashboard?tab=audit');
  check((await page.locator('#pm-report').innerText()).includes('Перевірено позицій'),'Ledger reconciliation report missing');
  // G2 native operator journey: persisted Preview, direct human stock command,
  // independent canonical reads, and denial proofs using only disposable CI data.
  const api = async (operation, data, client=context, token=csrf) => {
    const response=await client.request.post(url('/api/v1/capabilities/product_management.'+operation+'/invoke'),
      {headers:{'X-CSRF-Token':token},data});
    check(response.ok(),'Canonical read '+operation+' '+response.status()+': '+(await response.text()).slice(0,400));
    const result=await response.json();
    check(result.ok===true && result.data,'Missing canonical read payload: '+operation);
    return result.data;
  };
  const rootPaths=['/product-management/dashboard','/product-management','/product-management/categories',
    '/product-management/attributes','/product-management/price-lists','/product-management/stock','/product-management/import'];
  const assertNavigation=async expected=>{
    const links=await page.locator('nav[aria-label="Product Management"] a').evaluateAll(items=>
      items.map(a=>({path:new URL(a.href).pathname,current:a.getAttribute('aria-current')})));
    check(JSON.stringify(links.map(a=>a.path))===JSON.stringify([...rootPaths,...expected]),
      'Local navigation differs from canonical roots and context: '+JSON.stringify(links));
    check(links.filter(a=>a.current==='page').length===1 &&
      links.find(a=>a.current==='page').path===new URL(page.url()).pathname,'Incorrect selected local route');
  };
  check(inventory.some(c=>c.id==='product_management.sync.status.get'&&c.status==='read_only'),'Shopify sync status is not read-only');
  check(await page.locator('[data-pm-shopify-status="BLOCKED"]').isVisible(),'Unverified Shopify connection not marked BLOCKED');
  const csvSku='CSV'+tag;
  const csvText='sku,name,type,uom,track_inventory\n'+csvSku+',Sample,stock,pcs,1\n';
  const searchCsv=async()=> (await api('product.search',{q:csvSku,limit:10,offset:0})).items;
  check((await searchCsv()).length===0,'CSV SKU already exists');
  await go('/product-management/import');
  await assertNavigation([]);
  const csvForm=page.locator('form[action="/product-management/import/preview"]');
  await csvForm.locator('[name=csv]').fill(csvText);
  const csvPost=await submit(csvForm,'/product-management/import/preview');
  // HTML form submission normalizes textarea line endings; retain the exact
  // posted bytes for replay and source digest rather than reserializing the DOM.
  const csvInput=Object.fromEntries(new URLSearchParams(csvPost.request().postData()));
  const csvBatch=new URL(page.url()).pathname.split('/').pop();
  const csvDigest=createHash('sha256').update(csvInput.csv).digest('hex');
  const batchPath='/product-management/import/'+csvBatch;
  check(/^[a-f0-9]{32}$/.test(csvBatch),'CSV batch identity missing');
  await assertNavigation([batchPath]);
  const batchEvidence=page.locator('[data-pm-csv-batch="'+csvBatch+'"]');
  check(await batchEvidence.getAttribute('data-pm-csv-state')==='staged','Preview did not stage a batch');
  check(await batchEvidence.getAttribute('data-pm-csv-digest')===csvDigest,'CSV source digest mismatch');
  const rowsDigest=await batchEvidence.getAttribute('data-pm-csv-rows-digest');
  check(/^[a-f0-9]{64}$/.test(rowsDigest||''),'CSV rows digest missing');
  check(await page.locator('[data-pm-csv-sku="'+csvSku+'"][data-pm-csv-row-status="ready"]').count()===1,'Ready CSV row missing');
  const csvReport=await api('import.batch.get',{batch_id:csvBatch});
  check(csvReport.batch_id===csvBatch&&csvReport.state==='staged'&&csvReport.digest===csvDigest&&
    csvReport.rows_digest===rowsDigest&&Number(csvReport.counts.ready)===1&&!csvReport.plan_id&&!csvReport.goal_id,
    'Independent batch read does not match Preview');
  const postForm=(route,form,client=context)=>client.request.post(url(route),{form,maxRedirects:0});
  const csvReplay=await postForm('/product-management/import/preview',csvInput);
  check(csvReplay.status()===303&&new URL(csvReplay.headers().location,base).pathname===batchPath,'CSV replay did not preserve batch identity');
  check((await postForm('/product-management/import/preview',{...csvInput,csv:csvInput.csv+'OTHER,Other,stock,pcs,1\n'})).status()===422,
    'CSV changed-payload replay was not rejected');
  check((await postForm('/product-management/import/preview',{...csvInput,csrf_token:'invalid'})).status()===403,'CSV CSRF not denied');
  check((await postForm('/product-management/import/preview',{...csvInput,csv:'',idempotency_key:randomBytes(16).toString('hex')})).status()===422,'Empty CSV not denied');
  check((await searchCsv()).length===0,'Preview or replay created a Product');
  check((await api('import.batch.get',{batch_id:csvBatch})).rows_digest===rowsDigest,'Preview evidence changed after rejected requests');
  await page.screenshot({path:dir+'/g2-csv-preview-desktop.png',fullPage:true});
  const stockPath='/product-management/stock?variant='+p.variant+'&location='+location;
  const stockRead=()=>api('stock.balance.get',{variant_id:p.variant,location_id:location});
  const ledgerRead=()=>api('stock.movement.search',{variant_id:p.variant,limit:30,offset:0});
  const before=await stockRead();
  check(Number(before.on_hand)===5,'Unexpected pre-command stock balance');
  await go(stockPath);
  const stockForm=page.locator('form[action="/product-management/stock/post"]');
  await stockForm.locator('[name=kind]').selectOption('receive');
  await stockForm.locator('[name=variant_id]').selectOption(p.variant);
  await stockForm.locator('[name=from_location_id]').selectOption(location);
  await stockForm.locator('[name=quantity]').fill('2');
  const source='qa-g2:'+tag;
  await stockForm.locator('[name=source_ref]').fill(source);
  const stockPost=await submit(stockForm,'/product-management/stock/post');
  const stockInput=Object.fromEntries(new URLSearchParams(stockPost.request().postData()));
  const movementId=new URL(page.url()).searchParams.get('movement');
  check(/^[a-f0-9]{32}$/.test(movementId||''),'Native movement receipt missing from redirect');
  const receiptPath=stockPath+'&movement='+movementId;
  check(await page.locator('[data-pm-movement-receipt="'+movementId+'"]').isVisible(),'Native ledger receipt not rendered');
  check(await page.locator('[data-pm-ledger-movement="'+movementId+'"]').isVisible(),'Ledger row missing');
  const after=await stockRead();
  const ledger=(await ledgerRead()).items;
  const movement=ledger.find(m=>m.movement_id===movementId);
  check(Number(after.on_hand)===7&&Number(after.revision)>Number(before.revision)&&movement&&
    Number(movement.quantity_delta)===2&&movement.source_ref===source&&movement.variant_id===p.variant&&movement.location_id===location,
    'Independent native readback does not match command receipt');
  const stockReplay=await postForm('/product-management/stock/post',stockInput);
  check(stockReplay.status()===303&&new URL(stockReplay.headers().location,base).searchParams.get('movement')===movementId,'Stock replay changed receipt');
  check((await postForm('/product-management/stock/post',{...stockInput,quantity:'3'})).status()===422,'Stock altered replay not rejected');
  check((await postForm('/product-management/stock/post',{...stockInput,csrf_token:'invalid',idempotency_key:randomBytes(16).toString('hex')})).status()===403,'Stock CSRF not denied');
  const assertUnchanged=async()=>{
    const current=await stockRead();
    check(current.on_hand===after.on_hand&&current.revision===after.revision&&
      (await ledgerRead()).items.filter(m=>m.source_ref===source).length===1,'Rejected/replayed request changed native ledger');
  };
  await assertUnchanged();
  await page.screenshot({path:dir+'/g2-native-receipt-desktop.png',fullPage:true});
  await go(stockPath+'&movement='+randomBytes(16).toString('hex')+'&notice=posted');
  check(await page.locator('[data-pm-movement-receipt]').count()===0,'Forged URL produced a verified receipt');
  await go(stockPath);
  check(await page.locator('[data-pm-ledger-movement="'+movementId+'"]').isVisible(),'Fresh navigation lost persisted movement');
  const eventMetadata=process.env.GITHUB_EVENT_PATH?JSON.parse(await readFile(process.env.GITHUB_EVENT_PATH,'utf8')):{};
  const sourceProvenance={source_commit_sha:eventMetadata.pull_request?.head?.sha||process.env.GITHUB_SHA||null,
    tested_checkout_sha:process.env.GITHUB_SHA||null,run_id:process.env.GITHUB_RUN_ID||null};
  await writeFile(dir+'/g2-journey-progress.json',JSON.stringify({...sourceProvenance,
    native:{product_id:p.productId,variant_id:p.variant,location_id:location,movement_id:movementId,source_ref:source,before,after,
      receipt:'verified',replay:'same movement and balance',changed_replay:422,csrf:403,forged_url:'no receipt'},
    csv:{batch_id:csvBatch,digest:csvDigest,rows_digest:rowsDigest,state:'staged',catalog_writes:0,replay:'same batch',changed_replay:422,csrf:403},
    remaining:['foreign tenant and buyer','visual','Sales/Property regression'],manual_acceptance:'NOT_TESTED'},null,2)+'\n');
  const loginAs=async(client,account)=>{
    const other=await client.newPage();
    for(let attempt=0;attempt<2;attempt++){
      await other.goto(url('/auth/login'));
      await other.locator('input[name=email]').fill(account);
      await other.locator('input[name=password]').fill(password);
      const pending=other.waitForResponse(r=>new URL(r.url()).pathname==='/auth/login'&&r.request().method()==='POST');
      await other.locator('button[type=submit]').click();
      const response=await pending;
      if([302,303].includes(response.status())){
        await other.waitForURL(u=>!u.pathname.startsWith('/auth/login'));
        return other;
      }
      check(response.status()===429,'Disposable role fixture login rejected: HTTP '+response.status());
      const retry=Number(response.headers()['retry-after']);
      check(Number.isInteger(retry)&&retry>=1&&retry<=300,'Invalid login rate-limit retry');
      await new Promise(resolve=>setTimeout(resolve,(retry+1)*1000));
    }
    throw new Error('Disposable role fixture login remained rate-limited');
  };
  const foreign=await browser.newContext({serviceWorkers:'block'});
  const buyer=await browser.newContext({serviceWorkers:'block'});
  const roles={};
  try{
    const foreignPage=await loginAs(foreign,foreignEmail);
    const foreignCatalog=await foreignPage.goto(url('/product-management?q='+p.sku));
    check(foreignCatalog.status()===200&&new URL(foreignPage.url()).pathname==='/product-management','Foreign manager lacks its own authorized workspace');
    check((await foreignPage.locator('.cos-shell').innerText()).includes('pm-g2-foreign'),'Foreign fixture did not establish a foreign tenant session');
    roles.foreignSession='pm-g2-foreign manager; default buyer login membership';
    check(!(await foreignPage.locator('main').innerText()).includes(p.sku),'Foreign catalog leaks SKU');
    const foreignToken=await foreignPage.locator('form[action="/product-management/products"] [name=csrf_token]').getAttribute('value');
    check((await api('product.search',{q:p.sku,limit:10,offset:0},foreign,foreignToken)).items.length===0,'Foreign canonical read leaks SKU');
    roles.foreignProduct=(await foreign.request.get(url(path),{maxRedirects:0})).status();
    roles.foreignCsv=(await foreign.request.get(url(batchPath),{maxRedirects:0})).status();
    check(roles.foreignProduct===404&&roles.foreignCsv===404,'Foreign contextual entity was not denied');
    const foreignStock=await foreign.request.get(url(receiptPath),{maxRedirects:0});
    roles.foreignStock=foreignStock.status();
    const foreignBody=await foreignStock.text();
    check(roles.foreignStock===422&&!foreignBody.includes(source)&&!foreignBody.includes('data-pm-movement-receipt="'+movementId+'"'),
      'Foreign tenant stock evidence exposed');
    roles.foreignWrite=(await postForm('/product-management/stock/post',{...stockInput,csrf_token:foreignToken,
      idempotency_key:randomBytes(16).toString('hex')},foreign)).status();
    check(roles.foreignWrite===422,'Foreign stock write not denied with valid CSRF');
    const buyerPage=await loginAs(buyer,buyerEmail);
    const buyerCabinet=await buyerPage.goto(url('/cabinet'));
    check(buyerCabinet.status()===200,'Buyer portal not available');
    check(await buyerPage.locator('a[href^="/product-management"]').count()===0,'Buyer portal exposes unauthorized Product navigation');
    roles.buyerNavigation='absent';
    roles.buyerRoutes={};
    for(const route of [...rootPaths,path,path+'/attributes',batchPath]){
      const response=await buyer.request.get(url(route),{maxRedirects:0});
      roles.buyerRoutes[route]=response.status();
      check(response.status()===403,'Buyer Product HTML route not denied: '+route);
    }
    roles.buyerWrite=(await postForm('/product-management/stock/post',stockInput,buyer)).status();
    check(roles.buyerWrite===403,'Buyer stock write not denied');
  }finally{await foreign.close();await buyer.close();}
  await assertUnchanged();
  const g2Evidence={native:{product_id:p.productId,variant_id:p.variant,location_id:location,
    movement_id:movementId,source_ref:source,before,after,replay:'same movement and balance',changed_replay:422,csrf:403,forged_url:'no receipt'},
    csv:{batch_id:csvBatch,digest:csvDigest,rows_digest:rowsDigest,state:'staged',catalog_writes:0,replay:'same batch',changed_replay:422,csrf:403,apply:'NOT_TESTED'},
    access:roles,shopify:{status:'BLOCKED',reason:'Live connection, scope and external readback unverified'},manual_acceptance:'NOT_TESTED'};
  await writeFile(dir+'/g2-journey-progress.json',JSON.stringify({...sourceProvenance,...g2Evidence,
    remaining:['visual','Sales/Property regression']},null,2)+'\n');
  const assertMobileFit = async (label) => {
    const dimensions = await page.evaluate(() => ({
      viewport: window.innerWidth, document: document.documentElement.scrollWidth,
      outside: [...document.querySelectorAll('main *')].filter(el => {
        const bounds = el.getBoundingClientRect();
        return bounds.right > innerWidth + 2 && !el.closest('.table-responsive,.cos-data-grid__table-wrap');
      }).slice(0,8).map(el => el.tagName + '.' + (typeof el.className === 'string' ? el.className : ''))
    }));
    check(dimensions.document <= dimensions.viewport + 2, label + ' page overflow: ' + JSON.stringify(dimensions));
  };
  await page.setViewportSize({width:390,height:844});
  await go('/product-management/dashboard?tab=stock&risk=all&location='+location);
  check(await page.locator('#pm-dashboard').isVisible(),'Mobile dashboard missing');
  await page.screenshot({path:dir+'/dashboard-mobile.png',fullPage:true});
  await assertMobileFit('Product dashboard 390px');
  await go('/product-management/stock?location='+location);
  check(await page.locator('#stock-session').isVisible(),'Mobile count session missing');
  await page.screenshot({path:dir+'/session-mobile.png',fullPage:true});
  await assertMobileFit('Product stock 390px');
  await go(path+query+'&tier_history_min=10');
  check(await page.locator('#tier-history').isVisible(),'Mobile price history missing');
  await page.screenshot({path:dir+'/pricing-mobile.png',fullPage:true});
  await assertMobileFit('Product pricing 390px');
  await page.setViewportSize({width:320,height:844});
  for (const [label, route] of [
    ['dashboard', '/product-management/dashboard?tab=stock&risk=all&location='+location],
    ['stock', '/product-management/stock?location='+location],
    ['pricing', path+query+'&tier_history_min=10'],
    ['product-attributes', path+'/attributes'],
    ['csv-batch',batchPath]
  ]) {
    await go(route);
    await page.screenshot({path:dir+'/'+label+'-mobile-320.png',fullPage:true});
    await assertMobileFit('Product '+label+' 320px');
  }
  // Product rows created by this same disposable fixture are used for visual
  // checks; not synthetic templates, not real production writes.
  const visualEvidence = [];
  await page.setViewportSize({width:1440,height:900});
  for (const appearance of ['light','dark']) {
    await page.setViewportSize({width:1440,height:900});
    await selectWorkspaceTheme(page, appearance);
    for (const width of [1440,390]) {
      await page.setViewportSize({width,height:900});
      for (const [label,route] of [
        ['dashboard', '/product-management/dashboard?tab=stock&risk=all&location='+location],
        ['collection','/product-management?q='+p.sku],
        ['detail-editor',path],
        ['empty','/product-management?q=QA-NOT-FOUND-'+tag],
        ['categories','/product-management/categories'],
        ['attributes','/product-management/attributes'],
        ['price-lists','/product-management/price-lists'],
        ['product-attributes',path+'/attributes'],
        ['stock',receiptPath],
        ['import','/product-management/import'],
        ['import-batch',batchPath],
      ]) {
        await go(route);
        await page.waitForFunction(value=>document.documentElement.dataset.cosTheme===value,appearance);
        const metrics = await workspaceVisualMetrics(page, appearance);
        const localNav = await page.locator('nav[aria-label="Product Management"] a').evaluateAll(links => {
          const lum = color => {
            const rgb = color.match(/[\d.]+/g).slice(0,3).map(value => Number(value)/255);
            return rgb.map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4)
              .reduce((sum,v,i)=>sum+v*[.2126,.7152,.0722][i],0);
          };
          return links.map(link=>{
            const css = getComputedStyle(link);
            const a=lum(css.color), b=lum(css.backgroundColor);
            return {text:link.textContent.trim(), selected:link.getAttribute('aria-current')==='page',
              foreground:css.color, background:css.backgroundColor, ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05)};
          });
        });
        await assertNavigation(label==='detail-editor'||label==='product-attributes'?[path,path+'/attributes']:label==='import-batch'?[batchPath]:[]);
        check(localNav.length>=7 && localNav.every(link=>link.ratio>=4.5),
          'Product local navigation contrast below WCAG AA: '+JSON.stringify(localNav));
        check(localNav.filter(link=>link.selected).length===1,'Missing selected local navigation');
        metrics.localNavigation = localNav;
        if(label==='detail-editor') check(await page.locator('form[action="'+path+'/update"]').count()===1,'Native editor missing');
        if(label==='empty') check((await page.locator('main').innerText()).includes('Нічого не знайдено'),'Product empty state missing');
        const screenshot='tabler-'+label+'-'+appearance+'-'+width+'.png';
        await page.screenshot({path:dir+'/'+screenshot});
        visualEvidence.push({...metrics,screenshot,result:'PASS (automated metrics only)'});
      }
    }
  }
  const event = process.env.GITHUB_EVENT_PATH ? JSON.parse(await readFile(process.env.GITHUB_EVENT_PATH,'utf8')) : {};
  await writeFile(dir+'/g2-journey.json',JSON.stringify({...g2Evidence,
    source_commit_sha:event.pull_request?.head?.sha || process.env.GITHUB_SHA || null,
    tested_checkout_sha:process.env.GITHUB_SHA || null,run_id:process.env.GITHUB_RUN_ID || null,
    visual_observations:visualEvidence.length},null,2)+'\n');
  await writeFile(dir+'/tabler-visual.json',JSON.stringify({reference:'tabler/core@1.7.5',
    source_commit_sha:event.pull_request?.head?.sha || process.env.GITHUB_SHA || null,
    tested_checkout_sha:process.env.GITHUB_SHA || null,run_id:process.env.GITHUB_RUN_ID || null,
    evidence:visualEvidence,manual_acceptance:'NOT_TESTED'},null,2)+'\n');
  console.log('Product Management authenticated browser journey PASS (approval proposal only; worker admission separately tested).');
} catch(e) {
  const event = process.env.GITHUB_EVENT_PATH ? JSON.parse(await readFile(process.env.GITHUB_EVENT_PATH,'utf8')) : {};
  await writeFile(dir+'/failure.json',JSON.stringify({source_commit_sha:event.pull_request?.head?.sha || process.env.GITHUB_SHA || null,
    tested_checkout_sha:process.env.GITHUB_SHA || null,run_id:process.env.GITHUB_RUN_ID || null,
    path:new URL(page.url()).pathname,error:String(e.stack||e)},null,2)+'\n').catch(()=>{});
  await page.screenshot({path:dir+'/failure.png',fullPage:true}).catch(()=>{});
  throw e;
} finally {
  await browser.close();
}
