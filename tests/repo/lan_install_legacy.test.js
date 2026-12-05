const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');

// Hash Git's LF representation. A Windows checkout can have CRLF even with an untouched index.
const source = readFileSync(path.join(__dirname, '../../portal/public/network.php'), 'utf8').replace(/\r\n/g, '\n');
const blocks = [
  ['deploy credentials card', /<!-- PR 2: deploy credential store[\s\S]*?<\/section>/g,
    '26229570377de445bdf82b0a8302db33a6cb2f9929808ccf9d9b619771a62e17'],
  ['deploy form', /<form\b[^>]*class="inline-form lan-deploy-form"[\s\S]*?<\/form>/g,
    'bbd280b9b182bf6e14d1fb3246a5b0593b8ee15493ad80fe4a1f9b655fdd1efe'],
  ['individual deploy button', /<button\b(?:(?!<\/button>)[\s\S])*name="target_node"[\s\S]*?<\/button>/g,
    'bd1552e1649b7a4d18940aa20049479c42d688ba08e236c5daa2ba8cb04e6e34'],
];

for (const [name, pattern, digest] of blocks) {
  test('the legacy Network page preserves the ' + name, () => {
    const matches = source.match(pattern) ?? [];
    assert.equal(matches.length, 1);
    assert.equal(createHash('sha256').update(matches[0]).digest('hex'), digest);
  });
}
