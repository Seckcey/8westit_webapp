import { test, expect } from '@playwright/test';
import { emptyPlan, STORAGE_KEY } from '../../src/model.js';
import { seedItems, findings, checkpoint } from '../../src/data/seed.js';
import { titleFor } from '../../src/presentation.js';
const card = (page, id) => page.locator(`.item-card[data-item-id="${id}"]`);
const details = page => page.getByRole('dialog');
async function openEdit(page, id) { await card(page, id).click(); await details(page).getByRole('button', { name: 'Edit task', exact: true }).click(); }

test('all original requests have readable names, view-first details and intact full references', async ({ page }) => {
  const errors = []; page.on('pageerror', e => errors.push(e.message)); page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  await page.goto('/');
  await expect(page.locator('.item-card')).toHaveCount(13);
  await expect(page.locator('.board')).not.toContainText('MP-PRE-');
  for (const item of seedItems) {
    await card(page, item.id).click();
    await expect(details(page).getByRole('heading', { name: titleFor(item), exact: true })).toBeVisible();
    await expect(details(page).locator('input, select, textarea')).toHaveCount(0);
    await details(page).getByText('Original wording & reference details', { exact: true }).click();
    await expect(details(page).getByText(item.id, { exact: true })).toBeVisible();
    await expect(details(page).getByText(item.outcome, { exact: true })).toBeVisible();
    for (const requirement of item.requirements) await expect(details(page).getByText(requirement, { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(card(page, item.id)).toBeFocused();
  }
  expect(errors).toEqual([]);
});

test('overview counts tasks once and app views explain connected work and empty apps', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'All tasks', exact: true })).toBeVisible();
  await expect(page.locator('.lane')).toHaveCount(4);
  await expect(page.locator('.item-card')).toHaveCount(13);
  await page.getByRole('button', { name: '8 West ID', exact: true }).click();
  await expect(page.getByText('No tasks here yet', { exact: true })).toBeVisible();
  await expect(page.getByText('These are the same tasks shown under their main app, not extra work.')).toBeVisible();
  await expect(page.locator('.item-card')).toHaveCount(seedItems.filter(i => i.relatedApps.includes('id')).length);
  await page.getByRole('button', { name: 'Coastmark', exact: true }).click();
  await expect(page.locator('.item-card')).toHaveCount(0);
  await page.getByRole('button', { name: 'About this board', exact: true }).click();
  await expect(details(page).getByText(/both kinds of task/)).toBeVisible();
  await expect(details(page).getByText(/Signing in does not copy/)).toBeVisible();
});

test('old browser plans survive load, unrelated edit, reload and file round-trip without migrations', async ({ page }) => {
  const custom = { id: 'LOCAL-11111111-1111-4111-8111-111111111111', app: 'coastmark', title: 'Existing personal task', outcome: 'Keep my older plan', priority: 'P3', status: 'Blocked', owner: 'Frankie', next: 'Retain exact next wording', notes: 'Exact old notes', dependencies: ['MP-PRE-001'] };
  const old = { ...emptyPlan(), revision: 'old-revision', overrides: { 'MP-PRE-005': { status: 'Complete (planning)', owner: 'Older responsible person', next: 'My original next step', notes: '<img src=x onerror=alert(1)>', dependencies: [] } }, custom: [custom] };
  await page.goto('/'); await page.evaluate(({key,old}) => localStorage.setItem(key, JSON.stringify(old)), { key: STORAGE_KEY, old }); await page.reload();
  expect(JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY))).toEqual(old);
  await expect(card(page, custom.id)).toContainText('Added by you');
  await card(page, 'MP-PRE-005').click(); await expect(details(page).getByText('My original next step', { exact: true })).toBeVisible();
  await expect(details(page).locator('img')).toHaveCount(0); await page.keyboard.press('Escape');
  await openEdit(page, 'MP-PRE-003'); await details(page).getByLabel('Priority', { exact: true }).selectOption('P1'); await details(page).getByRole('button', { name: 'Save changes', exact: true }).click();
  await page.reload(); const after = JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY));
  expect(after.custom).toEqual(old.custom); expect(after.overrides['MP-PRE-005']).toEqual(old.overrides['MP-PRE-005']);
  await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  const downloading = page.waitForEvent('download'); await page.getByRole('button', { name: 'Download my plan', exact: true }).click();
  const download = await downloading; expect(download.suggestedFilename()).toBe('it365-backlog-planning.json');
  const stream = await download.createReadStream(); const chunks = []; for await (const chunk of stream) chunks.push(chunk); const exported = JSON.parse(Buffer.concat(chunks).toString()); expect(exported).toEqual(after);
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'old.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(old)) });
  await page.getByRole('button', { name: 'Replace my current plan', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  const restored = JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY)); expect(restored.custom).toEqual(old.custom); expect(restored.overrides).toEqual(old.overrides);
});

