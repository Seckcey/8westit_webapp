/** Executed against the real pages in the gallery's isolated, synthetic copy. */
import assert from 'node:assert/strict';
export async function scriptRunBrowserContracts(page, { screen, state, role, status }) {
  if (['automation.php','computers.php','client.php'].includes(screen)) {
    if (role === 'tech') assert.equal(await page.locator('a[href^="script_run_new.php"], [data-sr-fleet], [data-sr-fleet-choice]').count(),0,'technician has no execution entry point');
    if (role === 'admin' && screen === 'computers.php' && state === 'default') assert.equal(await page.locator('[data-sr-fleet]').count(),1,'computer-selection entry point');
    return;
  }
  if (!['script_run_new.php','script_run.php','script_runs.php','script_run_output.php'].includes(screen)) return;
  if (role === 'tech') { assert.equal(status,403,'technician direct route refused'); return; }
  assert.equal(status,200,`${screen}/${state} renders`);
  assert.equal(await page.locator('h1').count(),1,'one shared page heading');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),false,'no page-wide overflow');
  if (screen === 'script_run_new.php' && state === 'choose-computers') {
    const choices = page.locator('[data-sr-choice] input[name="computers[]"]');
    assert.ok(await choices.count() > 2,'choice list is populated');
    await choices.first().focus(); await page.keyboard.press('Space');
    assert.equal(await choices.first().isChecked(),true,'keyboard selection');
    assert.equal(await page.locator('[data-sr-select-all]').evaluate(el=>el.indeterminate),true,'indeterminate matching selection');
    await page.locator('[data-sr-search]').fill('no-matching-computer');
    assert.equal(await choices.first().isChecked(),true,'hidden selection retained');
    assert.match(await page.locator('[data-sr-count]').textContent(),/1 selected/);
    await page.locator('[data-sr-search]').fill('');
    await page.locator('[data-sr-clear]').click();
    assert.equal(await choices.first().isChecked(),false,'clear selection');
    const refused = await page.request.post(new URL('script_run_new.php',page.url()).href,{form:{csrf:'wrong',action:'review',script:'3',client:'10','computers[]':'1'}});
    assert.equal(refused.status(),403,'preparation enforces CSRF');
  }
  if (screen === 'script_run_new.php' && state === 'review') {
    assert.equal(await page.locator('[data-sr-create]').count(),1,'review has final instruction');
    assert.match(await page.locator('.sr-page').textContent(),/Runs with administrator rights/);
    const form = await page.locator('[data-sr-create]').evaluate(el=>Object.fromEntries(new FormData(el)));
    assert.equal('script_body' in form,false,'body is never client authority');
    const url = new URL('api/script_runs.php',page.url()).href;
    const first=await page.request.post(url,{form,headers:{Accept:'application/json'}});
    const repeat=await page.request.post(url,{form,headers:{Accept:'application/json'}});
    assert.equal(first.status(),200);assert.equal(repeat.status(),200);
    assert.deepEqual(await first.json(),await repeat.json(),'double submit opens the same run');
  }
  if (screen === 'script_run.php' && state === 'latest-review') {
    assert.equal(await page.locator('.sr-compare .sr-details').count(),2,'latest review shows both frozen versions');
    assert.equal(await page.locator('[data-sr-create]').count(),1,'latest review requires an explicit new instruction');
    assert.match(await page.locator('.sr-page').textContent(),/Already-sent work keeps its original version/);
  }
  if (screen === 'script_run.php' && state !== 'latest-review') {
    const rows=page.locator('[data-sr-result]');const before=await rows.count();
    assert.equal(before,4,'every selected computer remains visible');
    await page.locator('[data-sr-result-filter]').selectOption('failed');
    assert.equal(await rows.filter({has:page.locator('.sr-succeeded')}).evaluateAll(els=>els.every(el=>el.hidden)),true,'failed filter excludes successes');
    assert.match(await page.locator('[data-sr-export]').textContent(),/matching/);
    await page.locator('[data-sr-result-filter]').selectOption('all');
    // An invalid response exercises the same failure path without polluting the gallery's
    // genuine HTTP-error inventory with an intentional synthetic 503.
    await page.route('**/api/script_runs.php?id=*',route=>route.fulfill({status:200,contentType:'application/json',body:'{"synthetic_refresh_outage":true}'}));
    await page.locator('[data-sr-refresh]').click();
    await page.waitForFunction(()=>document.querySelector('[data-sr-refresh-status]').textContent.includes('Could not refresh'));
    assert.equal(await rows.count(),before,'network error preserves last results');
    await page.unroute('**/api/script_runs.php?id=*');
    const output=page.locator('[data-sr-results] a').first();
    if(await output.count())await output.focus();
    await page.evaluate(()=>document.querySelector('[data-sr-refresh]').click());
    await page.waitForFunction(()=>document.querySelector('[data-sr-refresh-status]').textContent.includes('Results updated'));
    assert.equal(await rows.count(),before,'refresh does not duplicate rows');
    if(await output.count())assert.equal(await output.evaluate(el=>el===document.activeElement),true,'output link focus survives refresh');
    if(state==='paused')assert.equal(await page.locator('[data-sr-control="resume"]').isVisible(),true);
    if(state==='changed-version')assert.equal(await page.locator('[data-sr-latest]').isVisible(),true);
    if(state==='pilot-review')assert.equal(await page.locator('[data-sr-control="release"]').isVisible(),true);
  }
  if(screen==='script_run_output.php') {
    assert.equal(await page.evaluate(()=>window.scriptRunUnsafe),undefined,'output is plain escaped text');
    assert.match(await page.locator('[data-sr-output-text]').textContent(),/<script>/,'malicious-looking text is preserved');
  }
}
