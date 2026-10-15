<?php
declare(strict_types=1);
/* T04 P6 original-unit replacement relationships, now legacy history only: DB-free plus an SQLite
   fixture of the read-only bridge read. The protected migration, the retained rows and the
   independent connection run on MySQL in customer_protection_replacements_mysql_test.php; the
   prepared replacement path is customer_protection_replacement_prepare_test.php. */
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
try { require_once __DIR__ . '/../lib/tenancy.php'; } catch (RuntimeException $e) {
    if ($e->getMessage() !== 'configuration unavailable') throw $e;
}
$CONFIG = ['tenancy' => ['mode' => 'pool']];
if (!defined('MP_SQL_NOT_AN_ALIAS')) {
    preg_match('/^const MP_SQL_NOT_AN_ALIAS = \[(.*?)\];/ms', (string)file_get_contents(__DIR__ . '/../lib/tenancy.php'), $match);
    preg_match_all("/'([A-Z_]+)'/", $match[1], $words); define('MP_SQL_NOT_AN_ALIAS', $words[1]);
}
require_once __DIR__ . '/../lib/bitdefender_reconcile_worker.php';
require_once __DIR__ . '/../lib/customer_protection_replacements.php';
function replacement_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
function replacement_refused(callable $run, string $reason, string $name): void
{
    try { $run(); } catch (MpCbpRefused $e) { replacement_check($e->reason === $reason, $name . ': ' . $e->reason); return; }
    throw new RuntimeException($name . ': accepted');
}
$checks = 0;

// 1. The replaced computer on the staff form: another computer's positive agent ID only.
replacement_check(mp_cpr_replaces_agent_id('12', 13) === 12 && mp_cpr_replaces_agent_id('4294967295', 1) === 4294967295, 'a positive agent ID is accepted');
foreach (['0', '-1', '012', ' 12', '12 ', '1.5', 'abc', '', '4294967296', '99999999999', '13'] as $bad) {
    replacement_refused(fn() => mp_cpr_replaces_agent_id($bad, 13), 'replacement_unavailable', 'a malformed or self agent is refused ' . var_export($bad, true));
}
foreach ([12, null, ['12'], true] as $bad) {
    replacement_refused(fn() => mp_cpr_replaces_agent_id($bad, 13), 'replacement_unavailable', 'only the posted text is accepted ' . gettype($bad));
}

// 2. The immutable scope digest binds every original and new fact, and nothing that may advance.
$original = ['tenant_id' => 7, 'customer_id' => '01234567-89ab-4def-8123-456789abcdef', 'identity_tenant' => 'client-example', 'member_subject' => 't5u1',
    'intent_id' => str_repeat('4', 32), 'allocation_request_key' => str_repeat('3', 32), 'allocation_id' => str_repeat('1', 32),
    'protection_resource_id' => str_repeat('2', 32), 'physical_binding_id' => str_repeat('a', 32), 'physical_binding_revision' => 5,
    'device_identity_sha256' => str_repeat('b', 64), 'company_ref' => 'cmp_' . str_repeat('a', 32), 'mapping_revision' => 1,
    'disposition' => 'job_created', 'intent_revision' => 2, 'gateway_outcome' => 'active'];
$new = ['intent_id' => str_repeat('5', 32), 'physical_binding_id' => str_repeat('c', 32), 'physical_binding_revision' => 9,
    'device_identity_sha256' => str_repeat('c', 64), 'disposition' => 'recorded', 'intent_revision' => 1];
$scope = mp_cpr_scope_sha256($original, $new);
replacement_check(preg_match('/^[a-f0-9]{64}$/D', $scope) === 1 && $scope === mp_cpr_scope_sha256($original, $new), 'the scope digest is deterministic');
replacement_check(mp_cpr_scope_sha256(['disposition' => 'start_closed', 'intent_revision' => 9, 'gateway_outcome' => 'pending'] + $original,
    ['disposition' => 'job_created', 'intent_revision' => 2] + $new) === $scope, 'disposition, revision and outcome may advance without changing the scope');
