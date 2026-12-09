<?php
/** Protected applier/verifier for the inert Phase 7.3 SNMP health-monitoring schema. CLI only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const MP_MIG_ID = 'phase7_3_snmp_health_monitoring';
const MP_MIG_TABLE = 'network_poll_runs';
const MP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql';
const MP_MIG_EXEC_SHA256 = '210011bb52be491bdb58378cfa21f121cb1f22692517f09294b2a74334581556';
const MP_MIG_FULL_SHA256 = '7447276990f6231fbd203fa3963745ce2a0c0cc59b46dd31b4e4927232822bea';
const MP_MIG_MODE = '100644';
const MP_MIG_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MIG_ADVISORY_LOCK = 'milepost:migration:phase7_3_snmp_health_monitoring';

function mp_snmp_health_fail(string $reason): void
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function mp_snmp_health_emit(array $value): void
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function mp_snmp_health_norm_type(string $type): string
{
    $type = strtolower(trim($type));
    return (string)preg_replace('/^(int|integer|bigint|mediumint|smallint)\(\d+\)/', '$1', $type);
}

function mp_snmp_health_norm_default($value): ?string
{
    return $value === null ? null : strtolower(trim((string)$value, '()'));
}

function mp_snmp_health_norm_extra(string $extra): string
{
    $extra = strtolower(trim($extra));
    $extra = (string)preg_replace('/\bdefault_generated\b\s*/', '', $extra);
    return str_replace('current_timestamp()', 'current_timestamp', trim($extra));
}

function mp_snmp_health_norm_check(string $clause): string
{
    $clause = strtolower(str_replace("\\'", "'", $clause));
    /* MySQL may render string literals with a charset introducer such as _utf8mb4'value'.
       Strip only a known introducer at a token boundary. Never strip underscore suffixes from
       inside a quoted enum literal (for example sys_uptime_ticks or response_ms). */
    $clause = (string)preg_replace(
        '/(?<![a-z0-9_])_(?:utf8mb4|utf8mb3|utf8|latin1|binary)(?=\')/',
        '',
        $clause
    );
    return (string)preg_replace('/[\s`]+/', '', trim($clause));
}

function mp_snmp_health_column_matches(?array $actual, array $expected): bool
{
    if ($actual === null) return false;
    if (mp_snmp_health_norm_type((string)($actual['column_type'] ?? ''))
        !== mp_snmp_health_norm_type((string)$expected['type'])) return false;
    if ((bool)$actual['nullable'] !== (bool)$expected['nullable']) return false;
    if (mp_snmp_health_norm_default($actual['default'])
        !== mp_snmp_health_norm_default($expected['default'])) return false;
    if (isset($expected['extra'])
        && mp_snmp_health_norm_extra((string)$actual['extra'])
            !== mp_snmp_health_norm_extra((string)$expected['extra'])) return false;
    if (isset($expected['collation'])
        && strtolower((string)$actual['collation']) !== strtolower((string)$expected['collation'])) return false;
    return true;
}

