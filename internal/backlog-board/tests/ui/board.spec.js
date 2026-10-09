import { test, expect } from '@playwright/test';
import { emptyPlan, STORAGE_KEY } from '../../src/model.js';
import { seedItems, findings, checkpoint } from '../../src/data/seed.js';
import { titleFor } from '../../src/presentation.js';
const card = (page, id) => page.locator(`.item-card[data-item-id="${id}"]`);
const details = page => page.getByRole('dialog');
let owner;
test.beforeEach(async ({ context }) => { owner = `synthetic-ui-${crypto.randomUUID()}`; await context.setExtraHTTPHeaders({ 'oai-authenticated-user-id': owner }); });
async function shared(page) { return (await (await page.request.get('/api/plan')).json()).plan; }
async function openEdit(page, id) { await card(page, id).click(); await details(page).getByRole('button', { name: 'Edit task', exact: true }).click(); }

test('All Apps can be added, reloaded, filtered in every view and reassigned', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message));
  await page.goto('/'); await expect(card(page, 'MP-PRE-005')).toBeVisible();
  await page.getByRole('button', { name: 'Add task', exact: true }).click();
  await page.getByLabel('Task name').fill('Suite-wide review');
  await page.getByLabel('What should happen?', { exact: true }).fill('Review every app together');
  await page.getByLabel('App', { exact: true }).selectOption({ label: 'All Apps' });
  await details(page).getByRole('button', { name: 'Add task', exact: true }).click();
  await expect(details(page)).toHaveCount(0);
  const task = (await shared(page)).custom.find(item => item.title === 'Suite-wide review');
  expect(task.app).toBe('all'); expect(task.scheduledDate).toBe('');
  await page.reload(); await expect(card(page, task.id)).toHaveCount(1);
  await expect(card(page, task.id)).toContainText('All Apps');
  await page.getByRole('button', { name: 'Calendar view' }).click();
  await expect(page.getByRole('region', { name: 'Unscheduled tasks' }).locator(`[data-item-id="${task.id}"]`)).toContainText('All Apps');
  await page.getByRole('button', { name: 'Board view' }).click();
  await openEdit(page, task.id); await expect(page.getByLabel('App', { exact: true })).toHaveValue('all');
  await page.getByLabel('Planned date').fill('2026-10-20');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  for (const app of ['Milepost', '8 West ID', 'Safeharbor', 'Coastmark']) {
    await page.getByRole('button', { name: app, exact: true }).click();
    await expect(page.getByRole('region', { name: `${app} tasks`, exact: true }).locator(`[data-item-id="${task.id}"]`)).toHaveCount(1);
    await expect(card(page, task.id)).toHaveCount(1);
    await page.getByRole('button', { name: 'List view' }).click();
    await expect(page.locator('tr').filter({ hasText: 'Suite-wide review' })).toContainText('All Apps');
    await page.getByRole('button', { name: 'Calendar view' }).click(); await page.getByLabel('Jump to month').fill('2026-10');
    await expect(page.getByRole('region', { name: 'Month agenda' }).locator(`[data-item-id="${task.id}"]`)).toHaveCount(1);
    await page.getByRole('button', { name: 'Board view' }).click();
  }
  await openEdit(page, task.id); await page.getByLabel('App', { exact: true }).selectOption('coastmark');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  await page.getByRole('button', { name: '8 West ID', exact: true }).click(); await expect(card(page, task.id)).toHaveCount(0);
  await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await openEdit(page, task.id);
  await expect(page.getByLabel('Planned date')).toHaveValue('2026-10-20');
  await page.getByLabel('App', { exact: true }).selectOption('all');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  await page.reload(); await expect(card(page, task.id)).toContainText('All Apps');
  expect((await shared(page)).custom).toHaveLength(1); expect(errors).toEqual([]);
});

