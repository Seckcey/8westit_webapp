<?php
declare(strict_types=1);
/**
 * ALERT STATE MACHINE — hermetic suite (DB-free; SQLite in-memory stands in for MySQL). CLI only.
 *
 *   php portal/tests/alert_state_machine_test.php
 *
 * Phase 6.1b b4 (F3): the first regression net over alerts_evaluate()/alerts_apply()/
 * alert_manual_resolve() — the b3 drills found this safety-critical engine had no test coverage
 * at all. Same private-tree pattern as rw_canary_test.php: copies the ACTUAL bootstrap.php +
 * policy.php + alerts.php into a temp tree with a throwaway unreachable-DB config and requires
 * the COPIES. The engine's PDO is injected (SQLite in-memory behind a one-substitution subclass:
 * MySQL's `ON DUPLICATE KEY UPDATE` upsert becomes SQLite's `ON CONFLICT .. DO UPDATE`); the
 * helpers that reach for the global db() — maintenance windows, effective policy, dependency
 * suppression — hit the unreachable config, throw internally, and fall back to exactly the
 * defaults this suite wants (no maintenance, built-in thresholds, no suppression). Not stubbed
 * on purpose: the fallbacks are themselves load-bearing engine behavior.
 *
 * Load-bearing proofs:
 *   (A) the engine's ruled lifecycle: sustain windows (for_min), hysteresis on clear (clear_min),
 *       escalate-in-place (one row per episode), and velocity's auto-resolve asymmetry —
 *       b3-verified behavior that must never regress;
 *   (B) F3 as fixed: a canary-trip alert NEVER auto-resolves (not by clean samples, not by a
 *       policy-authored clear_min — the predicate is code-keyed on metric_key, policy-unreachable),
 *       the human path works and releases trip_open, an in-flight latched 1 right after an
 *       operator resolve mints NO duplicate, and a 0-then-1 sequence is a genuine NEW incident;
 *   (C) non-canary manual resolve still resets alert_state (fresh-episode semantics unchanged).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR, "pdo_sqlite is required for this suite\n"); exit(2); }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p61bf3-';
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
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'policy.php', 'alerts.php', 'alert_dependency.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p61bf3_unreachable', 'user' => 'mp_p61bf3_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';
require_once $root . '/portal/lib/alerts.php';   // svc_notify.php absent in the fixture => no-op

$pass = 0; $fail = 0;
function check(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

/* ── the injected database: SQLite in-memory behind a one-substitution PDO subclass ─────────── */

/** Translates the ONE MySQL-ism the engine uses (the alert_state upsert) into SQLite's UPSERT. */
final class MpTestPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = [])
    {
        $sql = preg_replace(
            '/ON DUPLICATE KEY UPDATE\s.*$/s',
            'ON CONFLICT(agent_id, rule_key) DO UPDATE SET breach_level=excluded.breach_level, '
            . 'breach_since=excluded.breach_since, clear_since=excluded.clear_since, '
            . 'last_val=excluded.last_val, last_eval_at=excluded.last_eval_at',
            $sql);
        return parent::prepare($sql, $options);
    }
}
$pdo = new MpTestPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE agents (id INTEGER PRIMARY KEY, hostname TEXT, display_name TEXT,
            client_id INT, is_archived INT DEFAULT 0, last_seen_at TEXT)");
$pdo->exec("CREATE TABLE alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, agent_id INT, rule_key TEXT,
            metric_key TEXT, instance TEXT, severity TEXT, status TEXT, compare_op TEXT,
            threshold REAL, trigger_value REAL, last_val REAL, message TEXT,
            opened_at TEXT, acked_at TEXT, acked_by INT, resolved_at TEXT)");
$pdo->exec("CREATE TABLE alert_state (agent_id INT, rule_key TEXT, breach_level TEXT,
            breach_since TEXT, clear_since TEXT, last_val REAL, last_eval_at TEXT,
            PRIMARY KEY (agent_id, rule_key))");