/** @return list<string> */
function mp_snmp_health_tables(): array
{
    return [
        'network_poll_runs',
        'network_poll_run_targets',
        'network_device_poll_state',
        'network_device_metric_samples',
        'network_device_metric_rollups',
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_health_expected_columns(): array
{
    $requiredInt = ['type'=>'int unsigned','nullable'=>false,'default'=>null];
    $requiredBig = ['type'=>'bigint unsigned','nullable'=>false,'default'=>null];
    $nullableDate = ['type'=>'datetime','nullable'=>true,'default'=>null];
    $currentDate = ['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp'];
    $binary = 'utf8mb4_bin';
    $failure = "enum('','timeout','auth_report_rejected','transport_error','protocol_error')";
    $stateFailure = "enum('none','timeout','auth_report_rejected','transport_error','protocol_error')";
    $metric = "enum('reachability','sys_uptime_ticks','response_ms')";
    return [
        'network_poll_runs'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$requiredInt,
            'profile_id'=>$requiredInt,
            'collector_agent_id'=>$requiredInt,
            'lease_generation'=>$requiredBig,
            'run_status'=>['type'=>"enum('queued','running','completed','partial','failed','cancelled')",'nullable'=>false,'default'=>'queued','collation'=>$binary],
            'failure_code'=>['type'=>$failure,'nullable'=>false,'default'=>'','collation'=>$binary],
            'targets_attempted'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'targets_reachable'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'targets_failed'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'is_truncated'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'scheduled_at'=>$currentDate,
            'started_at'=>$nullableDate,
            'finished_at'=>$nullableDate,
        ],
        'network_poll_run_targets'=>[
            'tenant_id'=>$requiredInt,
            'poll_run_id'=>$requiredBig,
            'device_id'=>$requiredBig,
            'target_ordinal'=>['type'=>'tinyint unsigned','nullable'=>false,'default'=>null],
            'ip_address'=>['type'=>'varchar(45)','nullable'=>false,'default'=>null,'collation'=>$binary],
            'target_status'=>['type'=>"enum('pending','reachable','failed')",'nullable'=>false,'default'=>'pending','collation'=>$binary],
            'failure_code'=>['type'=>$failure,'nullable'=>false,'default'=>'','collation'=>$binary],
            'sys_uptime_ticks'=>['type'=>'bigint unsigned','nullable'=>true,'default'=>null],
            'response_ms'=>['type'=>'int unsigned','nullable'=>true,'default'=>null],
            'assigned_at'=>$currentDate,
            'sampled_at'=>$nullableDate,
        ],
        'network_device_poll_state'=>[
            'tenant_id'=>$requiredInt,
            'device_id'=>$requiredBig,
            'profile_id'=>$requiredInt,
            'last_poll_run_id'=>['type'=>'bigint unsigned','nullable'=>true,'default'=>null],
            'current_status'=>['type'=>"enum('never','reachable','degraded','unreachable')",'nullable'=>false,'default'=>'never','collation'=>$binary],
            'last_failure_code'=>['type'=>$stateFailure,'nullable'=>false,'default'=>'none','collation'=>$binary],
            'consecutive_failures'=>['type'=>'int unsigned','nullable'=>false,'default'=>'0'],
            'last_attempt_at'=>$nullableDate,
            'last_success_at'=>$nullableDate,
            'last_failure_at'=>$nullableDate,
            'next_poll_at'=>$nullableDate,
            'sys_uptime_ticks'=>['type'=>'bigint unsigned','nullable'=>true,'default'=>null],
            'response_ms'=>['type'=>'int unsigned','nullable'=>true,'default'=>null],
            'updated_at'=>['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp','extra'=>'on update current_timestamp'],
        ],
        'network_device_metric_samples'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$requiredInt,
            'poll_run_id'=>$requiredBig,
            'device_id'=>$requiredBig,
            'metric_key'=>['type'=>$metric,'nullable'=>false,'default'=>null,'collation'=>$binary],
            'metric_value'=>$requiredBig,
            'observed_at'=>['type'=>'datetime','nullable'=>false,'default'=>null],
            'recorded_at'=>$currentDate,
        ],
        'network_device_metric_rollups'=>[
            'tenant_id'=>$requiredInt,
            'device_id'=>$requiredBig,
            'bucket_kind'=>['type'=>"enum('hour','day')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'bucket_start'=>['type'=>'datetime','nullable'=>false,'default'=>null],
            'metric_key'=>['type'=>$metric,'nullable'=>false,'default'=>null,'collation'=>$binary],
            'sample_count'=>['type'=>'int unsigned','nullable'=>false,'default'=>null],
            'minimum_value'=>$requiredBig,
            'maximum_value'=>$requiredBig,
            'value_sum'=>['type'=>'decimal(30,0) unsigned','nullable'=>false,'default'=>null],
            'average_value'=>['type'=>'decimal(24,4) unsigned','nullable'=>false,'default'=>null],
            'first_observed_at'=>['type'=>'datetime','nullable'=>false,'default'=>null],
            'last_observed_at'=>['type'=>'datetime','nullable'=>false,'default'=>null],
            'updated_at'=>['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp','extra'=>'on update current_timestamp'],
        ],
    ];
}

/** @return array<string,array<string,array{columns:list<string>,unique:bool}>> */
function mp_snmp_health_expected_indexes(): array
{
    $one = static fn(array $columns, bool $unique): array => ['columns'=>$columns,'unique'=>$unique];
    return [
        'network_poll_runs'=>[
            'PRIMARY'=>$one(['id'],true),
            'fk_netpollrun_agent'=>$one(['collector_agent_id'],false),
            'idx_netpollrun_profile_time'=>$one(['tenant_id','profile_id','scheduled_at'],false),
            'idx_netpollrun_retention'=>$one(['tenant_id','run_status','finished_at','id'],false),
            'idx_netpollrun_status'=>$one(['tenant_id','run_status','scheduled_at'],false),
            'uq_netpollrun_generation'=>$one(['tenant_id','profile_id','lease_generation'],true),
            'uq_netpollrun_tenant_id'=>$one(['tenant_id','id'],true),
        ],
        'network_poll_run_targets'=>[
            'PRIMARY'=>$one(['tenant_id','poll_run_id','device_id'],true),
            'fk_netpolltarget_device'=>$one(['tenant_id','device_id'],false),
            'uq_netpolltarget_ip'=>$one(['tenant_id','poll_run_id','ip_address'],true),
            'uq_netpolltarget_ordinal'=>$one(['tenant_id','poll_run_id','target_ordinal'],true),
        ],
        'network_device_poll_state'=>[
            'PRIMARY'=>$one(['tenant_id','device_id'],true),
            'fk_netpollstate_run'=>$one(['tenant_id','last_poll_run_id'],false),
            'idx_netpollstate_due'=>$one(['tenant_id','profile_id','next_poll_at','current_status'],false),
        ],
        'network_device_metric_samples'=>[
            'PRIMARY'=>$one(['id'],true),
            'fk_netmetricsample_target'=>$one(['tenant_id','poll_run_id','device_id'],false),
            'idx_netmetricsample_device_time'=>$one(['tenant_id','device_id','metric_key','observed_at'],false),
            'idx_netmetricsample_prune'=>$one(['tenant_id','observed_at','id'],false),
            'uq_netmetricsample_run_metric'=>$one(['tenant_id','device_id','poll_run_id','metric_key'],true),
        ],
        'network_device_metric_rollups'=>[
            'PRIMARY'=>$one(['tenant_id','device_id','bucket_kind','bucket_start','metric_key'],true),
            'idx_netmetricrollup_bucket'=>$one(['tenant_id','bucket_kind','bucket_start','metric_key'],false),
        ],
    ];
}

/** @return array<string,array<string,array{columns:list<string>,table:string,ref:list<string>,delete:string}>> */
function mp_snmp_health_expected_fks(): array
{
    $one = static fn(array $columns,string $table,array $ref,string $delete): array =>
        ['columns'=>$columns,'table'=>$table,'ref'=>$ref,'delete'=>$delete];
    return [
        'network_poll_runs'=>[
            'fk_netpollrun_agent'=>$one(['collector_agent_id'],'agents',['id'],'RESTRICT'),
            'fk_netpollrun_profile'=>$one(['tenant_id','profile_id'],'network_scan_profiles',['tenant_id','id'],'RESTRICT'),
            'fk_netpollrun_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
        ],
        'network_poll_run_targets'=>[
            'fk_netpolltarget_device'=>$one(['tenant_id','device_id'],'network_devices',['tenant_id','id'],'RESTRICT'),
            'fk_netpolltarget_run'=>$one(['tenant_id','poll_run_id'],'network_poll_runs',['tenant_id','id'],'CASCADE'),
            'fk_netpolltarget_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
        ],
        'network_device_poll_state'=>[
            'fk_netpollstate_device'=>$one(['tenant_id','device_id'],'network_devices',['tenant_id','id'],'CASCADE'),
            'fk_netpollstate_profile'=>$one(['tenant_id','profile_id'],'network_scan_profiles',['tenant_id','id'],'RESTRICT'),
            'fk_netpollstate_run'=>$one(['tenant_id','last_poll_run_id'],'network_poll_runs',['tenant_id','id'],'RESTRICT'),
            'fk_netpollstate_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
        ],
        'network_device_metric_samples'=>[
            'fk_netmetricsample_target'=>$one(['tenant_id','poll_run_id','device_id'],'network_poll_run_targets',['tenant_id','poll_run_id','device_id'],'CASCADE'),
            'fk_netmetricsample_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
        ],
        'network_device_metric_rollups'=>[
            'fk_netmetricrollup_device'=>$one(['tenant_id','device_id'],'network_devices',['tenant_id','id'],'CASCADE'),
            'fk_netmetricrollup_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
        ],
    ];
}

/** @return array<string,array<string,string>> */
function mp_snmp_health_expected_checks(): array
{
    return [
        'network_poll_runs'=>[
            'ck_netpollrun_counts'=>'((targets_attempted<=128)and(targets_reachable<=targets_attempted)'
                .'and(targets_failed<=targets_attempted)and((targets_reachable+targets_failed)=targets_attempted)'
                .'and(is_truncatedin(0,1)))',
            'ck_netpollrun_generation'=>'(lease_generation>=1)',
            'ck_netpollrun_status'=>"(((run_status='queued')and(failure_code='')and(targets_attempted=0)"
                ."and(is_truncated=0)and(started_atisnull)and(finished_atisnull))or((run_status='running')"
                ."and(failure_code='')and(started_atisnotnull)and(targets_attempted=0)and(is_truncated=0)"
                ."and(finished_atisnull))or((run_status='completed')and(failure_code='')and(targets_attempted>=1)"
                ."and(targets_reachable=targets_attempted)and(targets_failed=0)and(is_truncated=0)"
                ."and(started_atisnotnull)and(finished_atisnotnull))or((run_status='partial')and(failure_code='')"
                ."and(targets_attempted>=1)and((targets_reachable>0)or(is_truncated=1))"
                ."and((targets_failed>0)or(is_truncated=1))and(started_atisnotnull)and(finished_atisnotnull))"
                ."or((run_status='failed')and(failure_code<>'')and(targets_attempted>=1)"
                ."and(targets_reachable=0)and(targets_failed=targets_attempted)and(is_truncated=0)"
                ."and(started_atisnotnull)and(finished_atisnotnull))or((run_status='cancelled')"
                ."and(failure_code='')and(targets_attempted=0)and(is_truncated=0)and(finished_atisnotnull)))",
            'ck_netpollrun_times'=>'(((started_atisnull)or(started_at>=scheduled_at))'
                .'and((finished_atisnull)or(started_atisnull)or(finished_at>=started_at)))',
        ],
        'network_poll_run_targets'=>[
            'ck_netpolltarget_metrics'=>'(((sys_uptime_ticksisnull)or(sys_uptime_ticks<=4294967295))'
                .'and((response_msisnull)or(response_ms<=60000)))',
            'ck_netpolltarget_ordinal'=>'(target_ordinalbetween1and128)',
            'ck_netpolltarget_status'=>"(((target_status='pending')and(failure_code='')"
                ."and(sys_uptime_ticksisnull)and(response_msisnull)and(sampled_atisnull))"
                ."or((target_status='reachable')and(failure_code='')and(sys_uptime_ticksisnotnull)and(response_msisnotnull)"
                ."and(sampled_atisnotnull))or((target_status='failed')and(failure_code<>'')"
                ."and(sys_uptime_ticksisnull)and(response_msisnull)and(sampled_atisnotnull)))",
            'ck_netpolltarget_time'=>'((sampled_atisnull)or(sampled_at>=assigned_at))',
        ],
        'network_device_poll_state'=>[
            'ck_netpollstate_metrics'=>'(((sys_uptime_ticksisnull)or(sys_uptime_ticks<=4294967295))'
                .'and((response_msisnull)or(response_ms<=60000)))',
            'ck_netpollstate_status'=>"(((current_status='never')and(last_failure_code='none')"
                ."and(consecutive_failures=0)and(last_poll_run_idisnull)and(last_attempt_atisnull)"
                ."and(last_success_atisnull)and(last_failure_atisnull)and(next_poll_atisnull)"
                ."and(sys_uptime_ticksisnull)and(response_msisnull))"
                ."or((current_status='reachable')"
                ."and(last_failure_code='none')and(consecutive_failures=0)and(last_poll_run_idisnotnull)"
                ."and(last_attempt_atisnotnull)and(last_success_atisnotnull)and(next_poll_atisnotnull)"
                ."and(sys_uptime_ticksisnotnull)and(response_msisnotnull))or((current_status='degraded')and(last_failure_code<>'none')"
                ."and(consecutive_failuresbetween1and2)and(last_poll_run_idisnotnull)and(last_attempt_atisnotnull)"
                ."and(last_failure_atisnotnull)and(next_poll_atisnotnull))or((current_status='unreachable')and(last_failure_code<>'none')"
                ."and(consecutive_failures>=3)and(last_poll_run_idisnotnull)and(last_attempt_atisnotnull)"
                ."and(last_failure_atisnotnull)and(next_poll_atisnotnull)))",
            'ck_netpollstate_times'=>'(((last_success_atisnull)or(last_success_at<=last_attempt_at))'
                .'and((last_failure_atisnull)or(last_failure_at<=last_attempt_at))'
                .'and((next_poll_atisnull)or(last_attempt_atisnull)or(next_poll_at>=last_attempt_at)))',
        ],
        'network_device_metric_samples'=>[
            'ck_netmetricsample_value'=>"(((metric_key='reachability')and(metric_value<=1))"
                ."or((metric_key='sys_uptime_ticks')and(metric_value<=4294967295))"
                ."or((metric_key='response_ms')and(metric_value<=60000)))",
        ],
        'network_device_metric_rollups'=>[
            'ck_netmetricrollup_bucket'=>"((minute(bucket_start)=0)and(second(bucket_start)=0)"
                ."and((bucket_kind='hour')or(hour(bucket_start)=0)))",
            'ck_netmetricrollup_count'=>'(sample_countbetween1and100000)',
            'ck_netmetricrollup_times'=>"((first_observed_at<=last_observed_at)and(first_observed_at>=bucket_start)"
                ."and(((bucket_kind='hour')and(last_observed_at<(bucket_start+interval1hour)))"
                ."or((bucket_kind='day')and(last_observed_at<(bucket_start+interval1day)))))",
            'ck_netmetricrollup_values'=>"((minimum_value<=maximum_value)and(average_value>=minimum_value)"
                ."and(average_value<=maximum_value)and(value_sum>=(minimum_value*sample_count))"
                ."and(value_sum<=(maximum_value*sample_count))and(((metric_key='reachability')"
                ."and(maximum_value<=1))or((metric_key='sys_uptime_ticks')and(maximum_value<=4294967295))"
                ."or((metric_key='response_ms')and(maximum_value<=60000))))",
        ],
    ];
}

function mp_snmp_health_exec_section(string $sql): string
{
    $pos = strpos($sql, MP_MIG_START_MARKER);
    return $pos === false ? '' : substr($sql, $pos);
}

function mp_snmp_health_exec_section_sha(string $sql): string
{
    $exec = mp_snmp_health_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}

/** @return list<string> */
function mp_snmp_health_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function mp_snmp_health_payload_shape_valid(array $statements): bool
{
    if (count($statements) !== 7 || $statements[0] !== rtrim(MP_MIG_START_MARKER, ';')
        || !str_starts_with($statements[1], "SET time_zone = '+00:00'")) return false;
    foreach (mp_snmp_health_tables() as $index=>$table) {
        if (!str_contains($statements[$index + 2], 'CREATE TABLE IF NOT EXISTS ' . $table)) return false;
    }
    return true;
}

/** @return array<string,mixed> */
function mp_snmp_health_load_db_config(string $portalRoot): array
{
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mp_snmp_health_fail('config.php not found under the portal root');
    $config = require $path;
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        mp_snmp_health_fail('config.php has no db section');
    }
    foreach (['host','name','user','pass'] as $key) {
        if (!array_key_exists($key, $config['db'])) mp_snmp_health_fail('config.php db section is incomplete');
    }
    return $config['db'];
}

