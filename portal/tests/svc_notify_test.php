<?php
/**
 * Milepost — Phase 8.1 (Path B) svc emission. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/svc_notify_test.php
 *
 * Covers lib/svc_notify.php:
 *   A. Pure seams — svc_build_payload (wire shape, occurred_at selection, fallback),
 *      svc_sign_request (byte-compatible with Safeharbor lib/svc_auth.php's verifier),
 *      svc_backoff_minutes (1/5/15 schedule).
 *   B. DB seams on an in-memory SQLite PDO (skipped loudly if pdo_sqlite is absent):
 *      enqueue stores a FROZEN payload and never throws; dispatch marks delivered on
 *      2xx, backs off 1/5/15 on failure, dead-letters at max_attempts, and the stub
 *      sender receives the exact stored payload bytes.
 *
 * lib/svc_notify.php requires bootstrap.php, which requires a config/config.php — so
 * the test stands up a THROWAWAY config at that path (backing up any real one and
 * restoring it on shutdown) with a dummy db block that is never connected (every
 * function under test takes its PDO as a parameter).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$cfgPath = __DIR__ . '/../config/config.php';
$backup  = null;
if (file_exists($cfgPath)) { $backup = $cfgPath . '.svctest-bak-' . getmypid(); rename($cfgPath, $backup); }
register_shutdown_function(static function () use ($cfgPath, $backup): void {
    if (is_file($cfgPath)) @unlink($cfgPath);
    if ($backup !== null && is_file($backup)) rename($backup, $cfgPath);
});

$TESTCONFIG = [
    'db'  => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused'],  // never connected
    'svc' => [
        'enabled'     => true,
        'endpoint'    => 'https://safeharbor.example.invalid/api/svc/alerts.php',
        'service'     => 'milepost',
        'hmac_secret' => 'EXAMPLE_SVC_HMAC_SECRET',
    ],
];
file_put_contents($cfgPath, '<?php return ' . var_export($TESTCONFIG, true) . ';' . "\n");

// mbstring polyfills (bootstrap.php calls mb_internal_encoding() at load).
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return $e === null ? 'UTF-8' : true; } }
if (!function_exists('mb_strlen'))   { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))   { function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$len); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }

require_once __DIR__ . '/../lib/svc_notify.php';

/* Phase 7 / Slice B: the enqueue join and the outbox drain run through the tenancy seam, and the
   drain's driving read is bounded to the bound tenant — this suite therefore binds tenant 1,
   exactly as every production caller does (the svc ingest path binds the device's tenant; the
   cron loop binds the tenant it is visiting). */
tenant_bind(MP_SINGLE_TENANT_ID);

$PASS = 0; $FAIL = 0; $SKIP = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "ok   {$name}\n"; }
    else       { $FAIL++; echo "FAIL {$name}\n"; }
}
function skip(string $name): void
{
    global $SKIP;
    $SKIP++;
    echo "skip {$name}\n";
}

/* ── A. Pure seams ─────────────────────────────────────────────────────── */

$ROW = [
    'id'           => 42,
    'agent_id'     => 7,
    'rule_key'     => 'disk_free',
    'metric_key'   => 'disk.percent_free',
    'instance'     => 'C:',
    'severity'     => 'critical',
    'message'      => 'C: free space 4.1% (threshold 10%)',
    'opened_at'    => '2026-07-28 10:41:00',
    'resolved_at'  => '2026-07-28 11:03:00',
    'hostname'     => 'ACME-DC01',
    'display_name' => 'Acme DC (primary)',
    'client_name'  => 'Acme Dental',
];

