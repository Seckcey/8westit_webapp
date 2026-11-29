const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

// The extra letter is for a disposable subst drive in the Windows test only.
function dataDriveCatalog(testLetter) {
  const source = fs.readFileSync(path.join(__dirname, '../../portal/lib/script_catalog.php'), 'utf8').replace(/\r\n/g, '\n');
  const allowed = /const MP_DATA_DRIVE_LETTERS = \[([^\]]+)\];/.exec(source)[1];
  assert.equal(allowed, "'D','E','F','G','H'");
  const body = /\$template = <<<'DATA_DRIVE_PS'\n([\s\S]+?)\nDATA_DRIVE_PS;/.exec(source)[1];
  const letters = testLetter === undefined ? ['D','E','F','G','H'] : [testLetter];
  return letters.map(letter => {
    assert.match(letter, /^[A-Z]$/);
    return {letter, key: 'maint_recycle_cleanup_' + letter.toLowerCase(), body: body.replaceAll('__DRIVE__', letter)};
  });
}

module.exports = dataDriveCatalog;
if (require.main === module) process.stdout.write(JSON.stringify(dataDriveCatalog(process.argv[2])));
