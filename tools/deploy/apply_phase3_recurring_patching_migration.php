<?php
/** Protected applier/verifier for recurring patch schedules and post-restart scan linkage. CLI only. */
declare(strict_types=1);

const MP_MIG_ID = 'phase3_recurring_patching';
const MP_MIG_TABLE = 'patch_rollout_schedules';
const MP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql';
const MP_MIG_EXEC_SHA256 = '243d5d1fe69f5c3b4c31663ad14e062ffa5f69b32dcc8b6d116914d3283f2f82';
const MP_MIG_FULL_SHA256 = 'e152e81fec1898f6d1255939f63bf3a9c85faf902ab75cf0cb084db5bfa44837';
const MP_MIG_MODE = '100644';
const MP_MIG_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MIG_ADVISORY_LOCK = 'milepost:migration:phase3_recurring_patching';

function mp_fail(string $reason): void { fwrite(STDERR, "migration applier: $reason\n"); exit(1); }
function mp_emit(array $value): void { echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n"; exit(0); }
function mp_norm_type(string $type): string {
    $type = strtolower(trim($type));
    return (string)preg_replace('/^(int|integer|bigint|mediumint|smallint)\(\d+\)/', '$1', $type);
}
function mp_norm_default($value): ?string {
    return $value === null ? null : strtolower(trim((string)$value, '()'));
}
function mp_column_matches(?array $actual, array $expected): bool {
    if ($actual === null) return false;
    if (mp_norm_type((string)($actual['column_type'] ?? '')) !== mp_norm_type((string)$expected['type'])) return false;
    if ((bool)($actual['nullable'] ?? true) !== (bool)$expected['nullable']) return false;
    if (mp_norm_default($actual['default'] ?? null) !== mp_norm_default($expected['default'] ?? null)) return false;
    if (array_key_exists('extra', $expected)
        && strtolower(trim((string)($actual['extra'] ?? ''))) !== strtolower(trim((string)$expected['extra']))) return false;
    if (isset($expected['after']) && strtolower((string)($actual['previous'] ?? '')) !== strtolower((string)$expected['after'])) return false;
    if (isset($expected['collation'])
        && strtolower((string)($actual['collation'] ?? '')) !== strtolower((string)$expected['collation'])) return false;
    return true;
}

/** @return array<string,array<string,mixed>> */
function mp_expected_schedule_columns(): array {
    return [
        'id' => ['type'=>'int unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
        'tenant_id' => ['type'=>'int unsigned','nullable'=>false,'default'=>null],
        'name' => ['type'=>'varchar(128)','nullable'=>false,'default'=>'','collation'=>'utf8mb4_bin'],
        'scope_type' => ['type'=>"enum('global','client','site','group','device')",'nullable'=>false,'default'=>'global','collation'=>'utf8mb4_bin'],
        'scope_id' => ['type'=>'int unsigned','nullable'=>true,'default'=>null],
        'window_id' => ['type'=>'int unsigned','nullable'=>true,'default'=>null],
        'ring_order' => ['type'=>'json','nullable'=>false,'default'=>null],
        'recurrence' => ['type'=>"enum('daily','weekly','monthly')",'nullable'=>false,'default'=>'monthly','collation'=>'utf8mb4_bin'],
        'at_time' => ['type'=>'time','nullable'=>false,'default'=>'03:00:00'],
        'dow' => ['type'=>'tinyint unsigned','nullable'=>true,'default'=>null],
        'dom' => ['type'=>'tinyint unsigned','nullable'=>true,'default'=>null],
        'advance_after_min' => ['type'=>'int unsigned','nullable'=>false,'default'=>'1440'],
        'max_failure_pct' => ['type'=>'decimal(5,2)','nullable'=>false,'default'=>'20.00'],
        'is_enabled' => ['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
        'enabled_at' => ['type'=>'datetime','nullable'=>true,'default'=>null],
        'last_run_at' => ['type'=>'datetime','nullable'=>true,'default'=>null],
        'created_by' => ['type'=>'int unsigned','nullable'=>true,'default'=>null],
        'created_at' => ['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp','extra'=>'default_generated'],
        'updated_at' => ['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp','extra'=>'default_generated on update current_timestamp'],
    ];
}

function mp_exec_section(string $sql): string {
    $pos = strpos($sql, MP_MIG_START_MARKER);
    return $pos === false ? '' : substr($sql, $pos);
}
function mp_exec_section_sha(string $sql): string {
    $exec = mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}
/** @return list<string> */
function mp_split_statements(string $sql): array {
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}
/** @param list<string> $statements */
function mp_payload_shape_valid(array $statements): bool {
    return count($statements) === 5
        && $statements[0] === rtrim(MP_MIG_START_MARKER, ';')
        && str_starts_with($statements[1], "SET time_zone = '+00:00'")
        && str_contains($statements[2], 'CREATE TABLE IF NOT EXISTS patch_rollout_schedules')
        && str_contains($statements[3], 'ALTER TABLE patch_rollouts')
        && str_contains($statements[3], 'ADD COLUMN schedule_id')
        && str_contains($statements[3], 'ADD UNIQUE KEY uq_prollout_schedule_slot')
        && str_contains($statements[4], 'ALTER TABLE patch_rollout_targets')
        && str_contains($statements[4], 'ADD COLUMN reboot_scan_job_id');
}

/** @return array<string,mixed> */
function mp_load_db_config(string $portalRoot): array {
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mp_fail('config.php not found under the portal root');
    $config = require $path;
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) mp_fail('config.php has no db section');
    foreach (['host','name','user','pass'] as $key) if (!array_key_exists($key, $config['db'])) mp_fail('config.php db section is incomplete');
    return $config['db'];
}
function mp_connect(array $db): PDO {
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}", $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) { mp_fail('database connection failed'); }
}
function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() > 0;
}
function mp_table_collation(PDO $pdo, string $schema, string $table): string {
    $st = $pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return strtolower((string)$st->fetchColumn());
}
/** @return array<string,array<string,mixed>> */
function mp_columns(PDO $pdo, string $schema, string $table): array {
    $st = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME,ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    $out=[]; $previous='';
    foreach ($st->fetchAll() as $row) {
        $name=(string)$row['COLUMN_NAME'];
        $out[$name]=[
            'column_type'=>strtolower((string)$row['COLUMN_TYPE']),
            'nullable'=>strcasecmp((string)$row['IS_NULLABLE'],'YES')===0,
            'default'=>$row['COLUMN_DEFAULT'],
            'extra'=>strtolower(trim((string)$row['EXTRA'])),
            'collation'=>strtolower((string)($row['COLLATION_NAME'] ?? '')),
            'previous'=>$previous,
        ];
        $previous=$name;
    }
    return $out;
}
/** @return array<string,array{columns:list<string>,unique:bool}> */
function mp_indexes(PDO $pdo, string $schema, string $table): array {
    $st=$pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,SEQ_IN_INDEX,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) {
        $name=(string)$row['INDEX_NAME'];
        $out[$name]['columns'][]=(string)$row['COLUMN_NAME'];
        $out[$name]['unique']=(int)$row['NON_UNIQUE']===0;
    }
    return $out;
}
/** @return array<string,array{0:string,1:string,2:string,3:string}> */
function mp_foreign_keys(PDO $pdo, string $schema, string $table): array {
    $st=$pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL');
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) $out[(string)$row['CONSTRAINT_NAME']]=[(string)$row['COLUMN_NAME'],(string)$row['REFERENCED_TABLE_NAME'],(string)$row['REFERENCED_COLUMN_NAME'],strtoupper((string)$row['DELETE_RULE'])];
    return $out;
}
function mp_advisory_lock_acquire(PDO $pdo): bool {
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_MIG_ADVISORY_LOCK]) && (int)$st->fetchColumn()===1;
}
function mp_advisory_lock_release(PDO $pdo): void {
    try { $st=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_MIG_ADVISORY_LOCK]); } catch (Throwable $e) { }
}

