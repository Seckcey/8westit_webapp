const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

// Read the literals the PHP renderer uses. Reject map syntax we did not consume.
function serviceCatalog() {
  const source = fs.readFileSync(path.join(__dirname, '../../portal/lib/script_catalog.php'), 'utf8');
  const map = /const MP_RESTART_SERVICES = \[\r?\n([\s\S]*?)\r?\n\];/.exec(source)[1];
  const template = /\$template = <<<'SERVICE_PS'\r?\n([\s\S]*?)\r?\nSERVICE_PS;/.exec(source)[1].replace(/\r\n/g, '\n');
  return map.split(/\r?\n/).map(line => {
    const match = /^\s*'([A-Za-z]{1,32})' => \['catalog_key'=>'(\w+)', 'label'=>'([A-Za-z ]{1,40})', 'symptom'=>'([a-z]+)'\],$/.exec(line);
    assert.ok(match, line);
    const [, name, key, label, symptom] = match;
    return {name, key, label, symptom, body: template.replaceAll('__SERVICE__', name).replaceAll('__LABEL__', label)};
  });
}

module.exports = serviceCatalog;
if (require.main === module) process.stdout.write(JSON.stringify(serviceCatalog()));
