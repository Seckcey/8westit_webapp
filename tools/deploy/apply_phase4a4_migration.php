<?php
/**
 * Milepost deploy — Phase 4A.4 protected migration APPLIER + VERIFIER (server-side, CLI-only).
 *
 * Invoked ONLY by tools/deploy/remote_migrate.sh on the production host. It performs the DB-touching parts
 * of applying the single pinned migration (the `automation_approval_decisions` table) and reports a strict,
 * bounded JSON result. It NEVER prints credentials, a connection string, the DB password, raw SQL, or any
 * row data. Database credentials are read in-process from the server's config.php (the same source the
 * portal uses) and never reach a command line, environment variable visible to other users, log, or receipt.
 *
 * There is NO arbitrary-SQL path: `apply` re-verifies the migration payload's executable-section SHA-256
 * against the compiled-in pin before running it, and the executed statements are exactly that verified,
 * pinned artifact (a single additive `CREATE TABLE IF NOT EXISTS`). The verifier confirms the resulting
 * table matches the expected schema exactly and contains zero rows.
 *
 * Subcommands (all read-only except `apply`):
 *   introspect --portal-root P                      -> JSON schema/row-count snapshot (no mutation)
 *   apply      --portal-root P --migration-file F   -> verify pin, run the additive DDL, re-introspect
 *
 * Exit 0 on success (JSON on stdout). Non-zero + a safe one-line reason on stderr otherwise.
 *
 * The pure functions (mp_expected_signature / mp_compare_signature / mp_split_statements /
 * mp_exec_section_sha) are hermetically unit-tested without a database.
 */

// Compiled-in pins — MUST match tools/deploy/migration_lib.sh and the migration file. Drift is caught by
// the hermetic test (it compares this pin + expected signature against the tracked migration file).
const MP_MIG_ID               = 'phase4a4_approval_table';
const MP_MIG_TABLE            = 'automation_approval_decisions';
const MP_MIG_EXEC_SHA256      = 'e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b';
const MP_MIG_FULL_SHA256      = '9508a1c2c2b818dca02e46443fbebdf5f407de25aa4dd6eb6c3adcecb4413f3c';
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
 * The exact expected schema signature of automation_approval_decisions, normalized so it can be compared
 * to a live information_schema introspection independent of MySQL's incidental formatting.
 */
function mp_expected_signature(): array {
    return [
        'engine'  => 'InnoDB',
        'charset' => 'utf8mb4',
        'columns' => [
            // name => [data_type, column_type(lower), nullable(bool), extra-ish]
            'id'           => ['bigint',  'bigint unsigned',                            false, 'auto_increment'],
            'subject_type' => ['enum',    "enum('script','schedule','automation')",     false, ''],
            'subject_id'   => ['int',     'int unsigned',                               false, ''],
            'fingerprint'  => ['char',    'char(64)',                                   false, ''],
            'decision'     => ['enum',    "enum('approved','rejected')",                false, ''],
            'note'         => ['varchar', 'varchar(500)',                               false, ''],
            'decided_by'   => ['int',     'int unsigned',                               true,  ''],
            'decided_at'   => ['datetime','datetime',                                   false, ''],
        ],
        // index name => ordered column list
        'indexes' => [
            'PRIMARY'              => ['id'],
            'idx_aad_subject_fp'   => ['subject_type', 'subject_id', 'fingerprint', 'id'],
            'idx_aad_subject_hist' => ['subject_type', 'subject_id', 'id'],
            // InnoDB REQUIRES an index on a foreign key's referencing column and creates one automatically
            // when the DDL declares none, naming it after the constraint. The migration declares
            // `CONSTRAINT fk_aad_decided_by FOREIGN KEY (decided_by)` and no such KEY, so a live
            // information_schema.STATISTICS read always reports this backing index. It is part of the exact
            // expected schema, not drift. Omitting it made post-apply verification fail against a correctly
            // created table (run 29515119556) — the stubbed scenarios never introspected a real MySQL table.
            'fk_aad_decided_by'    => ['decided_by'],
        ],
        // fk name => [column, ref_table, ref_column, delete_rule]
        'foreign_keys' => [
            'fk_aad_decided_by' => ['decided_by', 'users', 'id', 'SET NULL'],
        ],
    ];
}

/**
 * Compare an expected signature to an actual one; return a list of human-safe mismatch strings (no data).
 * Deterministic and side-effect free.
 */
