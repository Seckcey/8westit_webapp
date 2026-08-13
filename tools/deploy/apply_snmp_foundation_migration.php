<?php
/** Protected applier/verifier for the inert Phase 7.3 SNMP control-plane schema. CLI only. */
declare(strict_types=1);

const MP_MIG_ID = 'phase7_3_snmp_foundation';
const MP_MIG_TABLE = 'network_credentials';
const MP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql';
const MP_MIG_EXEC_SHA256 = 'f0509656b08e0bbc790b40c37a7a0b46eb53bdf5f414bcd66ecd2dade91344b3';
const MP_MIG_FULL_SHA256 = 'fdab0bce7aa617b9b0363afcb3ab4cd5322d777b628b224298977c8300c6ebb6';
const MP_MIG_MODE = '100644';
const MP_MIG_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MIG_ADVISORY_LOCK = 'milepost:migration:phase7_3_snmp_foundation';

function mp_snmp_fail(string $reason): void { fwrite(STDERR, "migration applier: $reason\n"); exit(1); }
function mp_snmp_emit(array $value): void {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n"; exit(0);
}
function mp_snmp_norm_type(string $type): string {
    $type = strtolower(trim($type));
    return (string)preg_replace('/^(int|integer|bigint|mediumint|smallint)\(\d+\)/', '$1', $type);
}
function mp_snmp_norm_default($value): ?string {
    return $value === null ? null : strtolower(trim((string)$value, '()'));
}
function mp_snmp_norm_check(string $clause): string {
    $clause=strtolower(str_replace("\\'","'",$clause));
    $clause=(string)preg_replace('/_[a-z0-9]+(?=\')/','',$clause);
    $clause=(string)preg_replace('/[\s`]+/','',trim($clause));
    return str_replace('octet_length(','length(',$clause);
}
function mp_snmp_column_matches(?array $actual, array $expected): bool {
    if ($actual === null) return false;
    if (isset($expected['type']) && mp_snmp_norm_type((string)($actual['column_type'] ?? '')) !== mp_snmp_norm_type((string)$expected['type'])) return false;
    if (array_key_exists('nullable', $expected) && (bool)$actual['nullable'] !== (bool)$expected['nullable']) return false;
    if (array_key_exists('default', $expected) && mp_snmp_norm_default($actual['default']) !== mp_snmp_norm_default($expected['default'])) return false;
    if (isset($expected['extra']) && strtolower(trim((string)$actual['extra'])) !== strtolower(trim((string)$expected['extra']))) return false;
    if (isset($expected['collation']) && strtolower((string)$actual['collation']) !== strtolower((string)$expected['collation'])) return false;
    return true;
}

/** @return list<string> */
function mp_snmp_tables(): array {
    return ['network_credentials','network_scan_profiles','network_collectors',
        'network_scan_runs','network_devices','network_device_addresses'];
}

