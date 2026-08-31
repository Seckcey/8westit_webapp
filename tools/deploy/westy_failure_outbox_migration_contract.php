<?php
/** Exact payload, schema, and recovery contract for the Westy failure-only outbox migration. */
declare(strict_types=1);

const MP_WFO_MIGRATION_ID = 'westy_failure_outbox';
const MP_WFO_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-27_westy_failure_outbox.sql';
const MP_WFO_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_WFO_MIGRATION_FULL_SHA256 = '56009d2ccb902be89544bbe390d9b5773dc851f3a97865b481b0935043e78831';
const MP_WFO_MIGRATION_EXEC_SHA256 = 'dfe6111e0d74b8b30a565b2ba3cf572940a9c1bba46dfd760e2d78b35349cf61';
const MP_WFO_MIGRATION_MODE = '100644';
const MP_WFO_MIGRATION_SIZE_BYTES = 3458;
const MP_WFO_MIGRATION_MAX_BYTES = 65536;
const MP_WFO_MIGRATION_LOCK = 'milepost:migration:westy_failure_outbox';
const MP_WFO_APPLY_CONFIRMATION = 'APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION';
const MP_WFO_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST WESTY FAILURE OUTBOX TOOLS FOR ';
const MP_WFO_HEALTH_TABLE = 'westy_provider_health';
const MP_WFO_OUTBOX_TABLE = 'westy_failure_outbox';

function wfo_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function wfo_exec_section(string $sql): string
{
    $sql = wfo_normalize_sql($sql);
    $at = strpos($sql, MP_WFO_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function wfo_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', wfo_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function wfo_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 4
        || $statements[0] !== rtrim(MP_WFO_MIGRATION_START_MARKER, ';')
        || $statements[1] !== "SET time_zone = '+00:00'"
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+westy_provider_health\b/i', $statements[2]) !== 1
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+westy_failure_outbox\b/i', $statements[3]) !== 1) {
        return false;
    }
    $ddl = $statements[2] . "\n" . $statements[3];
    return preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|ALTER|RENAME|CHANGE|MODIFY|LOAD\s+DATA)\b/i', $ddl) !== 1
        && preg_match_all('/\bCREATE\s+TABLE\b/i', $ddl) === 2;
}

/** @return list<string> */
function wfo_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = wfo_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $exec = wfo_exec_section($source);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_WFO_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_WFO_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_WFO_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_WFO_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) $errors[] = 'executable payload hash mismatch';
    if (!wfo_payload_shape_ok(wfo_split_statements($exec))) {
        $errors[] = 'payload must contain two session pins and the two ordered additive CREATE statements';
    }
    return array_values(array_unique($errors));
}

function wfo_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    while (strlen($value) > 1 && $value[0] === '(' && $value[strlen($value)-1] === ')') {
        $value = trim(substr($value, 1, -1));
    }
    return $value === 'current_timestamp()' ? 'current_timestamp' : $value;
}

function wfo_normalize_extra(string $extra): string
{
    return strtolower(trim((string)(preg_replace('/\s+/', ' ', $extra) ?? '')));
}

function wfo_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = ''): array
{
    return [
        'type'=>strtolower($type), 'nullable'=>$nullable, 'default'=>wfo_normalize_default($default),
        'extra'=>wfo_normalize_extra($extra), 'collation'=>strtolower($collation),
    ];
}

/** @return array<string,array<string,mixed>> */
function wfo_expected_health_columns(): array
{
    return [
        'tenant_id'=>wfo_column('int unsigned',false,null),
        'provider'=>wfo_column('varchar(32)',false,null,'','ascii_bin'),
        'model'=>wfo_column('varchar(128)',false,null,'','ascii_bin'),
        'surface'=>wfo_column('varchar(32)',false,null,'','ascii_bin'),
        'health_state'=>wfo_column("enum('healthy','failing')",false,'healthy','','utf8mb4_bin'),
        'consecutive_failures'=>wfo_column('int unsigned',false,'0'),
        'first_failure_at'=>wfo_column('datetime',true,null),
        'last_failure_at'=>wfo_column('datetime',true,null),
        'last_success_at'=>wfo_column('datetime',true,null),
        'last_occurred_at'=>wfo_column('datetime',true,null),
        'last_failure_event_id'=>wfo_column('char(36)',true,null,'','ascii_bin'),
        'updated_at'=>wfo_column('datetime',false,'current_timestamp','default_generated on update current_timestamp',''),
    ];
}

