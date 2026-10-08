<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/westy_workflow_policy.php';
require_once __DIR__ . '/westy_workflow_learning.php';
require_once __DIR__ . '/westy_queue_policy.php';
require_once __DIR__ . '/westy_capability_policy.php';

function westy_workflow_config(): array
{
    $c = cfg('westy_workflow', []);
    return is_array($c) ? $c : [];
}

function westy_workflow_enabled(): bool
{
    return (westy_workflow_config()['enabled'] ?? false) === true;
}

function westy_workflow_available(PDO $pdo): bool
{
    try { tenant_query($pdo, 'SELECT id FROM westy_alert_workflows WHERE tenant_id=? LIMIT 0', [tenant_require()]); return true; }
    catch (Throwable $e) { return false; }
}

/** Every workflow query names its tenant explicitly, including when called from the worker. */
function westy_workflow_for_session(PDO $pdo, int $sid): ?array
{
    if (!westy_workflow_available($pdo)) {
        // The marker remains with the diagnostic session if its workflow ledger is unavailable.
        $session = tenant_prepare($pdo, 'SELECT * FROM westy_diag_sessions WHERE id=? AND tenant_id=?');
        $session->execute([$sid, tenant_require()]);
        $row = $session->fetch(PDO::FETCH_ASSOC);
        if (westy_workflow_enabled() || !empty($row['workflow_key'])) throw new RuntimeException('Workflow ledger unavailable; commands are stopped.');
        return null;
    }
    $s = tenant_prepare($pdo, 'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND session_id=?');
    $s->execute([tenant_require(), $sid]);
    $w = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    $session = tenant_prepare($pdo, 'SELECT * FROM westy_diag_sessions WHERE id=? AND tenant_id=?');
    $session->execute([$sid, tenant_require()]);
    $row = $session->fetch(PDO::FETCH_ASSOC);
    if ($w === null && !empty($row['workflow_key'])) throw new RuntimeException('Workflow link unavailable; commands are stopped.');
    if ($w !== null && (!$row || ($row['workflow_key'] ?? '') !== $w['id']
        || (int)($row['agent_id'] ?? 0) !== (int)$w['agent_id'])) {
        throw new RuntimeException('Workflow session or computer binding changed; commands are stopped.');
    }
    return $w;
}