/** @return array<string,list<string>> */
function mp_snmp_expected_column_order(): array {
    return [
        'network_credentials' => ['id','tenant_id','client_id','label','protocol_version','security_level',
            'username','auth_protocol','privacy_protocol','secret_enc','key_version','is_active',
            'last_test_status','last_tested_at','rotated_at','created_by','created_at','updated_at'],
        'network_scan_profiles' => ['id','tenant_id','client_id','site_id','credential_id','name','cidrs_json',
            'protocol_policy','discovery_interval_min','polling_interval_sec','max_hosts','is_enabled',
            'lease_owner_agent_id','lease_token_hash','lease_generation','lease_acquired_at','lease_renewed_at',
            'lease_expires_at','created_by','created_at','updated_at'],
        'network_collectors' => ['id','tenant_id','profile_id','agent_id','collector_role','priority_rank',
            'is_enabled','active_primary_profile_id','assigned_at','last_success_at'],
        'network_scan_runs' => ['id','tenant_id','profile_id','collector_agent_id','run_status','failure_code',
            'hosts_attempted','hosts_reachable','devices_identified','is_truncated','queued_at','started_at','finished_at'],
        'network_devices' => ['id','tenant_id','client_id','site_id','discovery_profile_id','durable_key',
            'identity_source','engine_id_hex','chassis_id_hex','base_mac','serial_number','sys_object_id',
            'sys_name','sys_description','vendor','model','device_status','first_seen_at','last_seen_at','updated_at'],
        'network_device_addresses' => ['id','tenant_id','device_id','ip_address','prefix_length','is_primary',
            'first_seen_at','last_seen_at'],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_expected_critical_columns(): array {
    $id = ['type'=>'int unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'];
    $tenant = ['type'=>'int unsigned','nullable'=>false,'default'=>null];
    return [
        'network_credentials' => [
            'id'=>$id, 'tenant_id'=>$tenant, 'client_id'=>$tenant,
            'protocol_version'=>['type'=>"enum('v3','v2c')",'nullable'=>false,'default'=>'v3','collation'=>'utf8mb4_bin'],
            'security_level'=>['type'=>"enum('auth_priv','auth_no_priv','community')",'nullable'=>false,'default'=>'auth_priv','collation'=>'utf8mb4_bin'],
            'secret_enc'=>['type'=>'varbinary(2048)','nullable'=>false,'default'=>null],
            'key_version'=>['type'=>'int unsigned','nullable'=>false,'default'=>'1'],
            'is_active'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
        ],
        'network_scan_profiles' => [
            'id'=>$id, 'tenant_id'=>$tenant, 'client_id'=>$tenant,
            'cidrs_json'=>['type'=>'json','nullable'=>false,'default'=>null],
            'protocol_policy'=>['type'=>"enum('v3_only','v3_preferred','v2c_only')",'nullable'=>false,'default'=>'v3_only','collation'=>'utf8mb4_bin'],
            'discovery_interval_min'=>['type'=>'int unsigned','nullable'=>false,'default'=>'360'],
            'polling_interval_sec'=>['type'=>'int unsigned','nullable'=>false,'default'=>'300'],
            'max_hosts'=>['type'=>'int unsigned','nullable'=>false,'default'=>'4096'],
            'is_enabled'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'lease_owner_agent_id'=>['type'=>'int unsigned','nullable'=>true,'default'=>null],
            'lease_token_hash'=>['type'=>'char(64)','nullable'=>true,'default'=>null,'collation'=>'ascii_bin'],
            'lease_generation'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>'0'],
            'lease_acquired_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
            'lease_renewed_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
            'lease_expires_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
        ],
        'network_collectors' => [
            'id'=>$id, 'tenant_id'=>$tenant, 'profile_id'=>$tenant, 'agent_id'=>$tenant,
            'collector_role'=>['type'=>"enum('primary','standby')",'nullable'=>false,'default'=>'standby','collation'=>'utf8mb4_bin'],
            'priority_rank'=>['type'=>'int unsigned','nullable'=>false,'default'=>'100'],
            'is_enabled'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'active_primary_profile_id'=>['type'=>'int unsigned','nullable'=>true,'default'=>null,'extra'=>'stored generated'],
        ],
        'network_scan_runs' => [
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$tenant, 'profile_id'=>$tenant,
            'run_status'=>['type'=>"enum('queued','running','completed','partial','failed','cancelled')",'nullable'=>false,'default'=>'queued','collation'=>'utf8mb4_bin'],
            'hosts_attempted'=>['type'=>'int unsigned','nullable'=>false,'default'=>'0'],
            'hosts_reachable'=>['type'=>'int unsigned','nullable'=>false,'default'=>'0'],
            'devices_identified'=>['type'=>'int unsigned','nullable'=>false,'default'=>'0'],
        ],
        'network_devices' => [
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$tenant, 'client_id'=>$tenant, 'discovery_profile_id'=>$tenant,
            'durable_key'=>['type'=>'char(64)','nullable'=>false,'default'=>null,'collation'=>'utf8mb4_bin'],
            'identity_source'=>['type'=>"enum('engine_id','chassis_id','serial','base_mac','provisional_ip')",'nullable'=>false,'default'=>null,'collation'=>'utf8mb4_bin'],
            'device_status'=>['type'=>"enum('discovered','reachable','unreachable','retired')",'nullable'=>false,'default'=>'discovered','collation'=>'utf8mb4_bin'],
        ],
        'network_device_addresses' => [
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$tenant, 'device_id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null],
            'ip_address'=>['type'=>'varchar(45)','nullable'=>false,'default'=>null,'collation'=>'utf8mb4_bin'],
            'prefix_length'=>['type'=>'tinyint unsigned','nullable'=>true,'default'=>null],
        ],
    ];
}

/** @return array<string,array<string,array{columns:list<string>,unique:bool}>> */
function mp_snmp_expected_indexes(): array {
    $one = static fn(array $columns, bool $unique): array =>
        ['columns'=>$columns, 'unique'=>$unique];
    return [
        'network_credentials'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netcred_client'=>$one(['client_id'],false),
            'fk_netcred_user'=>$one(['created_by'],false),
            'uq_netcred_owner_id'=>$one(['tenant_id','client_id','id'],true),
            'uq_netcred_tenant_client_label'=>$one(['tenant_id','client_id','label'],true),
        ],
        'network_scan_profiles'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netprof_client'=>$one(['client_id'],false),
            'fk_netprof_cred'=>$one(['tenant_id','client_id','credential_id'],false),
            'fk_netprof_lease_agent'=>$one(['lease_owner_agent_id'],false),
            'fk_netprof_site'=>$one(['site_id'],false), 'fk_netprof_user'=>$one(['created_by'],false),
            'idx_netprof_lease_expiry'=>$one(['lease_expires_at','lease_owner_agent_id'],false),
            'idx_netprof_lease_owner'=>$one(['tenant_id','lease_owner_agent_id','lease_token_hash'],false),
            'uq_netprof_owner_id'=>$one(['tenant_id','client_id','id'],true),
            'uq_netprof_tenant_client_name'=>$one(['tenant_id','client_id','name'],true),
            'uq_netprof_tenant_id'=>$one(['tenant_id','id'],true),
        ],
        'network_collectors'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netcollector_agent'=>$one(['agent_id'],false),
            'idx_netcollector_election'=>$one(['tenant_id','profile_id','is_enabled','collector_role','priority_rank'],false),
            'uq_netcollector_one_primary'=>$one(['tenant_id','active_primary_profile_id'],true),
            'uq_netcollector_profile_agent'=>$one(['profile_id','agent_id'],true),
        ],
        'network_scan_runs'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netscan_agent'=>$one(['collector_agent_id'],false),
            'idx_netscan_profile_time'=>$one(['tenant_id','profile_id','queued_at'],false),
            'idx_netscan_status'=>$one(['tenant_id','run_status','queued_at'],false),
        ],
        'network_devices'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netdev_client'=>$one(['client_id'],false),
            'fk_netdev_profile'=>$one(['tenant_id','client_id','discovery_profile_id'],false),
            'fk_netdev_site'=>$one(['site_id'],false),
            'idx_netdev_health'=>$one(['tenant_id','client_id','device_status','last_seen_at'],false),
            'uq_netdev_tenant_client_key'=>$one(['tenant_id','client_id','durable_key'],true),
            'uq_netdev_tenant_id'=>$one(['tenant_id','id'],true),
        ],
        'network_device_addresses'=>[
            'PRIMARY'=>$one(['id'],true), 'fk_netaddr_device'=>$one(['tenant_id','device_id'],false),
            'idx_netaddr_tenant_ip'=>$one(['tenant_id','ip_address'],false),
            'uq_netaddr_device_ip'=>$one(['device_id','ip_address'],true),
        ],
    ];
}

