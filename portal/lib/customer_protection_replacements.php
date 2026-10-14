<?php
declare(strict_types=1);
/**
 * Milepost — original-unit replacement relationships (T04 P6). Default off.
 *
 * One immutable relationship binds an ORIGINAL benefit intent (its unit's Gateway allocation,
 * protection resource and original request key, and the OLD physical binding, alias revision,
 * agent and job) to the selected NEW intent of the same unit on another computer. It is recorded
 * only at the existing reviewed INSTALL seam, by the actual current tenant admin or tech, for one
 * selected Windows computer and the exact reviewed package, when that person names the computer it
 * replaces. Every other fact comes from stored rows; nothing caller-supplied is authority.
 *
 * The relationship and the NEW computer's one canonical job are written in one transaction. The
 * job carries the ORIGINAL allocation and resource; no Gateway allocation, provider start,
 * purchase or end fact is made. The unit moves only when the Gateway later proves, from current
 * supplier readback, that the old computer has no installed and no licensed BEST and the new one is
 * installed, licensed and current. Until then both histories are kept as they are.
 *
 * The relationship is a reviewed staff request: never removal, installation or license proof. One
 * relationship per original intent and per new intent; a replacement's own intent is never
 * replaced again in this slice.
 */
require_once __DIR__ . '/customer_benefit_protection.php';

const MP_CPR_SCOPE_CONTEXT = 'milepost-protection-replacement-scope-v1';

/** Absence keeps every existing path unchanged: no relationship can be recorded or read without the table. */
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

/** SHA-256 of the immutable scope: tenant, customer, member, both intents, bindings and devices, company mapping. */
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

/**
 * The ORIGINAL intent of the replaced computer: the single job-created benefit intent of this
 * tenant, client and verified customer whose agent still holds that intent's physical binding
 * through the same current alias, and which is not itself the NEW side of a relationship.
 */
function mp_cpr_original_intent(PDO $pdo, array $ctx, int $oldAgentId): array
{
    $rows = tenant_query($pdo, "SELECT i.* FROM customer_benefit_protection_intents i
        JOIN customer_physical_binding_aliases a ON a.tenant_id = i.tenant_id AND a.binding_id = i.physical_binding_id
          AND a.agent_id = i.agent_id AND a.id = i.physical_binding_revision AND a.superseded_at IS NULL
        WHERE i.tenant_id = ? AND i.agent_id = ? AND i.client_id = ? AND i.customer_id = ? AND i.disposition = 'job_created'
          AND i.allocation_id IS NOT NULL AND i.protection_resource_id IS NOT NULL AND i.deployment_id IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM customer_protection_replacements r WHERE r.tenant_id = i.tenant_id AND r.new_intent_id = i.intent_id)",
        [$ctx['tenant_id'], $oldAgentId, $ctx['client_id'], $ctx['customer_id']])->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) throw new MpCbpRefused('replacement_original_unavailable');
    return $rows[0];
}

/**
 * Inside one active-tenant write: lock and re-read the current requester and both intents, then
 * record (or replay) the relationship and create (or return) the NEW computer's one canonical job
 * through bd_deploy_create, bound to the ORIGINAL allocation and resource. The existing start
 * guard rechecks admission, the NEW intent, its alias and the review window after its locks; the
 * review expiry is this staff-authorized create's only window. Any refusal writes nothing.
 *
 * @return array{relationship:array,deployment:array}
 */
