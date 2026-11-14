<?php
/** Read-only Westy entry point over the existing operator device/session services. */
declare(strict_types=1);

/** Measured recommendations from existing cases; the same owner/admin visibility as diagnostics. */
function mp_westy_hub_opportunities(PDO $pdo,int $tenantId,array $user,int $agentId=0,int $clientId=0):array
{
    if($tenantId!==tenant_require()||!in_array($user['role']??'', ['admin','tech'],true))return [];
    require_once __DIR__.'/westy_adaptive.php';
    $owner=($user['role']??'')==='admin'?'':' AND s.user_id=?';
    $q=tenant_prepare($pdo,"SELECT s.*,a.hostname,a.display_name,c.name AS client_name,c.id AS client_id,w.ticket_id,w.ticket_url
        FROM westy_diag_sessions s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=s.tenant_id AND a.is_archived=0
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=s.tenant_id
        LEFT JOIN westy_alert_workflows w ON w.id=s.workflow_key AND w.session_id=s.id AND w.tenant_id=s.tenant_id
            AND w.agent_id=a.id AND w.customer_id=c.suite_customer_id
        WHERE s.tenant_id=? AND (?=0 OR a.id=?) AND (?=0 OR c.id=?) ".$owner."
            AND (s.workflow_key IS NULL OR w.id IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM repair_executions r WHERE r.session_id=s.id AND r.tenant_id=s.tenant_id
                AND (r.agent_id<>s.agent_id OR r.client_id<>c.id OR COALESCE(r.customer_id,'')<>COALESCE(c.suite_customer_id,'')))
            AND NOT EXISTS (SELECT 1 FROM westy_diag_probes p WHERE p.session_id=s.id AND p.job_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM repair_executions r WHERE r.job_id=p.job_id AND r.session_id=s.id AND r.tenant_id=s.tenant_id
                    AND r.agent_id=s.agent_id AND r.client_id=c.id AND COALESCE(r.customer_id,'')=COALESCE(c.suite_customer_id,'')))
            AND EXISTS (SELECT 1 FROM westy_diag_probes p WHERE p.session_id=s.id AND JSON_EXTRACT(p.terminal_review_json,'$.version')=3)
        ORDER BY s.id DESC LIMIT 50",$tenantId);
    $args=[$tenantId,$agentId,$agentId,$clientId,$clientId];if($owner!=='')$args[]=(int)$user['id'];$q->execute($args);
    $out=[];$latest=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $session){
        $history=westy_adaptive_history($pdo,$session);
        foreach($history as $row)if($facts=westy_adaptive_assessment($row)){
            $aid=(int)$session['agent_id'];
            if(!isset($latest[$aid])||strcmp($facts['observed_at'],$latest[$aid]['observed_at'])>0)$latest[$aid]=$facts;
        }
        foreach(westy_adaptive_case_opportunities($history) as $item){
            $key=$session['agent_id'].':'.$item['kind'].':'.hash('sha256',json_encode($item['facts'],JSON_THROW_ON_ERROR));
            if(isset($out[$key]))continue;
            $out[$key]=$item+['session_id'=>(int)$session['id'],'agent_id'=>(int)$session['agent_id'],
                'client_id'=>(int)$session['client_id'],'client_name'=>$session['client_name'],
                'device_name'=>trim((string)$session['display_name'])?:$session['hostname'],
                'ticket_id'=>$session['ticket_id'],'ticket_url'=>$session['ticket_url']];
        }
    }
    foreach($out as &$item){
        $facts=$latest[$item['agent_id']]??null;
        if($item['kind']==='windows11_upgrade'&&$facts&&$facts['os']['product_type']===1&&$facts['os']['build']>=22000){
            $item['status']='resolved';$item['next_step']='Later native evidence reports Windows11 at '.$facts['observed_at'].'. Confirm ongoing servicing and application support; original incident recovery remains separate.';
        }
    }unset($item);
    $out=array_merge(array_values($out),mp_westy_hardware_opportunities($pdo,$tenantId,$user,$agentId,$clientId));
    usort($out,static fn(array $a,array $b):int=>[$a['status']==='resolved',$a['priority']]<=>[$b['status']==='resolved',$b['priority']]);return $out;
}