/** @return array<string,array<string,mixed>> */
function wfo_expected_outbox_columns(): array
{
    return [
        'id'=>wfo_column('bigint unsigned',false,null,'auto_increment'),
        'tenant_id'=>wfo_column('int unsigned',false,null),
        'event_id'=>wfo_column('char(36)',false,null,'','ascii_bin'),
        'payload_json'=>wfo_column('mediumtext',false,null,'','utf8mb4_bin'),
        'payload_sha256'=>wfo_column('char(64)',false,null,'','ascii_bin'),
        'attempts'=>wfo_column('int unsigned',false,'0'),
        'max_attempts'=>wfo_column('int unsigned',false,'10'),
        'last_error'=>wfo_column('varchar(64)',false,'','','ascii_bin'),
        'last_http_status'=>wfo_column('smallint unsigned',true,null),
        'next_attempt_at'=>wfo_column('datetime',false,null),
        'delivered_at'=>wfo_column('datetime',true,null),
        'dead_lettered_at'=>wfo_column('datetime',true,null),
        'created_at'=>wfo_column('datetime',false,'current_timestamp','default_generated'),
    ];
}

function wfo_index(array $columns, bool $unique): array
{
    return ['unique'=>$unique, 'type'=>'BTREE', 'visible'=>true, 'columns'=>$columns];
}

function wfo_expected_health_indexes(): array
{
    return ['PRIMARY'=>wfo_index(['tenant_id','provider','model','surface'], true)];
}

function wfo_expected_outbox_indexes(): array
{
    return [
        'PRIMARY'=>wfo_index(['id'],true),
        'ix_westy_failure_due'=>wfo_index(['tenant_id','delivered_at','dead_lettered_at','next_attempt_at','id'],false),
        'uq_westy_failure_event'=>wfo_index(['event_id'],true),
    ];
}

function wfo_expected_foreign_key(string $name, string $schema): array
{
    return [$name=>[
        'columns'=>['tenant_id'],'referenced_schema'=>$schema,'referenced_table'=>'tenants',
        'referenced_columns'=>['id'],'update_rule'=>'NO ACTION','delete_rule'=>'RESTRICT',
    ]];
}

