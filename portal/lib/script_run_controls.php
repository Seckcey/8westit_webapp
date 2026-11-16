<?php
/** Run controls. No routes, include-time work, remote execution or implicit replay. */
declare(strict_types=1);
require_once __DIR__ . '/script_run_lifecycle.php';

/** Caller owns this tenant's mutex, before any catalog, agent, job or repair lock. */
function script_run_lock_affected(PDO $pdo, ?int $scriptId = null): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Affected runs require the team transaction');
    if (!script_runs_storage_available($pdo)) {
        // Old schemas with ordinary work remain usable; unrelated tenants never veto them.
        script_runs_assert_legacy_tenant($pdo, tenant_require());
        try {
            if (tenant_query($pdo, 'SELECT id FROM script_runs WHERE tenant_id=? AND closed_at IS NULL LIMIT 1',
                [tenant_require()])->fetchColumn()) throw new ScriptRunUnavailable('Script-run storage unavailable');
        } catch (PDOException $error) {
            if (!script_runs_missing_schema($error)) throw $error;
        }
        return [];
    }
    // This is a current locking read AFTER the tenant lock, not a discovery snapshot.
    // Include closed history: deleting the catalog row also changes its nullable FK.
    $runs = $scriptId === null
        ? tenant_query($pdo, 'SELECT * FROM script_runs WHERE tenant_id=? ORDER BY id FOR UPDATE', [tenant_require()])->fetchAll(PDO::FETCH_ASSOC)
        : tenant_query($pdo, 'SELECT * FROM script_runs WHERE tenant_id=? AND script_id=? ORDER BY id FOR UPDATE',
            [tenant_require(), $scriptId])->fetchAll(PDO::FETCH_ASSOC);
    return script_run_lock_target_sets($pdo, $runs);
}

/** All parent locks must already be held, in ID order, before entering this loop. */
function script_run_lock_target_sets(PDO $pdo, array $runs): array
{
    $sets = [];
    foreach ($runs as $run) {
        $targets = tenant_query($pdo, 'SELECT * FROM script_run_targets WHERE tenant_id=? AND run_id=? ORDER BY agent_id FOR UPDATE',
            [tenant_require(), (int)$run['id']])->fetchAll(PDO::FETCH_ASSOC);
        if (!$targets || count($targets) !== (int)$run['target_count'] || count($targets) > 500) {
            throw new ScriptRunRefused('Run target storage inconsistent');
        }
        $sets[] = ['run' => $run, 'targets' => $targets];
    }
    return $sets;
}

function script_run_pending_children(array $sets): array
{
    $pending = [];
    foreach ($sets as $set) foreach ($set['targets'] as $target) {
        if ($target['state'] === 'pending') $pending[] = $target;
    }
    return $pending;
}

/** Reuses all held locks; delivered children are neither expired nor folded by withdrawal. */
function script_run_close_sets(PDO $pdo, array $sets, array $jobs, array $repairs, string $reason,
    string $now, ?int $actorId = null): int
{
    $closed = 0;
    foreach ($sets as $set) {
        $run = $set['run']; $targets = $set['targets'];
        $before = script_run_outcomes($run, $targets)['totals'];
        if ($run['closed_at'] !== null && $before['pending'] === 0) continue;
        if ($run['closed_at'] === null) {
            $run['closed_at'] = $now; $run['close_reason'] = $reason; $run['phase'] = 'closed';
        }
        foreach ($targets as &$target) if ($target['state'] === 'pending') {
            script_run_close_target($pdo, $run, $target, $jobs[(int)$target['job_id']] ?? null,
                $repairs[(int)$target['job_id']] ?? null, $reason, $now);
            $closed++;
        }
        unset($target);
        script_run_finish($pdo, $run, $targets, $now, true);
        if ($reason === 'script_withdrawn') script_run_audit($pdo, $actorId, null, 'withdrawn',
            ['run_id' => (int)$run['id'], 'reason' => $reason, 'remaining' => $before['pending'],
             'sent' => array_sum(array_map(static fn(array $t): int => $t['sent_at'] === null ? 0 : 1, $targets))]);
    }
    return $closed;
}

