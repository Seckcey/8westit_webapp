<?php
/** Real-MySQL proof for the dark Script Community transactional adapter. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $allowDrop !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/iD', $base) !== 1) {
    fwrite(STDERR, "Script Community runtime DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_community_runtime';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived Script Community runtime schema is unsafe\n");
    exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;
$admin = null;
$fixtureRoot = '';
$GLOBALS['mpCommunityRuntimeUser'] = null;

function community_runtime_check(string $name, bool $ok, string $detail = ''): void
{
    global $passes, $fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name" . ($detail === '' ? '' : ': ' . $detail) . "\n"; }
}

/** Keep CI failure evidence bounded and exclude synthetic script bodies from the log. */
function community_runtime_result_detail(array $result, array $evidence = []): string
{
    foreach (['local', 'target'] as $section) {
        if (isset($result[$section]) && is_array($result[$section])) {
            unset($result[$section]['body']);
        }
    }
    $encoded = json_encode(
        ['result' => $result, 'evidence' => $evidence],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    return is_string($encoded) ? $encoded : 'diagnostic_unavailable';
}

/** current_user() seam used by browse/detail; the adapter still rechecks this identity on its PDO. */
function current_user(): ?array
{
    $user = $GLOBALS['mpCommunityRuntimeUser'] ?? null;
    return is_array($user) ? $user : null;
}

function community_runtime_scope(int $tenantId, int $actorId, callable $operation): array
{
    $GLOBALS['mpCommunityRuntimeUser'] = ['id' => $actorId, 'tenant_id' => $tenantId];
    try { return tenant_scope($tenantId, $operation); }
    finally { $GLOBALS['mpCommunityRuntimeUser'] = null; }
}

/** @return list<array<string,mixed>> */
function community_runtime_audits(PDO $pdo, string $action): array
{
    $statement = $pdo->prepare(
        'SELECT tenant_id, user_id, agent_id, action, detail FROM audit_log WHERE action=? ORDER BY id'
    );
    $statement->execute([$action]);
    return $statement->fetchAll();
}

function community_runtime_remove_tree(string $path): void
{
    if ($path === '' || is_link($path) || !is_dir($path)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink() || $item->isFile()) @unlink($item->getPathname());
        elseif ($item->isDir()) @rmdir($item->getPathname());
    }
    @rmdir($path);
}

/** @return list<string> */
function community_runtime_sql_statements(string $sql): array
{
    $withoutComments = preg_replace('/\/\*.*?\*\//s', '', $sql);
    if (!is_string($withoutComments)) throw new RuntimeException('migration comment stripping failed');
    $result = [];
    foreach (explode(';', $withoutComments) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '') $result[] = $candidate;
    }
    return $result;
}

/**
 * Start two isolated PHP processes at one filesystem barrier and wait a bounded time for both.
 * The worker command carries only fixture paths and non-secret publication evidence; database
 * credentials remain solely in the mode-0600 fixture config already consumed by bootstrap.php.
 *
 * @return list<array<string,mixed>>
 */
function community_runtime_parallel_first_import(
    string $fixtureRoot,
    string $publicationId,
    string $revision
): array {
    $control = $fixtureRoot . '/import-race';
    if (!mkdir($control, 0700, true)) throw new RuntimeException('import-race control unavailable');
    $workerPath = $fixtureRoot . '/community_import_worker.php';
    $workerSource = <<<'WORKER'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 5) exit(2);
$control = (string)$argv[1];
$workerId = (string)$argv[2];
$publicationId = (string)$argv[3];
$revision = (string)$argv[4];
if (preg_match('/^[12]$/D', $workerId) !== 1
    || preg_match('/^[1-9][0-9]{0,19}$/D', $publicationId) !== 1
    || preg_match('/^[0-9a-f]{64}$/D', $revision) !== 1
    || !is_dir($control)) exit(2);

$GLOBALS['mpCommunityRuntimeWorkerUser'] = ['id' => 21, 'tenant_id' => 2];
function current_user(): ?array
{
    return $GLOBALS['mpCommunityRuntimeWorkerUser'] ?? null;
}

