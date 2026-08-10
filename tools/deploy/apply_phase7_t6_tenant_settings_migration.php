<?php
/**
 * Milepost deploy — Phase 7 T-6 protected migration APPLIER + VERIFIER (server-side, CLI-only).
 *
 * Invoked ONLY by tools/deploy/remote_migrate.sh on the production host. It performs the DB-touching parts
 * of applying the single pinned T-6 migration (creating the per-tenant `tenant_settings` table and seeding
 * the house tenant's empty row) and reports a strict, bounded JSON result. It NEVER prints credentials, a
 * connection string, the DB password, raw SQL, or any row data (an alert_email_to value is operator PII —
 * only presence/absence is ever reported). Database credentials are read in-process from the server's
 * config.php (the same source the portal uses) and never reach a command line, environment variable
 * visible to other users, log, or receipt.
 *
 * There is NO arbitrary-SQL path: `apply` re-verifies the migration payload's executable-section SHA-256
 * against the compiled-in pin before running it, and the executed statements are exactly that verified,
 * pinned artifact (one CREATE TABLE IF NOT EXISTS + one INSERT IGNORE — idempotent, safe to retry). The
 * verifier confirms the resulting table matches the expected T-6 schema exactly and that the house
 * tenant's seed row exists.
 *
 * The `tenants` anchor table (Phase 7 T-2) is REQUIRED to exist first; the apply refuses cleanly
 * otherwise. The Slice B reader (portal/lib/tenancy.php mp_alert_recipients()) is already deployed and
 * tolerates this table's absence, so ordering the migration after the code is the designed sequence.
 *
 * Subcommands (all read-only except `apply`):
 *   introspect       --portal-root P                    -> JSON schema/row snapshot (no mutation)
 *   validate-manifest --manifest F                      -> strict manifest check; prints targetSha
 *   backup-defaults  --portal-root P --out F            -> mode-0600 mysqldump options file
 *   apply            --portal-root P --migration-file F -> verify pin, run the DDL+seed, re-introspect
 *
 * Exit 0 on success (JSON on stdout). Non-zero + a safe one-line reason on stderr otherwise.
 */

// Compiled-in pins — MUST match tools/deploy/migration_lib.sh and the migration file.
const MP_MIG_ID               = 'phase7_t6_tenant_settings';
const MP_MIG_TABLE            = 'tenant_settings';
const MP_MIG_PARENT_TABLE     = 'tenants';
const MP_MIG_EXEC_SHA256      = '519d7e9fa3e84dbfa52ee1df0f8bc0c0e311fa2ab7448a0560b8f89ca6ba61ba';
const MP_MIG_FULL_SHA256      = 'd41e48c6c8eb98733fe672463d20bf3701cdf75e4aebcfbd90039e2f2b12112c';
const MP_MIG_MODE             = '100644';
const MP_MIG_START_MARKER     = 'SET NAMES utf8mb4;';

/* ─────────────────────────── safe output helpers ─────────────────────────── */

