<?php
/** Exercise the real schedule save and approved enable paths against an in-memory SQLite database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$root = sys_get_temp_dir() . '/mp-print-schedule-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new RuntimeException('Cannot create schedule fixture');
$libs = ['scripts.php', 'script_catalog.php', 'automation_approval.php'];
register_shutdown_function(static function () use ($root, $libs): void {
    foreach (array_merge($libs, ['bootstrap.php']) as $file) {
        if (is_file($root . '/' . $file)) unlink($root . '/' . $file);
    }
    rmdir($root);
});
file_put_contents($root . '/bootstrap.php', '<?php'); // The fixture supplies db(), cfg() and tenant 1 below.
foreach ($libs as $file) {
    if (!copy(__DIR__ . '/../lib/' . $file, $root . '/' . $file)) throw new RuntimeException('Cannot copy ' . $file);
}
require $root . '/scripts.php';
require $root . '/automation_approval.php';

function db(): PDO { return $GLOBALS['scheduleDb']; }
function cfg(string $key, mixed $default = null): mixed {
    return $key === 'automation' ? ['scheduled_enabled' => $GLOBALS['masterOn']] : $default;
}
function tenant_require(): int { return 1; }
function tenant_prepare(PDO $pdo, string $sql): PDOStatement {
    // SQLite uses a database transaction in place of MySQL's row-lock clause.
    return $pdo->prepare(str_replace(' FOR UPDATE', '', $sql));
}
function tenant_query(PDO $pdo, string $sql, array $params): PDOStatement {
    $st = tenant_prepare($pdo, $sql);
    $st->execute($params);
    return $st;
}
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

// The page now takes the same tenant lock as the dispatcher. SQLite serializes writes at database level.
$scheduleDb = new class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);
    }
};
$masterOn = true;
$scheduleDb->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY,status TEXT); INSERT INTO tenants VALUES (1,'active')");
$scheduleDb->exec('CREATE TABLE scripts (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, body TEXT, catalog_key TEXT, catalog_revision TEXT, catalog_imported_at TEXT)');
$scheduleDb->exec('CREATE TABLE script_schedules (id INTEGER PRIMARY KEY, tenant_id INTEGER, script_id INTEGER, name TEXT, scope_type TEXT,
    scope_id INTEGER, recurrence TEXT, at_time TEXT, dow INTEGER, interval_min INTEGER, is_enabled INTEGER, created_by INTEGER)');
$scheduleDb->exec('CREATE TABLE automation_approval_decisions (id INTEGER PRIMARY KEY, tenant_id INTEGER, subject_type TEXT,
    subject_id INTEGER, fingerprint TEXT, decision TEXT)');
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
$entry = $catalog['diag_print_jobs_stuck'];
$insert = $scheduleDb->prepare('INSERT INTO scripts VALUES (?,1,?,?,?,?,?)');
$insert->execute([1,'Renamed diagnostic',$entry['body'],null,null,null]);
$insert->execute([2,'Other script','Write-Output 42',null,null,null]);
$insert->execute([3,$entry['name'],$entry['body'].' ',$entry['key'],mp_catalog_revision($entry),'2026-11-01 00:00:00']);
$note = schedule_print_check_cadence_note($entry['body']);
check(is_string($note) && str_contains($note, '15 minutes')
    && mp_catalog_schedule_hint($entry['category'], $entry['key']) === ['recurrence'=>'interval','interval_min'=>15],
    'The message and catalog hint must both say 15 minutes');

$save = static fn(int $script, string $rec, mixed $minutes, int $id = 0): array => schedule_save([
    'id'=>$id, 'script_id'=>$script, 'name'=>'Test schedule', 'scope_type'=>'global', 'recurrence'=>$rec, 'interval_min'=>$minutes,
], 1);
$count = static fn(): int => (int)db()->query('SELECT COUNT(*) FROM script_schedules')->fetchColumn();
foreach ([['interval',0],['interval',-1],['interval',null],['interval',16],['daily',15],['weekly',15]] as [$rec,$minutes]) {
    check($save(1,$rec,$minutes) === ['ok'=>false,'error'=>$note] && $count() === 0, 'Invalid cadence must refuse the insert');
}
$saved = $save(1,'interval','15');
check($saved['ok'] && $save(1,'interval',1)['ok'], 'Both ends of the permitted interval save');
$id = $saved['id'];
$row = static fn(int $id): array => mp_lock_row(db(),'script_schedules',$id);
check($save(1,'interval',16,$id) === ['ok'=>false,'error'=>$note] && (int)$row($id)['interval_min'] === 15, 'Refused edit preserves 15 minutes');

$approve = static function (int $id): void {
    $schedule = mp_lock_row(db(),'script_schedules',$id);
    $script = script_get((int)$schedule['script_id']);
    $insert = db()->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision) VALUES(1,?,?,?,'approved')");
    $insert->execute(['script',$script['id'],mp_locked_fingerprint('script',$script,null)]);
    $insert->execute(['schedule',$id,mp_locked_fingerprint('schedule',$schedule,$script)]);
};
foreach ([2,3] as $scriptId) {
    $ordinary = $save($scriptId,'interval',60);
    check($ordinary['ok'], 'An unrelated body or a one-byte edit saves at 60 minutes');
    $approve($ordinary['id']);
    check(schedule_set_enabled($ordinary['id'],true)['ok'] && (int)$row($ordinary['id'])['is_enabled'] === 1,
        'The unrelated or one-byte-edited script enables normally');
}
$approve($id);
check(schedule_set_enabled($id,true)['ok'] && (int)$row($id)['is_enabled'] === 1, 'The approved 15-minute check turns on');
$legacy = db()->prepare('UPDATE script_schedules SET recurrence=?,interval_min=? WHERE id=?');
foreach ([['interval',16],['daily',null],['weekly',null],['interval',0]] as [$rec,$minutes]) {
    $legacy->execute([$rec,$minutes,$id]);
    $approve($id); // A current approval must reach the cadence check, even for a row already on.
    $wasOn = (int)$row($id)['is_enabled'];
    $result = schedule_set_enabled($id,true);
    check(!$result['ok'] && !$result['changed'] && $result['error'] === $note && (int)$row($id)['is_enabled'] === $wasOn,
        'Enabling an invalid legacy row returns the cadence error without changing its state');
    $masterOn = false;
    check(schedule_set_enabled($id,false)['ok'] && (int)$row($id)['is_enabled'] === 0, 'An invalid legacy schedule can always be turned off');
    $masterOn = true;
}
echo "PASS print schedule cadence at save and enable\n";