$result = ['ok' => false, 'reason' => 'worker_failure'];
$exit = 1;
try {
    require_once __DIR__ . '/portal/lib/script_community_store.php';
    $workerPdo = db();
    $workerPdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $workerIsolation = (string)$workerPdo->query('SELECT @@SESSION.transaction_isolation')->fetchColumn();
    if (strtoupper(str_replace('_', '-', $workerIsolation)) !== 'REPEATABLE-READ') {
        throw new RuntimeException('worker isolation unavailable');
    }
    $ready = $control . '/ready-' . $workerId;
    if (file_put_contents($ready, "ready\n", LOCK_EX) !== 6) {
        throw new RuntimeException('worker readiness unavailable');
    }
    $deadline = microtime(true) + 10.0;
    while (!is_file($control . '/start')) {
        if (microtime(true) >= $deadline) throw new RuntimeException('worker barrier timeout');
        usleep(10000);
    }
    $result = tenant_scope(2, static function () use ($workerPdo, $publicationId, $revision): array {
        return mp_community_import($workerPdo, $publicationId, 21, $revision);
    });
    $exit = !empty($result['ok']) ? 0 : 1;
} catch (Throwable $e) {
    $result = ['ok' => false, 'reason' => 'worker_failure'];
    $exit = 1;
}
$encoded = json_encode($result, JSON_UNESCAPED_SLASHES);
if (!is_string($encoded)
    || file_put_contents($control . '/result-' . $workerId . '.tmp', $encoded, LOCK_EX) !== strlen($encoded)
    || !rename($control . '/result-' . $workerId . '.tmp', $control . '/result-' . $workerId . '.json')) {
    exit(1);
}
exit($exit);
WORKER;
    if (file_put_contents($workerPath, $workerSource, LOCK_EX) !== strlen($workerSource)) {
        throw new RuntimeException('import-race worker unavailable');
    }

    $processes = [];
    try {
        foreach (['1', '2'] as $workerId) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $control . '/stdout-' . $workerId . '.log', 'a'],
                2 => ['file', $control . '/stderr-' . $workerId . '.log', 'a'],
            ];
            $command = [PHP_BINARY, $workerPath, $control, $workerId, $publicationId, $revision];
            $pipes = [];
            $process = proc_open($command, $descriptors, $pipes);
            if (!is_resource($process)) throw new RuntimeException('import-race process unavailable');
            if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
            $processes[$workerId] = $process;
        }

        $readyDeadline = microtime(true) + 8.0;
        while (!(is_file($control . '/ready-1') && is_file($control . '/ready-2'))) {
            foreach ($processes as $process) {
                $status = proc_get_status($process);
                if (!is_array($status) || empty($status['running'])) {
                    throw new RuntimeException('import-race worker exited before barrier');
                }
            }
            if (microtime(true) >= $readyDeadline) {
                throw new RuntimeException('import-race readiness timeout');
            }
            usleep(10000);
        }
        if (file_put_contents($control . '/start', "start\n", LOCK_EX) !== 6) {
            throw new RuntimeException('import-race barrier unavailable');
        }

        $runDeadline = microtime(true) + 15.0;
        do {
            $running = false;
            foreach ($processes as $process) {
                $status = proc_get_status($process);
                if (is_array($status) && !empty($status['running'])) $running = true;
            }
            if (!$running) break;
            if (microtime(true) >= $runDeadline) throw new RuntimeException('import-race runtime timeout');
            usleep(20000);
        } while (true);

        $results = [];
        foreach (['1', '2'] as $workerId) {
            proc_close($processes[$workerId]);
            unset($processes[$workerId]);
            $raw = file_get_contents($control . '/result-' . $workerId . '.json');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) throw new RuntimeException('import-race result unavailable');
            $results[] = $decoded;
        }
        return $results;
    } finally {
        foreach ($processes as $process) {
            if (!is_resource($process)) continue;
            $status = proc_get_status($process);
            if (is_array($status) && !empty($status['running'])) {
                @proc_terminate($process);
                usleep(100000);
                $status = proc_get_status($process);
                if (is_array($status) && !empty($status['running'])) @proc_terminate($process, 9);
            }
            @proc_close($process);
        }
    }
}

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $admin = new PDO($serverDsn, $user, $password, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $schemaDsn = $serverDsn . ';dbname=' . $schema;
    $pdo = new PDO($schemaDsn, $user, $password, $options);
    $other = new PDO($schemaDsn, $user, $password, $options);
    foreach ([$pdo, $other] as $connection) {
        $connection->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
        $connection->exec("SET time_zone='+00:00'");
        $connection->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->exec('SET SESSION innodb_lock_wait_timeout=3');
    }
    $isolationLevels = array_map(
        static fn(PDO $connection): string => strtoupper(str_replace(
            '_', '-', (string)$connection->query('SELECT @@SESSION.transaction_isolation')->fetchColumn()
        )),
        [$pdo, $other]
    );
    community_runtime_check('both primary test connections explicitly use REPEATABLE READ',
        $isolationLevels === ['REPEATABLE-READ', 'REPEATABLE-READ']);

    $pdo->exec("CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL, slug VARCHAR(64) NOT NULL, name VARCHAR(128) NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
        PRIMARY KEY(id), UNIQUE KEY uq_tenants_slug(slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE users (
        id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, username VARCHAR(64) NOT NULL,
        role ENUM('admin','tech') NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY(id), UNIQUE KEY uq_users_tenant_username(tenant_id,username),
        CONSTRAINT fk_users_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE scripts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NULL DEFAULT 1,
        name VARCHAR(160) NOT NULL, description VARCHAR(500) NOT NULL DEFAULT '',
        language ENUM('powershell','cmd') NOT NULL DEFAULT 'powershell',
        platform VARCHAR(40) NOT NULL DEFAULT 'powershell',
        risk_level ENUM('low','medium','high') NULL,
        generated_by_ai TINYINT(1) NOT NULL DEFAULT 0,
        ai_review_status ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none',
        review_required TINYINT(1) NOT NULL DEFAULT 0,
        catalog_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        catalog_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        catalog_imported_at DATETIME NULL DEFAULT NULL,
        body MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
        run_count INT UNSIGNED NOT NULL DEFAULT 0, created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY(id), UNIQUE KEY uq_scripts_tenant_name(tenant_id,name),
        UNIQUE KEY uq_scripts_tenant_catalog_key(tenant_id,catalog_key),
        CONSTRAINT ck_scripts_catalog_provenance CHECK (
          CASE
            WHEN catalog_key IS NULL AND catalog_revision IS NULL AND catalog_imported_at IS NULL THEN 1
            WHEN tenant_id IS NOT NULL AND catalog_key IS NOT NULL AND catalog_revision IS NOT NULL
             AND catalog_imported_at IS NOT NULL AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64
             AND catalog_key NOT REGEXP '[^a-z0-9_]' AND CHAR_LENGTH(catalog_revision)=64
             AND catalog_revision NOT REGEXP '[^0-9a-f]' THEN 1
            ELSE 0 END = 1
        ),
        CONSTRAINT fk_scripts_user FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_scripts_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE automation_approval_decisions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        subject_type ENUM('script','schedule','automation','assistant') NOT NULL,
        subject_id INT UNSIGNED NOT NULL, fingerprint CHAR(64) NOT NULL,
        decision ENUM('approved','rejected') NOT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
        decided_by INT UNSIGNED NULL, decided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(id), KEY idx_aad_subject_fp(subject_type,subject_id,fingerprint,id),
        KEY idx_aad_subject_hist(subject_type,subject_id,id),
        KEY idx_aad_tenant(tenant_id),
        CONSTRAINT fk_aad_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
        CONSTRAINT fk_aad_user FOREIGN KEY(decided_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE audit_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NULL,
        user_id INT UNSIGNED NULL, agent_id INT UNSIGNED NULL, action VARCHAR(64) NOT NULL,
        detail VARCHAR(512) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(id), KEY idx_audit_tenant_created(tenant_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE script_schedules (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        script_id INT UNSIGNED NOT NULL, is_enabled TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE automations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        script_id INT UNSIGNED NOT NULL, is_enabled TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE jobs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id INT UNSIGNED NOT NULL DEFAULT 1,
        payload MEDIUMTEXT NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    $migrationPath = dirname(__DIR__) . '/db/migrations/2026-08-21_script_community_foundation.sql';
    $migration = file_get_contents($migrationPath);
    if (!is_string($migration)) throw new RuntimeException('community migration fixture unavailable');
    foreach (community_runtime_sql_statements($migration) as $statement) $pdo->exec($statement);

    $pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
        (1,'publisher','Publisher','active'),(2,'importer','Importer','active'),
        (3,'suspended','Suspended','suspended'),(4,'other','Other','active')");
    $pdo->exec("INSERT INTO users(id,tenant_id,username,role,is_active) VALUES
        (11,1,'pub-admin','admin',1),(12,1,'pub-tech','tech',1),
        (21,2,'imp-admin','admin',1),(22,2,'imp-tech','tech',1),
        (31,3,'suspended-admin','admin',1),(41,4,'other-admin','admin',1)");

    /* Load the real adapter and dependencies from an isolated copy with a throwaway-only config. */
    $fixtureRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'mp-community-runtime-' . bin2hex(random_bytes(8));
    $libDir = $fixtureRoot . '/portal/lib';
    $configDir = $fixtureRoot . '/portal/config';
    if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
        throw new RuntimeException('runtime library fixture directory unavailable');
    }
    foreach ([
        'bootstrap.php', 'tenancy.php', 'script_catalog.php', 'script_audit.php',
        'script_community.php', 'automation_approval.php', 'script_community_store.php',
    ] as $file) {
        if (!copy(dirname(__DIR__) . '/lib/' . $file, $libDir . '/' . $file)) {
            throw new RuntimeException('runtime library fixture copy failed');
        }
    }
    $config = [
        'db' => ['host' => $host, 'port' => $port, 'name' => $schema,
                 'user' => $user, 'pass' => $password, 'charset' => 'utf8mb4'],
        'tenancy' => ['mode' => 'pool'],
    ];
    $configSource = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($configDir . '/config.php', $configSource, LOCK_EX) !== strlen($configSource)
        || !chmod($configDir . '/config.php', 0600)) {
        throw new RuntimeException('runtime library fixture config unavailable');
    }
    require_once $libDir . '/script_community_store.php';

    $sourceBody = "Write-Output 'community-runtime-sensitive-body'\n";
    $seedSource = $pdo->prepare("INSERT INTO scripts
        (id,tenant_id,name,description,language,platform,risk_level,generated_by_ai,
         ai_review_status,review_required,body,version,run_count,created_by)
        VALUES (101,1,'Publisher repair','Synthetic repair','powershell','powershell','medium',
                0,'none',1,?,1,4,11)");
    $seedSource->execute([$sourceBody]);
    $source = $pdo->query('SELECT * FROM scripts WHERE id=101')->fetch();
    $sourceFingerprint = automation_approval_script_fingerprint($source);
    $approve = $pdo->prepare("INSERT INTO automation_approval_decisions
        (tenant_id,subject_type,subject_id,fingerprint,decision,decided_by)
        VALUES (?,'script',?,?,'approved',?)");
    $approve->execute([1, 101, $sourceFingerprint, 11]);

    $published = community_runtime_scope(1, 11, static function () use ($pdo, $sourceFingerprint): array {
        return mp_community_publish($pdo, 101, 11, $sourceFingerprint);
    });
    community_runtime_check('approved source publishes once', !empty($published['ok'])
        && ($published['reason'] ?? '') === 'published');
    $publication1 = (string)($published['publication_id'] ?? '');
    $revision1 = (string)($published['catalog_revision'] ?? '');
    community_runtime_check('published identity and revision are canonical',
        preg_match('/^[1-9][0-9]*$/D', $publication1) === 1
        && preg_match('/^[0-9a-f]{64}$/D', $revision1) === 1);
    $again = community_runtime_scope(1, 11, static function () use ($other, $sourceFingerprint): array {
        return mp_community_publish($other, 101, 11, $sourceFingerprint);
    });
    $publishAudits = community_runtime_audits($pdo, 'community_script_publish');
    community_runtime_check('a second connection publish retry is idempotent',
        !empty($again['ok']) && ($again['reason'] ?? '') === 'already_published'
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn() === 1
        && count($publishAudits) === 1
        && (int)$publishAudits[0]['tenant_id'] === 1
        && (int)$publishAudits[0]['user_id'] === 11
        && $publishAudits[0]['agent_id'] === null
        && $publishAudits[0]['action'] === 'community_script_publish');

    $auditLeak = (string)$pdo->query('SELECT GROUP_CONCAT(detail SEPARATOR " ") FROM audit_log')->fetchColumn();
    community_runtime_check('audit evidence contains identifiers but no script material',
        !str_contains($auditLeak, 'community-runtime-sensitive-body')
        && !str_contains($auditLeak, 'Publisher repair'));

    $techRefusal = community_runtime_scope(1, 12, static function () use ($pdo, $sourceFingerprint): array {
        return mp_community_publish($pdo, 101, 11, $sourceFingerprint);
    });
    community_runtime_check('tenant tech cannot publish by naming another admin actor',
        empty($techRefusal['ok']) && ($techRefusal['reason'] ?? '') === 'actor_not_admin'
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='community_script_publish'")->fetchColumn() === 1);

    $other->exec("UPDATE users SET role='tech' WHERE tenant_id=1 AND id=11");
    try {
        $revokedAdmin = community_runtime_scope(1, 11, static function () use ($pdo, $sourceFingerprint): array {
            return mp_community_publish($pdo, 101, 11, $sourceFingerprint);
        });
    } finally {
        $other->exec("UPDATE users SET role='admin' WHERE tenant_id=1 AND id=11");
    }
    community_runtime_check('mutation rechecks the matching session actor against the live database role',
        empty($revokedAdmin['ok']) && ($revokedAdmin['reason'] ?? '') === 'actor_not_admin'
        && count(community_runtime_audits($pdo, 'community_script_publish')) === 1);

    /* A second connection commits a source change after the caller captures its fingerprint. */
    $pdo->exec("INSERT INTO scripts
        (id,tenant_id,name,description,language,platform,risk_level,generated_by_ai,
         ai_review_status,review_required,body,version,created_by)
        VALUES (102,1,'Race source','race','powershell','powershell','medium',0,'none',1,
                'Write-Output before',1,11)");
    $raceSource = $pdo->query('SELECT * FROM scripts WHERE id=102')->fetch();
    $raceFingerprint = automation_approval_script_fingerprint($raceSource);
    $approve->execute([1, 102, $raceFingerprint, 11]);
    $other->exec("UPDATE scripts SET body='Write-Output after',version=2 WHERE tenant_id=1 AND id=102");
    $race = community_runtime_scope(1, 11, static function () use ($pdo, $raceFingerprint): array {
        return mp_community_publish($pdo, 102, 11, $raceFingerprint);
    });
    community_runtime_check('locked source rejects a fingerprint captured before a committed change',
        empty($race['ok']) && ($race['reason'] ?? '') === 'stale_source'
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications WHERE source_script_id=102')->fetchColumn() === 0);

    /* A locking authorization read must pierce an older RR snapshot after a committed role revoke. */
    $GLOBALS['mpCommunityRuntimeUser'] = ['id' => 41, 'tenant_id' => 4];
    tenant_bind(4);
    $pdo->beginTransaction();
    try {
        $roleBefore = $pdo->query('SELECT role FROM users WHERE id=41')->fetchColumn();
        $other->exec("UPDATE users SET role='tech' WHERE tenant_id=4 AND id=41");
        $readGate = mp_community_store_read_tenant($pdo, 4);
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        tenant_unbind();
        $GLOBALS['mpCommunityRuntimeUser'] = null;
        $other->exec("UPDATE users SET role='admin' WHERE tenant_id=4 AND id=41");
    }
    community_runtime_check('locking read sees a committed admin revocation despite an older RR snapshot',
        $roleBefore === 'admin' && empty($readGate['ok'])
        && ($readGate['reason'] ?? '') === 'actor_not_admin');

    $browse = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_browse($pdo, null, 10);
    });
    $summary = $browse['items'][0] ?? [];
    community_runtime_check('browse exposes other-tenant summary without body',
        !empty($browse['ok']) && count($browse['items'] ?? []) === 1
        && !array_key_exists('body', $summary)
        && !array_key_exists('published_by', $summary)
        && !array_key_exists('source_script_id', $summary)
        && ($summary['id'] ?? null) === $publication1);
    $detail = community_runtime_scope(2, 21, static function () use ($pdo, $publication1): array {
        return mp_community_detail($pdo, $publication1);
    });
    community_runtime_check('visible detail returns the exact immutable body',
        !empty($detail['ok']) && ($detail['publication']['body'] ?? null) === $sourceBody);
    community_runtime_check('detail omits publisher-private actor and source ids',
        !array_key_exists('published_by', $detail['publication'] ?? [])
        && !array_key_exists('source_script_id', $detail['publication'] ?? []));
    $ownDetail = community_runtime_scope(1, 11, static function () use ($pdo, $publication1): array {
        return mp_community_detail($pdo, $publication1);
    });
    community_runtime_check('publisher cannot consume its own publication through detail',
        empty($ownDetail['ok']) && ($ownDetail['reason'] ?? '') === 'not_visible');
    $suspendedBrowse = community_runtime_scope(3, 31, static function () use ($pdo): array {
        return mp_community_browse($pdo, null, 10);
    });
    community_runtime_check('suspended tenant is refused at browse-time recheck',
        empty($suspendedBrowse['ok']) && ($suspendedBrowse['reason'] ?? '') === 'tenant_inactive');

    $unknownImport = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_import($pdo, '999999999', 21, str_repeat('0', 64));
    });
    $ownImport = community_runtime_scope(1, 11, static function () use ($pdo, $publication1, $revision1): array {
        return mp_community_import($pdo, $publication1, 11, $revision1);
    });
    $foreignWithdraw = community_runtime_scope(2, 21, static function () use ($pdo, $publication1): array {
        return mp_community_withdraw($pdo, $publication1, 21, str_repeat('0', 64), 'Foreign fixture');
    });
    $missingWithdraw = community_runtime_scope(1, 11, static function () use ($pdo): array {
        return mp_community_withdraw($pdo, '999999999', 11, str_repeat('0', 64), 'Missing fixture');
    });
    $other->exec("UPDATE tenants SET status='suspended' WHERE id=1");
    try {
        $inactivePublisherImport = community_runtime_scope(4, 41, static function () use (
            $pdo, $publication1, $revision1
        ): array {
            return mp_community_import($pdo, $publication1, 41, $revision1);
        });
    } finally {
        $other->exec("UPDATE tenants SET status='active' WHERE id=1");
    }
    community_runtime_check('hidden publication identities share one non-enumerating mutation refusal',
        ($unknownImport['reason'] ?? '') === 'not_visible'
        && ($ownImport['reason'] ?? '') === 'not_visible'
        && ($foreignWithdraw['reason'] ?? '') === 'not_visible'
        && ($missingWithdraw['reason'] ?? '') === 'not_visible'
        && ($inactivePublisherImport['reason'] ?? '') === 'not_visible'
        && community_runtime_audits($pdo, 'community_script_import') === []
        && community_runtime_audits($pdo, 'community_script_withdraw') === []);

    $pdo->exec("CREATE TRIGGER community_runtime_import_overlap BEFORE INSERT ON scripts
        FOR EACH ROW SET @community_runtime_import_overlap = IF(
            NEW.tenant_id=2 AND NEW.community_publication_id=$publication1, SLEEP(2), 0
        )");
    try {
        $importRace = community_runtime_parallel_first_import($fixtureRoot, $publication1, $revision1);
    } finally {
        $pdo->exec('DROP TRIGGER community_runtime_import_overlap');
    }
    $raceReasons = array_map(static fn(array $result): string => (string)($result['reason'] ?? ''), $importRace);
    sort($raceReasons, SORT_STRING);
    $importedRows = $pdo->query("SELECT * FROM scripts
        WHERE tenant_id=2 AND community_publication_id=$publication1")->fetchAll();
    $importedRow = count($importedRows) === 1 ? $importedRows[0] : null;
    $publicationSnapshot1 = mp_community_store_read_publication($pdo, $publication1);
    $importAudits = community_runtime_audits($pdo, 'community_script_import');
    $scriptId = is_array($importedRow) ? (int)$importedRow['id'] : 0;
    community_runtime_check('barrier-synchronized first-import writers serialize to one row and one audit',
        $raceReasons === ['already_imported', 'imported']
        && count($importedRows) === 1
        && count($importAudits) === 1
        && (int)$importAudits[0]['tenant_id'] === 2
        && (int)$importAudits[0]['user_id'] === 21
        && $importAudits[0]['agent_id'] === null
        && $importAudits[0]['action'] === 'community_script_import');
    community_runtime_check('the concurrently imported winner is an inert exact private copy',
        is_array($importedRow) && (int)$importedRow['tenant_id'] === 2
        && (int)$importedRow['version'] === 1 && (int)$importedRow['run_count'] === 0
        && (int)$importedRow['generated_by_ai'] === 0 && $importedRow['ai_review_status'] === 'none'
        && is_array($publicationSnapshot1)
        && mp_community_imported_row_matches_snapshot($publicationSnapshot1, $importedRow, 2)
        && (int)$pdo->query('SELECT COUNT(*) FROM script_schedules')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM automations')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn() === 0);

    /* Publish a forward source version, then prove explicit confirmation + CAS + stale approvals. */
    $other->exec("UPDATE scripts SET name='Publisher repair v2',description='Synthetic repair v2',
        body='Write-Output version2',version=2 WHERE tenant_id=1 AND id=101");
    $source2 = $pdo->query('SELECT * FROM scripts WHERE id=101')->fetch();
    $sourceFingerprint2 = automation_approval_script_fingerprint($source2);
    $approve->execute([1, 101, $sourceFingerprint2, 11]);
    $published2 = community_runtime_scope(1, 11, static function () use ($pdo, $sourceFingerprint2): array {
        return mp_community_publish($pdo, 101, 11, $sourceFingerprint2);
    });
    $publication2 = (string)($published2['publication_id'] ?? '');
    $revision2 = (string)($published2['catalog_revision'] ?? '');
    community_runtime_check('forward source version publishes separately', !empty($published2['ok'])
        && $publication2 !== $publication1 && $revision2 !== $revision1);
    $directNewImport = community_runtime_scope(2, 21, static function () use ($pdo, $publication2, $revision2): array {
        return mp_community_import($pdo, $publication2, 21, $revision2);
    });
    community_runtime_check('new revision cannot bypass the confirmed-upgrade path',
        empty($directNewImport['ok']) && ($directNewImport['reason'] ?? '') === 'upgrade_required');

    $upgradeReview = community_runtime_scope(2, 21, static function () use ($pdo, $publication2): array {
        return mp_community_upgrade_review($pdo, $publication2);
    });
    $reviewLocal = $upgradeReview['local'] ?? null;
    $reviewTarget = $upgradeReview['target'] ?? null;
    community_runtime_check('upgrade review resolves the tenant copy from the visible target and returns exact old/new evidence',
        !empty($upgradeReview['ok']) && ($upgradeReview['reason'] ?? '') === 'upgrade_available'
        && ($upgradeReview['action'] ?? '') === 'update'
        && is_array($reviewLocal) && is_array($reviewTarget)
        && (int)$reviewLocal['id'] === $scriptId
        && (string)$reviewLocal['publication_id'] === $publication1
        && (string)$reviewTarget['id'] === $publication2
        && (string)$reviewLocal['body'] === $sourceBody
        && (string)$reviewTarget['body'] === 'Write-Output version2'
        && (string)$reviewLocal['fingerprint'] === automation_approval_script_fingerprint($importedRow)
        && (string)$reviewTarget['catalog_revision'] === $revision2
        && !array_key_exists('published_by', $reviewTarget)
        && !array_key_exists('source_script_id', $reviewTarget),
        community_runtime_result_detail($upgradeReview, [
            'script_id' => $scriptId,
            'publication_1' => $publication1,
            'publication_2' => $publication2,
            'expected_local_fingerprint' => automation_approval_script_fingerprint($importedRow),
            'revision_2' => $revision2,
        ]));
    $alreadyCurrentReview = community_runtime_scope(2, 21, static function () use ($pdo, $publication1): array {
        return mp_community_upgrade_review($pdo, $publication1);
    });
    $noLocalReview = community_runtime_scope(4, 41, static function () use ($pdo, $publication2): array {
        return mp_community_upgrade_review($pdo, $publication2);
    });
    $hiddenReview = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_upgrade_review($pdo, '999999999');
    });
    community_runtime_check('upgrade review separates already-current, missing-local, and hidden-target outcomes',
        !empty($alreadyCurrentReview['ok']) && ($alreadyCurrentReview['reason'] ?? '') === 'up_to_date'
        && ($alreadyCurrentReview['action'] ?? '') === 'none'
        && empty($noLocalReview['ok']) && ($noLocalReview['reason'] ?? '') === 'local_copy_missing'
        && empty($hiddenReview['ok']) && ($hiddenReview['reason'] ?? '') === 'not_visible');
    $pdo->exec("UPDATE scripts SET body='Write-Output locally-edited' WHERE tenant_id=2 AND id=$scriptId");
    $editedReview = community_runtime_scope(2, 21, static function () use ($pdo, $publication2): array {
        return mp_community_upgrade_review($pdo, $publication2);
    });
    $restoreImportedBody = $pdo->prepare('UPDATE scripts SET body=? WHERE tenant_id=? AND id=?');
    $restoreImportedBody->execute([$sourceBody, 2, $scriptId]);
    community_runtime_check('upgrade review refuses an edited private copy before issuing replacement evidence',
        empty($editedReview['ok']) && ($editedReview['reason'] ?? '') === 'stale_local');

    $pdo->exec("UPDATE scripts SET run_count=9 WHERE tenant_id=2 AND id=$scriptId");
    $pdo->exec("INSERT INTO script_schedules(tenant_id,script_id,is_enabled) VALUES (2,$scriptId,0)");
    $localBefore = $pdo->query("SELECT * FROM scripts WHERE id=$scriptId")->fetch();
    $localFingerprint = automation_approval_script_fingerprint($localBefore);
    $approve->execute([2, $scriptId, $localFingerprint, 21]);
    $missingLocalVisible = community_runtime_scope(2, 21, static function () use (
        $pdo, $publication2, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, 999999, $publication2, 21, str_repeat('0', 64), $revision2, true
        );
    });
    $missingUpgrade = community_runtime_scope(2, 21, static function () use (
        $pdo, $scriptId, $localFingerprint
    ): array {
        return mp_community_upgrade(
            $pdo, $scriptId, '999999999', 21, $localFingerprint, str_repeat('0', 64), true
        );
    });
    $missingLocalMissingTarget = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_upgrade(
            $pdo, 999999, '999999999', 21, str_repeat('0', 64), str_repeat('0', 64), true
        );
    });
    $other->exec("UPDATE tenants SET status='suspended' WHERE id=1");
    try {
        $inactivePublisherUpgrade = community_runtime_scope(2, 21, static function () use (
            $pdo, $scriptId, $publication2, $localFingerprint, $revision2
        ): array {
            return mp_community_upgrade(
                $pdo, $scriptId, $publication2, 21, $localFingerprint, $revision2, true
            );
        });
        $missingLocalInactive = community_runtime_scope(2, 21, static function () use (
            $pdo, $publication2, $revision2
        ): array {
            return mp_community_upgrade(
                $pdo, 999999, $publication2, 21, str_repeat('0', 64), $revision2, true
            );
        });
    } finally {
        $other->exec("UPDATE tenants SET status='active' WHERE id=1");
    }
    $missingLocalOwn = community_runtime_scope(1, 11, static function () use (
        $pdo, $publication2, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, 999999, $publication2, 11, str_repeat('0', 64), $revision2, true
        );
    });
    community_runtime_check('visible target is validated before a missing local copy is reported',
        ($missingLocalVisible['reason'] ?? '') === 'local_copy_missing');
    community_runtime_check('upgrade hides missing and inactive publication targets before lineage checks',
        ($missingUpgrade['reason'] ?? '') === 'not_visible'
        && ($missingLocalMissingTarget['reason'] ?? '') === 'not_visible'
        && ($inactivePublisherUpgrade['reason'] ?? '') === 'not_visible'
        && ($missingLocalInactive['reason'] ?? '') === 'not_visible'
        && ($missingLocalOwn['reason'] ?? '') === 'not_visible'
        && community_runtime_audits($pdo, 'community_script_upgrade') === []);
    $unconfirmed = community_runtime_scope(2, 21, static function () use (
        $pdo, $scriptId, $publication2, $localFingerprint, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, $scriptId, $publication2, 21, $localFingerprint, $revision2, false
        );
    });
    community_runtime_check('upgrade requires explicit confirmation and writes nothing before it',
        empty($unconfirmed['ok']) && ($unconfirmed['reason'] ?? '') === 'confirmation_required'
        && (int)$pdo->query("SELECT version FROM scripts WHERE id=$scriptId")->fetchColumn() === 1,
        community_runtime_result_detail($unconfirmed, [
            'stored_version' => (int)$pdo->query("SELECT version FROM scripts WHERE id=$scriptId")->fetchColumn(),
        ]));
    $pdo->exec("INSERT INTO scripts
        (id,tenant_id,name,description,language,platform,risk_level,generated_by_ai,
         ai_review_status,review_required,body,version,created_by)
        VALUES (2002,2,'Publisher repair v2','name collision','powershell','powershell','low',
                0,'none',0,'Write-Output collision',1,21)");
    $nameConflict = community_runtime_scope(2, 21, static function () use (
        $pdo, $scriptId, $publication2, $localFingerprint, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, $scriptId, $publication2, 21, $localFingerprint, $revision2, true
        );
    });
    community_runtime_check('upgrade locks the tenant name range and refuses another script owner',
        empty($nameConflict['ok']) && ($nameConflict['reason'] ?? '') === 'name_conflict'
        && (int)$pdo->query("SELECT version FROM scripts WHERE id=$scriptId")->fetchColumn() === 1
        && community_runtime_audits($pdo, 'community_script_upgrade') === [],
        community_runtime_result_detail($nameConflict, [
            'stored_version' => (int)$pdo->query("SELECT version FROM scripts WHERE id=$scriptId")->fetchColumn(),
            'audit_count' => count(community_runtime_audits($pdo, 'community_script_upgrade')),
        ]));
    $pdo->exec('DELETE FROM scripts WHERE tenant_id=2 AND id=2002');
    $upgraded = community_runtime_scope(2, 21, static function () use (
        $other, $scriptId, $publication2, $localFingerprint, $revision2
    ): array {
        return mp_community_upgrade(
            $other, $scriptId, $publication2, 21, $localFingerprint, $revision2, true
        );
    });
    $localAfter = $pdo->query("SELECT * FROM scripts WHERE id=$scriptId")->fetch();
    $publicationSnapshot2 = mp_community_store_read_publication($pdo, $publication2);
    $upgradeAudits = community_runtime_audits($pdo, 'community_script_upgrade');
    $localDecisions = $pdo->query("SELECT fingerprint,decision FROM automation_approval_decisions
        WHERE tenant_id=2 AND subject_type='script' AND subject_id=$scriptId ORDER BY id")->fetchAll();
    community_runtime_check('confirmed upgrade CAS-updates in place and preserves operational references',
        !empty($upgraded['ok']) && ($upgraded['reason'] ?? '') === 'upgraded'
        && (int)$localAfter['id'] === $scriptId && (int)$localAfter['version'] === 2
        && (int)$localAfter['run_count'] === 9
        && (string)$localAfter['community_publication_id'] === $publication2
        && is_array($publicationSnapshot2)
        && mp_community_imported_row_matches_snapshot($publicationSnapshot2, $localAfter, 2)
        && count($upgradeAudits) === 1
        && (int)$upgradeAudits[0]['tenant_id'] === 2
        && (int)$upgradeAudits[0]['user_id'] === 21
        && $upgradeAudits[0]['agent_id'] === null
        && $upgradeAudits[0]['action'] === 'community_script_upgrade'
        && (int)$pdo->query("SELECT COUNT(*) FROM script_schedules WHERE script_id=$scriptId")->fetchColumn() === 1,
        community_runtime_result_detail($upgraded, [
            'stored_version' => (int)($localAfter['version'] ?? 0),
            'stored_run_count' => (int)($localAfter['run_count'] ?? 0),
            'stored_publication' => (string)($localAfter['community_publication_id'] ?? ''),
            'snapshot_matches' => is_array($publicationSnapshot2)
                && mp_community_imported_row_matches_snapshot($publicationSnapshot2, $localAfter, 2),
            'audit_count' => count($upgradeAudits),
            'schedule_count' => (int)$pdo->query("SELECT COUNT(*) FROM script_schedules WHERE script_id=$scriptId")->fetchColumn(),
        ]));
    community_runtime_check('upgrade makes the prior approval stale without deleting history',
        count($localDecisions) === 1
        && automation_approval_script_state($localAfter, $localDecisions) === MP_APPROVAL_STALE,
        community_runtime_result_detail([], [
            'decision_count' => count($localDecisions),
            'approval_state' => automation_approval_script_state($localAfter, $localDecisions),
        ]));
    $staleUpgrade = community_runtime_scope(2, 21, static function () use (
        $pdo, $scriptId, $publication2, $localFingerprint, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, $scriptId, $publication2, 21, $localFingerprint, $revision2, true
        );
    });
    community_runtime_check('stale local fingerprint cannot replay a completed upgrade',
        empty($staleUpgrade['ok']) && ($staleUpgrade['reason'] ?? '') === 'stale_local',
        community_runtime_result_detail($staleUpgrade));

    $withdrawn = community_runtime_scope(1, 11, static function () use ($pdo, $publication2, $revision2): array {
        return mp_community_withdraw($pdo, $publication2, 11, $revision2, 'Superseded by publisher');
    });
    $withdrawnAgain = community_runtime_scope(1, 11, static function () use ($other, $publication2, $revision2): array {
        return mp_community_withdraw($other, $publication2, 11, $revision2, 'Superseded by publisher');
    });
    $withdrawAudits = community_runtime_audits($pdo, 'community_script_withdraw');
    community_runtime_check('publisher withdrawal is terminal and idempotent across connections',
        !empty($withdrawn['ok']) && ($withdrawn['reason'] ?? '') === 'withdrawn'
        && !empty($withdrawnAgain['ok']) && ($withdrawnAgain['reason'] ?? '') === 'already_withdrawn'
        && (int)$pdo->query("SELECT COUNT(*) FROM script_community_withdrawals WHERE publication_id=$publication2")->fetchColumn() === 1
        && count($withdrawAudits) === 1
        && (int)$withdrawAudits[0]['tenant_id'] === 1
        && (int)$withdrawAudits[0]['user_id'] === 11
        && $withdrawAudits[0]['agent_id'] === null
        && $withdrawAudits[0]['action'] === 'community_script_withdraw');
    $hidden = community_runtime_scope(4, 41, static function () use ($pdo, $publication2): array {
        return mp_community_detail($pdo, $publication2);
    });
    community_runtime_check('withdrawal immediately removes detail visibility',
        empty($hidden['ok']) && ($hidden['reason'] ?? '') === 'not_visible');
    $withdrawnImport = community_runtime_scope(4, 41, static function () use (
        $pdo, $publication2, $revision2
    ): array {
        return mp_community_import($pdo, $publication2, 41, $revision2);
    });
    $localAfterFingerprint = automation_approval_script_fingerprint($localAfter);
    $withdrawnUpgrade = community_runtime_scope(2, 21, static function () use (
        $pdo, $scriptId, $publication2, $localAfterFingerprint, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, $scriptId, $publication2, 21, $localAfterFingerprint, $revision2, true
        );
    });
    $missingLocalWithdrawnUpgrade = community_runtime_scope(2, 21, static function () use (
        $pdo, $publication2, $revision2
    ): array {
        return mp_community_upgrade(
            $pdo, 999999, $publication2, 21, str_repeat('0', 64), $revision2, true
        );
    });
    community_runtime_check('withdrawn import and upgrade targets share the not-visible bucket',
        ($withdrawnImport['reason'] ?? '') === 'not_visible'
        && ($withdrawnUpgrade['reason'] ?? '') === 'not_visible'
        && ($missingLocalWithdrawnUpgrade['reason'] ?? '') === 'not_visible'
        && count(community_runtime_audits($pdo, 'community_script_import')) === 1
        && count(community_runtime_audits($pdo, 'community_script_upgrade')) === 1,
        community_runtime_result_detail([], [
            'withdrawn_import_reason' => (string)($withdrawnImport['reason'] ?? ''),
            'withdrawn_upgrade_reason' => (string)($withdrawnUpgrade['reason'] ?? ''),
            'missing_local_withdrawn_reason' => (string)($missingLocalWithdrawnUpgrade['reason'] ?? ''),
            'import_audit_count' => count(community_runtime_audits($pdo, 'community_script_import')),
            'upgrade_audit_count' => count(community_runtime_audits($pdo, 'community_script_upgrade')),
        ]));

    $suspendedImport = community_runtime_scope(3, 31, static function () use ($pdo, $publication1, $revision1): array {
        return mp_community_import($pdo, $publication1, 31, $revision1);
    });
    community_runtime_check('suspended target cannot import',
        empty($suspendedImport['ok']) && ($suspendedImport['reason'] ?? '') === 'tenant_inactive');

    /* 4A.5 signals remain review evidence; they are not a second hidden publication policy. */
    $pdo->exec('ALTER TABLE script_community_publications AUTO_INCREMENT=9223372036854775808');
    $pdo->exec("INSERT INTO scripts
        (id,tenant_id,name,description,language,platform,risk_level,generated_by_ai,
         ai_review_status,review_required,body,version,created_by)
        VALUES (104,1,'Signal review source','signal review','powershell','powershell','low',
                0,'none',0,'Remove-Item C:\\\\SyntheticFixture -Force',1,11)");
    $signalSource = $pdo->query('SELECT * FROM scripts WHERE id=104')->fetch();
    $signalFingerprint = automation_approval_script_fingerprint($signalSource);
    $approve->execute([1, 104, $signalFingerprint, 11]);
    $signalPublish = community_runtime_scope(1, 11, static function () use ($pdo, $signalFingerprint): array {
        return mp_community_publish($pdo, 104, 11, $signalFingerprint);
    });
    community_runtime_check('low-risk signal is surfaced for review but not automatically rejected',
        !empty($signalPublish['ok']) && ($signalPublish['reason'] ?? '') === 'published'
        && ($signalPublish['publication_id'] ?? null) === '9223372036854775808'
        && in_array('filesystem_destructive', $signalPublish['risk_signals'] ?? [], true));
    $highPublication = (string)($signalPublish['publication_id'] ?? '');
    $page1 = community_runtime_scope(4, 41, static function () use ($pdo): array {
        return mp_community_browse($pdo, null, 1);
    });
    $page2 = community_runtime_scope(4, 41, static function () use ($pdo, $page1): array {
        return mp_community_browse($pdo, $page1['next_before_id'] ?? null, 1);
    });
    community_runtime_check('unsigned-BIGINT keyset pagination is exact and does not drop a partial batch',
        ($page1['items'][0]['id'] ?? null) === $highPublication
        && ($page1['next_before_id'] ?? null) === $highPublication
        && ($page2['items'][0]['id'] ?? null) === $publication1);

    /* Publisher-side Mine is a dark, read-only history model, including terminal withdrawals. */
    $pdo->exec('DELETE FROM scripts WHERE tenant_id=1 AND id=101');
    $mineCountsBefore = [
        'publications' => (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn(),
        'withdrawals' => (int)$pdo->query('SELECT COUNT(*) FROM script_community_withdrawals')->fetchColumn(),
        'scripts' => (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn(),
        'audits' => (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
    ];
    $minePage1 = community_runtime_scope(1, 11, static function () use ($pdo): array {
        return mp_community_mine($pdo, null, 1);
    });
    $minePage2 = community_runtime_scope(1, 11, static function () use ($pdo, $minePage1): array {
        return mp_community_mine($pdo, $minePage1['next_before_id'] ?? null, 1);
    });
    $minePage3 = community_runtime_scope(1, 11, static function () use ($pdo, $minePage2): array {
        return mp_community_mine($pdo, $minePage2['next_before_id'] ?? null, 1);
    });
    $mineMaxCursor = community_runtime_scope(1, 11, static function () use ($pdo): array {
        return mp_community_mine($pdo, '18446744073709551615', 1);
    });
    $mineItems = [
        $minePage1['items'][0] ?? [],
        $minePage2['items'][0] ?? [],
        $minePage3['items'][0] ?? [],
    ];
    community_runtime_check('Mine paginates exact owned BIGINT identities without duplicate or drop',
        array_column($mineItems, 'id') === [$highPublication, $publication2, $publication1]
        && ($minePage1['next_before_id'] ?? null) === $highPublication
        && ($minePage2['next_before_id'] ?? null) === $publication2
        && ($minePage3['next_before_id'] ?? null) === null
        && ($mineMaxCursor['items'][0]['id'] ?? null) === $highPublication);
    community_runtime_check('Mine lists active and withdrawn owned history with a body-free actor-free whitelist',
        ($mineItems[0]['withdrawn'] ?? null) === false
        && ($mineItems[1]['withdrawn'] ?? null) === true
        && ($mineItems[2]['withdrawn'] ?? null) === false
        && is_string($mineItems[1]['withdrawn_at'] ?? null)
        && !array_key_exists('body', $mineItems[0])
        && !array_key_exists('published_by', $mineItems[0])
        && !array_key_exists('withdrawn_by', $mineItems[1])
        && !array_key_exists('withdrawal_reason', $mineItems[1]));

    $importerMine = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_mine($pdo, null, 20);
    });
    community_runtime_check('Mine SQL ownership scope never mistakes imported copies for publications',
        !empty($importerMine['ok']) && ($importerMine['items'] ?? null) === []
        && array_key_exists('next_before_id', $importerMine)
        && $importerMine['next_before_id'] === null);

    $mineActiveDetail = community_runtime_scope(1, 11, static function () use ($pdo, $publication1): array {
        return mp_community_mine_detail($pdo, $publication1);
    });
    $mineWithdrawnDetail = community_runtime_scope(1, 11, static function () use ($pdo, $publication2): array {
        return mp_community_mine_detail($pdo, $publication2);
    });
    community_runtime_check('Mine detail survives private-source edit and deletion with exact frozen material',
        ($mineActiveDetail['publication']['body'] ?? null) === $sourceBody
        && ($mineActiveDetail['publication']['withdrawn'] ?? null) === false
        && ($mineActiveDetail['publication']['withdrawal_reason'] ?? null) === null
        && ($mineWithdrawnDetail['publication']['body'] ?? null) === 'Write-Output version2'
        && ($mineWithdrawnDetail['publication']['withdrawn'] ?? null) === true
        && ($mineWithdrawnDetail['publication']['withdrawal_reason'] ?? null) === 'Superseded by publisher'
        && !array_key_exists('published_by', $mineActiveDetail['publication'] ?? [])
        && !array_key_exists('withdrawn_by', $mineWithdrawnDetail['publication'] ?? []));

    $foreignMineDetail = community_runtime_scope(2, 21, static function () use ($pdo, $publication1): array {
        return mp_community_mine_detail($pdo, $publication1);
    });
    $foreignWithdrawnMineDetail = community_runtime_scope(2, 21, static function () use (
        $pdo, $publication2
    ): array {
        return mp_community_mine_detail($pdo, $publication2);
    });
    $missingMineDetail = community_runtime_scope(2, 21, static function () use ($pdo): array {
        return mp_community_mine_detail($pdo, '999999999');
    });
    community_runtime_check('Mine detail collapses foreign and missing identities to one refusal',
        ($foreignMineDetail['reason'] ?? '') === 'not_visible'
        && ($foreignWithdrawnMineDetail['reason'] ?? '') === 'not_visible'
        && !array_key_exists('publication', $foreignWithdrawnMineDetail)
        && ($missingMineDetail['reason'] ?? '') === 'not_visible');

    $invalidMineCursor = community_runtime_scope(1, 11, static function () use ($pdo): array {
        return mp_community_mine($pdo, 0, 20);
    });
    $invalidMineLimit = community_runtime_scope(1, 11, static function () use ($pdo): array {
        return mp_community_mine($pdo, null, 51);
    });
    $ambientMine = community_runtime_scope(1, 11, static function () use ($pdo): array {
        $pdo->beginTransaction();
        try { return mp_community_mine($pdo, null, 20); }
        finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
    });
    $suspendedMine = community_runtime_scope(3, 31, static function () use ($pdo): array {
        return mp_community_mine($pdo, null, 20);
    });
    community_runtime_check('Mine refuses invalid pagination, ambient transactions, and suspended tenants',
        ($invalidMineCursor['reason'] ?? '') === 'invalid_request'
        && ($invalidMineLimit['reason'] ?? '') === 'invalid_request'
        && ($ambientMine['reason'] ?? '') === 'transaction_active'
        && ($suspendedMine['reason'] ?? '') === 'tenant_inactive');

    $other->exec("UPDATE users SET role='tech' WHERE tenant_id=1 AND id=11");
    try {
        $revokedMine = community_runtime_scope(1, 11, static function () use ($pdo): array {
            return mp_community_mine($pdo, null, 20);
        });
    } finally {
        $other->exec("UPDATE users SET role='admin' WHERE tenant_id=1 AND id=11");
    }
    community_runtime_check('Mine rechecks the current actor role from live database state',
        ($revokedMine['reason'] ?? '') === 'actor_not_admin');

    $highBody = (string)$pdo->query(
        "SELECT body FROM script_community_publications WHERE id=$highPublication"
    )->fetchColumn();
    $tamperPublication = $other->prepare('UPDATE script_community_publications SET body=? WHERE id=?');
    $tamperPublication->execute(['Write-Output tampered-publication', $highPublication]);
    try {
        $corruptMine = community_runtime_scope(1, 11, static function () use ($pdo): array {
            return mp_community_mine($pdo, null, 20);
        });
    } finally {
        $tamperPublication->execute([$highBody, $highPublication]);
    }
    community_runtime_check('Mine fails closed on corrupt owned publication evidence',
        ($corruptMine['reason'] ?? '') === 'storage_unavailable');

    $tamperWithdrawal = $other->prepare(
        'UPDATE script_community_withdrawals SET reason=? WHERE publication_id=?'
    );
    try {
        $tamperWithdrawal->execute([' Superseded by publisher ', $publication2]);
        $corruptMineWithdrawal = community_runtime_scope(1, 11, static function () use (
            $pdo, $publication2
        ): array {
            return mp_community_mine_detail($pdo, $publication2);
        });
    } finally {
        $tamperWithdrawal->execute(['Superseded by publisher', $publication2]);
    }
    community_runtime_check('Mine detail fails closed on corrupt owned withdrawal evidence',
        ($corruptMineWithdrawal['reason'] ?? '') === 'storage_unavailable');

    $originalWithdrawnAt = (string)$pdo->query(
        "SELECT withdrawn_at FROM script_community_withdrawals WHERE publication_id=$publication2"
    )->fetchColumn();
    $tamperWithdrawalTime = $other->prepare(
        'UPDATE script_community_withdrawals SET withdrawn_at=? WHERE publication_id=?'
    );
    try {
        $tamperWithdrawalTime->execute(['1000-01-01 00:00:00', $publication2]);
        $earlyMineWithdrawal = community_runtime_scope(1, 11, static function () use (
            $pdo, $publication2
        ): array {
            return mp_community_mine_detail($pdo, $publication2);
        });
    } finally {
        $tamperWithdrawalTime->execute([$originalWithdrawnAt, $publication2]);
    }
    community_runtime_check('Mine detail rejects withdrawal evidence that predates publication',
        ($earlyMineWithdrawal['reason'] ?? '') === 'storage_unavailable');

    $mineCountsAfter = [
        'publications' => (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn(),
        'withdrawals' => (int)$pdo->query('SELECT COUNT(*) FROM script_community_withdrawals')->fetchColumn(),
        'scripts' => (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn(),
        'audits' => (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
    ];
    community_runtime_check('Mine reads create no state or audit evidence', $mineCountsAfter === $mineCountsBefore);

    /* Audit failure must roll back the protected state write on the same PDO transaction. */
    $pdo->exec("INSERT INTO scripts
        (id,tenant_id,name,description,language,platform,risk_level,generated_by_ai,
         ai_review_status,review_required,body,version,created_by)
        VALUES (3003,1,'Audit rollback source','audit rollback','powershell','powershell','medium',
                0,'none',1,'Write-Output audit',1,11)");
    $source3 = $pdo->query('SELECT * FROM scripts WHERE id=3003')->fetch();
    $sourceFingerprint3 = automation_approval_script_fingerprint($source3);
    $approve->execute([1, 3003, $sourceFingerprint3, 11]);
    $pdo->exec("CREATE TRIGGER community_runtime_audit_refusal BEFORE INSERT ON audit_log
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit refusal'");
    $auditFailure = community_runtime_scope(1, 11, static function () use ($pdo, $sourceFingerprint3): array {
        return mp_community_publish($pdo, 3003, 11, $sourceFingerprint3);
    });
    $pdo->exec('DROP TRIGGER community_runtime_audit_refusal');
    community_runtime_check('audit failure rolls back publication before returning a fixed refusal',
        empty($auditFailure['ok']) && ($auditFailure['reason'] ?? '') === 'storage_unavailable'
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications WHERE source_script_id=3003')->fetchColumn() === 0
        && !str_contains((string)($auditFailure['error'] ?? ''), 'fixture audit refusal'));

    community_runtime_check('all mutation audits stay tenant-attributed',
        (int)$pdo->query('SELECT COUNT(*) FROM audit_log WHERE tenant_id IS NULL')->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM audit_log
             WHERE action LIKE 'community_script_%' AND tenant_id IN (1,2)")->fetchColumn()
            === (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'community_script_%'")->fetchColumn());
} catch (Throwable $e) {
    $fails++;
    echo 'FAIL runtime DB test setup/execution: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    $GLOBALS['mpCommunityRuntimeUser'] = null;
    community_runtime_remove_tree($fixtureRoot);
    if ($admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); }
        catch (Throwable $ignored) {}
    }
}

if ($fails === 0) {
    echo "ALL $passes ASSERTIONS PASSED\n";
    exit(0);
}
echo "$fails FAILED, $passes passed\n";
exit(1);
