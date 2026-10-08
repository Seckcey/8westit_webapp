import { test, expect } from '@playwright/test';
import { emptyPlan, STORAGE_KEY } from '../../src/model.js';
import { seedItems } from '../../src/data/seed.js';

test('every original request opens and expands its full acceptance requirements', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.goto('/');
  for (const item of seedItems) {
    await page.getByRole('region', { name: 'Milepost backlog' }).getByRole('button', { name: `Open ${item.id}: ${item.title}` }).click();
    await expect(page.getByRole('dialog').getByRole('heading', { name: item.title, exact: true })).toBeVisible();
    await page.getByText('Original requirements & acceptance', { exact: true }).click();
    await expect(page.getByRole('dialog').getByText(item.requirements[0], { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
  }
  expect(errors).toEqual([]);
});

test('loads four real app lanes and immutable evidence without runtime errors', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()); });
  await page.goto('/');
  await expect(page).toHaveTitle('Suite backlog · 8 West IT 365');
  await expect(page.getByRole('heading', { name: 'Suite backlog', exact: true })).toBeVisible();
  await expect(page.locator('.lane')).toHaveCount(4);
  await expect(page.locator('.lane-items .item-card')).toHaveCount(13);
  await expect(page.getByRole('region', { name: 'Coastmark backlog' }).getByText('No items recorded.')).toBeVisible();
  await page.getByRole('button', { name: 'Acceptance record', exact: true }).click();
  await expect(page.getByText('Partial output; outcome unknown', { exact: true })).toBeVisible();
  await expect(page.getByText('Retired / STOPPED diagnostic handoff', { exact: true })).toBeVisible();
  await expect(page.getByText('False first connection, disabled tools, automatic disconnect', { exact: true })).toBeVisible();
  await expect(page.getByText(/Manual laptop Stop acceptance remains untested/)).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('filters, edits and restores source planning while evidence and reload persist', async ({ page }) => {
  await page.goto('/');
  await page.getByLabel('Search backlog').fill('Connection stability');
  await expect(page.locator('.lane-items .item-card')).toHaveCount(1);
  await page.getByRole('region', { name: 'Milepost backlog' }).getByRole('button', { name: 'Open MP-PRE-005: Connection stability' }).click();
  await page.getByRole('dialog').getByLabel('Owner', { exact: true }).fill('Frankie review');
  await page.getByLabel('Planning status', { exact: true }).selectOption('Complete (planning)');
  await page.getByLabel('Planning notes').fill('Review only; historical sampling stays unknown.');
  await page.getByRole('button', { name: 'Save planning changes' }).click();
  await expect(page.getByText('Planning saved in this browser. Source evidence is unchanged.')).toBeVisible();
  await page.reload();
  await page.getByLabel('Owner', { exact: true }).selectOption('Frankie review');
  await page.getByLabel('Status', { exact: true }).selectOption('Complete (planning)');
  await expect(page.locator('.lane-items .item-card')).toHaveCount(1);
  await expect(page.locator('.lane-items .item-card')).toContainText('Complete (planning)');
  await page.getByRole('button', { name: 'Acceptance record', exact: true }).click();
  await expect(page.locator('.tier-list > div').filter({ has: page.getByText('Laptop acceptance', { exact: true }) })).toContainText('Open');
  await page.keyboard.press('Escape');
  await page.getByRole('region', { name: 'Milepost backlog' }).getByRole('button', { name: 'Open MP-PRE-005: Connection stability' }).click();
  await expect(page.getByLabel('Planning status', { exact: true })).toHaveValue('Complete (planning)');
  await expect(page.getByLabel('Planning notes')).toHaveValue(/historical sampling stays unknown/);
  await expect(page.getByText('Partial output; outcome unknown', { exact: true })).toBeVisible();
  await expect(page.getByText('Companion stops repeatedly logging out', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Restore this item’s source planning' }).click();
  await page.getByRole('button', { name: 'Clear filters' }).click();
  await expect(page.locator('.lane-items .item-card')).toHaveCount(13);
});

test('creates a local Coastmark item with a real dependency and switches to list', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: 'Add item to Coastmark', exact: true }).click();
  await page.getByLabel('Title', { exact: true }).fill('Synthetic UI check');
  await page.getByLabel('Requested outcome').fill('Verify locally added planning is isolated.');
  await page.getByLabel('Planning status', { exact: true }).selectOption('Complete (planning)');
  await page.getByLabel(/MP-PRE-001 Employee portal accounts/).check();
  await page.getByRole('button', { name: 'Add local item', exact: true }).click();
  await expect(page.getByRole('region', { name: 'Coastmark backlog' }).getByText('Synthetic UI check')).toBeVisible();
  await page.reload();
  await page.getByRole('button', { name: 'Coastmark', exact: true }).click();
  await page.getByRole('button', { name: 'List view' }).click();
  await expect(page.locator('tbody tr')).toHaveCount(1);
  await page.getByRole('button', { name: /Synthetic UI check/ }).click();
  await expect(page.getByLabel('Planning status', { exact: true })).toHaveValue('Complete (planning)');
  await expect(page.getByLabel(/MP-PRE-001 Employee portal accounts/)).toBeChecked();
});

