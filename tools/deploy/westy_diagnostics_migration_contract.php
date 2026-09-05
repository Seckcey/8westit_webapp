<?php
/** Exact payload, schema, and recovery contract for the Westy diagnostics migration (Phase 6.3). */
declare(strict_types=1);

const MP_WD_MIGRATION_ID = 'westy_diagnostics';
const MP_WD_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-02_westy_diagnostics.sql';
const MP_WD_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_WD_MIGRATION_FULL_SHA256 = 'c3e0d3de282e5a45b48ce1bd692a09665185a762dd72bcf7bd35e3ee7c48daa5';
const MP_WD_MIGRATION_EXEC_SHA256 = '15205e4db9710c9a4ce8c2355a23505538c7e485bbb3810a2b45768bced5fccf';
const MP_WD_MIGRATION_MODE = '100644';
const MP_WD_MIGRATION_SIZE_BYTES = 9837;
const MP_WD_MIGRATION_MAX_BYTES = 65536;
const MP_WD_MIGRATION_LOCK = 'milepost:migration:westy_diagnostics';
const MP_WD_APPLY_CONFIRMATION = 'APPLY MILEPOST WESTY DIAGNOSTICS MIGRATION';
const MP_WD_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST WESTY DIAGNOSTICS TOOLS FOR ';
const MP_WD_USERS_TABLE = 'users';
const MP_WD_PERMISSION_COLUMN = 'westy_permission';
const MP_WD_SESSIONS_TABLE = 'westy_diag_sessions';
const MP_WD_PROBES_TABLE = 'westy_diag_probes';

function wd_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function wd_exec_section(string $sql): string
{
    $sql = wd_normalize_sql($sql);
    $at = strpos($sql, MP_WD_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function wd_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', wd_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** Remove the block comments the migration uses as section banners so shape matching sees only SQL. */
function wd_strip_comments(string $sql): string
{
    return trim((string)preg_replace('/\/\*[\s\S]*?\*\//', ' ', $sql));
}

/** @param list<string> $statements */
function wd_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 5
        || $statements[0] !== rtrim(MP_WD_MIGRATION_START_MARKER, ';')
        || $statements[1] !== "SET time_zone = '+00:00'"
        || preg_match('/^ALTER\s+TABLE\s+users\s+ADD\s+COLUMN\s+westy_permission\b/i', wd_strip_comments($statements[2])) !== 1
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+westy_diag_sessions\b/i', wd_strip_comments($statements[3])) !== 1
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+westy_diag_probes\b/i', wd_strip_comments($statements[4])) !== 1) {
        return false;
    }
    $ddl = wd_strip_comments($statements[2] . "\n" . $statements[3] . "\n" . $statements[4]);
    return preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|CHANGE|MODIFY|LOAD\s+DATA)\b/i', $ddl) !== 1
        && preg_match_all('/\bCREATE\s+TABLE\b/i', $ddl) === 2
        && preg_match_all('/\bALTER\s+TABLE\b/i', $ddl) === 1;
}

/** @return list<string> */
function wd_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = wd_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $exec = wd_exec_section($source);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_WD_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_WD_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_WD_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_WD_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) $errors[] = 'executable payload hash mismatch';
    if (!wd_payload_shape_ok(wd_split_statements($exec))) {
        $errors[] = 'payload must contain two session pins, the users permission ALTER, and the two ordered additive CREATE statements';
    }
    return array_values(array_unique($errors));
}

function wd_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    while (strlen($value) > 1 && $value[0] === '(' && $value[strlen($value)-1] === ')') {
        $value = trim(substr($value, 1, -1));
    }
    return $value === 'current_timestamp()' ? 'current_timestamp' : $value;
}

function wd_normalize_extra(string $extra): string
{
    return strtolower(trim((string)(preg_replace('/\s+/', ' ', $extra) ?? '')));
}

function wd_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = ''): array
{
    return [
        'type'=>strtolower($type), 'nullable'=>$nullable, 'default'=>wd_normalize_default($default),
        'extra'=>wd_normalize_extra($extra), 'collation'=>strtolower($collation),
    ];
}

/** The migration declares DEFAULT CHARSET=utf8mb4 without COLLATE (the schema.sql convention), so
 * MySQL 8 assigns the charset's own default collation — utf8mb4_0900_ai_ci — not the schema default. */
function wd_expected_permission_column(): array
{
    return wd_column("enum('ask','auto','yolo')", false, 'ask', '', 'utf8mb4_0900_ai_ci');
}

