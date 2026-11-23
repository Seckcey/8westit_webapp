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

/** Only the code catalog is immutable for this request. Policy, material and decisions come from the caller. */
function automation_standing_material_covered(string $kind, ?array $subject, array $script, array $standing): bool
{
    if (!function_exists('mp_builtin_script_catalog')) return false;
    static $catalog = null;
    $catalog ??= array_column(mp_builtin_script_catalog(), null, 'key');
    return $kind === 'script' ? automation_standing_covers_script($script, $standing, $catalog)
        : ($subject !== null && automation_standing_covers_subject($kind, $subject, $script, $standing, $catalog));
}

/** Locked, display and batched histories can arrive in different orders. IDs are unsigned BIGINTs. */
function automation_standing_latest_decision(?array $decisions): ?string
{
    if ($decisions === null) return 'unknown';
    if ($decisions === []) return null;
    $latestId = '';
    $decision = null;
    foreach ($decisions as $row) {
        $id = $row['id'] ?? null;
        if (!is_int($id) && !is_string($id)) return 'unknown';
        $id = (string)$id;
        if (!ctype_digit($id) || $id[0] === '0') return 'unknown';
        if (strlen($id) > strlen($latestId) || (strlen($id) === strlen($latestId) && strcmp($id, $latestId) > 0)) {
            $latestId = $id;
            $decision = $row['decision'] ?? null;
        }
    }
    return in_array($decision, ['approved', 'rejected'], true) ? $decision : 'unknown';
}

/** Personal approval is fingerprint-bound. Standing approval also needs the latest human decision in each history. */
function automation_standing_approval_source(string $personalState, string $kind, ?array $subject, ?array $script,
    ?array $standing, ?array $decisions, ?array $scriptDecisions = null, ?bool &$blockedByRejection = null): ?string
{
    $blockedByRejection = false;
    if ($personalState === MP_APPROVAL_APPROVED) return 'person';
    if (!in_array($standing['enabled'] ?? null, [1, '1'], true) || $script === null
        || !in_array($personalState, [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE], true)
        || !automation_standing_material_covered($kind, $subject, $script, $standing)) return null;
    $latest = [automation_standing_latest_decision($decisions)];
    if ($kind === 'automation') $latest[] = automation_standing_latest_decision($scriptDecisions);
    $blockedByRejection = in_array('rejected', $latest, true);
    return $blockedByRejection || in_array('unknown', $latest, true) ? null : 'standing';
}

