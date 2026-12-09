<?php
declare(strict_types=1);
require_once __DIR__.'/script_catalog_pins.php';

const WESTY_ALLOW_RECIPES = ['maint_clear_temp', 'fix_compact_os'];

final class WestyRecipeNotAllowed extends RuntimeException {}

function westy_recipe_allow_detail(int $clientId, string $catalogKey, string $pin, string $state): string
{
    return "client=$clientId recipe=$catalogKey pin=$pin state=$state";
}

/** The page and the guard judge the same newest row. Only the detail prefix belongs in the lookup. */
function westy_recipe_allow_decision(PDO $pdo, int $clientId, string $catalogKey): array
{
    $denied = ['state'=>'stopped', 'user_id'=>null, 'created_at'=>null];
    if ($clientId < 1 || !in_array($catalogKey, WESTY_ALLOW_RECIPES, true) || !isset(MP_SCRIPT_CATALOG_PINS[$catalogKey])) return $denied;
    $prefix = "client=$clientId recipe=$catalogKey pin=";
    $pattern = strtr($prefix, ['!'=>'!!', '_'=>'!_', '%'=>'!%', '\\'=>'!\\']).'%';
    try {
        $lock = $pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR SHARE' : '';
        $query = $pdo->prepare("SELECT user_id,actor_type,ai_staff_id,detail,created_at FROM audit_log
            WHERE tenant_id=? AND action='client_recipe_allow' AND detail LIKE ? ESCAPE '!'
            ORDER BY id DESC LIMIT 1".$lock);
        $query->execute([tenant_require(), $pattern]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['user_id'] < 1 || $row['actor_type'] !== 'user' || $row['ai_staff_id'] !== null
            || !preg_match('/ pin=([0-9a-f]{64}) state=allowed\z/', (string)$row['detail'], $match)
            || $row['detail'] !== westy_recipe_allow_detail($clientId, $catalogKey, $match[1], 'allowed')) return $denied;
        return ['state'=>hash_equals(MP_SCRIPT_CATALOG_PINS[$catalogKey], $match[1]) ? 'allowed' : 'changed',
            'user_id'=>(int)$row['user_id'], 'created_at'=>$row['created_at']];
    } catch (Throwable $error) {
        if ($error instanceof PDOException) {
            $state = (string)($error->errorInfo[0] ?? $error->getCode());
            if ($state === '40001' || str_starts_with($state, '08')
                || in_array((int)($error->errorInfo[1] ?? 0), [1205,1213,2006,2013,2055], true)) throw $error;
        }
        return $denied;
    }
}

function westy_recipe_allowed(PDO $pdo, int $clientId, string $catalogKey): bool
{
    return westy_recipe_allow_decision($pdo, $clientId, $catalogKey)['state'] === 'allowed';
}

function westy_recipe_allow_key_for_payload(string $payload): ?string
{
    // The approval library loads bootstrap. Pure Autonomy readers can run without application configuration.
    if (!function_exists('mp_approval_body_hash')) require_once __DIR__.'/automation_approval.php';
    $hash = mp_approval_body_hash($payload);
    foreach (WESTY_ALLOW_RECIPES as $key) {
        if (isset(MP_SCRIPT_CATALOG_PINS[$key]) && hash_equals(MP_SCRIPT_CATALOG_PINS[$key], $hash)) return $key;
    }
    return null;
}

function westy_recipe_allow_client(PDO $pdo, int $agentId): int
{
    $lock = $pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR SHARE' : '';
    return (int)tenant_query($pdo, 'SELECT c.id FROM clients c JOIN agents a ON a.client_id=c.id AND a.tenant_id=c.tenant_id
        WHERE c.tenant_id=? AND a.id=?'.$lock, [tenant_require(), $agentId])->fetchColumn();
}

function westy_recipe_person_act(PDO $pdo, string $payload, array $opts): bool
{
    $marker = $opts['person_act'] ?? null;
    $execution = array_key_exists('execution', $opts) ? $opts['execution'] : [];
    if (!is_array($marker) || count($marker) !== 3 || !array_key_exists('script_run_id', $marker)) return false;
    $uid = $marker['user_id'] ?? null;
    if (!is_int($uid) || $uid < 1 || !in_array($marker['entry'] ?? null, ['agent_queue_job','script_run_manual','script_run_row'], true)
        || !is_array($execution) || ($execution !== [] && (count($execution) !== 2
            || ($execution['kind'] ?? null) !== 'operator' || ($execution['subject_id'] ?? null) !== $uid))) return false;
    if (!function_exists('ai_staff_current') || ai_staff_current() !== null) return false;
    if ($marker['entry'] === 'script_run_row') {
        $id = $marker['script_run_id'] ?? null;
        if (!is_int($id) || $id <= 0 || $id !== ($opts['script_run_id'] ?? null)) return false;
        $body = script_run_admin_body($pdo, $id, $uid);
        return is_string($body) && hash_equals(mp_approval_body_hash($body), mp_approval_body_hash($payload));
    }
    if (($marker['script_run_id'] ?? null) !== null || ($opts['script_run_id'] ?? null) !== null
        || ($_SERVER['REQUEST_METHOD'] ?? null) !== 'POST') return false;
    $tenant = tenant_require();
    $user = function_exists('current_user') ? current_user() : null;
    $lock = $pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR SHARE' : '';
    return (int)($user['id'] ?? 0) === $uid && (int)($user['tenant_id'] ?? 0) === $tenant
        && (bool)tenant_query($pdo, 'SELECT id FROM users WHERE tenant_id=? AND id=? AND is_active=1'.$lock, [$tenant, $uid])->fetchColumn();
}

function westy_recipe_allow_guard(PDO $pdo, int $agentId, string $payload, array $opts): void
{
    $key = westy_recipe_allow_key_for_payload($payload);
    // This release of CompactOS requires a single person-approved repair card on a fenced endpoint.
    if ($key === 'fix_compact_os') {
        if (is_array($opts['execution'] ?? null) && repair_execution_recipe_card($pdo, $agentId, $payload, $opts['execution'])) return;
        throw new WestyRecipeNotAllowed('CompactOS requires approval of this repair card for this computer.');
    }
    if ($key === null || westy_recipe_allowed($pdo, westy_recipe_allow_client($pdo, $agentId), $key)
        || westy_recipe_person_act($pdo, $payload, $opts)
        || (is_array($opts['execution'] ?? null) && repair_execution_recipe_card($pdo, $agentId, $payload, $opts['execution']))) return;
    throw new WestyRecipeNotAllowed('An administrator has not allowed this fix to run by itself for this client.');
}

function westy_recipe_allow_delivery_ok(PDO $pdo, array $receipt, array $job, array $agent, ?int $observedDeliveryAt=null): bool
{
    $body = $job['payload'] ?? null;
    if ($body === null) return true;
    if (!is_string($body)) return false;
    $key = westy_recipe_allow_key_for_payload($body);
    if ($key === null) return true;
    $kind = $receipt['owner_kind'] ?? null;
    if ($kind === 'operator') return $key !== 'fix_compact_os';
    if (!in_array($kind, ['automation','schedule','westy'], true)) return false;
    if ($key !== 'fix_compact_os' && westy_recipe_allowed($pdo, (int)($agent['client_id'] ?? 0), $key)) return true;
    $jobId = (int)($job['id'] ?? 0);
    return $kind === 'automation' && $jobId > 0 && repair_execution_recipe_card($pdo, (int)($agent['id'] ?? 0), $body, ['kind'=>$kind] + $receipt,
        !empty($receipt['reserving']) ? null : $jobId, $observedDeliveryAt);
}

function westy_recipe_allow_cancel_queued(PDO $pdo, int $clientId, string $catalogKey): int
{
    if (!$pdo->inTransaction()) throw new LogicException('Recipe cancellation requires the Stop transaction.');
    if (!in_array($catalogKey, WESTY_ALLOW_RECIPES, true) || !isset(MP_SCRIPT_CATALOG_PINS[$catalogKey])) throw new DomainException('Unknown fix.');
    $tenant = tenant_require();
    // Stop owns the tenant and client locks. This initial candidate list is a consistent read.
    $operator = repair_execution_required($pdo) ? " AND NOT EXISTS (SELECT 1 FROM repair_executions r
        WHERE r.tenant_id=c.tenant_id AND r.agent_id=j.agent_id AND r.job_id=j.id AND r.owner_kind='operator')" : '';
    $jobs = tenant_query($pdo, script_runs_legacy_sql($pdo, "SELECT j.id,j.agent_id,j.payload FROM clients c
        JOIN agents a ON a.tenant_id=c.tenant_id AND a.client_id=c.id JOIN jobs j ON j.agent_id=a.id
        WHERE c.tenant_id=? AND c.id=? AND j.status='queued' AND j.picked_at IS NULL /*script_run_legacy*/", 'j').$operator,
        [$tenant, $clientId]);
    $matches = [];
    while ($job = $jobs->fetch(PDO::FETCH_ASSOC)) {
        if (is_string($job['payload']) && westy_recipe_allow_key_for_payload($job['payload']) === $catalogKey) {
            $matches[] = [(int)$job['id'], (int)$job['agent_id']];
        }
    }
    // A poll that won the individual job row before expiry keeps its pickup.
    // The UPDATE rechecks current client membership. At REPEATABLE READ its subquery may also
    // hold shared locks on matching agents until Stop commits. Saved-run links remain excluded.
    $expire = tenant_prepare($pdo, script_runs_legacy_sql($pdo, "UPDATE jobs SET status='expired',output=?,finished_at=?
        WHERE id=? AND agent_id=? AND status='queued' AND picked_at IS NULL
        AND EXISTS (SELECT 1 FROM clients c JOIN agents a ON a.tenant_id=c.tenant_id AND a.client_id=c.id
            WHERE a.id=jobs.agent_id AND c.tenant_id=? AND a.client_id=? /*!80000 FOR SHARE OF c */) /*script_run_legacy*/"));
    $now = gmdate('Y-m-d H:i:s');
    $count = 0;
    foreach ($matches as [$jobId, $agentId]) {
        $expire->execute(['Stopped by staff before delivery.', $now, $jobId, $agentId, $tenant, $clientId]);
        $count += $expire->rowCount();
    }
    return $count;
}

function westy_recipe_allow_skip(PDO $pdo, int $agentId, string $body): bool
{
    $key = westy_recipe_allow_key_for_payload($body);
    return $key === 'fix_compact_os' || $key !== null && !westy_recipe_allowed($pdo, westy_recipe_allow_client($pdo, $agentId), $key);
}
