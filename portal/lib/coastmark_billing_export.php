<?php
/**
 * Dedicated read-only device-count evidence for Coastmark draft billing.
 *
 * The credential owns both the local tenant scope and permanent suite tenant identity.
 * This channel never shares the real-time, Logbook, provisioning or customer-directory secret.
 * Counts describe current enrollment, including offline computers, not historical monthly usage.
 * No domain writes: authentication consumes only an existing service_nonces replay receipt.
 * The endpoint loads bootstrap/tenancy; keeping this library independent permits disposable DB tests.
 */
declare(strict_types=1);

class CoastmarkBillingInvalid extends RuntimeException {}
class CoastmarkBillingUnavailable extends RuntimeException {}
class CoastmarkBillingNotFound extends RuntimeException {}

const MP_COASTMARK_BILLING_PATH = '/api/svc/coastmark_billing_snapshot.php';
const MP_COASTMARK_BILLING_MAX_BODY = 1024;
const MP_COASTMARK_BILLING_BASIS = 'currently_enrolled_non_archived_agents_v1';

function mp_coastmark_billing_config(mixed $value): ?array
{
    if (!is_array($value) || ($value['enabled'] ?? null) !== true) return null;
    $secret = $value['secret'] ?? null;
    $window = $value['replay_window'] ?? 300;
    $tenant = $value['tenant_id'] ?? null;
    $suiteTenant = $value['suite_tenant_id'] ?? null;
    if (!is_string($secret) || preg_match('/^[0-9a-fA-F]{64}$/D', $secret) !== 1
        || $secret === str_repeat('0', 64)
        || !is_int($window) || $window < 30 || $window > 900
        || !is_int($tenant) || $tenant < 1
        || !is_int($suiteTenant) || $suiteTenant < 1) return null;
    return ['secret' => $secret, 'replay_window' => $window,
        'tenant_id' => $tenant, 'suite_tenant_id' => $suiteTenant];
}

function mp_coastmark_billing_customer_id_valid(mixed $value): bool
{
    return is_string($value)
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
}

function mp_coastmark_billing_read_body(mixed $stream): string
{
    if (!is_resource($stream)) throw new CoastmarkBillingInvalid('invalid request');
    $body = stream_get_contents($stream, MP_COASTMARK_BILLING_MAX_BODY + 1);
    if (!is_string($body) || strlen($body) > MP_COASTMARK_BILLING_MAX_BODY) {
        throw new CoastmarkBillingInvalid('invalid request');
    }
    return $body;
}

/** No dates: this protocol deliberately cannot claim a historical or prorated count. */
function mp_coastmark_billing_request(string $body): array
{
    if ($body === '' || strlen($body) > MP_COASTMARK_BILLING_MAX_BODY) {
        throw new CoastmarkBillingInvalid('invalid request');
    }
    try {
        $request = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new CoastmarkBillingInvalid('invalid request');
    }
    if (!is_array($request) || array_is_list($request) || count($request) !== 2
        || ($request['schema_version'] ?? null) !== 1
        || !mp_coastmark_billing_customer_id_valid($request['customer_id'] ?? null)) {
        throw new CoastmarkBillingInvalid('invalid request');
    }
    return ['schema_version' => 1, 'customer_id' => $request['customer_id']];
}

/** HMAC over exact bytes; an authenticated request consumes a single-use UUIDv4 nonce. */
function mp_coastmark_billing_authenticate(
    PDO $pdo, array $server, string $body, int $now, array $configured
): bool {
    $safe = mp_coastmark_billing_config($configured);
    if ($safe === null) return false;
    $method = $server['REQUEST_METHOD'] ?? null;
    $uri = $server['REQUEST_URI'] ?? null;
    $sent = $server['HTTP_X_MILEPOST_COASTMARK'] ?? null;
    $ts = $server['HTTP_X_MILEPOST_TIMESTAMP'] ?? null;
    $nonce = $server['HTTP_X_MILEPOST_NONCE'] ?? null;
    $sign = $server['HTTP_X_MILEPOST_SIGN'] ?? null;
    if ($method !== 'POST' || $uri !== MP_COASTMARK_BILLING_PATH
        || !is_string($sent) || !hash_equals($safe['secret'], $sent)
        || !is_string($ts) || preg_match('/^[0-9]{1,10}$/D', $ts) !== 1
        || abs($now - (int)$ts) > $safe['replay_window']
        || !mp_coastmark_billing_customer_id_valid($nonce)
        || !is_string($sign) || preg_match('/^[0-9a-f]{64}$/D', $sign) !== 1) return false;
    $base = $method . "\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    if (!hash_equals(hash_hmac('sha256', $base, $safe['secret']), $sign)) return false;
    try {
        $statement = $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)');
        if (!$statement instanceof PDOStatement || $statement->execute([$nonce]) !== true) {
            throw new CoastmarkBillingUnavailable('nonce store unavailable');
        }
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') return false;
        throw new CoastmarkBillingUnavailable('nonce store unavailable');
    }
    return true;
}