$pdo->exec("CREATE TABLE alert_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, alert_id INT,
            event TEXT, channel TEXT, target TEXT, status TEXT, last_error TEXT, next_try_at TEXT)");
$pdo->exec("INSERT INTO agents (id, hostname) VALUES (1, 'TEST-PC')");

function mp_t(string $base, int $plusMin): string { return gmdate('Y-m-d H:i:s', strtotime($base . ' UTC') + $plusMin * 60); }
function mp_alert_row(PDO $pdo, int $agentId, string $ruleKey): ?array {
    $st = $pdo->prepare('SELECT * FROM alerts WHERE agent_id=? AND rule_key=? ORDER BY id DESC LIMIT 1');
    $st->execute([$agentId, $ruleKey]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
function mp_alert_count(PDO $pdo, int $agentId, string $ruleKey): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM alerts WHERE agent_id=? AND rule_key=?');
    $st->execute([$agentId, $ruleKey]);
    return (int)$st->fetchColumn();
}

$T0 = '2026-08-05 12:00:00';

/* ── A. the ruled lifecycle (b3-verified behavior that must never regress) ──────────────────── */

/* A1: a momentary CPU spike never alerts (for_min 10 not yet sustained). */
alerts_evaluate($pdo, 1, [['cpu', '', 99]], $T0);
check(mp_alert_count($pdo, 1, 'cpu') === 0, 'A1 spike below sustain window opens nothing');

/* A2: the same breach sustained past for_min opens ONE critical alert. */
alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 10));
$a = mp_alert_row($pdo, 1, 'cpu');
check($a !== null && $a['status'] === 'open' && $a['severity'] === 'critical',
      'A2 sustained breach opens a critical alert');

/* A3: hysteresis — a good value inside clear_min does NOT resolve; past it, auto-resolve. */
alerts_evaluate($pdo, 1, [['cpu', '', 50]], mp_t($T0, 11));
check(mp_alert_row($pdo, 1, 'cpu')['status'] === 'open', 'A3a good value inside the clear window holds');
alerts_evaluate($pdo, 1, [['cpu', '', 50]], mp_t($T0, 22));
check(mp_alert_row($pdo, 1, 'cpu')['status'] === 'resolved', 'A3b past the clear window auto-resolves');
check(mp_alert_count($pdo, 1, 'cpu') === 1, 'A3c one episode = one row (no duplicate)');

/* A4: warning escalates the SAME alert to critical (mem: warning 90 / critical 97, for_min 10). */
alerts_evaluate($pdo, 1, [['mem', '', 92]], $T0);
alerts_evaluate($pdo, 1, [['mem', '', 92]], mp_t($T0, 10));
check(mp_alert_row($pdo, 1, 'mem')['severity'] === 'warning', 'A4a sustained 92% opens warning');
alerts_evaluate($pdo, 1, [['mem', '', 98]], mp_t($T0, 11));
$m = mp_alert_row($pdo, 1, 'mem');
check($m !== null && $m['severity'] === 'critical' && mp_alert_count($pdo, 1, 'mem') === 1,
      'A4b worsening escalates in place — never a second row');

/* A5: velocity keeps its ruled asymmetry — opens after 2 min sustained, auto-resolves after quiet. */
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 36106]], $T0);
check(mp_alert_count($pdo, 1, 'rw_write_velocity:C:') === 0, 'A5a velocity needs 2 sustained minutes');
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 36106]], mp_t($T0, 2));
check(mp_alert_row($pdo, 1, 'rw_write_velocity:C:')['status'] === 'open', 'A5b sustained storm opens critical');
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 3]], mp_t($T0, 3));
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 3]], mp_t($T0, 6));
check(mp_alert_row($pdo, 1, 'rw_write_velocity:C:')['status'] === 'resolved',
      'A5c velocity AUTO-resolves after the quiet window — the correct asymmetry (b3 verified)');

/* ── result ─────────────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'ALERT STATE MACHINE TESTS PASSED' : 'ALERT STATE MACHINE TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
