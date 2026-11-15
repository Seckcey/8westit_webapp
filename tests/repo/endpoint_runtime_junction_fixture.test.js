'use strict';

/**
 * The endpoint runtime harness makes a junction as fixture set-up (agent/EndpointRuntime.Tests).
 * It starts a PowerShell process for that, and on a busy runner the process sometimes needed more
 * than the ten seconds it used to get, failing the lane with "synthetic junction creation did not
 * finish". Runs in CI via `node --test "tests/repo/*.test.js"`.
 *
 *   - Slowness is retried and bounded: three attempts of thirty seconds.
 *   - A command that runs and fails is still an immediate failure. Nothing the harness checks about
 *     storage is relaxed.
 *   - The fixture has its own self-test, and CI runs it.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const HARNESS = read('agent/EndpointRuntime.Tests/Program.cs');
const WORKFLOW = read('.github/workflows/windows-agent.yml');

test('the junction fixture retries slowness, within a bound', () => {
  assert.match(HARNESS, /private const int JunctionAttemptMilliseconds = 30000;\s*private const int JunctionAttempts = 3;/, 'three attempts of thirty seconds');
  assert.match(HARNESS, /CreateJunctionBounded\(path, new ProcessStartInfo\(command\[0\], string\.Join\(" ", command\.Skip\(1\)\)\),\s*JunctionAttemptMilliseconds, JunctionAttempts\);/,
    'the fixture uses those limits');
  const bounded = HARNESS.slice(HARNESS.indexOf('private static int CreateJunctionBounded('), HARNESS.indexOf('private static void JunctionSelfTest()'));
  assert.match(bounded, /for \(var attempt = 1; attempt <= attempts; attempt\+\+\)/, 'the attempts are counted');
  assert.match(bounded, /if \(child\.WaitForExit\(attemptMilliseconds\)\)/, 'each attempt has a bounded wait');
  assert.match(bounded, /try \{ child\.Kill\(\); child\.WaitForExit\(5000\); \}/, 'a slow attempt is stopped before the next one starts');
  assert.match(bounded, /throw new TimeoutException\("synthetic junction creation did not finish \("/, 'and running out of attempts is still a failure');
  assert.doesNotMatch(HARNESS, /WaitForExit\(10000\)\) \{ child\.Kill\(\); throw new TimeoutException\("synthetic junction creation did not finish"\)/,
    'the single ten-second wait is gone');
});

test('a junction command that runs and fails is not retried', () => {
  const bounded = HARNESS.slice(HARNESS.indexOf('private static int CreateJunctionBounded('), HARNESS.indexOf('private static void JunctionSelfTest()'));
  assert.match(bounded, /if \(child\.ExitCode == 0 && IsJunction\(path\)\) return attempt;\s*var detail = [\s\S]*?throw new IOException\("synthetic junction creation failed \(exit "/,
    'a finished command either made the junction or fails at once');
  assert.match(bounded, /var errors = child\.StandardError\.ReadToEndAsync\(\); var output = child\.StandardOutput\.ReadToEndAsync\(\);/,
    'both output streams are drained, so the child cannot block on a full pipe');
});

test('the fixture has a self-test and CI runs it', () => {
  assert.match(HARNESS, /if \(args\.Length == 1 && args\[0\] == "--junction-selftest"\)\s*\{\s*JunctionSelfTest\(\);/, 'the harness has the mode');
  for (const name of ['the fixture makes a real junction that leads to its target',
    'a command that never finishes is tried the stated number of times, then fails with a bounded wait',
    'a command that runs and fails is an immediate failure, not retried']) {
    assert.ok(HARNESS.includes(`"${name}"`), `the self-test checks: ${name}`);
  }
  assert.match(WORKFLOW, /EndpointRuntime\.Tests\.exe --junction-selftest\s*\n\s*if \(\$LASTEXITCODE -ne 0\) \{ throw 'Junction fixture self-test failed' \}/,
    'the Windows lane runs it and fails on a non-zero exit');
});
