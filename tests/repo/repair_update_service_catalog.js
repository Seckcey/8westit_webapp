// Render the same fixed nowdocs as the PHP catalog on Windows runners without PHP.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
function updateCatalog() {
  const lib = path.join(__dirname, '../../portal/lib');
  const source = fs.readFileSync(path.join(lib, 'script_catalog.php'), 'utf8').replace(/\r\n/g, '\n')
    .split('function mp_catalog_update_service_body(')[1].split('const MP_DATA_DRIVE_LETTERS')[0];
  const pins = fs.readFileSync(path.join(lib, 'script_catalog_pins.php'), 'utf8');
  const parts = Object.fromEntries([...source.matchAll(/\$(\w+) = <<<'PS'\n([\s\S]*?)\nPS;/g)].map(m => [m[1], m[2]]));
  const services = {};
  for (const name of ['wuauserv', 'BITS']) {
    const api = name === 'BITS' ? parts.bits : parts.update;
    const scripts = {diag: parts.read + '\n' + parts.check, fix: parts.read + '\n' + parts.fix, undo: parts.undo};
    for (const [operation, template] of Object.entries(scripts)) {
      const script = template.replaceAll('__SERVICE__', name).replace('__INTERFACE__', () => api);
      const digest = crypto.createHash('sha256').update(script).digest('hex');
      const key = operation + '_update_service_' + name.toLowerCase();
      assert.ok(pins.includes("'" + key + "' => '" + digest + "'"), 'Catalog body for ' + key);
      scripts[operation] = script;
    }
    services[name] = scripts;
  }
  return services;
}
module.exports = updateCatalog;
if (require.main === module) process.stdout.write(JSON.stringify(updateCatalog()));
