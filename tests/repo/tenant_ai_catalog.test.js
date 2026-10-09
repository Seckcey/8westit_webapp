'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { createHash } = require('node:crypto');
const { REPO_ROOT } = require('./_helpers');
const { join } = require('node:path');

test('reviewed tenant catalog preserves signed routing and material approvals', () => {
  const output = execFileSync('php', ['portal/tests/tenant_ai_catalog_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.match(output, /tenant_ai_catalog_test: \d+ checks passed/);
});

test('vendored catalog manifest describes actual canonical bytes and original lineage', () => {
  const manifest = JSON.parse(readFileSync(join(REPO_ROOT, 'docs/tenant-ai-vendor-manifest.json'), 'utf8'));
  assert.equal(manifest.commit, '3003a3c897edace2140de00f02e9279914ea1638');
  assert.equal(manifest.catalog, '2026-10-04.1');
  assert.equal(manifest.local_patch.id, 'tenant-ai-catalog-2026-10-08.1');
  assert.equal(manifest.upstream_files['portal/lib/tenant_ai/tenant_ai_contract.php'], '3fb920e2358c0342f3dcd215c65443d25f8ec1fc2226b9b7f4122ed3ff4d96e9');
  for (const [file, hash] of Object.entries(manifest.files)) {
    const canonical = readFileSync(join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
    assert.equal(createHash('sha256').update(canonical).digest('hex'), hash, file);
  }
});