/** @return array<string,array<string,array{columns:list<string>,table:string,ref:list<string>,delete:string}>> */
function mp_snmp_expected_fks(): array {
    $one = static fn(array $cols,string $table,array $ref,string $delete): array =>
        ['columns'=>$cols,'table'=>$table,'ref'=>$ref,'delete'=>$delete];
    return [
        'network_credentials'=>[
            'fk_netcred_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netcred_client'=>$one(['client_id'],'clients',['id'],'RESTRICT'),
            'fk_netcred_user'=>$one(['created_by'],'users',['id'],'SET NULL'),
        ],
        'network_scan_profiles'=>[
            'fk_netprof_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netprof_client'=>$one(['client_id'],'clients',['id'],'RESTRICT'),
            'fk_netprof_site'=>$one(['site_id'],'sites',['id'],'RESTRICT'),
            'fk_netprof_cred'=>$one(['tenant_id','client_id','credential_id'],'network_credentials',['tenant_id','client_id','id'],'RESTRICT'),
            'fk_netprof_lease_agent'=>$one(['lease_owner_agent_id'],'agents',['id'],'RESTRICT'),
            'fk_netprof_user'=>$one(['created_by'],'users',['id'],'SET NULL'),
        ],
        'network_collectors'=>[
            'fk_netcollector_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netcollector_profile'=>$one(['tenant_id','profile_id'],'network_scan_profiles',['tenant_id','id'],'RESTRICT'),
            'fk_netcollector_agent'=>$one(['agent_id'],'agents',['id'],'RESTRICT'),
        ],
        'network_scan_runs'=>[
            'fk_netscan_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netscan_profile'=>$one(['tenant_id','profile_id'],'network_scan_profiles',['tenant_id','id'],'RESTRICT'),
            'fk_netscan_agent'=>$one(['collector_agent_id'],'agents',['id'],'SET NULL'),
        ],
        'network_devices'=>[
            'fk_netdev_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netdev_client'=>$one(['client_id'],'clients',['id'],'RESTRICT'),
            'fk_netdev_site'=>$one(['site_id'],'sites',['id'],'RESTRICT'),
            'fk_netdev_profile'=>$one(['tenant_id','client_id','discovery_profile_id'],'network_scan_profiles',['tenant_id','client_id','id'],'RESTRICT'),
        ],
        'network_device_addresses'=>[
            'fk_netaddr_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),
            'fk_netaddr_device'=>$one(['tenant_id','device_id'],'network_devices',['tenant_id','id'],'CASCADE'),
        ],
    ];
}