function mp_compare_signature(array $exp, array $act): array {
    $m = [];
    if (strcasecmp((string)($act['engine'] ?? ''), $exp['engine']) !== 0) {
        $m[] = 'engine mismatch';
    }
    // charset: information_schema exposes table_collation like "utf8mb4_0900_ai_ci"; require the utf8mb4 family.
    if (stripos((string)($act['charset'] ?? ''), $exp['charset']) !== 0) {
        $m[] = 'charset mismatch';
    }
    // columns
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
    // indexes
    $eidx = $exp['indexes']; $aidx = $act['indexes'] ?? [];
    foreach ($eidx as $name => $cols) {
        if (!isset($aidx[$name]))               { $m[] = "missing index $name"; continue; }
        if ($aidx[$name] !== $cols)             { $m[] = "index $name columns mismatch"; }
    }
    foreach (array_keys($aidx) as $name) {
        if (!isset($eidx[$name])) { $m[] = "unexpected index $name"; }
    }
    // foreign keys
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

/* ─────────────────────────── DB access (self-skips hermetic tests) ─────────────────────────── */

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
    // Built exactly like portal/lib/bootstrap.php db(): creds stay in this process, never on a command line.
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
        // Never surface the driver message (it can echo the DSN / host).
        mp_fail('database connection failed');
    }
    return $pdo;
}

function mp_db_name(array $d): string { return (string)($d['name'] ?? ''); }

/** Does the table exist in the connected schema? */
function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}

/** Introspect the live table into the normalized signature shape mp_compare_signature() expects. */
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
    // Table name is a compiled-in constant, never client input; safe to interpolate the identifier.
    $st = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
    return (int)$st->fetchColumn();
}

/** Build the read-only snapshot object used by both introspect and post-apply verification. */
function mp_snapshot(PDO $pdo, string $schema): array {
    $exists = mp_table_exists($pdo, $schema, MP_MIG_TABLE);
    if (!$exists) {
        return ['table_exists' => false, 'schema_ok' => false, 'row_count' => null, 'mismatches' => ['table absent']];
    }
    $actual = mp_actual_signature($pdo, $schema, MP_MIG_TABLE);
    $mismatches = mp_compare_signature(mp_expected_signature(), $actual);
    $rows = mp_row_count($pdo, MP_MIG_TABLE);
    if ($rows !== 0) $mismatches[] = 'table is not empty';
    return [
        'table_exists' => true,
        'schema_ok'    => count($mismatches) === 0,
        'row_count'    => $rows,
        'mismatches'   => array_values($mismatches),
    ];
}

/* ─────────────────────────── CLI ─────────────────────────── */

function mp_arg(array $argv, string $name): ?string {
    $i = array_search($name, $argv, true);
    if ($i === false || !isset($argv[$i + 1])) return null;
    return (string)$argv[$i + 1];
}

// A hermetic unit test may load this file for its PURE functions only by defining this constant first
// (tools/deploy/tests/signature_fixture_tests.php). It is deliberately a CONSTANT and not an environment
// variable: nothing an SSH client, receiver.conf, or the account profile can set may ever neuter the CLI.
// When the file is executed normally the constant is undefined and the dispatch below always runs.
if (defined('MP_APPLIER_PURE_TESTS')) { return; }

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
    // DB-free strict validation of the migration package manifest. The payload is independently pinned by
    // the shell (mpm_verify_file), so this is defense-in-depth on the metadata. Prints the 40-hex targetSha.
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
        // MySQL option-file double-quoted value: escape backslash and double-quote.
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
    // stdout: just the db name (needed as a mysqldump positional arg; not a secret).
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

    // Execute the pinned, checksum-verified additive statements. CREATE TABLE IF NOT EXISTS is idempotent,
    // so a retry is safe. DDL auto-commits in MySQL; there is no multi-statement string sent to the server.
    try {
        foreach ($statements as $stmt) { $pdo->exec($stmt); }
    } catch (Throwable $e) {
        mp_fail('migration execution failed');
    }

    $snap = mp_snapshot($pdo, $schema);
    if (!$snap['table_exists'] || !$snap['schema_ok'] || $snap['row_count'] !== 0) {
        mp_emit(['action' => 'apply', 'ok' => false] + $snap);
    }
    mp_emit(['action' => 'apply', 'ok' => true] + $snap);
}

mp_fail('unknown subcommand');
