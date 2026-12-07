'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.resolve(__dirname, '../..', file), 'utf8');

test('lesson sources can write only a permanent case mark', () => {
  const source = read('portal/lib/westy_lesson_sources.php');
  assert.equal((source.match(/\bINSERT\b/gi) || []).length, 1);
  assert.match(source, /\bINSERT INTO westy_lesson_case_marks\b/);
  assert.doesNotMatch(source, /\b(?:UPDATE|DELETE|REPLACE|TRUNCATE|ALTER|DROP)\b/i);
  assert.doesNotMatch(source, /westy_takeback|westy_continuation_(?:prepare|step)|automation_dispatch|ai_staff_complete/i);
});

test('each lesson source statement goes through the tenant query seam with an explicit tenant', () => {
  const source = read('portal/lib/westy_lesson_sources.php');
  assert.doesNotMatch(source, /->\s*(?:prepare|exec|query)\s*\(|\b(?:db|tenant_prepare)\s*\(/);
  const statements = [...source.matchAll(/(['"])((?:SELECT|INSERT)\s[\s\S]*?)\1/gi)];
  assert.ok(statements.length >= 3);
  for (const statement of statements) {
    assert.match(source.slice(0,statement.index), /tenant_query\(\s*\$pdo\s*,\s*$/);
    assert.match(statement[2], /\btenant_id\b/i);
  }
});

test('the hourly pass previews locally and counts resolved handoffs before grouping demand', () => {
  const cron = read('portal/cron/westy_lessons.php');
  assert.match(cron, /if \(\$dry\)\s*\{[^}]*westy_demand_preview\(/);
  assert.match(cron, /\$counts\['diagnose_only_closed'\]\s*=\s*westy_demand_run\([\s\S]*?westy_runbooks_recipe_requests\(/);
});
