import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';
import { waitForWorkspaceVisualSettled } from './tabler_workspace_visual.mjs';

// Local HTML only; no Domain, session, provider or database.
const browser = await chromium.launch({headless:true,timeout:20000,
  ...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})});
try {
  const page = await browser.newPage();
  await page.setContent('<style>.btn{color:rgb(0,0,0);transition:color .2s linear}</style><button class="btn">fixture</button>');
  const transition = async (color, duration) => {
    await page.evaluate(({color,duration})=>{
      const button=document.querySelector('.btn');
      button.style.transitionDuration=duration;
      getComputedStyle(button).color;
      button.style.color=color;
      getComputedStyle(button).color;
    },{color,duration});
    await page.waitForFunction(()=>document.getAnimations().some(a=>a instanceof CSSTransition),undefined,{timeout:2000});
  };
  await transition('rgb(255,0,0)','.2s');
  await waitForWorkspaceVisualSettled(page,2000);
  assert.equal(await page.locator('.btn').evaluate(el=>getComputedStyle(el).color),'rgb(255, 0, 0)');

  // A paused, pending CSS transition can never resolve Animation.finished.
  await transition('rgb(0,0,255)','60s');
  await page.evaluate(()=>document.getAnimations().filter(a=>a instanceof CSSTransition).forEach(a=>a.pause()));
  await page.waitForFunction(()=>document.getAnimations().some(a=>a instanceof CSSTransition && a.playState==='paused'),undefined,{timeout:2000});
  const start=Date.now();
  await assert.rejects(waitForWorkspaceVisualSettled(page,500),{name:'TimeoutError'});
  assert.ok(Date.now()-start<5000,'Paused transition did not fail within its deadline');
  await page.evaluate(()=>document.getAnimations().filter(a=>a instanceof CSSTransition).forEach(a=>a.cancel()));
  await waitForWorkspaceVisualSettled(page,2000);
  assert.equal(await page.locator('.btn').evaluate(el=>getComputedStyle(el).color),'rgb(0, 0, 255)');
  console.log('Visual settle regression PASS: normal completion, paused-transition deadline, canceled-transition recovery.');
} finally {
  await browser.close();
}