function mp_snmp_health_connect(array $db): PDO
{
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",
            $db['user'], $db['pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) {
        mp_snmp_health_fail('database connection failed');
    }
}

function mp_snmp_health_table_exists(PDO $pdo,string $schema,string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() > 0;
}

function mp_snmp_health_table_collation(PDO $pdo,string $schema,string $table): string
{
    $st = $pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return strtolower((string)$st->fetchColumn());
}

/** @return array<string,array<string,mixed>> */
function mp_snmp_health_columns(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT COLUMN_NAME AS column_name,COLUMN_TYPE AS column_type,
        IS_NULLABLE AS is_nullable,COLUMN_DEFAULT AS column_default,EXTRA AS extra,COLLATION_NAME AS collation_name
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['column_name']] = [
            'column_type'=>strtolower((string)$row['column_type']),
            'nullable'=>strcasecmp((string)$row['is_nullable'], 'YES') === 0,
            'default'=>$row['column_default'],
            'extra'=>strtolower(trim((string)$row['extra'])),
            'collation'=>strtolower((string)($row['collation_name'] ?? '')),
        ];
    }
    return $out;
}

/** @return array<string,array{columns:list<string>,unique:bool}> */
function mp_snmp_health_indexes(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT INDEX_NAME AS index_name,COLUMN_NAME AS column_name,
        SEQ_IN_INDEX AS seq_in_index,NON_UNIQUE AS non_unique FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['index_name'];
        $out[$name]['columns'][] = (string)$row['column_name'];
        $out[$name]['unique'] = (int)$row['non_unique'] === 0;
    }
    return $out;
}

