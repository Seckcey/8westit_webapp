<?php
/** Protected applier/verifier for default-off SNMP LLDP topology snapshots. CLI only. */
declare(strict_types=1);

const MP_SNMP_LLDP_MIG_ID = 'phase7_3_snmp_lldp_topology';
const MP_SNMP_LLDP_MIG_TABLE = 'network_lldp_runs';
const MP_SNMP_LLDP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql';
const MP_SNMP_LLDP_MIG_EXEC_SHA256 = 'fe023df4dea0ecdaa61b9a2a112100ef23dc1758b050ee922bb18243ceecaf3e';
const MP_SNMP_LLDP_MIG_FULL_SHA256 = 'd98e432be2e0135d2f92adf33e7a5f3353f3ee3f59917dfc547328b3b771e474';
const MP_SNMP_LLDP_MIG_MODE = '100644';
const MP_SNMP_LLDP_MIG_MARKER = 'SET NAMES utf8mb4;';
const MP_SNMP_LLDP_MIG_LOCK = 'milepost:migration:phase7_3_snmp_lldp_topology';

function mp_snmp_lldp_mig_fail(string $reason): void
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function mp_snmp_lldp_mig_emit(array $value): void
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function mp_snmp_lldp_mig_norm_type(string $type): string
{
    $type = (string)preg_replace_callback(
        '/^\s*(int|integer|bigint|mediumint|smallint)\s*\(\s*\d+\s*\)/i',
        static fn(array $match): string => strtolower((string)$match[1]),
        trim($type),
        1
    );
    $tokens = mp_snmp_lldp_mig_sql_tokens($type);
    return $tokens === null
        ? '!invalid-type:' . hash('sha256',$type)
        : (string)json_encode($tokens,JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function mp_snmp_lldp_mig_norm_default($value): ?string
{
    if ($value === null) return null;
    $default = trim((string)$value);
    if (preg_match('/^\(*\s*current_timestamp\s*(?:\(\s*\))?\s*\)*$/i',$default) === 1) {
        return 'current_timestamp';
    }
    /* INFORMATION_SCHEMA returns literal defaults without SQL quotes. Preserve their bytes: the
       alert ENUMs and VARCHARs use utf8mb4_bin, so AVAILABILITY is not the same default as availability. */
    return 'literal:' . $default;
}

function mp_snmp_lldp_mig_norm_extra(string $extra): string
{
    $extra = strtolower(trim($extra));
    $extra = (string)preg_replace('/\bdefault_generated\b\s*/', '', $extra);
    return str_replace('current_timestamp()', 'current_timestamp', trim($extra));
}

/** @return list<array{0:string,1:string}>|null */
function mp_snmp_lldp_mig_sql_tokens(string $sql): ?array
{
    /* INFORMATION_SCHEMA escapes literal delimiters in CHECK and generated expressions. */
    $sql = str_replace("\\'", "'", $sql);
    $tokens = [];
    $length = strlen($sql);
    for ($offset=0; $offset<$length;) {
        $char = $sql[$offset];
        if (ctype_space($char)) { $offset++; continue; }

        /* MySQL may prefix a rendered literal with a known character set. The introducer is
           representation metadata, not part of the literal value. Unknown introducers fail closed. */
        if ($char === '_' && preg_match(
            '/^_(?:utf8mb4|utf8mb3|utf8|latin1|ascii|binary)(?=\')/i',
            substr($sql,$offset),
            $match
        ) === 1) {
            $offset += strlen((string)$match[0]);
            continue;
        }

        if ($char === '`') {
            $value = '';
            $offset++;
            $closed = false;
            while ($offset < $length) {
                if ($sql[$offset] === '`') {
                    if ($offset + 1 < $length && $sql[$offset + 1] === '`') {
                        $value .= '`'; $offset += 2; continue;
                    }
                    $offset++; $closed = true; break;
                }
                $value .= $sql[$offset++];
            }
            if (!$closed || $value === '') return null;
            $tokens[] = ['id',strtolower($value)];
            continue;
        }

        if ($char === "'") {
            $value = '';
            $offset++;
            $closed = false;
            while ($offset < $length) {
                $current = $sql[$offset];
                if ($current === "'") {
                    if ($offset + 1 < $length && $sql[$offset + 1] === "'") {
                        $value .= "'"; $offset += 2; continue;
                    }
                    $offset++; $closed = true; break;
                }
                if ($current === '\\' && $offset + 1 < $length
                    && ($sql[$offset + 1] === "'" || $sql[$offset + 1] === '\\')) {
                    $value .= $sql[$offset + 1]; $offset += 2; continue;
                }
                $value .= $current;
                $offset++;
            }
            if (!$closed) return null;
            $tokens[] = ['str',$value];
            continue;
        }

        if (ctype_digit($char)) {
            $end = $offset + 1;
            while ($end < $length && ctype_digit($sql[$end])) $end++;
            $number = substr($sql,$offset,$end - $offset);
            $number = ltrim($number,'0');
            $tokens[] = ['num',$number === '' ? '0' : $number];
            $offset = $end;
            continue;
        }

        if (preg_match('/[A-Za-z_]/A',$char) === 1) {
            $end = $offset + 1;
            while ($end < $length && preg_match('/[A-Za-z0-9_]/A',$sql[$end]) === 1) $end++;
            $tokens[] = ['id',strtolower(substr($sql,$offset,$end - $offset))];
            $offset = $end;
            continue;
        }

        $pair = $offset + 1 < $length ? substr($sql,$offset,2) : '';
        if (in_array($pair,['<>','>=','<=','!='],true)) {
            $tokens[] = ['sym',$pair === '!=' ? '<>' : $pair];
            $offset += 2;
            continue;
        }
        if (str_contains('=><+%(),',$char)) {
            $tokens[] = ['sym',$char];
            $offset++;
            continue;
        }
        return null;
    }
    return $tokens;
}

/** Semantic canonicalizer for the fixed CHECK/generated-expression grammar used by this migration. */
final class MpSnmpLldpMigExpressionParser
{
    /** @param list<array{0:string,1:string}> $tokens */
    public function __construct(private array $tokens,private int $position=0) { }

    public function parse(): ?array
    {
        try {
            if ($this->tokens === []) return null;
            $expression = $this->parseOr();
            if ($this->position !== count($this->tokens)) return null;
            return $expression;
        } catch (RuntimeException $e) {
            return null;
        }
    }

    private function tokenIs(string $kind,?string $value=null): bool
    {
        $token = $this->tokens[$this->position] ?? null;
        return is_array($token) && $token[0] === $kind && ($value === null || $token[1] === $value);
    }

    private function match(string $kind,string $value): bool
    {
        if (!$this->tokenIs($kind,$value)) return false;
        $this->position++;
        return true;
    }

    private function expect(string $kind,string $value): void
    {
        if (!$this->match($kind,$value)) throw new RuntimeException('unexpected expression token');
    }

    private function combine(string $operator,array $left,array $right): array
    {
        $combined = [$operator];
        foreach ([$left,$right] as $operand) {
            if (($operand[0] ?? null) === $operator) {
                array_push($combined,...array_slice($operand,1));
            } else {
                $combined[] = $operand;
            }
        }
        return $combined;
    }

    private function parseOr(): array
    {
        $left = $this->parseAnd();
        while ($this->match('id','or')) $left = $this->combine('or',$left,$this->parseAnd());
        return $left;
    }

    private function parseAnd(): array
    {
        $left = $this->parsePredicate();
        while ($this->match('id','and')) $left = $this->combine('and',$left,$this->parsePredicate());
        return $left;
    }

    private function parsePredicate(): array
    {
        $left = $this->parseAdditive();
        if ($this->tokenIs('sym')
            && in_array((string)$this->tokens[$this->position][1],['=','<>','>=','<=','>','<'],true)) {
            $operator = (string)$this->tokens[$this->position++][1];
            return ['compare',$operator,$left,$this->parseAdditive()];
        }
        if ($this->match('id','is')) {
            $not = $this->match('id','not');
            $this->expect('id','null');
            return [$not ? 'is-not-null' : 'is-null',$left];
        }
        if ($this->match('id','in')) {
            $this->expect('sym','(');
            $values = [];
            do { $values[] = $this->parseAdditive(); }
            while ($this->match('sym',','));
            $this->expect('sym',')');
            return ['in',$left,...$values];
        }
        if ($this->match('id','between')) {
            $minimum = $this->parseAdditive();
            $this->expect('id','and');
            return ['between',$left,$minimum,$this->parseAdditive()];
        }
        if ($this->match('id','regexp')) {
            return ['regexp',$left,$this->parseAdditive()];
        }
        return $left;
    }

    private function parseAdditive(): array
    {
        $left = $this->parseMultiplicative();
        while ($this->match('sym','+')) $left = $this->combine('add',$left,$this->parseMultiplicative());
        return $left;
    }

    private function parseMultiplicative(): array
    {
        $left = $this->parsePrimary();
        while ($this->match('sym','%')) $left = ['mod',$left,$this->parsePrimary()];
        return $left;
    }

    private function parsePrimary(): array
    {
        if ($this->match('sym','(')) {
            $inside = $this->parseOr();
            $this->expect('sym',')');
            return $inside;
        }
        if ($this->match('id','case')) {
            $this->expect('id','when');
            $condition = $this->parseOr();
            $this->expect('id','then');
            $whenTrue = $this->parseOr();
            $this->expect('id','else');
            $whenFalse = $this->parseOr();
            $this->expect('id','end');
            return ['case',$condition,$whenTrue,$whenFalse];
        }
        /* MySQL 8 may render the infix REGEXP operator as its REGEXP_LIKE function in
           INFORMATION_SCHEMA. Both forms have the same two-argument semantics here. */
        if ($this->match('id','regexp_like')) {
            $this->expect('sym','(');
            $subject = $this->parseOr();
            $this->expect('sym',',');
            $pattern = $this->parseOr();
            $this->expect('sym',')');
            return ['regexp',$subject,$pattern];
        }
        if ($this->match('id','char_length')) {
            $this->expect('sym','(');
            $value = $this->parseOr();
            $this->expect('sym',')');
            return ['char-length',$value];
        }
        if ($this->match('id','mod')) {
            $this->expect('sym','(');
            $left = $this->parseOr();
            $this->expect('sym',',');
            $right = $this->parseOr();
            $this->expect('sym',')');
            return ['mod',$left,$right];
        }
        $token = $this->tokens[$this->position] ?? null;
        if (!is_array($token)) throw new RuntimeException('expression operand is absent');
        $this->position++;
        if ($token[0] === 'id' && $token[1] === 'null') return ['null'];
        if ($token[0] === 'id') return ['identifier',$token[1]];
        if ($token[0] === 'str') return ['string',$token[1]];
        if ($token[0] === 'num') return ['number',$token[1]];
        throw new RuntimeException('expression operand is invalid');
    }
}

/** MySQL adds redundant grouping/backticks/charset introducers; canonicalize their semantics, not text. */
function mp_snmp_lldp_mig_norm_expression(string $clause): string
{
    $tokens = mp_snmp_lldp_mig_sql_tokens($clause);
    $parsed = $tokens === null ? null : (new MpSnmpLldpMigExpressionParser($tokens))->parse();
    if ($parsed === null) return '!invalid-expression:' . hash('sha256',$clause);
    return (string)json_encode($parsed,JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function mp_snmp_lldp_mig_column_matches(?array $actual, array $expected): bool
{
    if ($actual === null) return false;
    if (mp_snmp_lldp_mig_norm_type((string)($actual['column_type'] ?? ''))
        !== mp_snmp_lldp_mig_norm_type((string)$expected['type'])) return false;
    if ((bool)$actual['nullable'] !== (bool)$expected['nullable']) return false;
    if (mp_snmp_lldp_mig_norm_default($actual['default'])
        !== mp_snmp_lldp_mig_norm_default($expected['default'])) return false;
    if (mp_snmp_lldp_mig_norm_extra((string)$actual['extra'])
        !== mp_snmp_lldp_mig_norm_extra((string)($expected['extra'] ?? ''))) return false;
    if (strtolower((string)($actual['collation'] ?? ''))
        !== strtolower((string)($expected['collation'] ?? ''))) return false;
    $actualGeneration = trim((string)($actual['generation'] ?? ''));
    $expectedGeneration = trim((string)($expected['generation'] ?? ''));
    if ($expectedGeneration === '') {
        if ($actualGeneration !== '') return false;
    } elseif ($actualGeneration === ''
        || mp_snmp_lldp_mig_norm_expression($actualGeneration)
            !== mp_snmp_lldp_mig_norm_expression($expectedGeneration)) return false;
    return true;
}

/** @return list<string> */
function mp_snmp_lldp_mig_tables(): array
{
    return ['network_lldp_runs','network_lldp_neighbors'];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_lldp_mig_expected_columns(): array
{
    $requiredInt = ['type'=>'int unsigned','nullable'=>false,'default'=>null];
    $requiredBig = ['type'=>'bigint unsigned','nullable'=>false,'default'=>null];
    $nullableBig = ['type'=>'bigint unsigned','nullable'=>true,'default'=>null];
    $requiredDate = ['type'=>'datetime','nullable'=>false,'default'=>null];
    $nullableDate = ['type'=>'datetime','nullable'=>true,'default'=>null];
    $currentDate = ['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp'];
    $binary = 'utf8mb4_bin';
    return [
        'network_lldp_runs'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$requiredInt,
            'profile_id'=>$requiredInt,
            'device_id'=>$requiredBig,
            'collector_agent_id'=>$requiredInt,
            'lease_generation'=>$requiredBig,
            'run_status'=>['type'=>"enum('running','completed','failed','cancelled')",'nullable'=>false,
                'default'=>'running','collation'=>$binary],
            'failure_code'=>['type'=>"enum('','unsupported','timeout','auth_report_rejected','transport_error',"
                ."'protocol_error','deadline','neighbor_limit','collector_error')",'nullable'=>false,
                'default'=>'','collation'=>$binary],
            'neighbor_count'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'sys_uptime_ticks'=>$nullableBig,
            'remote_table_change_ticks'=>$nullableBig,
            'local_chassis_subtype'=>['type'=>'tinyint unsigned','nullable'=>true,'default'=>null],
            'local_chassis_id_hex'=>['type'=>'varchar(510)','nullable'=>false,'default'=>'','collation'=>'ascii_bin'],
            'report_hash'=>['type'=>'char(64)','nullable'=>false,'default'=>'','collation'=>'ascii_bin'],
            'scheduled_at'=>$currentDate,
            'started_at'=>$currentDate,
            'observed_at'=>$nullableDate,
            'finished_at'=>$nullableDate,
        ],
        'network_lldp_neighbors'=>[
            'tenant_id'=>$requiredInt,
            'device_id'=>$requiredBig,
            'neighbor_key'=>['type'=>'char(64)','nullable'=>false,'default'=>null,'collation'=>'ascii_bin'],
            'last_lldp_run_id'=>$requiredBig,
            'local_port_num'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>null],
            'local_port_id_subtype'=>['type'=>'tinyint unsigned','nullable'=>false,'default'=>null],
            'local_port_id_hex'=>['type'=>'varchar(510)','nullable'=>false,'default'=>null,'collation'=>'ascii_bin'],
            'local_port_desc'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'remote_chassis_id_subtype'=>['type'=>'tinyint unsigned','nullable'=>false,'default'=>null],
            'remote_chassis_id_hex'=>['type'=>'varchar(510)','nullable'=>false,'default'=>null,'collation'=>'ascii_bin'],
            'remote_port_id_subtype'=>['type'=>'tinyint unsigned','nullable'=>false,'default'=>null],
            'remote_port_id_hex'=>['type'=>'varchar(510)','nullable'=>false,'default'=>null,'collation'=>'ascii_bin'],
            'remote_port_desc'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'remote_system_name'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'remote_system_desc'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'remote_capabilities_supported'=>['type'=>'char(2)','nullable'=>false,'default'=>'','collation'=>'ascii_bin'],
            'remote_capabilities_enabled'=>['type'=>'char(2)','nullable'=>false,'default'=>'','collation'=>'ascii_bin'],
            'is_present'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'1'],
            'missing_since'=>$nullableDate,
            'last_seen_at'=>$requiredDate,
            'updated_at'=>['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp',
                'extra'=>'on update current_timestamp'],
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_lldp_mig_expected_indexes(): array
{
    $one = static fn(array $columns, bool $unique): array => [
        'columns'=>array_map(static fn(string $name): array => [
            'name'=>$name,
            'sub_part'=>null,
            'order'=>'A',
            'expression'=>null,
        ],$columns),
        'unique'=>$unique,
        'type'=>'BTREE',
        'visible'=>true,
        'comment'=>'',
        'index_comment'=>'',
    ];
    return [
        'network_lldp_runs'=>[
            'PRIMARY'=>$one(['id'],true),
            'fk_netlldprun_agent'=>$one(['collector_agent_id'],false),
            'fk_netlldprun_profile'=>$one(['tenant_id','profile_id'],false),
            'idx_netlldprun_device_time'=>$one(['tenant_id','device_id','scheduled_at','id'],false),
            'idx_netlldprun_status_time'=>$one(['tenant_id','run_status','finished_at','id'],false),
            'uq_netlldprun_generation'=>$one(['tenant_id','profile_id','lease_generation'],true),
            'uq_netlldprun_owner_id'=>$one(['tenant_id','device_id','id'],true),
            'uq_netlldprun_tenant_id'=>$one(['tenant_id','id'],true),
        ],
        'network_lldp_neighbors'=>[
            'PRIMARY'=>$one(['tenant_id','device_id','neighbor_key'],true),
            'fk_netlldpneighbor_run'=>$one(['tenant_id','device_id','last_lldp_run_id'],false),
            'idx_netlldpneighbor_present'=>$one(['tenant_id','device_id','is_present','local_port_num','neighbor_key'],false),
            'idx_netlldpneighbor_remote_chassis'=>$one(['tenant_id','remote_chassis_id_subtype','remote_chassis_id_hex','is_present'],false),
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_lldp_mig_expected_fks(string $schema): array
{
    $schema = strtolower($schema);
    $one = static fn(array $columns,string $table,array $ref,string $delete,string $unique): array => [
        'columns'=>$columns,
        'constraint_schema'=>$schema,
        'schema'=>$schema,
        'table'=>$table,
        'ref'=>$ref,
        'unique_schema'=>$schema,
        'unique'=>$unique,
        'update'=>'NO ACTION',
        'delete'=>$delete,
        'match'=>'NONE',
    ];
    return [
        'network_lldp_runs'=>[
            'fk_netlldprun_agent'=>$one(
                ['collector_agent_id'],'agents',['id'],'RESTRICT','PRIMARY'),
            'fk_netlldprun_device'=>$one(
                ['tenant_id','device_id'],'network_devices',['tenant_id','id'],'RESTRICT',
                'uq_netdev_tenant_id'),
            'fk_netlldprun_profile'=>$one(
                ['tenant_id','profile_id'],'network_scan_profiles',['tenant_id','id'],'RESTRICT',
                'uq_netprof_tenant_id'),
            'fk_netlldprun_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
        ],
        'network_lldp_neighbors'=>[
            'fk_netlldpneighbor_device'=>$one(
                ['tenant_id','device_id'],'network_devices',['tenant_id','id'],'CASCADE',
                'uq_netdev_tenant_id'),
            'fk_netlldpneighbor_run'=>$one(
                ['tenant_id','device_id','last_lldp_run_id'],'network_lldp_runs',
                ['tenant_id','device_id','id'],'RESTRICT','uq_netlldprun_owner_id'),
            'fk_netlldpneighbor_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
        ],
    ];
}

/** @return array<string,array<string,string>> */
function mp_snmp_lldp_mig_expected_checks(): array
{
    return [
        'network_lldp_runs'=>[
            'ck_netlldprun_generation'=>'lease_generation >= 1',
            'ck_netlldprun_metrics'=>'neighbor_count <= 256'
                .' AND (sys_uptime_ticks IS NULL OR sys_uptime_ticks <= 4294967295)'
                .' AND (remote_table_change_ticks IS NULL OR remote_table_change_ticks <= 4294967295)'
                .' AND (local_chassis_subtype IS NULL OR local_chassis_subtype BETWEEN 1 AND 7)'
                ." AND (local_chassis_id_hex = '' OR (CHAR_LENGTH(local_chassis_id_hex) BETWEEN 2 AND 510"
                ." AND MOD(CHAR_LENGTH(local_chassis_id_hex),2) = 0"
                ." AND local_chassis_id_hex REGEXP '^[0-9a-f]+$'))",
            'ck_netlldprun_status'=>"(run_status = 'running' AND failure_code = '' AND neighbor_count = 0"
                ." AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL"
                ." AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''"
                ." AND report_hash = '' AND observed_at IS NULL AND finished_at IS NULL) OR "
                ."(run_status = 'completed' AND failure_code = '' AND neighbor_count BETWEEN 0 AND 256"
                ." AND sys_uptime_ticks IS NOT NULL AND remote_table_change_ticks IS NOT NULL"
                ." AND local_chassis_subtype IS NOT NULL AND local_chassis_id_hex <> ''"
                ." AND report_hash REGEXP '^[0-9a-f]{64}$'"
                ." AND observed_at IS NOT NULL AND finished_at IS NOT NULL) OR "
                ."(run_status = 'failed' AND failure_code <> '' AND neighbor_count = 0"
                ." AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL"
                ." AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''"
                ." AND report_hash REGEXP '^[0-9a-f]{64}$' AND observed_at IS NULL AND finished_at IS NOT NULL) OR "
                ."(run_status = 'cancelled' AND failure_code = '' AND neighbor_count = 0"
                ." AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL"
                ." AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''"
                ." AND report_hash = '' AND observed_at IS NULL AND finished_at IS NOT NULL)",
            'ck_netlldprun_times'=>'started_at >= scheduled_at'
                .' AND (observed_at IS NULL OR observed_at >= started_at)'
                .' AND (finished_at IS NULL OR finished_at >= started_at)'
                .' AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)',
        ],
        'network_lldp_neighbors'=>[
            'ck_netlldpneighbor_key'=>"neighbor_key REGEXP '^[0-9a-f]{64}$'",
            'ck_netlldpneighbor_ids'=>'local_port_num BETWEEN 1 AND 4096'
                .' AND local_port_id_subtype BETWEEN 1 AND 7'
                .' AND remote_chassis_id_subtype BETWEEN 1 AND 7'
                .' AND remote_port_id_subtype BETWEEN 1 AND 7'
                .' AND CHAR_LENGTH(local_port_id_hex) BETWEEN 2 AND 510'
                .' AND CHAR_LENGTH(remote_chassis_id_hex) BETWEEN 2 AND 510'
                .' AND CHAR_LENGTH(remote_port_id_hex) BETWEEN 2 AND 510'
                .' AND MOD(CHAR_LENGTH(local_port_id_hex),2) = 0'
                .' AND MOD(CHAR_LENGTH(remote_chassis_id_hex),2) = 0'
                .' AND MOD(CHAR_LENGTH(remote_port_id_hex),2) = 0'
                ." AND local_port_id_hex REGEXP '^[0-9a-f]+$'"
                ." AND remote_chassis_id_hex REGEXP '^[0-9a-f]+$'"
                ." AND remote_port_id_hex REGEXP '^[0-9a-f]+$'",
            'ck_netlldpneighbor_caps'=>"(remote_capabilities_supported = ''"
                ." OR remote_capabilities_supported REGEXP '^[0-9a-f]{2}$')"
                ." AND (remote_capabilities_enabled = ''"
                ." OR remote_capabilities_enabled REGEXP '^[0-9a-f]{2}$')",
            'ck_netlldpneighbor_presence'=>'is_present IN (0,1)'
                .' AND ((is_present = 1 AND missing_since IS NULL)'
                .' OR (is_present = 0 AND missing_since IS NOT NULL AND missing_since >= last_seen_at))',
        ],
    ];
}

function mp_snmp_lldp_mig_exec_section(string $sql): string
{
    $pos = strpos($sql, MP_SNMP_LLDP_MIG_MARKER);
    return $pos === false ? '' : substr($sql, $pos);
}

function mp_snmp_lldp_mig_exec_sha(string $sql): string
{
    $exec = mp_snmp_lldp_mig_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}

/** @return list<string> */
function mp_snmp_lldp_mig_split(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function mp_snmp_lldp_mig_payload_shape(array $statements): bool
{
    if (count($statements) !== 4 || $statements[0] !== rtrim(MP_SNMP_LLDP_MIG_MARKER, ';')
        || !str_starts_with($statements[1], "SET time_zone = '+00:00'")) return false;
    foreach (mp_snmp_lldp_mig_tables() as $index=>$table) {
        if (!str_contains($statements[$index + 2], 'CREATE TABLE IF NOT EXISTS ' . $table)) return false;
    }
    return true;
}

/** @return array<string,mixed> */
function mp_snmp_lldp_mig_db_config(string $portalRoot): array
{
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mp_snmp_lldp_mig_fail('config.php not found under the portal root');
    $config = require $path;
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        mp_snmp_lldp_mig_fail('config.php has no db section');
    }
    foreach (['host','name','user','pass'] as $key) {
        if (!array_key_exists($key,$config['db'])) mp_snmp_lldp_mig_fail('config.php db section is incomplete');
    }
    return $config['db'];
}

function mp_snmp_lldp_mig_connect(array $db): PDO
{
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO(
            "mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",
            $db['user'],
            $db['pass'],
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES=>false]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) {
        mp_snmp_lldp_mig_fail('database connection failed');
    }
}

function mp_snmp_lldp_mig_table_exists(PDO $pdo,string $schema,string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() > 0;
}

/** @return array{engine:string,collation:string} */
function mp_snmp_lldp_mig_table_meta(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES'
        .' WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    $row = $st->fetch();
    return [
        'engine'=>strtolower((string)($row['ENGINE'] ?? $row['engine'] ?? '')),
        'collation'=>strtolower((string)($row['TABLE_COLLATION'] ?? $row['table_collation'] ?? '')),
    ];
}

/** @return array<string,array<string,mixed>> */
function mp_snmp_lldp_mig_columns(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT COLUMN_NAME AS column_name,COLUMN_TYPE AS column_type,'
        .' IS_NULLABLE AS is_nullable,COLUMN_DEFAULT AS column_default,EXTRA AS extra,'
        .' COLLATION_NAME AS collation_name,GENERATION_EXPRESSION AS generation_expression'
        .' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['column_name']] = [
            /* Preserve ENUM literal bytes. The type canonicalizer folds SQL identifiers/keywords only. */
            'column_type'=>(string)$row['column_type'],
            'nullable'=>strcasecmp((string)$row['is_nullable'], 'YES') === 0,
            'default'=>$row['column_default'],
            'extra'=>strtolower(trim((string)$row['extra'])),
            'collation'=>strtolower((string)($row['collation_name'] ?? '')),
            'generation'=>(string)($row['generation_expression'] ?? ''),
        ];
    }
    return $out;
}

/** @return array<string,array<string,mixed>> */
function mp_snmp_lldp_mig_indexes(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT INDEX_NAME AS index_name,COLUMN_NAME AS column_name,'
        .' SEQ_IN_INDEX AS seq_in_index,NON_UNIQUE AS non_unique,SUB_PART AS sub_part,'
        .' COLLATION AS index_collation,INDEX_TYPE AS index_type,IS_VISIBLE AS is_visible,'
        .' EXPRESSION AS expression,`COMMENT` AS metadata_comment,INDEX_COMMENT AS index_comment'
        .' FROM information_schema.STATISTICS'
        .' WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['index_name'];
        $out[$name]['columns'][] = [
            'name'=>$row['column_name'] === null ? null : (string)$row['column_name'],
            'sub_part'=>$row['sub_part'] === null ? null : (int)$row['sub_part'],
            'order'=>strtoupper((string)($row['index_collation'] ?? '')),
            'expression'=>$row['expression'] === null ? null : (string)$row['expression'],
        ];
        $out[$name]['unique'] = (int)$row['non_unique'] === 0;
        $out[$name]['type'] = strtoupper((string)($row['index_type'] ?? ''));
        $out[$name]['visible'] = strcasecmp((string)($row['is_visible'] ?? ''),'YES') === 0;
        $out[$name]['comment'] = (string)($row['metadata_comment'] ?? '');
        $out[$name]['index_comment'] = (string)($row['index_comment'] ?? '');
    }
    return $out;
}

/** @return array<string,array<string,mixed>> */
function mp_snmp_lldp_mig_fks(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare('SELECT k.CONSTRAINT_SCHEMA AS constraint_schema,'
        .' k.CONSTRAINT_NAME AS constraint_name,k.COLUMN_NAME AS column_name,'
        .' k.REFERENCED_TABLE_SCHEMA AS referenced_table_schema,'
        .' k.REFERENCED_TABLE_NAME AS referenced_table_name,k.REFERENCED_COLUMN_NAME AS referenced_column_name,'
        .' r.UNIQUE_CONSTRAINT_SCHEMA AS unique_constraint_schema,'
        .' r.UNIQUE_CONSTRAINT_NAME AS unique_constraint_name,r.UPDATE_RULE AS update_rule,'
        .' r.DELETE_RULE AS delete_rule,r.MATCH_OPTION AS match_option'
        .' FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r'
        .' ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME'
        .' AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME'
        .' WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL'
        .' ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['constraint_name'];
        $out[$name]['columns'][] = (string)$row['column_name'];
        $out[$name]['constraint_schema'] = strtolower((string)$row['constraint_schema']);
        $out[$name]['schema'] = strtolower((string)$row['referenced_table_schema']);
        $out[$name]['table'] = (string)$row['referenced_table_name'];
        $out[$name]['ref'][] = (string)$row['referenced_column_name'];
        $out[$name]['unique_schema'] = strtolower((string)$row['unique_constraint_schema']);
        $out[$name]['unique'] = (string)$row['unique_constraint_name'];
        $out[$name]['update'] = strtoupper((string)$row['update_rule']);
        $out[$name]['delete'] = strtoupper((string)$row['delete_rule']);
        $out[$name]['match'] = strtoupper((string)$row['match_option']);
    }
    return $out;
}

/** @return array<string,string> */
function mp_snmp_lldp_mig_checks(PDO $pdo,string $schema,string $table): array
{
    $st = $pdo->prepare("SELECT tc.CONSTRAINT_NAME AS constraint_name,cc.CHECK_CLAUSE AS check_clause,"
        ." tc.ENFORCED AS enforced"
        ." FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc"
        ." ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME"
        ." WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK'"
        ." ORDER BY tc.CONSTRAINT_NAME");
    $st->execute([$schema,$table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $canonical = mp_snmp_lldp_mig_norm_expression((string)$row['check_clause']);
        $out[(string)$row['constraint_name']] = strcasecmp((string)$row['enforced'],'YES') === 0
            ? $canonical : '!not-enforced:' . $canonical;
    }
    return $out;
}

function mp_snmp_lldp_mig_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_SNMP_LLDP_MIG_LOCK]) && (int)$st->fetchColumn() === 1;
}

function mp_snmp_lldp_mig_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_SNMP_LLDP_MIG_LOCK]);
    } catch (Throwable $e) { }
}