/**
 * One statement reads customer, active tenant, count and UTC observation time consistently.
 * Both sides of agent/client ownership carry the credential-bound tenant predicate.
 * Current reclaim holdings are refused; retained historical reclamation lineage is not exclusion.
 */
function mp_coastmark_billing_fetch(PDO $pdo, int $tenantId, string $customerId): array
{
    if ($tenantId < 1 || !mp_coastmark_billing_customer_id_valid($customerId)) {
        throw new CoastmarkBillingInvalid('invalid request');
    }
    $statement = tenant_prepare(
        $pdo,
        "SELECT c.tenant_id, c.name, c.suite_customer_id, t.slug,
                CURRENT_TIMESTAMP AS observed_at,
                (SELECT COUNT(*) FROM agents a
                  WHERE a.tenant_id = :agent_tenant AND a.client_id = c.id
                    AND a.is_archived = 0) AS device_count
           FROM clients c
           JOIN tenants t ON t.id = c.tenant_id AND t.status = 'active'
          WHERE c.tenant_id = :tenant AND c.suite_customer_id = :customer
          LIMIT 2",
        $tenantId
    );
    if (!$statement instanceof PDOStatement || $statement->execute([
        ':agent_tenant' => $tenantId, ':tenant' => $tenantId, ':customer' => $customerId,
    ]) !== true) throw new CoastmarkBillingUnavailable('snapshot unavailable');
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) throw new CoastmarkBillingNotFound('customer not found');
    if (count($rows) !== 1) throw new CoastmarkBillingUnavailable('customer identity inconsistent');
    $row = $rows[0];
    if ((int)$row['tenant_id'] !== $tenantId
        || !is_string($row['suite_customer_id'])
        || !hash_equals($customerId, $row['suite_customer_id'])
        || mp_house_reclaim_client_row_reserved($row)) {
        throw new CoastmarkBillingNotFound('customer not found');
    }
    return ['customer_id' => $customerId, 'tenant_slug' => $row['slug'],
        'observed_at' => $row['observed_at'], 'device_count' => $row['device_count']];
}

/** Narrow response allowlist; malformed count/date evidence never becomes a zero or current time. */
function mp_coastmark_billing_response(array $snapshot, int $suiteTenantId): array
{
    $customer = $snapshot['customer_id'] ?? null;
    $slug = $snapshot['tenant_slug'] ?? null;
    $count = $snapshot['device_count'] ?? null;
    $observed = $snapshot['observed_at'] ?? null;
    if ($suiteTenantId < 1 || !mp_coastmark_billing_customer_id_valid($customer)
        || !is_string($slug) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $slug) !== 1
        || (!is_int($count) && !is_string($count))
        || preg_match('/^(0|[1-9][0-9]*)$/D', (string)$count) !== 1
        || filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        || !is_string($observed)) {
        throw new CoastmarkBillingUnavailable('invalid snapshot');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $observed, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s') !== $observed) {
        throw new CoastmarkBillingUnavailable('invalid snapshot');
    }
    return ['ok' => true, 'schema_version' => 1, 'suite_tenant_id' => $suiteTenantId,
        'tenant_slug' => $slug, 'customer_id' => $customer,
        'observed_at' => $date->format('Y-m-d\TH:i:s\Z'),
        'count_basis' => MP_COASTMARK_BILLING_BASIS, 'device_count' => (int)$count];
}

/** Pool-only evidence must never fall back to an unattributed legacy audit row. */
function mp_coastmark_billing_audit(PDO $pdo, int $tenantId, array $response, string $ip): void
{
    mp_audit_write($pdo, $tenantId, null, null, 'coastmark_billing_snapshot',
        'customer=' . $response['customer_id'] . ' devices=' . $response['device_count']
        . ' observed_at=' . $response['observed_at'], $ip, true);
}
