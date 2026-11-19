<?php
declare(strict_types=1);

// Historical approval fixtures can load the gate alone. Without the reviewed pins there is no coverage.
if (is_file(__DIR__ . '/script_catalog_pins.php')) require_once __DIR__ . '/script_catalog_pins.php';

/** Compare material to the code catalog. No policy or script is obtained from request data. */
function automation_standing_covers_script(array $script, ?array $policy, array $catalogByKey): bool
{
    $tenantId = $script['tenant_id'] ?? null;
    if ((!is_int($tenantId) && !is_string($tenantId)) || (string)(int)$tenantId !== (string)$tenantId
        || (int)$tenantId < 1 || (int)$tenantId > 4294967295
        || !in_array($policy['tenant_id'] ?? null, [(int)$tenantId, (string)$tenantId], true)) return false;
    $revision = $policy['revision'] ?? null;
    if (!in_array($policy['enabled'] ?? null, [1, '1'], true) || (!is_int($revision) && !is_string($revision))
        || (string)(int)$revision !== (string)$revision
        || filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) return false;
    $ceiling = $policy['max_risk'] ?? null;
    $key = $script['catalog_key'] ?? null;
    if (!in_array($ceiling, ['low', 'medium'], true) || !is_string($key) || $key === ''
        || str_starts_with($key, 'community_') || isset($script['community_publication_id'])
        || isset($script['community_publisher_tenant_id'])) return false;

    // Normal saves and catalog replacements increment version, even if the bytes later match again.
    if (!in_array($script['version'] ?? null, [1, '1'], true)
        || !in_array($script['generated_by_ai'] ?? null, [0, '0'], true)) return false;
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
        if ($lock && !$pdo->inTransaction()) throw $error;
        return null;
    }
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
