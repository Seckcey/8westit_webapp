<?php
/**
 * Hermetic tests for the MARKETING-ROOT metrics_history.php compatibility redirect.
 *
 * The subject is ops/marketing-root-compat/metrics_history.php — the operational artifact installed at the
 * 8westit.com MARKETING root. It is NOT part of the canonical support DocumentRoot and is NOT shipped by the
 * protected portal deploy. See the README beside it.
 *
 * Hermetic: no HTTP, no database, no config, no session, no network. Pure function-under-test.
 * Run:  php ops/marketing-root-compat/metrics_history_test.php     (exit 0 = pass)
 */
declare(strict_types=1);

require __DIR__ . '/metrics_history.php';

$pass = 0; $fail = 0;
function check(string $name, $expected, $actual): void {
    global $pass, $fail;
    if ($expected === $actual) { $pass++; printf("  ok    %s\n", $name); }
    else { $fail++; printf("  FAIL  %s\n        expected: %s\n        actual:   %s\n", $name, var_export($expected, true), var_export($actual, true)); }
}
$T = 'https://support.8westit.com/metrics_history.php';

/* ── target is fixed and HTTPS ─────────────────────────────────────────────── */
check('bare request -> canonical, no query', $T, mp_metrics_history_target([]));
check('target is https',  true, str_starts_with(mp_metrics_history_target([]), 'https://'));
check('target host fixed', true, str_starts_with(mp_metrics_history_target(['id' => '5']), $T));

/* ── id: positive integers only ────────────────────────────────────────────── */
check('id=5 preserved',            "$T?id=5", mp_metrics_history_target(['id' => '5']));
check('id=1 preserved',            "$T?id=1", mp_metrics_history_target(['id' => '1']));
check('id as int preserved',       "$T?id=7", mp_metrics_history_target(['id' => 7]));
check('id=0 dropped',              $T, mp_metrics_history_target(['id' => '0']));
check('id=-3 dropped',             $T, mp_metrics_history_target(['id' => '-3']));
check('id=1.5 dropped',            $T, mp_metrics_history_target(['id' => '1.5']));
check('id="1abc" dropped',         $T, mp_metrics_history_target(['id' => '1abc']));
check('id="abc" dropped',          $T, mp_metrics_history_target(['id' => 'abc']));
check('id empty dropped',          $T, mp_metrics_history_target(['id' => '']));
check('id array dropped',          $T, mp_metrics_history_target(['id' => ['1']]));
check('id null dropped',           $T, mp_metrics_history_target(['id' => null]));

/* ── range: exact whitelist only ───────────────────────────────────────────── */
check('range=6h preserved',        "$T?range=6h",  mp_metrics_history_target(['range' => '6h']));
check('range=24h preserved',       "$T?range=24h", mp_metrics_history_target(['range' => '24h']));
check('range=7d preserved',        "$T?range=7d",  mp_metrics_history_target(['range' => '7d']));
check('range=30d dropped',         $T, mp_metrics_history_target(['range' => '30d']));
check('range=6H (case) dropped',   $T, mp_metrics_history_target(['range' => '6H']));
check('range array dropped',       $T, mp_metrics_history_target(['range' => ['6h']]));

/* ── unknown parameters discarded ──────────────────────────────────────────── */
check('unknown param dropped',     $T, mp_metrics_history_target(['evil' => 'x']));
check('both + unknown',            "$T?id=9&range=7d", mp_metrics_history_target(['id' => '9', 'range' => '7d', 'junk' => 'z', 'token' => 'secret']));

/* ── no open redirect / no reflection ──────────────────────────────────────── */
foreach ([
    ['id' => '5', 'url'  => 'https://evil.example/'],
    ['id' => '5', 'next' => '//evil.example'],
    ['id' => '5', 'host' => 'evil.example'],
    ['range' => '6h', 'redirect' => 'http://evil.example'],
] as $i => $g) {
    $out = mp_metrics_history_target($g);
    check("open-redirect attempt #$i stays on canonical host", true, str_starts_with($out, $T));
    check("open-redirect attempt #$i does not reflect input",  false, str_contains($out, 'evil.example'));
}
// A hostile value smuggled through an ACCEPTED key must not escape either.
$out = mp_metrics_history_target(['range' => "6h\r\nLocation: https://evil.example"]);
check('CRLF in range dropped (no header injection)', $T, $out);
check('no CR/LF can reach the header', false, str_contains(mp_metrics_history_target(['id' => "5\r\nX: y"]), "\r"));
// An id that validates is emitted url-encoded by http_build_query, so nothing can break out.
check('id is emitted as a bare integer', "$T?id=42", mp_metrics_history_target(['id' => '42']));

/* ── the file itself must stay inert ───────────────────────────────────────── */
// Scan EXECUTABLE TOKENS only. The rationale comments legitimately name bootstrap/config.php and quote the
// old `require_once __DIR__ . '/../lib/render.php'` line to explain the retirement — prose must not fail a
// check about what the code DOES. (Grepping raw source flagged all three: the comments, not the code.)
$src = file_get_contents(__DIR__ . '/metrics_history.php');
$exec = '';
foreach (token_get_all($src) as $t) {
    if (is_array($t)) {
        if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $exec .= $t[1];
    } else {
        $exec .= $t;
    }
}
foreach (['bootstrap', 'config.php', 'session_start', 'PDO', 'mysqli', 'db(', '/../lib', 'include', 'file_get_contents', 'curl_'] as $forbidden) {
    check("executable code contains no '$forbidden'", false, str_contains($exec, $forbidden));
}
// It must include NOTHING at all: no require/require_once/include/include_once anywhere in real code.
$includes = 0;
foreach (token_get_all($src) as $t) {
    if (is_array($t) && in_array($t[0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) $includes++;
}
check('executable code performs ZERO includes/requires', 0, $includes);
check('target host appears exactly once in executable code', 1, substr_count($exec, "'https://support.8westit.com/metrics_history.php'"));
// And no echo/print of anything — nothing may be reflected into a body.
$echoes = 0;
foreach (token_get_all($src) as $t) {
    if (is_array($t) && in_array($t[0], [T_ECHO, T_PRINT], true)) $echoes++;
}
check('executable code echoes/prints nothing', 0, $echoes);

printf("\n%s  pass=%d fail=%d\n", $fail === 0 ? 'ALL HERMETIC REDIRECT TESTS PASSED' : 'HERMETIC REDIRECT TESTS FAILED', $pass, $fail);
exit($fail === 0 ? 0 : 1);
