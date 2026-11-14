<?php
/**
 * One computer's alerts from the workspace alert list (alerts_list(..., $agentId) in lib/alerts.php, used by
 * alerts_data.php?agent_id=N for the "Open alerts on this computer" block).
 *
 * Hermetic: the REAL source of alerts_list() and alerts_active_count_for_agent() is taken from
 * lib/alerts.php and run against SQLite in memory, with a recording stand-in for the tenancy seam. No
 * database server, no configuration. Names are made up.
 *
 * What it proves:
 *   - a computer's alerts come back even when the workspace has more than 300 other active alerts that
 *     would crowd them out of the capped list (the reason the filter exists);
 *   - a computer in another workspace returns nothing, for the list and for the count, and that it is the
 *     workspace join that makes it so (drop the join's predicate and the same call leaks);
 *   - the computer id is bound as a parameter, never written into the SQL;
 *   - without a computer id the list is exactly what it was;
 *   - alerts_data.php accepts only a positive whole number and leaves network alerts out of one
 *     computer's list.
 *
 *   php portal/tests/alert_list_agent_filter_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR, "pdo_sqlite is required\n"); exit(2); }

$checks = 0;
function filter_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); ++$checks; }

// ── stand-ins the two functions call ──
$GLOBALS['test_tenant'] = 1;
$GLOBALS['test_sql'] = [];
function tenant_require(): int { return (int)$GLOBALS['test_tenant']; }
function db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    // MySQL's FIELD(value, a, b, c): the 1-based position of value in the list, 0 when it is not there.
    $pdo->sqliteCreateFunction('FIELD', static function ($value, ...$list) { $at = array_search($value, $list, true); return $at === false ? 0 : $at + 1; });
    return $pdo;
}
/** The seam: records what it was asked to prepare. (The real one also refuses SQL that names no scoped table.) */
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement { $GLOBALS['test_sql'][] = $sql; return $pdo->prepare($sql); }

// ── the real functions, from the real file ──
$source = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/alerts.php'));
foreach (['alerts_list', 'alerts_active_count_for_agent'] as $name) {
    filter_check(preg_match('/^function ' . $name . '\(.*?^}/ms', $source, $m) === 1, "lib/alerts.php defines $name()");
    eval($m[0]);
}

// ── data: two workspaces ──
$pdo = db();
$pdo->exec("
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, hostname TEXT, display_name TEXT DEFAULT '', is_archived INTEGER DEFAULT 0);
CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, username TEXT);
CREATE TABLE alerts (id INTEGER PRIMARY KEY, agent_id INTEGER, rule_key TEXT, metric_key TEXT, instance TEXT DEFAULT '', severity TEXT, status TEXT,
  threshold REAL, trigger_value REAL, last_val REAL, message TEXT, opened_at TEXT, acked_at TEXT, acked_by INTEGER, resolved_at TEXT);
INSERT INTO users VALUES (1,1,'maya.reyes'),(2,2,'morgan.ellis');
INSERT INTO agents (id,tenant_id,client_id,hostname) VALUES (10,1,1,'QUIET-PC'),(11,1,1,'BUSY-SRV-01'),(12,1,1,'BUSY-SRV-02'),(20,2,5,'OTHER-WORKSPACE-PC');
INSERT INTO alerts (id,agent_id,rule_key,metric_key,severity,status,message,opened_at,acked_at,acked_by) VALUES
  (1,10,'disk_pct:C:','disk_pct','warning','acked','Drive C: is 91% full','2026-01-05 08:00:00','2026-01-05 09:00:00',1),
  (2,10,'cpu','cpu','info','resolved','CPU above 90%','2026-01-02 08:00:00',NULL,NULL),
  (9001,20,'mem','mem','critical','open','Memory 99%','2026-11-09 10:00:00',NULL,NULL),
  (9002,20,'cpu','cpu','warning','acked','CPU 97%','2026-11-08 10:00:00','2026-11-08 11:00:00',2);
");
// 320 newer open alerts on two other computers of workspace 1: more than the cap of 300.
$insert = $pdo->prepare("INSERT INTO alerts (id,agent_id,rule_key,metric_key,severity,status,message,opened_at) VALUES (?,?,?,?,?,?,?,?)");
for ($i = 0; $i < 320; $i++) {
    $insert->execute([100 + $i, $i % 2 === 0 ? 11 : 12, 'svc_running:Service' . $i, 'svc_running', $i % 3 === 0 ? 'critical' : 'warning', 'open',
        'Service ' . $i . ' is not running', gmdate('Y-m-d H:i:s', strtotime('2026-11-10 00:00:00 UTC') - $i * 60)]);
}
$ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int)$r['id'], $rows);

