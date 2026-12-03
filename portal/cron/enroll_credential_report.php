<?php
/** Print credential states for the non-archived computers in each stored tenant. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);

function credential_report_state(array $row, ?array $link, string $secret, bool $activeTenant, int $now, ?string $cutoff): string
{
    $kind = $row['enroll_cred_kind'] ?? null;
    $bound = $row['enroll_cred_auth_hash'] ?? null;
    $auth = $row['auth_token_hash'] ?? null;
    if ($kind === null || !is_string($bound) || !is_string($auth) || !hash_equals($bound, $auth)) return 'not recorded';
    if ($kind === 'key') return 'key';
    if ($link === null) return 'link deleted';
    if ((int)$link['client_id'] !== (int)$row['client_id']) return 'other customer';
    if (!$activeTenant || (int)$link['is_active'] !== 1
        || mp_house_reclaim_client_row_reserved(['tenant_id' => $link['client_tenant_id'] ?? 0,
            'name' => $link['client_name'] ?? '', 'notes' => $link['client_notes'] ?? ''])) return 'link off';
    if (!id_row_is_valid($link, $now)) return 'link expired';
    $token = mp_et_make($secret, (int)$row['enroll_key_id']);
    if ($kind !== 'token' || $token === null || !is_string($row['enroll_cred_fp'])) return 'not recorded';
    if (hash_equals($row['enroll_cred_fp'], mp_ec_fingerprint($token))) return 'current';
    return $cutoff !== null && $row['enroll_cred_at'] !== null && $row['enroll_cred_at'] < $cutoff ? 'needs refresh' : 'refresh held';
}

function credential_report_text(string $value): string
{
    return preg_replace('/[a-f0-9]{32,}/i', '[redacted]', mp_et_redact($value));
}

function credential_report_line(array $fields): void
{
    echo json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
}

function credential_report_count(array &$totals, string $state, string $version): void
{
    $totals['counts'][$state] = ($totals['counts'][$state] ?? 0) + 1;
    if ($state === 'current') $totals['current_versions'][$version] = ($totals['current_versions'][$version] ?? 0) + 1;
}

try {
    require_once __DIR__ . '/../lib/tenancy.php';
    require_once __DIR__ . '/../lib/enroll_credential.php';
    $secret = cfg('app_secret', '');
    if (!id_app_secret_ok($secret)) throw new RuntimeException('No usable secret');
    $d = cfg('db');
    $port = empty($d['port']) ? '' : ';port=' . (int)$d['port'];
    $pdo = new PDO("mysql:host={$d['host']}$port;dbname={$d['name']};charset={$d['charset']}", $d['user'], $d['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
         PDO::ATTR_EMULATE_PREPARES => false]);
    $hasRecord = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='agents' AND COLUMN_NAME IN ('enroll_cred_kind', 'enroll_cred_auth_hash')")->fetchColumn() === 2;
    $now = time();
    $cutoff = mp_ec_cutoff(cfg('enroll_refresh_recorded_before', null), $now);
    credential_report_line(['type' => 'cutoff', 'enroll_refresh_recorded_before' => $cutoff ?? 'none']);
    if (!$hasRecord) credential_report_line(['notice' => 'Credential recording is unavailable before the migration.']);
    $owners = $pdo->query('SELECT id, status FROM tenants ORDER BY id')->fetchAll();
    foreach ($owners as $owner) {
        tenant_scope((int)$owner['id'], static function () use ($pdo, $owner, $secret, $hasRecord, $now, $cutoff): void {
            $tenantId = tenant_require();
            $links = [];
            if ($hasRecord) {
                $q = tenant_query($pdo, 'SELECT k.id, k.client_id, k.is_active, k.expires_at,
                        c.tenant_id AS client_tenant_id, c.name AS client_name, c.notes AS client_notes
                    FROM enrollment_keys k JOIN clients c ON c.id = k.client_id WHERE c.tenant_id = ?', [$tenantId]);
                foreach ($q as $link) $links[(int)$link['id']] = $link;
            }
            $fields = $hasRecord ? ', auth_token_hash, enroll_key_id, enroll_cred_kind, enroll_cred_fp, enroll_cred_auth_hash, enroll_cred_at' : '';
            $q = $pdo->prepare("SELECT id, client_id, hostname, agent_version, last_seen_at $fields
                FROM agents WHERE tenant_id = ? AND is_archived = 0 ORDER BY client_id, id");
            $q->execute([$tenantId]);
            $totals = ['counts' => []];
            $customers = [];
            foreach ($q as $row) {
                $clientId = (int)$row['client_id'];
                $linkId = isset($row['enroll_key_id']) ? (int)$row['enroll_key_id'] : null;
                $state = credential_report_state($row, $links[$linkId] ?? null, $secret, $owner['status'] === 'active', $now, $cutoff);
                $version = credential_report_text((string)$row['agent_version']);
                $customers[$clientId] ??= ['counts' => []];
                credential_report_count($totals, $state, $version);
                credential_report_count($customers[$clientId], $state, $version);
                if ($state !== 'key' && $state !== 'current') {
                    credential_report_line(['type' => 'computer', 'tenant_id' => $tenantId, 'client_id' => $clientId ?: null,
                        'agent_id' => (int)$row['id'], 'hostname' => credential_report_text((string)$row['hostname']),
                        'agent_version' => $version, 'last_seen_at' => $row['last_seen_at'],
                        'setup_link_id' => $state === 'not recorded' ? null : $linkId, 'state' => $state]);
                }
            }
            foreach ($customers as $id => $counts) {
                credential_report_line(['type' => 'customer', 'tenant_id' => $tenantId, 'client_id' => $id ?: null] + $counts);
            }
            credential_report_line(['type' => 'tenant', 'tenant_id' => $tenantId] + $totals);
        });
    }
} catch (Throwable) {
    fwrite(STDERR, "Enrollment credential report unavailable. Check configuration and database access.\n");
    exit(1);
}