/** @return list<array{0:string,1:string}>|null */
function wfo_check_tokens(string $sql): ?array
{
    // MySQL's CHECK_CONSTRAINTS view renders a quote inside a string as
    // three backslashes plus a quote, while rendering the string delimiters
    // as one backslash plus a quote. Preserve the embedded quote as standard
    // SQL doubling before unescaping the catalog's delimiters.
    $sql=str_replace(str_repeat('\\',3) . "'","''",$sql);
    $sql=str_replace("\\'","'",$sql);
    $tokens=[];
    $length=strlen($sql);
    for ($offset=0;$offset<$length;) {
        $char=$sql[$offset];
        if (ctype_space($char)) { $offset++; continue; }
        if ($char==='_' && preg_match(
            '/^_(?:utf8mb4|utf8mb3|utf8|latin1|ascii|binary)(?=\')/i',
            substr($sql,$offset),$match
        )===1) {
            $offset+=strlen((string)$match[0]);
            continue;
        }
        if ($char==='`') {
            $value=''; $offset++; $closed=false;
            while ($offset<$length) {
                if ($sql[$offset]==='`') {
                    if ($offset+1<$length && $sql[$offset+1]==='`') {
                        $value.='`'; $offset+=2; continue;
                    }
                    $offset++; $closed=true; break;
                }
                $value.=$sql[$offset++];
            }
            if (!$closed || $value==='') return null;
            $tokens[]=['id',strtolower($value)];
            continue;
        }
        if ($char==="'") {
            $value=''; $offset++; $closed=false;
            while ($offset<$length) {
                $current=$sql[$offset];
                if ($current==="'") {
                    if ($offset+1<$length && $sql[$offset+1]==="'") {
                        $value.="'"; $offset+=2; continue;
                    }
                    $offset++; $closed=true; break;
                }
                if ($current==='\\' && $offset+1<$length
                    && ($sql[$offset+1]==="'" || $sql[$offset+1]==='\\')) {
                    $value.=$sql[$offset+1]; $offset+=2; continue;
                }
                $value.=$current; $offset++;
            }
            if (!$closed) return null;
            $tokens[]=['str',$value];
            continue;
        }
        if (ctype_digit($char)) {
            $end=$offset+1;
            while ($end<$length && ctype_digit($sql[$end])) $end++;
            $number=ltrim(substr($sql,$offset,$end-$offset),'0');
            $tokens[]=['num',$number===''?'0':$number];
            $offset=$end;
            continue;
        }
        if (preg_match('/[A-Za-z_]/A',$char)===1) {
            $end=$offset+1;
            while ($end<$length && preg_match('/[A-Za-z0-9_]/A',$sql[$end])===1) $end++;
            $tokens[]=['id',strtolower(substr($sql,$offset,$end-$offset))];
            $offset=$end;
            continue;
        }
        $pair=$offset+1<$length?substr($sql,$offset,2):'';
        if (in_array($pair,['<>','>=','<=','!='],true)) {
            $tokens[]=['sym',$pair==='!='?'<>':$pair];
            $offset+=2;
            continue;
        }
        if (str_contains('=><(),',$char)) {
            $tokens[]=['sym',$char]; $offset++; continue;
        }
        return null;
    }
    return $tokens;
}

/** Semantic parser for the deliberately tiny CHECK grammar used by this migration. */
final class WfoCheckParser
{
    /** @param list<array{0:string,1:string}> $tokens */
    public function __construct(private array $tokens,private int $position=0) { }

    public function parse(): ?array
    {
        try {
            if ($this->tokens===[]) return null;
            $expression=$this->parseOr();
            return $this->position===count($this->tokens)?$expression:null;
        } catch (RuntimeException $e) { return null; }
    }

    private function tokenIs(string $kind,?string $value=null): bool
    {
        $token=$this->tokens[$this->position]??null;
        return is_array($token) && $token[0]===$kind && ($value===null || $token[1]===$value);
    }

    private function match(string $kind,string $value): bool
    {
        if (!$this->tokenIs($kind,$value)) return false;
        $this->position++;
        return true;
    }

    private function expect(string $kind,string $value): void
    {
        if (!$this->match($kind,$value)) throw new RuntimeException('unexpected CHECK token');
    }

    private function combine(string $operator,array $left,array $right): array
    {
        $combined=[$operator];
        foreach ([$left,$right] as $operand) {
            if (($operand[0]??null)===$operator) array_push($combined,...array_slice($operand,1));
            else $combined[]=$operand;
        }
        return $combined;
    }

    private function parseOr(): array
    {
        $left=$this->parseAnd();
        while ($this->match('id','or')) $left=$this->combine('or',$left,$this->parseAnd());
        return $left;
    }

    private function parseAnd(): array
    {
        $left=$this->parsePredicate();
        while ($this->match('id','and')) $left=$this->combine('and',$left,$this->parsePredicate());
        return $left;
    }

    private function parsePredicate(): array
    {
        $left=$this->parsePrimary();
        if ($this->tokenIs('sym')
            && in_array((string)$this->tokens[$this->position][1],['=','<>','>=','<=','>','<'],true)) {
            $operator=(string)$this->tokens[$this->position++][1];
            return ['compare',$operator,$left,$this->parsePrimary()];
        }
        if ($this->match('id','is')) {
            $not=$this->match('id','not');
            $this->expect('id','null');
            return [$not?'is-not-null':'is-null',$left];
        }
        if ($this->match('id','regexp')) return ['regexp',$left,$this->parsePrimary()];
        return $left;
    }