// ── the problem the filter fixes: the capped workspace list does not reach the quiet computer's alert ──
$all = alerts_list('active', 300);
filter_check(count($all) === 300, 'The workspace list is capped at 300: ' . count($all));
filter_check(!in_array(1, $ids($all), true), 'A computer whose only alert is older and already being reviewed is crowded out of it');

// ── with the computer id: its alerts come back, complete, and only its own ──
$mine = alerts_list('active', 300, false, 10);
filter_check($ids($mine) === [1], 'That computer\'s open alerts come back when asked for by id: ' . json_encode($ids($mine)));
filter_check($mine[0]['acked_by_name'] === 'maya.reyes' && $mine[0]['hostname'] === 'QUIET-PC' && (int)$mine[0]['tenant_id'] === 1, 'With the same columns the list always had');
filter_check($ids(alerts_list('resolved', 300, false, 10)) === [2] && count(alerts_list('all', 300, false, 10)) === 2, 'The status choice still applies with a computer id');
filter_check(count(alerts_list('active', 300, false, 11)) === 160 && count(array_unique(array_column(alerts_list('active', 300, false, 11), 'agent_id'))) === 1, 'A busy computer gets its own 160, none of its neighbour\'s');
filter_check(alerts_active_count_for_agent(10) === 1 && alerts_active_count_for_agent(11) === 160, 'The count is of open and reviewed alerts on that computer');

// ── another workspace's computer: nothing, for the list and for the count ──
filter_check(alerts_list('active', 300, false, 20) === [] && alerts_list('all', 300, false, 20) === [], 'A computer in another workspace returns no alerts');
filter_check(alerts_active_count_for_agent(20) === 0, 'And counts as none');
filter_check(alerts_list('active', 300, false, 999999) === [] && alerts_active_count_for_agent(999999) === 0, 'So does a computer that does not exist');
$GLOBALS['test_tenant'] = 2;
filter_check($ids(alerts_list('active', 300, false, 20)) === [9001, 9002] && alerts_active_count_for_agent(20) === 2, 'Its own workspace sees them');
filter_check(alerts_list('active', 300, false, 10) === [] && alerts_active_count_for_agent(10) === 0, 'And that workspace cannot read the first one\'s computer');
$GLOBALS['test_tenant'] = 1;

// ── it is the workspace join that protects: the SQL that ran, with only that predicate removed, leaks ──
$sql = end($GLOBALS['test_sql']);
filter_check(str_contains($sql, 'JOIN agents ag ON ag.id = a.agent_id AND ag.tenant_id = ?') && str_contains($sql, 'AND a.agent_id = ?'), 'The list joins the workspace and takes the computer as a parameter');
filter_check(preg_match('/a\.agent_id\s*=\s*[0-9]/', $sql) === 0, 'The computer id is never written into the SQL');
$without = str_replace('JOIN agents ag ON ag.id = a.agent_id AND ag.tenant_id = ?', 'JOIN agents ag ON ag.id = a.agent_id AND ? IS NOT NULL', $sql);
$leak = $pdo->prepare($without); $leak->execute([1, 1, 20]);
filter_check(count($leak->fetchAll()) === 2, 'Without the workspace predicate the same call would return the other workspace\'s alerts: the join is what stops it');
filter_check(str_contains($source, "JOIN agents ag ON ag.id = a.agent_id AND ag.tenant_id = ?\n                          WHERE a.status IN('open','acked') AND a.agent_id = ?"), 'The count has the same workspace join');

// ── no computer id: exactly the list it always was ──
$GLOBALS['test_sql'] = [];
$before = alerts_list('active', 300);
filter_check(!str_contains(end($GLOBALS['test_sql']), 'a.agent_id = ?'), 'Without a computer id the SQL has no computer filter');
filter_check($ids($before) === $ids($all) && $ids(alerts_list('active', 300, false, null)) === $ids($all), 'And the rows are the same as before');

