import { test, expect } from '@playwright/test';
const card = page => page.locator('.item-card[data-item-id="MP-PRE-005"]');
let owner;
test.beforeEach(async ({ context }) => { owner = `synthetic-tests-${crypto.randomUUID()}`; await context.setExtraHTTPHeaders({ 'oai-authenticated-user-id': owner }); });
const plan = async page => (await (await page.request.get('/api/plan')).json()).plan;

test('task summary, editable results, reload, collapsed Details and keyboard work on desktop and mobile', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message));
  page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()); });
  await page.goto('/'); await expect(page).toHaveTitle(/8 West/);
  await expect(card(page)).toContainText('My test results'); await expect(card(page)).toContainText('Not tested');
  await expect(card(page).locator('.card-summary')).toContainText('Stop unexpected logouts');
  const before = await plan(page);
  await card(page).click();
  const details = page.locator('.task-details'), summary = details.locator(':scope > summary');
  await expect(details).not.toHaveAttribute('open');
  await expect(page.getByLabel('Test result', { exact: true })).toHaveValue('Not tested');
  await summary.focus(); await page.keyboard.press('Enter'); await expect(details).toHaveAttribute('open', '');
  await expect(details).toContainText('MP-PRE-005'); await expect(details).toContainText('Full task & original requirements');
  await summary.focus(); await page.keyboard.press('Space'); await expect(details).not.toHaveAttribute('open');
  await page.getByLabel('Test result', { exact: true }).selectOption('Pass'); await page.getByLabel('Test notes', { exact: true }).fill('Synthetic: stayed connected');
  await page.getByRole('button', { name: 'Save test results', exact: true }).click(); await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.reload(); await expect(card(page)).toContainText('Pass');
  const saved = await plan(page); expect(saved.overrides['MP-PRE-005'].myTests.history).toHaveLength(1); expect(saved.custom).toEqual(before.custom);
  await card(page).click(); await expect(page.getByLabel('Test notes', { exact: true })).toHaveValue('Synthetic: stayed connected');
  await page.getByLabel('Test result', { exact: true }).selectOption('Fail'); await page.getByLabel('Test notes', { exact: true }).fill('Synthetic: retest failed');
  await page.getByRole('button', { name: 'Save test results', exact: true }).click(); await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.setViewportSize({ width: 390, height: 844 }); await card(page).click();
  await expect(page.getByLabel('Test result', { exact: true })).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.locator('.task-details > summary').click(); await expect(page.locator('.test-history')).toContainText('Synthetic: stayed connected'); await expect(page.locator('.test-history')).toContainText('Synthetic: retest failed');
  await page.locator('.task-details > summary').click();
  await page.screenshot({ path: 'test-results/tracker-mobile.png' });
  await page.getByRole('button', { name: 'Close', exact: true }).click(); await page.setViewportSize({ width: 1536, height: 1024 });
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: 'test-results/tracker-desktop.png' });
  await page.getByRole('searchbox').first().fill('Synthetic: retest failed'); await expect(card(page)).toHaveCount(1);
  await page.getByRole('button', { name: 'List view' }).click(); await expect(page.getByRole('button', { name: /Edit my test results for Keep Westy connected/ })).toContainText('Fail');
  expect(errors).toEqual([]); await expect(page.locator('vite-error-overlay')).toHaveCount(0);
});

test('two browser edits retain both test histories after explicit conflict choice', async ({ page, browser }) => {
  const context = await browser.newContext({ extraHTTPHeaders: { 'oai-authenticated-user-id': owner } });
  try {
    const other = await context.newPage(); await page.goto('/'); await other.goto('/');
    await card(page).click(); await card(other).click();
    await page.getByLabel('Test result', { exact: true }).selectOption('Pass'); await page.getByLabel('Test notes', { exact: true }).fill('Synthetic browser A');
    await other.getByLabel('Test result', { exact: true }).selectOption('Fail'); await other.getByLabel('Test notes', { exact: true }).fill('Synthetic browser B');
    await page.getByRole('button', { name: 'Save test results', exact: true }).click(); await expect(page.getByRole('dialog')).toHaveCount(0);
    await other.getByRole('button', { name: 'Save test results', exact: true }).click();
    await expect(other.getByLabel('Keep override:MP-PRE-005:myTests', { exact: true })).toBeVisible();
    await other.getByLabel('Keep override:MP-PRE-005:myTests', { exact: true }).selectOption('current');
    await other.getByRole('button', { name: 'Save reviewed changes', exact: true }).click(); await expect(other.getByRole('dialog')).toHaveCount(0);
    const saved = await plan(other); expect(saved.overrides['MP-PRE-005'].myTests.status).toBe('Pass');
    expect(saved.overrides['MP-PRE-005'].myTests.history.map(entry => entry.notes).sort()).toEqual(['Synthetic browser A', 'Synthetic browser B']);
  } finally { await context.close(); }
});
