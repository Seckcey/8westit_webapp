'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

const retiredLoader = ['portal', 'public', 'assets', 'js', 'analytics.js'];
const forbiddenMarkers = [
  ['analytics', '8westventures', 'com'].join('.'),
  ['6ae66788', 'b69e', '408d', '962b', '83c1b072eb6d'].join('-'),
  ['u', 'mami'].join(''),
  ['data', 'website', 'id'].join('-'),
  ['/api', 'send'].join('/'),
  ['assets', 'js', 'analytics.js'].join('/'),
];

function trackedFiles() {
  return execFileSync('git', ['ls-files', '-z'], {
    cwd: REPO_ROOT,
    encoding: 'buffer',
  })
    .toString('utf8')
    .split('\0')
    .filter(Boolean);
}

test('the retired third-party tracker is absent from every tracked repository file', () => {
  assert.strictEqual(
    fs.existsSync(path.join(REPO_ROOT, ...retiredLoader)),
    false,
    'the retired browser loader must stay deleted',
  );

  for (const relPath of trackedFiles()) {
    const absPath = path.join(REPO_ROOT, ...relPath.split('/'));
    if (!fs.existsSync(absPath)) continue;
    const contents = fs.readFileSync(absPath).toString('utf8').toLowerCase();
    for (const marker of forbiddenMarkers) {
      assert.strictEqual(
        contents.includes(marker.toLowerCase()),
        false,
        `${relPath} reintroduced retired analytics marker: ${marker}`,
      );
    }
  }
});