/** @return array<string,array{columns:list<string>,table:string,ref:list<string>,delete:string}> */
function mp_snmp_health_foreign_keys(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT k.CONSTRAINT_NAME AS constraint_name,k.COLUMN_NAME AS column_name,
        k.REFERENCED_TABLE_NAME AS referenced_table_name,k.REFERENCED_COLUMN_NAME AS referenced_column_name,
        r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r
          ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
        WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['constraint_name'];
        $out[$name]['columns'][] = (string)$row['column_name'];
        $out[$name]['table'] = (string)$row['referenced_table_name'];
        $out[$name]['ref'][] = (string)$row['referenced_column_name'];
        $out[$name]['delete'] = strtoupper((string)$row['delete_rule']);
    }
    return $out;
}

/** @return array<string,string> */
function mp_snmp_health_checks(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare("SELECT tc.CONSTRAINT_NAME AS constraint_name,cc.CHECK_CLAUSE AS check_clause
        FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc
          ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
        WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' AND tc.ENFORCED='YES'
        ORDER BY tc.CONSTRAINT_NAME");
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['constraint_name']] = mp_snmp_health_norm_check((string)$row['check_clause']);
    }
    return $out;
}

function mp_snmp_health_advisory_lock_acquire(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_MIG_ADVISORY_LOCK]) && (int)$st->fetchColumn() === 1;
}

