<?php
/** Exercise the real window editor and alert reader against an isolated SQLite database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function db(): PDO {
    global $fixture, $mwTestDb;
    return $mwTestDb ??= new PDO('sqlite:' . $fixture . '/windows.db', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
function tenant_require(): int { return 1; }
function tenant_effective(): int { return 1; }
function tenant_prepare(PDO $pdo, string $sql): PDOStatement { return $pdo->prepare(str_replace(' FOR UPDATE', '', $sql)); }
function tenant_query(PDO $pdo, string $sql, array $args): PDOStatement {
    $st = tenant_prepare($pdo, $sql);
    $st->execute($args);
    return $st;
}
function policy_agent_chain(int $id): array { return ['id' => $id]; }
function mp_active_tenant_write(PDO $pdo, int $tid, callable $run): mixed {
    $pdo->beginTransaction();
    try { $result = $run($pdo); $pdo->commit(); return $result; }
    catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}
function enforce_https(): void {}
function csrf_check(): void {}
function current_user(): array { return ['id' => 7, 'role' => $_POST['test_role'] ?? 'admin']; }
function audit(int $uid, ?int $aid, string $action, string $detail): void {
    db()->prepare('INSERT INTO audit(detail) VALUES(?)')->execute([$detail]);
}
function json_out(array $reply): never { echo json_encode([200, $reply]); exit; }
function json_err(string $error, int $status): never { echo json_encode([$status, $error]); exit; }

if ($argc === 3) {
    $fixture = $argv[1];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
    require $fixture . '/public/alerts_action.php';
    exit(2);
}
$fixture = sys_get_temp_dir() . '/mw-purpose-' . bin2hex(random_bytes(8));
mkdir($fixture . '/public', 0700, true);
mkdir($fixture . '/lib', 0700);
register_shutdown_function(static function () use ($fixture): void {
    // Windows holds the database file open until the last PDO reference is released.
    unset($GLOBALS['pdo'], $GLOBALS['mwTestDb']);
    foreach (['public', 'lib'] as $dir) {
        foreach (glob($fixture . '/' . $dir . '/*.php') as $f) unlink($f);
        rmdir($fixture . '/' . $dir);
    }
    if (is_file($fixture . '/windows.db')) unlink($fixture . '/windows.db');
    rmdir($fixture);
});
copy(__DIR__ . '/../public/alerts_action.php', $fixture . '/public/alerts_action.php');
copy(__DIR__ . '/../lib/alerts.php', $fixture . '/lib/alerts.php');
copy(__DIR__ . '/../lib/alert_rule_keys.php', $fixture . '/lib/alert_rule_keys.php');
foreach (['auth', 'bootstrap', 'policy', 'tenancy', 'snmp_network_alerts', 'snmp_network_rules', 'alert_workflow'] as $lib) {
    file_put_contents($fixture . '/lib/' . $lib . '.php', '<?php');
}
require $fixture . '/lib/alerts.php';
$pdo = db();
$pdo->exec("CREATE TABLE maintenance_windows(id INTEGER PRIMARY KEY, tenant_id INT, name TEXT, scope_type TEXT,
    scope_id INT, starts_at TEXT, ends_at TEXT, recurrence TEXT, is_enabled INT, created_by INT);
    CREATE TABLE audit(detail TEXT)");
$save = static function (array $fields) use ($fixture): array {
    $input = $fields + ['action'=>'mw_save', 'name'=>'Fixture', 'starts_at'=>'2025-01-01T00:00',
        'ends_at'=>'2025-01-01T01:00', 'recurrence'=>'none'];
    $proc = proc_open([PHP_BINARY, __FILE__, $fixture, json_encode($input, JSON_THROW_ON_ERROR)],
        [STDIN, ['pipe','w'], STDERR], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start the editor fixture');
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) throw new RuntimeException('Editor fixture failed');
    return json_decode($body, true, 16, JSON_THROW_ON_ERROR);
};
$pass = $fail = 0;
function mw_check(bool $ok, string $why): void {
    global $pass, $fail;
    if ($ok) { ++$pass; echo "PASS $why\n"; } else { ++$fail; echo "FAIL $why\n"; }
}
$at = strtotime('2025-01-01 00:10 UTC');
mw_check($save([])[0] === 200 && maintenance_active_for_agent(1, $at), 'legacy editor and alert read');
mw_check(maintenance_active_for_agent(1, $at, null, 'restart'), 'legacy window grants restart permission');
mw_check($save(['id'=>1,'purpose'=>'quiet_hours'])[0] === 200, 'explicit quiet hours on old schema');
mw_check($save(['id'=>1,'name'=>'wrong','purpose'=>'restarts_only'])[0] === 409
    && $pdo->query('SELECT name FROM maintenance_windows')->fetchColumn() === 'Fixture', 'unsupported kind leaves old row intact');
mw_check($save(['purpose'=>'restarts_only'])[0] === 409 && (int)$pdo->query('SELECT COUNT(*) FROM maintenance_windows')->fetchColumn() === 1,
    'unsupported create rolls back on the old schema');
$lastAudit = static fn() => db()->query('SELECT detail FROM audit ORDER BY rowid DESC LIMIT 1')->fetchColumn();
[, $legacy] = $save([]);
mw_check($save(['action'=>'mw_delete', 'id'=>$legacy['id']])[0] === 200 && str_contains($lastAudit(), 'quiet_hours'),
    'delete audits the default kind on the old schema');
$pdo->exec("ALTER TABLE maintenance_windows ADD COLUMN purpose TEXT NOT NULL DEFAULT 'quiet_hours'");
$kind = static fn(int $id) => tenant_query(db(), 'SELECT purpose FROM maintenance_windows WHERE id=?', [$id])->fetchColumn();
mw_check($save(['id'=>1,'purpose'=>'restarts_only'])[0] === 200 && $kind(1) === 'restarts_only', 'edit to restarts only');
mw_check($save(['id'=>1,'name'=>'Renamed'])[0] === 200 && $kind(1) === 'restarts_only'
    && str_contains($lastAudit(), 'restarts_only'), 'older editor keeps and audits the saved kind');
mw_check(!maintenance_active_for_agent(2, $at) && maintenance_active_for_agent(2, $at, null, 'restart'), 'cache quiet then restart');
mw_check(maintenance_active_for_agent(3, $at, null, 'restart') && !maintenance_active_for_agent(3, $at), 'cache restart then quiet');
$pdo->beginTransaction();
mw_check(maintenance_active_for_agent(2, $at, $at+300, 'restart') && !maintenance_active_for_agent(2, $at, $at+300),
    'locked interval keeps both meanings distinct');
mw_check(!maintenance_active_for_agent(2, $at, $at+3600, 'restart'), 'one window must cover the whole warning');
$pdo->rollBack();
foreach ([[], ['purpose'=>'quiet_hours'], ['purpose'=>'restarts_only']] as $fields) {
    [$status, $reply] = $save($fields);
    $expected = $fields['purpose'] ?? 'quiet_hours';
    mw_check($status === 200 && $kind((int)$reply['id']) === $expected && str_contains($lastAudit(), $expected),
        'create and audit ' . ($fields['purpose'] ?? 'default'));
}
mw_check(maintenance_active_for_agent(4, $at), 'a quiet window still suppresses alongside restarts only');
foreach (['', 'unknown', null, ['quiet_hours']] as $bad) {
    mw_check($save(['id'=>1, 'purpose'=>$bad])[0] === 400 && $kind(1) === 'restarts_only', 'invalid kind refused without editing');
}
mw_check($save(['id'=>1,'purpose'=>'quiet_hours','test_role'=>'tech'])[0] === 403 && $kind(1) === 'restarts_only', 'editor stays admin only');
$pdo->exec("INSERT INTO maintenance_windows(id,tenant_id,purpose) VALUES(99,2,'restarts_only')");
mw_check($save(['id'=>99,'purpose'=>'quiet_hours'])[0] === 404 && $kind(99) === 'restarts_only', 'foreign window cannot be changed');
mw_check($save(['id'=>1,'purpose'=>'quiet_hours'])[0] === 200 && $kind(1) === 'quiet_hours'
    && str_contains($lastAudit(), 'quiet_hours'), 'editing back to quiet hours updates the audit');
$pdo->exec("UPDATE maintenance_windows SET is_enabled=0 WHERE id<>1; UPDATE maintenance_windows SET purpose='damaged' WHERE id=1");
mw_check(maintenance_active_for_agent(5, $at) && !maintenance_active_for_agent(5, $at, null, 'restart'),
    'unknown stored kind suppresses alerts and cannot grant a restart');
[, $deletable] = $save(['purpose'=>'restarts_only']);
$delete = ['action'=>'mw_delete', 'id'=>$deletable['id']];
mw_check($save($delete)[0] === 200 && $kind($deletable['id']) === false && str_contains($lastAudit(), 'restarts_only'),
    'delete audits the removed restarts-only kind');
$auditCount = static fn() => (int)db()->query('SELECT COUNT(*) FROM audit')->fetchColumn();
$before = $auditCount();
mw_check($save($delete)[0] === 200 && $save(['action'=>'mw_delete', 'id'=>99])[0] === 200
    && $kind(99) === 'restarts_only' && $auditCount() === $before, 'repeated and foreign deletes stay idempotent');
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
