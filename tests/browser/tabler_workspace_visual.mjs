import assert from 'node:assert/strict';

// Visual adoption checks supplement existing functional/Axe gates, never replace them.
export async function selectWorkspaceTheme(page, theme) {
  const mobile = await page.evaluate(() => matchMedia('(max-width: 650px)').matches);
  const menu = page.locator('.cos-shell__menu');
  const touch = mobile && await page.evaluate(()=>navigator.maxTouchPoints>0);
  if (mobile) {
    if(touch) await menu.tap();
    else await menu.click();
    await page.locator('.cos-shell__sidebar.is-mobile-open').waitFor({state:'visible',timeout:10000});
    assert.equal(await menu.getAttribute('aria-expanded'),'true','Mobile theme menu not expanded');
  }
  const select = page.locator('#cos-shell-theme');
  await select.selectOption(theme);
  await page.waitForFunction(value => document.documentElement.dataset.cosTheme === value,theme,{timeout:10000})
    .catch(error=>{throw new Error('Theme did not apply after native selection: '+theme+'; '+error.message)});
  if (mobile) {
    // Use the actual close control after a native select: mobile browser
    // emulation may consume Escape at the select rather than the Shell.
    // Keyboard Escape/focus return itself is tested in navigation acceptance.
    const close = page.locator('.cos-shell__nav-close');
    if(touch) await close.tap();
    else await close.click();
    await page.locator('.cos-shell__sidebar.is-mobile-open').waitFor({state:'detached',timeout:10000});
    assert.equal(await menu.getAttribute('aria-expanded'),'false','Mobile theme menu remained expanded');
  }
  await page.locator('#cos-main-content').evaluate(el => el.focus({ preventScroll: true }));
}

// Wait for the actual final visual state, not an unbounded Animation.finished
// promise that can stay pending when Chromium pauses a transition during resize.
// Polling uses an explicit deadline even if animation frames are throttled.
// An unsettled font/transition is a test failure, not a silently skipped sample.
export async function waitForWorkspaceVisualSettled(page, timeout = 10000) {
  const settled = await page.waitForFunction(() => document.fonts.status === 'loaded' &&
    !document.getAnimations().some(a => a instanceof CSSTransition
      && a.effect?.target?.matches?.('.btn,.cos-button')
      && a.playState !== 'finished' && a.playState !== 'idle'),
    undefined, { polling: 100, timeout });
  await settled.dispose();
}

export async function workspaceVisualMetrics(page, theme) {
  // Do not sample the middle of a CSS color transition after switching theme.
  await waitForWorkspaceVisualSettled(page);
  const metrics = await page.evaluate(() => {
    const shell = document.querySelector('.cos-shell[data-cos-visual="tabler"]');
    if (!shell) return null;
    const css = getComputedStyle(shell);
    const val = name => css.getPropertyValue(name).trim();
    const card = shell.querySelector('.cos-card,.cos-panel');
    const table = shell.querySelector('.cos-data-grid__table,.table');
    const input = shell.querySelector('main .cos-input,main .form-control');
    const button = shell.querySelector('main .cos-button,main .btn');
    const style = (el, property) => el ? getComputedStyle(el)[property] : null;
    const luminance = channels => channels.slice(0,3).map(v=>v/255)
      .map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4)
      .reduce((sum,v,i)=>sum+v*[.2126,.7152,.0722][i],0);
    const rgba = color => color.match(/[\d.]+/g)?.map(Number) || [];
    const controls = [...shell.querySelectorAll('main :is(.btn-primary,.btn-secondary,.btn-outline-primary,.btn-outline-secondary,.btn-outline-danger,.cos-button--primary)')]
      .filter(el=>!el.matches(':disabled,.disabled,[aria-disabled="true"]') && !el.closest('[hidden],[inert]') &&
        el.textContent.trim() && el.getClientRects().length && getComputedStyle(el).visibility==='visible')
      .map(el=>{
        const c = getComputedStyle(el), fg=rgba(c.color), bg=rgba(c.backgroundColor);
        // These variants explicitly own opaque backgrounds; report transparency as an error.
        const a=luminance(fg), b=luminance(bg);
        return {text:el.textContent.trim().slice(0,100), foreground:c.color, background:c.backgroundColor,
          ratio: (bg.length===3||bg[3]===1) ? (Math.max(a,b)+.05)/(Math.min(a,b)+.05) : 0};
      });
    return {
      route: location.pathname, nativeControlCount: controls.length,
      nativeControlContrastFailures: controls.filter(c=>c.ratio<4.5), theme: document.documentElement.dataset.cosTheme,
      visualReference: 'tabler/core@1.7.5',
      scheme: css.colorScheme, primary: val('--cos-color-primary'), canvas: val('--cos-color-canvas'),
      fontSize: css.fontSize, panelRadius: val('--cos-radius-panel'), controlRadius: val('--cos-radius-control'),
      viewport: innerWidth, documentWidth: document.documentElement.scrollWidth,
      countShells: document.querySelectorAll('.cos-shell').length,
      sidebarBackground: style(shell.querySelector('.cos-shell__sidebar'), 'backgroundColor'),
      topbarBackground: style(shell.querySelector('.cos-shell__topbar'), 'backgroundColor'),
      cardBackground: style(card, 'backgroundColor'),
      cardRadius: style(card, 'borderRadius'),
      tableHeaderBackground: style(table?.querySelector('th'), 'backgroundColor'),
      inputBackground: style(input, 'backgroundColor'), buttonRadius: style(button, 'borderRadius'),
      bootstrapStylesheets: [...document.querySelectorAll('link[rel="stylesheet"]')].filter(el => /\/bootstrap\/.*\.css(?:\?|$)/.test(el.href)).length,
      unexpectedVendorRuntime: performance.getEntriesByType('resource').map(r => r.name).filter(url => /(?:@tabler(?:%2f|\/)core|tabler(?:\.min)?(?:-[a-f0-9]+)?\.js|apexcharts)/i.test(url)),
      labReferenceLoaded: performance.getEntriesByType('resource').some(r => r.name.includes('images/tabler-reference/'))
    };
  });
  assert.ok(metrics, 'Canonical Tabler Workspace Shell missing');
  assert.equal(metrics.theme, theme);
  assert.equal(metrics.countShells, 1);
  assert.equal(metrics.fontSize, '14px');
  assert.equal(metrics.panelRadius, '8px');
  assert.equal(metrics.controlRadius, '6px');
  assert.equal(metrics.primary, theme === 'dark' ? '#82beff' : '#066fd1');
  assert.equal(metrics.scheme, theme);
  assert.equal(metrics.sidebarBackground, metrics.topbarBackground, 'Sidebar and navbar use same surface');
  assert.equal(metrics.bootstrapStylesheets, 1, 'Unexpected number of Bootstrap CSS links');
  assert.deepEqual(metrics.unexpectedVendorRuntime, []);
  assert.equal(metrics.labReferenceLoaded, false, 'Dev screenshot was loaded outside the lab');
  assert.deepEqual(metrics.nativeControlContrastFailures, [], 'Native control contrast below WCAG AA');
  assert.ok(metrics.documentWidth <= metrics.viewport + 2, 'Workspace visual overflow: ' + JSON.stringify(metrics));
  return metrics;
}
