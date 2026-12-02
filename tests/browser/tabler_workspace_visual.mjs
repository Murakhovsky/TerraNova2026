import assert from 'node:assert/strict';

// Visual adoption checks supplement existing functional/Axe gates, never replace them.
export async function selectWorkspaceTheme(page, theme) {
  const mobile = await page.evaluate(() => matchMedia('(max-width: 650px)').matches);
  const menu = page.locator('.cos-shell__menu');
  if (mobile) {
    await menu.click();
    await page.waitForFunction(() => document.querySelector('.cos-shell__sidebar').classList.contains('is-mobile-open'));
  }
  await page.locator('#cos-shell-theme').selectOption(theme);
  await page.waitForFunction(value => document.documentElement.dataset.cosTheme === value, theme);
  if (mobile) {
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('.cos-shell__sidebar').classList.contains('is-mobile-open'));
  }
  await page.locator('#cos-main-content').evaluate(el => el.focus({ preventScroll: true }));
}

export async function workspaceVisualMetrics(page, theme) {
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
    return {
      route: location.pathname, theme: document.documentElement.dataset.cosTheme,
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
  assert.ok(metrics.documentWidth <= metrics.viewport + 2, 'Workspace visual overflow: ' + JSON.stringify(metrics));
  return metrics;
}
