'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync, writeFileSync, mkdtempSync, rmSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { createHash } = require('node:crypto');
const { REPO_ROOT } = require('./_helpers');
const { join } = require('node:path');

function checkHash(file, expected) {
  // latin1 is a one-to-one byte mapping, including invalid UTF-8 in a damaged checkout.
  const bytes = readFileSync(file, 'latin1').replace(/\r\n/g, '\n');
  assert.equal(createHash('sha256').update(bytes, 'latin1').digest('hex'), expected, file);
}

test('all four vendored files match the reviewed upstream LF bytes', t => {
  const manifest = JSON.parse(readFileSync(join(REPO_ROOT, 'docs/tenant-ai-vendor-manifest.json'), 'utf8'));
  assert.equal(manifest.commit, "59ceac181a7f2bdfdc12c9587e6b6d9df6c0a107");
  assert.deepEqual(manifest.files, manifest.upstream_files);
  assert.equal(Object.hasOwn(manifest, 'local_patch'), false);
  assert.deepEqual(Object.keys(manifest.files).sort(), ['client', 'contract', 'provider', 'runner'].map(
    name => 'portal/lib/tenant_ai/tenant_ai_' + name + '.php'));
  const scratch = mkdtempSync(join(tmpdir(), 'milepost-vendor-'));
  t.after(() => rmSync(scratch, { recursive: true, force: true }));
  for (const [file, expected] of Object.entries(manifest.files)) {
    const source = join(REPO_ROOT, file);
    checkHash(source, expected);
    const bytes = readFileSync(source);
    bytes[0] ^= 1;
    const copy = join(scratch, 'changed.php');
    writeFileSync(copy, bytes);
    assert.throws(() => checkHash(copy, expected), { code: 'ERR_ASSERTION' });
  }
});

test('reviewed tenant catalog preserves signed routing and material approvals', () => {
  const output = execFileSync('php', ['portal/tests/tenant_ai_catalog_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.match(output, /tenant_ai_catalog_test: \d+ checks passed/);
});

test('version 2 answers reach four labs or the subscription runner, and version 1 is unchanged', () => {
  const output = execFileSync('php', ['portal/tests/tenant_ai_v2_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.match(output, /\d+ tenant AI version 2 host checks passed/);
});

test('only the pre-execution review, Supervisor and runbook review select a role', () => {
  const files = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', '*.php'],
    { cwd: REPO_ROOT, encoding: 'utf8' }).split('\0').filter(file => file
      && !/(?:^|\/)(?:tests?|fixtures|vendor|node_modules)(?:\/|$)|(?:^|\/)config\.php$/i.test(file));
  // PHP tokens distinguish a real argument from a comma in a nested call, array, string or comment.
  const scan = String.raw`
    $targets=['ai_resolve_selection'=>1,'ai_tenant_context'=>3,'westy_tenant_ai_resolve'=>6,'westy_tenant_ai_request'=>4,'ai_staff_complete'=>1];
    $calls=[];
    foreach (json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR) as $file) {
      $source=file_get_contents($file);
      if (!preg_match('/ai_resolve_selection|ai_staff_complete|ai_tenant_context|westy_tenant_ai_(?:request|resolve)/i',$source)) continue;
      $tokens=array_values(array_filter(token_get_all($source),static fn($t)=>!is_array($t)||!in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)));
      foreach ($tokens as $i=>$tok) {
        if (!is_array($tok) || $tok[0]!==T_STRING || !isset($targets[$name=strtolower($tok[1])])
            || ($tokens[$i+1]??null)!=='(' || ($tokens[$i-1][0]??null)===T_FUNCTION) continue;
        $args=['']; $depth=0;
        for ($j=$i+2;$j<count($tokens);$j++) {
          $t=$tokens[$j];
          if ($t===')' && $depth===0) break;
          if ($t===',' && $depth===0) { $args[]=''; continue; }
          if (in_array($t,['(','[','{'],true)) $depth++;
          if (in_array($t,[')',']','}'],true)) $depth--;
          $args[array_key_last($args)].=is_array($t)?$t[1]:$t;
        }
        foreach ($args as $position=>$arg) {
          $namedRole=$name==='ai_staff_complete'?'purpose:':'role:';
          if ($position!==$targets[$name] && !str_starts_with($arg,$namedRole)) continue;
          $role=preg_replace('/^(?:purpose|role):/','',$arg);
          $calls[]=[$file,$name,$role];
        }
      }
    }
    echo json_encode($calls,JSON_THROW_ON_ERROR);
  `;
  const calls = JSON.parse(execFileSync('php', ['-r', scan], { cwd: REPO_ROOT, encoding: 'utf8', input: JSON.stringify(files) }));
  assert.deepEqual(calls.filter(([, name]) => name === 'ai_resolve_selection').sort(), [
    ['portal/lib/ai_supervisor.php', 'ai_resolve_selection', "'supervisor'"],
    ['portal/lib/endpoint_terminal_policy.php', 'ai_resolve_selection', "'reviewer'"],
    ['portal/lib/westy_runbooks.php', 'ai_resolve_selection', "'reviewer'"],
  ]);
  assert.ok(calls.every(([, , role]) => !role.includes('billing_clerk')));
  const sample = readFileSync(join(REPO_ROOT, 'portal/lib/ai_supervisor_sample.php'), 'utf8');
  assert.equal((sample.match(/\bai_staff_complete\(\$pdo,'supervisor',/g) || []).length, 1);
  assert.doesNotMatch(sample, /\b(?:ai_provider_complete|mp_job_insert|westy_case_qa_enqueue|westy_case_log_step|client_autonomy_store)\s*\(|(?:INSERT INTO|UPDATE)\s+(?:ai_supervisor_reviews|westy_alert_workflows)\b/i);
});