/** @return array<string,array<string,mixed>> */
function wd_expected_sessions_columns(): array
{
    return [
        'id'=>wd_column('int unsigned',false,null,'auto_increment'),
        'tenant_id'=>wd_column('int unsigned',false,null),
        'user_id'=>wd_column('int unsigned',true,null),
        'agent_id'=>wd_column('int unsigned',false,null),
        'problem'=>wd_column('text',false,null,'','utf8mb4_0900_ai_ci'),
        'status'=>wd_column("enum('active','awaiting_approval','done','aborted','error')",false,'active','','utf8mb4_0900_ai_ci'),
        'permission_snapshot'=>wd_column('char(4)',false,'ask','','utf8mb4_0900_ai_ci'),
        'report'=>wd_column('mediumtext',true,null,'','utf8mb4_0900_ai_ci'),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated'),
        'closed_at'=>wd_column('datetime',true,null),
    ];
}

/** @return array<string,array<string,mixed>> */
function wd_expected_probes_columns(): array
{
    return [
        'id'=>wd_column('int unsigned',false,null,'auto_increment'),
        'session_id'=>wd_column('int unsigned',false,null),
        'seq'=>wd_column('int unsigned',false,null),
        'hypothesis'=>wd_column('varchar(500)',false,'','','utf8mb4_0900_ai_ci'),
        'explanation'=>wd_column('varchar(2000)',false,'','','utf8mb4_0900_ai_ci'),
        'script'=>wd_column('mediumtext',false,null,'','utf8mb4_0900_ai_ci'),
        'script_sha256'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'class'=>wd_column("enum('read_only','mutating','unknown')",false,'unknown','','utf8mb4_0900_ai_ci'),
        'decision'=>wd_column("enum('auto','approved','denied','pending')",false,'pending','','utf8mb4_0900_ai_ci'),
        'job_id'=>wd_column('int unsigned',true,null),
        'result_excerpt'=>wd_column('text',true,null,'','utf8mb4_0900_ai_ci'),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated'),
        'decided_at'=>wd_column('datetime',true,null),
    ];
}

function wd_index(array $columns, bool $unique): array
{
    return ['unique'=>$unique, 'type'=>'BTREE', 'visible'=>true, 'columns'=>$columns];
}

function wd_expected_sessions_indexes(): array
{
    return [
        'PRIMARY'=>wd_index(['id'],true),
        'idx_westy_sessions_agent'=>wd_index(['agent_id'],false),
        'idx_westy_sessions_tenant'=>wd_index(['tenant_id'],false),
        'idx_westy_sessions_user'=>wd_index(['user_id'],false),
    ];
}

function wd_expected_probes_indexes(): array
{
    return [
        'PRIMARY'=>wd_index(['id'],true),
        'idx_westy_probes_job'=>wd_index(['job_id'],false),
        'uq_westy_probes_session_seq'=>wd_index(['session_id','seq'],true),
    ];
}

function wd_foreign_key(array $columns, string $schema, string $table, array $referenced, string $deleteRule): array
{
    return [
        'columns'=>$columns,'referenced_schema'=>$schema,'referenced_table'=>$table,
        'referenced_columns'=>$referenced,'update_rule'=>'NO ACTION','delete_rule'=>$deleteRule,
    ];
}

function wd_expected_sessions_foreign_keys(string $schema): array
{
    return [
        'fk_westy_sessions_agent'=>wd_foreign_key(['agent_id'],$schema,'agents',['id'],'CASCADE'),
        'fk_westy_sessions_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT'),
        'fk_westy_sessions_user'=>wd_foreign_key(['user_id'],$schema,'users',['id'],'SET NULL'),
    ];
}

function wd_expected_probes_foreign_keys(string $schema): array
{
    return [
        'fk_westy_probes_job'=>wd_foreign_key(['job_id'],$schema,'jobs',['id'],'SET NULL'),
        'fk_westy_probes_session'=>wd_foreign_key(['session_id'],$schema,'westy_diag_sessions',['id'],'CASCADE'),
    ];
}

function wd_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() === 1;
}