function mp_snmp_health_advisory_lock_release(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_MIG_ADVISORY_LOCK]);
    } catch (Throwable $e) { }
}

/** @return array<string,mixed> */
function mp_snmp_health_snapshot(PDO $pdo,string $schema): array
{
    $expectedColumns = mp_snmp_health_expected_columns();
    $expectedIndexes = mp_snmp_health_expected_indexes();
    $expectedFks = mp_snmp_health_expected_fks();
    $expectedChecks = mp_snmp_health_expected_checks();
    $tables = mp_snmp_health_tables();
    $mismatches = [];
    $exact = [];
    $present = [];
    $rowTotal = 0;
    $rowsByTable = [];
    foreach ($tables as $table) {
        if (!mp_snmp_health_table_exists($pdo,$schema,$table)) {
            $exact[$table] = false;
            continue;
        }
        $present[] = $table;
        $ok = true;
        $hasRows = (int)$pdo->query('SELECT EXISTS(SELECT 1 FROM `' . $table . '` LIMIT 1)')->fetchColumn();
        $rowsByTable[$table] = $hasRows;
        $rowTotal += $hasRows;
        if (mp_snmp_health_table_collation($pdo,$schema,$table) !== 'utf8mb4_bin') {
            $ok = false; $mismatches[] = "$table collation mismatch";
        }
        $columns = mp_snmp_health_columns($pdo,$schema,$table);
        if (array_keys($columns) !== array_keys($expectedColumns[$table])) {
            $ok = false; $mismatches[] = "$table column set or order mismatch";
        }
        foreach ($expectedColumns[$table] as $name=>$spec) {
            if (!mp_snmp_health_column_matches($columns[$name] ?? null, $spec)) {
                $ok = false; $mismatches[] = "$table column $name mismatch";
            }
        }
        $indexes = mp_snmp_health_indexes($pdo,$schema,$table);
        $wantedIndexes = $expectedIndexes[$table];
        ksort($indexes); ksort($wantedIndexes);
        if ($indexes !== $wantedIndexes) {
            $ok = false; $mismatches[] = "$table index set mismatch";
        }
        $fks = mp_snmp_health_foreign_keys($pdo,$schema,$table);
        $wantedFks = $expectedFks[$table];
        ksort($fks); ksort($wantedFks);
        if ($fks !== $wantedFks) {
            $ok = false; $mismatches[] = "$table foreign key set mismatch";
        }
        $checks = mp_snmp_health_checks($pdo,$schema,$table);
        $wantedChecks = $expectedChecks[$table];
        ksort($checks); ksort($wantedChecks);
        if ($checks !== $wantedChecks) {
            $ok = false;
            foreach ($wantedChecks as $name=>$expectedClause) {
                if (($checks[$name] ?? null) !== $expectedClause) {
                    $actual = $checks[$name] ?? '<missing>';
                    $mismatches[] = "$table check constraint $name mismatch: actual=$actual";
                }
            }
            foreach (array_diff_key($checks,$wantedChecks) as $name=>$actual) {
                $mismatches[] = "$table unexpected check constraint $name: actual=$actual";
            }
        }
        $exact[$table] = $ok;
    }
    $prefix = true;
    $seenAbsent = false;
    foreach ($tables as $table) {
        $exists = in_array($table, $present, true);
        if (!$exists) $seenAbsent = true;
        elseif ($seenAbsent || empty($exact[$table])) $prefix = false;
    }
    $all = count($present) === count($tables) && !in_array(false, $exact, true);
    $partial = $prefix && !$all && $rowTotal === 0;
    return [
        'table_exists'=>in_array(MP_MIG_TABLE,$present,true),
        'schema_ok'=>$all,
        'row_count'=>$rowTotal,
        'row_count_is_nonempty_table_count'=>true,
        'column_exists'=>$all,
        'column_ok'=>$all,
        'partial_create_ok'=>$partial,
        'present_tables'=>$present,
        'rows_by_table'=>$rowsByTable,
        'drift'=>!$all && !$partial,
        'mismatches'=>array_slice($mismatches,0,40),
    ];
}