test('calendar schedules, reschedules and clears shared tasks, with filters and mobile agenda', async ({ page }) => {
  await page.goto('/'); await openEdit(page, 'MP-PRE-005');
  await page.getByLabel('Planned date').fill('2026-10-12'); await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(details(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Calendar view' }).click(); await page.getByLabel('Jump to month').fill('2026-10');
  const agenda = page.getByRole('region', { name: 'Month agenda' });
  await expect(agenda).toContainText('Oct 12, 2026');
  await agenda.locator('[data-item-id="MP-PRE-005"]').click(); await page.getByRole('button', { name: 'Edit task', exact: true }).click();
  await page.getByLabel('Planned date').fill('2026-11-01'); await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(details(page)).toHaveCount(0); await page.getByRole('button', { name: 'Next month' }).click();
  await expect(agenda).toContainText('Nov 1, 2026');
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(agenda.locator('[data-item-id="MP-PRE-005"]')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: 'test-results/calendar-mobile.png', fullPage: true });
  await agenda.locator('[data-item-id="MP-PRE-005"]').click(); await page.getByRole('button', { name: 'Edit task', exact: true }).click();
  await page.getByRole('button', { name: 'Clear planned date' }).click(); await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(details(page)).toHaveCount(0); await expect(page.getByRole('region', { name: 'Unscheduled tasks' }).locator('[data-item-id="MP-PRE-005"]')).toBeVisible();
  expect((await shared(page)).overrides['MP-PRE-005'].scheduledDate).toBe('');
});

test('calendar reload and different device timezone keep the date and filters use same tasks', async ({ page, browser }) => {
  await page.goto('/'); await openEdit(page, 'MP-PRE-005'); await page.getByLabel('Planned date').fill('2026-10-12');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  const context = await browser.newContext({ timezoneId: 'Asia/Tokyo', extraHTTPHeaders: { 'oai-authenticated-user-id': owner } });
  try {
    const other = await context.newPage(); await other.goto('/'); await other.getByRole('button', { name: 'Calendar view' }).click(); await other.getByLabel('Jump to month').fill('2026-10');
    await expect(other.getByRole('region', { name: 'Month agenda' })).toContainText('Oct 12, 2026');
    await other.screenshot({ path: 'test-results/calendar-desktop.png', fullPage: true });
    await other.getByRole('searchbox').first().fill('no matching task ever');
    await expect(other.getByRole('region', { name: 'Month agenda' })).toContainText('No tasks scheduled');
    await expect(other.locator('.calendar-task')).toHaveCount(0);
  } finally { await context.close(); }
});

test('an account change cannot save an open draft into another account', async ({ page, context }) => {
  await page.goto('/'); await openEdit(page, 'MP-PRE-005'); await page.getByLabel('Notes', { exact: true }).fill('Original account draft');
  await context.setExtraHTTPHeaders({ 'oai-authenticated-user-id': `other-${owner}` });
  const refreshed = page.waitForResponse(response => response.url().endsWith('/api/plan') && response.request().method() === 'GET');
  await page.evaluate(() => window.dispatchEvent(new Event('focus'))); await refreshed;
  await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(details(page).getByRole('alert')).toContainText('account changed');
  expect((await shared(page)).overrides).toEqual({});
  await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Original account draft');
});

test('blocked browser storage does not prevent loading or saving the server-backed plan', async ({ page }) => {
  await page.addInitScript(() => { for (const name of ['localStorage','sessionStorage']) Object.defineProperty(window,name,{ get() { throw new DOMException('Storage disabled','SecurityError'); } }); });
  await page.goto('/'); await openEdit(page,'MP-PRE-005'); await page.getByLabel('Notes',{exact:true}).fill('Saved without browser storage');
  await page.getByRole('button',{name:'Save changes',exact:true}).click(); await expect(details(page)).toHaveCount(0);
  expect((await shared(page)).overrides['MP-PRE-005'].notes).toBe('Saved without browser storage');
  await page.reload(); await card(page,'MP-PRE-005').click(); await details(page).getByText('Details', { exact: true }).click(); await expect(details(page).getByText('Saved without browser storage',{exact:true})).toBeVisible();
});

test('separate browsers see saved tasks and the owner boundary remains private', async ({ page, browser }) => {
  const second = await browser.newContext({ extraHTTPHeaders: { 'oai-authenticated-user-id': owner } });
  const stranger = await browser.newContext({ extraHTTPHeaders: { 'oai-authenticated-user-id': `other-${owner}` } });
  try {
    await page.goto('/'); await page.getByRole('button', { name: 'Add task', exact: true }).click();
    await page.getByLabel('Task name', { exact: true }).fill('Across my devices'); await page.getByLabel('What should happen?').fill('Read from the second browser');
    await details(page).getByRole('button', { name: 'Add task', exact: true }).click(); await expect(details(page)).toHaveCount(0);
    const two = await second.newPage(); await two.goto('http://127.0.0.1:4173/');
    await expect(two.locator('.item-card').filter({ hasText: 'Across my devices' })).toHaveCount(1);
    const other = await stranger.newPage(); await other.goto('http://127.0.0.1:4173/');
    await expect(other.locator('.item-card')).toHaveCount(13); await expect(other.locator('.item-card').filter({ hasText: 'Across my devices' })).toHaveCount(0);
  } finally { await second.close(); await stranger.close(); }
});
test('lost save response survives reload and checking shows a newer head', async ({ page }) => {
  await page.goto('/'); await openEdit(page, 'MP-PRE-005'); await page.getByLabel('Notes', { exact: true }).fill('Saved despite dropped response');
  await page.route('**/api/plan', async route => { if (route.request().method() === 'POST') { await route.fetch(); await route.abort('failed'); } else await route.continue(); });
  await page.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(details(page).getByRole('alert')).toContainText('could not be confirmed'); await page.unroute('**/api/plan');
  const before = await shared(page);
  const later = { ...before, overrides: { ...before.overrides, 'MP-PRE-005': { ...before.overrides['MP-PRE-005'], owner: 'Newer browser owner' } } };
  const response = await page.request.post('/api/plan', { headers: { Origin: 'http://127.0.0.1:4173' }, data: { account: owner, operationId: crypto.randomUUID(), expectedRevision: before.revision, plan: later } }); expect(response.ok()).toBe(true);
  await page.reload(); await expect(page.getByRole('button', { name: 'Check this save' })).toBeEnabled();
  await page.getByRole('button', { name: 'Check this save' }).click(); await expect(page.getByText('The earlier save was confirmed. The latest shared plan is shown.')).toBeVisible();
  await card(page, 'MP-PRE-005').click(); await details(page).getByText('Details', { exact: true }).click(); await expect(details(page).getByText('Newer browser owner', { exact: true })).toBeVisible(); await expect(details(page).getByText('Saved despite dropped response', { exact: true })).toBeVisible();
  expect((await shared(page)).revision).not.toBe(before.revision);
});
test('duplicate imported task IDs offer keep both and remap incoming references', async ({ page }) => {
  const id = 'LOCAL-aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
  const item = { id, app: 'coastmark', title: 'Desktop task', outcome: 'Keep desktop work', status: 'Planned', priority: 'P2', owner: '', next: '', notes: '', dependencies: [] };
  const first = { ...emptyPlan(), custom: [item] };
  await page.goto('/'); await expect(card(page, 'MP-PRE-005')).toBeVisible();
  await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'first.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(first)) });
  await page.getByRole('button', { name: 'Merge into shared board' }).click(); await expect(details(page)).toHaveCount(0);
  const second = { ...emptyPlan(), custom: [{ ...item, title: 'Laptop task', outcome: 'Keep laptop work' }, { ...item, id: 'LOCAL-bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', title: 'Laptop follow-up', dependencies: [id] }] };
  await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'second.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(second)) });
  await page.getByRole('button', { name: 'Merge into shared board' }).click(); await expect(details(page).getByRole('alert')).toContainText('Choose what to keep');
  await page.getByLabel(`Keep custom:${id}`, { exact: true }).selectOption('both'); await page.getByRole('button', { name: 'Merge into shared board' }).click(); await expect(details(page)).toHaveCount(0);
  const plan = await shared(page), laptop = plan.custom.find(item => item.title === 'Laptop task');
  expect(plan.custom).toHaveLength(3); expect(laptop.id).not.toBe(id); expect(plan.custom.find(item => item.title === 'Laptop follow-up').dependencies).toEqual([laptop.id]);
  await page.reload(); await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await expect(page.locator('.item-card')).toHaveCount(3);
});

test('all original requests have readable names, view-first details and intact full references', async ({ page }) => {
  const errors = []; page.on('pageerror', e => errors.push(e.message)); page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  await page.goto('/');
  await expect(page.locator('.item-card')).toHaveCount(13);
  await expect(page.locator('.board')).not.toContainText('MP-PRE-');
  for (const item of seedItems) {
    await card(page, item.id).click();
    await expect(details(page).getByRole('heading', { name: titleFor(item), exact: true })).toBeVisible();
    await expect(details(page).getByLabel('Test result', { exact: true })).toHaveValue('Not tested');
    await expect(details(page).getByLabel('Test notes', { exact: true })).toHaveValue('');
    await details(page).getByText('Details', { exact: true }).click();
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
  await expect(details(page).getByText(/Older browser plans are kept separately/)).toBeVisible();
});

test('old browser plan is explicitly merged and remains untouched through edits and export', async ({ page }) => {
  const custom = { id: 'LOCAL-11111111-1111-4111-8111-111111111111', app: 'coastmark', title: 'Existing personal task', outcome: 'Keep my older plan', priority: 'P3', status: 'Blocked', owner: 'Frankie', next: 'Retain exact next wording', notes: 'Exact old notes', dependencies: ['MP-PRE-001'] };
  const old = { ...emptyPlan(), revision: 'old-revision', overrides: { 'MP-PRE-005': { status: 'Complete (planning)', owner: 'Older responsible person', next: 'My original next step', notes: '<img src=x onerror=alert(1)>', dependencies: [] } }, custom: [custom] };
  await page.goto('/'); await page.evaluate(({ key, old }) => localStorage.setItem(key, JSON.stringify(old)), { key: STORAGE_KEY, old }); await page.reload();
  await expect(card(page, custom.id)).toHaveCount(0);
  await page.getByRole('button', { name: 'Review older plan', exact: true }).click();
  await page.getByRole('button', { name: 'Review this browser’s old plan', exact: true }).click();
  await page.getByRole('button', { name: 'Merge into shared board' }).click(); await expect(details(page)).toHaveCount(0);
  expect(JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY))).toEqual(old);
  await expect(card(page, custom.id)).toContainText('My test results');
  await card(page, 'MP-PRE-005').click(); await details(page).getByText('Details', { exact: true }).click(); await expect(details(page).getByText('My original next step', { exact: true })).toBeVisible();
  await expect(details(page).locator('img')).toHaveCount(0); await page.keyboard.press('Escape');
  await openEdit(page, 'MP-PRE-003'); await details(page).getByLabel('Priority', { exact: true }).selectOption('P1'); await details(page).getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  await page.reload(); const after = await shared(page);
  expect(after.custom).toEqual(old.custom); expect(after.overrides['MP-PRE-005']).toEqual(old.overrides['MP-PRE-005']);
  await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  const downloading = page.waitForEvent('download'); await page.getByRole('button', { name: 'Download my plan', exact: true }).click();
  const download = await downloading; expect(download.suggestedFilename()).toBe('it365-backlog-planning.json');
  const stream = await download.createReadStream(); const chunks = []; for await (const chunk of stream) chunks.push(chunk); expect(JSON.parse(Buffer.concat(chunks).toString())).toEqual(after);
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'old.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(old)) });
  await expect(details(page).getByRole('alert')).toContainText('already merged');
  expect(JSON.parse(await page.evaluate(key => localStorage.getItem(key), STORAGE_KEY))).toEqual(old);
});

