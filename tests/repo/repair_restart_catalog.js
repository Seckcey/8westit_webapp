'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');

// Render only the literal concatenation used by these two entries, without bootstrapping PHP.
function restartCatalog() {
  const source = fs.readFileSync(path.join(__dirname, '../../portal/lib/script_catalog.php'), 'utf8').replace(/\r\n/g, '\n');
  const prefix = /    \$restartReadings = <<<'PS'\n([\s\S]*?)\nPS;/.exec(source)[1];
  const bodies = {};
  for (const [key, digest] of Object.entries({
    diag_restart_overdue: 'b83cc20e92a142ce41aebd37a63650259756ab26432dadc90169a432dbe07eb8',
    fix_restart_overdue: '3fdd63a22cd602faedfac974e5e502a05ecf5d3bdd3ef05af86e35d3e5f28ac7',
  })) {
    const entry = source.split("'key' => '" + key + "', 'category'")[1].split('\n        ],')[0];
    const suffix = /'body' => \$restartReadings \. "\\n" \. <<<'PS'\n([\s\S]*?)\nPS,/.exec(entry)[1];
    const body = prefix + '\n' + suffix;
    assert.equal(createHash('sha256').update(body).digest('hex'), digest, key);
    bodies[key] = body;
  }
  return bodies;
}
module.exports = restartCatalog;
if (require.main === module) process.stdout.write(JSON.stringify(restartCatalog()));
