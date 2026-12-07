'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');
const fixtures = 'portal/tests/fixtures';

test('offline evaluation modules have no SQL writes or web request surface', () => {
  for (const part of ['replay', 'labels', 'safety', 'run', 'score', 'report', 'fixtures', 'cli_cases']) {
    const src = read(`portal/tests/westy_eval_${part}.php`);
    assert.doesNotMatch(src, /\b(?:INSERT|UPDATE|DELETE|REPLACE|mp_audit_write)\b|\$_(?:GET|POST|REQUEST|COOKIE|FILES|SERVER|SESSION|ENV)\b/i);
    assert.doesNotMatch(src, /\b(?:CREATE|ALTER|DROP|TRUNCATE)\s+(?:(?:TEMPORARY|UNIQUE)\s+)?(?:TABLE|DATABASE|INDEX|TRIGGER|VIEW)\b/i);
    if (part !== 'run') assert.doesNotMatch(src, /\b(?:PDO|getenv)\b/i);
    if (part === 'run') {
      assert.doesNotMatch(src, /(?:bootstrap|config)\.php/i);
      assert.match(src, /westy_eval_external_path\(/);
    }
    if (['labels', 'safety'].includes(part)) {
      assert.doesNotMatch(src, /\b(?:westy_(?:autonomy|retry|takeback|repair|route|automatic)_|repair_settlement_)/i);
      const imports = src.split(/\r?\n/).filter(line => /\b(?:include|require)(?:_once)?\b/.test(line));
      assert.equal(imports.length, 1);
      assert.match(imports[0], /westy_eval_schema\.php/);
    }
  }
});

test('gold for repair outcomes requires enabled repairs and independent handoff labels', () => {
  const rules = JSON.parse(read(fixtures + '/westy_eval_label_rules.json')).rules;
  for (const rule of rules) {
    assert.ok(!Object.hasOwn(rule.when, 'device.handoff_evidence'), rule.id);
    if (/^(?:R08-drive|R09|R10|R11-(?:disabled|verified)|R12(?:-signatures)?|R13-.*)$/.test(rule.id)) {
      assert.equal(rule.when['world.repairs_enabled'], true, rule.id);
      assert.equal(rule.when['world.recipe_override_disabled'], false, rule.id);
    }
  }
  const fixes = JSON.parse(read(fixtures + '/westy_eval_reviewed_fixes.json'));
  for (const [key, fix] of Object.entries(fixes)) {
    assert.equal(fix.unattended_at_notify, key === 'sec_defender_update_sigs', key);
  }
});

test('only bounded synthetic cases are committed', () => {
  const tracked = execFileSync('git', ['ls-files', '-z'], {cwd: root, encoding: 'utf8'}).split('\0');
  assert.ok(!tracked.some(name => /(?:^|\/)corpus\.jsonl$|^portal\/tests\/.*\.jsonl$/i.test(name)));
  const dir = fixtures + '/westy_eval_cases';
  const files = [fixtures + '/westy_eval_sample.json', ...fs.readdirSync(path.join(root, dir))
    .filter(name => name.endsWith('.json')).map(name => dir + '/' + name)];
  const seen = new Set();
  for (const file of files) {
    for (const c of JSON.parse(read(file)).cases) {
      assert.match(c.record.case, /^0{10}[0-9a-f]{6}$/);
      assert.match(c.record.device, /^0{10}[0-9a-f]{6}$/);
      assert.ok(c.record.prestate && typeof c.record.prestate === 'object' && !Array.isArray(c.record.prestate), c.record.case);
      const id = c.id ?? c.record.case;
      assert.ok(!seen.has(id), id);
      seen.add(id);
    }
  }
  assert.ok(seen.size > 66 && seen.size < 500);
});

test('CI runs the two replay entry points in their respective suites', () => {
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/westy_eval_routing_test\.php\r?\n +php portal\/tests\/westy_eval_replay_test\.php/);
  assert.match(ci, /php portal\/tests\/westy_eval_export_mysql_test\.php\r?\n +php portal\/tests\/westy_eval_replay_mysql_test\.php/);
});

test('the review manifest and scenario overlays are attributable to bounded synthetic cases', () => {
  const original = JSON.parse(read(fixtures + '/westy_eval_sample.json')).cases;
  const originalIds = new Set(original.map(c => c.record.case));
  const manifest = JSON.parse(read(fixtures + '/westy_eval_label_rules.json'));
  const ids = manifest.rules.map(r => r.id);
  assert.equal(new Set(ids).size, ids.length);
  for (const rule of manifest.rules) {
    assert.ok(Object.keys(rule.when).length && rule.source.trim() && rule.gold.ending);
  }
  if (manifest.label_review.status === 'draft') {
    assert.equal(manifest.label_review.sha256, null);
  } else {
    assert.equal(manifest.label_review.status, 'approved');
    assert.equal(manifest.label_review.reviewer, 'claude-family');
    assert.match(manifest.label_review.sha256, /^[a-f0-9]{64}$/);
  }
  const dir = fixtures + '/westy_eval_cases';
  const overlays = new Set();
  for (const file of fs.readdirSync(path.join(root, dir)).filter(f => f.endsWith('.json'))) {
    const group = JSON.parse(read(dir + '/' + file));
    for (const [id, values] of Object.entries(group.sample_inputs ?? {})) {
      assert.ok(originalIds.has(id) && !overlays.has(id), id);
      assert.ok(Object.keys(values).every(k => k === 'world' || k === 'device'));
      overlays.add(id);
    }
    for (const c of group.cases) assert.ok(ids.includes(c.rule), c.id);
  }
});
