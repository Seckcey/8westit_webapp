'use strict';

/**
 * A realtime `command` frame is a WAKE-UP only. The realtime backend is an untrusted relay: the
 * agent must never run, as SYSTEM, a type or payload that arrived in a frame. It takes the job id
 * from the frame, claims that job from the portal over HTTPS with its bearer token
 * (GET /api/jobs.php?job_id=N, lib/job_rt_claim.php), and runs only what the portal returned.
 * Runs in CI via `node --test "tests/repo/*.test.js"`.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripCs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
const RT = read('agent/EightWestAgent/RealtimeClient.cs');
const JOBS = read('portal/public/api/jobs.php');
const CLAIM = read('portal/lib/job_rt_claim.php');

function method(src, signature, nextSignature) {
  const i = src.indexOf(signature);
  assert.ok(i >= 0, `${signature} must exist`);
  const j = src.indexOf(nextSignature, i + signature.length);
  assert.ok(j > i, `${nextSignature} must follow ${signature}`);
  return src.slice(i, j);
}

test('the command handler reads only the job id and deadline from the frame', () => {
  const body = stripCs(method(RT, 'private async Task OnCommand(', 'private PendingResult RunJobGated('));
  assert.match(body, /int jobId = \(int\)Num\(d, "job_id", 0\);/);
  assert.match(body, /long frameNotAfter = \(long\)Num\(d, "not_after", 0\);/);
  const frameReads = [...body.matchAll(/(?:Str|Num|ToBool)\(d, "([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(frameReads)].sort(), ['job_id', 'not_after'],
    'nothing else is read from the frame: never job_type, never payload');
  assert.doesNotMatch(body, /d\["|d\.TryGetValue|"payload"|"job_type"/, 'the frame is not indexed for a type or payload');
});

test('what runs comes from the portal claim, after the idempotency check and before the ack', () => {
  const body = stripCs(method(RT, 'private async Task OnCommand(', 'private PendingResult RunJobGated('));
  const seenAt = body.indexOf('_state.HasSeenJob(jobId)');
  const fetchAt = body.indexOf('_jobFetcher(jobId)');
  const claimAt = body.indexOf('ClaimFromPortal(jobId, answer, frameNotAfter, out refusal)');
  const ackAt = body.indexOf('SendCmdAck(commandId, jobId, true, "", ct)');
  const markAt = body.indexOf('_state.MarkJobSeen(jobId)');
  const runAt = body.indexOf('RunJobGated(jobId, jobType, payload)');
  assert.ok(seenAt > 0 && fetchAt > seenAt && claimAt > fetchAt && ackAt > claimAt && markAt > ackAt && runAt > markAt,
    'idempotency check, portal claim, decision, ack, mark seen, run: in that order');
  assert.match(body, /string jobType = claimed\.JobType;\s*string payload = claimed\.Payload;/, 'the type and payload run are the claimed ones');
  assert.match(RT, /_restFallback\.Get\("\/api\/jobs\.php\?job_id=" \+ jobId\.ToString\(System\.Globalization\.CultureInfo\.InvariantCulture\)\)/,
    'the default claim is an authenticated HTTPS GET to the portal');
  assert.match(RT, /jobId => _restFallback == null\s*\? null/, 'with no portal client nothing can be claimed');
  const pure = stripCs(method(RT, 'public static ClaimedJob ClaimFromPortal(', 'private async Task OnCommand('));
  assert.match(pure, /if \(\(int\)Num\(job, "id", 0\) != frameJobId\)/, 'the answer must be for the id the frame named');
  assert.match(pure, /if \(!IsAllowedJobType\(type\)\)/, 'the realtime job-type allowlist still applies to the portal answer');
  assert.match(pure, /if \(frameNotAfter > 0 && frameNotAfter < notAfter\) notAfter = frameNotAfter;/, 'a frame can only shorten the deadline');
});

test('the portal hands a job out by id only to its own agent, in the realtime-dispatched state', () => {
  assert.match(JOBS, /if \(\$method === 'GET' && array_key_exists\('job_id', \$_GET\)\) \{/, 'the by-id claim is a GET with job_id');
  const at = JOBS.indexOf("array_key_exists('job_id', $_GET)");
  assert.ok(JOBS.indexOf('$agent  = require_agent();') < at && JOBS.indexOf('tenant_bind(tenant_of_agent($agent));') < at,
    'it runs after bearer authentication and tenant binding');
  assert.match(JOBS, /mp_job_rt_claim\(\$pdo, \$agent, tenant_require\(\), mp_job_rt_claim_id\(\$_GET\['job_id'\]\), time\(\)\)/);
  assert.match(CLAIM, /WHERE id=\? AND agent_id=\? AND status="running" AND delivered_via="realtime" FOR UPDATE/,
    'only this agent\'s job, only while realtime-dispatched');
  assert.match(CLAIM, /WHERE id=\? AND tenant_id=\? AND is_archived=0 AND auth_token_hash=\? FOR UPDATE/, 'the agent row is re-read and locked with its token');
  assert.match(CLAIM, /in_array\(\$type, mp_agent_allowed_job_types\(\$claimAgent\), true\)/, 'the platform and capability contract applies');
  assert.doesNotMatch(CLAIM.replace(/\/\*[\s\S]*?\*\//g, '').replace(/FOR UPDATE/g, ''), /\b(UPDATE|INSERT INTO|DELETE FROM)\b/,
    'the claim changes nothing (row locks only)');
});
