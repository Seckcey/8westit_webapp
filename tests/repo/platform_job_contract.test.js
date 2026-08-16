'use strict';

/**
 * macOS/Linux foundation guard: closed platform vocabulary plus fail-closed dispatch boundaries.
 * File-only and hermetic; the behavioral decisions are exercised by the PHP suites this guard pins.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT, changedFiles } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const CAP = readN('portal/lib/capabilities.php');
const JOBS = readN('portal/lib/jobs.php');
const POLL = readN('portal/public/api/jobs.php');
const REQUEUE = readN('portal/public/api/svc/job_requeue.php');
const HEARTBEAT = readN('portal/public/api/heartbeat.php');
const ENROLL = readN('portal/public/api/enroll.php');
const AGENT = readN('portal/public/agent.php');
const WORKSPACE = readN('portal/lib/agent_workspace.php');
const RENDER = readN('portal/lib/render.php');
const REMOTE = readN('portal/public/remote.php');
const STATUS = readN('portal/public/status.php');
const WORK_QUEUE = readN('portal/lib/work_queue.php');
const WORK_QUEUE_PAGE = readN('portal/public/work_queue.php');
const INDEX = readN('portal/public/index.php');
const CLIENT = readN('portal/public/client.php');
const RT = readN('realtime/backend/src/dispatch.js');

test('the closed contract covers every current jobs enum type and never defaults to Windows', () => {
  assert.match(CAP, /return \['windows', 'macos', 'linux', 'unknown'\];/,
    'platform vocabulary must remain closed and include explicit quarantine');
  assert.match(CAP, /return count\(\$families\) === 1 \? \$families\[0\] : 'unknown';/,
    'zero or ambiguous family matches must quarantine, never inherit Windows');
  assert.doesNotMatch(CAP, /return 'windows';\s*\/\/.*default/i,
    'the classifier must not carry a default-Windows escape hatch');

  const migration = readN('portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql');
  const match = migration.match(/job_type enum\(([^)]+)\)/i);
  assert.ok(match, 'current jobs enum must be readable');
  const enumTypes = [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
  const contract = CAP.slice(CAP.indexOf('function mp_job_requirements'), CAP.indexOf('function mp_agent_job_decision'));
  const mapped = [...contract.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((m) => m[1]);
  assert.deepStrictEqual(mapped, enumTypes, 'each current jobs enum type must have exactly one requirement');
  for (const type of enumTypes) {
    assert.match(contract, new RegExp(`'${type}'\\s*=> \\['platforms' => \\['windows'\\], 'capability' => '[a-z_]+'\\]`),
      `${type} must explicitly name Windows plus one registered capability`);
  }
});

test('mint and real-time delivery both revalidate the platform/capability snapshot under locks', () => {
  const mint = JOBS.slice(JOBS.indexOf('function mp_job_insert'), JOBS.indexOf('function mp_job_active_tenant_effect'));
  const mintAgent = mint.indexOf('FROM agents');
  const mintDecision = mint.indexOf('mp_agent_job_decision($agentRow, $jobType)');
  const insert = mint.indexOf("$sql = 'INSERT INTO jobs (");
  assert.ok(mintAgent >= 0 && mintDecision > mintAgent && insert > mintDecision,
    'mint must decide from the locked current agent before INSERT');

  const effect = JOBS.slice(JOBS.indexOf('function mp_job_active_tenant_effect'), JOBS.indexOf('function mp_job_demote_to_poll'));
  const jobLock = effect.indexOf("status = 'running' FOR UPDATE");
  const effectDecision = effect.indexOf('mp_agent_job_decision($agentRow');
  const refusal = effect.indexOf("status='expired'", effectDecision);
  const push = effect.indexOf('$result = $effect($pdo)');
  assert.ok(jobLock >= 0 && effectDecision > jobLock && refusal > effectDecision && push > refusal,
    'RT delivery must terminalize incompatibility before any external push');
  assert.match(effect, /throw new MpJobContractRefused/,
    'RT contract loss must be distinguishable from an ordinary delivery failure');
});

test('poll claim locks active tenant, authenticated agent, and eligible job before payload exposure', () => {
  const begin = POLL.indexOf('$pdo->beginTransaction()');
  const tenant = POLL.indexOf('SELECT status FROM tenants WHERE id=? FOR UPDATE');
  const agent = POLL.indexOf('AND auth_token_hash=? FOR UPDATE');
  const allowed = POLL.indexOf('mp_agent_allowed_job_types($claimAgent)');
  const quarantine = POLL.indexOf('job_type NOT IN (', allowed);
  const claim = POLL.indexOf('ORDER BY id ASC LIMIT 1 FOR UPDATE');
  const commit = POLL.indexOf('$pdo->commit()');
  const credential = POLL.indexOf('ld_cred_decrypt_for(');
  assert.ok(begin >= 0 && tenant > begin && agent > tenant && allowed > agent
    && quarantine > allowed && claim > quarantine && commit > claim && credential > commit,
  'claim order must be tenant -> current token/agent -> contract -> quarantine -> locked job -> commit -> credential');
  assert.match(POLL, /UPDATE jobs SET status="running"[\s\S]*WHERE id=\? AND status="queued"/,
    'the locked candidate still needs the queued-state compare-and-set');
});

test('requeue locks tenant first and either returns to poll or expires and closes governed work', () => {
  const tenant = REQUEUE.indexOf('SELECT status FROM tenants WHERE id=? FOR UPDATE');
  const target = REQUEUE.indexOf('FROM agents a JOIN jobs j');
  const decision = REQUEUE.indexOf('mp_agent_job_decision($row');
  const requeue = REQUEUE.indexOf("status='queued'", decision);
  const expire = REQUEUE.indexOf("status='expired'", requeue);
  const commit = REQUEUE.indexOf('$pdo->commit()', expire);
  const closeTool = REQUEUE.indexOf('tool_invocation_expire_for_job($pdo, $jobId)', commit);
  assert.ok(tenant >= 0 && target > tenant && decision > target && requeue > decision
    && expire > requeue && commit > expire && closeTool > commit,
  'requeue must commit its disposition before the exact governed-ledger close');
  assert.match(REQUEUE, /json_out\(\['ok' => true, 'requeued' => \$requeued, 'refused' => \$refused\]\)/);
  for (const disposition of ['resp.refused === true', 'resp.requeued === true', 'job requeue no longer applicable']) {
    assert.ok(RT.includes(disposition), `realtime backend must recognize ${disposition}`);
  }
});

test('enrollment and heartbeat cannot retain a prior installation execution surface accidentally', () => {
  assert.match(ENROLL, /agent_version=\?, capabilities_json=NULL, rustdesk_status_json=NULL,\s*client_id=COALESCE/,
    're-attachment must clear the prior binary capability set and remote-readiness generation');
  assert.match(HEARTBEAT, /isset\(\$in\['capabilities'\]\) && is_array\(\$in\['capabilities'\]\)/);
  assert.match(HEARTBEAT, /json_encode\(array_values\(\$capSet\)/,
    'an explicit empty list must encode to [] rather than mean absent');
  assert.doesNotMatch(HEARTBEAT, /if \(\$capSet !== \[\]\)/,
    'explicit [] must not preserve stale capabilities');
  assert.match(HEARTBEAT, /capabilities_json\s+= CASE WHEN \? <> \\'\\' THEN \? ELSE capabilities_json\s+END/,
    'an absent capabilities key must preserve storage for legacy agents');
});

test('macOS Remote In is readiness-gated while Linux keeps only explicit revocation and no job surface', () => {
  assert.match(AGENT, /\$agentPlatform = mp_agent_platform\(\$agent\);/);
  assert.match(AGENT, /if \(\$isRestrictedPlatform\) \$WS_TAB_ALLOW = \['overview', 'timeline'\];/);
  assert.match(AGENT, /\$restrictedActions = \['update_agent', 'archive'\];/,
    'restricted POSTs start with only platform-neutral metadata and archive');
  assert.match(AGENT, /if \(\$agentPlatform === 'linux'\) \$restrictedActions\[\] = 'reset_token';/,
    'only Linux adds its durable local-block token revocation action');
  assert.match(AGENT, /\$canWake = mp_agent_job_decision\(\$agent, 'wol_send'\)\['ok'\];/,
    'Wake presentation must use the same job contract');
  assert.match(AGENT, /\$remoteDecision = mp_remote_access_decision\(\$agent, \$remoteReceipt, \$online\)/,
    'the device page must use central readiness plus the latest receipt');
  assert.match(AGENT, /if \(!empty\(\$remoteDecision\['launch_allowed'\]\)\)/,
    'the device-page Remote In link must render only from the central launch verdict');
  assert.match(AGENT, /if \(\$isWindows && \$isAdmin && \$agent\['rustdesk_id'\]/,
    'job-backed RustDesk repair controls remain Windows-only');
  assert.match(AGENT, /\$isWindows \? \$patch : null/);
  assert.match(AGENT, /\$isWindows \? array_map\('mp_event_from_job', \$jobRows\) : \[\]/,
    'restricted summaries must not link to hidden Software or Console tabs');
  assert.match(AGENT, /<summary>Reset agent token<\/summary>/,
    'credential reset remains available for supported Windows and Linux recovery flows');
  assert.match(AGENT, /if \(\$agentPlatform === 'windows' \|\| \$agentPlatform === 'linux'\):/,
    'Mac and unknown platforms must not render the token reset control');

  assert.ok(WORKSPACE.includes("$windowsSurface = !empty($ctx['windowsSurface']);"));
  assert.doesNotMatch(WORKSPACE, /\$isMac|\['isMac'\]/,
    'workspace presentation must use the same closed Windows-surface flag');
  assert.match(WORKSPACE, /if \(\$windowsSurface\): \/\/ Windows-only panels/);

  assert.match(RENDER, /mp_remote_access_decision\(\$agent, \$receipt, \$online\)/,
    'shared dashboard/client/work-queue actions must use the central remote decision');
  assert.match(RENDER, /if \(!empty\(\$remote\['launch_allowed'\]\)\)/,
    'the shared action renderer must never infer launchability from platform + ID');
  assert.match(REMOTE, /tenant_prepare\([\s\S]*FROM agents a JOIN clients c[\s\S]*a\.is_archived = 0[\s\S]*a\.tenant_id = \?/,
    'direct remote.php access must resolve a current tenant-owned non-archived row');
  assert.match(REMOTE, /mp_remote_access_decision\(\$agent, \$receipt, agent_is_online\(\$agent\)\)/,
    'direct remote.php POST and GET paths must recompute central readiness');
  assert.match(STATUS, /'can_remote'=> !empty\(\$remote\['launch_allowed'\]\)/,
    'live dashboard repaint must expose only the central launch verdict');
  assert.match(WORK_QUEUE, /a\.hostname, a\.display_name, a\.os_name, a\.rustdesk_id/,
    'work-queue rows must carry the platform field used by the shared action renderer');
  for (const [name, source] of [['dashboard', INDEX], ['client dashboard', CLIENT], ['work queue', WORK_QUEUE_PAGE]]) {
    assert.match(source, /mp_remote_latest_receipts\(/, `${name} must batch-load tenant-scoped verification receipts`);
    assert.match(source, /_remote_receipt/, `${name} must attach the receipt consumed by the shared renderer`);
  }
});

test('the historical foundation guard becomes an exact Mac M1 allowlist without opening Windows, DB, or SNMP scope', () => {
  const changed = changedFiles();
  if (changed === null || !changed.includes('tests/repo/platform_job_contract.test.js')) return;
  const m1Marker = changed.includes('tests/repo/macos_remote_m1.test.js');
  const allowedMacM1 = new Set([
    'agent-mac/README.md',
    'agent-mac/agent_test.go',
    'agent-mac/build.sh',
    'agent-mac/com.8westit.agent.plist',
    'agent-mac/config.go',
    'agent-mac/go.mod',
    'agent-mac/install.sh',
    'agent-mac/instance_lock.go',
    'agent-mac/instance_lock_darwin.go',
    'agent-mac/instance_lock_other.go',
    'agent-mac/main.go',
    'agent-mac/portal.go',
    'agent-mac/remote_readiness.go',
    'agent-mac/rustdesk.go',
    'agent-mac/rustdesk_runtime_test.go',
    'agent-mac/safeio.go',
    'agent-mac/safeio_darwin.go',
    'agent-mac/safeio_other.go',
    'agent-mac/uninstall.sh',
  ]);
  const forbidden = changed.filter((file) => file.startsWith('agent/')
    || (file.startsWith('agent-mac/') && (!m1Marker || !allowedMacM1.has(file)))
    || file.startsWith('portal/db/') || /(^|\/)snmp/i.test(file));
  assert.deepStrictEqual(forbidden, [], m1Marker
    ? 'Mac M1 must stay inside its exact agent allowlist and avoid Windows, schema, and SNMP implementation:\n  '
        + forbidden.join('\n  ')
    : 'foundation PR must stay portal/realtime-only:\n  ' + forbidden.join('\n  '));
});