$p = svc_build_payload($ROW, 'opened');
t('payload_opened_event_and_key', $p !== null && $p['event'] === 'opened' && $p['external_key'] === 'alert:42');
t('payload_opened_occurred_at', $p['occurred_at'] === gmdate('c', strtotime('2026-07-28 10:41:00 UTC')));
t('payload_client_name', $p['client']['name'] === 'Acme Dental');
// S11: customer_id is always present. Only a lowercase UUIDv4 is sent; anything else is null,
// which Safeharbor reads as "no id" and routes by name as before.
t('payload_customer_id_null_without_binding', array_key_exists('customer_id', $p['client']) && $p['client']['customer_id'] === null);
foreach (['3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b' => '3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b',
          '3F2B8C1E-5A4D-4E6F-9B7A-1C2D3E4F5A6B' => null, '3f2b8c1e-5a4d-1e6f-9b7a-1c2d3e4f5a6b' => null,
          "3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b\n" => null, '' => null] as $stored => $sent) {
    $withId = svc_build_payload($ROW + ['suite_customer_id' => (string)$stored], 'resolved');
    t('payload_customer_id_' . bin2hex(substr((string)$stored, 0, 4)) . '_' . strlen((string)$stored), $withId['client']['customer_id'] === $sent);
}
t('payload_endpoint_fields', $p['endpoint']['hostname'] === 'ACME-DC01' && $p['endpoint']['display_name'] === 'Acme DC (primary)');
t('payload_alert_fields', $p['alert']['rule_key'] === 'disk_free' && $p['alert']['metric_key'] === 'disk.percent_free'
    && $p['alert']['instance'] === 'C:' && $p['alert']['severity'] === 'critical'
    && $p['alert']['message'] === 'C: free space 4.1% (threshold 10%)');

$p = svc_build_payload($ROW, 'resolved');
t('payload_resolved_uses_resolved_at', $p !== null && $p['occurred_at'] === gmdate('c', strtotime('2026-07-28 11:03:00 UTC')));

t('payload_rejects_out_of_contract_event', svc_build_payload($ROW, 'escalate') === null);

$noWhen = $ROW; unset($noWhen['opened_at']);
$before = time() - 2;
$p = svc_build_payload($noWhen, 'opened');
$after = time() + 2;
t('payload_missing_occurred_falls_back_to_now', $p !== null && strtotime($p['occurred_at']) >= $before && strtotime($p['occurred_at']) <= $after);

// Signature must verify under Safeharbor's algorithm: HMAC_SHA256(secret, "{ts}\n{body}"), hash_equals.
$body = (string)json_encode($p, JSON_UNESCAPED_SLASHES);
$sig  = svc_sign_request($body, 'EXAMPLE_SVC_HMAC_SECRET', 1785283200);
$expect = hash_hmac('sha256', "1785283200\n" . $body, 'EXAMPLE_SVC_HMAC_SECRET');
t('sign_matches_safeharbor_verifier', hash_equals($expect, $sig['signature']) && $sig['timestamp'] === '1785283200');
t('sign_tamper_rejected', !hash_equals($expect, hash_hmac('sha256', "1785283200\n" . $body . ' ', 'EXAMPLE_SVC_HMAC_SECRET')));
t('sign_wrong_secret_rejected', !hash_equals($expect, hash_hmac('sha256', "1785283200\n" . $body, 'EXAMPLE_WRONG_SVC_SECRET')));

t('backoff_first_retry_1m', svc_backoff_minutes(1) === 1);
t('backoff_second_retry_5m', svc_backoff_minutes(2) === 5);
t('backoff_third_retry_15m', svc_backoff_minutes(3) === 15);
t('backoff_stays_15m', svc_backoff_minutes(9) === 15);
t('backoff_zero_guard', svc_backoff_minutes(0) === 1);

/* ── B. DB seams — MP_TEST_DSN selects the driver ────────────────────────
   Default: in-memory SQLite when pdo_sqlite is available. On the real
   stack (no sqlite), pass a MySQL scratch database — this ALSO executes
   the REAL migration DDL for svc_outbox:
     MP_TEST_DSN="mysql:host=127.0.0.1;dbname=milepost_test;charset=utf8mb4" \
     MP_TEST_DB_USER=<app-user> MP_TEST_DB_PASS=<app-pass> \
       php portal/tests/svc_notify_test.php
   ─────────────────────────────────────────────────────────────────────── */

