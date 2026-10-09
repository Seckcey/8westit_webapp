<?php
/**
 * php portal/tests/csv_export_test.php
 * Executes byte-identical public scripts in child PHP processes with synthetic dependencies.
 * Real CSV helper, audit normalizer/filter, and compliance catalog/gatherer are retained.
 * No application bootstrap, network, database, or spreadsheet application is used.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/csv_export.php';
require_once dirname(__DIR__) . '/lib/compliance.php';
require_once dirname(__DIR__) . '/lib/audit_trail.php';

$checks = 0;
function check(bool $ok, string $name): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($name);
}
function parse_csv(string $csv): array
{
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) $rows[] = $row;
    fclose($stream);
    return $rows;
}
function run_export(string $root, string $writer, array $fixture): string
{
    $path = $root . '/fixture.json';
    file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=32767',
        $root . '/public/' . $writer . '_export.php', $path],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start fixture');
    fclose($pipes[0]);
    $csv = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    check($exit === 0 && $error === '', "$writer child failed: $error");
    return $csv;
}

$root = sys_get_temp_dir() . '/milepost-csv-' . bin2hex(random_bytes(8));
mkdir($root); mkdir($root . '/public'); mkdir($root . '/lib');
try {
    copy(__DIR__ . '/csv_export_fixture.php', $root . '/fixture.php');
    foreach (['render', 'tenancy', 'realtime', 'patch', 'vuln', 'client_dashboard', 'capabilities'] as $lib) {
        file_put_contents($root . '/lib/' . $lib . '.php', "<?php require_once dirname(__DIR__) . '/fixture.php';\n");
    }
    foreach (['csv_export', 'audit_trail', 'compliance'] as $lib) {
        copy(dirname(__DIR__) . '/lib/' . $lib . '.php', $root . '/lib/' . $lib . '.php');
    }
    foreach (['audit', 'compliance', 'patches'] as $writer) {
        $source = dirname(__DIR__) . '/public/' . $writer . '_export.php';
        $target = $root . '/public/' . $writer . '_export.php';
        copy($source, $target);
        check(hash_file('sha256', $source) === hash_file('sha256', $target), "$writer byte-identical script");
    }

    $dangerous = ['=1+1', '+1+1', '-1+1', '@SUM(1,2)', '  =1+1', "\t=1+1", "\r=1+1", "\n=1+1",
        "\0=1+1", "\x1f+1", " \x7f@SUM(1,2)", "\tordinary", "\rordinary", "\nordinary",
        "\u{00a0}=1+1", "\u{200b}=1+1", "\u{feff}=1+1", '＝1+1', '＋1', '－1', '＠SUM(1,2)',
        '-42', '+42', "=1,\"two\"\r\nnext", '=1\\",=2'];
    $ordinary = ['Workstation', 'café 東京 😀', '  ordinary', "'=1+1", '', '0', '42', '2026-10-09',
        'alpha=1', 'alpha,+1', 'a;=1', 'a";=1', 'a\\",=1', "alpha\n=1+1", "comma, quote\" and newline\r\ntext"];
    foreach (array_merge(array_map(fn($s) => [$s, "'" . $s], $dangerous),
                          array_map(fn($s) => [$s, $s], $ordinary)) as [$input, $expected]) {
        check(mp_csv_export_cell($input) === $expected, 'Cell literal policy: ' . json_encode($input));
        check(mp_csv_export_cell($expected) === $expected, 'Literal handling is idempotent');
        foreach (['audit', 'compliance', 'patches'] as $writer) {
            $rows = parse_csv(run_export($root, $writer, ['text' => $input]));
            if ($writer === 'audit') {
                check(count($rows) === 3 && count($rows[2]) === 6, 'Audit structure');
                check($rows[1] === ['when_utc', 'user', 'computer', 'action', 'detail', 'ip'], 'Audit header');
                check($rows[2][0] === '2026-10-09 01:02:03', 'Audit date unchanged');
                // Empty labels use the real normalizer fallback, while detail/action/IP remain empty.
                check($rows[2][1] === ($input === '' ? 'user #7' : $expected), 'Audit user');
                check($rows[2][2] === ($input === '' ? 'agent #9' : $expected), 'Audit computer');
                check(array_slice($rows[2], 3) === [$expected, $expected, $expected], 'Audit action/detail/IP');
                check($rows[0][3] === '30' && $rows[0][5] === (string)MP_AUDIT_EXPORT_LIMIT, 'Audit metadata');
            } elseif ($writer === 'compliance') {
                check($rows[0][3] === $expected && $rows[0][7] === '90', 'Compliance client and window');
                check(count($rows[0]) === 10 && count($rows) === 2 + count(compliance_control_areas()), 'Compliance all catalog rows');
                foreach (array_slice($rows, 1) as $row) check(count($row) === 10, 'Compliance CSV structure');
                check($rows[0][9] === compliance_evidence_label(), 'Compliance evidence disclaimer');
            } else {
                check(count($rows) === 3 && count($rows[0]) === 10, 'Patch rows and header');
                check(array_slice($rows[1], 0, 2) === [$expected, $expected], 'Patch client/site');
                check(array_slice($rows[2], 0, 2) === [$expected, '(all sites)'], 'Patch total label');
                check(array_slice($rows[1], 2) === ['4', '3', '2', '66.7', '1', '0', '1', '2'], 'Patch numeric fields');
                check(array_slice($rows[1], 2) === array_slice($rows[2], 2), 'Patch total numeric fields');
            }
        }
    }
    $typed = [null, '', 0, -42, 42, -1.5, 66.7];
    check(array_map('mp_csv_export_cell', $typed) === $typed, 'Native numbers and null retain type');
    $stream = fopen('php://temp', 'w+'); mp_csv_export_row($stream, $typed); rewind($stream);
    check(fgetcsv($stream, 0, ',', '"', '') === ['', '', '0', '-42', '42', '-1.5', '66.7'], 'Typed CSV round trip'); fclose($stream);
    check(mp_csv_export_cell("\xff=1") === "'\xff=1", 'Invalid UTF-8 kept intact as literal');

    foreach (['audit', 'compliance', 'patches'] as $writer) {
        check(run_export($root, $writer, ['text' => '=1', 'deny' => true]) === 'AUTH_DENIED', "$writer auth gate still runs");
        $rows = parse_csv(run_export($root, $writer, ['text' => '=1', 'empty' => true]));
        $warning = end($rows)[0];
        check(str_starts_with($warning, '# ') && str_contains($warning, 'unavailable'), "$writer honest empty warning");
    }
    foreach (['audit', 'compliance'] as $writer) {
        $rows = parse_csv(run_export($root, $writer, ['text' => '=1', 'unavailable' => true]));
        check(str_contains(end($rows)[0], 'unavailable'), "$writer reader failure warning");
    }
    $rows = parse_csv(run_export($root, 'audit', ['text' => '=1', 'capped' => true]));
    check(count($rows) === MP_AUDIT_EXPORT_LIMIT + 3 && str_starts_with(end($rows)[0], '# row cap reached'), 'Audit cap warning');
    check($rows[MP_AUDIT_EXPORT_LIMIT + 1][4] === "'=1", 'Last capped event is literal');
    check(run_export($root, 'compliance', ['text' => '=1', 'disabled' => true]) === "This compliance pack is unavailable.\n", 'Compliance existing switch');
    $rows = parse_csv(run_export($root, 'compliance', ['text' => '=1', 'unsourced' => true]));
    check(str_contains(end($rows)[0], 'has not been sourced'), 'Compliance unsourced warning');
    echo "PASS $checks focused CSV export checks (three actual writers)\n";
} finally {
    // Only files in the random test-owned directory created above.
    foreach (['public', 'lib'] as $dir) { foreach (glob($root . '/' . $dir . '/*') as $file) unlink($file); rmdir($root . '/' . $dir); }
    foreach (glob($root . '/*') as $file) unlink($file);
    rmdir($root);
}