/** @return array<string,mixed> */
function mp_snapshot(PDO $pdo, string $schema): array {
    $m=[]; $drift=false;
    $scheduleExists=mp_table_exists($pdo,$schema,MP_MIG_TABLE);
    $scheduleOk=false; $rows=null;
    if ($scheduleExists) {
        $rows=(int)$pdo->query('SELECT COUNT(*) FROM `' . MP_MIG_TABLE . '`')->fetchColumn();
        if (mp_table_collation($pdo,$schema,MP_MIG_TABLE)!=='utf8mb4_bin') $m[]='schedule table collation mismatch';
        $columns=mp_columns($pdo,$schema,MP_MIG_TABLE); $expected=mp_expected_schedule_columns();
        if (array_keys($columns)!==array_keys($expected)) $m[]='schedule column set or order mismatch';
        foreach ($expected as $name=>$spec) if (!mp_column_matches($columns[$name] ?? null,$spec)) $m[]="schedule column $name mismatch";
        $indexes=mp_indexes($pdo,$schema,MP_MIG_TABLE);
        $expectedIndexes=[
            'PRIMARY'=>[['id'],true],
            'idx_prsched_due'=>[['tenant_id','is_enabled','recurrence'],false],
            'fk_prsched_window'=>[['window_id'],false],
            'fk_prsched_user'=>[['created_by'],false],
        ];
        ksort($indexes); ksort($expectedIndexes);
        if (array_keys($indexes)!==array_keys($expectedIndexes)) $m[]='schedule index set mismatch';
        foreach ($expectedIndexes as $name=>$spec) if (!isset($indexes[$name]) || $indexes[$name]['columns']!==$spec[0] || $indexes[$name]['unique']!==$spec[1]) $m[]="schedule index $name mismatch";
        $fks=mp_foreign_keys($pdo,$schema,MP_MIG_TABLE);
        $expectedFks=[
            'fk_prsched_tenant'=>['tenant_id','tenants','id','CASCADE'],
            'fk_prsched_window'=>['window_id','maintenance_windows','id','SET NULL'],
            'fk_prsched_user'=>['created_by','users','id','SET NULL'],
        ];
        ksort($fks); ksort($expectedFks);
        if ($fks!==$expectedFks) $m[]='schedule foreign key set mismatch';
        $scheduleOk=$m===[];
        if (!$scheduleOk) $drift=true;
    } else $m[]='schedule table absent';

    $rollColumns=mp_columns($pdo,$schema,'patch_rollouts');
    $rollIndexes=mp_indexes($pdo,$schema,'patch_rollouts');
    $rollFks=mp_foreign_keys($pdo,$schema,'patch_rollouts');
    $scheduleId=$rollColumns['schedule_id'] ?? null; $scheduledFor=$rollColumns['scheduled_for'] ?? null;
    $rolloutsAbsent=$scheduleId===null && $scheduledFor===null && !isset($rollIndexes['uq_prollout_schedule_slot']) && !isset($rollFks['fk_prollout_schedule']);
    $rolloutsOk=mp_column_matches($scheduleId,['type'=>'int unsigned','nullable'=>true,'default'=>null,'after'=>'tenant_id'])
        && mp_column_matches($scheduledFor,['type'=>'datetime','nullable'=>true,'default'=>null,'after'=>'schedule_id'])
        && isset($rollIndexes['uq_prollout_schedule_slot'])
        && $rollIndexes['uq_prollout_schedule_slot']['columns']===['schedule_id','scheduled_for']
        && $rollIndexes['uq_prollout_schedule_slot']['unique']===true
        && ($rollFks['fk_prollout_schedule'] ?? null)===['schedule_id','patch_rollout_schedules','id','SET NULL'];
    if (!$rolloutsOk) { $m[]='patch_rollouts additions absent or mismatch'; if (!$rolloutsAbsent) $drift=true; }

    $targetColumns=mp_columns($pdo,$schema,'patch_rollout_targets');
    $target=$targetColumns['reboot_scan_job_id'] ?? null;
    $targetsAbsent=$target===null;
    $targetsOk=mp_column_matches($target,['type'=>'int unsigned','nullable'=>true,'default'=>null,'after'=>'reboot_job_id']);
    if (!$targetsOk) { $m[]='patch_rollout_targets.reboot_scan_job_id absent or mismatch'; if (!$targetsAbsent) $drift=true; }

    return [
        'table_exists'=>$scheduleExists,
        'schema_ok'=>$scheduleOk && $rolloutsOk && $targetsOk,
        'row_count'=>$rows,
        'column_exists'=>$target!==null,
        'column_ok'=>$targetsOk,
        'partial_create_ok'=>false,
        'schedule_ok'=>$scheduleOk,
        'rollouts_ok'=>$rolloutsOk,
        'rollouts_absent'=>$rolloutsAbsent,
        'targets_ok'=>$targetsOk,
        'targets_absent'=>$targetsAbsent,
        'drift'=>$drift,
        'mismatches'=>array_slice($m,0,20),
    ];
}
function mp_arg(array $argv,string $name): ?string { $i=array_search($name,$argv,true); return $i===false||!isset($argv[$i+1])?null:(string)$argv[$i+1]; }

