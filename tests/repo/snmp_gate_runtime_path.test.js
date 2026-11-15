'use strict';

/**
 * Runtime gate path guard. Files only. On the request path every SNMP producer must hand
 * snmp_foundation_settings() exactly what its caller passed ($raw / $rawSettings, null in
 * production), never a config array it read itself: an explicit array makes the gate hermetic, so
 * the Stop marker, the admission and consent-scoped scanning are skipped. On 2026-11-15 the health
 * renewal did that, and with scanning on it cancelled every health run.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const libDir = path.join(REPO_ROOT, 'portal/lib');

test('no SNMP library feeds a self-read config array into the runtime gate', () => {
  const offenders = [];
  for (const file of fs.readdirSync(libDir).filter((f) => /^snmp_.*\.php$/.test(f))) {
    const src = fs.readFileSync(path.join(libDir, file), 'utf8');
    for (const m of src.matchAll(/snmp_(?:foundation|collector)_settings\(\s*([^)]*)\)/g)) {
      const arg = m[1].trim();
      if (!['', '$raw', '$rawSettings', '?array $raw = null', 'array $settings'].includes(arg)) offenders.push(`${file}: ${m[0]}`);
    }
  }
  assert.deepStrictEqual(offenders, []);
});

test('the health renewal reads the gate exactly like the health claim', () => {
  const src = fs.readFileSync(path.join(libDir, 'snmp_health_assignment.php'), 'utf8');
  const renew = src.slice(src.indexOf('function snmp_health_pilot_renew('));
  assert.match(renew, /\$settings=snmp_foundation_settings\(\$rawSettings\);/);
  assert.doesNotMatch(renew.slice(0, 2000), /snmp_foundation_settings\(\$configured\)/);
});
