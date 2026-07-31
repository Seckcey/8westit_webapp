<?php
/**
 * Milepost deploy — Phase 6.1c protected migration APPLIER + VERIFIER (server-side, CLI-only).
 *
 * Invoked ONLY by tools/deploy/remote_migrate.sh on the production host. It performs the DB-touching parts
 * of applying the single pinned 6.1c migration (governed host isolation, portal chain: the additive
 * agents.isolated column + the two governed quick-action registry rows seeded DISABLED in tool_actions) and
 * reports a strict, bounded JSON result. It NEVER prints credentials, a connection string, the DB password,
 * raw SQL, or any row data. Database credentials are read in-process from the server's config.php (the same
 * source the portal uses) and never reach a command line, environment variable visible to other users, log,
 * or receipt.
 *
 * There is NO arbitrary-SQL path: `apply` re-verifies the migration payload's executable-section SHA-256
 * against the compiled-in pin before running it, and the executed statements are exactly that verified,
 * pinned artifact (one ALTER TABLE … ADD COLUMN plus one INSERT … ON DUPLICATE KEY UPDATE seed).
 *
 * Like the 4A.8 applier, the tables are EXPECTED to exist (the portal base schema) and may legitimately
 * contain rows — the ALTER is additive and the seed preserves a founder's enable/disable decision (the
 * UPDATE clause deliberately omits is_enabled). The seed-row count is reported for the receipt but is NOT
 * an acceptance criterion by itself: schema_ok requires the isolated column to be exact (type, NOT NULL,
 * default 0, positioned AFTER capabilities_json) AND both seed rows present with their pinned governance
 * fields (job_type, empty payload_tmpl, destructive tier, blast radius 1, approval required). is_enabled,
 * display_name, description, and params_schema are deliberately NOT pinned — they stay operator-editable.
 *
 * Subcommands (all read-only except `apply`):
 *   introspect --portal-root P                      -> JSON schema/seed snapshot (no mutation)
 *   apply      --portal-root P --migration-file F   -> verify pin, run the DDL, re-introspect
 *
 * Exit 0 on success (JSON on stdout). Non-zero + a safe one-line reason on stderr otherwise.
 */

// Compiled-in pins — MUST match tools/deploy/migration_lib.sh and the migration file.
const MP_MIG_ID               = 'phase6_1c_isolation';
const MP_MIG_TABLE            = 'agents';
const MP_MIG_SEED_TABLE       = 'tool_actions';
const MP_MIG_EXEC_SHA256      = '5585979bfd4ede17d0cd29ae6e28cec22f277cb0c4faab71801f2f2afcee260a';
const MP_MIG_FULL_SHA256      = 'bd70da8f6ff2d1ec7e98d6b98d845e4f1f6f47dbb5f3105853bc719e49a48824';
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
 * The exact expected agents.isolated column — additive, measured-state (never derived). Position is pinned
 * relative to capabilities_json (the migration declares AFTER capabilities_json).
 */
function mp_expected_column(): array {
    return ['data_type' => 'tinyint', 'column_type' => 'tinyint(1)', 'nullable' => false, 'default' => '0'];
}

/**
 * The pinned governance fields of the two seeded quick-action registry rows. is_enabled is deliberately
 * ABSENT: the seed inserts the rows disabled, and re-applying must never flip a founder's later toggle —
 * so the verifier never treats an operator's enable/disable as drift.
 */
function mp_expected_seed_rows(): array {
    return [
        'host_isolate' => [
            'job_type' => 'host_isolate', 'payload_tmpl' => '',
            'tier' => 'destructive', 'max_blast_radius' => 1, 'requires_approval' => 1,
        ],
        'host_isolate_lift' => [
            'job_type' => 'host_isolate_lift', 'payload_tmpl' => '',
            'tier' => 'destructive', 'max_blast_radius' => 1, 'requires_approval' => 1,
        ],
    ];
}

/**
 * Compare the expected isolated column to a live introspection row; return human-safe mismatch strings.
 * Deterministic and side-effect free.
 */
function mp_compare_column(array $exp, ?array $act): array {
    if ($act === null) return ['column isolated absent'];
    $m = [];
    if (strcasecmp((string)($act['column_type'] ?? ''), $exp['column_type']) !== 0) {
        $m[] = 'column isolated type mismatch';
    }
    if ((bool)($act['nullable'] ?? true) !== $exp['nullable']) {
        $m[] = 'column isolated nullability mismatch';
    }
    if ((string)($act['default'] ?? '') !== $exp['default']) {
        $m[] = 'column isolated default mismatch';
    }
    return $m;
}

/**
 * Compare the expected seed rows to live ones (id => row or null); return human-safe mismatch strings and
 * the count of rows present AND matching. Deterministic and side-effect free.
 */