/** @return array<string,mixed> */
function mp_snmp_lldp_mig_snapshot(PDO $pdo,string $schema): array
{
    $expectedColumns = mp_snmp_lldp_mig_expected_columns();
    $expectedIndexes = mp_snmp_lldp_mig_expected_indexes();
    $expectedFks = mp_snmp_lldp_mig_expected_fks($schema);
    $expectedChecks = mp_snmp_lldp_mig_expected_checks();
    $tables = mp_snmp_lldp_mig_tables();
    $mismatches = [];
    $exact = [];
    $present = [];
    $rowsByTable = [];
    $nonemptyTables = 0;

    foreach ($tables as $table) {
        if (!mp_snmp_lldp_mig_table_exists($pdo,$schema,$table)) {
            $exact[$table] = false;
            continue;
        }
        $present[] = $table;
        $ok = true;
        $hasRows = (int)$pdo->query('SELECT EXISTS(SELECT 1 FROM `' . $table . '` LIMIT 1)')->fetchColumn();
        $rowsByTable[$table] = $hasRows;
        $nonemptyTables += $hasRows;

        $meta = mp_snmp_lldp_mig_table_meta($pdo,$schema,$table);
        if ($meta !== ['engine'=>'innodb','collation'=>'utf8mb4_bin']) {
            $ok = false; $mismatches[] = "$table engine or collation mismatch";
        }
        $columns = mp_snmp_lldp_mig_columns($pdo,$schema,$table);
        if (array_keys($columns) !== array_keys($expectedColumns[$table])) {
            $ok = false; $mismatches[] = "$table column set or order mismatch";
        }
        foreach ($expectedColumns[$table] as $name=>$spec) {
            if (!mp_snmp_lldp_mig_column_matches($columns[$name] ?? null,$spec)) {
                $ok = false; $mismatches[] = "$table column $name mismatch";
            }
        }
        $indexes = mp_snmp_lldp_mig_indexes($pdo,$schema,$table);
        $wantedIndexes = $expectedIndexes[$table];
        ksort($indexes); ksort($wantedIndexes);
        if ($indexes !== $wantedIndexes) {
            $ok = false; $mismatches[] = "$table index set mismatch";
        }
        $fks = mp_snmp_lldp_mig_fks($pdo,$schema,$table);
        $wantedFks = $expectedFks[$table];
        ksort($fks); ksort($wantedFks);
        if ($fks !== $wantedFks) {
            $ok = false; $mismatches[] = "$table foreign key set mismatch";
        }
        $checks = mp_snmp_lldp_mig_checks($pdo,$schema,$table);
        $wantedChecks = [];
        foreach ($expectedChecks[$table] as $name=>$clause) {
            $wantedChecks[$name] = mp_snmp_lldp_mig_norm_expression($clause);
        }
        ksort($checks); ksort($wantedChecks);
        if ($checks !== $wantedChecks) {
            $ok = false;
            foreach ($wantedChecks as $name=>$expectedClause) {
                if (($checks[$name] ?? null) !== $expectedClause) {
                    $mismatches[] = "$table check constraint $name mismatch";
                }
            }
            foreach (array_diff_key($checks,$wantedChecks) as $name=>$actual) {
                $mismatches[] = "$table unexpected check constraint $name";
            }
        }
        $exact[$table] = $ok;
    }

    $prefix = true;
    $seenAbsent = false;
    foreach ($tables as $table) {
        $exists = in_array($table,$present,true);
        if (!$exists) $seenAbsent = true;
        elseif ($seenAbsent || empty($exact[$table])) $prefix = false;
    }
    $all = count($present) === count($tables) && !in_array(false,$exact,true);
    $partial = $prefix && !$all && $nonemptyTables === 0;
    return [
        'table_exists'=>in_array(MP_SNMP_LLDP_MIG_TABLE,$present,true),
        'schema_ok'=>$all,
        'row_count'=>$nonemptyTables,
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

function mp_snmp_lldp_mig_arg(array $argv,string $name): ?string
{
    $index = array_search($name,$argv,true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

if (defined('MP_SNMP_LLDP_MIG_APPLIER_PURE_TESTS')) return;

$argv = $_SERVER['argv'] ?? [];
$sub = $argv[1] ?? '';
if ($sub === 'introspect') {
    $portal = mp_snmp_lldp_mig_arg($argv,'--portal-root');
    if ($portal === null || $portal === '') mp_snmp_lldp_mig_fail('--portal-root is required');
    $db = mp_snmp_lldp_mig_db_config($portal);
    $pdo = mp_snmp_lldp_mig_connect($db);
    mp_snmp_lldp_mig_emit(['action'=>'introspect']
        + mp_snmp_lldp_mig_snapshot($pdo,(string)$db['name']));
}
if ($sub === 'validate-manifest') {
    $path = mp_snmp_lldp_mig_arg($argv,'--manifest');
    if ($path === null || !is_file($path) || is_link($path)) {
        mp_snmp_lldp_mig_fail('--manifest is required');
    }
    try {
        $manifest = json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mp_snmp_lldp_mig_fail('manifest is not valid JSON');
    }
    $keys = ['kind','schemaVersion','migrationId','targetSha','repoPath','fileName',
        'fullSha256','execSha256','mode','sizeBytes'];
    if (!is_array($manifest) || array_keys($manifest) !== $keys) {
        mp_snmp_lldp_mig_fail('manifest key set or order mismatch');
    }
    if ($manifest['kind'] !== 'milepost-migration-package' || $manifest['schemaVersion'] !== '1.0.0'
        || $manifest['migrationId'] !== MP_SNMP_LLDP_MIG_ID
        || $manifest['repoPath'] !== MP_SNMP_LLDP_MIG_REPO_PATH
        || $manifest['fileName'] !== basename(MP_SNMP_LLDP_MIG_REPO_PATH)
        || $manifest['fullSha256'] !== MP_SNMP_LLDP_MIG_FULL_SHA256
        || $manifest['execSha256'] !== MP_SNMP_LLDP_MIG_EXEC_SHA256
        || $manifest['mode'] !== MP_SNMP_LLDP_MIG_MODE
        || !is_int($manifest['sizeBytes']) || $manifest['sizeBytes'] <= 0 || $manifest['sizeBytes'] > 65536
        || !is_string($manifest['targetSha'])
        || preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha']) !== 1) {
        mp_snmp_lldp_mig_fail('manifest values mismatch');
    }
    echo $manifest['targetSha'], "\n";
    exit(0);
}
if ($sub === 'backup-defaults') {
    $portal = mp_snmp_lldp_mig_arg($argv,'--portal-root');
    $out = mp_snmp_lldp_mig_arg($argv,'--out');
    if ($portal === null || $portal === '' || $out === null || $out === ''
        || file_exists($out) || is_link($out)) {
        mp_snmp_lldp_mig_fail('backup defaults arguments are invalid');
    }
    $db = mp_snmp_lldp_mig_db_config($portal);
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
    if ($ok === false) mp_snmp_lldp_mig_fail('could not write backup options file');
    @chmod($out,0600);
    echo (string)$db['name'], "\n";
    exit(0);
}
if ($sub === 'apply') {
    $portal = mp_snmp_lldp_mig_arg($argv,'--portal-root');
    $file = mp_snmp_lldp_mig_arg($argv,'--migration-file');
    if ($portal === null || $portal === '' || $file === null || !is_file($file) || is_link($file)) {
        mp_snmp_lldp_mig_fail('apply arguments are invalid');
    }
    $sql = file_get_contents($file);
    if ($sql === false || hash('sha256',$sql) !== MP_SNMP_LLDP_MIG_FULL_SHA256
        || mp_snmp_lldp_mig_exec_sha($sql) !== MP_SNMP_LLDP_MIG_EXEC_SHA256) {
        mp_snmp_lldp_mig_fail('migration payload checksum mismatch: refused');
    }
    $statements = mp_snmp_lldp_mig_split(
        mp_snmp_lldp_mig_exec_section(str_replace(["\r\n", "\r"], "\n",$sql)));
    if (!mp_snmp_lldp_mig_payload_shape($statements)) {
        mp_snmp_lldp_mig_fail('migration payload statement shape mismatch: refused');
    }
    $db = mp_snmp_lldp_mig_db_config($portal);
    $pdo = mp_snmp_lldp_mig_connect($db);
    $schema = (string)$db['name'];
    if (!mp_snmp_lldp_mig_lock($pdo)) {
        mp_snmp_lldp_mig_fail('migration advisory lock is already held: refused');
    }
    try {
        foreach (['tenants','network_scan_profiles','network_devices','agents','network_poll_runs'] as $required) {
            if (!mp_snmp_lldp_mig_table_exists($pdo,$schema,$required)) {
                throw new RuntimeException("missing prerequisite $required");
            }
        }
        $pre = mp_snmp_lldp_mig_snapshot($pdo,$schema);
        if (!empty($pre['drift'])) throw new RuntimeException('existing object drift');
        $pdo->exec($statements[0]);
        $pdo->exec($statements[1]);
        $present = array_flip($pre['present_tables']);
        foreach (mp_snmp_lldp_mig_tables() as $index=>$table) {
            if (!isset($present[$table])) $pdo->exec($statements[$index + 2]);
        }
    } catch (Throwable $e) {
        mp_snmp_lldp_mig_unlock($pdo);
        if (str_starts_with($e->getMessage(),'missing prerequisite ')) {
            mp_snmp_lldp_mig_fail($e->getMessage()
                . ' - apply the SNMP foundation and health-monitoring migrations first');
        }
        if ($e->getMessage() === 'existing object drift') {
            mp_snmp_lldp_mig_fail(
                'an existing SNMP LLDP object is not in an exact resumable empty prefix');
        }
        mp_snmp_lldp_mig_fail('migration execution failed');
    }
    $snapshot = mp_snmp_lldp_mig_snapshot($pdo,$schema);
    mp_snmp_lldp_mig_unlock($pdo);
    mp_snmp_lldp_mig_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']] + $snapshot);
}
mp_snmp_lldp_mig_fail('unknown subcommand');