foreach (['customer_id' => '11234567-89ab-4def-8123-456789abcdef', 'member_subject' => 't5u2', 'allocation_id' => str_repeat('9', 32),
    'protection_resource_id' => str_repeat('9', 32), 'physical_binding_revision' => 6, 'device_identity_sha256' => str_repeat('d', 64),
    'company_ref' => 'cmp_' . str_repeat('f', 32)] as $field => $value) {
    replacement_check(mp_cpr_scope_sha256([$field => $value] + $original, $new) !== $scope, 'a changed original fact changes the scope: ' . $field);
}
foreach (['intent_id' => str_repeat('6', 32), 'physical_binding_id' => str_repeat('e', 32), 'device_identity_sha256' => str_repeat('e', 64)] as $field => $value) {
    replacement_check(mp_cpr_scope_sha256($original, [$field => $value] + $new) !== $scope, 'a changed new fact changes the scope: ' . $field);
}

// 3. The immediate path (relationship and job together, without a current check of the old computer) is gone.
replacement_check(!function_exists('mp_cpr_record') && !function_exists('mp_cpr_handle_request') && !function_exists('mp_cpr_original_intent'),
    'no relationship or job can be recorded by the legacy path');

// 4. Plain-language refusals; everything else falls back to the benefit texts.
foreach (['replacement_unavailable', 'replacement_not_included', 'replacement_requires_preparation', 'replacement_original_unavailable',
    'replacement_exists', 'replacement_changed', 'replacement_same_computer', 'replacement_member_changed'] as $reason) {
    replacement_check(str_contains(mp_cpr_reason_text($reason), 'Nothing was sent') && !str_contains(mp_cpr_reason_text($reason), $reason),
        'a replacement refusal is explained without its code: ' . $reason);
}
replacement_check(mp_cpr_reason_text('new_admission_off') === mp_cbp_reason_text('new_admission_off'), 'other refusals keep the benefit text');

