<?php
/**
 * Automated MSP tenant provisioning from 8 West ID.
 *
 * This is a deliberately separate, default-off service channel. It never consults the browser
 * Stage-B admission switch and never derives ownership from a session. The signed request carries
 * an exact stable slug, display name, and producer correlation id; the receipt table makes that
 * contract durable across lost responses and concurrent retries.
 */
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';

const MP_TENANT_PROVISION_PATH = '/api/svc/tenant_provision.php';
const MP_TENANT_PROVISION_MAX_BODY = 4096;

class TenantProvisionInvalid extends InvalidArgumentException {}
class TenantProvisionConflict extends RuntimeException {}
class TenantProvisionUnavailable extends RuntimeException {}

/** Read no more than the accepted body plus one sentinel byte. */
function mp_tenant_provision_read_body(mixed $stream): string
{
    if (!is_resource($stream)) throw new TenantProvisionInvalid('invalid request');
    $raw = stream_get_contents($stream, MP_TENANT_PROVISION_MAX_BODY + 1);
    if (!is_string($raw) || strlen($raw) > MP_TENANT_PROVISION_MAX_BODY) {
        throw new TenantProvisionInvalid('invalid request');
    }
    return $raw;
}

/** Is the dedicated provisioning channel explicitly and safely configured? PURE. */
function mp_tenant_provisioning_config(mixed $value): ?array
{
    if (!is_array($value) || ($value['enabled'] ?? null) !== true) return null;
    $secret = $value['secret'] ?? null;
    $window = $value['replay_window'] ?? 300;
    if (!is_string($secret) || preg_match('/^[0-9a-fA-F]{64}$/', $secret) !== 1) return null;
    if (!is_int($window) || $window < 30 || $window > 900) return null;
    return ['secret' => $secret, 'replay_window' => $window];
}

/**
 * Authenticate and consume a nonce for one provisioning request.
 *
 * False means a generic authentication refusal. A database failure is distinct so the endpoint can
 * return a bounded 503 instead of misreporting an infrastructure outage as a bad credential.
 */
function mp_tenant_provision_authenticate(
    PDO $pdo,
    array $server,
    string $rawBody,
    int $now,
    array $config
): bool {
    $safe = mp_tenant_provisioning_config($config);
    if ($safe === null) return false;

    $method = (string)($server['REQUEST_METHOD'] ?? '');
    $uri = (string)($server['REQUEST_URI'] ?? '');
    $sent = (string)($server['HTTP_X_MILEPOST_PROVISIONING'] ?? '');
    $ts = (string)($server['HTTP_X_MILEPOST_TIMESTAMP'] ?? '');
    $nonce = (string)($server['HTTP_X_MILEPOST_NONCE'] ?? '');
    $sign = (string)($server['HTTP_X_MILEPOST_SIGN'] ?? '');

    if ($method !== 'POST' || $uri !== MP_TENANT_PROVISION_PATH) return false;
    if (!hash_equals($safe['secret'], $sent)) return false;
    if (preg_match('/^[0-9]{1,10}$/', $ts) !== 1) return false;
    if (abs($now - (int)$ts) > $safe['replay_window']) return false;
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $nonce) !== 1) {
        return false;
    }
    if (preg_match('/^[0-9a-f]{64}$/', $sign) !== 1) return false;

    $base = $method . "\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $rawBody);
    $expected = hash_hmac('sha256', $base, $safe['secret']);
    if (!hash_equals($expected, $sign)) return false;

    try {
        $st = $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)');
        if (!$st instanceof PDOStatement || $st->execute([$nonce]) !== true) {
            throw new TenantProvisionUnavailable('nonce store failed');
        }
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') return false;
        throw new TenantProvisionUnavailable('nonce store unavailable');
    }
    return true;
}

/** Parse and validate the exact three-field producer contract. */
function mp_tenant_provision_request(string $rawBody): array
{
    if ($rawBody === '' || strlen($rawBody) > MP_TENANT_PROVISION_MAX_BODY) {
        throw new TenantProvisionInvalid('invalid request');
    }
    try {
        $in = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new TenantProvisionInvalid('invalid request');
    }
    if (!is_array($in)) throw new TenantProvisionInvalid('invalid request');
    $keys = array_keys($in);
    sort($keys);
    if ($keys !== ['correlation_id', 'name', 'slug']) throw new TenantProvisionInvalid('invalid request');

    $correlation = $in['correlation_id'];
    $slug = $in['slug'];
    $name = $in['name'];
    if (!is_string($correlation) || !is_string($slug) || !is_string($name)) {
        throw new TenantProvisionInvalid('invalid request');
    }
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', $correlation) !== 1) {
        throw new TenantProvisionInvalid('invalid request');
    }
    if (!mp_tenant_slug_valid($slug) || in_array($slug, ['8west', 'internal'], true)) {
        throw new TenantProvisionInvalid('invalid request');
    }
    if ($name === '' || trim($name) !== $name || mb_strlen($name, 'UTF-8') > 128
        || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
        throw new TenantProvisionInvalid('invalid request');
    }

    return ['correlation_id' => $correlation, 'slug' => $slug, 'name' => $name];
}

