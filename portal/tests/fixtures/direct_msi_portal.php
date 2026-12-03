<?php
/** Synthetic request dependencies for the direct MSI route tests. */
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__)); // The test copies this file to its temporary lib/ directory.

function s5_publication(): string { return $_SERVER['HTTP_X_TEST_PUBLICATION'] ?? 'valid'; }
function s5_event(string $event): void {
    file_put_contents(APP_ROOT.'/events', json_encode($event, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
}
register_shutdown_function(static function (): void {
    if (in_array(realpath(__DIR__.'/windows_package.php'), get_included_files(), true)) s5_event('package include');
    foreach (headers_list() as $header) {
        if (!preg_match('/^Content-Disposition: attachment; filename="Milepost-.*\.msi"$/i', $header)) continue;
        // Run after production shutdown handlers, before PHP automatically closes this request's streams.
        register_shutdown_function(static function (): void {
            foreach (get_resources('stream') as $stream) {
                $uri = stream_get_meta_data($stream)['uri'] ?? '';
                if (basename($uri) === 'agent-template-core.msi') { s5_event('core handle still open'); return; }
            }
            s5_event('core handle closed');
        });
    }
});
function cfg(string $key, mixed $default = null): mixed {
    if ($key === 'desktop_companion') { s5_event('real slot directory'); return ['volatile_directory'=>APP_ROOT.'/missing']; }
    $delivery = ['mode'=>$_SERVER['HTTP_X_TEST_MODE'] ?? 'immutable', 'require_authenticode'=>true,
        'expected_publisher'=>trim(file_get_contents(APP_ROOT.'/publisher')),
        'allowed_thumbprints'=>[trim(file_get_contents(APP_ROOT.'/thumbprint'))]];
    if (s5_publication() !== 'absent') {
        $delivery['core_catalog_sha256'] = match (s5_publication()) {
            'null-pin' => null, 'wrong-pin' => str_repeat('0', 64), default => trim(file_get_contents(APP_ROOT.'/core-pin')),
        };
    }
    $config = ['base_url'=>'https://portal.example.test', 'app_secret'=>str_repeat('s5-test/', 8),
        'installer_delivery'=>$delivery, 'mac_agent'=>['enabled'=>true],
        'linux_agent'=>['enabled'=>true, 'package_version'=>'1.0.0', 'sha256_amd64'=>str_repeat('b',64), 'sha256_arm64'=>str_repeat('c',64)]];
    return $config[$key] ?? $default;
}
function s5_client(): string { return "A\"c\r\n/mé\\<Lab> ".str_repeat('Z', 45); }
function s5_row(int $id): ?array {
    if (!in_array($id, [71,72,73,74,76], true)) return null;
    return ['id'=>$id, 'is_active'=>$id !== 73, 'expires_at'=>$id === 74 ? '2001-01-01 00:00:00' : null,
        'client_id'=>10, 'client_name'=>s5_client(), 'key_value'=>hash('sha256', 'synthetic legacy credential'),
        'label'=>$id === 72 ? 'Customer portal one-time link' : 'Deployment',
        'client_tenant_id'=>8, 'tenant_status'=>'active', 'bundle_rustdesk'=>1, 'use_count'=>0];
}

// The real customer guard checks the table inventory. No grant storage is published in this fixture,
// so a customer-marked key must be refused while an ordinary staff setup link still works.
final class S5Result extends PDOStatement {
    public function __construct(private array $rows = []) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return array_shift($this->rows) ?? false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { return false; }
}
final class S5Database extends PDO {
    public function __construct() {}
    public function getAttribute(int $attribute): mixed { return 'mysql'; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if (!str_contains($query, 'information_schema.tables')) throw new LogicException('Unexpected query');
        s5_event('customer guard');
        return new S5Result();
    }
}
function db(): PDO { return new S5Database(); }
function tenant_resolve_by(string $resolver, int|string $id): ?array {
    if ($resolver === 'enrollment_key') return $id === hash('sha256', 'synthetic legacy credential') ? s5_row(71) : null;
    if ($resolver !== 'enrollment_key_id') throw new LogicException('Unexpected resolver');
    s5_event('resolve');
    return s5_row($id);
}
function mp_enroll_tenant_gate(array $row): array { return ['ok'=>true, 'tenant_id'=>$row['client_tenant_id']]; }
function mp_audit_has_tenant_column(): bool { return true; }
function tenant_scope(int $id, callable $write): void { $GLOBALS['s5_tenant'] = $id; $write(); }
function audit($user, $agent, string $action, string $detail): void {
    s5_event('audit '.($GLOBALS['s5_tenant'] ?? 'legacy').' '.$action.' '.$detail);
}
if (s5_publication() === 'slot-unavailable') {
    require_once __DIR__.'/real-desktop-transient.php';
} else {
    function desktop_transient_directory(): string { s5_event('slot directory'); return APP_ROOT.'/locks'; }
}
function enforce_https(): void {}

// Render a technician reopening the one link they made. The real page applies its own-link rule.
$_SESSION = ['mp_deploy_own'=>['uid'=>4,'id'=>71,'tenant'=>8,'at'=>time()]];
function require_login(): array { return ['id'=>4,'role'=>'technician']; }
function tenant_require(): int { return 8; }
function tenant_prepare(PDO $p, string $sql, ?int $tenant = null): PDOStatement {
    if (str_contains($sql, 'FROM audit_log')) return new S5Result();
    if (!str_contains($sql, 'FROM enrollment_keys k')) throw new LogicException('Unexpected scoped statement');
    $row = s5_row(71);
    if (str_contains($sql, 'k.key_value')) $row['key_value'] = hash('sha256', 'synthetic legacy credential');
    return new S5Result([$row]);
}
function tenant_query(PDO $p, string $sql, array $params): PDOStatement {
    if (!str_contains($sql, 'FROM clients WHERE tenant_id')) throw new LogicException('Unexpected client query');
    return new S5Result([['id'=>10, 'tenant_id'=>8, 'name'=>s5_client(), 'notes'=>'']]);
}
function mp_house_reclaim_client_row_reserved(array $row): bool { return false; }
function mp_onboarding_tutorial_default_state(): array { return []; }
function csrf_token(): string { return 'synthetic-csrf'; }
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function layout_header(...$args): void { echo '<!doctype html><html><body>'; }
function layout_footer(...$args): void { echo '</body></html>'; }
function mp_crumbs(...$args): string { return ''; }
function mp_help_link(...$args): string { return ''; }