/** A locking read uses the caller's transaction. No request, cross-connection or process cache. */
function automation_standing_read(PDO $pdo, bool $lock = false, ?int $tenantId = null): ?array
{
    if ($lock && !$pdo->inTransaction()) throw new LogicException('Standing approval requires an open transaction');
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR SHARE' : '';
    try {
        $tenantId ??= tenant_require();
        $row = tenant_query($pdo, 'SELECT tenant_id, enabled, max_risk, revision, set_by_user_id, set_at
            FROM automation_standing_policy WHERE tenant_id=?' . $suffix, [$tenantId], $tenantId)->fetch(PDO::FETCH_ASSOC);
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
    if (!automation_standing_material_covered($kind, $subject, $script, $widest)) return null;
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

/** Only a wider ceiling can supply an approval that is missing under the current policy. */
function automation_standing_wider_choices(?array $current): array
{
    return match (automation_standing_ceiling($current)) {
        'medium' => [],
        'low' => ['medium'],
        default => ['low', 'medium'],
    };
}

/** Return newly passing items for each requested ceiling, sorted by kind and then numeric ID.
 * All material reads are non-locking. The saver takes the tenant lock before the first snapshot read.
 * A failed read must reach the caller; an incomplete preview cannot authorize a save.
 */
function automation_standing_starting_items(PDO $pdo, ?array $current, array $choices): array
{
    $starts = array_fill_keys($choices, []);
    $tenantId = tenant_require();
    $previews = [];
    foreach (array_intersect($choices, automation_standing_wider_choices($current)) as $choice) {
        $previews[$choice] = ['tenant_id' => $tenantId, 'enabled' => 1, 'max_risk' => $choice,
            'revision' => max(1, (int)($current['revision'] ?? 0))];
    }
    if (!$previews) return $starts;

    foreach (['automation' => 'a', 'schedule' => 's'] as $kind => $prefix) {
        foreach (automation_approval_standing_material($pdo, $kind) as [$subject, $script, $decisions, $scriptDecisions]) {
            $passes = static function (?array $policy) use ($kind, $subject, $script, $decisions, $scriptDecisions): bool {
                $states = automation_approval_material_states($kind, $subject, $script, $decisions, $scriptDecisions, $policy);
                return automation_approval_gate($states['subject_state'], $states['script_state'])['ok'];
            };
            if ($passes($current)) continue;
            $id = (int)$subject['id'];
            $name = (string)($subject['name'] ?? '');
            foreach ($previews as $choice => $preview) {
                if ($passes($preview)) $starts[$choice][$prefix . $id] = trim($name) === '' ? '#' . $id : $name;
            }
        }
    }
    return $starts;
}

/** The browser's typed keys are used only to detect a change to the preview. */
function automation_standing_rendered_ids(?string $list): ?array
{
    if ($list === null) return null;
    if ($list === '') return [];
    $ids = [];
    foreach (explode(',', $list) as $key) {
        if (!preg_match('/\A[as]([1-9][0-9]{0,9})\z/', $key, $match) || (int)$match[1] > 4294967295) return null;
        $ids[$key] = true;
    }
    ksort($ids, SORT_NATURAL);
    return array_keys($ids);
}

/** Fit whole, server-recomputed keys and an overflow marker into the existing audit detail. */
function automation_standing_set_detail(string $change, array $startIds): string
{
    $detail = $change . ' starts_count=' . count($startIds) . ' starts=';
    $marker = '+more';
    $lastWithMarker = strlen($detail);
    foreach ($startIds as $index => $key) {
        $part = ($index === 0 ? '' : ',') . $key;
        if (strlen($detail) + strlen($part) > 512) return substr($detail, 0, $lastWithMarker) . $marker;
        $detail .= $part;
        // Keep complete keys up to the full limit unless a later key actually overflows.
        if (strlen($detail) + strlen($marker) <= 512) $lastWithMarker = strlen($detail);
    }
    return $detail;
}

/** The signed-in administrator owns this POST. Revision zero denotes the absence of a policy. */
function automation_standing_set_by_admin(PDO $pdo, string $choice, int $expectedRevision,
    bool $confirmRunning = false, ?string $renderedIds = ''): array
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
        return mp_active_tenant_write($pdo, $tenantId, static function (PDO $pdo) use (
            $tenantId, $userId, $choice, $enabled, $ceiling, $expectedRevision, $confirmRunning, $renderedIds, $denied
        ): array {
            $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $admin = tenant_query($pdo, "SELECT id FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1" . $lock,
                [$tenantId, $userId])->fetchColumn();
            if (!$admin) return $denied;
            // All setters own a fresh tenant-locked transaction. On the first save the INSERT locks the new key.
            // Taking a gap lock before that INSERT could deadlock two different tenants creating their first rows.
            $policyLock = $expectedRevision === 0 ? '' : $lock;
            $previous = tenant_query($pdo, 'SELECT tenant_id, revision, enabled, max_risk FROM automation_standing_policy
                WHERE tenant_id=?' . $policyLock, [$tenantId])->fetch(PDO::FETCH_ASSOC);
            if ((int)($previous['revision'] ?? 0) !== $expectedRevision) {
                return ['ok' => false, 'reason' => 'stale_revision', 'error' => 'Another administrator changed this policy. Reload and review the current setting.'];
            }
            $current = $previous ?: null;
            $startIds = [];
            if (in_array($choice, automation_standing_wider_choices($current), true)) {
                $startIds = array_keys(automation_standing_starting_items($pdo, $current, [$choice])[$choice]);
                if (automation_standing_rendered_ids($renderedIds) !== $startIds) {
                    return ['ok' => false, 'reason' => 'confirm_running', 'error' => 'The list of items that would start has changed. Review the list and save again.'];
                }
                if ($startIds && !$confirmRunning) {
                    return ['ok' => false, 'reason' => 'confirm_running', 'error' => 'Tick the box for your chosen setting to confirm which items will start running.'];
                }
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
            $change = "old_enabled=$oldEnabled old_max_risk=$oldCeiling old_revision=$expectedRevision new_enabled=$enabled new_max_risk=$ceiling new_revision=$revision";
            mp_audit_write($pdo, $tenantId, $userId, null, 'standing_approval_set', automation_standing_set_detail($change, $startIds), null, true);
            return ['ok' => true, 'revision' => $revision];
        });
    } catch (TenantScopeMissing|TenantNotScoped $error) {
        throw $error;
    } catch (Throwable $error) {
        return $unavailable;
    }
}