// 5. SQLite fixture of the read-only bridge read of a retained relationship: the closed projection, and not_found for anything else.
class ReplacementFixturePDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE', ' FOR SHARE'], '', $query), $options);
    }
}
$pdo = new ReplacementFixturePDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
    'CREATE TABLE bitdefender_deployments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, agent_id INTEGER, package_ref TEXT, package_name TEXT, removes_competitors TEXT, state TEXT, state_reason TEXT, job_id INTEGER, correlation_id TEXT, idempotency_key TEXT, requested_by INTEGER, ticket_hash TEXT, link_issued_at TEXT, link_delivered_at TEXT, installer_exit_code INTEGER, endpoint_ref TEXT, match_confidence TEXT, created_at TEXT, updated_at TEXT)',
    'CREATE TABLE customer_benefit_protection_intents (intent_id TEXT PRIMARY KEY, tenant_id INTEGER, tenant_key TEXT, client_id INTEGER, customer_id TEXT, identity_tenant TEXT, member_subject TEXT, allocation_request_key TEXT, request_sha256 TEXT, physical_binding_id TEXT, physical_binding_revision INTEGER, device_identity_sha256 TEXT, agent_id INTEGER, requested_by INTEGER, requester_role TEXT, company_ref TEXT, mapping_revision INTEGER, package_ref TEXT, package_facts_hash TEXT, package_facts TEXT, review_expires_at TEXT, confirmation_receipt_ref TEXT, correlation_id TEXT, owner_request_id INTEGER, allocation_id TEXT, protection_resource_id TEXT, deployment_id INTEGER, job_id INTEGER, disposition TEXT, gateway_outcome TEXT, intent_revision INTEGER, created_at TEXT, updated_at TEXT)',
    'CREATE TABLE customer_protection_replacements (id INTEGER PRIMARY KEY AUTOINCREMENT, replacement_id TEXT UNIQUE, tenant_id INTEGER, tenant_key TEXT, client_id INTEGER, customer_id TEXT, identity_tenant TEXT, member_subject TEXT, replacement_request_key TEXT, original_intent_id TEXT, original_request_key TEXT, original_allocation_id TEXT, original_protection_resource_id TEXT, old_physical_binding_id TEXT, old_physical_binding_revision INTEGER, old_device_identity_sha256 TEXT, old_agent_id INTEGER, old_deployment_id INTEGER, new_intent_id TEXT, new_physical_binding_id TEXT, new_physical_binding_revision INTEGER, new_device_identity_sha256 TEXT, new_agent_id INTEGER, company_ref TEXT, mapping_revision INTEGER, package_ref TEXT, package_facts_hash TEXT, confirmation_receipt_ref TEXT, requested_by INTEGER, requester_role TEXT, scope_sha256 TEXT, relationship_revision INTEGER, created_at TEXT, UNIQUE (tenant_id, original_intent_id), UNIQUE (tenant_id, new_intent_id))',
] as $ddl) $pdo->exec($ddl);
tenant_bind(7);
replacement_check(mp_cpr_storage_ready($pdo), 'the relationship table is detected by an inline static metadata read');
$at = gmdate('Y-m-d H:i:s');
$pdo->exec("INSERT INTO bitdefender_deployments (id, tenant_id, agent_id, package_ref, package_name, removes_competitors, state, state_reason, job_id, correlation_id, idempotency_key, requested_by, ticket_hash, link_delivered_at, installer_exit_code, endpoint_ref, match_confidence, created_at, updated_at)
    VALUES (21, 7, 11, 'pkg_" . str_repeat('b', 32) . "', 'P', 'unknown', 'succeeded', '', 31, 'corr-1', 'bdc-" . str_repeat('1', 32) . "', 7, '', '$at', 0, 'ep_" . str_repeat('e', 32) . "', 'high', '$at', '$at'),
           (22, 7, 12, 'pkg_" . str_repeat('b', 32) . "', 'P', 'unknown', 'authorized', '', 32, 'corr-2', 'bdc-" . str_repeat('2', 32) . "', 7, '', NULL, NULL, NULL, NULL, '$at', '$at')");
$intent = static fn(string $id, string $device, int $agent, int $deployment, string $key): array => ['intent_id' => $id, 'tenant_id' => 7, 'tenant_key' => '8west',
    'client_id' => 21, 'customer_id' => $original['customer_id'], 'identity_tenant' => 'client-example', 'member_subject' => 't5u1',
    'allocation_request_key' => $key, 'request_sha256' => str_repeat('d', 64), 'physical_binding_id' => substr($device, 0, 32), 'physical_binding_revision' => 5,
    'device_identity_sha256' => $device, 'agent_id' => $agent, 'requested_by' => 7, 'requester_role' => 'admin', 'company_ref' => 'cmp_' . str_repeat('a', 32),
    'mapping_revision' => 1, 'package_ref' => 'pkg_' . str_repeat('b', 32), 'package_facts_hash' => str_repeat('c', 64), 'package_facts' => '{}',
    'review_expires_at' => $at, 'confirmation_receipt_ref' => 'bdc-' . str_repeat($key[0], 32), 'correlation_id' => 'corr', 'owner_request_id' => 1,
    'allocation_id' => str_repeat('1', 32), 'protection_resource_id' => str_repeat('2', 32), 'deployment_id' => $deployment, 'job_id' => 30 + $deployment - 20,
    'disposition' => 'job_created', 'gateway_outcome' => 'pending', 'intent_revision' => 2, 'created_at' => $at, 'updated_at' => $at];
foreach ([$intent(str_repeat('4', 32), str_repeat('b', 64), 11, 21, str_repeat('3', 32)), $intent(str_repeat('5', 32), str_repeat('c', 64), 12, 22, str_repeat('7', 32))] as $row) {
    $pdo->prepare('INSERT INTO customer_benefit_protection_intents (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
}
$pdo->prepare("INSERT INTO customer_protection_replacements (replacement_id, tenant_id, tenant_key, client_id, customer_id, identity_tenant, member_subject,
    replacement_request_key, original_intent_id, original_request_key, original_allocation_id, original_protection_resource_id, old_physical_binding_id,
    old_physical_binding_revision, old_device_identity_sha256, old_agent_id, old_deployment_id, new_intent_id, new_physical_binding_id,
    new_physical_binding_revision, new_device_identity_sha256, new_agent_id, company_ref, mapping_revision, package_ref, package_facts_hash,
    confirmation_receipt_ref, requested_by, requester_role, scope_sha256, relationship_revision, created_at)
    VALUES (?,7,'8west',21,?,'client-example','t5u1',?,?,?,?,?,?,5,?,11,21,?,?,5,?,12,?,1,?,?,?,7,'admin',?,1,?)")->execute([str_repeat('6', 32),
    $original['customer_id'], str_repeat('8', 32), str_repeat('4', 32), str_repeat('3', 32), str_repeat('1', 32), str_repeat('2', 32), str_repeat('b', 32),
    str_repeat('b', 64), str_repeat('5', 32), str_repeat('c', 32), str_repeat('c', 64), 'cmp_' . str_repeat('a', 32), 'pkg_' . str_repeat('b', 32),
    str_repeat('c', 64), 'bdc-' . str_repeat('7', 32), $scope, $at]);
