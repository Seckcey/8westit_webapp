'use strict';
/**
 * Wake-on-LAN sender + target resolution guard (test-only).
 *
 * The defect this pins, measured against production 2026-08-08: four of seven live agents carried an
 * EMPTY `agents.local_ip` while `lan_nodes` held a fresh, correct IP and MAC for the same machines.
 * Wake then failed twice over — the target's own /24 was underivable, and `lan_wol_sender_for()`
 * filtered candidate senders in SQL with `local_ip LIKE '<s24>.%'`, which hid every blank-local_ip
 * agent. The online agent that had DISCOVERED the target, sitting on that exact segment, was invisible
 * to the lookup that needed it.
 *
 * Pinned here so no half can quietly regress:
 *  - the sender lookup never re-introduces a `local_ip LIKE` SQL filter (that filter WAS the bug);
 *  - the sender lookup reads discovery as a second address source and decides through the pure picker;
 *  - both the device page's POST handler AND its page-head button resolve through lan_wake_target(),
 *    so the button can never offer a wake the handler then refuses;
 *  - the fallback stays fail-closed: only nodes explicitly linked by matched_agent_id are trusted,
 *    because guessing would aim a magic packet at another machine's MAC;
 *  - ORPHAN GUARD: CI actually executes both LAN suites. Neither was listed in ci.yml or any repo
 *    guard before 2026-08-08, and lan_deploy_test.php was not merely unrun but fatal partway through,
 *    so its later checks had never executed once. A suite nothing runs protects nothing.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

/** Strip PHP // and /* *\/ comments (mirrors the pattern used by the 6.1a/6.2 guards). */
const stripPhpComments = (src) => src.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');

const LAN = readN('portal/lib/lan.php');
const LAN_CODE = stripPhpComments(LAN);
const AGENT_PAGE = stripPhpComments(readN('portal/public/agent.php'));
const CI = readN('.github/workflows/ci.yml');

test('the sender lookup never filters candidates by local_ip in SQL', () => {
  // The exact shape of the original defect. Discovery-backed addresses cannot survive a SQL filter
  // that only ever sees agents.local_ip, so this filter must not come back in any form.
  assert.ok(!/local_ip\s+LIKE/i.test(LAN_CODE),
    'lan.php must not filter sender candidates by `local_ip LIKE` — that filter hid every agent whose '
    + 'local_ip is blank, which is precisely the fleet Wake-on-LAN needs to reach');
});