test('simple add, optional waiting-on chooser, edit, search and progress filters work', async ({ page }) => {
  await page.goto('/'); await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await page.getByRole('button', { name: 'Add task', exact: true }).click();
  await expect(details(page).locator('input[type=checkbox]:visible')).toHaveCount(0);
  await page.getByLabel('Task name', { exact: true }).fill('Review the next invoice'); await page.getByLabel('What should happen?').fill('Confirm the totals.');
  await page.getByText('Choose tasks to wait for', { exact: true }).click(); await page.getByLabel('Find a task', { exact: true }).fill('accounts');
  await page.getByRole('checkbox', { name: titleFor(seedItems[0]), exact: true }).check(); await page.getByRole('button', { name: 'Add task', exact: true }).last().click();
  await expect(page.locator('.item-card')).toHaveCount(1); await page.locator('.item-card').click();
  await details(page).getByText('Details', { exact: true }).click();
  await expect(details(page).getByRole('button', { name: /Give employees their own accounts/ })).toBeVisible();
  await page.getByRole('button', { name: 'Edit task', exact: true }).click(); await details(page).getByLabel('Progress', { exact: true }).selectOption('Complete (planning)');
  await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0); await page.reload();
  await page.getByRole('button', { name: 'Coastmark', exact: true }).click(); await page.getByLabel('Search tasks').fill('invoice');
  await page.getByText('Filter tasks', { exact: true }).click(); await page.getByLabel('Progress', { exact: true }).selectOption('Complete (planning)');
  await expect(page.locator('.item-card')).toHaveCount(1); await expect(page.locator('.item-card')).toContainText('Done in my plan');
  await page.getByRole('button', { name: 'List view' }).click(); await expect(page.locator('tbody tr')).toHaveCount(1);
});