/** Accepted existing hardware findings remain useful without another device check or contact. */
function mp_westy_hardware_opportunities(PDO $pdo,int $tenantId,array $user,int $agentId=0,int $clientId=0):array
{
    if($tenantId!==tenant_require()||!in_array($user['role']??'', ['admin','tech'],true))return [];
    require_once __DIR__.'/westy_hardware.php';require_once __DIR__.'/westy_workflow_learning.php';
    if(!mp_hw_available($pdo))return [];
    $owner=($user['role']??'')==='admin'?'':' AND s.user_id=?';
    $q=tenant_prepare($pdo,"SELECT f.*,s.id AS case_id,a.hostname,a.display_name,c.name AS client_name,c.id AS client_id,al.severity
        FROM westy_hardware_findings f
        JOIN westy_hardware_issues i ON i.issue_key=f.issue_key AND i.tenant_id=f.tenant_id AND i.decision_revision=f.decision_revision
        JOIN westy_alert_workflows w ON w.id=f.workflow_id AND w.tenant_id=f.tenant_id
        JOIN westy_diag_sessions s ON s.id=w.session_id AND s.workflow_key=w.id AND s.tenant_id=w.tenant_id AND s.agent_id=w.agent_id
        JOIN agents a ON a.id=w.agent_id AND a.tenant_id=w.tenant_id AND a.is_archived=0
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=w.tenant_id AND c.suite_customer_id=w.customer_id
        JOIN alerts al ON al.id=w.alert_id AND al.agent_id=a.id
        WHERE f.tenant_id=? AND f.delivery_state='accepted' AND (?=0 OR a.id=?) AND (?=0 OR c.id=?) ".$owner."
        ORDER BY f.id DESC LIMIT 50",$tenantId);
    $args=[$tenantId,$agentId,$agentId,$clientId,$clientId];if($owner!=='')$args[]=(int)$user['id'];$q->execute($args);
    $out=[];$seen=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(isset($seen[$row['issue_key']]))continue;
        try{
            [$workflow,$device]=mp_hw_lineage($pdo,$row['workflow_id'],false);
            $facts=json_decode($row['evidence_json'],true,32,JSON_THROW_ON_ERROR);
            if(!hash_equals($row['device_binding_key'],mp_hw_binding($workflow,$device))
                ||!hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_json']))
                ||($facts['device_binding_key']??null)!==$row['device_binding_key']||($facts['workflow_key']??null)!==$workflow['id']
                ||($facts['decision_revision']??null)!==(int)$row['decision_revision']||!is_array($facts['measurement']['facts']??null))continue;
            $options=mp_hw_options($facts['constraint_code'],$facts['decision_code']);
        }catch(TenantScopeMissing|TenantNotScoped $error){throw $error;}
        catch(RuntimeException|InvalidArgumentException|JsonException){continue;}
        $seen[$row['issue_key']]=true;
        $out[]=['kind'=>$facts['constraint_code'],'priority'=>$facts['constraint_code']==='hardware_failure'||$row['severity']==='critical'?1:2,
            'status'=>'open','confidence'=>'Recorded '.$facts['decision_basis'].'; the ticket accepted this finding, not a completed upgrade.',
            'coverage'=>'Unknown — verify the service agreement.','quote_need'=>'Unknown — scope the compatible upgrade before quoting.',
            'evidence_at'=>$facts['measurement']['measured_at']??$row['created_at'],
            'recommendation'=>'Arrange the recorded '.str_replace('_',' ',$facts['decision_code']).' for the '.str_replace('_',' ',$facts['constraint_code']).' finding.',
            'impact'=>'The recorded hardware constraint remains unresolved until the required remedy and fresh symptom recovery are demonstrated.',
            'facts'=>[westy_case_text(mp_hw_fact_summary($facts['measurement']['facts']),650),westy_case_text($facts['decision_reason']??'',500)],
            'options'=>[$options],'missing_facts'=>['Current condition since this observation','Component compatibility and serviceability','Service coverage and quote','Completed upgrade and fresh recovery'],
            'next_step'=>'MSP staff should review the accepted case and confirm the compatible upgrade and data-protection plan. A closed ticket alone does not prove that hardware was replaced.',
            'session_id'=>(int)$row['case_id'],'agent_id'=>(int)$device['id'],'client_id'=>(int)$row['client_id'],'client_name'=>$row['client_name'],
            'device_name'=>trim((string)$row['display_name'])?:$row['hostname'],'ticket_id'=>$workflow['ticket_id'],'ticket_url'=>$workflow['ticket_url']];
    }
    return $out;
}