if (defined('MP_PHASE3_PATCHING_APPLIER_PURE_TESTS')) return;
$argv=$_SERVER['argv'] ?? []; $sub=$argv[1] ?? '';
if ($sub==='introspect') {
    $portal=mp_arg($argv,'--portal-root'); if ($portal===null||$portal==='') mp_fail('--portal-root is required');
    $db=mp_load_db_config($portal); $pdo=mp_connect($db); mp_emit(['action'=>'introspect']+mp_snapshot($pdo,(string)$db['name']));
}
if ($sub==='validate-manifest') {
    $path=mp_arg($argv,'--manifest'); if ($path===null||!is_file($path)) mp_fail('--manifest is required');
    try { $manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR); } catch (Throwable $e) { mp_fail('manifest is not valid JSON'); }
    if (!is_array($manifest)) mp_fail('manifest is not an object');
    foreach (['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'] as $key) if (!array_key_exists($key,$manifest)) mp_fail("manifest missing key: $key");
    if ($manifest['kind']!=='milepost-migration-package'||$manifest['schemaVersion']!=='1.0.0') mp_fail('manifest identity mismatch');
    if ($manifest['migrationId']!==MP_MIG_ID||$manifest['repoPath']!==MP_MIG_REPO_PATH||$manifest['fileName']!==basename(MP_MIG_REPO_PATH)) mp_fail('manifest migration identity mismatch');
    if (!preg_match('/^[0-9a-f]{40}$/',(string)$manifest['targetSha'])) mp_fail('manifest targetSha is invalid');
    if ($manifest['fullSha256']!==MP_MIG_FULL_SHA256||$manifest['execSha256']!==MP_MIG_EXEC_SHA256||(string)$manifest['mode']!==MP_MIG_MODE) mp_fail('manifest pin mismatch');
    if (!is_int($manifest['sizeBytes'])||$manifest['sizeBytes']<=0||$manifest['sizeBytes']>65536) mp_fail('manifest sizeBytes is invalid');
    echo $manifest['targetSha'],"\n"; exit(0);
}
if ($sub==='backup-defaults') {
    $portal=mp_arg($argv,'--portal-root'); $out=mp_arg($argv,'--out');
    if ($portal===null||$portal==='') mp_fail('--portal-root is required'); if ($out===null||$out==='') mp_fail('--out is required');
    $db=mp_load_db_config($portal);
    $quote=static fn(string $v): string=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$v).'"';
    $dbOptionKey='pass'.'word=';
    $lines=['[client]','host='.$quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']);
    $lines[]=$dbOptionKey.$quote((string)$db['pass']);
    $lines[]='[mysqldump]';
    $lines[]='host='.$quote((string)$db['host']);
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']);
    $lines[]=$dbOptionKey.$quote((string)$db['pass']);
    $old=umask(0077); $ok=@file_put_contents($out,implode("\n",$lines)."\n"); umask($old); if ($ok===false) mp_fail('could not write the backup options file'); @chmod($out,0600); echo (string)$db['name'],"\n"; exit(0);
}
if ($sub==='apply') {
    $portal=mp_arg($argv,'--portal-root'); $file=mp_arg($argv,'--migration-file');
    if ($portal===null||$portal==='') mp_fail('--portal-root is required'); if ($file===null||!is_file($file)) mp_fail('--migration-file is required');
    $sql=file_get_contents($file); if ($sql===false||mp_exec_section_sha($sql)!==MP_MIG_EXEC_SHA256) mp_fail('migration payload checksum mismatch: refused');
    $statements=mp_split_statements(mp_exec_section(str_replace(["\r\n","\r"],"\n",$sql))); if (!mp_payload_shape_valid($statements)) mp_fail('migration payload statement shape mismatch: refused');
    $db=mp_load_db_config($portal); $pdo=mp_connect($db); $schema=(string)$db['name'];
    if (!mp_advisory_lock_acquire($pdo)) mp_fail('migration advisory lock is already held: refused');
    try {
        foreach (['tenants','users','maintenance_windows','patch_rollouts','patch_rollout_targets'] as $required) if (!mp_table_exists($pdo,$schema,$required)) throw new RuntimeException("missing prerequisite $required");
        $pre=mp_snapshot($pdo,$schema); if (!empty($pre['drift'])) throw new RuntimeException('existing object drift');
        $pdo->exec($statements[0]); $pdo->exec($statements[1]);
        if (empty($pre['schedule_ok'])) $pdo->exec($statements[2]);
        $mid=mp_snapshot($pdo,$schema); if (empty($mid['rollouts_ok'])) { if (empty($mid['rollouts_absent'])) throw new RuntimeException('existing object drift'); $pdo->exec($statements[3]); }
        $mid=mp_snapshot($pdo,$schema); if (empty($mid['targets_ok'])) { if (empty($mid['targets_absent'])) throw new RuntimeException('existing object drift'); $pdo->exec($statements[4]); }
    } catch (Throwable $e) {
        mp_advisory_lock_release($pdo);
        if (str_starts_with($e->getMessage(),'missing prerequisite ')) mp_fail($e->getMessage().' - apply the portal prerequisite migrations first');
        if ($e->getMessage()==='existing object drift') mp_fail('an existing recurring-patching object is not in an exact resumable shape');
        mp_fail('migration execution failed');
    }
    $snapshot=mp_snapshot($pdo,$schema); mp_advisory_lock_release($pdo); mp_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']]+$snapshot);
}
mp_fail('unknown subcommand');
