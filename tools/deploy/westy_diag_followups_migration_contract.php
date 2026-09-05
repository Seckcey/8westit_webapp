<?php
/** Exact payload, schema, and recovery contract for the Westy diagnostics follow-ups migration (Phase 6.3b). */
declare(strict_types=1);

const MP_WDF_MIGRATION_ID = 'westy_diag_followups';
const MP_WDF_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-04_westy_diag_followups.sql';
const MP_WDF_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_WDF_MIGRATION_FULL_SHA256 = '8f0064e34934b2d867ee744a1d540f67165d718b84de791c85e7ba5007b584c4';
const MP_WDF_MIGRATION_EXEC_SHA256 = '7215fe7d538d171e3a55eaac71e4eb5c7238e000da147d6790ba07af7659e43c';
const MP_WDF_MIGRATION_MODE = '100644';
const MP_WDF_MIGRATION_SIZE_BYTES = 4812;
const MP_WDF_MIGRATION_MAX_BYTES = 65536;
const MP_WDF_MIGRATION_LOCK = 'milepost:migration:westy_diag_followups';
const MP_WDF_APPLY_CONFIRMATION = 'APPLY MILEPOST WESTY DIAG FOLLOWUPS MIGRATION';
const MP_WDF_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST WESTY DIAG FOLLOWUPS TOOLS FOR ';
const MP_WDF_SESSIONS_TABLE = 'westy_diag_sessions';
const MP_WDF_FOLLOWUPS_TABLE = 'westy_diag_followups';

function wdf_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function wdf_exec_section(string $sql): string
{
    $sql = wdf_normalize_sql($sql);
    $at = strpos($sql, MP_WDF_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function wdf_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', wdf_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** Remove the block comments the migration uses as section banners so shape matching sees only SQL. */
function wdf_strip_comments(string $sql): string
{
    return trim((string)preg_replace('/\/\*[\s\S]*?\*\//', ' ', $sql));
}

/** @param list<string> $statements */
function wdf_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 3
        || $statements[0] !== rtrim(MP_WDF_MIGRATION_START_MARKER, ';')
        || $statements[1] !== "SET time_zone = '+00:00'"
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+westy_diag_followups\b/i', wdf_strip_comments($statements[2])) !== 1) {
        return false;
    }
    $ddl = wdf_strip_comments($statements[2]);
    return preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|CHANGE|MODIFY|LOAD\s+DATA)\b/i', $ddl) !== 1
        && preg_match_all('/\bCREATE\s+TABLE\b/i', $ddl) === 1
        && preg_match_all('/\bALTER\s+TABLE\b/i', $ddl) === 0;
}

/** @return list<string> */
function wdf_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = wdf_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $exec = wdf_exec_section($source);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_WDF_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_WDF_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_WDF_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_WDF_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) $errors[] = 'executable payload hash mismatch';
    if (!wdf_payload_shape_ok(wdf_split_statements($exec))) {
        $errors[] = 'payload must contain two session pins and the single ordered additive CREATE statement';
    }
    return array_values(array_unique($errors));
}

function wdf_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    while (strlen($value) > 1 && $value[0] === '(' && $value[strlen($value)-1] === ')') {
        $value = trim(substr($value, 1, -1));
    }
    return $value === 'current_timestamp()' ? 'current_timestamp' : $value;
}

function wdf_normalize_extra(string $extra): string
{
    return strtolower(trim((string)(preg_replace('/\s+/', ' ', $extra) ?? '')));
}

function wdf_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = ''): array
{
    return [
        'type'=>strtolower($type), 'nullable'=>$nullable, 'default'=>wdf_normalize_default($default),
        'extra'=>wdf_normalize_extra($extra), 'collation'=>strtolower($collation),
    ];
}

/** The migration declares DEFAULT CHARSET=utf8mb4 without COLLATE (the schema.sql convention), so
 * MySQL 8 assigns the charset's own default collation — utf8mb4_0900_ai_ci — not the schema default. */