/** Catalog entry points call this before locking the library/decision, never from a callback holding them. */
function script_run_lock_catalog_roots(PDO $pdo, int $scriptId): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Catalog roots require the team transaction');
    $q = $pdo->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');
    $q->execute([tenant_require()]);
    if (!$q->fetchColumn()) throw new ScriptRunRefused('Your team is unavailable');
    return script_run_lock_affected($pdo, $scriptId);
}

/** Admin controller owns permission/CSRF. No ordinary operator may remove a shared built-in. */
function script_run_delete_catalog(PDO $pdo, int $scriptId): bool
{
    return script_run_retry_transaction($pdo, static function () use ($pdo, $scriptId): bool {
        $sets = script_run_lock_catalog_roots($pdo, $scriptId);
        $script = tenant_query($pdo, 'SELECT id FROM scripts WHERE id=? AND tenant_id=? FOR UPDATE',
            [$scriptId, tenant_require()])->fetchColumn();
        if (!$script) return false;
        // Child and repair locks come last; DELETE's FK updates reuse held parent locks.
        [$jobs, $repairs] = script_run_lock_children($pdo, script_run_pending_children($sets));
        script_run_close_sets($pdo, $sets, $jobs, $repairs, 'script_withdrawn',
            (string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn());
        return tenant_query($pdo, 'DELETE FROM scripts WHERE id=? AND tenant_id=?',
            [$scriptId, tenant_require()])->rowCount() === 1;
    });
}

/** The later CSRF controller supplies the revision actually displayed to the authenticated person. */
function script_run_continue(PDO $pdo, int $runId, int $actorId, int $revision, string $action,
    bool $acknowledgePause = false): array
{
    if (!in_array($action, ['resume', 'release'], true) || $revision < 1) throw new ScriptRunRefused('Invalid continuation');
    require_once __DIR__ . '/script_run_admission.php';
    if (!script_runs_enabled() || !script_run_admission_storage_available($pdo)) throw new ScriptRunUnavailable('Script-run admission unavailable');
    return script_run_transaction($pdo, $runId, static function (array $run, array $targets, array $tenant, string $now)
        use ($pdo, $actorId, $revision, $action, $acknowledgePause): array {
        if (!script_runs_enabled() || $tenant['status'] !== 'active') throw new ScriptRunRefused('Run access changed');
        $ids = array_unique([(int)$run['created_by'], $actorId]); sort($ids, SORT_NUMERIC);
        $users = [];
        foreach ($ids as $id) $users[$id] = tenant_query($pdo, 'SELECT * FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
            [tenant_require(), $id])->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach ($users as $user) if (!script_run_can_execute($user, tenant_require())) throw new ScriptRunRefused('Run access changed');
        $creator = json_decode($run['creator_snapshot_json'], true);
        if ((int)($creator['id'] ?? 0) !== (int)$run['created_by']) throw new ScriptRunRefused('Run creator changed');
        // A committed action/revision is permanently idempotent, even after subsequent receipts.
        // The bounded audit contains the reviewed revision; no new schema or mutable request key.
        $acceptedQuery = $pdo->prepare('SELECT 1 FROM audit_log WHERE tenant_id=? AND user_id=? AND action=?
            AND JSON_UNQUOTE(JSON_EXTRACT(detail,\'$.run_id\'))=?
            AND JSON_UNQUOTE(JSON_EXTRACT(detail,\'$.revision\'))=? LIMIT 1');
        $acceptedQuery->execute([tenant_require(), $actorId, $action === 'resume' ? 'script_run_resumed' : 'script_run_released',
             (string)$run['id'], (string)$revision]);
        $accepted = $acceptedQuery->fetchColumn();
        if ($accepted) return ['ok' => true, 'changed' => false, 'revision' => (int)$run['revision']];
        $catalog = script_run_catalog($pdo, $run);
        // This infrequent operator action locks its children after current users/catalog.
        // Refresh time AFTER waits, then fold even outcomes that became due while waiting.
        // Changed evidence commits, but invalidates the displayed review and needs refresh.
        [$jobs, $repairs] = script_run_lock_children($pdo, $targets);
        $now = (string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $changed = script_run_fold_due($pdo, $run, $targets, $jobs, $repairs, $tenant, $now);
        $summary = script_run_finish($pdo, $run, $targets, $now, $changed);
        if ($summary['changed']) return ['ok' => false, 'changed' => true, 'error' => 'Run changed; refresh the reviewed results.'];
        if ((int)$run['revision'] !== $revision) throw new ScriptRunRefused('Run changed; refresh the reviewed results');
        if ($run['closed_at'] !== null || $run['expires_at'] <= $now || $summary['totals']['pending'] === 0) {
            throw new ScriptRunRefused('Run cannot continue');
        }
        if ($catalog['reason'] !== '') throw new ScriptRunRefused($catalog['reason']);
        if ($action === 'release') {
            if ($run['phase'] !== 'awaiting_release' || $run['released_at'] !== null) throw new ScriptRunRefused('Pilot is not awaiting release');
            $pilot = null;
            foreach ($targets as $target) if ((int)$target['agent_id'] === (int)$run['pilot_agent_id']) $pilot = $target;
            if (!$pilot || $pilot['sent_at'] === null || in_array($pilot['state'], ['pending','sent'], true)) throw new ScriptRunRefused('Pilot result unavailable');
            if (($run['paused_at'] !== null || $pilot['state'] !== 'succeeded') && !$acknowledgePause) throw new ScriptRunRefused('Acknowledge the pilot outcome before release');
        } elseif ($run['paused_at'] === null && !in_array('admission_access_changed', array_column($targets, 'reason_code'), true)) {
            throw new ScriptRunRefused('Run is not paused or awaiting an authorized admission actor');
        }
        $remaining = count(array_filter($targets, static fn(array $t): bool => $t['state'] === 'pending'
            || ($t['state'] === 'sent' && $t['slot_expires_at'] !== null && $t['slot_expires_at'] > $now)));
        $epoch = (int)$run['review_epoch'] + 1;
        $floor = script_run_resume_floor($remaining);
        $runId = (int)$run['id'];
        tenant_query($pdo, 'UPDATE script_run_targets SET review_epoch=?,
            reason_code=CASE WHEN state=\'pending\' AND reason_code IN (\'admission_access_changed\',\'execution_guard_deny\')
                THEN \'\' ELSE reason_code END WHERE tenant_id=? AND run_id=?
            AND (state=\'pending\' OR (state=\'sent\' AND slot_expires_at>?))', [$epoch, tenant_require(), $runId, $now]);
        $snapshot = script_run_canonical_json(script_run_actor_snapshot(tenant_require(), $users[$actorId]));
        tenant_query($pdo, 'UPDATE script_runs SET phase=?, paused_at=NULL, pause_reason=\'\', review_epoch=?, resume_sample_floor=?,
            admission_actor_id=?, admission_actor_json=?, admission_revision=admission_revision+1,
            resumed_by=?, resumed_at=?, released_by=?, released_at=?, revision=revision+1 WHERE tenant_id=? AND id=?',
            [$action === 'release' ? 'rest' : $run['phase'], $epoch, $floor, $actorId, $snapshot,
             $action === 'resume' ? $actorId : $run['resumed_by'], $action === 'resume' ? $now : $run['resumed_at'],
             $action === 'release' ? $actorId : $run['released_by'], $action === 'release' ? $now : $run['released_at'], tenant_require(), $runId]);
        $outcomes = $summary['epoch'];
        script_run_audit($pdo, $actorId, null, $action === 'resume' ? 'resumed' : 'released',
            ['run_id' => $runId, 'creator_id' => (int)$run['created_by'], 'actor_id' => $actorId, 'revision' => $revision,
             'previous_epoch' => (int)$run['review_epoch'], 'review_epoch' => $epoch, 'floor' => $floor, 'remaining' => $remaining,
             'admission_revision' => (int)$run['admission_revision'] + 1, 'failed' => $outcomes['failed'],
             'unknown' => $outcomes['unknown'], 'succeeded' => $outcomes['succeeded'], 'received' => $outcomes['received']]);
        return ['ok' => true, 'changed' => true, 'revision' => $revision + 1, 'review_epoch' => $epoch, 'floor' => $floor];
    });
}

function script_run_resume(PDO $pdo, int $runId, int $actorId, int $revision): array
{
    return script_run_continue($pdo, $runId, $actorId, $revision, 'resume');
}

function script_run_release(PDO $pdo, int $runId, int $actorId, int $revision, bool $acknowledgePause = false): array
{
    return script_run_continue($pdo, $runId, $actorId, $revision, 'release', $acknowledgePause);
}

/** Advisory only: one indexed snapshot for an idle run, with no transaction or row locks.
 * A zero-row platform-column probe is cached once per connection/request for older schemas.
 * Only existing device-specific waits need additional nonlocking cause checks. Paused runs
 * defer wait recovery until continuation; deadlines, receipts and invalid intent still converge.
 * A positive result grants nothing: reconciliation re-reads everything under the usual locks.
 */
function script_run_reconcile_needed(PDO $pdo, int $runId): bool
{
    if ($pdo->inTransaction()) throw new LogicException('Reconcile preview requires a fresh transaction');
    require_once __DIR__ . '/script_run_admission.php';
    static $platformFields;
    $platformFields ??= new WeakMap();
    try {
        if (!isset($platformFields[$pdo])) {
            try {
                $pdo->query('SELECT platform FROM agents LIMIT 0')->closeCursor();
                $platformFields[$pdo] = "'platform',a.platform,";
            } catch (PDOException $error) {
                if ((int)($error->errorInfo[1] ?? 0) !== 1054) throw $error;
                // Match SELECT * on older schemas: an absent key derives from os_name.
                // A present NULL/unknown platform must keep its explicit meaning instead.
                $platformFields[$pdo] = '';
            }
        }
        $platformField = $platformFields[$pdo];
        $row = tenant_query($pdo, "SELECT s.*,
            JSON_OBJECT('id',r.id,'created_by',r.created_by,'admission_actor_id',r.admission_actor_id,
                'creator_snapshot_json',CAST(r.creator_snapshot_json AS CHAR),
                'admission_actor_json',CAST(r.admission_actor_json AS CHAR),
                'script_body',r.script_body,'script_language',r.script_language,'script_sha256',r.script_sha256,
                'approval_fingerprint',r.approval_fingerprint,'closed_at',r.closed_at,'paused_at',r.paused_at,
                'settled_at',r.settled_at,'expires_at',CAST(r.expires_at AS CHAR)) AS reconcile_run,
            JSON_OBJECT('creator',JSON_OBJECT('id',u.id,'tenant_id',u.tenant_id,'role',u.role,
                    'is_active',u.is_active,'suite_subject',u.suite_subject),
                'actor',JSON_OBJECT('id',v.id,'tenant_id',v.tenant_id,'role',v.role,
                    'is_active',v.is_active,'suite_subject',v.suite_subject)) AS reconcile_users,
            (SELECT JSON_ARRAYAGG(JSON_OBJECT(
                'target',JSON_OBJECT('agent_id',t.agent_id,'client_id_snapshot',t.client_id_snapshot,
                    'credential_sha256',t.credential_sha256,'state',t.state,'reason_code',t.reason_code,
                    'slot_expires_at',CAST(t.slot_expires_at AS CHAR),'result_received_at',t.result_received_at),
                'agent',JSON_OBJECT('id',a.id,'client_id',a.client_id,'is_archived',a.is_archived,
                    'agent_uid',a.agent_uid,'auth_token_hash',a.auth_token_hash,'isolated',a.isolated,
                    'os_name',a.os_name,'agent_version',a.agent_version,$platformField
                    'capabilities_json',CAST(a.capabilities_json AS CHAR)),
                'client_present',c.id,'job_status',j.status))
                FROM script_run_targets t FORCE INDEX (idx_script_run_targets_run_state)
                LEFT JOIN agents a ON a.id=t.agent_id AND a.tenant_id=t.tenant_id
                LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=t.tenant_id
                LEFT JOIN jobs j ON j.id=t.job_id AND j.agent_id=t.agent_id AND j.script_run_id=t.run_id
                WHERE t.tenant_id=r.tenant_id AND t.run_id=r.id AND t.state IN ('pending','sent')) AS reconcile_targets,
            (SELECT JSON_ARRAYAGG(JSON_OBJECT('id',d.id,'fingerprint',d.fingerprint,'decision',d.decision))
                FROM automation_approval_decisions d
                WHERE d.tenant_id=r.tenant_id AND d.subject_type='script' AND d.subject_id=r.script_id) AS reconcile_decisions,
            tn.status AS reconcile_tenant, UTC_TIMESTAMP() AS reconcile_now
            FROM script_runs r
            JOIN tenants tn ON tn.id=r.tenant_id
            LEFT JOIN scripts s ON s.id=r.script_id AND (s.tenant_id=r.tenant_id OR s.tenant_id IS NULL)
            LEFT JOIN users u ON u.id=r.created_by AND u.tenant_id=r.tenant_id
            LEFT JOIN users v ON v.id=r.admission_actor_id AND v.tenant_id=r.tenant_id
            WHERE r.tenant_id=? AND r.id=?", [tenant_require(), $runId])->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if (!script_runs_missing_schema($error)) throw $error;
        // Preserve settlement on older/partial ancillary schemas; the locked path owns compatibility.
        return true;
    }
    if (!$row) return false;
    $run = json_decode($row['reconcile_run'], true, 512, JSON_THROW_ON_ERROR);
    $evidence = json_decode($row['reconcile_targets'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    $now = (string)$row['reconcile_now'];
    if ($run['closed_at'] === null && ($row['reconcile_tenant'] !== 'active' || $run['expires_at'] <= $now)) return true;
    if (!$evidence) return $run['settled_at'] === null;
    $pending = []; $agents = []; $clients = []; $waits = [];
    foreach ($evidence as $item) {
        $target = $item['target'];
        if ($target['state'] === 'sent') {
            if ($target['result_received_at'] === null && ($target['slot_expires_at'] === null
                || $target['slot_expires_at'] <= $now || in_array($item['job_status'], ['done', 'error'], true))) return true;
            continue;
        }
        if ($run['closed_at'] !== null) return true;
        $pending[] = $target;
        $agent = $item['agent'];
        $agents[(int)$target['agent_id']] = $agent['id'] === null ? [] : $agent;
        $clients[(int)$agent['client_id']] = $item['client_present'];
    }
    if (!$pending) return $run['closed_at'] === null;
    $people = json_decode($row['reconcile_users'], true, 512, JSON_THROW_ON_ERROR);
    $users = [(int)$run['created_by'] => $people['creator'], (int)$run['admission_actor_id'] => $people['actor']];
    $decisions = json_decode($row['reconcile_decisions'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    $catalogReason = script_run_catalog_reason($run, $row['id'] === null ? null : $row, $decisions);
    foreach ($pending as $target) {
        $agent = $agents[(int)$target['agent_id']];
        if (!$agent || !empty($agent['is_archived'])) continue;
        $waits[(int)$target['agent_id']] = script_run_recheck_wait($pdo, $run, $target, $agent, $users);
    }
    $reviews = script_run_pending_reviews($run, $pending, $agents, $users, $clients, $catalogReason, $waits);
    foreach ($pending as $target) {
        $review = $reviews[(int)$target['agent_id']];
        if ($review['close'] || ($review['reason'] !== '' && $review['reason'] !== $target['reason_code'])
            || ($review['reason'] === '' && in_array($target['reason_code'],
                ['admission_access_changed','script_review_required','script_version_changed','script_approval_unavailable',
                 'stopped','execution_guard_deny','capability_changed'], true))) return true;
    }
    return false;
}

/** Current pending-intent checks for cron, including computers that never poll again.
 * Locks agents by ID, users by ID, clients by ID, catalog/decisions, then the caller locks jobs.
 * Execution preferences remain target-specific claim checks, not a fleet-wide control gate.
 */
function script_run_pending_review(PDO $pdo, array $run, array $targets): array
{
    require_once __DIR__ . '/script_run_admission.php';
    if ($run['closed_at'] !== null || !script_run_admission_storage_available($pdo)) return [];
    $pending = array_filter($targets, static fn(array $t): bool => $t['state'] === 'pending');
    if (!$pending) return [];
    $agents = []; $clients = [];
    foreach ($pending as $target) {
        $q = $pdo->prepare('SELECT * FROM agents WHERE id=? AND tenant_id=? FOR UPDATE');
        $q->execute([(int)$target['agent_id'], tenant_require()]);
        $agents[(int)$target['agent_id']] = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    $ids = array_unique([(int)$run['created_by'], (int)$run['admission_actor_id']]); sort($ids, SORT_NUMERIC);
    $users = [];
    foreach ($ids as $id) $users[$id] = tenant_query($pdo, 'SELECT id,tenant_id,role,is_active,suite_subject FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(), $id])->fetch(PDO::FETCH_ASSOC) ?: [];
    $clientIds = array_unique(array_map(static fn(array $a): int => (int)($a['client_id'] ?? 0), $agents)); sort($clientIds, SORT_NUMERIC);
    foreach ($clientIds as $id) if ($id > 0) $clients[$id] = tenant_query($pdo,
        'SELECT id FROM clients WHERE tenant_id=? AND id=? FOR UPDATE', [tenant_require(), $id])->fetchColumn();
    // Re-arm only previously held devices. Preferences/native actions/Stop precede
    // catalog locks; history is an advisory nonlocking snapshot, rechecked at claim.
    $waits = [];
    foreach ($pending as $target) {
        $agent = $agents[(int)$target['agent_id']];
        if ($agent && empty($agent['is_archived'])) {
            $waits[(int)$target['agent_id']] = script_run_recheck_wait($pdo, $run, $target, $agent, $users);
        }
    }
    $catalog = script_run_catalog($pdo, $run);
    return script_run_pending_reviews($run, $pending, $agents, $users, $clients, $catalog['reason'], $waits);
}

/** Pure comparison shared by the advisory read and the locked reconciliation. */
function script_run_pending_reviews(array $run, array $pending, array $agents, array $users,
    array $clients, string $catalogReason, array $waits): array
{
    $creatorSnapshot = json_decode((string)$run['creator_snapshot_json'], true);
    $actorSnapshot = json_decode((string)$run['admission_actor_json'], true);
    $reviews = [];
    foreach ($pending as $target) {
        $agent = $agents[(int)$target['agent_id']]; $reason = ''; $close = false;
        if ($catalogReason === 'script_withdrawn') { $reason = 'script_withdrawn'; $close = true; }
        elseif (!script_run_can_execute($users[(int)$run['created_by']], tenant_require())
            || (int)($creatorSnapshot['id'] ?? 0) !== (int)$run['created_by']) { $reason = 'access_changed'; $close = true; }
        elseif (!$agent || !empty($agent['is_archived'])) { $reason = 'access_changed'; $close = true; }
        elseif ((int)$agent['client_id'] !== (int)$target['client_id_snapshot']
            || ((int)$agent['client_id'] > 0 && empty($clients[(int)$agent['client_id']]))) { $reason = 'assignment_changed'; $close = true; }
        elseif (!hash_equals($target['credential_sha256'], script_run_credential_sha256($agent['agent_uid'], $agent['auth_token_hash']))) {
            $reason = 'credential_changed'; $close = true;
        } elseif (!script_run_can_execute($users[(int)$run['admission_actor_id']], tenant_require())
            || (int)($actorSnapshot['id'] ?? 0) !== (int)$run['admission_actor_id']) $reason = 'admission_access_changed';
        elseif ($catalogReason !== '') $reason = $catalogReason;
        else $reason = $waits[(int)$target['agent_id']] ?? '';
        $reviews[(int)$target['agent_id']] = ['reason' => $reason, 'close' => $close];
    }
    return $reviews;
}

/** A saved wait is not a permanent deny. Reconciliation clears it only when its cause is gone. */
function script_run_recheck_wait(PDO $pdo, array $run, array $target, array $agent, array $users): string
{
    $reason = (string)$target['reason_code'];
    // Both advisory and locked review defer recovery until continuation of a paused run.
    // Current catalog, actor and binding invalidations are still checked by pending_reviews.
    if ($run['paused_at'] !== null) return $reason;
    if ($reason === 'stopped') {
        return !empty($agent['isolated']) || mp_cleanup_payload_stopped($pdo, (int)$agent['id'], $run['script_body']) ? $reason : '';
    }
    if ($reason === 'capability_changed') return mp_agent_job_decision($agent, $run['script_language'])['ok'] ? '' : $reason;
    if ($reason !== 'execution_guard_deny') return '';
    $allow = true;
    foreach ($users as $user) {
        $subject = (string)($user['suite_subject'] ?? '');
        if ($subject !== '' && (int)$agent['client_id'] > 0) {
            $personal = endpoint_execution_guard_subject_allows($pdo, (int)$agent['client_id'], $subject);
            $allow = $allow && $personal;
        }
    }
    if ($allow) return '';
    $shells = endpoint_shell_installed($pdo) ? tenant_query($pdo, "SELECT state,mode FROM endpoint_shell_actions
        WHERE tenant_id=? AND agent_id=? AND state='unknown' ORDER BY action_id" . ($pdo->inTransaction() ? ' FOR UPDATE' : ''),
        [tenant_require(), (int)$agent['id']])->fetchAll(PDO::FETCH_ASSOC) : [];
    $q = $pdo->prepare("SELECT id,job_type,status,picked_at,exit_code FROM jobs WHERE agent_id=? AND
        (status IN ('queued','running') OR (picked_at IS NOT NULL AND exit_code IS NULL)) ORDER BY id");
    $q->execute([(int)$agent['id']]);
    return script_run_guard_waiting($pdo, (int)$agent['id'], false, $shells, $q->fetchAll(PDO::FETCH_ASSOC), false) ? $reason : '';
}

/** Apply pre-job authority observations only after selected child locks are held. */
function script_run_apply_pending_review(PDO $pdo, array &$run, array &$targets, array $reviews,
    array $jobs, array $repairs, string $now): bool
{
    $changed = false; $withdrawn = false;
    foreach ($targets as &$target) {
        $review = $reviews[(int)$target['agent_id']] ?? null;
        if (!$review || $target['state'] !== 'pending') continue;
        if ($review['close']) {
            script_run_close_target($pdo, $run, $target, $jobs[(int)$target['job_id']] ?? null,
                $repairs[(int)$target['job_id']] ?? null, $review['reason'], $now);
            $changed = true; $withdrawn = $withdrawn || $review['reason'] === 'script_withdrawn';
        } elseif ($review['reason'] !== '' && $review['reason'] !== $target['reason_code']) {
            $target['reason_code'] = $review['reason']; script_run_store_target($pdo, $target); $changed = true;
        } elseif ($review['reason'] === '' && in_array($target['reason_code'],
            ['admission_access_changed','script_review_required','script_version_changed','script_approval_unavailable',
             'stopped','execution_guard_deny','capability_changed'], true)) {
            $target['reason_code'] = ''; script_run_store_target($pdo, $target); $changed = true;
        }
    }
    unset($target);
    if ($withdrawn && $run['closed_at'] === null) {
        $run['closed_at'] = $now; $run['close_reason'] = 'script_withdrawn'; $run['phase'] = 'closed';
        script_run_audit($pdo, null, null, 'withdrawn', ['run_id' => (int)$run['id'], 'reason' => 'script_withdrawn']);
    }
    return $changed;
}

/** Admin-only token reset uses tenant -> agent -> actor, with no run callback under an agent lock. */
function script_run_reset_token(PDO $pdo, int $agentId, int $actorId): bool
{
    return script_run_retry_transaction($pdo, static function () use ($pdo, $agentId, $actorId): bool {
        $q = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE'); $q->execute([tenant_require()]);
        if ($q->fetchColumn() !== 'active') throw new ScriptRunRefused('Your team is unavailable');
        $q = $pdo->prepare('SELECT id FROM agents WHERE id=? AND tenant_id=? FOR UPDATE'); $q->execute([$agentId, tenant_require()]);
        if (!$q->fetchColumn()) return false;
        $actor = tenant_query($pdo, 'SELECT id,tenant_id,role,is_active FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
            [tenant_require(), $actorId])->fetch(PDO::FETCH_ASSOC);
        if (!$actor || !script_run_can_execute($actor, tenant_require())) throw new ScriptRunRefused('Only admins can reset agent tokens');
        $q = $pdo->prepare('UPDATE agents SET auth_token_hash=? WHERE id=? AND tenant_id=?');
        $q->execute([hash('sha256', random_bytes(32)), $agentId, tenant_require()]);
        if ($q->rowCount() !== 1) return false;
        mp_audit_write($pdo, tenant_require(), $actorId, $agentId, 'token_reset', '', null, true);
        return true;
    });
}
