<?php
/**
 * Milepost deploy — Phase 6.1c jobs.job_type ENUM-widen protected migration APPLIER + VERIFIER
 * (server-side, CLI-only).
 *
 * Invoked ONLY by tools/deploy/remote_migrate.sh on the production host. It performs the DB-touching
 * parts of applying the single pinned migration (widening jobs.job_type to admit the two dedicated
 * isolation job types, 'host_isolate' and 'host_isolate_lift') and reports a strict, bounded JSON
 * result. It NEVER prints credentials, a connection string, the DB password, raw SQL, or any row
 * data. Database credentials are read in-process from the server's config.php (the same source the
 * portal uses) and never reach a command line, environment variable visible to other users, log,
 * or receipt.
 *
 * There is NO arbitrary-SQL path: `apply` re-verifies the migration payload's executable-section
 * SHA-256 against the compiled-in pin before running it, and the executed statements are exactly
 * that verified, pinned artifact (a single ALTER TABLE … MODIFY COLUMN). The verifier confirms the
 * live jobs.job_type ENUM matches the expected post-migration value EXACTLY (the fourteen
 * pre-existing production job kinds, in order, plus the two isolation kinds appended).
 *
 * The jobs table is EXPECTED to exist (the portal base schema) and legitimately contains rows —
 * an ENUM widen rewrites no job history; every existing job is preserved. The row count is reported
 * for the receipt but is NOT an acceptance criterion.
 *
 * The pinned ALTER re-declares the WHOLE sixteen-value ENUM, so `apply` reads the live column BEFORE
 * running it (mp_pre_alter_outcome): only the exact pre-migration or post-migration column is
 * compatible. A live ENUM that already appends newer values after these sixteen is SUPERSEDED, and
 * anything else is REFUSED — both exit non-zero with nothing changed, so this older migration can
 * never shrink a newer ENUM, disturb an ordinal, or record success over either.
 *
 * Subcommands (all read-only except `apply`):
 *   introspect --portal-root P                      -> JSON schema/row-count snapshot (no mutation)
 *   apply      --portal-root P --migration-file F   -> verify pin, classify the live ENUM, run the ALTER
 *                                                     only when compatible, re-introspect
 *
 * Exit 0 on success (JSON on stdout). Non-zero + a safe one-line reason on stderr otherwise.
 */

// Compiled-in pins — MUST match tools/deploy/migration_lib.sh and the migration file.
const MP_MIG_ID               = 'phase6_1c_jobs_enum';
const MP_MIG_TABLE            = 'jobs';
const MP_MIG_EXEC_SHA256      = '0ee18e1d6d6c2f5ea12e392c73d3d7e0cc04f4f22a4aa6b38b279558c7ea692e';
const MP_MIG_FULL_SHA256      = '728fa862e4fdceacb27dadaac55dd4c31ddd76d116e471d9483912b9084d69be';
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
 * The exact expected POST-migration jobs.job_type ENUM — the fourteen production job kinds that
 * existed before Phase 6.1c, verbatim and in order, plus the two dedicated isolation job types
 * appended. This must equal the migration file's MODIFY COLUMN clause byte-for-byte (modulo case)
 * so registry (tool_actions.job_type) and dispatch (jobs.job_type) admit the same job types.
 */
function mp_expected_job_type_enum(): string {
    return "enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift')";
}

/**
 * Compare the expected job_type ENUM to the live one; return human-safe mismatch strings (no data).
 * Deterministic and side-effect free.
 */
function mp_compare_job_type_enum(string $exp, ?string $act): array {
    if ($act === null) return ['jobs.job_type column absent'];
    if (strcasecmp($act, $exp) !== 0) return ['jobs.job_type enum mismatch'];
    return [];
}

/**
 * The exact PRE-migration jobs.job_type ENUM this migration was written against: the fourteen
 * production job kinds evidenced via SHOW COLUMNS on 2026-08-01 (the drill-2 state).
 */
function mp_previous_job_type_enum(): string {
    return "enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy')";
}

/** The ordered values of an enum('…',…) COLUMN_TYPE (lowercased), or null when it is not a well-formed ENUM. */
function mp_enum_values(string $columnType): ?array {
    $item = "'(?:[^']|'')*'";
    if (preg_match("/^enum\\(($item(?:,$item)*)\\)\$/D", strtolower(trim($columnType)), $m) !== 1) return null;
    preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);
    return array_map(static function (string $v): string { return str_replace("''", "'", $v); }, $values[1]);
}

/**
 * Classify the live jobs.job_type column BEFORE the pinned ALTER runs. An ENUM's ordinal positions
 * are what stored job rows reference, and this ALTER re-declares the whole sixteen-value list, so it
 * may run only where that appends values or re-states them unchanged. Deterministic, side-effect free.
 *
 *   compatible  exact pre-migration ENUM (the ALTER appends exactly the two isolation kinds), or the
 *               exact post-migration ENUM (the ALTER is a no-op re-declaration) — NOT NULL DEFAULT
 *               'powershell' in both cases, so nothing but the value list can change
 *   superseded  these sixteen values in order PLUS newer appended ones (e.g. 'bitdefender_install',
 *               'linux_operation'): a later migration owns this column now, and this ALTER would drop
 *               its values (or, outside strict mode, rewrite their rows to '')
 *   refused     anything else: absent, not an ENUM, reordered, a dropped value, another prefix, a
 *               divergent list, or different nullability/default — never rewritten without review
 *
 * @param array{type:string,nullable:bool,default:?string}|null $column
 * @return array{outcome:string,reason:string}
 */
