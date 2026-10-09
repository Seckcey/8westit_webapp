<?php
/** CLI-only synthetic dependencies for the unmodified public export scripts. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
function enforce_https(): void {}
function current_user(): ?array { return ($GLOBALS['fixture']['deny'] ?? false) ? null : ['id' => 7]; }
function require_admin(): array
{
    if (!current_user()) { echo 'AUTH_DENIED'; exit; }
    return current_user();
}
function json_err(string $message, int $status): never { echo 'AUTH_DENIED'; exit; }
function tenant_require(): int { return 17; }
function cfg(string $key, mixed $default = null): mixed
{
    return $key === 'compliance' ? ['enabled' => !($GLOBALS['fixture']['disabled'] ?? false)] : $default;
}
function client_dashboard_positive_id(mixed $id): ?int { return $id === '3' ? 3 : null; }
function client_dashboard_find_client(PDO $pdo, int $id): ?array
{
    return ['id' => $id, 'name' => $GLOBALS['fixture']['text']];
}
function patch_compliance_report(): array
{
    if ($GLOBALS['fixture']['empty'] ?? false) return [];
    $counts = ['devices' => 4, 'reporting' => 3, 'compliant' => 2, 'avg_compliance' => 66.7,
        'pending' => 1, 'critical' => 0, 'reboots' => 1, 'app_updates' => 2];
    $site = $counts + ['site' => $GLOBALS['fixture']['text']];
    return [$counts + ['name' => $GLOBALS['fixture']['text'], 'sites' => [$site]]];
}
final class CsvFixtureStatement extends PDOStatement
{
    public function __construct(private string $sql) {}
    public function execute(?array $params = null): bool
    {
        if (str_contains($this->sql, 'SELECT id, user_id, agent_id')) {
            if (!str_contains($this->sql, 'tenant_id = ?') ||
                !str_contains($this->sql, 'LIMIT ' . MP_AUDIT_EXPORT_LIMIT) ||
                array_slice($params, 1) !== [17, 'login', 7, 9]) {
                // The script catches read failures, so also report fixture contract errors on stderr.
                fwrite(STDERR, 'Audit filter/tenant/cap contract changed');
                exit(1);
            }
        }
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $f = $GLOBALS['fixture'];
        if ($f['unavailable'] ?? false) throw new RuntimeException('Synthetic reader unavailable');
        if ($f['empty'] ?? false) return [];
        $text = $f['text'];
        if (str_contains($this->sql, 'FROM users')) return [['id' => 7, 'username' => $text]];
        if (str_contains($this->sql, 'SELECT id, user_id, agent_id')) {
            $row = ['id' => 1, 'user_id' => 7, 'agent_id' => 9, 'action' => $text,
                'detail' => $text, 'ip' => $text, 'created_at' => '2026-10-09 01:02:03'];
            return array_fill(0, ($f['capped'] ?? false) ? MP_AUDIT_EXPORT_LIMIT : 1, $row);
        }
        if (str_contains($this->sql, 'FROM agents')) {
            return [['id' => 9, 'hostname' => $text, 'display_name' => $text,
                'agent_version' => '1.26.13', 'capabilities_json' => '[]']];
        }
        return [];
    }
}
final class CsvFixtureDb extends PDO
{
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new CsvFixtureStatement($query); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new CsvFixtureStatement($query);
    }
}
function db(): PDO { return new CsvFixtureDb(); }
function tenant_query(PDO $pdo, string $sql, array $bind): PDOStatement
{
    $st = $pdo->prepare($sql);
    $st->execute($bind);
    return $st;
}

$_GET = ['id' => '3', 'framework' => ($fixture['unsourced'] ?? false) ? 'pci' : 'hipaa',
    'range' => '90', 'days' => '30', 'action' => 'login', 'user_id' => '7', 'agent_id' => '9'];
