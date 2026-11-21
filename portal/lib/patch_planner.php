<?php
/** Deterministic monthly Windows update plans. Only an administrator can start a draft. */
declare(strict_types=1);
require_once __DIR__.'/patch.php';
require_once __DIR__.'/ai_staff.php';
require_once __DIR__.'/client_autonomy.php';

function patch_planner_month(int $nowTs): string
{
    return gmdate('Y-m-01', $nowTs);
}

function patch_planner_due(int $nowTs): bool
{
    return (int)gmdate('j', $nowTs) <= 7;
}

function patch_planner_ring_order(array $occupied): array
{
    return array_values(array_intersect(['canary', 'early', 'broad'], $occupied));
}

/** Only enabled windows belonging to this client are candidates. */
function patch_planner_window_id(array $ids): ?int
{
    return count($ids) === 1 ? (int)$ids[0] : null;
}

function patch_planner_review_classes(array $classes): bool
{
    foreach ($classes as $class) {
        if (is_string($class) && in_array(strtolower(str_replace(' ', '', $class)),
            ['drivers', 'featurepacks', 'featureupdates', 'upgrades'], true)) return true;
    }
    return false;
}

/** Evaluate the same inherited policy for every visible computer, using one tenant-wide assignment read. */
function patch_planner_review_scopes(array $agents, array $assignments): array
{
    $review = [];
    foreach ($agents as $agent) {
        $scopes = policy_scope_chain($agent);
        $effective = policy_resolve($scopes, $assignments);
        $classes = $effective['patch_settings']['auto_approve'] ?? patch_default_settings()['auto_approve'];
        if (!is_array($classes) || !patch_planner_review_classes($classes)) continue;
        foreach ($scopes as [$type, $id]) $review[policy_scope_key($type, $id)] = true;
    }
    return $review;
}

function patch_planner_skip(PDO $pdo, int $clientId, string $month, string $reason): ?int
{
    mp_audit_write($pdo, tenant_require(), null, null, 'patch_plan_skip', "client=$clientId month=$month reason=$reason", '', true);
    return null;
}