/** @return array<string,array<string,list<string>>> */
function mp_snmp_expected_checks(): array {
    return [
        'network_credentials'=>[
            'ck_netcred_envelope'=>['octet_length(`secret_enc`) >= 29','`key_version` >= 1'],
            'ck_netcred_policy'=>['`protocol_version`',"'v3'",'`security_level`',"'auth_priv'","'v2c'","'community'"],
        ],
        'network_scan_profiles'=>[
            'ck_netprof_bounds'=>['`max_hosts` between 1 and 4096','`discovery_interval_min` between 5 and 10080','`polling_interval_sec` between 30 and 86400'],
            'ck_netprof_enabled_cred'=>['`is_enabled` = 0','`credential_id` is not null'],
            'ck_netprof_lease_state'=>['`lease_owner_agent_id` is null','`lease_token_hash` is null','`lease_generation` >= 1','`lease_expires_at` > `lease_acquired_at`'],
        ],
        'network_collectors'=>[],
        'network_scan_runs'=>[
            'ck_netscan_counts'=>['`hosts_reachable` <= `hosts_attempted`','`devices_identified` <= `hosts_reachable`'],
        ],
        'network_devices'=>[],
        'network_device_addresses'=>[
            'ck_netaddr_ipv4_prefix'=>['`prefix_length` is null','`prefix_length` <= 32'],
        ],
    ];
}

function mp_snmp_exec_section(string $sql): string {
    $pos = strpos($sql, MP_MIG_START_MARKER);
    return $pos === false ? '' : substr($sql, $pos);
}
function mp_snmp_exec_section_sha(string $sql): string {
    $exec = mp_snmp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}
/** @return list<string> */
function mp_snmp_split_statements(string $sql): array {
    $out=[];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement=trim($statement); if ($statement!=='') $out[]=$statement;
    }
    return $out;
}
/** @param list<string> $statements */
function mp_snmp_payload_shape_valid(array $statements): bool {
    if (count($statements)!==8 || $statements[0]!==rtrim(MP_MIG_START_MARKER,';')
        || !str_starts_with($statements[1], "SET time_zone = '+00:00'")) return false;
    foreach (mp_snmp_tables() as $i=>$table) {
        if (!str_contains($statements[$i+2], 'CREATE TABLE IF NOT EXISTS ' . $table)) return false;
    }
    return true;
}