// ── the endpoint: a positive whole number only; network alerts are not a computer's ──
$endpoint = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../public/alerts_data.php'));
// Execute the endpoint's actual scope projection against both workspaces and an archived computer.
$pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', $parts));
$pdo->exec("INSERT INTO agents (id,tenant_id,client_id,hostname,is_archived) VALUES (21,1,1,'ARCHIVED-PC',1)");
filter_check(preg_match('/\$aSt = db\(\)->prepare\("(SELECT id, client_id,.*?)"\);/s', $endpoint, $scopeMatch) === 1, 'The existing computer scope includes its client id');
$scopeStatement = $pdo->prepare($scopeMatch[1]);
$scopeStatement->execute([1]);
$scopeRows = $scopeStatement->fetchAll();
filter_check($ids($scopeRows) === [11, 12, 10] && array_unique(array_column($scopeRows, 'client_id')) === [1], 'The client filter receives only non-archived computers of this workspace');
$scopeStatement->execute([2]);
filter_check($scopeStatement->fetchAll() === [['id' => 20, 'client_id' => 5, 'name' => 'OTHER-WORKSPACE-PC']], 'The other workspace receives only its own scope');
filter_check(str_contains($endpoint, '$aSt->execute([$scTid]);'), 'The scope continues to bind the current workspace');
filter_check(str_contains($endpoint, "\$agentFilter = filter_var(\$_GET['agent_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);")
    && str_contains($endpoint, "if (\$agentFilter === false) json_err('agent_id must be a positive whole number', 400);"), 'agent_id must be a positive whole number, or the request is refused');
filter_check(str_contains($endpoint, 'foreach (alerts_list($status, 300, false, $agentFilter, $clientFilter) as $r) {'), 'It is passed to the workspace-scoped list, before the cap');

// ── one client (the client filter on the Alerts page, audit D D12): the same narrowing, by client ──
$pdo->exec("INSERT INTO agents (id,tenant_id,client_id,hostname) VALUES (13,1,2,'OTHER-CLIENT-PC')");
$pdo->exec("INSERT INTO alerts (id,agent_id,rule_key,metric_key,severity,status,message,opened_at) VALUES (5000,13,'cpu','cpu','warning','open','CPU 95%','2025-01-01 00:00:00')");
filter_check(!in_array(5000, $ids(alerts_list('active', 300)), true), 'An old alert of a second client is crowded out of the capped workspace list');
filter_check($ids(alerts_list('active', 300, false, null, 2)) === [5000], 'Asked for by client, it comes back, and only that client\'s');
filter_check(count(alerts_list('active', 300, false, null, 1)) === 300 && !in_array(5000, $ids(alerts_list('active', 300, false, null, 1)), true), 'The first client gets its own, none of the second\'s');
filter_check(alerts_list('active', 300, false, null, 5) === [], 'Another workspace\'s client matches nothing');
$sqlClient = end($GLOBALS['test_sql']);
filter_check(str_contains($sqlClient, 'AND ag.client_id = ?') && preg_match('/ag\.client_id\s*=\s*[0-9]/', $sqlClient) === 0, 'The client is a parameter, never written into the SQL');
filter_check($ids(alerts_list('active', 300, false, 13, 2)) === [5000] && alerts_list('active', 300, false, 13, 1) === [], 'A computer and a client together must both match');
filter_check(str_contains($endpoint, "\$clientFilter = filter_var(\$_GET['client'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);")
    && str_contains($endpoint, 'snmp_network_alerts_list($status, 300, $clientFilter)') && str_contains($endpoint, 'snmp_network_rule_alerts_list($status,300,$clientFilter)')
    && !str_contains($endpoint, 'array_filter(snmp_network'),
    'The endpoint takes a positive whole number, and narrows network equipment alerts by their client too');
filter_check(str_contains($endpoint, 'if ($networkAlertsReady && $agentFilter === null) {') && str_contains($endpoint, 'if($networkRulesReady&&$agentFilter===null){'), 'Network alerts are left out of one computer\'s list');
filter_check(strpos($endpoint, "if (!current_user()) json_err('Unauthorized', 401);") < strpos($endpoint, "\$_GET['agent_id']"), 'Sign-in is still checked first; nothing about who may call it changed');
filter_check(str_contains($endpoint, "'agent_alert_total' => \$agentFilter !== null ? alerts_active_count_for_agent(\$agentFilter) : null,"), 'The answer says how many that computer has in all');
foreach (['0', '-3', '1.5', 'abc', '10 OR 1=1', ''] as $bad) {
    filter_check(filter_var($bad, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false, "\"$bad\" is refused");
}
filter_check(filter_var('1007', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === 1007, 'A plain id is accepted');

echo "Alert list computer filter: $checks checks passed\n";
