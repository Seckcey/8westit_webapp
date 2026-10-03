/**
 * Hermetic browser regression coverage for alert-linked Westy troubleshooting.
 *
 * Renders the ACTUAL westy_diag.php in a private PHP fixture tree, then serves
 * that markup and the real diagnostic JavaScript/CSS to Playwright. Only the
 * PHP shell dependencies and API responses are fixtures. This test does not
 * read application config, contact a provider, run commands, or use production.
 * Tenant/storage denial coverage remains in westy_workflow_test.php.
 *
 * NODE_PATH=<existing modules> MP_REQUIRE_PLAYWRIGHT=1 node portal/tests/westy_workflow_browser_test.mjs
 * Optional: MP_PHP_BINARY and MP_WESTY_WORKFLOW_SCREENSHOT_DIR.
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdir, mkdtemp, readFile, realpath, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1') throw error;
  console.log('SKIP  Playwright is not installed; set MP_REQUIRE_PLAYWRIGHT=1 to require browser coverage.');
  process.exit(0);
}

const PORTAL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUBLIC = path.join(PORTAL, 'public');
const PHP = process.env.MP_PHP_BINARY || 'php';
const SCREENSHOTS = process.env.MP_WESTY_WORKFLOW_SCREENSHOT_DIR
  ? path.resolve(process.env.MP_WESTY_WORKFLOW_SCREENSHOT_DIR)
  : path.join(os.tmpdir(), 'milepost-westy-workflow-browser');
const tempParent = await realpath(os.tmpdir());
const fixtureRoot = await mkdtemp(path.join(tempParent, 'mp-westy-workflow-browser-'));
const errors = [];
const unexpectedRequests = [];
const checks = [];
let browser;

function check(name, condition, detail = '') {
  assert.ok(condition, name + (detail ? `: ${detail}` : ''));
  checks.push(name);
  console.log(`PASS  ${name}`);
}

const phpShell = `<?php
declare(strict_types=1);
define('MP_ASSET_VER', 'fixture');
class WorkflowFixturePdo extends PDO { public function __construct() {} }
class WorkflowFixtureStatement extends PDOStatement {
    public function __construct() {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return [
            ['id'=>71,'hostname'=>'CLIENT-PC-01','display_name'=>'Front desk computer','client_name'=>'Demo MSP client','os_name'=>'Windows 11','capabilities_json'=>'{}','_fixture_online'=>true],
            ['id'=>72,'hostname'=>'CLIENT-PC-02','display_name'=>'Offline computer','client_name'=>'Demo MSP client','os_name'=>'Windows 11','capabilities_json'=>'{}','_fixture_online'=>false],
        ];
    }
    public function fetchColumn(int $column = 0): mixed { return 101; }
}
function enforce_https(): void {}
function require_login(): array { return ['id'=>9,'role'=>($_GET['fixture_role'] ?? 'tech'),'westy_permission'=>'yolo']; }
function db(): PDO { return new WorkflowFixturePdo; }
function tenant_require(): int { return 7; }
function tenant_prepare(PDO $pdo, string $sql): PDOStatement { return new WorkflowFixtureStatement; }
function mp_agent_supports_capability(array $agent, string $capability): bool { return true; }
function agent_is_online(array $agent): bool { return $agent['_fixture_online']; }
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string { return 'browser-fixture-csrf'; }
function westy_workflow_uuid_valid(string $id): bool { return true; }
function westy_workflow_available(PDO $pdo): bool { return true; }
function westy_queue_item_for_session(PDO $pdo,int $sid): ?array { return isset($_GET['fixture_queue']) ? ['queue_id'=>'11111111-1111-4111-8111-111111111111'] : null; }
function westy_workflow_config(): array { return []; }
function westy_workflow_managed_admitted(PDO $pdo,array $alert): bool { return false; }
function westy_workflow_readiness(array $a,array $c,bool $s,bool $managedAdmitted=false): array { return ($_GET['fixture_enabled'] ?? '1')==='1'?[]:['client_not_enabled']; }
function westy_queue_reason(string $r): string { return 'This client is not in the approved Westy scope.'; }
function westy_workflow_allowed(array $alert,?PDO $pdo=null): bool { return ($_GET['fixture_enabled'] ?? '1') === '1'; }
function westy_workflow_for_session(PDO $pdo, int $session): ?array { return ['id'=>'fixture-workflow']; }
function westy_workflow_alert(PDO $pdo, int $alert): ?array {
    return $alert === 42 ? ['agent_id'=>71,'message'=>'Storage usage is above the warning threshold.'] : null;
}
function layout_header(string $title, array $user): void {
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).' - Milepost</title><link rel="stylesheet" href="assets/w365/w365.css"><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/experience.css"></head><body><main class="container">';
}
function layout_footer(): void { echo '</main></body></html>'; }
`;

function probe(classification = 'read_only') {
  const script = classification === 'read_only'
    ? "Get-Service -Name Spooler | Select-Object Name,Status # <img src=x onerror=alert(1)>"
    : "Restart-Service -Name Spooler\n# " + 'Exact approved command text '.repeat(20);
  return { probe_id: 501, seq: 1, hypothesis: 'Investigate the stalled print service.',
    explanation: 'Restarting the print service briefly pauses printing. A technician can restart it again or stop it if recovery fails.',
    script, script_sha256: createHash('sha256').update(script).digest('hex'), class: classification };
}

function snapshot(overrides = {}) {
  return {
    ok: true, session_id: 101, status: 'awaiting_approval', permission: 'yolo',
    agent: { id: 71, name: 'Front desk computer' }, probes: [], pending: probe(),
    report: null, followups: [], followups_left: 3,
    workflow: {
      state: 'working', handoff_pending: false, needs_operator: false,
      approval_policy: 'Only reviewed checks run automatically. Every other command needs approval.',
      ticket_url: 'https://safeharbor.8westit.com/ticket.php?id=301',
    },
    ...overrides,
  };
}

const mime = { '.css':'text/css; charset=utf-8', '.js':'text/javascript; charset=utf-8',
  '.png':'image/png', '.svg':'image/svg+xml', '.woff2':'font/woff2' };

function renderPage(query) {
  const rendered = spawnSync(PHP, [path.join(fixtureRoot, 'render.php'), query], {
    encoding: 'utf8', cwd: fixtureRoot, timeout: 15000,
    env: { ...process.env, MP_BROWSER_FIXTURE: '1' },
  });
  if (rendered.error) throw rendered.error;
  assert.equal(rendered.status, 0, `Fixture PHP failed: ${rendered.stderr || rendered.stdout}`);
  assert.equal(rendered.stderr, '', 'The actual page must render without PHP warnings.');
  assert.ok(!/Fatal error|Warning:|Deprecated:/.test(rendered.stdout), rendered.stdout);
  return rendered.stdout;
}

async function newFixture({ width = 1440, query = 'alert_id=42', initial = snapshot(), afterApprove = snapshot({status:'active',pending:null}), refusedPoll = false } = {}) {
  const context = await browser.newContext({ viewport: { width, height: 900 } });
  const page = await context.newPage();
  await page.clock.install();
  const requests = [];
  let current = initial;
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => {
    if (message.type() !== 'error') return;
    // A deliberately refused API response is a tested HTTP error, not a JS defect.
    if (refusedPoll && message.text().includes('404 (Not Found)')
      && message.location().url.endsWith('/api/assistant_diag.php')) return;
    errors.push(message.text());
  });
  const html = renderPage(query);
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin !== 'http://milepost.fixture') {
      unexpectedRequests.push(`${request.method()} ${url.origin}${url.pathname}`);
      return route.fulfill({status:404,body:''});
    }
    if (url.pathname === '/westy_diag.php' && request.method() === 'GET') {
      return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
    }
    if (url.pathname === '/api/assistant_diag.php' && request.method() === 'POST') {
      const body = new URLSearchParams(request.postData() || '');
      requests.push(Object.fromEntries(body));
      const action = body.get('action');
      if (refusedPoll && action === 'poll') {
        return route.fulfill({status:404,contentType:'application/json',body:JSON.stringify({ok:false,error:'Session not found.'})});
      }
      if (action === 'approve') current = afterApprove;
      if (!['start','poll','snapshot','approve','deny','abort','followup'].includes(action)) unexpectedRequests.push(action);
      return route.fulfill({contentType:'application/json',body:JSON.stringify(current)});
    }
    if (url.pathname.startsWith('/assets/') && request.method() === 'GET') {
      const file = path.resolve(PUBLIC, decodeURIComponent(url.pathname).replace(/^\/+/, ''));
      if (file.startsWith(PUBLIC + path.sep)) {
        try { return route.fulfill({contentType:mime[path.extname(file)] || 'application/octet-stream',body:await readFile(file)}); }
        catch { /* Missing source assets are reported as unexpected, not silently ignored. */ }
      }
    }
    unexpectedRequests.push(`${request.method()} ${url.pathname}`);
    return route.fulfill({status:404,body:''});
  });
  await page.goto(`http://milepost.fixture/westy_diag.php?${query}`);
  return { context, page, requests, setSnapshot: value => { current = value; } };
}