/** @return array<string,mixed> */
function mp_snmp_load_db_config(string $portalRoot): array {
    $path=rtrim($portalRoot,'/\\').'/config/config.php';
    if (!is_file($path)) mp_snmp_fail('config.php not found under the portal root');
    $config=require $path;
    if (!is_array($config)||!isset($config['db'])||!is_array($config['db'])) mp_snmp_fail('config.php has no db section');
    foreach (['host','name','user','pass'] as $key) if (!array_key_exists($key,$config['db'])) mp_snmp_fail('config.php db section is incomplete');
    return $config['db'];
}
function mp_snmp_connect(array $db): PDO {
    $port=!empty($db['port'])?';port='.(int)$db['port']:''; $charset=$db['charset']??'utf8mb4';
    try {
        $pdo=new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",$db['user'],$db['pass'],[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'"); return $pdo;
    } catch (Throwable $e) { mp_snmp_fail('database connection failed'); }
}
function mp_snmp_table_exists(PDO $pdo,string $schema,string $table): bool {
    $st=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]); return (int)$st->fetchColumn()>0;
}
function mp_snmp_table_collation(PDO $pdo,string $schema,string $table): string {
    $st=$pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]); return strtolower((string)$st->fetchColumn());
}
/** @return array<string,array<string,mixed>> */
function mp_snmp_columns(PDO $pdo,string $schema,string $table): array {
    $st=$pdo->prepare('SELECT COLUMN_NAME AS column_name,COLUMN_TYPE AS column_type,
        IS_NULLABLE AS is_nullable,COLUMN_DEFAULT AS column_default,EXTRA AS extra,
        COLLATION_NAME AS collation_name
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) $out[(string)$row['column_name']]=[
        'column_type'=>strtolower((string)$row['column_type']),
        'nullable'=>strcasecmp((string)$row['is_nullable'],'YES')===0,
        'default'=>$row['column_default'], 'extra'=>strtolower(trim((string)$row['extra'])),
        'collation'=>strtolower((string)($row['collation_name']??'')),
    ];
    return $out;
}
/** @return array<string,array{columns:list<string>,unique:bool}> */
function mp_snmp_indexes(PDO $pdo,string $schema,string $table): array {
    $st=$pdo->prepare('SELECT INDEX_NAME AS index_name,COLUMN_NAME AS column_name,
        SEQ_IN_INDEX AS seq_in_index,NON_UNIQUE AS non_unique
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) {
        $name=(string)$row['index_name']; $out[$name]['columns'][]=(string)$row['column_name'];
        $out[$name]['unique']=(int)$row['non_unique']===0;
    }
    return $out;
}
/** @return array<string,array{columns:list<string>,table:string,ref:list<string>,delete:string}> */
function mp_snmp_foreign_keys(PDO $pdo,string $schema,string $table): array {
    $st=$pdo->prepare('SELECT k.CONSTRAINT_NAME AS constraint_name,k.COLUMN_NAME AS column_name,
        k.REFERENCED_TABLE_NAME AS referenced_table_name,
        k.REFERENCED_COLUMN_NAME AS referenced_column_name,r.DELETE_RULE AS delete_rule
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r
          ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
        WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) {
        $name=(string)$row['constraint_name'];
        $out[$name]['columns'][]=(string)$row['column_name'];
        $out[$name]['table']=(string)$row['referenced_table_name'];
        $out[$name]['ref'][]=(string)$row['referenced_column_name'];
        $out[$name]['delete']=strtoupper((string)$row['delete_rule']);
    }
    return $out;
}
/** @return array<string,string> */
function mp_snmp_checks(PDO $pdo,string $schema,string $table): array {
    $st=$pdo->prepare("SELECT tc.CONSTRAINT_NAME AS constraint_name,cc.CHECK_CLAUSE AS check_clause FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc
          ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
        WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' AND tc.ENFORCED='YES'
        ORDER BY tc.CONSTRAINT_NAME");
    $st->execute([$schema,$table]); $out=[];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['constraint_name']]=mp_snmp_norm_check((string)$row['check_clause']);
    }
    return $out;
}
function mp_snmp_advisory_lock_acquire(PDO $pdo): bool {
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)'); return $st->execute([MP_MIG_ADVISORY_LOCK])&&(int)$st->fetchColumn()===1;
}
function mp_snmp_advisory_lock_release(PDO $pdo): void {
    try { $st=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_MIG_ADVISORY_LOCK]); } catch (Throwable $e) { }
}

