<?php
declare(strict_types=1);
/**
 * Milepost — original-unit replacement relationships (T04 P6): legacy history only.
 *
 * One immutable relationship bound an ORIGINAL benefit intent to the selected NEW intent of the same
 * unit on another computer, and was once recorded together with the NEW computer's job without any
 * current check of the old computer. That immediate path is removed: no relationship and no job is
 * recorded here any more, and a direct replacement request is refused. A replacement is now a
 * prepared step (customer_protection_replacement_prepare.php) whose job needs a fresh Gateway grant.
 *
 * Retained relationships stay readable by the Gateway ('replacement-read', unchanged), and a unit
 * with one is never adopted by the prepared path. A relationship is a staff request: never removal,
 * installation or license proof.
 */
require_once __DIR__ . '/customer_benefit_protection.php';

const MP_CPR_SCOPE_CONTEXT = 'milepost-protection-replacement-scope-v1';

/** Absence keeps every existing path unchanged: no relationship can be read without the table. */
function mp_cpr_storage_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    // Static metadata reads, inline so the tenancy guards can see them; no tenant data is touched.
    $found = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='customer_protection_replacements'")
        : $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='customer_protection_replacements'");
    return $ready = (bool)$found->fetchColumn();
}

/** The replaced computer named on the staff form: another computer's positive agent ID, or a refusal. */
function mp_cpr_replaces_agent_id(mixed $value, int $agentId): int
{
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1 || (int)$value > 4294967295 || (int)$value === $agentId) {
        throw new MpCbpRefused('replacement_unavailable');
    }
    return (int)$value;
}

/** SHA-256 of a retained relationship's immutable scope: tenant, customer, member, both intents, bindings and devices, company mapping. */
function mp_cpr_scope_sha256(array $original, array $new): string
{
    return hash('sha256', json_encode([MP_CPR_SCOPE_CONTEXT, (int)$original['tenant_id'], (string)$original['customer_id'],
        (string)$original['identity_tenant'], (string)$original['member_subject'], (string)$original['intent_id'],
        (string)$original['allocation_request_key'], (string)$original['allocation_id'], (string)$original['protection_resource_id'],
        (string)$original['physical_binding_id'], (int)$original['physical_binding_revision'], (string)$original['device_identity_sha256'],
        (string)$new['intent_id'], (string)$new['physical_binding_id'], (int)$new['physical_binding_revision'],
        (string)$new['device_identity_sha256'], (string)$original['company_ref'], (int)$original['mapping_revision']],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/** Plain-language text for a replacement refusal. Never provider or agent text. */
function mp_cpr_reason_text(string $reason): string
{
    return match ($reason) {
        'replacement_unavailable' => 'Choose the customer computer this one replaces. Nothing was sent.',
        'replacement_not_included' => 'Only a customer\'s included protection can move to a replacement computer, and it is not available for this computer. Nothing was sent.',
        'replacement_requires_preparation' => 'A replacement is recorded from the replacement section of this computer\'s installation page, and installed only after the old computer is confirmed free. Nothing was sent.',
        'replacement_original_unavailable' => 'That computer has no single started included protection of this customer that can move to a replacement. Nothing was sent.',
        'replacement_exists' => 'That computer\'s included protection already has a replacement computer. Nothing was sent.',
        'replacement_changed' => 'The replacement or the computer it replaces changed. Refresh and review it again. Nothing was sent.',
        'replacement_same_computer' => 'This is the same computer as the one it would replace. Nothing was sent.',
        'replacement_member_changed' => 'The customer\'s request for this computer names another person than the original protection. Nothing was sent.',
        default => mp_cbp_reason_text($reason),
    };
}

/** The closed relationship projection for the Gateway: opaque references, hashes, revisions and both intents only. */
function mp_cpr_projection(array $relationship, array $original, array $new, ?array $originalDeployment, ?array $newDeployment): array
{
    return ['replacement_id' => (string)$relationship['replacement_id'], 'replacement_request_key' => (string)$relationship['replacement_request_key'],
        'relationship_revision' => (string)$relationship['relationship_revision'], 'identity_tenant' => (string)$relationship['identity_tenant'],
        'member_subject' => (string)$relationship['member_subject'], 'company_ref' => (string)$relationship['company_ref'],
        'mapping_revision' => (int)$relationship['mapping_revision'], 'original' => mp_cbp_projection($original, $originalDeployment),
        'replacement' => mp_cbp_projection($new, $newDeployment), 'created_at' => (int)strtotime((string)$relationship['created_at'] . ' UTC')];
}

/**
 * Bridge 'replacement-read': the retained relationship of this ORIGINAL intent (named by its original
 * allocation request key) to the NEW computer's physical binding digest. Read-only: no write, no
 * job and no Gateway or provider call. No relationship is a definitive not_found.
 */
function mp_cpr_bridge_read(PDO $pdo, array $original, array $r): array
{
    if (!mp_cpr_storage_ready($pdo)) throw new MpCbpRefused('not_found', 404);
    $row = tenant_query($pdo, 'SELECT * FROM customer_protection_replacements WHERE tenant_id = ? AND original_intent_id = ? AND new_device_identity_sha256 = ?',
        [tenant_require(), (string)$original['intent_id'], $r['new_device_identity_sha256']])->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || $row['customer_id'] !== $r['customer_id'] || $row['original_request_key'] !== $r['allocation_request_key']) {
        throw new MpCbpRefused('not_found', 404);
    }
    $new = tenant_query($pdo, 'SELECT * FROM customer_benefit_protection_intents WHERE tenant_id = ? AND intent_id = ?',
        [tenant_require(), (string)$row['new_intent_id']])->fetch(PDO::FETCH_ASSOC);
    if (!is_array($new)) throw new MpCbpRefused('not_found', 404);
    $view = static fn(array $intent): ?array => $intent['deployment_id'] === null ? null
        : mp_cbp_deployment_view(bd_deploy_by_id($pdo, (int)$intent['deployment_id']));
    return mp_cpr_projection($row, $original, $new, $view($original), $view($new));
}