function mp_snmp_health_arg(array $argv,string $name): ?string
{
    $index = array_search($name,$argv,true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

if (defined('MP_SNMP_HEALTH_APPLIER_PURE_TESTS')) return;

$argv = $_SERVER['argv'] ?? [];
$sub = $argv[1] ?? '';
if ($sub === 'introspect') {
    $portal = mp_snmp_health_arg($argv,'--portal-root');
    if ($portal === null || $portal === '') mp_snmp_health_fail('--portal-root is required');
    $db = mp_snmp_health_load_db_config($portal);
    $pdo = mp_snmp_health_connect($db);
    mp_snmp_health_emit(['action'=>'introspect'] + mp_snmp_health_snapshot($pdo,(string)$db['name']));
}
if ($sub === 'validate-manifest') {
    $path = mp_snmp_health_arg($argv,'--manifest');
    if ($path === null || !is_file($path)) mp_snmp_health_fail('--manifest is required');
    try {
        $manifest = json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mp_snmp_health_fail('manifest is not valid JSON');
    }
    if (!is_array($manifest)) mp_snmp_health_fail('manifest is not an object');
    foreach (['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'] as $key) {
        if (!array_key_exists($key,$manifest)) mp_snmp_health_fail("manifest missing key: $key");
    }
    if ($manifest['kind'] !== 'milepost-migration-package' || $manifest['schemaVersion'] !== '1.0.0') {
        mp_snmp_health_fail('manifest identity mismatch');
    }
    if ($manifest['migrationId'] !== MP_MIG_ID || $manifest['repoPath'] !== MP_MIG_REPO_PATH
        || $manifest['fileName'] !== basename(MP_MIG_REPO_PATH)) {
        mp_snmp_health_fail('manifest migration identity mismatch');
    }
    if (!preg_match('/^[0-9a-f]{40}$/',(string)$manifest['targetSha'])) {
        mp_snmp_health_fail('manifest targetSha is invalid');
    }
    if ($manifest['fullSha256'] !== MP_MIG_FULL_SHA256 || $manifest['execSha256'] !== MP_MIG_EXEC_SHA256
        || (string)$manifest['mode'] !== MP_MIG_MODE) {
        mp_snmp_health_fail('manifest pin mismatch');
    }
    if (!is_int($manifest['sizeBytes']) || $manifest['sizeBytes'] <= 0 || $manifest['sizeBytes'] > 65536) {
        mp_snmp_health_fail('manifest sizeBytes is invalid');
    }
    echo $manifest['targetSha'], "\n";
    exit(0);
}
if ($sub === 'backup-defaults') {
    $portal = mp_snmp_health_arg($argv,'--portal-root');
    $out = mp_snmp_health_arg($argv,'--out');
    if ($portal === null || $portal === '') mp_snmp_health_fail('--portal-root is required');
    if ($out === null || $out === '') mp_snmp_health_fail('--out is required');
    $db = mp_snmp_health_load_db_config($portal);
    $quote = static fn(string $value): string => '"' . str_replace(['\\','"'],['\\\\','\\"'],$value) . '"';
    $passwordKey = 'pass' . 'word=';
    $lines = ['[client]','host=' . $quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = $passwordKey . $quote((string)$db['pass']);
    $lines[] = '[mysqldump]';
    $lines[] = 'host=' . $quote((string)$db['host']);
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = $passwordKey . $quote((string)$db['pass']);
    $old = umask(0077);
    $ok = @file_put_contents($out,implode("\n",$lines) . "\n");
    umask($old);
    if ($ok === false) mp_snmp_health_fail('could not write the backup options file');
    @chmod($out,0600);
    echo (string)$db['name'], "\n";
    exit(0);
}
if ($sub === 'apply') {
    $portal = mp_snmp_health_arg($argv,'--portal-root');
    $file = mp_snmp_health_arg($argv,'--migration-file');
    if ($portal === null || $portal === '') mp_snmp_health_fail('--portal-root is required');
    if ($file === null || !is_file($file)) mp_snmp_health_fail('--migration-file is required');
    $sql = file_get_contents($file);
    if ($sql === false || hash('sha256',$sql) !== MP_MIG_FULL_SHA256
        || mp_snmp_health_exec_section_sha($sql) !== MP_MIG_EXEC_SHA256) {
        mp_snmp_health_fail('migration payload checksum mismatch: refused');
    }
    $statements = mp_snmp_health_split_statements(
        mp_snmp_health_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));
    if (!mp_snmp_health_payload_shape_valid($statements)) {
        mp_snmp_health_fail('migration payload statement shape mismatch: refused');
    }
    $db = mp_snmp_health_load_db_config($portal);
    $pdo = mp_snmp_health_connect($db);
    $schema = (string)$db['name'];
    if (!mp_snmp_health_advisory_lock_acquire($pdo)) {
        mp_snmp_health_fail('migration advisory lock is already held: refused');
    }
    try {
        foreach (['tenants','agents','network_scan_profiles','network_devices'] as $required) {
            if (!mp_snmp_health_table_exists($pdo,$schema,$required)) {
                throw new RuntimeException("missing prerequisite $required");
            }
        }
        $pre = mp_snmp_health_snapshot($pdo,$schema);
        if (!empty($pre['drift'])) throw new RuntimeException('existing object drift');
        $pdo->exec($statements[0]);
        $pdo->exec($statements[1]);
        $present = array_flip($pre['present_tables']);
        foreach (mp_snmp_health_tables() as $index=>$table) {
            if (!isset($present[$table])) $pdo->exec($statements[$index + 2]);
        }
    } catch (Throwable $e) {
        mp_snmp_health_advisory_lock_release($pdo);
        if (str_starts_with($e->getMessage(),'missing prerequisite ')) {
            mp_snmp_health_fail($e->getMessage() . ' - apply the SNMP foundation migration first');
        }
        if ($e->getMessage() === 'existing object drift') {
            mp_snmp_health_fail('an existing SNMP health object is not in an exact resumable empty prefix');
        }
        mp_snmp_health_fail('migration execution failed');
    }
    $snapshot = mp_snmp_health_snapshot($pdo,$schema);
    mp_snmp_health_advisory_lock_release($pdo);
    mp_snmp_health_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']] + $snapshot);
}
mp_snmp_health_fail('unknown subcommand');
