<?php
/** Exact Milepost grant verification for ID-owned technician invitations. */
declare(strict_types=1);

require_once __DIR__ . '/suite_customer_metadata.php';
require_once __DIR__ . '/suite_revocation.php';

const MP_EIA_CONTRACT = 'id-employee-invitation-authority-v1';
const MP_EIA_PATH = '/api/svc/employee_invitation_authority.php';
const MP_EIA_MAX_BODY = 2048;

final class MpEmployeeInvitationAuthorityRefused extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('Employee invitation authority refused');
    }
}

function mp_eia_key(mixed $config): string
{
    $hex = is_array($config) ? ($config['hmac_secret'] ?? null) : null;
    if (!is_array($config) || ($config['enabled'] ?? null) !== true || !is_string($hex)
        || preg_match('/\A[a-f0-9]{64}\z/', $hex) !== 1 || $hex === str_repeat('0', 64)) {
        throw new MpEmployeeInvitationAuthorityRefused(503);
    }
    return hex2bin($hex);
}

/** Authenticate the exact raw request before any database access. */
function mp_eia_request(string $key, string $body, array $server, int $now): array
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') throw new MpEmployeeInvitationAuthorityRefused(405);
    $https = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off')
        || ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    if (!$https || ($server['REQUEST_URI'] ?? '') !== MP_EIA_PATH) {
        throw new MpEmployeeInvitationAuthorityRefused(400);
    }
    if (strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        throw new MpEmployeeInvitationAuthorityRefused(415);
    }
    if (strlen($body) > MP_EIA_MAX_BODY) throw new MpEmployeeInvitationAuthorityRefused(413);

    $timestamp = $server['HTTP_X_8W_TIMESTAMP'] ?? null;
    $nonce = $server['HTTP_X_8W_NONCE'] ?? null;
    $signature = $server['HTTP_X_8W_SIGNATURE'] ?? null;
    $digest = hash('sha256', $body);
    if (!is_string($timestamp) || preg_match('/\A[1-9][0-9]{9}\z/', $timestamp) !== 1 || abs($now - (int)$timestamp) > 60
        || !is_string($nonce) || preg_match('/\A[a-f0-9]{32}\z/', $nonce) !== 1
        || !is_string($signature) || preg_match('/\A[a-f0-9]{64}\z/', $signature) !== 1
        || !hash_equals(hash_hmac('sha256', implode("\n", [MP_EIA_CONTRACT, 'POST', MP_EIA_PATH, $timestamp, $nonce, $digest]), $key), $signature)) {
        throw new MpEmployeeInvitationAuthorityRefused(401);
    }

    try { $request = mp_customer_metadata_decode($body); }
    catch (MpCustomerMetadataException) { throw new MpEmployeeInvitationAuthorityRefused(400); }
    if (!mp_customer_metadata_keys($request, ['contract', 'subject', 'session_version', 'provider_suite_tenant_id',
        'customer_id', 'identity_tenant_slug', 'access_reference', 'access_generation'])
        || $request['contract'] !== MP_EIA_CONTRACT
        || !is_string($request['subject']) || preg_match('/\At([1-9][0-9]{0,9})u([1-9][0-9]{0,9})\z/', $request['subject'], $subject) !== 1
        || (int)$subject[1] > 4294967295 || (int)$subject[2] > 4294967295
        || !suite_session_version_valid($request['session_version'])
        || !is_int($request['provider_suite_tenant_id']) || $request['provider_suite_tenant_id'] < 1 || $request['provider_suite_tenant_id'] > 4294967295
        || !is_string($request['customer_id']) || !mp_managed_customer_uuidv4_valid($request['customer_id'])
        || !is_string($request['identity_tenant_slug']) || !mp_managed_customer_identity_v2_slug_valid($request['identity_tenant_slug'])
        || !is_string($request['access_reference']) || preg_match('/\A[a-f0-9]{32}\z/', $request['access_reference']) !== 1
        || !is_int($request['access_generation']) || $request['access_generation'] < 1 || $request['access_generation'] > 2147483647) {
        throw new MpEmployeeInvitationAuthorityRefused(400);
    }
    return [$request, $nonce, $digest];
}

