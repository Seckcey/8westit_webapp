<?php
/** Canonical operational metadata, existing principal authority, and stable intent recovery. */
declare(strict_types=1);
require_once __DIR__ . '/managed_customer.php';
require_once __DIR__ . '/managed_customer_identity.php';
require_once __DIR__ . '/suite_managed_provider.php';

const MP_CUSTOMER_METADATA_CONTRACT = 'suite-customer-metadata-v1';
const MP_CUSTOMER_METADATA_BYTES = 524288;
const MP_CLIENT_DIRECTORY_CONTRACT = 'suite-client-directory-v1';
const MP_CLIENT_DIRECTORY_MAX_CUSTOMERS = 256;
const MP_LEGACY_ADMISSIONS_CONTRACT = 'milepost-legacy-business-admissions-v1';
const MP_LEGACY_ADMISSION_KEYS = ['tenant_id', 'provider_tenant_slug', 'issuer_suite_tenant_id', 'customer_id',
    'identity_tenant_slug', 'initial_event_id', 'initial_payload_sha256', 'initial_identity_payload_sha256'];

class MpCustomerMetadataException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 503)
    { parent::__construct($reason); }
}

function mp_customer_metadata_keys(array $value, array $keys): bool
{
    $actual = array_keys($value); sort($actual); sort($keys);
    return $actual === $keys;
}