function patch_planner_draft(PDO $pdo, int $clientId, int $nowTs): ?int
{
    $tenant = tenant_require();
    $month = patch_planner_month($nowTs);
    return mp_active_tenant_write($pdo, $tenant, static function () use ($pdo, $tenant, $clientId, $nowTs, $month): ?int {
        $skip = static fn(string $reason): ?int => patch_planner_skip($pdo, $clientId, $month, $reason);
        if (!patch_planner_due($nowTs)) return $skip('outside_first_week');
        if (!ai_staff_enabled($pdo)) return $skip('ai_staff_disabled');
        $client = client_autonomy_find($pdo, $clientId);
        if (!$client) return $skip('client_unavailable');
        $policy = client_autonomy_locked_row($pdo, $clientId);
        // Both history writers read the sponsor. Acquire that lock before the role lock, as the Supervisor does.
        ai_staff_sponsor_now($pdo);
        $member = ai_staff_member($pdo, 'patch_planner', true);
        if (!$member || $member['status'] !== 'active') return $skip('planner_inactive');
        if ($policy['stopped_at'] !== null) return $skip('client_stopped');
        if ($policy['updates_stopped_at'] !== null) return $skip('updates_stopped');
        $pauseEnd = $policy['updates_paused_until'];
        if (($pauseEnd === null && $policy['updates_paused_at'] !== null)
            || ($pauseEnd !== null && $pauseEnd > gmdate('Y-m-d H:i:s', $nowTs))) {
            return $skip('updates_paused');
        }
        if (!patch_enabled()) return $skip('patch_disabled');
        $staffId = (int)$member['id'];
        if ($staffId < 1 || $staffId > 4294967295) throw new OverflowException('Planner id does not fit the rollout stamp.');
        $exists = tenant_query($pdo, "SELECT id FROM patch_rollouts WHERE tenant_id=? AND created_by_ai_staff_id=?
            AND scope_type='client' AND scope_id=? AND planned_for=?", [$tenant, $staffId, $clientId, $month]);
        if ($exists->fetchColumn() !== false) return $skip('already_drafted');

        $agents = $pdo->prepare('SELECT id,os_name FROM agents WHERE tenant_id=? AND client_id=? AND is_archived=0');
        $agents->execute([$tenant, $clientId]);
        $windowsAgents = [];
        foreach ($agents as $agent) {
            if (mp_agent_platform($agent) === 'windows') $windowsAgents[] = (int)$agent['id'];
        }
        if (!$windowsAgents) return $skip('no_windows_computers');
        $scope = ['scope_type'=>'client', 'scope_id'=>$clientId];
        $occupied = [];
        foreach (['canary', 'early', 'broad'] as $ring) {
            if (array_intersect($windowsAgents, patch_ring_agents($scope, $ring))) $occupied[] = $ring;
        }
        $rings = patch_planner_ring_order($occupied);
        if (!$rings) return $skip('no_eligible_ring');

        $windows = tenant_query($pdo, "SELECT id FROM maintenance_windows WHERE tenant_id=? AND scope_type='client'
            AND scope_id=? AND is_enabled=1 ORDER BY id LIMIT 2 FOR UPDATE", [$tenant, $clientId])->fetchAll(PDO::FETCH_COLUMN);
        $suffix = ' updates, '.gmdate('M Y', $nowTs);
        $name = mb_substr($client['name'], 0, 128 - mb_strlen($suffix)).$suffix;
        try {
            // The rollout schema supplies rollout_create's 1440 minute and 20 percent defaults.
            tenant_query($pdo, "INSERT INTO patch_rollouts
                (tenant_id,name,scope_type,scope_id,window_id,ring_order,status,created_by,created_by_ai_staff_id,planned_for)
                VALUES (?,?,'client',?,?,?,'draft',NULL,?,?)",
                [$tenant, $name, $clientId, patch_planner_window_id($windows), json_encode($rings, JSON_THROW_ON_ERROR), $staffId, $month]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && str_contains((string)($e->errorInfo[2] ?? ''), 'uq_patch_planner_month')) {
                return $skip('already_drafted');
            }
            throw $e;
        }
        $rolloutId = (int)$pdo->lastInsertId();
        $noCanary = !in_array('canary', $rings, true);
        ai_staff_scope($pdo, $member, static function () use ($pdo, $tenant, $member, $clientId, $month, $rolloutId, $noCanary): void {
            ai_staff_action($pdo, $member, 'recorded', 'patch_plan_draft', [
                'action_class'=>'C0', 'client_id'=>$clientId, 'detail'=>['rollout_id'=>$rolloutId, 'planned_for'=>$month, 'no_canary'=>$noCanary],
            ]);
            mp_audit_write($pdo, $tenant, null, null, 'patch_rollout_create',
                "rollout#$rolloutId client:$clientId month=$month".($noCanary ? ' no_canary' : ''), '', true);
        });
        return $rolloutId;
    });
}

/** One bound tenant. Each client's draft and both history rows commit together. */
function patch_planner_run(PDO $pdo, int $nowTs): int
{
    if (!patch_planner_due($nowTs)) return 0;
    $clients = tenant_query($pdo, 'SELECT id FROM clients WHERE tenant_id=? ORDER BY id', [tenant_require()])->fetchAll(PDO::FETCH_COLUMN);
    $drafts = 0;
    $errors = 0;
    foreach ($clients as $id) {
        try {
            if (patch_planner_draft($pdo, (int)$id, $nowTs) !== null) ++$drafts;
        } catch (TenantLifecycleInvalid $e) { throw $e; }
        catch (Throwable $e) {
            ++$errors;
            error_log('Update Planner could not finish client '.(int)$id.' in tenant '.tenant_require().' ('.$e::class.').');
        }
    }
    if ($errors > 0) throw new RuntimeException('Update Planner could not finish every client.');
    return $drafts;
}