function mp_fail(string $reason): void {
    // One safe line to stderr; never include SQL, creds, or driver text.
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}
function mp_emit(array $obj): void {
    echo json_encode($obj, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

/* ─────────────────────────── pure, hermetically-testable logic ─────────────────────────── */

/**
 * The exact expected POST-T-6 schema signature of tenant_settings, normalized so it can be compared to a
 * live information_schema introspection independent of MySQL's incidental formatting. The PRIMARY KEY is
 * tenant_id itself, whose leftmost column also backs the FK — InnoDB creates no second index.
 */
function mp_expected_signature(): array {
    return [
        'engine'  => 'InnoDB',
        'charset' => 'utf8mb4',
        'columns' => [
            'tenant_id'      => ['int',      'int unsigned', false, ''],
            'alert_email_to' => ['text',     'text',         true,  ''],
            'created_at'     => ['datetime', 'datetime',     false, ''],
            'updated_at'     => ['datetime', 'datetime',     false, 'on update current_timestamp'],
        ],
        'indexes' => [
            'PRIMARY' => ['tenant_id'],
        ],
        'foreign_keys' => [
            'fk_tenant_settings_tenant' => ['tenant_id', 'tenants', 'id', 'RESTRICT'],
        ],
    ];
}

/**
 * Compare an expected signature to an actual one; return a list of human-safe mismatch strings (no data).
 * Deterministic and side-effect free. (Same comparison rules as the 4A.4/4A.8/T-2 appliers.)
 */
function mp_compare_signature(array $exp, array $act): array {
    $m = [];
    if (strcasecmp((string)($act['engine'] ?? ''), $exp['engine']) !== 0) {
        $m[] = 'engine mismatch';
    }
    if (stripos((string)($act['charset'] ?? ''), $exp['charset']) !== 0) {
        $m[] = 'charset mismatch';
    }
    $ecols = $exp['columns']; $acols = $act['columns'] ?? [];
    foreach ($ecols as $name => $spec) {
        if (!isset($acols[$name])) { $m[] = "missing column $name"; continue; }
        $a = $acols[$name];
        if (strcasecmp((string)($a['column_type'] ?? ''), $spec[1]) !== 0) { $m[] = "column $name type mismatch"; }
        if ((bool)($a['nullable'] ?? false) !== $spec[2])                  { $m[] = "column $name nullability mismatch"; }
        if ($spec[3] !== '' && stripos((string)($a['extra'] ?? ''), $spec[3]) === false) {
            $m[] = "column $name extra mismatch";
        }
    }
    foreach (array_keys($acols) as $name) {
        if (!isset($ecols[$name])) { $m[] = "unexpected column $name"; }
    }
    $eidx = $exp['indexes']; $aidx = $act['indexes'] ?? [];
    foreach ($eidx as $name => $cols) {
        if (!isset($aidx[$name]))               { $m[] = "missing index $name"; continue; }
        if ($aidx[$name] !== $cols)             { $m[] = "index $name columns mismatch"; }
    }
    foreach (array_keys($aidx) as $name) {
        if (!isset($eidx[$name])) { $m[] = "unexpected index $name"; }
    }
    $efk = $exp['foreign_keys']; $afk = $act['foreign_keys'] ?? [];
    foreach ($efk as $name => $spec) {
        if (!isset($afk[$name])) { $m[] = "missing foreign key $name"; continue; }
        $a = $afk[$name];
        if ($a[0] !== $spec[0] || $a[1] !== $spec[1] || $a[2] !== $spec[2]
            || strcasecmp((string)$a[3], $spec[3]) !== 0) {
            $m[] = "foreign key $name mismatch";
        }
    }
    foreach (array_keys($afk) as $name) {
        if (!isset($efk[$name])) { $m[] = "unexpected foreign key $name"; }
    }
    return $m;
}

/** Extract the executable section (first "SET NAMES utf8mb4;" .. EOF) of a migration file's text. */
function mp_exec_section(string $sql): string {
    $pos = strpos($sql, MP_MIG_START_MARKER);
    if ($pos === false) return '';
    return substr($sql, $pos);
}

/** SHA-256 of the executable section (LF-normalized), for the compiled-in pin comparison. */
function mp_exec_section_sha(string $sql): string {
    $exec = mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    if ($exec === '') return '';
    return hash('sha256', $exec);
}

/** Split the verified executable section into individual statements (terminator ";" at line end). */
function mp_split_statements(string $execSection): array {
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $execSection) as $stmt) {
        $t = trim($stmt);
        if ($t !== '') $out[] = $t;
    }
    return $out;
}

/* ─────────────────────────── DB access ─────────────────────────── */

function mp_load_db_config(string $portalRoot): array {
    $cfgPath = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($cfgPath)) mp_fail('config.php not found under the portal root');
    /** @var array $cfg */
    $cfg = require $cfgPath;
    if (!is_array($cfg) || !isset($cfg['db']) || !is_array($cfg['db'])) mp_fail('config.php has no db section');
    foreach (['host', 'name', 'user', 'pass'] as $k) {
        if (!array_key_exists($k, $cfg['db'])) mp_fail('config.php db section is incomplete');
    }
    return $cfg['db'];
}