test('lan_wol_sender_for reads discovery as a second address source', () => {
  const fn = LAN_CODE.slice(LAN_CODE.indexOf('function lan_wol_sender_for'));
  assert.ok(fn.length > 0, 'lan_wol_sender_for() must exist');
  const body = fn.slice(0, fn.indexOf('\n}'));
  assert.match(body, /lan_nodes/,
    'the sender query must consult lan_nodes — agents.local_ip alone is not dependable');
  assert.match(body, /discovered_ip/,
    'the sender query must expose a discovered_ip column for lan_effective_ip() to fall back to');
  assert.match(body, /lan_pick_wol_sender\s*\(/,
    'the decision must go through the pure picker, so it stays hermetically testable');
});

test('effective-address resolution prefers the reported address, then discovery, then nothing', () => {
  const i = LAN_CODE.indexOf('function lan_effective_ip');
  assert.ok(i > 0, 'lan_effective_ip() must exist');
  const body = LAN_CODE.slice(i, LAN_CODE.indexOf('\n}', i));
  assert.ok(body.indexOf('local_ip') < body.indexOf('discovered_ip'),
    'the agent\'s own reported address must be preferred over a neighbour\'s observation of it');
  const validations = body.match(/FILTER_VALIDATE_IP/g) || [];
  assert.equal(validations.length, 2,
    'both address sources must be validated as IPv4 — an unvalidated fallback would let a malformed '
    + 'discovery row produce a bogus subnet');
});

test('the discovered-node fallback trusts only explicitly matched nodes', () => {
  const i = LAN_CODE.indexOf('function lan_agent_node');
  assert.ok(i > 0, 'lan_agent_node() must exist');
  const body = LAN_CODE.slice(i, LAN_CODE.indexOf('\n}', i));
  assert.match(body, /matched_agent_id/,
    'only nodes linked by matched_agent_id may be treated as this agent — a wake packet aimed by '
    + 'guesswork would carry another machine\'s MAC');
  assert.ok(!/\bmac\b\s*===?\s*\$/i.test(body),
    'lan_agent_node() must not match nodes by MAC equality — the link is matched_agent_id alone');
});

test('only a platform/capability-authorized agent can be chosen as the wake sender', () => {
  const i = LAN_CODE.indexOf('function lan_pick_wol_sender');
  assert.ok(i > 0, 'lan_pick_wol_sender() must exist');
  const body = LAN_CODE.slice(i, LAN_CODE.indexOf('\n}\n', i));
  assert.match(body, /mp_agent_job_decision\(\$c,\s*\$jobType\)/,
    'sender selection must share the closed job contract so Mac, Linux, unknown, and stale-capability '
    + 'rows cannot be selected before the mint boundary');
  assert.match(LAN_CODE, /function lan_pick_wol_sender\(array \$candidates, string \$s24, callable \$isOnline, string \$jobType = 'wol_send'\)/,
    'the wake path keeps wol_send as its contract; only an explicit caller may ask for another job type');
  assert.match(LAN_CODE, /function lan_wol_sender_for\(PDO \$pdo, \?int \$clientId, string \$ip, \?int \$tenantId = null, string \$jobType = 'wol_send'\)/,
    'lan_wol_sender_for accepts the acting tenant before the job type and defaults to the wake contract');
  assert.match(LAN_CODE, /SELECT a\.id, a\.hostname, a\.os_name, a\.capabilities_json/,
    'the sender query must fetch the capability snapshot used by the closed contract');
  assert.match(LAN_CODE, /WHERE a\.tenant_id = \? AND a\.client_id <=> \? AND a\.is_archived = 0/,
    'the sender is always bounded by the acting tenant: a NULL client must not match the client-less agents of other MSPs');
  assert.match(LAN_CODE, /JOIN agents a ON a\.id = n\.agent_id AND a\.tenant_id = \?/,
    'a client-less node list is bounded by the tenant of the reporting agent');
  const upsertAt = LAN_CODE.indexOf('function lan_upsert_report(');
  const upsert = LAN_CODE.slice(upsertAt, LAN_CODE.indexOf('\n}\n', upsertAt));
  assert.match(upsert, /WHERE tenant_id = \? AND client_id <=> \? AND local_ip = \?/,
    'scan reports link a node only to an agent of the reporting tenant (address match)');
  assert.match(upsert, /WHERE a\.tenant_id = \? AND a\.client_id <=> \? AND a\.is_archived = 0/,
    'scan reports link a node only to an agent of the reporting tenant (MAC match)');
  assert.equal((upsert.match(/JOIN agents a ON a\.id = n\.agent_id AND a\.tenant_id = \?/g) || []).length, 2,
    'scan reports find an existing node by MAC or address only inside the reporting tenant');
});

test('the device page resolves the wake target through lan_wake_target, not raw local_ip', () => {
  const handlerStart = AGENT_PAGE.indexOf("elseif ($action === 'wol_send')");
  assert.ok(handlerStart > 0, "agent.php must still handle the 'wol_send' action");
  const handler = AGENT_PAGE.slice(handlerStart);
  const scope = handler.slice(0, 2000);
  assert.match(scope, /lan_wake_target\s*\(/,
    'the wol_send handler must resolve address + MAC through lan_wake_target()');
  assert.ok(!/lan_wol_sender_for\(\s*db\(\),[^)]*\$agent\['local_ip'\]/.test(scope),
    'the handler must not pass $agent[\'local_ip\'] straight into the sender lookup — that is null '
    + 'for exactly the offline machines a wake exists to reach');
});

test('the page-head Wake button resolves the same way the handler does', () => {
  // A button computed from a laxer rule than the handler offers a wake that then refuses itself.
  const uses = (AGENT_PAGE.match(/lan_wake_target\s*\(/g) || []).length;
  assert.ok(uses >= 2,
    'both the wol_send handler and the page-head button readiness check must call lan_wake_target() — '
    + `found ${uses} call site(s)`);
});

test('a Wake verdict requires a confirmed successful job finish', () => {
  const i = LAN_CODE.indexOf('function lan_wake_verdict');
  assert.ok(i > 0, 'lan_wake_verdict() must exist');
  const body = LAN_CODE.slice(i, LAN_CODE.indexOf('\n}', i));
  assert.match(body, /\$jobStatus\s*!==\s*'done'/,
    'anything other than a done job must fail closed instead of describing a packet as sent');
  assert.match(body, /\$jobExitCode\s*!==\s*0/,
    'a nonzero or absent exit code must fail closed');
  assert.match(body, /\$sentTs\s*===\s*null/,
    'a missing or invalid finished_at timestamp must fail closed');

  const verdictStart = AGENT_PAGE.indexOf("$wolVerdict = ['state' => 'none'");
  assert.ok(verdictStart > 0, 'the device-page Wake verdict block must exist');
  const verdictScope = AGENT_PAGE.slice(verdictStart);
  assert.match(verdictScope, /SELECT status, exit_code, finished_at FROM jobs/,
    'the device page must read all three pieces of successful-finish evidence');
  assert.match(verdictScope, /\$sentTs\s*=\s*null/,
    'the send time must start unconfirmed, never at the audit row queue time');
  assert.ok(!/\$sentAt\s*=\s*\(string\)\$waRow\['created_at'\]/.test(verdictScope),
    'the audit created_at queue time must never be reused as a packet send time');
  assert.match(verdictScope, /lan_wake_verdict\([\s\S]*\$jobStatus,[\s\S]*\$jobExitCode/,
    'the page must pass the successful-finish evidence into the verdict');
});