/** Return the first version of the current active spell from the complete paired history. */
function mp_eia_lifecycle_epoch(PDO $pdo, array $provider, array $binding): int
{
    $tenantId = $provider['tenant_id'];
    $customerId = $binding['suite_customer_id'];
    try { $projection = mp_customer_metadata_projection($pdo, $provider, $customerId); }
    catch (MpCustomerMetadataException) { throw new MpEmployeeInvitationAuthorityRefused(503); }
    $mirrors = tenant_query($pdo, 'SELECT * FROM managed_customer_identity_outbox WHERE tenant_id=? AND suite_customer_id=?
        ORDER BY source_version LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1), [$tenantId, $customerId], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    $events = $projection['events'];
    if ($projection['current'] === null || count($events) !== count($mirrors)) {
        throw new MpEmployeeInvitationAuthorityRefused(503);
    }

    $epoch = 1;
    $previous = $events[0];
    foreach ($events as $index => $event) {
        $mirror = $mirrors[$index];
        $restored = $event['status'] === 'active' && $previous['status'] === 'inactive';
        $payload = mp_managed_customer_identity_payload_from_v1($event, $binding['identity_tenant_slug'],
            $binding['weekly_report_email'], $binding['owner_invite_email']);
        if ($mirror['suite_customer_id'] !== $customerId || $mirror['event_id'] !== $event['event_id']
            || (int)$mirror['source_version'] !== $event['source_version']
            || $mirror['status'] !== $event['status'] || strcmp($event['occurred_at'], $previous['occurred_at']) < 0
            || !mp_managed_customer_identity_binding_matches($binding, $payload)
            || !hash_equals(mp_managed_customer_identity_payload_json($payload), $mirror['payload_json'])
            || (isset($payload['admission']) && ($mirror['admission'] ?? null) !== $payload['admission'])
            || (($payload['admission'] ?? null) === 'restored' && !$restored)) {
            throw new MpEmployeeInvitationAuthorityRefused(503);
        }
        if ($restored) $epoch = $event['source_version'];
        $previous = $event;
    }
    if ($projection['current']['status'] !== 'active') throw new MpEmployeeInvitationAuthorityRefused(403);

    $birth = tenant_query($pdo, 'SELECT delivered_at,dead_lettered_at FROM managed_customer_outbox
        WHERE tenant_id=? AND suite_customer_id=? AND source_version=1', [$tenantId, $customerId], $tenantId)->fetch(PDO::FETCH_ASSOC);
    foreach ([$birth, $mirrors[0], $mirrors[$epoch - 1]] as $receipt) {
        if (empty($receipt['delivered_at']) || $receipt['dead_lettered_at'] !== null) {
            throw new MpEmployeeInvitationAuthorityRefused(503);
        }
    }
    return $epoch;
}

/** Read under the same provider-first lock order as lifecycle and CSA grant/revoke. */
function mp_eia_grant_epoch(PDO $pdo, array $request, int $tenantId): int
{
    $provider = ['tenant_id' => $tenantId, 'tenant_slug' => mp_managed_customer_active_tenant_slug($pdo, $tenantId)];
    if ($provider['tenant_slug'] !== '8west') throw new MpEmployeeInvitationAuthorityRefused(403);
    $issuerTenant = mp_customer_metadata_issuer_tenant($pdo, $provider);
    if ($issuerTenant === null) throw new MpEmployeeInvitationAuthorityRefused(503);
    if ($request['provider_suite_tenant_id'] !== $issuerTenant || !str_starts_with($request['subject'], 't' . $issuerTenant . 'u')) {
        throw new MpEmployeeInvitationAuthorityRefused(403);
    }

    $customerId = $request['customer_id'];
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    $clients = tenant_query($pdo, 'SELECT id,tenant_id,name,suite_customer_id FROM clients WHERE tenant_id=? AND suite_customer_id=? LIMIT 2' . $lock,
        [$tenantId, $customerId], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    if (count($clients) > 1) throw new MpEmployeeInvitationAuthorityRefused(503);
    if ($clients === [] || $clients[0]['suite_customer_id'] !== $customerId || mp_house_reclaim_client_row_reserved($clients[0])) {
        throw new MpEmployeeInvitationAuthorityRefused(403);
    }
    $binding = mp_managed_customer_identity_binding_lock($pdo, $tenantId, $customerId);
    if ($binding === null) throw new MpEmployeeInvitationAuthorityRefused(503);
    if ($binding['suite_customer_id'] !== $customerId || $binding['identity_tenant_slug'] !== $request['identity_tenant_slug']) {
        throw new MpEmployeeInvitationAuthorityRefused(403);
    }

    $grant = tenant_query($pdo, 'SELECT reference,customer_id,issuer_subject,identity_tenant_slug,identity_role,customer_role,generation,status
        FROM customer_subject_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=?' . $lock,
        [$tenantId, (int)$clients[0]['id'], $customerId, $request['access_reference']], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$grant || $grant['customer_id'] !== $customerId || $grant['reference'] !== $request['access_reference']
        || $grant['issuer_subject'] !== $request['subject'] || $grant['identity_tenant_slug'] !== '8west' || $grant['identity_role'] !== 'tech'
        || !in_array($grant['customer_role'], ['client_owner', 'client_admin'], true) || $grant['status'] !== 'active'
        || (int)$grant['generation'] !== $request['access_generation']) {
        throw new MpEmployeeInvitationAuthorityRefused(403);
    }
    return mp_eia_lifecycle_epoch($pdo, $provider, $binding);
}

function mp_eia_verify(PDO $pdo, string $key, array $request, string $nonce, string $digest): array
{
    // Reserve the nonce durably even when the later authority transaction refuses or rolls back.
    if ($pdo->inTransaction()) throw new LogicException('Invitation authority requires its own transaction');
    try {
        if (!$pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)')->execute(['eia:' . $nonce])) {
            throw new MpEmployeeInvitationAuthorityRefused(503);
        }
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) === 1062) throw new MpEmployeeInvitationAuthorityRefused(401);
        throw $error;
    }

    $tenantId = MP_SINGLE_TENANT_ID;
    [$epoch, $checkedAt] = tenant_scope($tenantId, static fn() => mp_active_tenant_write($pdo, $tenantId,
        static fn(PDO $read): array => [mp_eia_grant_epoch($read, $request, $tenantId), time()]));
    $signature = hash_hmac('sha256', implode("\n", [MP_EIA_CONTRACT, 'ALLOW', $nonce, $digest, $checkedAt, $epoch]), $key);
    return ['ok' => true, 'checked_at' => $checkedAt, 'lifecycle_epoch' => $epoch, 'signature' => $signature];
}