test('plain test summaries preserve every original record and historical report', async ({ page }) => {
  await page.goto('/'); await card(page, 'MP-PRE-005').click(); await details(page).getByText('Details', { exact: true }).click(); await expect(details(page)).toContainText('Finish the 1.26.11 repair');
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

test('invalid imports and concurrent edits preserve data; conflicts, cancel and reset are explicit', async ({ page, context }) => {
  await page.goto('/'); await expect(card(page, 'MP-PRE-005')).toBeVisible(); await page.getByRole('button', { name: 'Save or load a file', exact: true }).click();
  await page.getByLabel('Choose a plan file').setInputFiles({ name: 'bad.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ ...emptyPlan(), overrides: { 'MP-PRE-005': { outcome: 'Accepted' } } })) });
  await expect(page.getByRole('alert')).toContainText('Source evidence cannot be imported'); await page.keyboard.press('Escape');
  const other = await context.newPage(); await other.goto('/'); for (const tab of [page, other]) await openEdit(tab, 'MP-PRE-005');
  await page.getByLabel('Notes', { exact: true }).fill('Saved in first tab'); await page.getByRole('button', { name: 'Save changes', exact: true }).click(); await expect(details(page)).toHaveCount(0);
  await other.getByLabel('Notes', { exact: true }).fill('Stale change'); await other.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(other.getByRole('heading', { name: 'The shared plan changed', exact: true })).toBeVisible();
  expect((await shared(page)).overrides['MP-PRE-005'].notes).toBe('Saved in first tab');
  await other.getByLabel('Keep override:MP-PRE-005:notes', { exact: true }).selectOption('current');
  await other.getByRole('button', { name: 'Save reviewed changes' }).click(); await expect(details(other)).toHaveCount(0);
  await page.getByRole('button', { name: 'Refresh shared plan' }).click(); await expect(page.getByRole('button', { name: 'Refresh shared plan' })).toBeEnabled();
  await card(page, 'MP-PRE-005').click(); await page.getByRole('button', { name: 'Edit task', exact: true }).click(); await page.getByLabel('Notes', { exact: true }).fill('Discard me'); await page.getByRole('button', { name: 'Cancel', exact: true }).click(); await details(page).getByText('Details', { exact: true }).click(); await expect(details(page).getByText('Saved in first tab', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Reset my edits to the starting plan' }).click(); await expect(details(page)).toHaveCount(0);
  expect((await shared(page)).overrides['MP-PRE-005']).toBeUndefined();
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