$dsn  = getenv('MP_TEST_DSN') ?: (in_array('sqlite', PDO::getAvailableDrivers(), true) ? 'sqlite::memory:' : null);
$dbu  = getenv('MP_TEST_DB_USER') ?: null;
$dbp  = getenv('MP_TEST_DB_PASS') ?: null;
$skipNames = ['enqueue_disabled_noop','enqueue_stores_frozen_payload','enqueue_bad_alert_noop_no_throw',
              'enqueue_out_of_contract_event_noop','dispatch_success_marks_delivered','dispatch_backs_off_1m',
              'dispatch_backoff_progression','dispatch_dead_letter','dispatch_skips_future','dispatch_sender_gets_exact_bytes'];

if ($dsn === null) {
    foreach ($skipNames as $n) {
        skip($n . ' (no MP_TEST_DSN, pdo_sqlite unavailable)');
    }
} else {
    $pdo = new PDO($dsn, $dbu, $dbp, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $isMysql = str_starts_with($dsn, 'mysql:');
    if ($isMysql) {
        // Scratch rebuild: stub parents (minimal columns for the join) + the
        // REAL migration DDL for svc_outbox, lifted out of the migration file.
        foreach (['alert_ignores', 'svc_outbox', 'alerts', 'agents', 'clients', 'tenants'] as $tbl) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $tbl . '`');
        }
        $mig = (string)file_get_contents(__DIR__ . '/../db/migrations/2026-07-28_svc_outbox.sql');
        if (!preg_match('/CREATE TABLE IF NOT EXISTS svc_outbox.*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s', $mig, $m)) {
            echo "FAIL could not lift svc_outbox DDL from migration\n";
            exit(1);
        }
        $pdo->exec($m[0]);
        // The lifted DDL predates T-2; production gained svc_outbox.tenant_id there (NOT NULL
        // DEFAULT 1), and T-5's enqueue names it. Mirror the live shape.
        $pdo->exec('ALTER TABLE svc_outbox ADD COLUMN tenant_id INT NOT NULL DEFAULT 1');
        // clients.tenant_id mirrors the live T-2 shape too (NOT NULL DEFAULT 1): T-7 predicates the
        // enqueue join on it, and a fixture without the column fails the join, not the contract.
        $pdo->exec("CREATE TABLE tenants (id INT PRIMARY KEY, status VARCHAR(16) NOT NULL) ENGINE=InnoDB");
        // S11: the enqueue join also selects clients.suite_customer_id (live since 2026-08-26).
        $pdo->exec('CREATE TABLE clients (id INT PRIMARY KEY, name VARCHAR(128), tenant_id INT NOT NULL DEFAULT 1, suite_customer_id CHAR(36) NULL) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE agents (id INT PRIMARY KEY, client_id INT, hostname VARCHAR(128), display_name VARCHAR(128), tenant_id INT NOT NULL DEFAULT 1) ENGINE=InnoDB');
        $pdo->exec("CREATE TABLE alerts (id BIGINT PRIMARY KEY, agent_id INT, rule_key VARCHAR(80), metric_key VARCHAR(40),
                        `instance` VARCHAR(64), severity VARCHAR(16), message VARCHAR(255),
                        opened_at DATETIME NULL, resolved_at DATETIME NULL) ENGINE=InnoDB");
    } else {
        $pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, status TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, name TEXT, tenant_id INTEGER NOT NULL DEFAULT 1, suite_customer_id TEXT NULL)');
        $pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, client_id INTEGER, hostname TEXT, display_name TEXT, tenant_id INTEGER NOT NULL DEFAULT 1)');
        $pdo->exec("CREATE TABLE alerts (id INTEGER PRIMARY KEY, agent_id INTEGER, rule_key TEXT, metric_key TEXT,
                        instance TEXT, severity TEXT, message TEXT, opened_at TEXT, resolved_at TEXT)");
        $pdo->exec("CREATE TABLE svc_outbox (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        tenant_id INTEGER NOT NULL DEFAULT 1,
                        alert_id INTEGER NOT NULL,
                        event TEXT NOT NULL,
                        payload_json TEXT NOT NULL,
                        attempts INTEGER NOT NULL DEFAULT 0,
                        max_attempts INTEGER NOT NULL DEFAULT 10,
                        last_error TEXT NOT NULL DEFAULT '',
                        next_attempt_at TEXT NOT NULL,
                        delivered_at TEXT NULL,
                        created_at TEXT NOT NULL DEFAULT '')");
    }
    $pdo->exec('CREATE TABLE alert_ignores (id INT PRIMARY KEY,tenant_id INT,scope VARCHAR(12),agent_id INT,client_id INT,alert_id INT,rule_key VARCHAR(190),restored_at VARCHAR(30))');
    $pdo->exec("INSERT INTO tenants (id, status) VALUES (1, 'active')");
    $pdo->exec("INSERT INTO clients (id, name, suite_customer_id) VALUES (1, 'Acme Dental', '3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b')");
    $pdo->exec("INSERT INTO agents (id, client_id, hostname, display_name) VALUES (7, 1, 'ACME-DC01', 'Acme DC (primary)')");
    $pdo->exec("INSERT INTO alerts (id, agent_id, rule_key, metric_key, instance, severity, message, opened_at, resolved_at)
                VALUES (42, 7, 'disk_free', 'disk.percent_free', 'C:', 'critical', 'C: free space 4.1% (threshold 10%)',
                        '2026-07-28 10:41:00', NULL)");

    $count = static function () use ($pdo): int {
        return (int)$pdo->query('SELECT COUNT(*) FROM svc_outbox')->fetchColumn();
    };

    // Kill switch: disabled = literally nothing happens.
    $CONFIG['svc']['enabled'] = false;
    svc_notify_alert_event($pdo, 42, 'opened');
    t('enqueue_disabled_noop', $count() === 0);
    $CONFIG['svc']['enabled'] = true;

    svc_notify_alert_event($pdo, 42, 'opened');
    t('enqueue_stores_frozen_payload', $count() === 1);
    $row = $pdo->query('SELECT * FROM svc_outbox')->fetch();
    $payload = json_decode((string)$row['payload_json'], true);
    t('enqueued_payload_decodes_to_contract', is_array($payload) && $payload['event'] === 'opened'
        && $payload['external_key'] === 'alert:42' && $payload['client']['name'] === 'Acme Dental');
    // S11: the id Safeharbor routes by is read from the client row and frozen with the payload.
    t('enqueued_payload_carries_customer_id', ($payload['client'] ?? null)
        === ['name' => 'Acme Dental', 'customer_id' => '3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b']);
    t('enqueued_due_immediately', abs(strtotime($row['next_attempt_at'] . ' UTC') - time()) < 5
        && (int)$row['attempts'] === 0 && $row['delivered_at'] === null);

    svc_notify_alert_event($pdo, 999, 'opened');   // unknown alert id: quiet no-op, never throws
    t('enqueue_bad_alert_noop_no_throw', $count() === 1);
    svc_notify_alert_event($pdo, 42, 'escalate');  // out-of-contract event: never enqueued
    t('enqueue_out_of_contract_event_noop', $count() === 1);

    // Dispatch — success path.
    $captured = [];
    $sender = static function (string $rawBody, ?string &$err) use (&$captured): bool {
        $captured[] = $rawBody;
        return true;
    };
    $r = svc_dispatch_due($pdo, 10, $sender);
    t('dispatch_success_marks_delivered', $r['sent'] === 1 && $r['due'] === 1
        && $pdo->query('SELECT delivered_at FROM svc_outbox WHERE id = 1')->fetchColumn() !== null);
    t('dispatch_sender_gets_exact_bytes', ($captured[0] ?? null) === (string)$row['payload_json']);
    t('dispatch_delivered_row_not_redrained', svc_dispatch_due($pdo, 10, $sender)['due'] === 0);

    // Dispatch — failure + backoff progression.
    $fail = static function (string $rawBody, ?string &$err): bool { $err = 'http 500: boom'; return false; };
    svc_notify_alert_event($pdo, 42, 'opened');    // id 2
    $r = svc_dispatch_due($pdo, 10, $fail);
    $row2 = $pdo->query('SELECT * FROM svc_outbox WHERE id = 2')->fetch();
    t('dispatch_backs_off_1m', $r['failed'] === 1 && (int)$row2['attempts'] === 1
        && abs(strtotime($row2['next_attempt_at'] . ' UTC') - (time() + 60)) < 5
        && str_contains((string)$row2['last_error'], '500'));

    $pdo->exec("UPDATE svc_outbox SET next_attempt_at = '2000-01-01 00:00:00', attempts = 1 WHERE id = 2");
    svc_dispatch_due($pdo, 10, $fail);
    $row2 = $pdo->query('SELECT next_attempt_at FROM svc_outbox WHERE id = 2')->fetch();
    t('dispatch_backoff_progression', abs(strtotime($row2['next_attempt_at'] . ' UTC') - (time() + 300)) < 5);

    // Dispatch — dead-letter at max_attempts.
    $pdo->exec("UPDATE svc_outbox SET attempts = 9, max_attempts = 10, next_attempt_at = '2000-01-01 00:00:00' WHERE id = 2");
    $r = svc_dispatch_due($pdo, 10, $fail);
    t('dispatch_dead_letter', $r['dead'] === 1 && (int)$pdo->query('SELECT attempts FROM svc_outbox WHERE id = 2')->fetchColumn() === 10);
    t('dispatch_dead_row_never_redrained', svc_dispatch_due($pdo, 10, $fail)['due'] === 0);

    // Dispatch — future rows are not due.
    svc_notify_alert_event($pdo, 42, 'opened');    // id 3
    $pdo->exec("UPDATE svc_outbox SET next_attempt_at = '2999-01-01 00:00:00' WHERE id = 3");
    t('dispatch_skips_future', svc_dispatch_due($pdo, 10, $fail)['due'] === 0);

    // An operator decision suppresses both already queued and future opening-ticket deliveries.
    $pdo->exec("UPDATE svc_outbox SET next_attempt_at='2000-01-01 00:00:00' WHERE id=3");
    $pdo->exec("INSERT INTO alert_ignores VALUES(1,1,'device',7,NULL,NULL,'disk_free',NULL)");
    $before=count($captured);
    svc_dispatch_due($pdo,10,$sender);
    $ignored=$pdo->query('SELECT * FROM svc_outbox WHERE id=3')->fetch();
    t('ignore_prevents_queued_sender',count($captured)===$before);
    t('ignore_is_terminal_without_false_delivery',$ignored['delivered_at']===null && (int)$ignored['attempts']===(int)$ignored['max_attempts'] && $ignored['last_error']==='Ignored by operator');
    svc_notify_alert_event($pdo,42,'opened');
    t('ignore_prevents_new_opening_delivery',$count()===3);
    $pdo->exec("UPDATE alerts SET resolved_at='2026-09-22 12:00:00' WHERE id=42");
    svc_notify_alert_event($pdo,42,'resolved');
    $resolved=svc_dispatch_due($pdo,10,$sender);
    t('ignore_keeps_existing_ticket_resolution',$resolved['sent']===1 && count($captured)===$before+1);
    $pdo->exec("UPDATE alert_ignores SET restored_at='2026-09-22 12:01:00' WHERE id=1");
    svc_notify_alert_event($pdo,42,'opened');
    t('restore_allows_new_opening_delivery',$count()===5);
}

echo "---\n{$PASS} passed, {$FAIL} failed, {$SKIP} skipped\n";
exit($FAIL > 0 ? 1 : 0);