/** Native JSON validation plus lexical object-key uniqueness, including escaped spellings. */
function mp_customer_metadata_decode(string $body): array
{
    if (strlen($body) > 8192) throw new MpCustomerMetadataException('invalid_request', 413);
    try { $value = json_decode($body, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new MpCustomerMetadataException('invalid_request', 400); }
    if (!is_array($value) || !str_starts_with(ltrim($body), '{')) throw new MpCustomerMetadataException('invalid_request', 400);
    if (!mp_managed_customer_json_object_keys_unique($body)) throw new MpCustomerMetadataException('invalid_request', 400);
    return $value;
}

function mp_customer_metadata_request(array $request, string $action): array
{
    $keys = ['contract', 'action', 'customer_id', 'expected_subject'];
    $keys = array_merge($keys, $action === 'read' ? ['read_nonce']
        : ['intent_id', 'expected_version', 'expected_name', 'expected_status', 'name', 'status']);
    if (!in_array($action, ['read', 'mutate', 'receipt'], true)
        || !mp_customer_metadata_keys($request, $keys)
        || ($request['contract'] ?? null) !== MP_CUSTOMER_METADATA_CONTRACT || ($request['action'] ?? null) !== $action
        || !is_string($request['customer_id']) || !mp_managed_customer_uuidv4_valid($request['customer_id'])
        || !suite_revocation_subject_valid($request['expected_subject'])) {
        throw new MpCustomerMetadataException('invalid_request', 400);
    }
    if ($action === 'read') {
        if (!is_string($request['read_nonce']) || !mp_managed_customer_uuidv4_valid($request['read_nonce'])) {
            throw new MpCustomerMetadataException('invalid_request', 400);
        }
    } else {
        if (!is_string($request['intent_id']) || !mp_managed_customer_uuidv4_valid($request['intent_id'])
            || !is_int($request['expected_version']) || $request['expected_version'] < 1 || $request['expected_version'] >= 1024
            || !is_string($request['expected_name']) || !mp_managed_customer_display_name_valid($request['expected_name'])
            || !is_string($request['name']) || !mp_managed_customer_display_name_valid($request['name'])
            || !in_array($request['expected_status'], ['active', 'inactive'], true)
            || !in_array($request['status'], ['active', 'inactive'], true)) {
            throw new MpCustomerMetadataException('invalid_request', 400);
        }
    }
    return $request;
}

/** Uses existing pure auth ingredients; never calls auto-provisioning sign-in helpers. */
function mp_customer_metadata_actor(PDO $pdo, string $token, bool $lock = false, ?array $testFeed = null): array
{
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) throw new MpCustomerMetadataException('authorization_unavailable');
    [$claims] = suite_jwt_verify_configured($token, $sso);
    if (!is_array($claims) || !suite_revocation_subject_valid($claims['sub'] ?? null)
        || (array_key_exists('amr', $claims) && !suite_amr_valid($claims['amr']))) {
        throw new MpCustomerMetadataException('sign_in', 401);
    }
    $version = suite_sso_session_version_claim($claims);
    $role = suite_sso_local_role($claims['8west:role'] ?? null);
    if (!$version['valid'] || !in_array($role, ['admin', 'tech'], true)
        || !is_array($claims['8west:products'] ?? null) || !in_array('milepost', $claims['8west:products'], true)
        || !is_string($claims['8west:tenant'] ?? null) || !mp_tenant_slug_valid($claims['8west:tenant'])) {
        throw new MpCustomerMetadataException('not_permitted', 403);
    }
    tenant_mode($pdo);
    $directory = $pdo->prepare('SELECT id FROM tenants WHERE slug = ?');
    $directory->execute([$claims['8west:tenant']]);
    $tenantId = $directory->fetchColumn();
    if (is_string($tenantId) && preg_match('/\A[1-9][0-9]*\z/D', $tenantId) === 1 && (string)(int)$tenantId === $tenantId) {
        $tenantId = (int)$tenantId;
    }
    if (!is_int($tenantId) || $tenantId < 1) throw new MpCustomerMetadataException('not_permitted', 403);
    $existing = tenant_prepare($pdo, 'SELECT * FROM users WHERE tenant_id = ? AND suite_subject = ?', $tenantId);
    $existing->execute([$tenantId, $claims['sub']]);
    $user = $existing->fetch(PDO::FETCH_ASSOC);
    if (!$user) throw new MpCustomerMetadataException('not_permitted', 403);
    $tenantId = (int)($user['tenant_id'] ?? 0);
    if ($lock) {
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $query = tenant_prepare($pdo, 'SELECT * FROM users WHERE tenant_id = ? AND id = ?' . $suffix, $tenantId);
        $query->execute([$tenantId, (int)$user['id']]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
    }
    $tenant = auth_tenant_row($tenantId, $pdo);
    if (!is_array($user) || ($user['suite_subject'] ?? null) !== $claims['sub']
        || ($user['role'] ?? null) !== $role || (int)($user['is_active'] ?? 0) !== 1
        || !auth_tenant_access_decision($tenantId, $tenant)['ok'] || $tenant['slug'] !== $claims['8west:tenant']) {
        throw new MpCustomerMetadataException('not_permitted', 403);
    }
    $decision = suite_revocation_decision($testFeed ?? suite_revocation_current($sso), $claims['sub'], $version['version']);
    if ($decision['action'] !== 'allow') {
        throw new MpCustomerMetadataException('authorization_unavailable', $decision['action'] === 'revoked' ? 403 : 503);
    }
    if (suite_mfa_policy_mode($sso['mfa_policy_mode'] ?? 'report') === 'enforce'
        && !suite_mfa_policy_evaluate($claims, time(), (int)($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE))['compliant']) {
        throw new MpCustomerMetadataException('not_permitted', 403);
    }
    return ['subject' => $claims['sub'], 'issuer' => (string)($sso['issuer'] ?? 'https://id.8westit.com'), 'tenant_id' => $tenantId,
        'tenant_slug' => $tenant['slug'], 'user_id' => (int)$user['id'], 'role' => $role];
}

/** Presentation only: shared chrome must resolve the same existing actor without changing authority. */
function mp_customer_metadata_renderer_session_compatible(
    array $actor, array $user, ?array $tenant, array $claims, array $session
): bool {
    $uid = $session['uid'] ?? null;
    if (is_string($uid) && preg_match('/\A[1-9][0-9]*\z/D', $uid) === 1 && (string)(int)$uid === $uid) {
        $uid = (int)$uid;
    }
    if (!is_int($uid) || $uid < 1 || $uid !== $actor['user_id']
        || (int)($user['id'] ?? 0) !== $actor['user_id']
        || (int)($user['tenant_id'] ?? 0) !== $actor['tenant_id']
        || (int)($user['is_active'] ?? 0) !== 1 || ($user['role'] ?? null) !== $actor['role']
        || ($user['suite_subject'] ?? null) !== $actor['subject'] || ($claims['sub'] ?? null) !== $actor['subject']) {
        return false;
    }
    $origin = auth_session_origin($session);
    if ($origin === 'local') return local_password_tenant_decision($actor['tenant_id'], $tenant)['ok'];
    if ($origin !== 'sso' || !suite_sso_session_decision($user, $tenant, $claims, $session)['ok']) return false;
    $version = suite_sso_session_version_claim($claims);
    return !$version['present'] || ($session['suite_session_version'] ?? null) === $version['version'];
}

function mp_customer_metadata_issuer_tenant(PDO $pdo, array $actor): ?int
{
    if ($actor['tenant_slug'] !== '8west') {
        $provider = suite_managed_provider($pdo, $actor['tenant_slug']);
        $id = $provider['issuer_tenant_id'] ?? null;
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && (int)$id > 0
            && (int)$id <= 4294967295 ? (int)$id : null;
    }
    // Only the acknowledged numeric house relation; no secret or billing channel is read.
    // Canonical deployed layout. Read only the numeric relation, never export credentials/flags.
    global $CONFIG;
    $hasCanonical = is_array($CONFIG) && array_key_exists('coastmark_billing_export', $CONFIG);
    $hasLegacy = is_array($CONFIG) && array_key_exists('coastmark_billing', $CONFIG);
    $canonical = cfg('coastmark_billing_export', null);
    $legacy = cfg('coastmark_billing', null);
    $numeric = static function (mixed $mapping) use ($actor): ?int {
        if (!is_array($mapping)) return null;
        $local = $mapping['tenant_id'] ?? null;
        $issuer = $mapping['suite_tenant_id'] ?? null;
        return is_int($local) && $local === $actor['tenant_id'] && is_int($issuer)
            && $issuer > 0 && $issuer <= 4294967295 ? $issuer : null;
    };
    if (!$hasCanonical) return $numeric($legacy);
    $issuer = $numeric($canonical);
    // Preserve the old layout only when unambiguous; a bad canonical tuple cannot fall back.
    if ($hasLegacy && $numeric($legacy) !== $issuer) return null;
    return $issuer;
}

/** Caller owns one consistent read snapshot or the existing active-tenant write transaction. */
function mp_customer_metadata_projection(PDO $pdo, array $actor, string $customerId): array
{
    $tenantId = $actor['tenant_id'];
    $query = tenant_prepare($pdo,
        'SELECT * FROM managed_customer_outbox WHERE tenant_id = ? AND suite_customer_id = ? ORDER BY source_version LIMIT 1025', $tenantId);
    $query->execute([$tenantId, $customerId]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) throw new MpCustomerMetadataException('customer_unavailable', 403);
    if (count($rows) > 1024) throw new MpCustomerMetadataException('projection_unavailable');
    $events = []; $ids = [];
    foreach ($rows as $index => $row) {
        try { $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $actor['tenant_slug']); }
        catch (TenantLifecycleInvalid) { throw new MpCustomerMetadataException('projection_unavailable'); }
        if ($event['customer_id'] !== $customerId || $event['source_version'] !== $index + 1
            || ($index === 0 && $event['status'] !== 'active') || isset($ids[$event['event_id']])) {
            throw new MpCustomerMetadataException('projection_unavailable');
        }
        $ids[$event['event_id']] = true; $events[] = $event;
    }
    $clientQuery = tenant_prepare($pdo, 'SELECT * FROM clients WHERE tenant_id = ? AND suite_customer_id = ?', $tenantId);
    $clientQuery->execute([$tenantId, $customerId]);
    $clients = $clientQuery->fetchAll(PDO::FETCH_ASSOC);
    if (count($clients) > 1) throw new MpCustomerMetadataException('projection_unavailable');
    $client = $clients[0] ?? null;
    $latest = $events[count($events) - 1];
    if ($client !== null && (mp_house_reclaim_client_row_reserved($client)
        || (string)$client['name'] !== $latest['display_name'] || (int)$client['suite_customer_version'] !== $latest['source_version'])) {
        throw new MpCustomerMetadataException('projection_unavailable');
    }
    return ['provider_tenant_id' => $tenantId, 'provider_tenant_slug' => $actor['tenant_slug'],
        'issuer_suite_tenant_id' => mp_customer_metadata_issuer_tenant($pdo, $actor),
        'customer_id' => $customerId, 'client_exists' => $client !== null,
        'current' => $client === null ? null : $latest, 'events' => $events];
}

