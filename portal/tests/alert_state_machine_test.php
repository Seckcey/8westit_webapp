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
foreach (['bootstrap.php', 'policy.php', 'alerts.php', 'alert_ignore.php', 'alert_rule_keys.php', 'alert_dependency.php', 'tenancy.php'] as $f) {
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

$baseline = ['rule_key' => 'baseline:cpu', 'metric_key' => 'cpu', 'instance' => ''];
check(alert_rule_identity($baseline) === ['baseline', 'baseline:cpu', 'cpu', ''], 'baseline identity from the isolated alert library');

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
$pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, status TEXT NOT NULL)");
$pdo->exec("CREATE TABLE alert_ignores (id INTEGER PRIMARY KEY,tenant_id INT,scope TEXT,agent_id INT,client_id INT,alert_id INT,rule_key TEXT,restored_at TEXT,restored_by INT)");
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY,tenant_id INT,role TEXT,is_active INT)");
$pdo->exec("CREATE TABLE agents (id INTEGER PRIMARY KEY, hostname TEXT, display_name TEXT,
            client_id INT, is_archived INT DEFAULT 0, last_seen_at TEXT,
            tenant_id INT NOT NULL DEFAULT 1)");
$pdo->exec("CREATE TABLE alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, agent_id INT, rule_key TEXT,
            metric_key TEXT, instance TEXT, severity TEXT, status TEXT, compare_op TEXT,
            threshold REAL, trigger_value REAL, last_val REAL, message TEXT,
            opened_at TEXT, acked_at TEXT, acked_by INT, resolved_at TEXT)");
$pdo->exec("CREATE TABLE alert_state (agent_id INT, rule_key TEXT, breach_level TEXT,
            breach_since TEXT, clear_since TEXT, last_val REAL, last_eval_at TEXT,
            PRIMARY KEY (agent_id, rule_key))");
$pdo->exec("CREATE TABLE alert_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT,
            alert_id INT, event TEXT, channel TEXT, target TEXT, status TEXT, last_error TEXT,
            next_try_at TEXT)");
$pdo->exec("INSERT INTO tenants (id, status) VALUES (1, 'active')");
$pdo->exec("INSERT INTO agents (id, hostname) VALUES (1, 'TEST-PC')");
// The suite runs with the one tenant bound, exactly like production callers (session or the
// per-tenant cron loop): the T-SR lineage predicate makes alert_ack()/alert_manual_resolve()
// require a tenant in scope and prove alert → agents.tenant_id ownership (tenant_id defaults
// to 1 in this fixture's agents DDL, so the seeded rows are the house tenant's).
tenant_bind(1);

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

/* ── B. F3 as fixed: a canary-trip alert is HUMAN-resolve-only ──────────────────────────────── */

$pdo->exec("INSERT INTO agents (id, hostname) VALUES (2, 'CANARY-PC')");

/* B1: a canary trip is critical the moment a 1 arrives (zero-sustain — unchanged). */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], $T0);
$c = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
check($c !== null && $c['status'] === 'open' && $c['severity'] === 'critical', 'B1 trip opens critical instantly');
check(alert_canary_trip_open($pdo, 2) === true, 'B2 trip_open rides true while the alert is open');

/* B3 — THE F3 CORE: a 0 sample must NEVER auto-resolve a canary alert, however long it persists. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 1));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open', 'B3a a clean sample never closes it');
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 120));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open', 'B3b two hours clean STILL never closes it');

/* B4: a policy-authored rule cannot reopen the door (predicate keyed on metric, not rule fields). */
$hostile = ['op' => 'gte', 'warning' => null, 'critical' => 1.0, 'for_min' => 0, 'clear_min' => 0];
alerts_apply($pdo, 2, 'rw_canary_tripped:C:', 'rw_canary_tripped', 'C:', 0.0, $hostile, mp_t($T0, 121),
             null, mp_alert_row($pdo, 2, 'rw_canary_tripped:C:'));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open',
      'B4 an authored clear_min=0 rule STILL cannot auto-resolve (code predicate, policy-unreachable)');

/* B5: the human path works, and releases trip_open. The agent is still latched (reporting 1) at
   resolve time — reassert that first, exactly as the b3 drill timeline had it. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 122));
$c = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
check(alert_manual_resolve((int)$c['id'], $pdo) === true, 'B5a operator resolve transitions the alert');
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'resolved', 'B5b resolved for real');
check(alert_canary_trip_open($pdo, 2) === false, 'B5c trip_open releases — the agent may re-plant');

/* B6 — DUPLICATE SUPPRESSION: an in-flight latched 1 right after the resolve mints NOTHING.
   (This exact sequence produced the b3 phantom: two alerts, one operator click.) */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 123));
check(mp_alert_count($pdo, 2, 'rw_canary_tripped:C:') === 1,
      'B6a the in-flight latched 1 after a resolve is the SAME episode — no phantom duplicate');
check(alert_canary_trip_open($pdo, 2) === false, 'B6b so the latch handshake still releases (no ping-pong)');

/* B7: after the agent re-plants and reports 0, a NEW 1 is a NEW incident. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 125));
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 180));
$c2 = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
check($c2 !== null && $c2['status'] === 'open' && mp_alert_count($pdo, 2, 'rw_canary_tripped:C:') === 2,
      'B7 a 0 (re-plant confirmed) then a fresh 1 opens a NEW alert — detection is not dulled');

/* ── C. non-canary manual resolve still resets state (fresh-episode semantics unchanged) ────── */

alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 100));
alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 110));
$cpu = mp_alert_row($pdo, 1, 'cpu');
check($cpu !== null && $cpu['status'] === 'open', 'C1a second cpu episode open');
check(alert_manual_resolve((int)$cpu['id'], $pdo) === true, 'C1b manual resolve works');
$st = $pdo->prepare("SELECT breach_level, last_eval_at FROM alert_state WHERE agent_id=1 AND rule_key='cpu'");
$st->execute();
$manualReset = $st->fetch(PDO::FETCH_ASSOC);
check(is_array($manualReset) && $manualReset['breach_level'] === 'none',
      'C1c non-canary state resets — a still-breaching value starts a fresh for_min');
check(is_array($manualReset) && $manualReset['last_eval_at'] === null,
      'C1d manual resolve clears telemetry time — a human-forced none is never fresh healing evidence');

// Native defaults scale for small persistent partitions; authored policy and Windows stay unchanged.
$diskRule=['warning'=>20.0,'critical'=>5.0,'for_min'=>5,'clear_min'=>5,'op'=>'lt'];
$small=alert_native_capacity_rule($diskRule,[],'disk_free_gb','/boot',['/boot'=>2]);
check($small['warning']===0.3&&$small['critical']===0.1,'D1 2 GiB boot disk uses capacity-aware defaults');
check(alert_native_capacity_rule($diskRule,['disk_free_gb:/boot'=>['critical'=>1]],'disk_free_gb','/boot',['/boot'=>2])===$diskRule,'D2 exact authored threshold stays authoritative');
check(alert_native_capacity_rule($diskRule,['disk_free_gb'=>['critical'=>1]],'disk_free_gb','/boot',['/boot'=>2])===$diskRule,'D3 global authored disk threshold stays authoritative');
check(alert_native_capacity_rule($diskRule,[],'disk_free_gb','C:',[])===$diskRule,'D4 Windows and callers without capacities remain unchanged');
check(alert_native_capacity_rule($diskRule,[],'disk_free_gb','/',['/'=>500])===$diskRule,'D5 large disk default retains existing ceilings');
check(alert_native_capacity_rule($diskRule,[],'disk_free_gb','/',['/'=>0])===$diskRule,'D6 unavailable capacity never suppresses a rule');

$key='custom_print_jobs_stuck';
$rule=$key.':Spooler';
$printSample=static fn(int $minutes,int $count)=>alerts_evaluate($pdo,1,[[$key,'Spooler',$count]],mp_t($T0,$minutes));
$printSample(0,1);
check(mp_alert_row($pdo,1,$rule)===null,'E1 one stuck-job check never opens the default alert');
$printSample(30,1);
check(mp_alert_row($pdo,1,$rule)===null,'E2 a missed check cannot sustain a prior print breach');
$printSample(45,0); $printSample(60,1);
check(mp_alert_row($pdo,1,$rule)===null,'E3 a clear check restarts the print dwell');
$jittered=static fn(int $minutes,int $count)=>alerts_evaluate($pdo,1,[[$key,'Spooler',$count]],
    gmdate('Y-m-d H:i:s',strtotime(mp_t($T0,$minutes).' UTC')-30));
$jittered(75,1);
$printAlert=mp_alert_row($pdo,1,$rule);
check($printAlert && $printAlert['severity']==='critical' && $printAlert['metric_key']===$key
    && $printAlert['instance']==='Spooler' && $printAlert['compare_op']==='gte','E4 a second breach 14 minutes 30 seconds later opens the exact alert');
$printSample(90,0);
check(mp_alert_row($pdo,1,$rule)['status']==='open','E5 one zero leaves the print alert open');
$jittered(105,0);
check(mp_alert_row($pdo,1,$rule)['status']==='resolved','E6 a second zero 14 minutes 30 seconds later clears the print alert');

$pdo->exec("INSERT INTO users VALUES(7,1,'tech',1);
    INSERT INTO agents(id,hostname) VALUES(3,'IGNORED-PC');
    INSERT INTO alert_ignores(id,tenant_id,scope,agent_id,rule_key) VALUES(1,1,'device',3,'cpu')");
alerts_evaluate($pdo,3,[['cpu','',99]],$T0);
alerts_evaluate($pdo,3,[['cpu','',98]],mp_t($T0,10));
$state = $pdo->query("SELECT * FROM alert_state WHERE agent_id=3 AND rule_key='cpu'")->fetch(PDO::FETCH_ASSOC);
check(mp_alert_count($pdo,3,'cpu')===0 && $state['breach_level']==='critical' && $state['breach_since']===$T0
    && $state['last_eval_at']===mp_t($T0,10) && (float)$state['last_val']===98.0,'F1 a standing ignore preserves sustained breach evidence without opening');
check(alert_ignore_restore($pdo,1,1,7) && mp_alert_count($pdo,3,'cpu')===0,'F2 restore does not itself open an alert');
alerts_evaluate($pdo,3,[['cpu','',99]],mp_t($T0,11));
check(mp_alert_count($pdo,3,'cpu')===1 && mp_alert_row($pdo,3,'cpu')['opened_at']===mp_t($T0,11),'F3 the next sample opens once without a second sustain window');
/* ── result ─────────────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'ALERT STATE MACHINE TESTS PASSED' : 'ALERT STATE MACHINE TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