/** @return array<string,mixed> */
function wd_table_signature(PDO $pdo, string $schema, string $table): array
{
    if (!wd_table_exists($pdo,$schema,$table)) return ['exists'=>false];
    $signature=['exists'=>true,'meta'=>[],'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'checks'=>[],'triggers'=>[]];
    $meta=$pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $meta->execute([$schema,$table]);
    $row=$meta->fetch();
    $signature['meta']=['engine'=>strtolower((string)$row['ENGINE']),'collation'=>strtolower((string)$row['TABLE_COLLATION'])];
    $columns=$pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columns->execute([$schema,$table]);
    foreach ($columns->fetchAll() as $column) {
        $signature['columns'][(string)$column['COLUMN_NAME']]=wd_column(
            (string)$column['COLUMN_TYPE'], (string)$column['IS_NULLABLE']==='YES',
            $column['COLUMN_DEFAULT'], (string)$column['EXTRA'], (string)($column['COLLATION_NAME'] ?? '')
        );
    }
    $indexes=$pdo->prepare('SELECT INDEX_NAME,NON_UNIQUE,INDEX_TYPE,SEQ_IN_INDEX,COLUMN_NAME,IS_VISIBLE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $indexes->execute([$schema,$table]);
    foreach ($indexes->fetchAll() as $index) {
        $name=(string)$index['INDEX_NAME'];
        $signature['indexes'][$name]['unique']=(int)$index['NON_UNIQUE']===0;
        $signature['indexes'][$name]['type']=strtoupper((string)$index['INDEX_TYPE']);
        $signature['indexes'][$name]['visible']=strtoupper((string)$index['IS_VISIBLE'])==='YES';
        $signature['indexes'][$name]['columns'][]=(string)$index['COLUMN_NAME'];
    }
    ksort($signature['indexes']);
    $fks=$pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,k.ORDINAL_POSITION,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $fks->execute([$schema,$table]);
    foreach ($fks->fetchAll() as $fk) {
        $name=(string)$fk['CONSTRAINT_NAME'];
        $signature['foreign_keys'][$name]['columns'][]=(string)$fk['COLUMN_NAME'];
        $signature['foreign_keys'][$name]['referenced_schema']=(string)$fk['REFERENCED_TABLE_SCHEMA'];
        $signature['foreign_keys'][$name]['referenced_table']=(string)$fk['REFERENCED_TABLE_NAME'];
        $signature['foreign_keys'][$name]['referenced_columns'][]=(string)$fk['REFERENCED_COLUMN_NAME'];
        $signature['foreign_keys'][$name]['update_rule']=strtoupper((string)$fk['UPDATE_RULE']);
        $signature['foreign_keys'][$name]['delete_rule']=strtoupper((string)$fk['DELETE_RULE']);
    }
    ksort($signature['foreign_keys']);
    $checks=$pdo->prepare('SELECT CONSTRAINT_NAME,ENFORCED FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND CONSTRAINT_TYPE=\'CHECK\' ORDER BY CONSTRAINT_NAME');
    $checks->execute([$schema,$table]);
    foreach ($checks->fetchAll() as $check) {
        $signature['checks'][(string)$check['CONSTRAINT_NAME']]=[
            'enforced'=>strtoupper((string)$check['ENFORCED'])==='YES',
        ];
    }
    $triggers=$pdo->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $triggers->execute([$schema,$table]);
    $signature['triggers']=array_values(array_map('strval',$triggers->fetchAll(PDO::FETCH_COLUMN)));
    return $signature;
}

/** @return list<string> */
function wd_table_mismatches(array $actual, array $columns, array $indexes, array $foreignKeys): array
{
    if (($actual['exists'] ?? false) !== true) return ['table is absent'];
    $m=[];
    if (($actual['meta'] ?? null) !== ['engine'=>'innodb','collation'=>'utf8mb4_0900_ai_ci']) $m[]='table metadata mismatch';
    if (($actual['columns'] ?? null) !== $columns) $m[]='columns mismatch';
    if (($actual['indexes'] ?? null) !== $indexes) $m[]='indexes mismatch';
    if (($actual['foreign_keys'] ?? null) !== $foreignKeys) $m[]='foreign keys mismatch';
    if (($actual['checks'] ?? null) !== []) $m[]='checks must be absent';
    if (($actual['triggers'] ?? null) !== []) $m[]='triggers must be absent';
    return $m;
}

/** @return list<string> */
function wd_prerequisite_table_mismatches(PDO $pdo, string $schema, string $table): array
{
    if (!wd_table_exists($pdo,$schema,$table)) return [$table . ' prerequisite is absent'];
    $column=$pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME='id'");
    $column->execute([$schema,$table]);
    $row=$column->fetch();
    $primary=$pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
    $primary->execute([$schema,$table]);
    return is_array($row) && strtolower((string)$row['COLUMN_TYPE'])==='int unsigned'
        && (string)$row['IS_NULLABLE']==='NO' && $primary->fetchAll(PDO::FETCH_COLUMN)===['id']
        ? [] : [$table . ' prerequisite shape mismatch'];
}

/** The migration's foreign keys reference tenants, users, agents, and jobs; the AFTER clause needs suite_subject. */
function wd_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $m=[];
    foreach (['tenants','users','agents','jobs'] as $table) {
        array_push($m, ...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    }
    if ($m===[]) {
        $subject=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='users' AND COLUMN_NAME='suite_subject'");
        $subject->execute([$schema]);
        if ((int)$subject->fetchColumn()!==1) $m[]='users.suite_subject prerequisite is absent';
    }
    return $m;
}

/** The additive users.westy_permission column: exact type/default and exactly one position AFTER suite_subject. */
function wd_permission_signature(PDO $pdo, string $schema): array
{
    $st=$pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME,ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='users' AND COLUMN_NAME='westy_permission'");
    $st->execute([$schema]);
    $row=$st->fetch();
    if (!is_array($row)) return ['exists'=>false,'ok'=>false];
    $actual=wd_column(
        (string)$row['COLUMN_TYPE'], (string)$row['IS_NULLABLE']==='YES',
        $row['COLUMN_DEFAULT'], (string)$row['EXTRA'], (string)($row['COLLATION_NAME'] ?? '')
    );
    $subject=$pdo->prepare("SELECT ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='users' AND COLUMN_NAME='suite_subject'");
    $subject->execute([$schema]);
    $subjectPosition=$subject->fetchColumn();
    $positionOk=is_numeric($subjectPosition)
        && (int)$row['ORDINAL_POSITION']===(int)$subjectPosition+1;
    return ['exists'=>true,'ok'=>$actual===wd_expected_permission_column() && $positionOk];
}

function wd_table_count(PDO $pdo, string $table, bool $exists): int
{
    return $exists ? (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() : 0;
}

/** @return array<string,mixed> */
function wd_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=wd_prerequisite_mismatches($pdo,$schema);
    $permission=wd_permission_signature($pdo,$schema);
    $columnExists=($permission['exists'] ?? false)===true;
    $columnOk=$columnExists && ($permission['ok'] ?? false)===true;
    $sessions=wd_table_signature($pdo,$schema,MP_WD_SESSIONS_TABLE);
    $probes=wd_table_signature($pdo,$schema,MP_WD_PROBES_TABLE);
    $sessionsExists=($sessions['exists'] ?? false)===true;
    $probesExists=($probes['exists'] ?? false)===true;
    $sessionsMismatches=$sessionsExists ? wd_table_mismatches(
        $sessions,wd_expected_sessions_columns(),wd_expected_sessions_indexes(),
        wd_expected_sessions_foreign_keys($schema)
    ) : [];
    $probesMismatches=$probesExists ? wd_table_mismatches(
        $probes,wd_expected_probes_columns(),wd_expected_probes_indexes(),
        wd_expected_probes_foreign_keys($schema)
    ) : [];
    $sessionsOk=$sessionsExists && $sessionsMismatches===[];
    $probesOk=$probesExists && $probesMismatches===[];
    $sessionsRows=wd_table_count($pdo,MP_WD_SESSIONS_TABLE,$sessionsExists);
    $probesRows=wd_table_count($pdo,MP_WD_PROBES_TABLE,$probesExists);
    $state='DRIFT';
    if ($prerequisites===[] && !$columnExists && !$sessionsExists && !$probesExists) $state='S0';
    elseif ($prerequisites===[] && $columnOk && !$sessionsExists && !$probesExists) $state='S1';
    elseif ($prerequisites===[] && $columnOk && $sessionsOk && !$probesExists && $sessionsRows===0) $state='S2';
    elseif ($prerequisites===[] && $columnOk && $sessionsOk && $probesOk) $state='S3';
    $mismatches=[];
    array_push($mismatches,...$prerequisites);
    if ($columnExists && !$columnOk) $mismatches[]='users.westy_permission column mismatch';
    if (!$columnExists && ($sessionsExists || $probesExists)) {
        $mismatches[]='diagnostics tables exist without users.westy_permission';
    }
    if ($sessionsExists) foreach ($sessionsMismatches as $m) $mismatches[]='sessions '.$m;
    if (!$sessionsExists && $probesExists) $mismatches[]='sessions table absent while probes exists';
    if ($probesExists) foreach ($probesMismatches as $m) $mismatches[]='probes '.$m;
    if ($state==='DRIFT' && $mismatches===[]) $mismatches[]='mixed, populated partial, or malformed migration state';
    return [
        'recovery_state'=>$state,
        'table_exists'=>$probesExists,
        'column_exists'=>$columnExists,
        'column_ok'=>$columnOk,
        'schema_ok'=>$state==='S3',
        'partial_create_ok'=>$state==='S1' || $state==='S2',
        'drift'=>$state==='DRIFT',
        'prerequisites_ok'=>$prerequisites===[],
        'sessions_row_count'=>$sessionsRows,
        'probes_row_count'=>$probesRows,
        'row_count'=>$sessionsRows+$probesRows,
        'row_count_is_westy_diag_object_count'=>true,
        'mismatches'=>array_slice(array_values(array_unique($mismatches)),0,40),
    ];
}

/** @param list<string> $statements */
function wd_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!wd_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pre=wd_migration_snapshot($pdo,$schema);
    $state=(string)$pre['recovery_state'];
    $resumedFrom=$state;
    if ($state==='S3') throw new UnexpectedValueException('existing final schema');
    if ($state==='DRIFT') throw new UnexpectedValueException('existing object drift');
    if ($state==='S0') {
        $pdo->exec($statements[2]);
        $checkpoint=wd_migration_snapshot($pdo,$schema);
        if (($checkpoint['recovery_state'] ?? null)!=='S1' || ($checkpoint['row_count'] ?? -1)!==0) {
            throw new RuntimeException('post-permission S1 checkpoint verification failed');
        }
        $state='S1';
    }
    if ($state==='S1') {
        $pdo->exec($statements[3]);
        $checkpoint=wd_migration_snapshot($pdo,$schema);
        if (($checkpoint['recovery_state'] ?? null)!=='S2' || ($checkpoint['row_count'] ?? -1)!==0) {
            throw new RuntimeException('post-sessions S2 checkpoint verification failed');
        }
    }
    $pdo->exec($statements[4]);
    $post=wd_migration_snapshot($pdo,$schema);
    if (($post['recovery_state'] ?? null)!=='S3' || ($post['schema_ok'] ?? false)!==true
        || ($post['row_count'] ?? -1)!==0) {
        throw new RuntimeException('post-apply exact empty S3 verification failed');
    }
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$resumedFrom];
}