function mp_customer_metadata_intent_event(array $actor, array $request): string
{
    $scope = [MP_CUSTOMER_METADATA_CONTRACT, $actor['issuer'], $actor['subject'],
        $actor['tenant_id'], $request['customer_id'], $request['intent_id']];
    $hex = substr(hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)), 0, 32);
    $hex[12] = '4'; $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);
    return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
}

function mp_customer_metadata_result(PDO $pdo, array $actor, array $request): ?array
{
    $eventId = mp_customer_metadata_intent_event($actor, $request);
    $row = mp_managed_customer_event_row($pdo, $actor['tenant_id'], $eventId);
    if ($row === null) return null;
    $result = mp_managed_customer_event_from_outbox_row($row, $actor['tenant_id'], $actor['tenant_slug']);
    if ($result['customer_id'] !== $request['customer_id'] || $result['source_version'] !== $request['expected_version'] + 1
        || $result['display_name'] !== $request['name'] || $result['status'] !== $request['status']) {
        throw new MpCustomerMetadataException('intent_conflict', 409);
    }
    $previousRow = mp_managed_customer_event_for_sequence($pdo, $actor['tenant_id'], $request['customer_id'], $request['expected_version']);
    $previous = mp_managed_customer_event_from_outbox_row($previousRow, $actor['tenant_id'], $actor['tenant_slug']);
    if ($previous['source_version'] !== $request['expected_version'] || $previous['display_name'] !== $request['expected_name']
        || $previous['status'] !== $request['expected_status']) {
        throw new MpCustomerMetadataException('intent_conflict', 409);
    }
    return $result;
}