/** Exact versioned digest used to compare a correlation retry byte-semantically. PURE. */
function mp_tenant_provision_request_hash(string $slug, string $name): string
{
    return hash('sha256', 'v1\n' . strlen($slug) . ':' . $slug . '\n' . strlen($name) . ':' . $name);
}

/** @return array<string,mixed>|null */
function mp_tenant_provision_receipt(PDO $pdo, string $correlation): ?array
{
    $st = $pdo->prepare(
        'SELECT p.correlation_id, p.request_hash, p.tenant_id, p.slug, p.name, '
        . 't.slug AS live_slug, t.status AS live_status '
        . 'FROM tenant_provision_requests p JOIN tenants t ON t.id = p.tenant_id '
        . 'WHERE p.correlation_id = ?'
    );
    if (!$st instanceof PDOStatement || $st->execute([$correlation]) !== true) {
        throw new TenantProvisionUnavailable('receipt lookup failed');
    }
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

/** Classify an existing receipt without exposing internal ids or state details. */
function mp_tenant_provision_existing(array $row, string $hash, string $slug, string $name): array
{
    $exact = hash_equals((string)($row['request_hash'] ?? ''), $hash)
        && hash_equals((string)($row['slug'] ?? ''), $slug)
        && hash_equals((string)($row['name'] ?? ''), $name)
        && hash_equals((string)($row['live_slug'] ?? ''), $slug)
        && (string)($row['live_status'] ?? '') === 'active';
    if (!$exact) throw new TenantProvisionConflict('provision conflict');
    return ['outcome' => 'existing', 'slug' => $slug, 'name' => $name, 'status' => 'active'];
}

function mp_tenant_provision_integrity_conflict(Throwable $e): bool
{
    return $e instanceof PDOException && (string)$e->getCode() === '23000';
}

/**
 * Create or return one exact active tenant.
 *
 * The receipt and admission audit callback execute inside mp_tenant_create_atomic()'s transaction.
 * Unique correlation, tenant and slug indexes serialize concurrent retries; after a duplicate wait,
 * the winning committed receipt is re-read and accepted only when every frozen field still matches.
 *
 * @param callable(int,PDO,string,string,string):void $writeAdmissionAudit
 */
function mp_tenant_provision(
    PDO $pdo,
    string $correlation,
    string $slug,
    string $name,
    callable $writeAdmissionAudit
): array {
    $hash = mp_tenant_provision_request_hash($slug, $name);
    $existing = mp_tenant_provision_receipt($pdo, $correlation);
    if ($existing !== null) return mp_tenant_provision_existing($existing, $hash, $slug, $name);

    try {
        mp_tenant_create_atomic(
            $pdo,
            $slug,
            $name,
            static function (int $tenantId, PDO $transactionPdo) use (
                $correlation, $hash, $slug, $name, $writeAdmissionAudit
            ): void {
                $st = $transactionPdo->prepare(
                    'INSERT INTO tenant_provision_requests '
                    . '(correlation_id, request_hash, tenant_id, slug, name) VALUES (?,?,?,?,?)'
                );
                if (!$st instanceof PDOStatement || $st->execute([$correlation, $hash, $tenantId, $slug, $name]) !== true) {
                    throw new TenantProvisionUnavailable('receipt insert failed');
                }
                $writeAdmissionAudit($tenantId, $transactionPdo, $correlation, $slug, $name);
            }
        );
        return ['outcome' => 'created', 'slug' => $slug, 'name' => $name, 'status' => 'active'];
    } catch (Throwable $e) {
        if (!mp_tenant_provision_integrity_conflict($e)) throw $e;
        $existing = mp_tenant_provision_receipt($pdo, $correlation);
        if ($existing !== null) return mp_tenant_provision_existing($existing, $hash, $slug, $name);
        throw new TenantProvisionConflict('provision conflict');
    }
}