function mp_pre_alter_outcome(?array $column): array {
    if ($column === null) return ['outcome' => 'refused', 'reason' => 'jobs.job_type column absent'];
    $actual = mp_enum_values((string)($column['type'] ?? ''));
    if ($actual === null) return ['outcome' => 'refused', 'reason' => 'jobs.job_type is not an ENUM'];
    $expected = mp_enum_values(mp_expected_job_type_enum());
    if (count($actual) > count($expected) && array_slice($actual, 0, count($expected)) === $expected) {
        return ['outcome' => 'superseded', 'reason' => 'jobs.job_type already appends newer values after this migration\'s sixteen'];
    }
    $shapeOk = ($column['nullable'] ?? true) === false && ($column['default'] ?? null) === 'powershell';
    if ($shapeOk && $actual === $expected) {
        return ['outcome' => 'compatible', 'reason' => 'jobs.job_type is already the exact post-migration ENUM'];
    }
    if ($shapeOk && $actual === mp_enum_values(mp_previous_job_type_enum())) {
        return ['outcome' => 'compatible', 'reason' => 'jobs.job_type is the exact pre-migration ENUM'];
    }
    return ['outcome' => 'refused', 'reason' => 'jobs.job_type is neither the exact pre-migration nor post-migration column'];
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

/** The live jobs.job_type COLUMN_TYPE (e.g. "enum('powershell',...)"), or null when absent. */
function mp_actual_job_type_enum(PDO $pdo, string $schema): ?string {
    $st = $pdo->prepare(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $st->execute([$schema, MP_MIG_TABLE, 'job_type']);
    $v = $st->fetchColumn();
    return $v === false ? null : strtolower((string)$v);
}

/** The live jobs.job_type type, nullability and default for mp_pre_alter_outcome(), or null when absent. */
function mp_actual_job_type_column(PDO $pdo, string $schema): ?array {
    $st = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $st->execute([$schema, MP_MIG_TABLE, 'job_type']);
    $row = $st->fetch();
    if (!is_array($row)) return null;
    return [
        'type'     => strtolower((string)$row['COLUMN_TYPE']),
        'nullable' => strtoupper((string)$row['IS_NULLABLE']) === 'YES',
        'default'  => $row['COLUMN_DEFAULT'] === null ? null : (string)$row['COLUMN_DEFAULT'],
    ];
}

function mp_row_count(PDO $pdo, string $table): int {
    $st = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
    return (int)$st->fetchColumn();
}

/**
 * The read-only snapshot. schema_ok means the jobs table exists AND its job_type ENUM matches the
 * expected post-migration value EXACTLY. column_exists/column_ok mirror the job_type column state
 * for the runner's drift guard. The row count is reported but is NOT part of schema_ok — job
 * history is legitimate and preserved by an ENUM widen.
 */
function mp_snapshot(PDO $pdo, string $schema): array {
    $exists = mp_table_exists($pdo, $schema, MP_MIG_TABLE);
    if (!$exists) {
        return [
            'table_exists' => false, 'schema_ok' => false, 'row_count' => null,
            'column_exists' => false, 'column_ok' => false, 'mismatches' => ['table absent'],
        ];
    }
    $actual = mp_actual_job_type_enum($pdo, $schema);
    $mismatches = mp_compare_job_type_enum(mp_expected_job_type_enum(), $actual);
    return [
        'table_exists'  => true,
        'schema_ok'     => count($mismatches) === 0,
        'row_count'     => mp_row_count($pdo, MP_MIG_TABLE),
        'column_exists' => $actual !== null,
        'column_ok'     => count($mismatches) === 0,
        'mismatches'    => array_values($mismatches),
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
if (defined('MP_JE_APPLIER_PURE_TESTS')) { return; }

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

    // The ALTER requires the existing jobs table (portal base schema); refuse cleanly when absent.
    if (!mp_table_exists($pdo, $schema, MP_MIG_TABLE)) {
        mp_fail('the jobs table is absent — the portal base schema must exist first');
    }

    // Read the live ENUM BEFORE the ALTER. The pinned statement re-declares the whole sixteen-value
    // list; run it only where that cannot shrink a newer ENUM or move any stored ordinal.
    try {
        $pre = mp_pre_alter_outcome(mp_actual_job_type_column($pdo, $schema));
    } catch (Throwable $e) {
        mp_fail('database introspection failed');
    }
    if ($pre['outcome'] === 'superseded') {
        mp_fail('SUPERSEDED: ' . $pre['reason'] . '; this older ALTER would drop them — nothing was changed');
    }
    if ($pre['outcome'] !== 'compatible') {
        mp_fail('REFUSED: ' . $pre['reason'] . ' — nothing was changed; manual review required');
    }

    // Execute the pinned, checksum-verified statements. The ENUM widen rewrites no job rows and is
    // safe to retry; DDL auto-commits in MySQL.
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
