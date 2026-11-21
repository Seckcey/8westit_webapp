<?php
/** Run the real snapshot endpoint against in-memory transactions with injected PDO errors. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

final class SnapshotTestDb extends PDO
{
    public array $lockOrder = [];
    public int $commits = 0;
    public int $historyWrites = 0;
    public array $alertScopes = [];
    public array $alerts = [];

    public function __construct(
        private string $failAt,
        private PDOException $error,
        private int $failAttempts,
        private bool $serverRollback
    ) {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SnapshotTestStatement::class, [$this]]);
        $this->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, status TEXT);
            CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, local_ip TEXT, last_user TEXT,
                last_seen_at TEXT, presence TEXT);
            CREATE TABLE agent_metrics_latest (agent_id INTEGER PRIMARY KEY, cpu INTEGER, mem REAL,
                disk_c REAL, uptime_secs INTEGER, logged_user TEXT, sampled_at TEXT);
            CREATE TABLE agent_metric_samples (agent_id INTEGER, metric_key TEXT, instance TEXT, value INTEGER, sampled_at TEXT);
            CREATE TABLE audit_log (action TEXT, detail TEXT);
            INSERT INTO tenants VALUES (101,'active'),(202,'active');
            INSERT INTO agents (id,tenant_id) VALUES (1,101),(2,202),(3,101),(4,202),(8,101),(10,202)");
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        // Only translate the three MySQL spellings used by this endpoint.
        $query = str_replace(['NOW()', 'INSERT IGNORE INTO'], ['CURRENT_TIMESTAMP', 'INSERT OR IGNORE INTO'], $query);
        if (str_starts_with($query, 'INSERT INTO agent_metrics_latest')) {
            $insert = explode('ON DUPLICATE KEY UPDATE', $query)[0];
            $query = str_replace('INSERT INTO', 'INSERT OR REPLACE INTO', $insert);
        }
        return parent::prepare($query, $options);
    }

    public function beginTransaction(): bool
    {
        $this->lockOrder[] = [];
        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        $this->inject('commit');
        $committed = parent::commit();
        ++$this->commits;
        return $committed;
    }

    public function inject(string $point): void
    {
        if ($point !== $this->failAt || count($this->lockOrder) > $this->failAttempts) return;
        // A swallowed deadlock would now let subsequent statements autocommit, just as in MySQL.
        if ($this->serverRollback) parent::rollBack();
        throw $this->error;
    }
}

final class SnapshotTestStatement extends PDOStatement
{
    protected function __construct(private SnapshotTestDb $db) {}

    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->queryString, 'UPDATE agents')) {
            $this->db->lockOrder[array_key_last($this->db->lockOrder)][] = (int)end($params);
        } elseif (str_starts_with($this->queryString, 'INSERT OR REPLACE INTO agent_metrics_latest') && $params[0] === 3) {
            $this->db->inject('third item');
        } elseif (str_starts_with($this->queryString, 'INSERT OR IGNORE INTO agent_metric_samples')) {
            ++$this->db->historyWrites;
        }
        return parent::execute($params);
    }
}

function db(): SnapshotTestDb { return $GLOBALS['snapshotDb']; }
function enforce_https(): void {}
function require_service(): void {}
function tenant_mode(): string { return 'pool'; }
function read_json_body(): array
{
    $sample = static fn($id, $tenant, $cpu) => ['agent_id' => $id, 'tenant_id' => $tenant, 'online' => true,
        'cpu' => $cpu, 'received_at' => 946684800 + $cpu];
    return ['items' => [$sample('010', 202, 10), null, $sample(2, 202, 22), $sample(4, 101, 44),
        ['agent_id' => 8, 'tenant_id' => 101], ['agent_id' => 0], $sample(3, 101, 33),
        [], $sample(1, 101, 11), ['agent_id' => -1], 'invalid', $sample(10, 202, 99)]];
}
function mp_svc_tenant_gate(?array $row, mixed $claim, string $mode, ?string $status): array
{
    return $row && $row['tenant_id'] === $claim && $status === 'active'
        ? ['ok' => true, 'tenant_id' => $claim] : ['ok' => false, 'reason' => 'tenant_mismatch'];
}
function audit($user, $agent, string $action, string $detail): void
{
    if (db()->inTransaction() || db()->commits !== 1) throw new LogicException('Audit before successful commit');
    db()->prepare('INSERT INTO audit_log VALUES (?,?)')->execute([$action, $detail]);
}
function alerts_enabled(): bool { return true; }
function tenant_scope(int $tenant, callable $callback): void { db()->alertScopes[] = $tenant; $callback(); }
function alerts_evaluate(PDO $pdo, int $agent, array $values, string $sampledAt): void { db()->alerts[] = $agent; }

final class SnapshotTestResponse extends RuntimeException
{
    public function __construct(public array $body, int $status) { parent::__construct('Snapshot response', $status); }
}
function json_out(array $body): never { throw new SnapshotTestResponse($body, 200); }
function json_err(string $message, int $status): never { throw new SnapshotTestResponse(['ok' => false, 'error' => $message], $status); }

function snapshot_error(string $state, int $driver): PDOException
{
    $error = new PDOException('Injected database error');
    $error->errorInfo = [$state, $driver, 'Injected database error'];
    return $error;
}

function snapshot_case(string $name, string $point, PDOException $error, array $orders, string $outcome = 'success',
    int $failAttempts = 1, bool $serverRollback = true): void
{
    global $endpoint, $snapshotDb, $checks;
    $snapshotDb = new SnapshotTestDb($point, $error, $failAttempts, $serverRollback);
    $expect = static function ($actual, $expected, string $what) use ($name, &$checks): void {
        if ($actual !== $expected) throw new RuntimeException("$name / $what: " . var_export($actual, true));
        ++$checks;
    };
    try {
        require $endpoint;
        throw new LogicException('Endpoint returned without a response');
    } catch (SnapshotTestResponse $response) {
        $failed = $outcome === 'failure';
        $skip = $outcome === 'skip';
        $expect($response->getCode(), $failed ? 500 : 200, 'HTTP status');
        $expect($response->body, $failed ? ['ok' => false, 'error' => 'Snapshot failed'] :
            ['ok' => true, 'updated' => $skip ? 5 : 6, 'skipped' => $skip ? 2 : 1, 'history' => $skip ? 4 : 5], 'JSON');
    }
    $expect($snapshotDb->lockOrder, $orders, 'write order per attempt');
    $expect($snapshotDb->inTransaction(), false, 'transaction closed');
    $expect($snapshotDb->commits, $failed ? 0 : 1, 'commits');
    $expect($snapshotDb->query('SELECT id,presence FROM agents WHERE presence IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),
        $failed ? [] : [1 => 'online', 2 => 'online', 3 => 'online', 8 => 'offline', 10 => 'online'], 'durable presence');
    $latest = [1 => 11, 2 => 22, 3 => 33, 10 => 99];
    if ($skip) unset($latest[3]);
    $expect($snapshotDb->query('SELECT agent_id,cpu FROM agent_metrics_latest ORDER BY agent_id')->fetchAll(PDO::FETCH_KEY_PAIR),
        $failed ? [] : $latest, 'durable latest metrics and last duplicate wins');
    $expect($snapshotDb->query('SELECT action,detail FROM audit_log')->fetchAll(PDO::FETCH_NUM),
        $failed ? [] : [['svc_tenant_deny', 'endpoint=metrics_snapshot tenant_mismatch=1']], 'denial audit');
    $expect($snapshotDb->historyWrites, $failed ? 0 : 1, 'history writes');
    $history = $skip ? [11,22,10,99] : [11,22,33,10,99];
    $expect($snapshotDb->query('SELECT value FROM agent_metric_samples ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN),
        $failed ? [] : $history, 'history samples');
    $expect($snapshotDb->alerts, $failed ? [] : array_keys($latest), 'alert evaluations');
    $expect($snapshotDb->alertScopes, $failed ? [] : ($skip ? [101,202,202] : [101,202,101,202]), 'alert tenant scopes');
    echo "ok  $name\n";
}

$root = sys_get_temp_dir() . '/mp-metrics-batch-' . bin2hex(random_bytes(8));
$endpoint = $root . '/public/api/svc/metrics_snapshot.php';
$libraries = ['svc_auth.php', 'alerts.php', 'tenancy.php'];
$checks = 0;
try {
    mkdir(dirname($endpoint), 0700, true);
    mkdir($root . '/lib', 0700);
    copy(__DIR__ . '/../public/api/svc/metrics_snapshot.php', $endpoint);
    foreach ($libraries as $name) file_put_contents($root . '/lib/' . $name, "<?php\n");
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $full = [1,2,3,8,10,10];
    $third = [1,2,3];
    $deadlock = snapshot_error('HY000', 1213);
    $state = snapshot_error('40001', 0);
    snapshot_case('native 1213 on third item', 'third item', $deadlock, [$third, $full]);
    snapshot_case('SQLSTATE 40001 on third item', 'third item', $state, [$third, $full], serverRollback: false);
    snapshot_case('40001 in commit exception code', 'commit', new PDOException('Serialization failure', 40001),
        [$full, $full], serverRollback: false);
    snapshot_case('two native commit deadlocks then success', 'commit', $deadlock, [$full, $full, $full], failAttempts: 2);
    snapshot_case('three item deadlocks', 'third item', $deadlock, [$third, $third, $third], 'failure', 3);
    snapshot_case('three commit failures', 'commit', $state, [$full, $full, $full], 'failure', 3, false);
    snapshot_case('default 1205 skips one upsert', 'third item', snapshot_error('HY000', 1205), [$full], 'skip', serverRollback: false);
    snapshot_case('foreign key error skips one upsert', 'third item', snapshot_error('23000', 1452), [$full], 'skip', serverRollback: false);
    snapshot_case('unclassified commit failure', 'commit', snapshot_error('HY000', 2013), [$full], 'failure', serverRollback: false);
    echo "$checks assertions passed\n";
} finally {
    foreach ($libraries as $name) unlink($root . '/lib/' . $name);
    unlink($endpoint);
    rmdir(dirname($endpoint)); rmdir($root . '/public/api'); rmdir($root . '/public');
    rmdir($root . '/lib'); rmdir($root);
}
