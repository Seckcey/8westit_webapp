'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');

// Execute fixtures against the two pinned catalog bodies without starting PHP.
function cleanupCatalog() {
  const source = fs.readFileSync(path.join(__dirname, '../../portal/lib/script_catalog.php'), 'utf8').replace(/\r\n/g, '\n');
  const prefix = /    \$cleanupReadings = <<<'PS'\n([\s\S]*?)\nPS;/.exec(source)[1];
  const bodies = {};
  for (const [key, pin] of Object.entries({
    diag_system_drive_cleanup_due: '8e30da195d98e4d1b07d517a4da57d45afa1dd7996c9c0f84cb81b95e1cfb042',
    fix_component_cleanup_low_disk: 'd16bfc9836051a9df03f99fd729737fb19dd2482dac6a183a46b39f4d5e466c0',
  })) {
    const entry = source.split("'key' => '" + key + "', 'category'")[1].split('\n        ],')[0];
    const tail = /'body' => \$cleanupReadings \. "\\n" \. <<<'PS'\n([\s\S]*?)\nPS,/.exec(entry)[1];
    const body = prefix + '\n' + tail;
    assert.equal(createHash('sha256').update(body).digest('hex'), pin, key);
    bodies[key] = body;
  }
  return bodies;
}
module.exports = cleanupCatalog;
if (require.main === module) process.stdout.write(JSON.stringify(cleanupCatalog()));
