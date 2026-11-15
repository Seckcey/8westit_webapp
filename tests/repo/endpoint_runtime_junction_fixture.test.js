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
  assert.match(HARNESS, /CreateJunctionBounded\(path, target, new ProcessStartInfo\(command\[0\], string\.Join\(" ", command\.Skip\(1\)\)\),\s*JunctionAttemptMilliseconds, JunctionAttempts\);/,
    'the fixture uses those limits');
  const bounded = HARNESS.slice(HARNESS.indexOf('private static int CreateJunctionBounded('), HARNESS.indexOf('private static void JunctionSelfTest()'));
  assert.match(bounded, /for \(var attempt = 1; attempt <= attempts; attempt\+\+\)/, 'the attempts are counted');
  assert.match(bounded, /if \(child\.WaitForExit\(attemptMilliseconds\)\)/, 'each attempt has a bounded wait');
  assert.match(bounded, /try \{ child\.Kill\(\); \}[\s\S]*?if \(!child\.WaitForExit\(5000\)\)\s*throw new IOException\("synthetic junction attempt " \+ attempt \+ " could not be stopped/,
    'a slow attempt is stopped, and one that cannot be stopped fails loudly instead of going on');
  assert.match(bounded, /throw new TimeoutException\("synthetic junction creation did not finish \("/, 'and running out of attempts is still a failure');
  assert.doesNotMatch(HARNESS, /WaitForExit\(10000\)\) \{ child\.Kill\(\); throw new TimeoutException\("synthetic junction creation did not finish"\)/,
    'the single ten-second wait is gone');
});

test('a junction command that runs and fails is not retried', () => {
  const bounded = HARNESS.slice(HARNESS.indexOf('private static int CreateJunctionBounded('), HARNESS.indexOf('private static void JunctionSelfTest()'));
  assert.match(bounded, /if \(child\.ExitCode == 0 && IsJunctionTo\(path, target\)\) return attempt;\s*var detail = [\s\S]*?throw new IOException\("synthetic junction creation failed \(exit "/,
    'a finished command either made the right junction or fails at once');
  assert.match(bounded, /var errors = child\.StandardError\.ReadToEndAsync\(\); var output = child\.StandardOutput\.ReadToEndAsync\(\);/,
    'both output streams are drained, so the child cannot block on a full pipe');
});

test('only a junction to the requested target counts as done', () => {
  const bounded = HARNESS.slice(HARNESS.indexOf('private static int CreateJunctionBounded('), HARNESS.indexOf('private static void JunctionSelfTest()'));
  assert.match(bounded, /if \(IsJunctionTo\(path, target\)\) return attempt - 1;\s*if \(JunctionTarget\(path\) != null\)\s*throw new IOException\("a junction to a different target already exists/,
    'an existing junction is accepted only when it leads to the target; one that leads elsewhere fails');
  assert.doesNotMatch(HARNESS, /\bIsJunction\(/, 'nothing accepts "some reparse point" any more');
  const reader = HARNESS.slice(HARNESS.indexOf('private static string JunctionTarget(string path)'), HARNESS.indexOf('private static bool SameFolder('));
  assert.match(reader, /getReparsePoint = 0x000900A8/, 'the target is read from the reparse data itself (FSCTL_GET_REPARSE_POINT)');
  assert.match(HARNESS, /private const uint JunctionReparseTag = 0xA0000003;/, 'and only the junction tag is accepted');
  assert.match(reader, /if \(BitConverter\.ToUInt32\(data, 0\) != JunctionReparseTag\) return null;/, 'so a symbolic link is not a junction');
  assert.match(reader, /backupSemantics \| openReparsePoint/, 'the link itself is opened, not what it leads to');
  assert.match(HARNESS, /private static bool IsJunctionTo\(string path, string target\) => SameFolder\(JunctionTarget\(path\), target\);/);
});

test('the fixture has a self-test and CI runs it', () => {
  assert.match(HARNESS, /if \(args\.Length == 1 && args\[0\] == "--junction-selftest"\)\s*\{\s*JunctionSelfTest\(\);/, 'the harness has the mode');
  for (const name of ['the fixture makes a real junction, and its own reparse data names the target',
    'an existing junction to the wrong target fails at once, starts nothing and is left as it was',
    'every attempt that was stopped has really exited before the next step',
    'a command that never finishes is tried the stated number of times, then fails with a bounded wait',
    'a command that runs and fails is an immediate failure, not retried']) {
    assert.ok(HARNESS.includes(`"${name}"`), `the self-test checks: ${name}`);
  }
  assert.match(WORKFLOW, /EndpointRuntime\.Tests\.exe --junction-selftest\s*\n\s*if \(\$LASTEXITCODE -ne 0\) \{ throw 'Junction fixture self-test failed' \}/,
    'the Windows lane runs it and fails on a non-zero exit');
});