$row = $pdo->query("SELECT * FROM customer_benefit_protection_intents WHERE intent_id = '" . str_repeat('4', 32) . "'")->fetch();
$request = ['version' => 1, 'action' => 'replacement-read', 'tenant_key' => '8west', 'customer_id' => $original['customer_id'],
    'allocation_request_key' => str_repeat('3', 32), 'new_device_identity_sha256' => str_repeat('c', 64)];
$projection = mp_cpr_bridge_read($pdo, $row, $request);
replacement_check(array_keys($projection) === ['replacement_id', 'replacement_request_key', 'relationship_revision', 'identity_tenant', 'member_subject',
    'company_ref', 'mapping_revision', 'original', 'replacement', 'created_at'], 'the relationship projection has exactly its ten keys in order');
replacement_check($projection['replacement_id'] === str_repeat('6', 32) && $projection['relationship_revision'] === '1' && $projection['mapping_revision'] === 1
    && is_int($projection['created_at']) && $projection['original']['intent_id'] === str_repeat('4', 32)
    && $projection['replacement']['intent_id'] === str_repeat('5', 32) && $projection['replacement']['allocation_id'] === str_repeat('1', 32),
    'both intents are their closed projections and the new one carries the original unit');
replacement_check($projection['original']['deployment']['endpoint_ref'] === 'ep_' . str_repeat('e', 32)
    && $projection['original']['deployment']['match_confidence'] === 'high' && $projection['replacement']['deployment']['endpoint_ref'] === null,
    'only opaque deployment references are exposed, never a supplier ID, ticket or link');
replacement_check(!str_contains(json_encode($projection, JSON_THROW_ON_ERROR), 'bdc-') && !str_contains(json_encode($projection, JSON_THROW_ON_ERROR), 'scope_sha256'),
    'the projection carries no review receipt, scope digest or staff identity');
foreach (['another new computer' => ['new_device_identity_sha256' => str_repeat('9', 64)], 'another customer' => ['customer_id' => '11234567-89ab-4def-8123-456789abcdef'],
    'another original key' => ['allocation_request_key' => str_repeat('0', 32)]] as $name => $change) {
    replacement_refused(fn() => mp_cpr_bridge_read($pdo, $row, $change + $request), 'not_found', 'no relationship for ' . $name);
}
$newRow = $pdo->query("SELECT * FROM customer_benefit_protection_intents WHERE intent_id = '" . str_repeat('5', 32) . "'")->fetch();
replacement_refused(fn() => mp_cpr_bridge_read($pdo, $newRow, ['allocation_request_key' => str_repeat('7', 32)] + $request), 'not_found',
    'a replacement intent is never itself an original key');
replacement_check((int)$pdo->query('SELECT COUNT(*) FROM customer_protection_replacements')->fetchColumn() === 1, 'the read wrote nothing');
echo "PASS customer protection replacements: $checks checks\n";
