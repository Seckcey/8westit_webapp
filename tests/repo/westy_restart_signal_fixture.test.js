const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const tests = path.join(__dirname, '../../portal/tests');
const entry = 'westy_restart_signal_fixture_test.php';
const bom = '\uFEFF';
const clear = {
  workstation: true, cbs_pending: false, wu_pending: false,
  file_renames: false, rename_pending: false, uptime_days: 10,
};
const records = [null, 'cbs_pending', 'wu_pending', 'file_renames', 'rename_pending'].map(field => {
  const values = field === null ? clear : { ...clear, [field]: true };
  return 'MP-CHECK-V1 ' + JSON.stringify(values);
});
records.push('The Windows restart indicators could not be read.');

function parse(script, input, ...args) {
  const result = spawnSync('php', ['-n', path.join(tests, script), '--parse-checks', ...args], { input, encoding: 'utf8' });
  assert.ifError(result.error);
  return result;
}

test('both restart fixture entry points validate all six records without configured PHP extensions', () => {
  for (const script of [entry, 'westy_restart_signal_test.php']) {
    for (const [prefix, ending] of [['', '\n'], [bom, '\r\n']]) {
      const result = parse(script, prefix + records.join(ending) + ending);
      assert.equal(result.status, 0, script + '\n' + result.stdout + result.stderr);
    }
  }
});

test('the saved fixture is read byte for byte regardless of stdin', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-restart-signal-'));
  const file = path.join(dir, 'restart checks.txt');
  t.after(() => {
    fs.rmSync(file, { force: true });
    fs.rmdirSync(dir);
  });
  fs.writeFileSync(file, records.join('\n') + '\n', 'ascii');
  for (const script of [entry, 'westy_restart_signal_test.php']) {
    const result = parse(script, 'wrong input', file);
    assert.equal(result.status, 0, result.stdout + result.stderr);
  }
  fs.writeFileSync(file, bom + bom + records.join('\r\n') + '\r\n', 'utf8');
  const badFile = parse(entry, records.join('\n'), file);
  assert.notEqual(badFile.status, 0);
  assert.match(badFile.stdout + badFile.stderr, /check line 0 received /);
});

test('parse-checks loads only the fixture and the production record parser', () => {
  for (const script of [entry, 'westy_restart_signal_test.php']) {
    const inspect = "array_shift($argv); require $argv[0]; echo json_encode(array_map('basename', get_included_files()));";
    const result = spawnSync('php', ['-n', '-r', inspect, '--', path.join(tests, script), '--parse-checks'], {
      input: records.join('\n'), encoding: 'utf8',
    });
    assert.ifError(result.error);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    const files = JSON.parse(result.stdout.trimEnd().split('\n').at(-1));
    const expected = script === entry ? [entry] : [script, entry];
    assert.deepEqual(files, [...expected, 'westy_case_check_parser.php']);
  }
});

test('restart fixture rejects misplaced BOMs, altered records, and extra or missing lines', () => {
  const invalid = [
    [0, bom + bom + records[0]], [1, bom + records[1]], [5, bom + records[5]],
    [0, records[0].replace('V1 ', 'V1 ' + bom)], [2, records[2] + '\r\r'],
    [0, ' ' + records[0]], [1, records[2]], [2, records[2].replace('true', '1')],
    [3, records[3] + ' '], [4, records[4].replace('10}', '10,"extra":true}')], [5, records[5] + '.'],
  ];
  for (const [index, replacement] of invalid) {
    const lines = [...records];
    lines[index] = replacement;
    const result = parse(entry, lines.join('\n') + '\n');
    assert.notEqual(result.status, 0);
    assert.match(result.stdout + result.stderr, new RegExp('check line ' + index + '.*received '));
  }
  for (const lines of [records.slice(1), [...records, '']]) {
    const result = parse(entry, lines.join('\n') + '\n');
    assert.notEqual(result.status, 0);
    assert.match(result.stdout + result.stderr, /six PowerShell fixture results/);
  }
});

test('case check parser strips at most one leading BOM on the first line', () => {
  const parserPath = path.join(__dirname, '../../portal/lib/westy_case_check_parser.php');
  const probe = [
    'require $argv[1];',
    '$cases = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);',
    '$fields = westy_restart_signal_fields();',
    '$out = [];',
    'foreach ($cases as $wire) {',
    "  $out[] = westy_case_parse_line('MP-CHECK-V1 ', 'restart_signal', $fields, 'script_signal', $wire);",
    '}',
    'echo json_encode($out, JSON_THROW_ON_ERROR);',
  ].join(' ');
  const cases = [
    [records[0], 'captured'],
    [bom + records[0], 'captured'],
    [bom + records[0] + '\r\n', 'captured'],
    [bom + bom + records[0], 'missing'],
    ['\n' + bom + records[0], 'missing'],
    ['\r\n' + bom + records[0], 'missing'],
    [bom + '\n' + bom + records[0], 'missing'],
    ['first\n' + bom + records[0], 'missing'],
    [records[0].replace('V1 ', 'V1 ' + bom), 'invalid'],
  ];
  const result = spawnSync('php', ['-n', '-r', probe, '--', parserPath], {
    input: JSON.stringify(cases.map(([wire]) => wire)),
    encoding: 'utf8',
  });
  assert.ifError(result.error);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  const parsed = JSON.parse(result.stdout);
  assert.equal(parsed.length, cases.length);
  for (let i = 0; i < cases.length; i++) {
    const [, expectedState] = cases[i];
    assert.equal(parsed[i].state, expectedState, 'case ' + i);
    if (expectedState === 'captured') {
      assert.deepEqual(parsed[i].values, clear, 'case ' + i);
      assert.equal(parsed[i].json, JSON.stringify(clear), 'case ' + i);
    } else {
      assert.equal(parsed[i].values, null, 'case ' + i);
      assert.equal(parsed[i].json, null, 'case ' + i);
      assert.equal(parsed[i].sha256, null, 'case ' + i);
    }
  }
});