    private function parsePrimary(): array
    {
        if ($this->match('sym','(')) {
            $inside=$this->parseOr();
            $this->expect('sym',')');
            return $inside;
        }
        if ($this->match('id','regexp_like')) {
            $this->expect('sym','(');
            $subject=$this->parseOr();
            $this->expect('sym',',');
            $pattern=$this->parseOr();
            $this->expect('sym',')');
            return ['regexp',$subject,$pattern];
        }
        $token=$this->tokens[$this->position]??null;
        if (!is_array($token)) throw new RuntimeException('CHECK operand is absent');
        $this->position++;
        if ($token[0]==='id' && $token[1]==='null') return ['null'];
        if ($token[0]==='id') return ['identifier',$token[1]];
        if ($token[0]==='str') return ['string',$token[1]];
        if ($token[0]==='num') return ['number',$token[1]];
        throw new RuntimeException('CHECK operand is invalid');
    }
}

/** Canonicalize formatting differences without weakening boolean grouping or REGEXP meaning. */
function wfo_normalize_check(string $clause): string
{
    $tokens=wfo_check_tokens($clause);
    $parsed=$tokens===null?null:(new WfoCheckParser($tokens))->parse();
    return $parsed===null
        ? '!invalid-check:' . hash('sha256',$clause)
        : (string)json_encode($parsed,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}

function wfo_expected_health_checks(): array
{
    return [
        'chk_westy_provider_surface'=>wfo_normalize_check("surface = 'westy_chat'"),
        'chk_westy_provider_failure_shape'=>wfo_normalize_check(
            "(health_state = 'healthy' AND consecutive_failures = 0 AND first_failure_at IS NULL) OR "
            . "(health_state = 'failing' AND consecutive_failures > 0 AND first_failure_at IS NOT NULL "
            . "AND last_failure_at IS NOT NULL AND last_occurred_at IS NOT NULL "
            . "AND last_failure_event_id IS NOT NULL)"
        ),
    ];
}

function wfo_expected_outbox_checks(): array
{
    return [
        'chk_westy_failure_attempts'=>wfo_normalize_check('max_attempts > 0 AND attempts <= max_attempts'),
        'chk_westy_failure_payload_hash'=>wfo_normalize_check("payload_sha256 REGEXP '^[0-9a-f]{64}$'"),
    ];
}

function wfo_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() === 1;
}

