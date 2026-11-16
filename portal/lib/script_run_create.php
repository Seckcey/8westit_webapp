<?php
/** Server-owned, ten-minute reviews and atomic creation. No child is minted here. */
declare(strict_types=1);
require_once __DIR__ . '/script_run_admission.php';
require_once __DIR__ . '/script_run_controls.php';
require_once __DIR__ . '/render.php'; // canonical polling-plus-real-time presence projection

function script_run_new_key(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

/** Current catalog material, with the same shared built-in locking contract as claim. */
function script_run_review_script(PDO $pdo, int $id): array
{
    $row = tenant_query($pdo, 'SELECT tenant_id FROM scripts WHERE id=? AND (tenant_id=? OR tenant_id IS NULL)',
        [$id, tenant_require()])->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new ScriptRunRefused('This script is no longer available. Choose another saved script.');
    $shared = $row['tenant_id'] === null;
    $script = $shared ? mp_lock_builtin_script_shared($pdo, $id) : tenant_query($pdo,
        'SELECT * FROM scripts WHERE id=? AND tenant_id=? FOR UPDATE', [$id, tenant_require()])->fetch(PDO::FETCH_ASSOC);
    if (!$script) throw new ScriptRunRefused('This script is no longer available.');
    $decisions = $shared ? mp_lock_script_decisions_shared($pdo, $id) : mp_lock_decisions($pdo, 'script', $id);
    if (automation_approval_ai_blocked($script) || automation_approval_script_state($script, $decisions) !== MP_APPROVAL_APPROVED) {
        throw new ScriptRunRefused('The latest version needs approval before it can run. Review it in Approvals.');
    }
    if (!in_array($script['language'], ['powershell', 'cmd'], true)) {
        throw new ScriptRunRefused('This saved script cannot run on Windows computers. Choose a PowerShell or Command Prompt script.');
    }
    $fingerprint = automation_approval_script_fingerprint($script);
    $matching = array_values(array_filter($decisions, static fn(array $d): bool => hash_equals($fingerprint, (string)$d['fingerprint'])));
    $decision = end($matching);
    // The range is already locked. Attribution is a snapshot read, never a user lock after the catalog.
    $approval = tenant_query($pdo, 'SELECT d.*, u.full_name AS approver_name FROM automation_approval_decisions d
        LEFT JOIN users u ON u.id=d.decided_by AND u.tenant_id=? WHERE d.tenant_id=? AND d.id=?',
        [tenant_require(), tenant_require(), $decision['id']])->fetch(PDO::FETCH_ASSOC);
    return script_run_script_snapshot(tenant_require(), $script, $approval, $fingerprint);
}

/** Agent -> current actor -> client -> catalog, always after tenant and any source roots. */
function script_run_review_material(PDO $pdo, int $actorId, int $scriptId, int $clientId, array $ids, array $presence): array
{
    $agents = [];
    foreach (script_run_target_ids($ids) as $id) {
        // Agents use the legacy explicit predicate; they are not a tenant_query table.
        $query = $pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
        $query->execute([tenant_require(), $id]);
        $agent = $query->fetch(PDO::FETCH_ASSOC);
        if (!$agent || (int)$agent['client_id'] !== $clientId || !empty($agent['is_archived'])) {
            throw new ScriptRunRefused('The selection is no longer available for this client. Choose the computers again.');
        }
        $agents[] = $agent;
    }
    $actor = tenant_query($pdo, 'SELECT * FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(), $actorId])->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!script_run_can_execute($actor, tenant_require())) throw new ScriptRunRefused('Administrator access is required.');
    $client = tenant_query($pdo, 'SELECT id,name FROM clients WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(), $clientId])->fetch(PDO::FETCH_ASSOC);
    if (!$client) throw new ScriptRunRefused('The selected client is no longer available.');
    $script = script_run_review_script($pdo, $scriptId);
    $targets = [];
    foreach ($agents as $agent) {
        $decision = mp_agent_job_decision($agent, $script['script_language']);
        $targets[] = script_run_target_snapshot(tenant_require(), $agent, $client['name']) + [
            'compatible' => $decision['ok'], 'compatibility_reason' => $decision['ok'] ? '' : $decision['reason'],
            'online' => agent_is_online_with_presence($agent, $presence),
        ];
    }
    return ['actor' => script_run_actor_snapshot(tenant_require(), $actor), 'script' => $script, 'targets' => $targets];
}

/** Lock and validate exactly the never-delivered remainder; delivered history is never copied. */
function script_run_source(PDO $pdo, int $sourceId, ?int $revision = null): array
{
    $run = tenant_query($pdo, 'SELECT * FROM script_runs WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(), $sourceId])->fetch(PDO::FETCH_ASSOC);
    if (!$run || $run['closed_at'] !== null || ($revision !== null && (int)$run['revision'] !== $revision)) {
        throw new ScriptRunRefused('The earlier run changed. Refresh its results and review the remaining computers again.');
    }
    $targets = tenant_query($pdo, 'SELECT * FROM script_run_targets WHERE tenant_id=? AND run_id=? ORDER BY agent_id FOR UPDATE',
        [tenant_require(), $sourceId])->fetchAll(PDO::FETCH_ASSOC);
    if (count($targets) !== (int)$run['target_count'] || !$targets || count($targets) > 500) throw new ScriptRunRefused('Run unavailable.');
    $remaining = array_values(array_filter($targets, static fn(array $t): bool => $t['state'] === 'pending'
        && $t['sent_at'] === null && $t['result_received_at'] === null));
    if (!$remaining) throw new ScriptRunRefused('There are no computers waiting to be sent this script.');
    return [$run, $targets, $remaining];
}

function script_run_create_tenant(PDO $pdo): void
{
    $q = $pdo->prepare('SELECT id,status FROM tenants WHERE id=? FOR UPDATE');
    $q->execute([tenant_require()]);
    $tenant = $q->fetch(PDO::FETCH_ASSOC);
    if (!$tenant || $tenant['status'] !== 'active') throw new ScriptRunRefused('This account is no longer active.');
}

function script_run_require_creation(PDO $pdo): void
{
    if (!script_runs_enabled() || !script_run_admission_storage_available($pdo)) {
        throw new ScriptRunUnavailable('New script runs are currently unavailable. Existing results and cancellation remain available.');
    }
}

function script_run_prepare(PDO $pdo, int $actorId, int $scriptId, int $clientId, array $ids,
    array $options, array $presence = [], ?int $sourceId = null, ?int $sourceRevision = null): array
{
    script_run_require_creation($pdo);
    $options = script_run_options($options);
    return script_run_retry_transaction($pdo, static function () use ($pdo, $actorId, $scriptId, $clientId, $ids,
        $options, $presence, $sourceId, $sourceRevision): array {
        script_run_create_tenant($pdo);
        $source = null;
        if ($sourceId !== null) {
            [$source, , $remainder] = script_run_source($pdo, $sourceId, $sourceRevision);
            if ((int)$source['script_id'] !== $scriptId
                || script_run_target_ids(array_column($remainder, 'agent_id')) !== script_run_target_ids($ids)) {
                throw new ScriptRunRefused('The remaining selection changed. Refresh the earlier run.');
            }
        }
        $material = script_run_review_material($pdo, $actorId, $scriptId, $clientId, $ids, $presence);
        if ($source && hash_equals($source['script_sha256'], $material['script']['script_sha256'])
            && hash_equals($source['approval_fingerprint'], $material['script']['approval_fingerprint'])) {
            throw new ScriptRunRefused('The script version is unchanged. Resume the existing run instead.');
        }
        $runnable = script_run_initial_targets($material['targets'], $options);
        $selection = ['client_id' => $clientId, 'source_run_id' => $sourceId,
            'source_revision' => $source ? (int)$source['revision'] : null, 'version_choice' => $source ? 'latest' : 'reviewed'];
        return $material + ['key' => script_run_new_key(), 'tenant_id' => tenant_require(), 'actor_id' => $actorId,
            'valid_until' => time() + 600, 'options' => $options, 'selection' => $selection,
            'hash' => script_run_request_sha256($material['script'], $material['targets'], $options, $selection),
            'preview_targets' => $runnable, 'previous_script' => $source ? array_intersect_key($source, $material['script']) : null];
    });
}

function script_run_initial_targets(array $targets, array $options): array
{
    $runnable = 0; $pilotOk = $options['pilot_agent_id'] === null;
    foreach ($targets as &$target) {
        $reason = !$target['compatible'] ? $target['compatibility_reason'] :
            ($options['offline_policy'] === 'skip' && !$target['online'] ? 'offline' : '');
        $target['state'] = $reason === '' ? 'pending' : 'skipped';
        $target['reason_code'] = $reason;
        if ($reason === '') {
            $runnable++;
            if ((int)$target['agent_id'] === $options['pilot_agent_id']) $pilotOk = true;
        }
    }
    unset($target);
    if (!$runnable) throw new ScriptRunRefused('No selected computers can run this script. Choose compatible computers or wait for offline computers.');
    if (!$pilotOk) throw new ScriptRunRefused('Choose a compatible first computer that is included in this run.');
    return $targets;
}

/** Presence can change; assignment, credentials, exact membership and compatibility cannot silently change. */
function script_run_review_identity(array $targets): array
{
    return array_map(static function (array $target): array {
        unset($target['online'], $target['computer_name'], $target['client_name'], $target['site_id_snapshot'], $target['group_id_snapshot']);
        return $target;
    }, $targets);
}

/** Already accepted keys remain recoverable without a live review, catalog or ON switch. */
function script_run_create(PDO $pdo, int $actorId, string $key, string $hash, ?array $review, array $presence = []): int
{
    script_run_request_key($key); script_run_hash($hash);
    if (!script_runs_storage_available($pdo)) throw new ScriptRunUnavailable('Script runs are currently unavailable.');
    return script_run_retry_transaction($pdo, static function () use ($pdo, $actorId, $key, $hash, $review, $presence): int {
        script_run_create_tenant($pdo);
        $accepted = script_run_find_request($pdo, $key);
        if ($accepted) {
            $actor = tenant_query($pdo, 'SELECT * FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
                [tenant_require(), $actorId])->fetch(PDO::FETCH_ASSOC) ?: [];
            if (!script_run_can_execute($actor, tenant_require())
                || !script_run_idempotency_matches($accepted, tenant_require(), $actorId, $key, $hash)) {
                throw new ScriptRunRefused('This request belongs to a different review.');
            }
            return (int)$accepted['id'];
        }
        script_run_require_creation($pdo);
        if (!$review || $review['tenant_id'] !== tenant_require() || $review['actor_id'] !== $actorId
            || $review['key'] !== $key || !hash_equals($review['hash'], $hash) || $review['valid_until'] < time()) {
            throw new ScriptRunRefused('This review expired. Review the computers and current script again.');
        }
        $source = null; $sourceTargets = []; $remainder = [];
        $selection = $review['selection'];
        if ($selection['source_run_id'] !== null) {
            [$source, $sourceTargets, $remainder] = script_run_source($pdo, $selection['source_run_id'], $selection['source_revision']);
            if (script_run_target_ids(array_column($remainder, 'agent_id')) !== array_column($review['targets'], 'agent_id')
                || (int)$source['script_id'] !== $review['script']['script_id']) throw new ScriptRunRefused('The remaining computers changed. Review again.');
        }
        $current = script_run_review_material($pdo, $actorId, $review['script']['script_id'], $selection['client_id'],
            array_column($review['targets'], 'agent_id'), $presence);
        if ($review['script'] !== $current['script']) {
            throw new ScriptRunRefused('The script or its approval changed after review. Review the latest approved version again.');
        }
        if (script_run_review_identity($current['targets']) !== script_run_review_identity($review['targets'])) {
            throw new ScriptRunRefused('A computer’s registration, client or compatibility changed. Review the selection again.');
        }
        // Use accepted connectivity but retain the reviewed labels/membership snapshots.
        $targets = $review['targets'];
        foreach ($targets as $i => &$target) $target['online'] = $current['targets'][$i]['online'];
        unset($target);
        $targets = script_run_initial_targets($targets, $review['options']);
        $now = (string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        if ($review['valid_until'] < time()) throw new ScriptRunRefused('This review expired while waiting. Review again.');
        $expires = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + $review['options']['deadline_seconds']);
        $actorJson = script_run_canonical_json($current['actor']);
        $s = $current['script'];
        // A newly inserted parent/target set precedes all child locks, including source child locks.
        tenant_query($pdo, 'INSERT INTO script_runs
            (tenant_id,created_by,creator_snapshot_json,request_key,request_sha256,retry_of_run_id,
             script_id,script_name,script_description,script_version,script_language,script_platform,script_risk,
             script_sha256,approval_fingerprint,approval_snapshot_json,script_body,selection_json,target_count,
             offline_policy,concurrency_limit,phase,pilot_agent_id,expires_at,admission_actor_id,admission_actor_json,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [tenant_require(),$actorId,$actorJson,$key,$hash,$source ? (int)$source['id'] : null,
             $s['script_id'],$s['script_name'],$s['script_description'],$s['script_version'],$s['script_language'],
             $s['script_platform'],$s['script_risk'],$s['script_sha256'],$s['approval_fingerprint'],$s['approval_snapshot_json'],
             $s['script_body'],script_run_canonical_json($selection),count($targets),$review['options']['offline_policy'],
             $review['options']['concurrency_limit'],$review['options']['pilot_agent_id'] === null ? 'all' : 'pilot',
             $review['options']['pilot_agent_id'],$expires,$actorId,$actorJson,$now]);
        $id = (int)$pdo->lastInsertId();
        foreach ($targets as $target) tenant_query($pdo, 'INSERT INTO script_run_targets
            (run_id,tenant_id,agent_id,client_id_snapshot,site_id_snapshot,group_id_snapshot,agent_uid_snapshot,
             computer_name,client_name,credential_sha256,state,reason_code,created_at,finished_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [$id,tenant_require(),$target['agent_id'],$target['client_id_snapshot'],
             $target['site_id_snapshot'],$target['group_id_snapshot'],$target['agent_uid_snapshot'],$target['computer_name'],
             $target['client_name'],$target['credential_sha256'],$target['state'],$target['reason_code'],$now,
             $target['state'] === 'skipped' ? $now : null]);
        $runnable = count(array_filter($targets, static fn(array $t): bool => $t['state'] === 'pending'));
        script_run_audit($pdo,$actorId,null,'created',['run_id'=>$id,'script_id'=>$s['script_id'],
            'selected'=>count($targets),'runnable'=>$runnable,'skipped'=>count($targets)-$runnable]);
        if ($source) {
            [$jobs, $repairs] = script_run_lock_children($pdo, $remainder);
            foreach ($sourceTargets as &$target) if ($target['state'] === 'pending') {
                $jobId = (int)($target['job_id'] ?? 0);
                script_run_close_target($pdo,$source,$target,$jobs[$jobId] ?? null,$repairs[$jobId] ?? null,'superseded',$now);
            }
            unset($target);
            $source['phase'] = 'closed'; $source['closed_at'] = $now; $source['close_reason'] = 'superseded';
            script_run_finish($pdo,$source,$sourceTargets,$now,true);
            script_run_audit($pdo,$actorId,null,'superseded',['run_id'=>(int)$source['id'],'successor_run_id'=>$id,'remaining'=>count($remainder)]);
        }
        return $id;
    });
}

/** Server session only; never accept serialized review material from the browser. */
function script_run_save_review(array &$session, array $review): void
{
    $reviews = array_filter($session['script_run_reviews'] ?? [], static fn(array $r): bool => $r['valid_until'] >= time());
    while (count($reviews) >= 4 || ($reviews && strlen(serialize($reviews)) + strlen(serialize($review)) > 33554432)) array_shift($reviews);
    $reviews[$review['key']] = $review;
    $session['script_run_reviews'] = $reviews;
}