/** @return array<string,array<string,mixed>> */
function wdf_expected_followups_columns(): array
{
    return [
        'id'=>wdf_column('int unsigned',false,null,'auto_increment'),
        'session_id'=>wdf_column('int unsigned',false,null),
        'seq'=>wdf_column('int unsigned',false,null),
        'question'=>wdf_column('text',false,null,'','utf8mb4_0900_ai_ci'),
        'answer'=>wdf_column('mediumtext',false,null,'','utf8mb4_0900_ai_ci'),
        'created_at'=>wdf_column('datetime',false,'current_timestamp','default_generated'),
    ];
}

function wdf_index(array $columns, bool $unique): array
{
    return ['unique'=>$unique, 'type'=>'BTREE', 'visible'=>true, 'columns'=>$columns];
}

function wdf_expected_followups_indexes(): array
{
    return [
        'PRIMARY'=>wdf_index(['id'],true),
        'uq_westy_followups_session_seq'=>wdf_index(['session_id','seq'],true),
    ];
}

function wdf_foreign_key(array $columns, string $schema, string $table, array $referenced, string $deleteRule): array
{
    return [
        'columns'=>$columns,'referenced_schema'=>$schema,'referenced_table'=>$table,
        'referenced_columns'=>$referenced,'update_rule'=>'NO ACTION','delete_rule'=>$deleteRule,
    ];
}

function wdf_expected_followups_foreign_keys(string $schema): array
{
    return [
        'fk_westy_followups_session'=>wdf_foreign_key(['session_id'],$schema,'westy_diag_sessions',['id'],'CASCADE'),
    ];
}

function wdf_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() === 1;
}

/** @return array<string,mixed> */
function wdf_table_signature(PDO $pdo, string $schema, string $table): array
{
    if (!wdf_table_exists($pdo,$schema,$table)) return ['exists'=>false];
    $signature=['exists'=>true,'meta'=>[],'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'checks'=>[],'triggers'=>[]];
    $meta=$pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $meta->execute([$schema,$table]);
    $row=$meta->fetch();
    $signature['meta']=['engine'=>strtolower((string)$row['ENGINE']),'collation'=>strtolower((string)$row['TABLE_COLLATION'])];
    $columns=$pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columns->execute([$schema,$table]);
    foreach ($columns->fetchAll() as $column) {
        $signature['columns'][(string)$column['COLUMN_NAME']]=wdf_column(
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
function wdf_table_mismatches(array $actual, array $columns, array $indexes, array $foreignKeys): array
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
function wdf_prerequisite_table_mismatches(PDO $pdo, string $schema, string $table): array
{
    if (!wdf_table_exists($pdo,$schema,$table)) return [$table . ' prerequisite is absent'];
    $column=$pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME='id'");
    $column->execute([$schema,$table]);
    $row=$column->fetch();
    $primary=$pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
    $primary->execute([$schema,$table]);
    return is_array($row) && strtolower((string)$row['COLUMN_TYPE'])==='int unsigned'
        && (string)$row['IS_NULLABLE']==='NO' && $primary->fetchAll(PDO::FETCH_COLUMN)===['id']
        ? [] : [$table . ' prerequisite shape mismatch'];
}

/** The migration's foreign key references westy_diag_sessions(id); tenancy is inherited through that row. */
function wdf_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    return wdf_prerequisite_table_mismatches($pdo,$schema,MP_WDF_SESSIONS_TABLE);
}

function wdf_table_count(PDO $pdo, string $table, bool $exists): int
{
    return $exists ? (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() : 0;
}

/** @return array<string,mixed> */
function wdf_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=wdf_prerequisite_mismatches($pdo,$schema);
    $followups=wdf_table_signature($pdo,$schema,MP_WDF_FOLLOWUPS_TABLE);
    $followupsExists=($followups['exists'] ?? false)===true;
    $followupsMismatches=$followupsExists ? wdf_table_mismatches(
        $followups,wdf_expected_followups_columns(),wdf_expected_followups_indexes(),
        wdf_expected_followups_foreign_keys($schema)
    ) : [];
    $followupsOk=$followupsExists && $followupsMismatches===[];
    $followupsRows=wdf_table_count($pdo,MP_WDF_FOLLOWUPS_TABLE,$followupsExists);
    $state='DRIFT';
    if ($prerequisites===[] && !$followupsExists) $state='S0';
    elseif ($prerequisites===[] && $followupsOk) $state='S1';
    $mismatches=[];
    array_push($mismatches,...$prerequisites);
    if ($followupsExists) foreach ($followupsMismatches as $m) $mismatches[]='followups '.$m;
    if ($state==='DRIFT' && $mismatches===[]) $mismatches[]='mixed, populated partial, or malformed migration state';
    return [
        'recovery_state'=>$state,
        'table_exists'=>$followupsExists,
        'schema_ok'=>$state==='S1',
        'partial_create_ok'=>false,
        'drift'=>$state==='DRIFT',
        'prerequisites_ok'=>$prerequisites===[],
        'followups_row_count'=>$followupsRows,
        'row_count'=>$followupsRows,
        'row_count_is_westy_diag_followups_object_count'=>true,
        'mismatches'=>array_slice(array_values(array_unique($mismatches)),0,40),
    ];
}

/** @param list<string> $statements */
function wdf_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!wdf_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pre=wdf_migration_snapshot($pdo,$schema);
    $state=(string)$pre['recovery_state'];
    $resumedFrom=$state;
    if ($state==='S1') throw new UnexpectedValueException('existing final schema');
    if ($state==='DRIFT') throw new UnexpectedValueException('existing object drift');
    // Only pristine S0 remains: run the single CREATE auto-commit, then verify the exact empty S1.
    if ($state==='S0') {
        $pdo->exec($statements[2]);
    }
    $post=wdf_migration_snapshot($pdo,$schema);
    if (($post['recovery_state'] ?? null)!=='S1' || ($post['schema_ok'] ?? false)!==true
        || ($post['row_count'] ?? -1)!==0) {
        throw new RuntimeException('post-apply exact empty S1 verification failed');
    }
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$resumedFrom];
}

function wdf_migration_lock(PDO $pdo): bool
{
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_WDF_MIGRATION_LOCK]) && (int)$st->fetchColumn()===1;
}