/** @return array<string,mixed> */
function wfo_table_signature(PDO $pdo, string $schema, string $table): array
{
    if (!wfo_table_exists($pdo,$schema,$table)) return ['exists'=>false];
    $signature=['exists'=>true,'meta'=>[],'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'checks'=>[],'triggers'=>[]];
    $meta=$pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $meta->execute([$schema,$table]);
    $row=$meta->fetch();
    $signature['meta']=['engine'=>strtolower((string)$row['ENGINE']),'collation'=>strtolower((string)$row['TABLE_COLLATION'])];
    $columns=$pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columns->execute([$schema,$table]);
    foreach ($columns->fetchAll() as $column) {
        $signature['columns'][(string)$column['COLUMN_NAME']]=wfo_column(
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
    $checks=$pdo->prepare('SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE=\'CHECK\' ORDER BY tc.CONSTRAINT_NAME');
    $checks->execute([$schema,$table]);
    foreach ($checks->fetchAll() as $check) {
        $signature['checks'][(string)$check['CONSTRAINT_NAME']]=[
            'clause'=>wfo_normalize_check((string)$check['CHECK_CLAUSE']),
            'enforced'=>strtoupper((string)$check['ENFORCED'])==='YES',
        ];
    }
    $triggers=$pdo->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $triggers->execute([$schema,$table]);
    $signature['triggers']=array_values(array_map('strval',$triggers->fetchAll(PDO::FETCH_COLUMN)));
    return $signature;
}

/** @return list<string> */
function wfo_table_mismatches(array $actual, array $columns, array $indexes, array $foreignKeys, array $checks): array
{
    if (($actual['exists'] ?? false) !== true) return ['table is absent'];
    $m=[];
    if (($actual['meta'] ?? null) !== ['engine'=>'innodb','collation'=>'utf8mb4_bin']) $m[]='table metadata mismatch';
    if (($actual['columns'] ?? null) !== $columns) $m[]='columns mismatch';
    if (($actual['indexes'] ?? null) !== $indexes) $m[]='indexes mismatch';
    if (($actual['foreign_keys'] ?? null) !== $foreignKeys) $m[]='foreign keys mismatch';
    $actualChecks=$actual['checks'] ?? null;
    $expectedChecks=[];
    foreach ($checks as $name=>$clause) $expectedChecks[$name]=['clause'=>$clause,'enforced'=>true];
    // INFORMATION_SCHEMA returns named checks in catalog order, while the source contract groups
    // them by purpose. Names and semantic clauses are exact; their array insertion order is not.
    if (is_array($actualChecks)) ksort($actualChecks);
    ksort($expectedChecks);
    if ($actualChecks !== $expectedChecks) $m[]='checks mismatch';
    if (($actual['triggers'] ?? null) !== []) $m[]='triggers must be absent';
    return $m;
}

function wfo_tenants_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    if (!wfo_table_exists($pdo,$schema,'tenants')) return ['tenants prerequisite is absent'];
    $column=$pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='tenants' AND COLUMN_NAME='id'");
    $column->execute([$schema]);
    $row=$column->fetch();
    $primary=$pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME='tenants' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
    $primary->execute([$schema]);
    return is_array($row) && strtolower((string)$row['COLUMN_TYPE'])==='int unsigned'
        && (string)$row['IS_NULLABLE']==='NO' && $primary->fetchAll(PDO::FETCH_COLUMN)===['id']
        ? [] : ['tenants prerequisite shape mismatch'];
}

function wfo_table_count(PDO $pdo, string $table, bool $exists): int
{
    return $exists ? (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() : 0;
}

/** @return array<string,mixed> */
function wfo_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=wfo_tenants_prerequisite_mismatches($pdo,$schema);
    $health=wfo_table_signature($pdo,$schema,MP_WFO_HEALTH_TABLE);
    $outbox=wfo_table_signature($pdo,$schema,MP_WFO_OUTBOX_TABLE);
    $healthExists=($health['exists'] ?? false)===true;
    $outboxExists=($outbox['exists'] ?? false)===true;
    $healthMismatches=$healthExists ? wfo_table_mismatches(
        $health,wfo_expected_health_columns(),wfo_expected_health_indexes(),
        wfo_expected_foreign_key('fk_westy_provider_health_tenant',$schema),wfo_expected_health_checks()
    ) : [];
    $outboxMismatches=$outboxExists ? wfo_table_mismatches(
        $outbox,wfo_expected_outbox_columns(),wfo_expected_outbox_indexes(),
        wfo_expected_foreign_key('fk_westy_failure_outbox_tenant',$schema),wfo_expected_outbox_checks()
    ) : [];
    $healthRows=wfo_table_count($pdo,MP_WFO_HEALTH_TABLE,$healthExists);
    $outboxRows=wfo_table_count($pdo,MP_WFO_OUTBOX_TABLE,$outboxExists);
    $state='DRIFT';
    if ($prerequisites===[] && !$healthExists && !$outboxExists) $state='S0';
    elseif ($prerequisites===[] && $healthExists && !$outboxExists && $healthMismatches===[] && $healthRows===0) $state='S1';
    elseif ($prerequisites===[] && $healthExists && $outboxExists
        && $healthMismatches===[] && $outboxMismatches===[]) $state='S2';
    $mismatches=[];
    array_push($mismatches,...$prerequisites);
    if ($healthExists) foreach ($healthMismatches as $m) $mismatches[]='health '.$m;
    elseif ($outboxExists) $mismatches[]='health table absent while outbox exists';
    if ($outboxExists) foreach ($outboxMismatches as $m) $mismatches[]='outbox '.$m;
    if ($state==='DRIFT' && $mismatches===[]) $mismatches[]='mixed, populated partial, or malformed migration state';
    return [
        'recovery_state'=>$state,
        'table_exists'=>$outboxExists,
        'column_exists'=>$healthExists,
        'column_ok'=>$healthExists && $healthMismatches===[],
        'schema_ok'=>$state==='S2',
        'partial_create_ok'=>$state==='S1',
        'drift'=>$state==='DRIFT',
        'prerequisites_ok'=>$prerequisites===[],
        'health_row_count'=>$healthRows,
        'outbox_row_count'=>$outboxRows,
        'row_count'=>$healthRows+$outboxRows,
        'row_count_is_westy_object_count'=>true,
        'mismatches'=>array_slice(array_values(array_unique($mismatches)),0,40),
    ];
}

/** @param list<string> $statements */
function wfo_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!wfo_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pre=wfo_migration_snapshot($pdo,$schema);
    $state=(string)$pre['recovery_state'];
    if ($state==='S2') throw new UnexpectedValueException('existing final schema');
    if ($state==='DRIFT') throw new UnexpectedValueException('existing object drift');
    if ($state==='S0') {
        $pdo->exec($statements[2]);
        $checkpoint=wfo_migration_snapshot($pdo,$schema);
        if (($checkpoint['recovery_state'] ?? null)!=='S1' || ($checkpoint['row_count'] ?? -1)!==0) {
            throw new RuntimeException('post-health S1 checkpoint verification failed');
        }
    }
    $pdo->exec($statements[3]);
    $post=wfo_migration_snapshot($pdo,$schema);
    if (($post['recovery_state'] ?? null)!=='S2' || ($post['schema_ok'] ?? false)!==true
        || ($post['row_count'] ?? -1)!==0) {
        throw new RuntimeException('post-apply exact empty S2 verification failed');
    }
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$state];
}

