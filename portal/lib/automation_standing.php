<?php
declare(strict_types=1);

// Historical approval fixtures can load the gate alone. Without the reviewed pins there is no coverage.
if (is_file(__DIR__ . '/script_catalog_pins.php')) require_once __DIR__ . '/script_catalog_pins.php';

/** Only a saved, enabled revision with a recognized ceiling can grant standing approval. */
function automation_standing_ceiling(?array $policy): ?string
{
    $revision = $policy['revision'] ?? null;
    $ceiling = $policy['max_risk'] ?? null;
    if (!in_array($policy['enabled'] ?? null, [1, '1'], true) || !in_array($ceiling, ['low', 'medium'], true)
        || (!is_int($revision) && !is_string($revision)) || (string)(int)$revision !== (string)$revision
        || filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) return null;
    return $ceiling;
}

/** Compare material to the code catalog. No policy or script is obtained from request data. */
function automation_standing_covers_script(array $script, ?array $policy, array $catalogByKey): bool
{
    $tenantId = $script['tenant_id'] ?? null;
    if ((!is_int($tenantId) && !is_string($tenantId)) || (string)(int)$tenantId !== (string)$tenantId
        || (int)$tenantId < 1 || (int)$tenantId > 4294967295
        || !in_array($policy['tenant_id'] ?? null, [(int)$tenantId, (string)$tenantId], true)) return false;
    $ceiling = automation_standing_ceiling($policy);
    $key = $script['catalog_key'] ?? null;
    if ($ceiling === null || !is_string($key) || $key === ''
        || str_starts_with($key, 'community_') || isset($script['community_publication_id'])
        || isset($script['community_publisher_tenant_id'])) return false;

    // Personal fingerprints bind local version. Standing approval binds the shipped material.
    if (!in_array($script['generated_by_ai'] ?? null, [0, '0'], true)) return false;
    $entry = $catalogByKey[$key] ?? null;
    if (!is_array($entry) || ($entry['key'] ?? null) !== $key) return false;
    $risk = $entry['risk_level'] ?? null;
    return ($risk === 'low' || ($risk === 'medium' && $ceiling === 'medium'))
        && function_exists('mp_catalog_pin_ok') && mp_catalog_pin_ok($entry)
        && function_exists('mp_catalog_entry_status') && mp_catalog_entry_status($entry, $script) === 'up_to_date'
        && hash_equals(MP_SCRIPT_CATALOG_PINS[$key], mp_approval_body_hash($script['body']));
}

function automation_standing_covers_subject(string $kind, array $subject, array $script, ?array $policy, array $catalogByKey): bool
{
    if ($kind !== 'automation' || !is_array($subject['v2_policy'] ?? null)
        || (string)($subject['tenant_id'] ?? '') !== (string)($script['tenant_id'] ?? '')
        || (int)($subject['script_id'] ?? 0) <= 0 || (string)$subject['script_id'] !== (string)($script['id'] ?? '')
        || !automation_standing_covers_script($script, $policy, $catalogByKey)) return false;
    return function_exists('automation_v2_contract') && automation_v2_contract($subject, $script)['ok'] === true;
}

/** Pass the state resolved from personal decisions alone. A refusal has no approval source. */
function automation_standing_approval_source(string $personalState, string $kind, ?array $subject, ?array $script, ?array $standing): ?string
{
    if ($personalState === MP_APPROVAL_APPROVED) return 'person';
    if (!in_array($standing['enabled'] ?? null, [1, '1'], true) || $script === null
        || !in_array($personalState, [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE], true)
        || !function_exists('mp_builtin_script_catalog')) return null;
    // Only code-defined entries are immutable for the request. Each policy and decision comes from the caller.
    static $catalog = null;
    $catalog ??= array_column(mp_builtin_script_catalog(), null, 'key');
    $covered = $kind === 'script' ? automation_standing_covers_script($script, $standing, $catalog)
        : ($subject !== null && automation_standing_covers_subject($kind, $subject, $script, $standing, $catalog));
    return $covered ? 'standing' : null;
}

/** A locking read uses the caller's transaction. No request, cross-connection or process cache. */
function automation_standing_read(PDO $pdo, bool $lock = false): ?array
{
    if ($lock && !$pdo->inTransaction()) throw new LogicException('Standing approval requires an open transaction');
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR SHARE' : '';
    try {
        $row = tenant_query($pdo, 'SELECT tenant_id, enabled, max_risk, revision, set_by_user_id, set_at
            FROM automation_standing_policy WHERE tenant_id=?' . $suffix, [tenant_require()])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $error) {
        // A missing table or an unreadable policy supplies no authority. Never continue a lost transaction.
        if ($lock && (automation_standing_transient_error($error) || !$pdo->inTransaction())) throw $error;
        return null;
    }
}

/** InnoDB can leave a transaction open after a lock wait. Its owner must handle that failure. */
function automation_standing_transient_error(Throwable $error): bool
{
    if (!$error instanceof PDOException) return false;
    $state = (string)($error->errorInfo[0] ?? $error->getCode());
    return $state === '40001' || str_starts_with($state, '08')
        || in_array((int)($error->errorInfo[1] ?? 0), [1205, 1213, 2006, 2013, 2055], true);
}

/** Persist the sources captured by the successful mutation, on its PDO before commit. */
function automation_standing_audit_use(PDO $pdo, int $agentId, array $use): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Standing approval audit requires the job transaction');
    $detail = $use['kind'] . '#' . $use['subject_id'] . ' script#' . $use['script_id']
        . ' item=' . $use['item'] . ' script=' . $use['script'] . ' rev=' . $use['revision'];
    mp_audit_write($pdo, tenant_require(), null, $agentId, 'standing_approval_used', $detail, null, true);
}