function wdf_migration_unlock(PDO $pdo): void
{
    try { $st=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_WDF_MIGRATION_LOCK]); }
    catch (Throwable $e) { }
}

/** @return list<string> */
function wdf_manifest_errors(array $manifest): array
{
    $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
    if (array_keys($manifest)!==$keys) return ['manifest key set or order mismatch'];
    $errors=[];
    if (($manifest['kind']??null)!=='milepost-migration-package') $errors[]='manifest kind mismatch';
    if (($manifest['schemaVersion']??null)!=='1.0.0') $errors[]='manifest schema version mismatch';
    if (($manifest['migrationId']??null)!==MP_WDF_MIGRATION_ID) $errors[]='manifest id mismatch';
    if (($manifest['repoPath']??null)!==MP_WDF_MIGRATION_REPO_PATH) $errors[]='manifest path mismatch';
    if (($manifest['fileName']??null)!==basename(MP_WDF_MIGRATION_REPO_PATH)) $errors[]='manifest filename mismatch';
    if (($manifest['fullSha256']??null)!==MP_WDF_MIGRATION_FULL_SHA256) $errors[]='manifest full hash mismatch';
    if (($manifest['execSha256']??null)!==MP_WDF_MIGRATION_EXEC_SHA256) $errors[]='manifest executable hash mismatch';
    if (($manifest['mode']??null)!==MP_WDF_MIGRATION_MODE) $errors[]='manifest mode mismatch';
    if (($manifest['sizeBytes']??null)!==MP_WDF_MIGRATION_SIZE_BYTES) $errors[]='manifest size mismatch';
    if (!is_string($manifest['targetSha']??null) || preg_match('/^[0-9a-f]{40}$/D',(string)$manifest['targetSha'])!==1) $errors[]='manifest target SHA mismatch';
    return $errors;
}
