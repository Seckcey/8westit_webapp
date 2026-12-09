// Reassemble the literal PHP nowdocs using the same LF separators as the shipped catalog.
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const source = fs.readFileSync(path.join(REPO_ROOT, 'portal/lib/script_catalog.php'), 'utf8').replace(/\r\n/g, '\n');
const pins = fs.readFileSync(path.join(REPO_ROOT, 'portal/lib/script_catalog_pins.php'), 'utf8');
const parts = new Map([...source.matchAll(/^    \$(compact\w+) = <<<'PS'\n([\s\S]*?)\nPS;$/gm)].map(m => [m[1], m[2]]));
const bodies = {};
for (const key of ['diag_compact_os_due', 'fix_compact_os', 'undo_compact_os']) {
  const entry = source.split("'key' => '" + key + "'")[1]?.split(/'key'\s*=>/)[0];
  const body = entry?.match(/'body'\s*=>\s*((?:\$compact\w+ \. "\\n" \. )+)<<<'PS'\n([\s\S]*?)\nPS,/);
  assert.ok(body, key + ' must declare its own literal body');
  const common = [...body[1].matchAll(/\$(compact\w+)/g)].map(m => {
    assert.ok(parts.has(m[1]), m[1]);
    return parts.get(m[1]);
  });
  bodies[key] = [...common, body[2]].join('\n');
  const pin = pins.match(new RegExp("'" + key + "'\\s*=>\\s*'([a-f0-9]{64})'"))?.[1];
  assert.equal(createHash('sha256').update(bodies[key]).digest('hex'), pin, key + ' pin');
}
module.exports = bodies;
if (require.main === module) process.stdout.write(JSON.stringify(bodies));
