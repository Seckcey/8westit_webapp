'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const portal = path.resolve(__dirname, '../../portal');
const guidePath = path.join(portal, 'lib/westy_alert_guides.php');

test('alert guides only read the approved catalog and the bound case scope', () => {
  const source = fs.readFileSync(guidePath, 'utf8');
  assert.match(source, /help_catalog_index\('staff'\)/);
  assert.match(source, /westy_case_session_scope\(/);
  assert.doesNotMatch(source, /\b(?:db|tenant_query|tenant_prepare|automation_dispatch\w*)\s*\(|\bjobs\b|\bscripts\b/i);
  // Article labels include "Windows Update". Check SQL statements, including multiline SQL.
  assert.doesNotMatch(source, /(?:['"`]|^|\n)\s*(?:select|insert|update|delete|replace|alter|drop|create)\s+\w/i);
});

test('only the untrusted actor envelope can assign the help_guides field', () => {
  const owners = [];
  const protectionUses = [];
  for (const dir of ['lib', 'public', 'cron']) {
    for (const name of fs.readdirSync(path.join(portal, dir), {recursive: true})) {
      if (!name.endsWith('.php') || path.basename(name) === 'config.php') continue;
      const source = fs.readFileSync(path.join(portal, dir, name), 'utf8');
      if (/['"]help_guides['"]\s*(?:\]\s*=(?!=)|=>)/.test(source)) owners.push(path.join(dir, name).split(path.sep).join('/'));
      for (const line of source.split(/\r?\n/).filter(line => line.includes('WESTY_ALERT_PROTECTION_GUIDE_FAMILIES'))) {
        protectionUses.push([path.join(dir,name).split(path.sep).join('/'),line.trim()]);
      }
    }
  }
  assert.deepEqual(owners, ['lib/westy_untrusted.php']);
  // The canary remains sensing-only. Its group can be defined and bound to a guide, never used for actions.
  assert.deepEqual(protectionUses.sort(), [
    ['lib/westy.php',"const WESTY_ALERT_PROTECTION_GUIDE_FAMILIES = ['av_signature_age_days','av_rtp_enabled','rw_canary_tripped'];"],
    ['lib/westy_alert_guides.php',"'mp-alert-antivirus'=>['families'=>WESTY_ALERT_PROTECTION_GUIDE_FAMILIES,'fixes'=>["],
  ]);
});

test('the reviewed binding has ten unique alert article IDs', () => {
  const source = fs.readFileSync(guidePath, 'utf8');
  const binding = source.match(/const WESTY_ALERT_GUIDES\s*=\s*\[([\s\S]*?)\n\];/)[1];
  const ids = [...binding.matchAll(/^    '([^']+)'\s*=>/gm)].map(match => match[1]);
  assert.equal(ids.length, 10);
  assert.equal(new Set(ids).size, ids.length);
  for (const id of ids) assert.match(id, /^mp-alert-[a-z0-9-]{1,50}$/);
});
