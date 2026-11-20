'use strict';
// Independent wire oracle. The PHP behaviour suite must produce these same bytes.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const hash = (s) => crypto.createHash('sha256').update(s, 'utf8').digest('hex');
const fixture = path.join(__dirname, '../../portal/tests/fixtures/westy_case_log_v4.json');
function vectors() {
  const workflow = '22222222-2222-4222-8222-222222222222';
  const genesis = hash('milepost-westy-case-log-v1\n' + workflow);
  const rows = [
    [1, '2026-11-17T11:50:00Z', 'system:milepost', 'detect', 'Print Spooler service stopped.', 'unknown', null, 'alert:4242', true],
    [2, '2026-11-17T11:52:00Z', 'ai-staff:8west:l1_tech:1', 'action', 'Restarted the Print Spooler service (café ✓ a/b).', 'svc_running:Spooler', 'a'.repeat(64), 'alert:4242;job:345;repair_execution:7', true],
    [3, '2026-11-17T11:58:00Z', 'ai-staff:8west:l1_tech:1', 'verify', 'Fresh monitoring confirms the service is running.', 'svc_running:Spooler', 'b'.repeat(64), 'alert:4242;job:345;outcome:9;service:print_spooler_recovery', false],
  ];
  let previous = genesis;
  const keys = ['seq', 'occurred_at', 'actor_key', 'kind', 'summary', 'cause_code', 'evidence_sha256', 'milepost_ref', 'customer_visible'];
  const entries = rows.map((row) => {
    previous = hash(previous + '\n' + JSON.stringify(row));
    return { ...Object.fromEntries(keys.map((key, i) => [key, row[i]])), entry_sha256: previous };
  });
  const identity = (action, event) => ({ schema_version: 4, action, event_key: event, workflow_key: workflow,
    tenant_slug: '8west', customer_id: '11111111-1111-4111-8111-111111111111', alert_key: 'alert:4242', occurred_at: '2026-11-17T12:00:00Z' });
  const log_body = JSON.stringify({ ...identity('log', '33333333-3333-4333-8333-333333333333'), first_seq: 1, entries, sealed_seq: 3, log_sha256: previous });
  const qa_body = JSON.stringify({ ...identity('qa', '44444444-4444-4444-8444-444444444444'), verdict: 'passed', reason_code: 'no_recurrence', log_sha256: previous, evidence_sha256: 'b'.repeat(64) });
  const signature = (body) => crypto.createHmac('sha256', 's'.repeat(40)).update('safeharbor-westy-workflow-v1\n1795000000\n' + body, 'utf8').digest('hex');
  return { genesis, entry_sha256: entries.map((e) => e.entry_sha256), log_body, log_signature: signature(log_body), qa_body, qa_signature: signature(qa_body) };
}
if (process.argv[2] === '--write') {
  const bytes = JSON.stringify(vectors());
  fs.writeFileSync(fixture, bytes, 'utf8');
  if (process.argv[3]) fs.writeFileSync(process.argv[3], bytes, 'utf8');
} else {
  test('S5 shared fixture equals the independent UTF-8 wire oracle byte for byte', () => {
    assert.equal(fs.readFileSync(fixture, 'utf8'), JSON.stringify(vectors()));
  });
  test('S5 wire oracle detects alteration of each hashed field', () => {
    const v = vectors(); const row = JSON.parse(v.log_body).entries[0];
    const preimage = Object.values(row).slice(0, 9);
    for (let i = 0; i < preimage.length; i++) {
      const altered = preimage.slice(); altered[i] = `${altered[i]} changed`;
      assert.notEqual(hash(v.genesis + '\n' + JSON.stringify(altered)), v.entry_sha256[0]);
    }
  });
}