function mp_connect(array $d): PDO {
    $port = !empty($d['port']) ? ";port={$d['port']}" : '';
    $charset = $d['charset'] ?? 'utf8mb4';
    $dsn = "mysql:host={$d['host']}{$port};dbname={$d['name']};charset={$charset}";
    try {
        $pdo = new PDO($dsn, $d['user'], $d['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (Throwable $e) {
        mp_fail('database connection failed');
    }
    return $pdo;
}

function mp_db_name(array $d): string { return (string)($d['name'] ?? ''); }

function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}

function mp_actual_signature(PDO $pdo, string $schema, string $table): array {
    $sig = ['engine' => '', 'charset' => '', 'columns' => [], 'indexes' => [], 'foreign_keys' => []];

    $st = $pdo->prepare('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    if ($row = $st->fetch()) {
        $sig['engine']  = (string)$row['ENGINE'];
        $sig['charset'] = (string)$row['TABLE_COLLATION'];
    }

    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, EXTRA
           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION'
    );
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $c) {
        $sig['columns'][(string)$c['COLUMN_NAME']] = [
            'data_type'   => strtolower((string)$c['DATA_TYPE']),
            'column_type' => strtolower((string)$c['COLUMN_TYPE']),
            'nullable'    => strcasecmp((string)$c['IS_NULLABLE'], 'YES') === 0,
            'extra'       => strtolower((string)$c['EXTRA']),
        ];
    }

    $st = $pdo->prepare(
        'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
           FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $st->execute([$schema, $table]);
    $idx = [];
    foreach ($st->fetchAll() as $r) { $idx[(string)$r['INDEX_NAME']][] = (string)$r['COLUMN_NAME']; }
    $sig['indexes'] = $idx;

    $st = $pdo->prepare(
        'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
           FROM information_schema.KEY_COLUMN_USAGE k
           JOIN information_schema.REFERENTIAL_CONSTRAINTS r
             ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
          WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL'
    );
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $r) {
        $sig['foreign_keys'][(string)$r['CONSTRAINT_NAME']] = [
            (string)$r['COLUMN_NAME'], (string)$r['REFERENCED_TABLE_NAME'],
            (string)$r['REFERENCED_COLUMN_NAME'], (string)$r['DELETE_RULE'],
        ];
    }
    return $sig;
}

function mp_row_count(PDO $pdo, string $table): int {
    $st = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
    return (int)$st->fetchColumn();
}

/** Does the house tenant's seed row exist? Presence only — the value is never read or reported. */
function mp_house_row_present(PDO $pdo): bool {
    $st = $pdo->query('SELECT COUNT(*) FROM `' . MP_MIG_TABLE . '` WHERE tenant_id = 1');
    return (int)$st->fetchColumn() > 0;
}

/**
 * The read-only snapshot. schema_ok means the table matches the exact expected T-6 signature AND the
 * house tenant's seed row is present (the seed is part of the pinned artifact, so its absence after an
 * apply is a failed apply, not an acceptable variation). The row count is reported for the receipt.
 */
function mp_snapshot(PDO $pdo, string $schema): array {
    $exists = mp_table_exists($pdo, $schema, MP_MIG_TABLE);
    if (!$exists) {
        return ['table_exists' => false, 'schema_ok' => false, 'house_row' => false,
                'row_count' => null, 'mismatches' => ['table absent']];
    }
    $actual = mp_actual_signature($pdo, $schema, MP_MIG_TABLE);
    $mismatches = mp_compare_signature(mp_expected_signature(), $actual);
    $house = mp_house_row_present($pdo);
    if (!$house) $mismatches[] = 'house tenant seed row absent';
    return [
        'table_exists' => true,
        'schema_ok'    => count($mismatches) === 0,
        'house_row'    => $house,
        'row_count'    => mp_row_count($pdo, MP_MIG_TABLE),
        'mismatches'   => array_values($mismatches),
    ];
}

/* ─────────────────────────── CLI ─────────────────────────── */

function mp_arg(array $argv, string $name): ?string {
    $i = array_search($name, $argv, true);
    if ($i === false || !isset($argv[$i + 1])) return null;
    return (string)$argv[$i + 1];
}

// A hermetic unit test may load this file for its PURE functions only by defining this constant first.
// It is deliberately a CONSTANT and not an environment variable: nothing an SSH client, receiver.conf, or
// the account profile can set may ever neuter the CLI.
if (defined('MP_T6_APPLIER_PURE_TESTS')) { return; }

$argv = $_SERVER['argv'] ?? [];
$sub  = $argv[1] ?? '';

if ($sub === 'introspect') {
    $portal = mp_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    $d = mp_load_db_config($portal);
    $pdo = mp_connect($d);
    mp_emit(['action' => 'introspect'] + mp_snapshot($pdo, mp_db_name($d)));
}