test('rejects evidence replacement and imports planning with export available', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: 'Export / Import', exact: true }).click();
  const invalid = { ...emptyPlan(), overrides: { 'MP-PRE-005': { outcome: 'Accepted' } } };
  await page.getByLabel('Planning JSON').setInputFiles({ name: 'bad.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(invalid)) });
  await expect(page.getByRole('alert')).toContainText('Source evidence cannot be imported');
  await expect(page.getByRole('button', { name: 'Replace local planning' })).toHaveCount(0);
  const valid = { ...emptyPlan(), overrides: { 'MP-PRE-001': { notes: '<img src=x onerror=alert(1)>', owner: 'Imported owner' } } };
  await page.getByLabel('Planning JSON').setInputFiles({ name: 'plan.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(valid)) });
  await page.getByRole('button', { name: 'Replace local planning' }).click();
  await expect(page.locator('.lane-items .item-card')).toHaveCount(13);
  await page.getByRole('button', { name: 'Export / Import', exact: true }).click();
  const downloaded = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Export planning JSON', exact: true }).click();
  expect((await downloaded).suggestedFilename()).toBe('it365-backlog-planning.json');
  await page.getByRole('button', { name: 'Close details' }).click();
  await page.getByRole('region', { name: 'Milepost backlog' }).getByRole('button', { name: 'Open MP-PRE-001: Employee portal accounts' }).click();
  await expect(page.getByLabel('Planning notes')).toHaveValue('<img src=x onerror=alert(1)>');
  await expect(page.locator('dialog img')).toHaveCount(0);
});

test('stale editor does not overwrite another tab', async ({ page, context }) => {
  await page.goto('/');
  const other = await context.newPage();
  await other.goto('/');
  for (const tab of [page, other]) await tab.getByRole('region', { name: 'Milepost backlog' }).getByRole('button', { name: 'Open MP-PRE-005: Connection stability' }).click();
  await page.getByLabel('Planning notes').fill('Saved in first tab');
  await page.getByRole('button', { name: 'Save planning changes' }).click();
  await other.getByLabel('Planning notes').fill('Stale change');
  await other.getByRole('button', { name: 'Save planning changes' }).click();
  await expect(other.getByRole('alert')).toContainText('changed in another tab');
  const raw = await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY);
  expect(JSON.parse(raw).overrides['MP-PRE-005'].notes).toBe('Saved in first tab');
});

test('mobile layout and keyboard dialog retain usable controls without horizontal page overflow', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  await page.getByRole('button', { name: 'New item', exact: true }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.getByLabel('Title', { exact: true }).fill('Mobile draft');
  await page.getByLabel('Requested outcome').fill('Only a disposable test.');
  await expect(page.getByRole('button', { name: 'Add local item' })).toBeInViewport();
  expect(await page.getByRole('dialog').evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true);
  await page.keyboard.press('Escape');
  await expect(page.getByRole('button', { name: 'New item', exact: true })).toBeFocused();
  await expect(page.locator('.lane-items .item-card')).toHaveCount(13);
});
