<?php
/** Best-effort, application-wide scheduler receipts. Never stores exception text or job payloads. */
declare(strict_types=1);

/** Use a separate connection so a job's transaction cannot roll back its own heartbeat. */
function cron_heartbeat_database(): PDO
{
    global $CONFIG;
    $config = $CONFIG ?? null;
    if (!is_array($config)) {
        $level = ob_get_level();
        ob_start();
        try {
            $config = @include __DIR__ . '/../config/config.php';
            if (ob_get_contents() !== '') throw new RuntimeException('configuration unavailable');
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }
    $d = is_array($config) ? ($config['db'] ?? null) : null;
    if (!is_array($d)) throw new RuntimeException('configuration unavailable');
    $pdo = new PDO(cron_heartbeat_dsn($d), (string)($d['user'] ?? ''), (string)($d['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 2]);
    $pdo->exec("SET time_zone = '+00:00', innodb_lock_wait_timeout = 2, lock_wait_timeout = 2");
    return $pdo;
}

/** Same DSN shape as bootstrap db(): the sample config's blank port means the driver default. */
function cron_heartbeat_dsn(array $d): string
{
    $port = (int)($d['port'] ?? 0);
    return 'mysql:host=' . (string)($d['host'] ?? '') . ($port > 0 ? ';port=' . $port : '')
        . ';dbname=' . (string)($d['name'] ?? '') . ';charset=utf8mb4';
}

final class CronHeartbeat
{
    private ?PDO $pdo = null;
    private bool $finished = false;
    private bool $started = false;
    private string $startedAt;
    private string $host;
    private Closure $connect;
    private Closure $log;

    public function __construct(private string $job, private int $interval, ?callable $connect = null, ?callable $log = null)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $job) || $interval < 1 || $interval > 2147483647) {
            throw new InvalidArgumentException('Invalid heartbeat identity or interval');
        }
        $this->connect = Closure::fromCallable($connect ?? 'cron_heartbeat_database');
        $this->log = Closure::fromCallable($log ?? static function (string $message): void { fwrite(STDERR, $message . "\n"); });
        $this->startedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $this->host = substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', gethostname() ?: 'unknown'), 0, 128);
        $this->started = $this->write('start');
    }

    /** Returns the original exit code so the caller can keep its existing exit behavior. */
    public function finish(int $exitCode = 0, bool $fatal = false): int
    {
        if (!$this->finished) {
            $this->finished = true;
            // A failed start left no receipt of this invocation to finish; skip a second slow/noisy attempt.
            if ($this->started) $this->write('finish', $exitCode === 0 ? 'ok' : 'error', $fatal ? 'fatal_error' : ($exitCode === 0 ? '' : 'exit_nonzero'));
        }
        return $exitCode;
    }

    public function shutdown(?array $error): void
    {
        $fatal = $error !== null && in_array($error['type'] ?? 0,
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        $this->finish($fatal ? 1 : 0, $fatal);
    }

    private function write(string $operation, string $exit = '', string $error = ''): bool
    {
        try {
            $this->pdo ??= ($this->connect)();
            if ($operation === 'start') {
                $st = $this->pdo->prepare('INSERT INTO cron_heartbeats
                    (job_name,expected_interval_s,last_started_at,last_finished_at,last_exit,last_error,host,updated_at)
                    VALUES (?,?,?,NULL,NULL,\'\',?,UTC_TIMESTAMP(6))
                    ON DUPLICATE KEY UPDATE expected_interval_s=VALUES(expected_interval_s),
                        last_started_at=VALUES(last_started_at),last_finished_at=NULL,last_exit=NULL,last_error=\'\',
                        host=VALUES(host),updated_at=UTC_TIMESTAMP(6)');
                $st->execute([$this->job, $this->interval, $this->startedAt, $this->host]);
            } else {
                // An older overlapping invocation must never finish a newer invocation's receipt.
                $st = $this->pdo->prepare('UPDATE cron_heartbeats SET last_finished_at=UTC_TIMESTAMP(6),
                    last_exit=?,last_error=?,updated_at=UTC_TIMESTAMP(6)
                    WHERE job_name=? AND last_started_at=? AND host=?');
                $st->execute([$exit, substr($error, 0, 160), $this->job, $this->startedAt, $this->host]);
            }
            return true;
        } catch (Throwable) {
            // Fixed categories only: PDO messages can contain credentials, SQL or connection details.
            try { ($this->log)('CRON_HEARTBEAT_DB_ERROR job=' . $this->job . ' operation=' . $operation); }
            catch (Throwable) { /* Even a failed stderr write must not break the job. */ }
            return false;
        }
    }
}

function cron_heartbeat_start(string $job, int $expectedInterval, ?callable $connect = null, ?callable $log = null): CronHeartbeat
{
    $heartbeat = new CronHeartbeat($job, $expectedInterval, $connect, $log);
    register_shutdown_function(static function () use ($heartbeat): void { $heartbeat->shutdown(error_get_last()); });
    return $heartbeat;
}

/** The manifest lives in portal/resources, which the normal release archive already ships. */
function cron_heartbeat_manifest(?string $path = null): array
{
    $path ??= __DIR__ . '/../resources/milepost.crontab.manifest';
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) throw new RuntimeException('heartbeat inventory unavailable');
    $jobs = [];
    foreach ($lines as $line) {
        if (str_starts_with(ltrim($line), '#')) continue;
        $parts = explode('|', $line);
        if (count($parts) !== 4 || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $parts[0])
            || !ctype_digit($parts[1]) || (int)$parts[1] < 1 || (int)$parts[1] > 2147483647
            || isset($jobs[$parts[0]]) || trim($parts[2]) === '' || trim($parts[3]) === '') {
            throw new RuntimeException('invalid heartbeat inventory');
        }
        $jobs[$parts[0]] = (int)$parts[1];
    }
    if (!$jobs) throw new RuntimeException('empty heartbeat inventory');
    return $jobs;
}

/** Strict UTC DATETIME parser for the independent checker. */
function cron_heartbeat_timestamp(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $value)) return null;
    $format = str_contains($value, '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
    $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) return null;
    return $date->getTimestamp();
}

/** Missing receipts are unhealthy too; an empty table must never make a dead scheduler look healthy. */
function cron_heartbeat_statuses(array $rows, array $expected, int $now): array
{
    $byJob = [];
    foreach ($rows as $row) {
        $name = $row['job_name'] ?? '';
        if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name)) throw new RuntimeException('invalid heartbeat row');
        $byJob[$name] = $row;
        if (!isset($expected[$name])) $expected[$name] = (int)($row['expected_interval_s'] ?? 0);
    }
    ksort($expected);
    $result = [];
    foreach ($expected as $name => $interval) {
        if ($interval < 1 || $interval > 2147483647) throw new RuntimeException('invalid heartbeat interval');
        $row = $byJob[$name] ?? [];
        $start = cron_heartbeat_timestamp($row['last_started_at'] ?? null);
        $finish = cron_heartbeat_timestamp($row['last_finished_at'] ?? null);
        $last = $start === null ? $finish : ($finish === null ? $start : max($start, $finish));
        $grace = max(600, 2 * $interval);
        $age = $last === null ? null : max(0, $now - $last);
        $state = $last === null ? 'missing' : ($age > $grace ? 'stale'
            : (($row['last_exit'] ?? null) === 'error' ? 'error' : ($finish === null ? 'running' : 'ok')));
        $result[] = ['job' => $name, 'interval_s' => $interval, 'grace_s' => $grace,
            'age_s' => $age, 'state' => $state, 'unhealthy' => in_array($state, ['missing', 'stale', 'error'], true)];
    }
    return $result;
}
