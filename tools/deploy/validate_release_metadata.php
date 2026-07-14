<?php
/**
 * Milepost deploy — strict release-metadata validator (Phase 1E). DB-free, read-only, no secrets.
 *
 *   php validate_release_metadata.php <meta.json> <changedActual> <deletedActual> <baselineActual>
 *
 * Exit 0 and print "<targetSha> <expectedCurrentSha>" on success; non-zero + stderr on ANY violation:
 * wrong kind/schema, missing/extra/duplicate keys, wrong types, non-40-hex SHAs, manifest counts that
 * disagree with the actual manifest line counts, or trailing/malformed JSON.
 */

declare(strict_types=1);

function fail(string $m): void { fwrite(STDERR, "release metadata invalid: $m\n"); exit(1); }

$args = $argv;
if (count($args) !== 5) fail('usage: validate_release_metadata.php <meta.json> <changed> <deleted> <baseline>');
$path = $args[1];
$cActual = $args[2]; $dActual = $args[3]; $bActual = $args[4];
foreach ([$cActual, $dActual, $bActual] as $x) {
    if (!preg_match('/^\d+$/', $x)) fail('actual manifest counts must be non-negative integers');
}

if (!is_file($path)) fail('metadata file missing');
$raw = file_get_contents($path);
if ($raw === false) fail('metadata unreadable');
if (strlen($raw) > 65536) fail('metadata file too large');

// Strict decode: JSON_THROW_ON_ERROR rejects trailing content after the top-level value and any malform.
try {
    $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fail('not valid JSON (' . $e->getMessage() . ')');
}
if (!is_array($data) || array_is_list($data)) fail('top level must be a JSON object');

// Duplicate top-level key detection: json_decode silently keeps the last of duplicate keys, so scan the
// raw text. The document is flat (only key tokens are followed by a colon; array elements are not).
if (preg_match_all('/"([A-Za-z][A-Za-z0-9]*)"\s*:/', $raw, $m)) {
    foreach (array_count_values($m[1]) as $k => $n) {
        if ($n > 1) fail("duplicate JSON key: $k");
    }
}

$required = [
    'kind'                       => 'string',
    'schemaVersion'              => 'string',
    'targetSha'                  => 'string',
    'expectedCurrentSha'         => 'string',
    'generatedAtUtc'             => 'string',
    'changedCount'               => 'int',
    'deletedCount'               => 'int',
    'baselineCount'              => 'int',
    'deployRootAppRelativeAreas' => 'array',
];
foreach ($required as $k => $_t) {
    if (!array_key_exists($k, $data)) fail("missing required key: $k");
}
foreach (array_keys($data) as $k) {
    if (!array_key_exists($k, $required)) fail("unexpected key: $k");
}
foreach ($required as $k => $t) {
    $v = $data[$k];
    if ($t === 'string' && !is_string($v)) fail("$k must be a string");
    if ($t === 'int'    && !is_int($v))    fail("$k must be an integer");
    if ($t === 'array'  && !is_array($v))  fail("$k must be an array");
}

if ($data['kind'] !== 'milepost-portal-release') fail('kind must be milepost-portal-release');
if ($data['schemaVersion'] !== '1.0.0')          fail('schemaVersion must be 1.0.0');
if (!preg_match('/^[0-9a-f]{40}$/', $data['targetSha']))          fail('targetSha is not a 40-hex SHA');
if (!preg_match('/^[0-9a-f]{40}$/', $data['expectedCurrentSha'])) fail('expectedCurrentSha is not a 40-hex SHA');

if ((string)$data['changedCount']  !== $cActual) fail('changedCount does not match the changed manifest');
if ((string)$data['deletedCount']  !== $dActual) fail('deletedCount does not match the deletions manifest');
if ((string)$data['baselineCount'] !== $bActual) fail('baselineCount does not match the baseline manifest');

if ($data['deployRootAppRelativeAreas'] !== ['lib', 'public', 'resources', 'cron']) {
    fail('deployRootAppRelativeAreas must be exactly ["lib","public","resources","cron"]');
}

echo $data['targetSha'] . ' ' . $data['expectedCurrentSha'] . "\n";
exit(0);
