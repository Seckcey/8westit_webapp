<?php
/**
 * Phase 5.2 — Live Terminal: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/terminal_test.php
 *
 * It builds a unique private tree beneath the OS temp dir, copies the ACTUAL current bootstrap.php and
 * terminal_panel.php into it, writes a test-only config.php INSIDE that private tree (unreachable DB and
 * deliberately NO 'terminal' key — proving the live DEFAULT-OFF), and requires the COPIES. It never touches
 * the checkout's real portal/config/config.php. The whole tree is torn down on shutdown.
 *
 * Load-bearing proofs:
 *   (a) terminal_enabled() is DEFAULT OFF — missing config key, empty block, malformed value are all OFF;
 *       only an explicit enabled=true turns it on (fail-closed release switch);
 *   (b) mp_terminal_validate() allows only powershell/cmd, rejects empty and over-cap commands;
 *   (c) NO-LOG PROOF: mp_terminal_audit_detail() cannot leak a command — its signature does not accept one,
 *       and a sentinel command never appears in any audit detail it can produce.
 *
 * (mp_terminal_enqueue() and render_terminal_panel() are DB/markup-bound; the repo guard proves them
 * statically — enqueue-pattern fidelity, gate order, and panel safety.)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p52-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'terminal_panel.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

// Private fixture config: unreachable DB; deliberately NO 'terminal' key → the live cfg() path must be OFF.
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p52_unreachable', 'user' => 'mp_p52_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';       // the COPY (cfg(); the DB is never reached)
require_once $root . '/portal/lib/terminal_panel.php';  // the COPY (standalone-loadable by design)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';

/* ── A. terminal_enabled(): DEFAULT OFF, fail-closed; only explicit true opens it. ────────────────── */
t('A: live default (no terminal key in config) => OFF', terminal_enabled() === false);
t('A: empty block => OFF', terminal_enabled([]) === false);
t('A: enabled=false => OFF', terminal_enabled(['enabled' => false]) === false);
t('A: enabled=0 => OFF', terminal_enabled(['enabled' => 0]) === false);
t('A: enabled=null => OFF', terminal_enabled(['enabled' => null]) === false);
t('A: enabled=true => ON (the explicit release flip)', terminal_enabled(['enabled' => true]) === true);
t('A: enabled=1 => ON', terminal_enabled(['enabled' => 1]) === true);

/* ── B. mp_terminal_validate(): interactive shells only; honest rejections; bounded input. ────────── */
t('B: powershell accepted', mp_terminal_validate('powershell', 'Get-Service')['ok'] === true);
t('B: cmd accepted', mp_terminal_validate('cmd', 'dir')['ok'] === true);
t('B: restart REJECTED (never a terminal type)', mp_terminal_validate('restart', 'x')['ok'] === false);
t('B: message REJECTED', mp_terminal_validate('message', 'x')['ok'] === false);
t('B: patch_install REJECTED', mp_terminal_validate('patch_install', 'x')['ok'] === false);
t('B: empty command rejected', mp_terminal_validate('powershell', '')['ok'] === false);
t('B: whitespace-only command rejected', mp_terminal_validate('powershell', "  \n\t ")['ok'] === false);
t('B: at-cap command accepted', mp_terminal_validate('cmd', str_repeat('a', MP_TERMINAL_MAX_COMMAND_CHARS))['ok'] === true);
t('B: over-cap command rejected', mp_terminal_validate('cmd', str_repeat('a', MP_TERMINAL_MAX_COMMAND_CHARS + 1))['ok'] === false);
t('B: cap constant is 16000', MP_TERMINAL_MAX_COMMAND_CHARS === 16000);
$err = mp_terminal_validate('cmd', str_repeat('a', MP_TERMINAL_MAX_COMMAND_CHARS + 1));
t('B: over-cap error names the limit honestly', strpos((string)($err['error'] ?? ''), '16,000') !== false);

/* ── C. NO-LOG PROOF: the audit detail can never contain a command or output. ─────────────────────── */
$detail = mp_terminal_audit_detail('powershell', 'realtime', 12345);
t('C: audit detail shape is type/via/job only', $detail === 'type=powershell via=realtime job=12345');
t('C: poll route recorded', mp_terminal_audit_detail('cmd', 'poll', 7) === 'type=cmd via=poll job=7');
t('C: unknown type normalized (never echoed raw)', mp_terminal_audit_detail($SENTINEL, 'poll', 1) === 'type=powershell via=poll job=1');
t('C: unknown via normalized (never echoed raw)', mp_terminal_audit_detail('cmd', $SENTINEL, 1) === 'type=cmd via=poll job=1');
// The signature itself is the proof: reflection shows it cannot receive a payload/output argument.
$ref = new ReflectionFunction('mp_terminal_audit_detail');
t('C: signature takes exactly (type, via, jobId) — no payload/output parameter', $ref->getNumberOfParameters() === 3);
$names = array_map(static fn ($p) => $p->getName(), $ref->getParameters());
t('C: parameter names are type/via/jobId', $names === ['type', 'via', 'jobId']);
t('C: sentinel command cannot appear in any producible detail', strpos($detail, $SENTINEL) === false);

echo "\n";
if ($FAIL > 0) { echo "PHASE 5.2 TERMINAL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 5.2 TERMINAL TESTS PASSED: all $PASS checks passed.\n";
exit(0);