/** Explain a live exact-profile fix whose current ceiling no longer supplies a missing approval. Display only. */
function automation_standing_blocked_note(string $kind, ?array $subject, ?array $script, array $states, ?array $policy): ?string
{
    if ($kind !== 'automation' || empty($subject['is_enabled']) || $script === null || $policy === null
        || !in_array(automation_approval_effective_state($states['subject_state'], $states['script_state']),
            [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE], true)
        || array_diff([$states['subject_state'], $states['script_state']], [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE, MP_APPROVAL_APPROVED])) return null;
    $widest = ['enabled' => 1, 'max_risk' => 'medium'] + $policy;
    if (automation_standing_approval_source(MP_APPROVAL_UNREVIEWED, $kind, $subject, $script, $widest) !== 'standing') return null;
    $prefix = 'automation#' . (int)$subject['id'] . ' ';
    try {
        $audit = db()->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action='automation_toggle'
            AND detail LIKE ? ORDER BY id DESC LIMIT 1");
        $audit->execute([tenant_require(), $prefix . '%']);
        $detail = $audit->fetchColumn();
    } catch (PDOException $error) {
        $detail = false;
    }
    $why = is_string($detail) && str_starts_with($detail, $prefix . 'enabled approval=standing_policy rev=')
        ? 'The built-in scripts policy no longer covers it' : 'The current built-in scripts policy does not cover it';
    return 'It is switched on. ' . $why . ', so it will not run. Turn it off before approving it here.';
}

/** The signed-in administrator owns this POST. Revision zero denotes the absence of a policy. */
function automation_standing_set_by_admin(PDO $pdo, string $choice, int $expectedRevision): array
{
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/ai_staff.php';
    $denied = ['ok' => false, 'reason' => 'admin_required', 'error' => 'A signed-in administrator must save this policy.'];
    if (ai_staff_current() !== null || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return $denied;
    $user = current_user();
    $tenantId = tenant_require();
    if (($user['role'] ?? '') !== 'admin' || (int)($user['tenant_id'] ?? 0) !== $tenantId
        || (int)($user['id'] ?? 0) <= 0) return $denied;
    csrf_check();
    if (!in_array($choice, ['off', 'low', 'medium'], true) || $expectedRevision < 0 || $expectedRevision === PHP_INT_MAX) {
        return ['ok' => false, 'reason' => 'invalid_setting', 'error' => 'Choose a listed setting and reload the page if needed.'];
    }
    $userId = (int)$user['id'];
    $enabled = $choice === 'off' ? 0 : 1;
    $ceiling = $choice === 'off' ? 'low' : $choice;
    $unavailable = ['ok' => false, 'reason' => 'storage_unavailable', 'error' => 'The built-in scripts policy could not be saved.'];
    if ($pdo !== db() || $pdo->inTransaction()) return $unavailable;
    try {
        return mp_active_tenant_write($pdo, $tenantId, static function (PDO $pdo) use ($tenantId, $userId, $enabled, $ceiling, $expectedRevision, $denied): array {
            $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $admin = tenant_query($pdo, "SELECT id FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1" . $lock,
                [$tenantId, $userId])->fetchColumn();
            if (!$admin) return $denied;
            // All setters own a fresh tenant-locked transaction. On the first save the INSERT locks the new key.
            // Taking a gap lock before that INSERT could deadlock two different tenants creating their first rows.
            $policyLock = $expectedRevision === 0 ? '' : $lock;
            $previous = tenant_query($pdo, 'SELECT revision, enabled, max_risk FROM automation_standing_policy
                WHERE tenant_id=?' . $policyLock, [$tenantId])->fetch(PDO::FETCH_ASSOC);
            if ((int)($previous['revision'] ?? 0) !== $expectedRevision) {
                return ['ok' => false, 'reason' => 'stale_revision', 'error' => 'Another administrator changed this policy. Reload and review the current setting.'];
            }
            $revision = $expectedRevision + 1;
            $now = gmdate('Y-m-d H:i:s');
            $values = [$tenantId, $revision, $enabled, $ceiling, $userId, $now];
            $write = $previous === false
                ? tenant_query($pdo, 'INSERT INTO automation_standing_policy (tenant_id, revision, enabled, max_risk, set_by_user_id, set_at)
                    VALUES (?,?,?,?,?,?)', $values)
                : tenant_query($pdo, 'UPDATE automation_standing_policy SET revision=?, enabled=?, max_risk=?, set_by_user_id=?, set_at=?
                    WHERE tenant_id=? AND revision=?', [$revision, $enabled, $ceiling, $userId, $now, $tenantId, $expectedRevision]);
            if ($write->rowCount() !== 1) throw new RuntimeException('Policy save could not be confirmed');
            $history = tenant_query($pdo, 'INSERT INTO automation_standing_policy_history (tenant_id, revision, enabled, max_risk, set_by_user_id, set_at)
                VALUES (?,?,?,?,?,?)', $values);
            if ($history->rowCount() !== 1) throw new RuntimeException('Policy history could not be confirmed');
            $oldEnabled = (int)($previous['enabled'] ?? 0);
            $oldCeiling = (string)($previous['max_risk'] ?? 'low');
            mp_audit_write($pdo, $tenantId, $userId, null, 'standing_approval_set',
                "old_enabled=$oldEnabled old_max_risk=$oldCeiling old_revision=$expectedRevision new_enabled=$enabled new_max_risk=$ceiling new_revision=$revision", null, true);
            return ['ok' => true, 'revision' => $revision];
        });
    } catch (TenantScopeMissing|TenantNotScoped $error) {
        throw $error;
    } catch (Throwable $error) {
        return $unavailable;
    }
}