if ($sub === 'validate-manifest') {
    // DB-free strict validation of the migration package manifest (defense-in-depth; the payload is
    // independently pinned by the shell). Prints the 40-hex targetSha.
    $file = mp_arg($argv, '--manifest');
    if ($file === null || $file === '' || !is_file($file)) mp_fail('--manifest is required');
    $raw = file_get_contents($file);
    if ($raw === false) mp_fail('manifest unreadable');
    try {
        $m = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mp_fail('manifest is not valid JSON');
    }
    if (!is_array($m)) mp_fail('manifest is not an object');
    $req = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName',
            'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    foreach ($req as $k) { if (!array_key_exists($k, $m)) mp_fail("manifest missing key: $k"); }
    if ($m['kind'] !== 'milepost-migration-package') mp_fail('manifest kind mismatch');
    if ($m['schemaVersion'] !== '1.0.0')             mp_fail('manifest schemaVersion mismatch');
    if ($m['migrationId'] !== MP_MIG_ID)             mp_fail('manifest migrationId is not the allow-listed id');
    if (!preg_match('/^[0-9a-f]{40}$/', (string)$m['targetSha'])) mp_fail('manifest targetSha is not a 40-hex commit');
    if ($m['fullSha256'] !== MP_MIG_FULL_SHA256)     mp_fail('manifest fullSha256 does not match the pin');
    if ($m['execSha256'] !== MP_MIG_EXEC_SHA256)     mp_fail('manifest execSha256 does not match the pin');
    if ((string)$m['mode'] !== MP_MIG_MODE)          mp_fail('manifest mode is not the pinned regular-file mode');
    if (!is_int($m['sizeBytes']) || $m['sizeBytes'] <= 0) mp_fail('manifest sizeBytes is invalid');
    echo (string)$m['targetSha'], "\n";
    exit(0);
}

if ($sub === 'backup-defaults') {
    // Write a mode-0600 MySQL options file for mysqldump so the password NEVER reaches argv/ps/logs.
    // Prints ONLY the database name (not a credential) so the caller can pass it to mysqldump.
    $portal = mp_arg($argv, '--portal-root');
    $out    = mp_arg($argv, '--out');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($out === null || $out === '')       mp_fail('--out is required');
    $d = mp_load_db_config($portal);
    $q = static function (string $v): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
    };
    $lines = ["[client]", "host=" . $q((string)$d['host'])];
    if (!empty($d['port'])) $lines[] = "port=" . (int)$d['port'];
    $lines[] = "user=" . $q((string)$d['user']);
    $lines[] = "password=" . $q((string)$d['pass']);
    $lines[] = "[mysqldump]";
    $lines[] = "host=" . $q((string)$d['host']);
    if (!empty($d['port'])) $lines[] = "port=" . (int)$d['port'];
    $lines[] = "user=" . $q((string)$d['user']);
    $lines[] = "password=" . $q((string)$d['pass']);
    $old = umask(0077);
    $ok = @file_put_contents($out, implode("\n", $lines) . "\n");
    umask($old);
    if ($ok === false) mp_fail('could not write the backup options file');
    @chmod($out, 0600);
    echo (string)$d['name'], "\n";
    exit(0);
}

if ($sub === 'apply') {
    $portal = mp_arg($argv, '--portal-root');
    $file   = mp_arg($argv, '--migration-file');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($file === null || $file === '' || !is_file($file)) mp_fail('--migration-file is required');

    $sql = file_get_contents($file);
    if ($sql === false) mp_fail('migration payload unreadable');
    if (mp_exec_section_sha($sql) !== MP_MIG_EXEC_SHA256) {
        mp_fail('migration payload executable-section checksum mismatch: refused');
    }
    $statements = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql)));
    if (count($statements) === 0) mp_fail('migration payload contained no statements');

    $d = mp_load_db_config($portal);
    $pdo = mp_connect($d);
    $schema = mp_db_name($d);

    // The T-6 table references the T-2 anchor; refuse cleanly when it is absent.
    if (!mp_table_exists($pdo, $schema, MP_MIG_PARENT_TABLE)) {
        mp_fail('the phase7 t2 tenants table is absent — apply phase7_t2_tenancy first');
    }

    // Execute the pinned, checksum-verified statements. CREATE TABLE IF NOT EXISTS + INSERT IGNORE are
    // both idempotent, so a retry after a partial run is safe; DDL auto-commits in MySQL.
    try {
        foreach ($statements as $stmt) { $pdo->exec($stmt); }
    } catch (Throwable $e) {
        mp_fail('migration execution failed');
    }

    $snap = mp_snapshot($pdo, $schema);
    if (!$snap['table_exists'] || !$snap['schema_ok']) {
        mp_emit(['action' => 'apply', 'ok' => false] + $snap);
    }
    mp_emit(['action' => 'apply', 'ok' => true] + $snap);
}

mp_fail('unknown subcommand');
