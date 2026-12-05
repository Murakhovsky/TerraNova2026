import {chromium} from 'playwright-core';
import {mkdirSync} from 'node:fs';
const base='http://127.0.0.1:18081', ref='PROP-8D78F65D7E80D45ECBA2', batch='bulk-a5db5c292c9a980d310e6bc1';
if (!process.env.COS_431_BROWSER_EMAIL || !process.env.COS_431_BROWSER_PASSWORD) throw Error('Missing disposable staging account');
const browser=await chromium.launch({executablePath:process.env.CHROME_PATH,headless:true});
const dir='tmp/431-browser'; mkdirSync(dir,{recursive:true});
const assert=(x,msg)=>{if(!x)throw Error(msg);console.log('PASS '+msg)};
try {
 const ctx=await browser.newContext({viewport:{width:390,height:844},isMobile:true,hasTouch:true,deviceScaleFactor:1});
 const page=await ctx.newPage();
 assert((await page.goto(base+'/auth/login'))?.status()===200,'mobile login form');
 await page.locator('input[name=email]').fill(process.env.COS_431_BROWSER_EMAIL);
 await page.locator('input[name=password]').fill(process.env.COS_431_BROWSER_PASSWORD);
 await Promise.all([page.waitForURL(url=>!url.pathname.startsWith('/auth/login')),page.locator('button[type=submit]').click()]);
 for(const [path,marker,id] of [['/workspace/unified/property?reference='+ref,'data-cos-native-property',ref],['/workspace/property/bulk?batch='+batch,'data-property-bulk-operation',batch]]) {
  assert((await page.goto(base+path,{waitUntil:'networkidle'}))?.status()===200,'mobile page '+path.split('?')[0]);
  for(const mode of ['result','process','expert']) {
   const button=page.locator('[data-cos-adaptive-mode] button[value="'+mode+'"]');
   assert(await button.isVisible(), 'mobile '+mode+' control');
   await Promise.all([page.waitForNavigation({waitUntil:'networkidle'}),button.click()]);
   assert(await page.locator('[data-cos-adaptive][data-experience-mode="'+mode+'"]').count()===1,'mobile selected '+mode);
   assert(await page.locator('['+marker+'="'+id+'"]').count()===1,'same entity/batch '+mode);
   if(marker==='data-property-bulk-operation') {
    assert(await page.locator('[data-cos-adaptive-trigger="approval_required"]').isVisible(),'approval visible '+mode);
    assert(await page.locator('[data-cos-adaptive-trigger="external_outcome_unknown"]').isVisible(),'unknown outcomes visible '+mode);
   }
   const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>window.innerWidth+2);
   assert(!overflow,'no horizontal page overflow '+mode);
   await page.screenshot({path:dir+'/'+marker+'-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
 }
 // AI is not available on this read surface. Manual access must still work.
 assert((await page.goto(base+'/workspace/unified/property?reference='+ref))?.status()===200,'manual entity available without AI');
 assert(await page.locator('[data-workspace-shell-target="aiButton"]').count()===0,'AI unavailable without false affordance');
 const operation='workflow:run-e13ef0d171502e1cd3861db1';
 assert((await page.goto(base+'/workspace/operations?operation='+encodeURIComponent(operation)+'&mode=expert'))?.status()===200,'actual canonical Run operation deep link');
 const detail=page.locator('[data-ux05-detail]');
 assert(await detail.getAttribute('data-ux05-detail')===operation,'actual canonical operation identity');
 const original=await detail.locator('[data-operation-status]').getAttribute('data-operation-status');
 await ctx.setOffline(true);
 await page.waitForFunction(()=>document.querySelector('[data-operations-snapshot-target=state]')?.dataset.connection==='offline');
 assert(await detail.locator('[data-operation-status]').getAttribute('data-operation-status')===original,'offline preserves authoritative status');
 await ctx.setOffline(false);
 await page.waitForFunction(()=>['stale','reconnecting','live'].includes(document.querySelector('[data-operations-snapshot-target=state]')?.dataset.connection));
 assert(await detail.locator('[data-operation-status]').getAttribute('data-operation-status')===original,'reconnect does not mutate status');
 await page.screenshot({path:dir+'/operation-reconnected.png',fullPage:true,animations:'disabled'});
 await ctx.close();
}finally{await browser.close();}