test('simple add, optional waiting-on chooser, edit, search and progress filters work', async ({ page }) => {
  await page.goto('/'); await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await page.getByRole('button', { name: 'Add task', exact: true }).click();
  await expect(details(page).locator('input[type=checkbox]:visible')).toHaveCount(0);
  await page.getByLabel('Task name', { exact: true }).fill('Review the next invoice'); await page.getByLabel('What should happen?').fill('Confirm the totals.');
  await page.getByText('Choose tasks to wait for', { exact: true }).click(); await page.getByLabel('Find a task', { exact: true }).fill('accounts');
  await page.getByRole('checkbox', { name: titleFor(seedItems[0]), exact: true }).check(); await page.getByRole('button', { name: 'Add task', exact: true }).last().click();
  await expect(page.locator('.item-card')).toHaveCount(1); await page.locator('.item-card').click();
  await expect(details(page).getByRole('button', { name: /Give employees their own accounts/ })).toBeVisible();
  await page.getByRole('button', { name: 'Edit task', exact: true }).click(); await details(page).getByLabel('Progress', { exact: true }).selectOption('Complete (planning)');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0); await page.reload();
  await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await page.getByLabel('Search tasks').fill('invoice');
  await page.getByText('Filter tasks', { exact: true }).click(); await page.getByLabel('Progress', { exact: true }).selectOption('Complete (planning)');
  await expect(page.locator('.item-card')).toHaveCount(1); await expect(page.locator('.item-card')).toContainText('Done in my plan');
  await page.getByRole('button', { name: 'List view' }).click(); await expect(page.locator('tbody tr')).toHaveCount(1);
});

test('plain test summaries preserve every original record and historical report', async ({ page }) => {
  await page.goto('/'); await expect(card(page, 'MP-PRE-005')).toContainText('Finish the 1.26.11 repair');
  await page.goto('/'); await page.getByRole('button', { name: 'Test results', exact: true }).click();
  await expect(details(page).getByText('Temporary-file cleanup worked', { exact: true })).toBeVisible();
  const current = details(page).getByRole('region', { name: 'Latest recorded update' });
  await expect(current).toContainText('Coordinator update · Oct 8, 2026');
  await expect(current).toContainText('1.26.10 installer delivery is complete');
  await expect(current).toContainText('Delivery does not confirm');
  await expect(current).toContainText('running server has not received that change');
  await expect(current).toContainText('Notepad result is uncertain');
  await expect(details(page).getByText('Notepad result is still uncertain', { exact: true })).toBeVisible();
  await expect(details(page).locator('.finding')).toHaveCount(findings.length);
  for (const finding of findings) { const article = details(page).locator('.finding').filter({ has: page.getByText(`${finding.id} · ${finding.test}`, { exact: true }) }); await article.getByText('Original test record', { exact: true }).click(); await expect(article.getByText(finding.result, { exact: true })).toBeVisible(); await expect(article.getByText(finding.meaning, { exact: true })).toBeVisible(); }
  await page.getByText(`Earlier progress report · ${checkpoint.label}`, { exact: true }).click(); await expect(details(page).getByText(checkpoint.summary, { exact: true })).toBeVisible();
  await page.getByText('Original documents & testing limits', { exact: true }).click(); await expect(details(page).getByText(/Manual laptop Stop acceptance remains untested/)).toBeVisible();
});

test('invalid imports and stale tabs preserve existing plans; cancel and reset are explicit', async ({ page, context }) => {
  await page.goto('/'); await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'bad.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ ...emptyPlan(), overrides: { 'MP-PRE-005': { outcome: 'Accepted' } } })) });
  await expect(page.getByRole('alert')).toContainText('Source evidence cannot be imported'); await page.keyboard.press('Escape');
  const other = await context.newPage(); await other.goto('/'); for (const tab of [page, other]) await openEdit(tab, 'MP-PRE-005');
  await page.getByLabel('Notes', { exact: true }).fill('Saved in first tab'); await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await other.getByLabel('Notes', { exact: true }).fill('Stale change'); await other.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(other.getByRole('alert')).toContainText('changed in another tab');
  expect(JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY)).overrides['MP-PRE-005'].notes).toBe('Saved in first tab');
  await card(page, 'MP-PRE-005').click(); await page.getByRole('button', { name: 'Edit task', exact: true }).click(); await page.getByLabel('Notes', { exact: true }).fill('Discard me'); await page.getByRole('button', { name: 'Cancel', exact: true }).click(); await expect(details(page).getByText('Saved in first tab', { exact: true })).toBeVisible();
  await details(page).getByText('Original wording & reference details', { exact: true }).click(); await page.getByRole('button', { name: 'Reset my edits to the starting plan' }).click(); await expect(details(page)).toHaveCount(0);
  expect(JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY)).overrides['MP-PRE-005']).toBeUndefined();
});

test('mobile and doubled text keep controls usable; keyboard stays inside the dialog and restores focus', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 }); await page.goto('/');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  await page.getByRole('button', { name: 'Add task', exact: true }).click();
  await expect(page.getByLabel('Task name', { exact: true })).toBeFocused();
  await page.getByLabel('Task name', { exact: true }).fill('Mobile task'); await page.getByLabel('What should happen?').fill('Check the layout.');
  await expect(details(page).getByRole('button', { name: 'Add task', exact: true })).toBeInViewport();
  for (let i = 0; i < 14; i++) { await page.keyboard.press('Tab'); expect(await page.evaluate(() => Boolean(document.activeElement?.closest('dialog')))).toBe(true); }
  expect(await details(page).evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true);
  await page.keyboard.press('Escape'); await expect(page.getByRole('button', { name: 'Add task', exact: true })).toBeFocused();
  await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  await card(page, 'MP-PRE-005').click(); expect(await details(page).evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true); await expect(details(page).getByRole('button', { name: 'Edit task', exact: true })).toBeVisible();
});