function mp_westy_hub_devices(PDO $pdo, int $tenantId, string $search): array
{
    $q = tenant_prepare($pdo, 'SELECT a.id,a.hostname,a.display_name,a.os_name,a.capabilities_json,
            a.last_seen_at,a.heartbeat_secs,c.name AS client_name
        FROM agents a LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          AND (a.hostname LIKE ? OR a.display_name LIKE ? OR c.name LIKE ?)
        ORDER BY c.name,a.hostname LIMIT 101', $tenantId);
    $term = '%' . $search . '%';
    $q->execute([$tenantId,$tenantId,$term,$term,$term]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Direct ids are resolved again, independently of the search results. */
function mp_westy_hub_device(PDO $pdo, int $tenantId, int $id): ?array
{
    $q = tenant_prepare($pdo, 'SELECT a.id,a.hostname,a.display_name,a.os_name,a.capabilities_json,
            a.last_seen_at,a.heartbeat_secs,c.name AS client_name
        FROM agents a LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)', $tenantId);
    $q->execute([$tenantId,$tenantId,$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Recheck current computer/client visibility over the existing bounded alert result. */
function mp_westy_hub_alerts(PDO $pdo, int $tenantId, array $alerts, int $agentId): array
{
    $alerts = array_slice($alerts,0,200);
    $ids = array_values(array_unique(array_map(static fn(array $a): int => (int)$a['agent_id'],$alerts)));
    if (!$ids) return [];
    $placeholders = implode(',',array_fill(0,count($ids),'?'));
    $q = tenant_prepare($pdo, 'SELECT a.id FROM agents a
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          AND a.id IN (' . $placeholders . ')', $tenantId);
    $q->execute(array_merge([$tenantId,$tenantId],$ids));
    $permitted = array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
    return array_values(array_filter($alerts,static fn(array $a): bool =>
        isset($permitted[(int)$a['agent_id']]) && (!$agentId || (int)$a['agent_id'] === $agentId)));
}

/** Match assistant_diag's existing owner-or-admin authority, including on history. */
function mp_westy_hub_sessions(PDO $pdo, int $tenantId, array $user, int $agentId): array
{
    $owner = ($user['role'] ?? '') === 'admin' ? '' : ' AND s.user_id=?';
    $device = $agentId > 0 ? ' AND a.id=?' : '';
    $q = tenant_prepare($pdo, 'SELECT s.id,s.agent_id,s.problem,s.status,s.created_at,s.closed_at,
            a.hostname,a.display_name
        FROM westy_diag_sessions s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=?
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE s.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
        ' . $owner . $device . ' ORDER BY s.id DESC LIMIT 20', $tenantId);
    $params = [$tenantId,$tenantId,$tenantId];
    if ($owner !== '') $params[] = (int)$user['id'];
    if ($agentId > 0) $params[] = $agentId;
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Native history keeps its existing customer-binding visibility predicate. No outputs/payloads. */
function mp_westy_hub_jobs(PDO $pdo, int $tenantId, int $agentId): array
{
    $visibility = mp_native_job_visibility_sql();
    $device = $agentId > 0 ? ' AND a.id=?' : '';
    $q = tenant_prepare($pdo, 'SELECT j.id,j.agent_id,j.job_type,j.status,j.exit_code,j.created_at,
            a.hostname,a.display_name
        FROM jobs j JOIN agents a ON a.id=j.agent_id AND a.tenant_id=?
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          ' . $device . ' AND ' . $visibility . '
        ORDER BY j.id DESC LIMIT 20', $tenantId);
    $params = [$tenantId,$tenantId];
    if ($agentId > 0) $params[] = $agentId;
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * PURE. A saved session's state in plain words, for the hub's lists.
 * `open` says which list it belongs in: still being worked on, or finished. A state this page does not
 * know is shown as the stored word and counted as in progress, so nothing is hidden or guessed.
 *
 * @return array{label:string,tone:string,open:bool}
 */
function mp_westy_hub_session_state(string $status): array
{
    return match ($status) {
        'active'            => ['label' => 'Working on it',   'tone' => 'tag-running', 'open' => true],
        'awaiting_approval' => ['label' => 'Needs approval',  'tone' => 'tag-queued',  'open' => true],
        'done'              => ['label' => 'Report ready',    'tone' => 'tag-done',    'open' => false],
        'aborted'           => ['label' => 'Stopped',         'tone' => '',            'open' => false],
        'error'             => ['label' => "Couldn't finish", 'tone' => 'tag-error',   'open' => false],
        default             => ['label' => $status !== '' ? $status : 'Unknown', 'tone' => '', 'open' => true],
    };
}

/**
 * Approvals that are waiting in this workspace's running alert queue, for the hub's one-line reminder.
 *
 * Who may be told is decided by the queue's own rule, westy_queue_assert_owner(): the person who started
 * the queue, or an administrator. Anyone else, a queue that is not there, storage that is missing or
 * broken, and any refusal all answer null: the reminder is a convenience, and the queue page stays the
 * place where an approval is read and decided. Only the alert's words and the computer's name are read;
 * the proposed operation itself is never read here.
 *
 * @return ?array{queue_id:string,count:int,own:bool,alert_message:string,device_name:string}
 */
function mp_westy_hub_waiting(PDO $pdo, array $user): ?array
{
    if (!function_exists('westy_queue_installed')) return null;
    try {
        if (!westy_queue_installed($pdo)) return null;
        $queue = westy_queue_active($pdo);
        if (!$queue) return null;
        westy_queue_assert_owner($pdo, $queue, (int)($user['id'] ?? 0), (string)($user['role'] ?? ''));
        $rows = tenant_query($pdo, "SELECT i.alert_message,i.device_name FROM westy_queue_approvals a
            JOIN westy_alert_queue_items i ON i.id=a.item_id AND i.tenant_id=a.tenant_id
            WHERE a.tenant_id=? AND i.tenant_id=? AND i.queue_id=? AND i.status='active' AND a.status='pending' AND a.expires_at>?
            ORDER BY i.position,a.id", [tenant_require(), tenant_require(), $queue['id'], gmdate('Y-m-d H:i:s')])->fetchAll(PDO::FETCH_ASSOC);
    } catch (TenantScopeMissing|TenantNotScoped $refusal) {
        throw $refusal;
    } catch (Throwable) {
        return null;
    }
    if (!$rows) return null;
    return ['queue_id' => (string)$queue['id'], 'count' => count($rows), 'own' => (int)$queue['user_id'] === (int)($user['id'] ?? 0),
        'alert_message' => (string)$rows[0]['alert_message'], 'device_name' => (string)$rows[0]['device_name']];
}

/**
 * The alert queue this person may open now, for the Alert queue tab in Westy's row of tabs. Who may is
 * the queue's own rule (westy_queue_open_for() in lib/westy_alert_queue.php); without the queue, none.
 */
function mp_westy_hub_queue_open(PDO $pdo, array $user): ?string
{
    return function_exists('westy_queue_open_for') ? westy_queue_open_for($pdo, $user) : null;
}