function mp_customer_metadata_bounded(array $reply): array
{
    if (strlen(json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > MP_CUSTOMER_METADATA_BYTES) {
        throw new MpCustomerMetadataException('projection_unavailable');
    }
    return $reply;
}

function mp_customer_metadata_read(PDO $pdo, string $token, array $request, ?array $testFeed = null): array
{
    $action = $request['action'] ?? '';
    $request = mp_customer_metadata_request($request, $action);
    if (!in_array($action, ['read', 'receipt'], true)) throw new MpCustomerMetadataException('invalid_request', 400);
    $actor = mp_customer_metadata_actor($pdo, $token, false, $testFeed);
    if ($actor['subject'] !== $request['expected_subject']) throw new MpCustomerMetadataException('sign_in', 401);
    if ($pdo->inTransaction()) throw new MpCustomerMetadataException('projection_unavailable');
    return tenant_scope($actor['tenant_id'], function () use ($pdo, $token, $request, $actor, $action, $testFeed): array {
        $pdo->beginTransaction();
        try {
            if (mp_customer_metadata_actor($pdo, $token, false, $testFeed) !== $actor) throw new MpCustomerMetadataException('scope_changed', 409);
            $projection = mp_customer_metadata_projection($pdo, $actor, $request['customer_id']);
            $reply = ['ok' => true, 'contract' => MP_CUSTOMER_METADATA_CONTRACT, 'actor_subject' => $actor['subject'],
                'read_at' => gmdate('Y-m-d\TH:i:s\Z')] + $projection;
            if ($action === 'read') $reply['read_nonce'] = $request['read_nonce'];
            else { $reply['intent_id'] = $request['intent_id']; $reply['result'] = mp_customer_metadata_result($pdo, $actor, $request); }
            $reply = mp_customer_metadata_bounded($reply);
            $pdo->commit();
            return $reply;
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    });
}

function mp_client_directory_request(array $request): array
{
    if (!mp_customer_metadata_keys($request, ['contract', 'action', 'expected_subject', 'read_nonce'])
        || ($request['contract'] ?? null) !== MP_CLIENT_DIRECTORY_CONTRACT || ($request['action'] ?? null) !== 'read'
        || !suite_revocation_subject_valid($request['expected_subject'])
        || !is_string($request['read_nonce']) || !mp_managed_customer_uuidv4_valid($request['read_nonce'])) {
        throw new MpCustomerMetadataException('invalid_request', 400);
    }
    return $request;
}

/**
 * The approved legacy-business snapshot (A75/A77): `managed_customer_directory.legacy_admissions` =
 * {contract: milepost-legacy-business-admissions-v1, entries: [exactly MP_LEGACY_ADMISSION_KEYS]}.
 * An absent block admits no legacy business. A malformed wrapper or entry, a duplicate customer,
 * birth event or identity slug, or one tenant named with two provider tuples makes the directory
 * unavailable rather than a guessed roster. Roster metadata only: it never routes delivery.
 *
 * @return list<array<string,mixed>>
 */
function mp_client_directory_legacy_admissions(): array
{
    $directory = cfg('managed_customer_directory', null);
    if ($directory === null) return [];
    if (!is_array($directory) || ($directory !== [] && array_is_list($directory))) {
        throw new MpCustomerMetadataException('directory_unavailable');
    }
    if (!array_key_exists('legacy_admissions', $directory)) return [];
    $snapshot = $directory['legacy_admissions'];
    if (!is_array($snapshot) || !mp_customer_metadata_keys($snapshot, ['contract', 'entries'])
        || $snapshot['contract'] !== MP_LEGACY_ADMISSIONS_CONTRACT
        || !is_array($snapshot['entries']) || !array_is_list($snapshot['entries'])) {
        throw new MpCustomerMetadataException('directory_unavailable');
    }
    $seen = ['customer' => [], 'event' => [], 'slug' => [], 'tenant' => [], 'provider' => []];
    foreach ($snapshot['entries'] as $entry) {
        if (!is_array($entry) || !mp_customer_metadata_keys($entry, MP_LEGACY_ADMISSION_KEYS)
            || !is_int($entry['tenant_id']) || $entry['tenant_id'] < 1
            || !is_string($entry['provider_tenant_slug'])
            || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $entry['provider_tenant_slug']) !== 1
            || !is_int($entry['issuer_suite_tenant_id']) || $entry['issuer_suite_tenant_id'] < 1
            || $entry['issuer_suite_tenant_id'] > 4294967295
            || !is_string($entry['customer_id']) || !mp_managed_customer_uuidv4_valid($entry['customer_id'])
            || $entry['customer_id'] === MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID
            || !is_string($entry['identity_tenant_slug']) || !mp_managed_customer_identity_v2_slug_valid($entry['identity_tenant_slug'])
            || !is_string($entry['initial_event_id']) || !mp_managed_customer_uuidv4_valid($entry['initial_event_id'])
            || !is_string($entry['initial_payload_sha256']) || preg_match('/\A[0-9a-f]{64}\z/D', $entry['initial_payload_sha256']) !== 1
            || !is_string($entry['initial_identity_payload_sha256'])
            || preg_match('/\A[0-9a-f]{64}\z/D', $entry['initial_identity_payload_sha256']) !== 1
            || isset($seen['customer'][$entry['customer_id']]) || isset($seen['event'][$entry['initial_event_id']])
            || isset($seen['slug'][$entry['identity_tenant_slug']])
            || (isset($seen['tenant'][$entry['tenant_id']])
                && $seen['tenant'][$entry['tenant_id']] !== [$entry['provider_tenant_slug'], $entry['issuer_suite_tenant_id']])
            || ($seen['provider'][$entry['provider_tenant_slug']] ?? $entry['tenant_id']) !== $entry['tenant_id']) {
            throw new MpCustomerMetadataException('directory_unavailable');
        }
        $seen['customer'][$entry['customer_id']] = true;
        $seen['event'][$entry['initial_event_id']] = true;
        $seen['slug'][$entry['identity_tenant_slug']] = true;
        $seen['tenant'][$entry['tenant_id']] = [$entry['provider_tenant_slug'], $entry['issuer_suite_tenant_id']];
        $seen['provider'][$entry['provider_tenant_slug']] = $entry['tenant_id'];
    }
    return $snapshot['entries'];
}

/**
 * Prove one current-provider legacy tuple against durable state, inside the caller's snapshot:
 * the actual MP tenant and slug, the validated issuer, the permanent identity binding and its slug,
 * and the original v1 ACTIVE birth on BOTH channels as the same event, pinned by SHA-256 of each
 * stored payload_json exactly as frozen (never re-encoded). Anything else is a whole-directory 503.
 */
function mp_client_directory_legacy_proved(PDO $pdo, array $actor, int $issuer, array $entry): void
{
    $tenantId = $actor['tenant_id'];
    $customerId = $entry['customer_id'];
    if ($entry['tenant_id'] !== $tenantId || $entry['provider_tenant_slug'] !== $actor['tenant_slug']
        || $entry['issuer_suite_tenant_id'] !== $issuer) {
        throw new MpCustomerMetadataException('directory_unavailable');
    }
    $binding = tenant_prepare($pdo, 'SELECT identity_tenant_slug FROM managed_customer_identity_bindings
        WHERE tenant_id = ? AND suite_customer_id = ?', $tenantId);
    $binding->execute([$tenantId, $customerId]);
    if ($binding->fetchAll(PDO::FETCH_COLUMN) !== [$entry['identity_tenant_slug']]) {
        throw new MpCustomerMetadataException('directory_unavailable');
    }
    foreach (['managed_customer_outbox' => 'initial_payload_sha256',
        'managed_customer_identity_outbox' => 'initial_identity_payload_sha256'] as $table => $digest) {
        // One literal statement per channel: an interpolated table name is invisible to the tenancy guards.
        $birth = match ($table) {
            'managed_customer_outbox' => tenant_prepare($pdo, 'SELECT * FROM managed_customer_outbox
                WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = 1', $tenantId),
            'managed_customer_identity_outbox' => tenant_prepare($pdo, 'SELECT * FROM managed_customer_identity_outbox
                WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = 1', $tenantId),
        };
        $birth->execute([$tenantId, $customerId]);
        $rows = $birth->fetchAll(PDO::FETCH_ASSOC);
        $raw = $rows[0]['payload_json'] ?? null;
        if (count($rows) !== 1 || ($rows[0]['event_id'] ?? null) !== $entry['initial_event_id']
            || ($rows[0]['status'] ?? null) !== 'active' || !is_string($raw)
            || !hash_equals($entry[$digest], hash('sha256', $raw))) {
            throw new MpCustomerMetadataException('directory_unavailable');
        }
        try {
            $event = $table === 'managed_customer_outbox'
                ? mp_managed_customer_event_from_outbox_row($rows[0], $tenantId, $actor['tenant_slug'])
                : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (TenantLifecycleInvalid|JsonException) {
            throw new MpCustomerMetadataException('directory_unavailable');
        }
        if (!is_array($event) || ($event['customer_id'] ?? null) !== $customerId || ($event['source_version'] ?? null) !== 1
            || ($event['status'] ?? null) !== 'active' || ($event['event_id'] ?? null) !== $entry['initial_event_id']
            || ($event[$table === 'managed_customer_outbox' ? 'tenant_slug' : 'provider_tenant_slug'] ?? null) !== $actor['tenant_slug']
            || ($table === 'managed_customer_identity_outbox'
                && ($event['identity_tenant_slug'] ?? null) !== $entry['identity_tenant_slug'])) {
            throw new MpCustomerMetadataException('directory_unavailable');
        }
    }
}

/**
 * Directory membership: customers this tenant bound through the identity path that are either an
 * approved legacy business proved by the snapshot above, or durably admitted by a genuine created or
 * restored admission marker. Dispatch `customer_ids`, tenant-wide routes, unbound outbox history,
 * unadmitted (all-NULL) history and the master UUID never qualify. A configured current-provider
 * tuple that fails its proof, or an invalid marker, makes the directory unavailable; a configured
 * business never silently disappears. Caller owns the read snapshot.
 *
 * @return list<string> customer UUIDs in byte order
 */
function mp_client_directory_members(PDO $pdo, array $actor, int $issuer): array
{
    $legacy = [];
    foreach (mp_client_directory_legacy_admissions() as $entry) {
        if ($entry['tenant_id'] !== $actor['tenant_id'] && $entry['provider_tenant_slug'] !== $actor['tenant_slug']) continue;
        mp_client_directory_legacy_proved($pdo, $actor, $issuer, $entry);
        $legacy[$entry['customer_id']] = true;
    }
    try { $markers = mp_managed_customer_admission_available($pdo); }
    catch (TenantLifecycleInvalid) { throw new MpCustomerMetadataException('directory_unavailable'); }
    $query = tenant_prepare($pdo,
        'SELECT suite_customer_id FROM managed_customer_identity_bindings WHERE tenant_id = ?', $actor['tenant_id']);
    $query->execute([$actor['tenant_id']]);
    $members = [];
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
        if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId) || isset($members[$customerId])) {
            throw new MpCustomerMetadataException('directory_unavailable');
        }
        if ($customerId === MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID) continue;
        $admitted = false;
        if ($markers) {
            $lineage = tenant_prepare($pdo, 'SELECT source_version, status, admission FROM managed_customer_outbox
                WHERE tenant_id = ? AND suite_customer_id = ? ORDER BY source_version LIMIT 1025', $actor['tenant_id']);
            $lineage->execute([$actor['tenant_id'], $customerId]);
            $admitted = mp_managed_customer_admission_lineage($lineage->fetchAll(PDO::FETCH_ASSOC));
            if ($admitted === null) throw new MpCustomerMetadataException('directory_unavailable');
        }
        if (!$admitted && !isset($legacy[$customerId])) continue;
        $members[$customerId] = true;
    }
    if (array_diff_key($legacy, $members) !== []) throw new MpCustomerMetadataException('directory_unavailable');
    $members = array_keys($members);
    sort($members, SORT_STRING);
    return $members;
}

/** Complete or unavailable: never a truncated or partial roster. */
function mp_client_directory_bounded(array $reply): array
{
    if (count($reply['customers']) > MP_CLIENT_DIRECTORY_MAX_CUSTOMERS
        || strlen(json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > MP_CUSTOMER_METADATA_BYTES) {
        throw new MpCustomerMetadataException('directory_unavailable');
    }
    return $reply;
}

/** One consistent snapshot of the actor's complete directory, each entry from its full lineage. */
function mp_client_directory_read(PDO $pdo, string $token, array $request, ?array $testFeed = null): array
{
    $request = mp_client_directory_request($request);
    $actor = mp_customer_metadata_actor($pdo, $token, false, $testFeed);
    if ($actor['subject'] !== $request['expected_subject']) throw new MpCustomerMetadataException('sign_in', 401);
    if ($pdo->inTransaction()) throw new MpCustomerMetadataException('directory_unavailable');
    return tenant_scope($actor['tenant_id'], function () use ($pdo, $token, $request, $actor, $testFeed): array {
        $pdo->beginTransaction();
        try {
            if (mp_customer_metadata_actor($pdo, $token, false, $testFeed) !== $actor) throw new MpCustomerMetadataException('scope_changed', 409);
            $issuer = mp_customer_metadata_issuer_tenant($pdo, $actor);
            if ($issuer === null) throw new MpCustomerMetadataException('directory_unavailable');
            $members = mp_client_directory_members($pdo, $actor, $issuer);
            if (count($members) > MP_CLIENT_DIRECTORY_MAX_CUSTOMERS) throw new MpCustomerMetadataException('directory_unavailable');
            $customers = [];
            foreach ($members as $customerId) {
                try { $projection = mp_customer_metadata_projection($pdo, $actor, $customerId); }
                catch (MpCustomerMetadataException) { throw new MpCustomerMetadataException('directory_unavailable'); }
                $latest = $projection['events'][count($projection['events']) - 1];
                $customers[] = ['customer_id' => $customerId, 'source_version' => $latest['source_version'],
                    'event_id' => $latest['event_id'], 'display_name' => $latest['display_name'],
                    'status' => $latest['status'], 'client_exists' => $projection['client_exists']];
            }
            $reply = mp_client_directory_bounded(['ok' => true, 'contract' => MP_CLIENT_DIRECTORY_CONTRACT,
                'actor_subject' => $actor['subject'], 'provider_tenant_id' => $actor['tenant_id'],
                'provider_tenant_slug' => $actor['tenant_slug'], 'issuer_suite_tenant_id' => $issuer,
                'read_nonce' => $request['read_nonce'], 'read_at' => time(), 'customers' => $customers]);
            $pdo->commit();
            return $reply;
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    });
}

function mp_customer_metadata_mutate(PDO $pdo, string $token, array $request, ?array $testFeed = null): array
{
    $request = mp_customer_metadata_request($request, 'mutate');
    $actor = mp_customer_metadata_actor($pdo, $token, false, $testFeed);
    if ($actor['subject'] !== $request['expected_subject'] || $actor['role'] !== 'admin') {
        throw new MpCustomerMetadataException('not_permitted', 403);
    }
    return tenant_scope($actor['tenant_id'], function () use ($pdo, $token, $request, $actor, $testFeed): array {
        return mp_active_tenant_write($pdo, $actor['tenant_id'], function (PDO $write) use ($token, $request, $actor, $testFeed): array {
            if (mp_customer_metadata_actor($write, $token, true, $testFeed) !== $actor) throw new MpCustomerMetadataException('scope_changed', 409);
            $projection = mp_customer_metadata_projection($write, $actor, $request['customer_id']);
            $existing = mp_customer_metadata_result($write, $actor, $request);
            if ($existing !== null) return mp_customer_metadata_bounded(['ok' => true, 'intent_id' => $request['intent_id'], 'result' => $existing, 'projection' => $projection]);
            if (!$projection['client_exists']) throw new MpCustomerMetadataException('customer_removed', 409);
            $query = tenant_prepare($write, 'SELECT id FROM clients WHERE tenant_id = ? AND suite_customer_id = ?', $actor['tenant_id']);
            $query->execute([$actor['tenant_id'], $request['customer_id']]);
            $eventId = mp_customer_metadata_intent_event($actor, $request);
            try {
                $result = mp_managed_customer_identity_update_metadata($write, $actor['tenant_id'], (int)$query->fetchColumn(),
                    $request['expected_version'], $request['expected_name'], $request['expected_status'], $request['name'], $request['status'], $eventId);
            } catch (TenantLifecycleInvalid) { throw new MpCustomerMetadataException('state_changed', 409); }
            $detail = json_encode(['contract' => MP_CUSTOMER_METADATA_CONTRACT, 'issuer' => $actor['issuer'], 'subject' => $actor['subject'],
                'customer_id' => $request['customer_id'], 'intent_id' => $request['intent_id'], 'event_id' => $eventId,
                'previous_version' => $request['expected_version']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (mb_strlen($detail, 'UTF-8') > 512) throw new MpCustomerMetadataException('audit_unavailable');
            mp_audit_write($write, $actor['tenant_id'], $actor['user_id'], null, 'customer_metadata_changed', $detail, null, true);
            return mp_customer_metadata_bounded(['ok' => true, 'intent_id' => $request['intent_id'], 'result' => $result,
                'projection' => mp_customer_metadata_projection($write, $actor, $request['customer_id'])]);
        });
    });
}