function mp_cpr_record(PDO $pdo, array $ctx, array $original, array $new, array $user, array $customer, array $package, array $review, int $now): array
{
    return mp_active_tenant_write($pdo, $ctx['tenant_id'], static function () use ($pdo, $ctx, $original, $new, $user, $customer, $package, $review, $now): array {
        $actor = bd_deploy_current_actor($pdo, (int)$user['id'], true);
        if ($actor === null) throw new MpCbpRefused('customer_authorization_changed');
        $old = mp_cbp_intent_lock($pdo, (string)$original['intent_id']);
        $next = mp_cbp_intent_lock($pdo, (string)$new['intent_id']);
        $scope = mp_cpr_scope_sha256($old, $next);
        $existing = tenant_query($pdo, 'SELECT * FROM customer_protection_replacements
            WHERE tenant_id = ? AND (original_intent_id = ? OR new_intent_id = ?) FOR UPDATE',
            [$ctx['tenant_id'], (string)$old['intent_id'], (string)$next['intent_id']])->fetchAll(PDO::FETCH_ASSOC);
        $relationship = null;
        foreach ($existing as $row) {
            // The same review replays exactly; anything else naming either intent conflicts.
            if ($row['original_intent_id'] !== $old['intent_id'] || $row['new_intent_id'] !== $next['intent_id']
                || !hash_equals((string)$row['scope_sha256'], $scope) || (int)$row['requested_by'] !== $actor['id']
                || $row['confirmation_receipt_ref'] !== $review['idempotency_key']) {
                throw new MpCbpRefused($row['original_intent_id'] === $old['intent_id'] ? 'replacement_exists' : 'replacement_changed');
            }
            $relationship = $row;
        }
        if ($relationship === null) {
            if ($old['disposition'] !== 'job_created' || $old['allocation_id'] === null || $old['protection_resource_id'] === null
                || $old['deployment_id'] === null || $old['customer_id'] !== $ctx['customer_id'] || (int)$old['client_id'] !== $ctx['client_id']) {
                throw new MpCbpRefused('replacement_original_unavailable');
            }
            if ($next['disposition'] !== 'recorded' || $next['customer_id'] !== $ctx['customer_id'] || (int)$next['client_id'] !== $ctx['client_id']
                || $next['confirmation_receipt_ref'] !== $review['idempotency_key'] || (int)$next['requested_by'] !== $actor['id']) {
                throw new MpCbpRefused('customer_request_changed');
            }
            if ($next['identity_tenant'] !== $old['identity_tenant'] || $next['member_subject'] !== $old['member_subject']) {
                throw new MpCbpRefused('replacement_member_changed');
            }
            if ($next['physical_binding_id'] === $old['physical_binding_id'] || $next['device_identity_sha256'] === $old['device_identity_sha256']) {
                throw new MpCbpRefused('replacement_same_computer');
            }
            if ($next['company_ref'] !== $old['company_ref'] || (int)$next['mapping_revision'] !== (int)$old['mapping_revision']) {
                throw new MpCbpRefused('customer_mapping_changed');
            }
            $id = bin2hex(random_bytes(16));
            tenant_query($pdo, "INSERT INTO customer_protection_replacements (replacement_id, tenant_id, tenant_key, client_id, customer_id,
                identity_tenant, member_subject, replacement_request_key, original_intent_id, original_request_key, original_allocation_id,
                original_protection_resource_id, old_physical_binding_id, old_physical_binding_revision, old_device_identity_sha256, old_agent_id,
                old_deployment_id, new_intent_id, new_physical_binding_id, new_physical_binding_revision, new_device_identity_sha256, new_agent_id,
                company_ref, mapping_revision, package_ref, package_facts_hash, confirmation_receipt_ref, requested_by, requester_role, scope_sha256,
                relationship_revision, created_at)
                VALUES (?,?,'8west',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)", [
                $id, $ctx['tenant_id'], $ctx['client_id'], $ctx['customer_id'], (string)$old['identity_tenant'], (string)$old['member_subject'],
                bin2hex(random_bytes(16)), (string)$old['intent_id'], (string)$old['allocation_request_key'], (string)$old['allocation_id'],
                (string)$old['protection_resource_id'], (string)$old['physical_binding_id'], (int)$old['physical_binding_revision'],
                (string)$old['device_identity_sha256'], (int)$old['agent_id'], (int)$old['deployment_id'], (string)$next['intent_id'],
                (string)$next['physical_binding_id'], (int)$next['physical_binding_revision'], (string)$next['device_identity_sha256'],
                (int)$next['agent_id'], (string)$old['company_ref'], (int)$old['mapping_revision'], (string)$next['package_ref'],
                (string)$next['package_facts_hash'], (string)$next['confirmation_receipt_ref'], $actor['id'], $actor['role'], $scope,
                gmdate('Y-m-d H:i:s', $now)]);
            $relationship = tenant_query($pdo, 'SELECT * FROM customer_protection_replacements WHERE tenant_id = ? AND replacement_id = ?',
                [$ctx['tenant_id'], $id])->fetch(PDO::FETCH_ASSOC);
        }
        // The one canonical job of the NEW intent, for the ORIGINAL unit (an exact retry returns it).
        $deployment = bd_deploy_create($pdo, (int)$next['agent_id'], $package, $actor['id'], (string)$review['idempotency_key'],
            (string)$review['correlation_id'], $customer, ['intent_id' => (string)$next['intent_id'], 'intent_revision' => (string)$next['intent_revision'],
                'allocation_id' => (string)$old['allocation_id'], 'protection_resource_id' => (string)$old['protection_resource_id'],
                'lease_expires_at' => (int)$review['expires']]);
        return ['relationship' => $relationship, 'deployment' => $deployment];
    });
}