function westy_workflow_alert(PDO $pdo, int $alertId): ?array
{
    $tid = tenant_require();
    $s = tenant_prepare($pdo, "SELECT al.*, ag.tenant_id, ag.is_archived, c.suite_customer_id, t.slug AS tenant_slug
        FROM alerts al JOIN agents ag ON ag.id=al.agent_id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=ag.tenant_id
        JOIN tenants t ON t.id=ag.tenant_id AND t.status='active'
        WHERE al.id=? AND ag.tenant_id=? AND c.tenant_id=? AND ag.is_archived=0" . ($pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : ''));
    $s->execute([$alertId, $tid, $tid]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Dynamic scope is only for a currently admitted independent MSP and its current computer owner. */
function westy_workflow_managed_admitted(PDO $pdo, array $alert): bool
{
    if ((westy_workflow_config()['managed_providers_enabled'] ?? false) !== true
        || !is_string($alert['tenant_slug'] ?? null)
        || !westy_workflow_uuid_valid($alert['suite_customer_id'] ?? null)
        || (int)($alert['tenant_id'] ?? 0) !== tenant_require()) return false;
    $lock = $pdo->inTransaction();
    require_once __DIR__ . '/suite_managed_provider.php';
    $customer = suite_managed_customer($pdo, $alert['tenant_slug'], $alert['suite_customer_id'], $lock);
    if ($customer === null) return false;
    $q = tenant_prepare($pdo, 'SELECT a.id FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.client_id=? AND a.id=? AND a.is_archived=0'
        . ($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR SHARE' : ''));
    $q->execute([tenant_require(), tenant_require(), (int)$customer['client_id'], (int)($alert['agent_id'] ?? 0)]);
    return $q->fetchColumn() !== false;
}

function westy_workflow_allowed(array $alert, ?PDO $pdo = null): bool
{
    $c = westy_workflow_config();
    if($pdo!==null&&westy_policy_read($pdo)!==null)return westy_workflow_enabled()
        &&westy_policy_allows($pdo,'diagnostics')&&westy_policy_workflow_admitted($pdo,$alert);
    if ($pdo !== null && ($c['managed_providers_enabled'] ?? false) === true
        && !in_array($alert['tenant_slug'] ?? '', ['8west', 'internal'], true)) {
        return westy_workflow_enabled() && westy_workflow_managed_admitted($pdo, $alert);
    }
    return westy_workflow_enabled()
        && in_array((int)($alert['agent_id'] ?? 0), westy_workflow_agent_ids(), true)
        && in_array($alert['tenant_slug'] ?? null, $c['tenant_slugs'] ?? [], true)
        && westy_workflow_uuid_valid($alert['suite_customer_id'] ?? null)
        && in_array($alert['suite_customer_id'], $c['customer_ids'] ?? [], true);
}

/** Admission follows current tenant/customer/device ownership, not historical pilot lists. */
function westy_policy_workflow_admitted(PDO $pdo,array $alert): bool
{
    if((int)($alert['tenant_id']??0)!==tenant_require()||!westy_workflow_uuid_valid($alert['suite_customer_id']??null))return false;
    if(!in_array($alert['tenant_slug']??'', ['8west','internal'],true))return westy_workflow_managed_admitted($pdo,$alert);
    $suffix=$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'?' FOR SHARE':'';
    $q=tenant_query($pdo,"SELECT a.id FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        JOIN managed_customer_identity_bindings b ON b.tenant_id=c.tenant_id AND b.suite_customer_id=c.suite_customer_id
        JOIN managed_customer_outbox d ON d.tenant_id=c.tenant_id AND d.suite_customer_id=c.suite_customer_id
            AND d.source_version=c.suite_customer_version AND d.status='active' AND d.delivered_at IS NOT NULL
        JOIN managed_customer_identity_outbox i ON i.tenant_id=c.tenant_id AND i.suite_customer_id=c.suite_customer_id
            AND i.source_version=c.suite_customer_version AND i.status='active' AND i.delivered_at IS NOT NULL
        WHERE a.tenant_id=? AND c.tenant_id=? AND a.id=? AND c.suite_customer_id=? AND a.is_archived=0".$suffix,
        [tenant_require(),tenant_require(),$alert['agent_id'],$alert['suite_customer_id']]);
    return $q->fetchColumn()!==false;
}

function westy_workflow_current_readiness(PDO $pdo,array $alert): array
{
    $config=westy_workflow_config();
    if(westy_policy_read($pdo)===null)return westy_workflow_readiness($alert,$config,westy_workflow_available($pdo),westy_workflow_managed_admitted($pdo,$alert));
    $reasons=[];
    if(!westy_workflow_available($pdo))$reasons[]='storage_unavailable';
    if(!westy_workflow_enabled())$reasons[]='workflow_disabled';
    if(!westy_policy_allows($pdo,'diagnostics'))$reasons[]='policy_restricted';
    if(!westy_policy_workflow_admitted($pdo,$alert))$reasons[]='managed_access_unavailable';
    return $reasons;
}

/** Missing, malformed or empty device scope grants no workflow authority. */
function westy_workflow_agent_ids(): array
{
    $ids = westy_workflow_config()['agent_ids'] ?? [];
    if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids)>1000) return [];
    foreach ($ids as $id) if (!is_int($id) || $id<1) return [];
    return array_values(array_unique($ids));
}

/** Filter customer and device authority before bounding the automatic-start queue. */
function westy_workflow_auto_candidates(PDO $pdo, array $rules, ?array $policy = null): array
{
    $cfg = westy_workflow_config();
    $customers = $cfg['customer_ids'] ?? [];
    $slugs = $cfg['tenant_slugs'] ?? [];
    $agents = westy_workflow_agent_ids();
    if (!is_array($customers) || !is_array($slugs)) return [];
    // A cron policy has its own scope. Broad staff queue access cannot expand unattended starts.
    if ($policy !== null) {
        $policyCustomers = $policy['customer_ids'] ?? [];
        $policyAgents = $policy['agent_ids'] ?? [];
        if (!is_array($policyCustomers) || !array_is_list($policyCustomers) || count($policyCustomers)>1000
            || !is_array($policyAgents) || !array_is_list($policyAgents) || count($policyAgents)>1000) return [];
        foreach ($policyCustomers as $id) if (!westy_workflow_uuid_valid($id)) return [];
        foreach ($policyAgents as $id) if (!is_int($id) || $id<1) return [];
        $customers = array_values(array_intersect($customers, $policyCustomers));
        $agents = array_values(array_intersect($agents, $policyAgents));
    }
    if (!westy_workflow_enabled() || !is_array($customers) || !is_array($slugs)
        || !$customers || count($customers) > 1000 || !$slugs || count($slugs) > 1000
        || !$agents || !$rules || count($rules) > 20) return [];
    foreach ($customers as $id) if (!westy_workflow_uuid_valid($id)) return [];
    foreach ($slugs as $slug) if (!is_string($slug) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $slug) !== 1) return [];
    foreach ($rules as $rule) if (!is_string($rule) || $rule === '' || strlen($rule) > 190) return [];
    $marks = static fn(array $values): string => implode(',', array_fill(0, count($values), '?'));
    $tid = tenant_require();
    $q = tenant_prepare($pdo, "SELECT al.id,al.agent_id FROM alerts al JOIN agents a ON a.id=al.agent_id
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        JOIN tenants t ON t.id=a.tenant_id AND t.status='active'
        WHERE a.tenant_id=? AND c.tenant_id=? AND a.is_archived=0 AND al.status IN ('open','acked')
        AND t.slug IN (" . $marks($slugs) . ") AND c.suite_customer_id IN (" . $marks($customers) . ")
        AND a.id IN (" . $marks($agents) . ")
        AND al.rule_key IN (" . $marks($rules) . ")
        AND NOT EXISTS (SELECT 1 FROM westy_alert_workflows w WHERE w.tenant_id=? AND w.alert_id=al.id)
        ORDER BY a.last_seen_at DESC,al.id LIMIT 50");
    $q->execute(array_merge([$tid,$tid],array_values($slugs),array_values($customers),$agents,array_values($rules),[$tid]));
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** A broken session must not keep the oldest queue position and starve other client work. */
function westy_workflow_hold(PDO $pdo, int $sid): void
{
    $tid = tenant_require();
    mp_active_tenant_write($pdo, $tid, static function (PDO $pdo) use ($tid,$sid): void {
        tenant_query($pdo, "UPDATE westy_alert_workflows SET attempts=10,last_error=?,updated_at=? WHERE tenant_id=? AND session_id=? AND (last_error IS NULL OR last_error NOT LIKE 'operator_retired:%')",
            ['workflow_needs_operator',gmdate('Y-m-d H:i:s'),$tid,$sid]);
    });
}

/** Local retirement is separate from remote state. The original undelivered body stays frozen. */
function westy_workflow_operator_retired(array $w): bool
{
    $body = $w['pending_payload'] ?? null;
    if (!is_string($body) || $body === '' || (int)($w['attempts'] ?? 0)<10
        || ($w['remote_state'] ?? '')!=='unclaimed' || (int)($w['remote_version'] ?? -1)!==0
        || ($w['ticket_id'] ?? null)!==null || ($w['ticket_url'] ?? null)!==null
        || !hash_equals('operator_retired:'.hash('sha256',$body),(string)($w['last_error'] ?? ''))) return false;
    $request=json_decode($body,true);
    return is_array($request) && ($request['action']??null)==='claim' && ($request['expected_version']??null)===0
        && ($request['workflow_key']??null)===$w['id'] && ($request['tenant_slug']??null)===$w['tenant_slug']
        && ($request['customer_id']??null)===$w['customer_id'] && ($request['alert_key']??null)==='alert:'.(int)$w['alert_id'];
}

/** A start request must not present terminal history as a newly started handoff. */
function westy_workflow_start_blocker(array $workflow,array $session):?string
{
    if(westy_workflow_operator_retired($workflow))return 'historical_retired_handoff';
    if(($session['closed_at']??null)!==null||in_array($session['status']??'', ['done','aborted','error'],true))
        return 'historical_closed_handoff';
    return null;
}

/**
 * Explicit CLI administrator operation, under the existing queue/session named locks.
 * Only an exhausted first claim with no command history can retire after an authoritative
 * Safeharbor absence response. This does not delete a ticket or manufacture a recovery receipt.
 */
function westy_workflow_retire_unclaimed(PDO $pdo, int $sid, int $uid, string $workflowId,
    string $pendingSha, string $authorization, ?callable $sender = null): array
{
    if (PHP_SAPI!=='cli' || !westy_workflow_uuid_valid($workflowId)
        || preg_match('/^[a-f0-9]{64}$/D',$pendingSha)!==1
        || preg_match('/^[a-zA-Z0-9:_-]{1,100}$/D',$authorization)!==1) throw new InvalidArgumentException('Invalid retirement request.');
    $tid=tenant_require();$sender??='westy_workflow_send';
    return mp_active_tenant_write($pdo,$tid,static function(PDO $pdo) use($tid,$sid,$uid,$workflowId,$pendingSha,$authorization,$sender):array {
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $actor=tenant_query($pdo,"SELECT id FROM users WHERE tenant_id=? AND id=? AND is_active=1 AND role='admin'".$lock,[$tid,$uid])->fetchColumn();
        if (!$actor) throw new RuntimeException('An active administrator is required.');
        $session=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?'.$lock,[$tid,$sid])->fetch(PDO::FETCH_ASSOC);
        $w=westy_workflow_for_session($pdo,$sid);
        if (!$session || !$w || $w['id']!==$workflowId || !is_string($w['pending_payload'])
            || !hash_equals($pendingSha,hash('sha256',$w['pending_payload']))) throw new RuntimeException('The frozen handoff changed.');
        if (westy_workflow_operator_retired($w) && $session['status']==='aborted' && $session['closed_at']!==null) return $w;
        if (!in_array($session['status'],['active','awaiting_approval','aborted'],true)
            || $w['remote_state']!=='unclaimed' || (int)$w['remote_version']!==0 || (int)$w['attempts']<10
            || $w['ticket_id']!==null || $w['ticket_url']!==null) throw new RuntimeException('Only an exhausted unclaimed handoff can retire.');
        $candidate=array_replace($w,['last_error'=>'operator_retired:'.$pendingSha]);
        if (!westy_workflow_operator_retired($candidate)) throw new RuntimeException('The pending request is not the original claim.');
        $probes=$pdo->prepare('SELECT id FROM westy_diag_probes WHERE session_id=? LIMIT 1'.$lock);$probes->execute([$sid]);
        $repair=tenant_query($pdo,'SELECT workflow_id FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=? LIMIT 1'.$lock,[$tid,$workflowId]);
        if ($probes->fetchColumn()!==false || $repair->fetchColumn()!==false || westy_queue_item_for_session($pdo,$sid)!==null) {
            throw new RuntimeException('Command or queue history requires separate reconciliation.');
        }
        $status=westy_workflow_payload($w,'status','An administrator is checking an exhausted unclaimed handoff before retiring it.');
        $raw=json_encode($status,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $response=$sender($raw);
        if (!is_array($response) || ($response['ok']??null)!==false || ($response['error']??null)!=='workflow_not_found') {
            throw new RuntimeException('Safeharbor did not confirm that this workflow is absent.');
        }
        if ($session['status']!=='aborted') {
            if (!westy_diag_session_close($pdo,$tid,$sid,'aborted',null)) throw new RuntimeException('The session changed before retirement.');
        } elseif ($session['closed_at']===null) throw new RuntimeException('The aborted session lacks a terminal timestamp.');
        tenant_query($pdo,'UPDATE westy_alert_workflows SET last_error=?,updated_at=? WHERE tenant_id=? AND id=?',
            ['operator_retired:'.$pendingSha,gmdate('Y-m-d H:i:s'),$tid,$workflowId]);
        mp_audit_write($pdo,$tid,$uid,(int)$w['agent_id'],'westy_workflow_retire',
            'session='.$sid.' workflow='.$workflowId.' pending_sha256='.$pendingSha.' absence_request_sha256='.hash('sha256',$raw)
            .' authorization='.$authorization,'',true);
        return westy_workflow_for_session($pdo,$sid);
    });
}

/** Explicit Safeharbor staff identity, configured per tenant; never inferred from a model or name. */
function westy_workflow_escalation_assignee(string $tenantSlug): ?int
{
    $map = westy_workflow_config()['escalation_assignees'] ?? [];
    $id = is_array($map) ? ($map[$tenantSlug] ?? null) : null;
    return is_int($id) && $id > 0 ? $id : null;
}

/** Freeze a single outstanding operation; a retry sends the same UUID, body and expected version. */
function westy_workflow_payload(array $w, string $action, string $summary, array $proof = []): array
{
    if (!in_array($action, ['claim', 'progress', 'escalate', 'resolve', 'status'], true)) throw new InvalidArgumentException('Invalid workflow action');
    return [
        'schema_version' => 1, 'event_key' => westy_workflow_uuid(), 'workflow_key' => $w['id'],
        'tenant_slug' => $w['tenant_slug'], 'customer_id' => $w['customer_id'],
        'alert_key' => 'alert:' . (int)$w['alert_id'], 'action' => $action,
        'expected_version' => (int)$w['remote_version'], 'summary' => mb_substr($summary, 0, 2000),
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'evidence_sha256' => $proof['evidence_sha256'] ?? null,
        'verification_method' => $proof['verification_method'] ?? null,
        'job_id' => $proof['job_id'] ?? null,
        'job_completed_at' => $proof['job_completed_at'] ?? null,
        'alert_resolved_at' => $proof['alert_resolved_at'] ?? null,
        'assignee_id' => $action === 'escalate' ? westy_workflow_escalation_assignee((string)$w['tenant_slug']) : null,
    ];
}

function westy_workflow_enqueue(PDO $pdo, array $w, string $action, string $summary, array $proof = []): void
{
    $body = json_encode(westy_workflow_payload($w, $action, $summary, $proof), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $s = tenant_prepare($pdo, 'UPDATE westy_alert_workflows SET pending_payload=?, attempts=0, next_attempt_at=?, updated_at=? WHERE id=? AND tenant_id=? AND pending_payload IS NULL');
    $now = gmdate('Y-m-d H:i:s');
    $s->execute([$body, $now, $now, $w['id'], tenant_require()]);
}

/** Caller holds the tenant/session start lock and owns the surrounding transaction. */
function westy_workflow_attach(PDO $pdo, int $sid, array $alert): array
{
    if (!westy_workflow_allowed($alert, $pdo) || !in_array($alert['status'] ?? '', ['open', 'acked'], true)) {
        throw new RuntimeException('This alert is not enabled for the Westy ticket workflow.');
    }
    $id = westy_workflow_uuid();
    $s = tenant_prepare($pdo, 'INSERT INTO westy_alert_workflows (id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id) VALUES (?,?,?,?,?,?,?)');
    $s->execute([$id, tenant_require(), (int)$alert['id'], (int)$alert['agent_id'], $sid, $alert['tenant_slug'], $alert['suite_customer_id']]);
    $marker = tenant_prepare($pdo, 'UPDATE westy_diag_sessions SET workflow_key=? WHERE id=? AND tenant_id=? AND workflow_key IS NULL');
    $marker->execute([$id, $sid, tenant_require()]);
    if ($marker->rowCount() !== 1) throw new RuntimeException('Workflow session could not be bound.');
    $w = westy_workflow_for_session($pdo, $sid);
    if (!$w) throw new RuntimeException('Workflow could not be recorded.');
    westy_workflow_enqueue($pdo, $w, 'claim', 'Westy is investigating the computer alert. Device changes require approval.');
    return $w;
}

/** Pure signing contract, shared by transport and isolated interoperability tests. */
function westy_workflow_headers(string $body, ?int $now = null): array
{
    $secret = westy_workflow_config()['hmac_secret'] ?? '';
    if (!is_string($secret) || strlen($secret) < 32) throw new RuntimeException('integration_not_configured');
    $ts = (string)($now ?? time());
    $signature = hash_hmac('sha256', "safeharbor-westy-workflow-v1\n" . $ts . "\n" . $body, $secret);
    return ['Content-Type: application/json', 'X-8W-Service: milepost-workflow',
        'X-8W-Timestamp: ' . $ts, 'X-8W-Signature: ' . $signature];
}

/** Only this fixed suite destination may receive workflow metadata. No redirects or raw output. */
function westy_workflow_send(string $body): array
{
    $c = westy_workflow_config();
    $secret = $c['hmac_secret'] ?? '';
    if (!is_string($secret) || strlen($secret) < 32 || !function_exists('curl_init')) return ['ok' => false, 'error' => 'integration_not_configured'];
    $ch = curl_init('https://safeharbor.8westit.com/api/svc/westy_workflow.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => westy_workflow_headers($body),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12]);
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = is_string($response) && strlen($response) <= 32768 ? json_decode($response, true) : null;
    // Preserve only this fixed authoritative refusal for the CLI retirement operation.
    if ($code===409 && is_array($data) && ($data['ok']??null)===false && ($data['error']??null)==='workflow_not_found') {
        return ['ok'=>false,'error'=>'workflow_not_found'];
    }
    return $code >= 200 && $code < 300 && is_array($data) ? $data : ['ok' => false, 'error' => 'handoff_http_' . $code];
}

function westy_workflow_receipt_valid(array $request, array $r): bool
{
    $states = ['claim' => ['working'], 'progress' => ['working'], 'escalate' => ['needs_human'],
        'resolve' => ['resolved'], 'status' => ['working','needs_human','resolved','human_owned']];
    return ($r['ok'] ?? false) === true
        && ($r['event_key'] ?? '') === $request['event_key']
        && ($r['tenant_slug'] ?? '') === $request['tenant_slug']
        && ($r['customer_id'] ?? '') === $request['customer_id']
        && ($r['alert_key'] ?? '') === $request['alert_key']
        && ($r['workflow_key'] ?? '') === $request['workflow_key']
        && ($r['action'] ?? '') === $request['action']
        && array_key_exists('receipt_id', $r)
        && $r['receipt_id'] === ($request['action'] === 'status' ? null : $request['event_key'])
        && is_int($r['version'] ?? null) && $r['version'] >= (int)$request['expected_version']
        && ($request['action'] === 'status' || $r['version'] === (int)$request['expected_version'] + 1)
        && is_int($r['ticket_id'] ?? null) && $r['ticket_id'] > 0
        && in_array($r['state'] ?? '', $states[$request['action']] ?? [], true)
        && is_string($r['ticket_url'] ?? null)
        && $r['ticket_url'] === 'https://safeharbor.8westit.com/ticket.php?id=' . $r['ticket_id'];
}

/** Serial delivery under the active-tenant lifecycle lock; errors are fixed codes, not remote bodies. */
function westy_workflow_deliver(PDO $pdo, int $sid, ?callable $sender = null): ?array
{
    if (!westy_workflow_available($pdo)) return null;
    $sender ??= 'westy_workflow_send';
    $tid = tenant_require();
    return mp_active_tenant_write($pdo, $tid, static function (PDO $pdo) use ($tid, $sid, $sender): ?array {
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $s = tenant_prepare($pdo, 'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND session_id=?' . $suffix);
        $s->execute([$tid, $sid]);
        $w = $s->fetch(PDO::FETCH_ASSOC);
        if (!$w) return null;
        $alert = westy_workflow_alert($pdo, (int)$w['alert_id']);
        if (!$alert || !westy_workflow_allowed($alert, $pdo) || $alert['suite_customer_id'] !== $w['customer_id']
            || $alert['tenant_slug'] !== $w['tenant_slug'] || (int)$alert['agent_id'] !== (int)$w['agent_id']) {
            throw new RuntimeException('Workflow ownership or authorization changed.');
        }
        if ($w['pending_payload'] === null || (int)$w['attempts'] >= 10
            || ($w['next_attempt_at'] !== null && $w['next_attempt_at'] > gmdate('Y-m-d H:i:s'))) return $w;
        $request = json_decode($w['pending_payload'], true, 32, JSON_THROW_ON_ERROR);
        $r = $sender($w['pending_payload']);
        if (is_array($r) && westy_workflow_receipt_valid($request, $r)) {
            $s = tenant_prepare($pdo, 'UPDATE westy_alert_workflows SET remote_version=?,remote_state=?,ticket_id=?,ticket_url=?,pending_payload=NULL,attempts=0,last_error=NULL,updated_at=? WHERE id=? AND tenant_id=?');
            $s->execute([$r['version'], $r['state'], $r['ticket_id'], $r['ticket_url'], gmdate('Y-m-d H:i:s'), $w['id'], $tid]);
        } else {
            $attempt = (int)$w['attempts'] + 1;
            $s = tenant_prepare($pdo, 'UPDATE westy_alert_workflows SET attempts=?,next_attempt_at=?,last_error=?,updated_at=? WHERE id=? AND tenant_id=?');
            $s->execute([$attempt, gmdate('Y-m-d H:i:s', time() + min(900, 60 * $attempt)),
                $attempt >= 10 ? 'handoff_needs_operator' : 'handoff_retry_pending', gmdate('Y-m-d H:i:s'), $w['id'], $tid]);
        }
        return westy_workflow_for_session($pdo, $sid);
    });
}

/** Refresh ticket ownership before a provider turn or approved command; failures stop device work. */
function westy_workflow_can_work(PDO $pdo, int $sid): bool
{
    $w = westy_workflow_for_session($pdo, $sid);
    if (!$w) return true;
    if (!westy_workflow_enabled() || (int)$w['attempts'] >= 10) return false;
    if ($w['pending_payload'] !== null) $w = westy_workflow_deliver($pdo, $sid);
    if ($w && $w['pending_payload'] === null && $w['remote_state'] === 'working') {
        westy_workflow_enqueue($pdo, $w, 'status', 'Checking who owns this ticket before continuing.');
    }
    $w = westy_workflow_deliver($pdo, $sid);
    return $w && $w['pending_payload'] === null && $w['remote_state'] === 'working';
}

function westy_workflow_evidence(PDO $pdo, array $w): ?array
{
    $tid = tenant_require();
    $s = tenant_prepare($pdo, "SELECT j.id AS job_id,j.status AS job_status,j.exit_code,j.finished_at,
        a.status AS alert_status,a.resolved_at,a.metric_key,a.id AS alert_id,a.agent_id,
        s.created_at AS started_at,s.tenant_id,p.script_sha256,st.last_eval_at,st.breach_level,
        (SELECT COUNT(*) FROM alerts a2 WHERE a2.agent_id=a.agent_id AND a2.rule_key=a.rule_key AND a2.status IN ('open','acked')) AS active_same_rule_count
        FROM westy_diag_sessions s JOIN westy_diag_probes p ON p.session_id=s.id
        JOIN jobs j ON j.id=p.job_id AND j.agent_id=s.agent_id
        JOIN agents ag ON ag.id=s.agent_id AND ag.tenant_id=s.tenant_id AND ag.is_archived=0
        JOIN alerts a ON a.id=? AND a.agent_id=s.agent_id
        JOIN alert_state st ON st.agent_id=a.agent_id AND st.rule_key=a.rule_key
        WHERE s.id=? AND s.tenant_id=? AND p.decision IN ('auto','approved') AND j.finished_at<a.resolved_at
        AND NOT EXISTS (SELECT 1 FROM westy_diag_probes p2 LEFT JOIN jobs j2 ON j2.id=p2.job_id AND j2.agent_id=s.agent_id
            WHERE p2.session_id=s.id AND p2.decision IN ('auto','approved')
            AND (j2.id IS NULL OR j2.status<>'done' OR j2.exit_code IS NULL OR j2.exit_code<>0))
        ORDER BY p.seq DESC LIMIT 1");
    $s->execute([(int)$w['alert_id'], (int)$w['session_id'], $tid]);
    $e = $s->fetch(PDO::FETCH_ASSOC);
    if (!$e) return null;
    $e['lineage_valid'] = (int)$e['tenant_id'] === $tid && (int)$e['agent_id'] === (int)$w['agent_id'];
    return westy_workflow_recovery($e);
}

function westy_workflow_reconcile(PDO $pdo, array $session): ?array
{
    $sid = (int)$session['id'];
    $w = westy_workflow_for_session($pdo, $sid);
    if (!$w || !westy_workflow_enabled() || (int)$w['attempts'] >= 10) return $w;
    if ($w['pending_payload'] !== null) $w = westy_workflow_deliver($pdo, $sid);
    if (!$w || $w['pending_payload'] !== null || $w['remote_state'] !== 'working') return $w;
    // Refresh ownership even while waiting for approval or recovery so takeover is visible promptly.
    westy_workflow_enqueue($pdo, $w, 'status', 'Check current ticket ownership before continuing the workflow.');
    $w = westy_workflow_deliver($pdo, $sid);
    if (!$w || $w['pending_payload'] !== null || $w['remote_state'] !== 'working') return $w;
    $state = (string)$session['status'];
    if (function_exists('repair_execution_required') && repair_execution_required($pdo)) {
        require_once __DIR__.'/westy_repair.php';
        $repair=westy_repair_reconcile($pdo,$w);
        if ($repair !== null) return westy_workflow_deliver($pdo,$sid);
    }
    if ($state === 'done') {
        $proof = westy_workflow_evidence($pdo, $w);
        if ($proof !== null) {
            westy_workflow_enqueue($pdo, $w, 'resolve', 'Westy completed troubleshooting. A successful agent job and fresh monitoring confirm the original alert recovered.', $proof);
        } elseif (time() - strtotime((string)$session['closed_at'] . ' UTC') > 1800) {
            westy_workflow_enqueue($pdo, $w, 'escalate', 'Westy finished its report, but fresh monitoring did not verify recovery within 30 minutes. A technician must review the session.');
        }
    } elseif (in_array($state, ['aborted', 'error'], true)) {
        westy_workflow_enqueue($pdo, $w, 'escalate', 'Westy stopped troubleshooting. A technician must review the saved command history and continue the ticket.');
    }
    return westy_workflow_deliver($pdo, $sid);
}

function westy_workflow_public(?array $w): ?array
{
    if (!$w) return null;
    $retired=westy_workflow_operator_retired($w);
    return ['id' => $w['id'], 'ticket_id' => $w['ticket_id'], 'ticket_url' => $w['ticket_url'],
        'state' => $retired?'retired':$w['remote_state'], 'handoff_pending' => !$retired && $w['pending_payload'] !== null,
        'needs_operator' => !$retired && (int)$w['attempts'] >= 10, 'approval_policy' => 'Ordinary authorized work may proceed after review. Dangerous or disruptive actions require exact approval.'];
}