function wfo_migration_lock(PDO $pdo): bool
{
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_WFO_MIGRATION_LOCK]) && (int)$st->fetchColumn()===1;
}

function wfo_migration_unlock(PDO $pdo): void
{
    try { $st=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_WFO_MIGRATION_LOCK]); }
    catch (Throwable $e) { }
}

/** @return list<string> */
function wfo_manifest_errors(array $manifest): array
{
    $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
    if (array_keys($manifest)!==$keys) return ['manifest key set or order mismatch'];
    $errors=[];
    if (($manifest['kind']??null)!=='milepost-migration-package') $errors[]='manifest kind mismatch';
    if (($manifest['schemaVersion']??null)!=='1.0.0') $errors[]='manifest schema version mismatch';
    if (($manifest['migrationId']??null)!==MP_WFO_MIGRATION_ID) $errors[]='manifest id mismatch';
    if (($manifest['repoPath']??null)!==MP_WFO_MIGRATION_REPO_PATH) $errors[]='manifest path mismatch';
    if (($manifest['fileName']??null)!==basename(MP_WFO_MIGRATION_REPO_PATH)) $errors[]='manifest filename mismatch';
    if (($manifest['fullSha256']??null)!==MP_WFO_MIGRATION_FULL_SHA256) $errors[]='manifest full hash mismatch';
    if (($manifest['execSha256']??null)!==MP_WFO_MIGRATION_EXEC_SHA256) $errors[]='manifest executable hash mismatch';
    if (($manifest['mode']??null)!==MP_WFO_MIGRATION_MODE) $errors[]='manifest mode mismatch';
    if (($manifest['sizeBytes']??null)!==MP_WFO_MIGRATION_SIZE_BYTES) $errors[]='manifest size mismatch';
    if (!is_string($manifest['targetSha']??null) || preg_match('/^[0-9a-f]{40}$/D',(string)$manifest['targetSha'])!==1) $errors[]='manifest target SHA mismatch';
    return $errors;
}