/**
 * The replacement branch of bd_deploy_handle_request, after the exact package and review checks
 * and the benefit context. Records the NEW intent with the unchanged seam, then the relationship
 * and its one job together. Never calls the Gateway.
 * @return array{0:string,1:string,2:?string} [flash level, message, intent id]
 */
function mp_cpr_handle_request(PDO $pdo, array $ctx, array $agentRow, array $user, array $customer, array $package, array $review, mixed $replaces): array
{
    try {
        if (!mp_cpr_storage_ready($pdo)) throw new MpCbpRefused('protection_unavailable', 503);
        $original = mp_cpr_original_intent($pdo, $ctx, mp_cpr_replaces_agent_id($replaces, (int)$agentRow['id']));
        $new = mp_cbp_record_intent($pdo, $ctx, $agentRow, $user, $customer, $package, $review, time());
        $result = mp_cpr_record($pdo, $ctx, $original, $new, $user, $customer, $package, $review, time());
    } catch (MpCbpRefused $e) {
        return ['err', mp_cpr_reason_text($e->reason), null];
    } catch (MpBitdefenderDeployRefused $e) {
        return ['err', mp_cpr_reason_text($e->getMessage()), null];
    } catch (Throwable) {
        return ['err', 'The replacement could not be recorded. Nothing was sent to either computer.', null];
    }
    if (($result['deployment']['duplicate'] ?? false) === true) {
        return ['ok', 'This replacement installation is already recorded. No second job was created.', (string)$new['intent_id']];
    }
    return ['ok', 'The installation of this customer\'s original protection on this replacement computer was started. It runs at the next agent check-in. The protection moves from the old computer only after the supplier shows it is no longer installed or licensed there and this computer is protected.', (string)$new['intent_id']];
}

/** Plain-language text for a replacement refusal. Never provider or agent text. */
function mp_cpr_reason_text(string $reason): string
{
    return match ($reason) {
        'replacement_unavailable' => 'Choose the customer computer this one replaces. Nothing was sent.',
        'replacement_not_included' => 'Only a customer\'s included protection can move to a replacement computer, and it is not available for this computer. Nothing was sent.',
        'replacement_original_unavailable' => 'That computer has no single started included protection of this customer that can move to a replacement. Nothing was sent.',
        'replacement_exists' => 'That computer\'s included protection already has a replacement computer. Nothing was sent.',
        'replacement_changed' => 'This computer is already recorded as a replacement for another computer. Nothing was sent.',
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
 * Bridge 'replacement-read': the relationship of this ORIGINAL intent (named by its original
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