/** @return array<string,mixed> */
function mp_snmp_snapshot(PDO $pdo,string $schema): array {
    $orders=mp_snmp_expected_column_order(); $critical=mp_snmp_expected_critical_columns();
    $expectedIndexes=mp_snmp_expected_indexes(); $expectedFks=mp_snmp_expected_fks();
    $expectedChecks=mp_snmp_expected_checks(); $tables=mp_snmp_tables();
    $m=[]; $exact=[]; $present=[]; $rowTotal=0; $rowsByTable=[];
    foreach ($tables as $table) {
        if (!mp_snmp_table_exists($pdo,$schema,$table)) { $exact[$table]=false; continue; }
        $present[]=$table;
        $ok=true; $rows=(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
        $rowsByTable[$table]=$rows; $rowTotal+=$rows;
        if (mp_snmp_table_collation($pdo,$schema,$table)!=='utf8mb4_bin') { $ok=false; $m[]="$table collation mismatch"; }
        $columns=mp_snmp_columns($pdo,$schema,$table);
        if (array_keys($columns)!==$orders[$table]) { $ok=false; $m[]="$table column set or order mismatch"; }
        foreach ($critical[$table] as $name=>$spec) if (!mp_snmp_column_matches($columns[$name]??null,$spec)) {
            $ok=false; $m[]="$table column $name mismatch";
        }
        $indexes=mp_snmp_indexes($pdo,$schema,$table); $wantIndexes=$expectedIndexes[$table];
        ksort($indexes); ksort($wantIndexes);
        if ($indexes!==$wantIndexes) { $ok=false; $m[]="$table index set mismatch"; }
        $fks=mp_snmp_foreign_keys($pdo,$schema,$table); $wantFks=$expectedFks[$table];
        ksort($fks); ksort($wantFks);
        if ($fks!==$wantFks) { $ok=false; $m[]="$table foreign key set mismatch"; }
        $checks=mp_snmp_checks($pdo,$schema,$table); $wantChecks=$expectedChecks[$table];
        if (array_keys($checks)!==array_keys($wantChecks)) { $ok=false; $m[]="$table check constraint set mismatch"; }
        foreach ($wantChecks as $name=>$fragments) foreach ($fragments as $fragment)
            if (!isset($checks[$name]) || !str_contains($checks[$name],mp_snmp_norm_check($fragment))) {
                $actual=$checks[$name]??'<missing>';
                $ok=false; $m[]="$table check constraint $name mismatch: actual=$actual"; break;
            }
        $exact[$table]=$ok;
    }

    $prefix=true; $seenAbsent=false;
    foreach ($tables as $table) {
        $exists=in_array($table,$present,true);
        if (!$exists) $seenAbsent=true;
        elseif ($seenAbsent || empty($exact[$table])) $prefix=false;
    }
    $all=count($present)===count($tables) && !in_array(false,$exact,true);
    $partial=$prefix && !$all && $rowTotal===0;
    $drift=!$all && !$partial;
    return [
        'table_exists'=>in_array(MP_MIG_TABLE,$present,true),
        'schema_ok'=>$all,
        'row_count'=>$rowTotal,
        'column_exists'=>$all,
        'column_ok'=>$all,
        'partial_create_ok'=>$partial,
        'present_tables'=>$present,
        'rows_by_table'=>$rowsByTable,
        'drift'=>$drift,
        'mismatches'=>array_slice($m,0,30),
    ];
}
function mp_snmp_arg(array $argv,string $name): ?string {
    $i=array_search($name,$argv,true); return $i===false||!isset($argv[$i+1])?null:(string)$argv[$i+1];
}

if (defined('MP_SNMP_APPLIER_PURE_TESTS')) return;
$argv=$_SERVER['argv']??[]; $sub=$argv[1]??'';
if ($sub==='introspect') {
    $portal=mp_snmp_arg($argv,'--portal-root'); if ($portal===null||$portal==='') mp_snmp_fail('--portal-root is required');
    $db=mp_snmp_load_db_config($portal); $pdo=mp_snmp_connect($db);
    mp_snmp_emit(['action'=>'introspect']+mp_snmp_snapshot($pdo,(string)$db['name']));
}
if ($sub==='validate-manifest') {
    $path=mp_snmp_arg($argv,'--manifest'); if ($path===null||!is_file($path)) mp_snmp_fail('--manifest is required');
    try { $manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { mp_snmp_fail('manifest is not valid JSON'); }
    if (!is_array($manifest)) mp_snmp_fail('manifest is not an object');
    foreach (['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'] as $key)
        if (!array_key_exists($key,$manifest)) mp_snmp_fail("manifest missing key: $key");
    if ($manifest['kind']!=='milepost-migration-package'||$manifest['schemaVersion']!=='1.0.0') mp_snmp_fail('manifest identity mismatch');
    if ($manifest['migrationId']!==MP_MIG_ID||$manifest['repoPath']!==MP_MIG_REPO_PATH||$manifest['fileName']!==basename(MP_MIG_REPO_PATH)) mp_snmp_fail('manifest migration identity mismatch');
    if (!preg_match('/^[0-9a-f]{40}$/',(string)$manifest['targetSha'])) mp_snmp_fail('manifest targetSha is invalid');
    if ($manifest['fullSha256']!==MP_MIG_FULL_SHA256||$manifest['execSha256']!==MP_MIG_EXEC_SHA256||(string)$manifest['mode']!==MP_MIG_MODE) mp_snmp_fail('manifest pin mismatch');
    if (!is_int($manifest['sizeBytes'])||$manifest['sizeBytes']<=0||$manifest['sizeBytes']>65536) mp_snmp_fail('manifest sizeBytes is invalid');
    echo $manifest['targetSha'],"\n"; exit(0);
}
if ($sub==='backup-defaults') {
    $portal=mp_snmp_arg($argv,'--portal-root'); $out=mp_snmp_arg($argv,'--out');
    if ($portal===null||$portal==='') mp_snmp_fail('--portal-root is required');
    if ($out===null||$out==='') mp_snmp_fail('--out is required');
    $db=mp_snmp_load_db_config($portal); $quote=static fn(string $v): string=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$v).'"';
    $key='pass'.'word='; $lines=['[client]','host='.$quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']); $lines[]=$key.$quote((string)$db['pass']);
    $lines[]='[mysqldump]'; $lines[]='host='.$quote((string)$db['host']);
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']); $lines[]=$key.$quote((string)$db['pass']);
    $old=umask(0077); $ok=@file_put_contents($out,implode("\n",$lines)."\n"); umask($old);
    if ($ok===false) mp_snmp_fail('could not write the backup options file'); @chmod($out,0600);
    echo (string)$db['name'],"\n"; exit(0);
}
if ($sub==='apply') {
    $portal=mp_snmp_arg($argv,'--portal-root'); $file=mp_snmp_arg($argv,'--migration-file');
    if ($portal===null||$portal==='') mp_snmp_fail('--portal-root is required');
    if ($file===null||!is_file($file)) mp_snmp_fail('--migration-file is required');
    $sql=file_get_contents($file);
    if ($sql===false||mp_snmp_exec_section_sha($sql)!==MP_MIG_EXEC_SHA256) mp_snmp_fail('migration payload checksum mismatch: refused');
    $statements=mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));
    if (!mp_snmp_payload_shape_valid($statements)) mp_snmp_fail('migration payload statement shape mismatch: refused');
    $db=mp_snmp_load_db_config($portal); $pdo=mp_snmp_connect($db); $schema=(string)$db['name'];
    if (!mp_snmp_advisory_lock_acquire($pdo)) mp_snmp_fail('migration advisory lock is already held: refused');
    try {
        foreach (['tenants','users','clients','sites','agents'] as $required)
            if (!mp_snmp_table_exists($pdo,$schema,$required)) throw new RuntimeException("missing prerequisite $required");
        $pre=mp_snmp_snapshot($pdo,$schema);
        if (!empty($pre['drift'])) throw new RuntimeException('existing object drift');
        $pdo->exec($statements[0]); $pdo->exec($statements[1]);
        $present=array_flip($pre['present_tables']);
        foreach (mp_snmp_tables() as $i=>$table) if (!isset($present[$table])) $pdo->exec($statements[$i+2]);
    } catch (Throwable $e) {
        mp_snmp_advisory_lock_release($pdo);
        if (str_starts_with($e->getMessage(),'missing prerequisite ')) mp_snmp_fail($e->getMessage().' - apply the portal prerequisite migrations first');
        if ($e->getMessage()==='existing object drift') mp_snmp_fail('an existing SNMP foundation object is not in an exact resumable empty prefix');
        mp_snmp_fail('migration execution failed');
    }
    $snapshot=mp_snmp_snapshot($pdo,$schema); mp_snmp_advisory_lock_release($pdo);
    mp_snmp_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']]+$snapshot);
}
mp_snmp_fail('unknown subcommand');