async function nextPoll(fixture) {
  const before = fixture.requests.filter(request => request.action === 'poll').length;
  await fixture.page.clock.runFor(2600);
  await fixture.page.waitForFunction(() => document.querySelector('#wd-session-card')?.hidden === false);
  assert.ok(fixture.requests.filter(request => request.action === 'poll').length > before, 'The workflow must continue polling.');
}

try {
  await mkdir(path.join(fixtureRoot,'portal','lib'),{recursive:true});
  await mkdir(path.join(fixtureRoot,'portal','public'),{recursive:true});
  await mkdir(SCREENSHOTS,{recursive:true});
  await writeFile(path.join(fixtureRoot,'portal','lib','render.php'),phpShell);
  await writeFile(path.join(fixtureRoot,'portal','lib','tenancy.php'),'<?php');
  await writeFile(path.join(fixtureRoot,'portal','lib','westy_workflow.php'),'<?php');
  await writeFile(path.join(fixtureRoot,'portal','lib','westy_alert_queue.php'),'<?php');
  await writeFile(path.join(fixtureRoot,'portal','public','westy_diag.php'),await readFile(path.join(PUBLIC,'westy_diag.php')));
  await writeFile(path.join(fixtureRoot,'render.php'),"<?php parse_str($argv[1] ?? '', $_GET); $_SERVER['REQUEST_METHOD']='GET'; $_SESSION=[]; require __DIR__.'/portal/public/westy_diag.php';");

  const denied = renderPage('fixture_role=viewer&alert_id=42');
  check('the actual page refuses customer roles before rendering controls',denied.includes('only to authorized support staff')&&!denied.includes('wd-start-form'));
  const unknownAlert = renderPage('alert_id=99');
  check('an unavailable alert does not render a device or troubleshooting controls',unknownAlert==='Alert not found.');

  browser = await chromium.launch({headless:true});
  const disabled = await newFixture({query:'alert_id=42&fixture_enabled=0'});
  await disabled.page.getByText(/This client is not in the approved Westy scope\./).waitFor();
  check('a disabled client integration cannot start a workflow',await disabled.page.locator('#wd-start').isDisabled()&&disabled.requests.length===0);
  check('a disabled client integration offers standalone diagnostics',await disabled.page.getByRole('link',{name:'Open standalone diagnostics'}).getAttribute('href')==='westy_diag.php?agent_id=71');
  await disabled.context.close();
  const start = await newFixture();
  check('the actual alert page selects the alerting computer',await start.page.locator('#wd-agent').inputValue()==='71');
  check('the actual alert page prefills the problem',/Storage usage/.test(await start.page.locator('#wd-problem').inputValue()));
  check('offline computers stay unavailable',await start.page.locator('#wd-agent option[value="72"]').getAttribute('disabled')!==null,
    await start.page.locator('#wd-agent option[value="72"]').evaluate(option=>option.outerHTML));
  check('no diagnostic starts on page load',start.requests.length===0);
  await start.page.getByRole('button',{name:'Ask Westy to troubleshoot this alert',exact:true}).click();
  await start.page.getByRole('heading',{name:'Westy wants your approval for this check',exact:true}).waitFor();
  const started = start.requests.find(request=>request.action==='start');
  check('start binds the visible alert, computer and CSRF token',started?.alert_id==='42'&&started.agent_id==='71'&&started.csrf==='browser-fixture-csrf');
  check('the report URL resumes the same server session',new URL(start.page.url()).searchParams.get('session')==='101');
  check('the read-only approval label does not call the check a device change',!(await start.page.locator('#wd-approval').innerText()).includes('CHANGES this device'));
  check('approval shows the proposed impact and recovery explanation', (await start.page.locator('#wd-approval').innerText()).includes(probe().explanation));
  check('the exact probe renders as text and cannot inject markup',await start.page.locator('#wd-approval code').textContent()===probe().script&&await start.page.locator('#wd-approval img').count()===0);
  check('the workflow shows its Safeharbor ticket',await start.page.getByRole('link',{name:'Open Safeharbor ticket'}).getAttribute('href')==='https://safeharbor.8westit.com/ticket.php?id=301');
  check('workflow mode removes the misleading account permission picker', await start.page.locator('#wd-level').count() === 0);
  check('workflow mode hides the account YOLO risk banner',!(await start.page.locator('#wd-yolo-banner').isVisible()));

  start.page.once('dialog',dialog=>dialog.dismiss());
  await start.page.getByRole('button',{name:'Approve and run',exact:true}).click();
  check('cancelling the exact-command confirmation sends no approval',!start.requests.some(request=>request.action==='approve'));
  start.page.once('dialog',dialog=>dialog.accept());
  await start.page.getByRole('button',{name:'Approve and run',exact:true}).click();
  await start.page.locator('#wd-approval').getByRole('button',{name:'Approve and run'}).waitFor({state:'hidden'});
  const approval = start.requests.find(request=>request.action==='approve');
  check('approval carries the displayed command hash and exact probe/session',approval?.script_sha256===probe().script_sha256&&approval.probe_id==='501'&&approval.session_id==='101');
  check('approval is sent only once',start.requests.filter(request=>request.action==='approve').length===1);
  await start.context.close();

  for (const width of [1440,390]) {
    const dangerous = await newFixture({width,query:'session=101',initial:snapshot({pending:probe('mutating')})});
    await dangerous.page.getByRole('heading',{name:'Westy wants to run a script that CHANGES this device',exact:true}).waitFor();
    check(`dangerous approval is explicit at ${width}px`,await dangerous.page.getByRole('button',{name:'Approve and run'}).isVisible());
    const layout = await dangerous.page.evaluate(()=>({width:innerWidth,scrollWidth:document.documentElement.scrollWidth}));
    check(`the workflow page has no horizontal overflow at ${width}px`,layout.scrollWidth<=layout.width+1,JSON.stringify(layout));
    await dangerous.page.screenshot({path:path.join(SCREENSHOTS,`westy-workflow-approval-${width}.png`),fullPage:true});
    const human = snapshot({workflow:{...snapshot().workflow,state:'human_owned'},pending:probe('mutating')});
    dangerous.setSnapshot(human);
    await nextPoll(dangerous);
    await dangerous.page.getByText(/^A technician took over this ticket\./).waitFor();
    check(`human takeover removes every approval control at ${width}px`,await dangerous.page.locator('#wd-approval button').count()===0);
    check(`human takeover never sends an automatic command at ${width}px`,dangerous.requests.every(request=>request.action==='poll'));
    await dangerous.context.close();
  }

  const done = await newFixture({query:'session=101',initial:snapshot({status:'done',pending:null,report:'The approved repair finished. Fresh monitoring is still required.'})});
  await done.page.getByText('Report ready. Waiting for fresh monitoring to verify recovery.',{exact:true}).waitFor();
  check('diagnostic completion is labelled report ready',await done.page.locator('#wd-status').textContent()==='report ready');
  check('a report alone does not claim the ticket is resolved',!(await done.page.locator('#wd-workflow-status').innerText()).includes('closed the ticket'));
  await nextPoll(done);
  check('a completed diagnostic keeps polling its unfinished workflow',done.requests.filter(request=>request.action==='poll').length>=2);
  done.setSnapshot(snapshot({status:'done',pending:null,report:'Recovery verified.',workflow:{...snapshot().workflow,state:'resolved'}}));
  await nextPoll(done);
  await done.page.getByText('Monitoring verified recovery and Safeharbor closed the ticket. Review approved time and billing in Coastmark.',{exact:true}).waitFor();
  const resolvedPolls = done.requests.length;
  await done.page.clock.runFor(8000);
  check('polling stops after verified workflow resolution',done.requests.length===resolvedPolls);
  await done.page.screenshot({path:path.join(SCREENSHOTS,'westy-workflow-recovery-1440.png'),fullPage:true});
  await done.context.close();

  const blocked = await newFixture({query:'session=101',initial:snapshot({workflow:{...snapshot().workflow,needs_operator:true,ticket_url:'https://safeharbor.8westit.com.evil.example/ticket.php?id=301'}})});
  await blocked.page.getByText('The ticket handoff needs an administrator. No new command will run until it is reconciled.',{exact:true}).waitFor();
  check('a reconciliation hold removes approval controls',await blocked.page.locator('#wd-approval button').count()===0);
  check('an untrusted ticket URL is never offered as navigation',await blocked.page.getByRole('link',{name:'Open Safeharbor ticket'}).count()===0);
  await blocked.context.close();

  const saved = await newFixture({query:'session=101&fixture_queue=1',initial:snapshot({read_only:true,status:'done',pending:null,report:'Saved queue evidence'})});
  await saved.page.getByText('Saved queue evidence',{exact:true}).waitFor();
  check('queue evidence uses read-only snapshot requests',saved.requests.length>0&&saved.requests.every(r=>r.action==='snapshot'));
  check('queue evidence hides command and abort controls',!(await saved.page.locator('#wd-abort').isVisible())&&await saved.page.locator('#wd-approval button').count()===0);
  await saved.context.close();
  const refused = await newFixture({query:'session=101',refusedPoll:true});
  await refused.page.getByText('Session not found.',{exact:true}).waitFor();
  const refusedCount = refused.requests.length;
  await refused.page.clock.runFor(8000);
  check('a refused session stops polling and exposes no approval',refused.requests.length===refusedCount&&await refused.page.locator('#wd-approval button').count()===0);
  await refused.context.close();
  check('no request escaped the isolated fixture origin',unexpectedRequests.length===0,JSON.stringify(unexpectedRequests));
  check('the real diagnostic script had no unexpected browser errors',errors.length===0,JSON.stringify(errors));
  console.log(`Westy workflow browser: ${checks.length} passed. Screenshots: ${SCREENSHOTS}`);
} finally {
  if (browser) await browser.close();
  const resolved = await realpath(fixtureRoot);
  if (path.dirname(resolved)!==tempParent||!path.basename(resolved).startsWith('mp-westy-workflow-browser-')) {
    throw new Error('Refusing to clean an unexpected fixture directory.');
  }
  await rm(resolved,{recursive:true,force:true});
}