function wd_migration_lock(PDO $pdo): bool
{
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_WD_MIGRATION_LOCK]) && (int)$st->fetchColumn()===1;
}

function wd_migration_unlock(PDO $pdo): void
{
    try { $st=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_WD_MIGRATION_LOCK]); }
    catch (Throwable $e) { }
}

/** @return list<string> */
function wd_manifest_errors(array $manifest): array
{
    $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
    if (array_keys($manifest)!==$keys) return ['manifest key set or order mismatch'];
    $errors=[];
    if (($manifest['kind']??null)!=='milepost-migration-package') $errors[]='manifest kind mismatch';
    if (($manifest['schemaVersion']??null)!=='1.0.0') $errors[]='manifest schema version mismatch';
    if (($manifest['migrationId']??null)!==MP_WD_MIGRATION_ID) $errors[]='manifest id mismatch';
    if (($manifest['repoPath']??null)!==MP_WD_MIGRATION_REPO_PATH) $errors[]='manifest path mismatch';
    if (($manifest['fileName']??null)!==basename(MP_WD_MIGRATION_REPO_PATH)) $errors[]='manifest filename mismatch';
    if (($manifest['fullSha256']??null)!==MP_WD_MIGRATION_FULL_SHA256) $errors[]='manifest full hash mismatch';
    if (($manifest['execSha256']??null)!==MP_WD_MIGRATION_EXEC_SHA256) $errors[]='manifest executable hash mismatch';
    if (($manifest['mode']??null)!==MP_WD_MIGRATION_MODE) $errors[]='manifest mode mismatch';
    if (($manifest['sizeBytes']??null)!==MP_WD_MIGRATION_SIZE_BYTES) $errors[]='manifest size mismatch';
    if (!is_string($manifest['targetSha']??null) || preg_match('/^[0-9a-f]{40}$/D',(string)$manifest['targetSha'])!==1) $errors[]='manifest target SHA mismatch';
    return $errors;
}