function mp_compare_seed_rows(array $exp, array $act): array {
    $m = [];
    $present = 0;
    foreach ($exp as $id => $fields) {
        $row = $act[$id] ?? null;
        if ($row === null) { $m[] = "seed row $id absent"; continue; }
        $ok = true;
        foreach ($fields as $k => $v) {
            if ((string)($row[$k] ?? '') !== (string)$v) { $m[] = "seed row $id field $k mismatch"; $ok = false; }
        }
        if ($ok) $present++;
    }
    return [$m, $present];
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

/** The live agents.isolated column (null when absent), plus its ordinal position vs capabilities_json. */
function mp_actual_column(PDO $pdo, string $schema): array {
    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME IN (\'capabilities_json\', \'isolated\')
          ORDER BY ORDINAL_POSITION'
    );
    $st->execute([$schema, MP_MIG_TABLE]);
    $cols = [];
    foreach ($st->fetchAll() as $c) { $cols[(string)$c['COLUMN_NAME']] = $c; }
    $isolated = null;
    $positionOk = false;
    if (isset($cols['isolated'])) {
        $c = $cols['isolated'];
        $isolated = [
            'data_type'   => strtolower((string)$c['DATA_TYPE']),
            'column_type' => strtolower((string)$c['COLUMN_TYPE']),
            'nullable'    => strcasecmp((string)$c['IS_NULLABLE'], 'YES') === 0,
            'default'     => (string)$c['COLUMN_DEFAULT'],
        ];
        $positionOk = isset($cols['capabilities_json'])
            && (int)$cols['isolated']['ORDINAL_POSITION'] === (int)$cols['capabilities_json']['ORDINAL_POSITION'] + 1;
    }
    return [$isolated, $positionOk, isset($cols['capabilities_json'])];
}

/** The live seed rows (id => pinned governance fields), for the two pinned action ids only. */
function mp_actual_seed_rows(PDO $pdo, string $schema): array {
    $out = [];
    if (!mp_table_exists($pdo, $schema, MP_MIG_SEED_TABLE)) return $out;
    $st = $pdo->prepare(
        'SELECT id, job_type, payload_tmpl, tier, max_blast_radius, requires_approval
           FROM `' . MP_MIG_SEED_TABLE . '` WHERE id IN (\'host_isolate\', \'host_isolate_lift\')'
    );
    $st->execute();
    foreach ($st->fetchAll() as $r) {
        $out[(string)$r['id']] = [
            'job_type'          => (string)$r['job_type'],
            'payload_tmpl'      => (string)$r['payload_tmpl'],
            'tier'              => (string)$r['tier'],
            'max_blast_radius'  => (int)$r['max_blast_radius'],
            'requires_approval' => (int)$r['requires_approval'],
        ];
    }
    return $out;
}

/**
 * The read-only snapshot. table_exists is the ALTERed agents table; column_exists tracks agents.isolated
 * (the pre-apply state is table present + column absent). schema_ok means the column is exact (including
 * its position AFTER capabilities_json) AND both seed rows are present with their pinned governance fields.
 * row_count is the number of seed rows present AND matching (0..2) — reported for the receipt, not itself
 * an acceptance criterion.
 */
function mp_snapshot(PDO $pdo, string $schema): array {
    $exists = mp_table_exists($pdo, $schema, MP_MIG_TABLE);
    if (!$exists) {
        return ['table_exists' => false, 'column_exists' => false, 'schema_ok' => false,
                'row_count' => null, 'mismatches' => ['agents table absent']];
    }
    $mismatches = [];
    [$column, $positionOk, $anchorPresent] = mp_actual_column($pdo, $schema);
    $mismatches = array_merge($mismatches, mp_compare_column(mp_expected_column(), $column));
    if ($column !== null) {
        if (!$anchorPresent)  { $mismatches[] = 'capabilities_json anchor column absent'; }
        elseif (!$positionOk) { $mismatches[] = 'column isolated is not positioned after capabilities_json'; }
    }
    if (!mp_table_exists($pdo, $schema, MP_MIG_SEED_TABLE)) {
        $mismatches[] = 'tool_actions table absent';
        $present = 0;
    } else {
        [$seedM, $present] = mp_compare_seed_rows(mp_expected_seed_rows(), mp_actual_seed_rows($pdo, $schema));
        $mismatches = array_merge($mismatches, $seedM);
    }
    return [
        'table_exists'  => true,
        'column_exists' => $column !== null,
        'schema_ok'     => count($mismatches) === 0,
        'row_count'     => $present,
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
if (defined('MP_P61C_APPLIER_PURE_TESTS')) { return; }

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

    // The 6.1c ALTER + seed require the EXISTING portal base tables; refuse cleanly when either is absent.
    if (!mp_table_exists($pdo, $schema, MP_MIG_TABLE)) {
        mp_fail('the agents table is absent — the portal base schema must exist first');
    }
    if (!mp_table_exists($pdo, $schema, MP_MIG_SEED_TABLE)) {
        mp_fail('the tool_actions table is absent — the portal base schema must exist first');
    }

    // Execute the pinned, checksum-verified statements. The ADD COLUMN is additive; the seed's
    // ON DUPLICATE KEY UPDATE omits is_enabled, so a retry can never flip a founder's toggle. DDL
    // auto-commits in MySQL.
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
