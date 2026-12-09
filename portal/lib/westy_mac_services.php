<?php
/** The unattended Mac service-list check. Only validated launchd labels leave the parser. */
declare(strict_types=1);
require_once __DIR__.'/native_contract.php';
require_once __DIR__.'/westy_queue_policy.php';

function westy_mac_services_parse(string $output): ?array
{
    if (strlen($output)>65536) return null;
    $valid=false;
    $found=['other'=>[], 'apple'=>[], 'truncated'=>false];
    $lines=preg_split('/\r\n|\r|\n/',$output);
    foreach ($lines as $index=>$line) {
        if ($line==='...[truncated]') {
            $found['truncated']=true;
            continue;
        }
        // The agent appends a newline and marker even when the byte cap cuts through a label.
        if (($lines[$index+1]??null)==='...[truncated]') continue;
        if (!preg_match('/\A\s*(?:-|[0-9]+)\s+(-?[0-9]+)\s+([A-Za-z0-9][A-Za-z0-9_.@-]{0,127})\s*\z/',$line,$fields)) continue;
        $valid=true;
        if (ltrim($fields[1],'-0')==='') continue;
        $label=$fields[2];
        $found[str_starts_with($label,'com.apple.')?'apple':'other'][]=$label;
    }
    if (!$valid) return null;
    sort($found['other'],SORT_STRING);
    sort($found['apple'],SORT_STRING);
    return $found;
}

function westy_mac_services_summary(string $output): ?string
{
    $found=westy_mac_services_parse($output);
    if ($found===null) return null;
    $apple=count($found['apple']);
    $total=count($found['other'])+$apple;
    $end=($found['truncated']?' The service list was truncated.':'').' Westy only read the list and changed nothing.';
    if ($total===0) return WESTY_MAC_SERVICES_CLEAR_PREFIX.' The alert may clear by itself.'.$end.' A technician should review the alert.';
    $start=WESTY_MAC_SERVICES_FAILED_PREFIX.$total.' service'.($total===1?'':'s').' with a non-zero last exit. ';
    $appleCount=$apple.' Apple service'.($apple===1?'':'s');
    $end.=' A technician should check these services.';
    $labels=$found['other']?:$found['apple'];
    $limit=min(count($labels),$found['other']?15:5);
    do {
        $omitted=count($labels)-$limit;
        $list=implode(', ',array_slice($labels,0,$limit)).($omitted?' and '.$omitted.' more':'');
        $summary=$start.($found['other']?'Non-Apple services include '.$list.'. '.$appleCount:$appleCount.' including '.$list).'.'.$end;
        --$limit;
    } while (strlen($summary)>2000);
    return $summary;
}

/** Admission before a session exists. Reuse the real requester, pilot and C0 limits. */
function westy_mac_services_readiness(PDO $pdo,array $context,int $owner,?int $ownJob=null): ?string
{
    require_once __DIR__.'/native_management.php';
    require_once __DIR__.'/westy_autonomy.php';
    $a=$context['agent'];$alert=$context['alert'];$tid=tenant_require();
    if ((int)$a['tenant_id']!==$tid || (int)$a['id']!==(int)$alert['agent_id'] || !empty($a['isolated'])
        || $alert['rule_key']!=='native_failed_services' || $alert['metric_key']!=='native_failed_services' || $alert['instance']!==''
        || mp_agent_platform($a)!=='macos' || !$owner
        || !mp_native_operation_decision($a,'services',mp_native_requester_role($pdo,$tid,$owner),mp_native_config())['ok']) return 'unsupported_device';
    if (!westy_mac_services_policy($pdo,(int)$a['client_id'],$owner)) return 'policy_restricted';
    $busy=$pdo->prepare("SELECT j.id FROM jobs j JOIN agents a ON a.id=j.agent_id
        WHERE a.tenant_id=? AND a.id=? AND j.job_type IN ('macos_operation','linux_operation')
        AND j.status IN ('queued','running') AND j.id<>? LIMIT 1".($pdo->inTransaction()?' FOR UPDATE':''));
    $busy->execute([$tid,$a['id'],$ownJob??0]);
    return $busy->fetchColumn()===false?null:'device_busy';
}

function westy_mac_services_policy(PDO $pdo,int $client,int $owner): bool
{
    require_once __DIR__.'/client_autonomy.php';
    $policy=westy_client_policy_row($pdo,$client,$pdo->inTransaction());
    $limits=westy_autonomy_client_limits($policy['row'],'C0')+westy_autonomy_tenant_limits($pdo,'C0');
    return westy_autonomy_level_for_source($pdo,['user_id'=>$owner],'automatic_queue')==='auto'
        && in_array(westy_autonomy_min($limits),['auto','auto_notify'],true)
        && !client_autonomy_westy_is_off($pdo,$client,$policy['row']);
}

/** Recheck current authority before reading a result and again before posting its service names. */
function westy_mac_services_assert_review(PDO $pdo,array $item,array $q): void
{
    westy_queue_assert_sponsor($pdo,(int)$q['user_id'],$q);
    $context=westy_queue_context($pdo,$item);
    if (!in_array($context['alert']['status'],['open','acked'],true)) throw new WestyQueueRefused('alert_resolved');
    if (!westy_mac_services_policy($pdo,(int)$item['client_id'],(int)$q['user_id'])
        || !westy_automatic_queue_permitted($pdo,$q['id'])) throw new WestyQueueRefused('policy_restricted');
    $session=westy_diag_session_get($pdo,tenant_require(),(int)$item['session_id']);
    if (!$session || !westy_queue_enabled() || westy_stop_fence($pdo,$session)!==null) throw new WestyQueueRefused('stopped');
}

/** A handoff needs a bound, active case. Issuing or claiming a job needs fresh execution authority too. */
function westy_mac_services_case(PDO $pdo,int $sid): ?array
{
    $tid=tenant_require();
    $item=westy_queue_item_for_session($pdo,$sid);
    if (!westy_queue_mac_services($pdo,$item) || $item['status']!=='active') return null;
    $queue=westy_queue_get($pdo,$item['queue_id']);
    $s=westy_diag_session_get($pdo,$tid,$sid);
    $w=westy_workflow_for_session($pdo,$sid,true);
    if (!$queue || $queue['status']!=='running' || (int)$queue['active_item_id']!==(int)$item['id']
        || (int)$queue['active_tenant']!==$tid || !$s || $s['status']!=='active' || (int)$s['user_id']!==(int)$queue['user_id']
        || (int)$s['agent_id']!==(int)$item['agent_id']
        || !$w || $w['remote_state']!=='working' || (int)$w['remote_version']<1 || (int)$w['ticket_id']<1
        || $w['pending_payload']!==null || (int)$w['attempts']>=10
        || $s['workflow_key']!==$w['id']
        || (int)$w['alert_id']!==(int)$item['alert_id'] || (int)$w['agent_id']!==(int)$item['agent_id']
        || $w['customer_id']!==$item['customer_id'] || !westy_workflow_delivery_binding($pdo,$w)) return null;
    return ['session'=>$s,'workflow'=>$w,'item'=>$item,'queue'=>$queue];
}

function westy_mac_services_may_send(PDO $pdo,array $case,?int $ownJob=null): bool
{
    ['session'=>$s,'item'=>$item,'queue'=>$q]=$case;
    $uid=(int)$s['user_id'];
    if (!westy_queue_enabled() || !westy_automatic_queue_permitted($pdo,$q['id'])
        || time()-strtotime($item['started_at'].' UTC')>=WESTY_QUEUE_ITEM_SECONDS) return false;
    westy_queue_assert_sponsor($pdo,$uid,$q);
    $context=westy_queue_context($pdo,$item);
    if (!in_array($context['alert']['status'],['open','acked'],true)
        || westy_workflow_current_readiness($pdo,$context['alert'])!==[]
        || !westy_queue_heartbeat_fresh($context['agent'])
        || westy_mac_services_readiness($pdo,$context,$uid,$ownJob)!==null
        || !in_array(westy_autonomy_effective($pdo,$s,'C0')['level'],['auto','auto_notify'],true)
        || westy_stop_fence($pdo,$s)!==null) return false;
    // The shell fence has no native receipt. It must check every shell job without an exclusion.
    repair_execution_staff_session_idle($pdo,(int)$s['agent_id'],(int)$s['id']);
    return true;
}

/** The writer must be inside the case's native reservation, even when called directly under a staff scope. */
function westy_mac_services_mint_receipt(PDO $pdo,int $agent,?int $owner,array $opts): bool
{
    $execution=$opts['execution']??[];
    $sid=$execution['session_id']??null;$receipt=$execution['native_request_id']??null;
    if (!$pdo->inTransaction() || !$owner || !is_int($sid) || $sid<1 || !is_int($receipt) || $receipt<1
        || array_diff_key($execution,['session_id'=>true,'native_request_id'=>true])
        || ($opts['status']??null)!=='queued' || ($opts['delivered_via']??'poll')!=='poll' || isset($opts['tool_action_id'])) return false;
    require_once __DIR__.'/westy_diag_driver.php';
    $case=westy_mac_services_case($pdo,$sid);
    if (!$case || (int)$case['session']['agent_id']!==$agent || (int)$case['session']['user_id']!==$owner) return false;
    return tenant_query($pdo,"SELECT id FROM native_job_requests WHERE tenant_id=? AND id=? AND agent_id=? AND requested_by=?
        AND request_key=? AND operation='services' AND job_id IS NULL AND canceled_at IS NULL AND expires_at>NOW() FOR UPDATE",
        [tenant_require(),$receipt,$agent,$owner,str_replace('-','',$case['workflow']['id'])])->fetchColumn()!==false;
}

/** The polling query projects only id, type and payload. Read the stored job and its case link under the claim lock. */
function westy_mac_services_claim(PDO $pdo,array $receipt,int $job,?string &$refusal): bool
{
    $tid=tenant_require();
    $agent=(int)$receipt['agent_id'];
    $query=$pdo->prepare("SELECT j.id,log.detail AS case_link FROM jobs j JOIN agents a ON a.id=j.agent_id
        LEFT JOIN audit_log log ON log.tenant_id=a.tenant_id AND log.agent_id=a.id
            AND log.action='westy_mac_services_check' AND log.detail LIKE ?
        WHERE a.tenant_id=? AND a.id=? AND j.id=? AND j.job_type='macos_operation' LIMIT 2 FOR UPDATE");
    $query->execute(['% job='.$job,$tid,$agent,$job]);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)!==1) return false;
    $link=$rows[0]['case_link'];
    if ($link===null) {
        try {
            $stamp=$pdo->prepare('SELECT j.created_by_ai_staff_id FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=? AND j.id=? FOR UPDATE');
            $stamp->execute([$tid,$agent,$job]);
            if ($stamp->fetchColumn()) return false;
        } catch (PDOException $e) {
            // Ordinary native jobs predate the optional staff stamp.
            if ((int)($e->errorInfo[1]??0)!==1054) throw $e;
        }
        // Older queues can be unstamped. Their receipt key is the case UUID without hyphens.
        $workflowId=preg_replace('/\A(.{8})(.{4})(.{4})(.{4})(.{12})\z/','$1-$2-$3-$4-$5',$receipt['request_key']);
        try {
            return tenant_query($pdo,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND agent_id=? AND id=? FOR SHARE NOWAIT',
                [$tid,$agent,$workflowId])->fetchColumn()===false;
        } catch (PDOException $e) {
            // An operator can use native jobs on a pre-workflow installation.
            if ((int)($e->errorInfo[1]??0)===1146) return true;
            throw $e;
        }
    }
    if (!preg_match('/\Asession=([1-9][0-9]*) job='.$job.'\z/',$link,$match)) return false;
    require_once __DIR__.'/westy_diag_driver.php';
    $case=westy_mac_services_case($pdo,(int)$match[1]);
    if ($case===null || (int)$case['session']['agent_id']!==$agent
        || (int)$case['session']['user_id']!==(int)$receipt['requested_by']
        || str_replace('-','',$case['workflow']['id'])!==$receipt['request_key']) return false;
    if ((int)$receipt['age_seconds']>=MP_NATIVE_MAC_SERVICES_CLAIM_SECONDS) {
        $refusal='westy_mac_no_answer';
        westy_mac_services_cancel($pdo,$case['item'],$refusal);
        return false;
    }
    return westy_mac_services_may_send($pdo,$case,$job);
}

/** Identify this automatic route independently of its audit link, including on a late result. */
function westy_mac_services_receipt_item(PDO $pdo,int $tenant,int $agent,int $owner,string $key): ?array
{
    try {
        $item=tenant_query($pdo,"SELECT i.* FROM westy_diag_sessions s JOIN westy_alert_queue_items i
                ON i.tenant_id=s.tenant_id AND i.session_id=s.id AND i.agent_id=s.agent_id
            JOIN westy_automatic_queue_origins o ON o.tenant_id=i.tenant_id AND o.queue_id=i.queue_id
            WHERE s.tenant_id=? AND s.agent_id=? AND s.user_id=? AND REPLACE(s.workflow_key,'-','')=?
                AND i.rule_key='native_failed_services' LIMIT 1",[$tenant,$agent,$owner,$key],$tenant);
        return $item->fetch(PDO::FETCH_ASSOC)?:null;
    } catch (PDOException $e) {
        // Native operator jobs and diagnostics predate automatic queues.
        if ((int)($e->errorInfo[1]??0)===1146 || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' && str_contains($e->getMessage(),'no such table'))) return null;
        throw $e;
    }
}

/** Lock the case's receipt even if its audit link has gone missing. Never select device output here. */
function westy_mac_services_job(PDO $pdo,array $item): ?array
{
    return tenant_query($pdo,"SELECT r.id AS receipt_id,r.job_id,r.canceled_at,r.expires_at>NOW() AS current_receipt,
        j.status,j.exit_code,UNIX_TIMESTAMP(r.created_at) AS minted,UNIX_TIMESTAMP(j.picked_at) AS picked,
        UNIX_TIMESTAMP(j.finished_at) AS finished,UNIX_TIMESTAMP() AS db_now,
        CASE WHEN j.status='expired' AND BINARY j.output='westy_mac_no_answer' THEN 'mac_no_answer'
             WHEN j.status='expired' AND BINARY j.output='westy_mac_services_claim_error' THEN 'mac_services_error' END AS refusal
        FROM westy_diag_sessions s JOIN westy_alert_queue_items i ON i.tenant_id=s.tenant_id AND i.session_id=s.id AND i.agent_id=s.agent_id
        JOIN native_job_requests r ON r.tenant_id=s.tenant_id AND r.agent_id=s.agent_id AND r.client_id=i.client_id
            AND r.requested_by=s.user_id AND r.request_key=BINARY REPLACE(s.workflow_key,'-','')
        JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id AND j.created_by=r.requested_by
        WHERE s.tenant_id=? AND s.id=? AND s.agent_id=? AND i.id=? AND i.rule_key='native_failed_services' AND r.operation='services'
            AND j.job_type='macos_operation' AND BINARY j.payload=? AND r.payload_sha256=? FOR UPDATE",
        [tenant_require(),$item['session_id'],$item['agent_id'],$item['id'],MP_NATIVE_MAC_SERVICES_PAYLOAD,
            hash('sha256',MP_NATIVE_MAC_SERVICES_PAYLOAD)])->fetch(PDO::FETCH_ASSOC)?:null;
}

/** The caller owns the case/Stop transaction. Refusing the receipt also fences a late native POST. */
function westy_mac_services_cancel(PDO $pdo,array $item,string $reason='Westy stopped the Mac services read.',?bool &$expired=null): bool
{
    $expired=false;
    if (!$pdo->inTransaction()) throw new LogicException('Mac case cancellation needs its transaction');
    $job=westy_mac_services_job($pdo,$item);
    if (!$job || !in_array($job['status'],['queued','running','expired'],true)) return false;
    require_once __DIR__.'/native_management.php';
    if (script_runs_job_is_linked($pdo,(int)$job['job_id'],(int)$item['agent_id'])) return false;
    $canceled=tenant_query($pdo,'UPDATE native_job_requests SET canceled_at=NOW() WHERE tenant_id=? AND id=? AND job_id=? AND canceled_at IS NULL',
        [tenant_require(),$job['receipt_id'],$job['job_id']]);
    if ($job['status']!=='expired') {
        mp_native_expire_job($pdo,(int)$item['agent_id'],(int)$job['job_id'],$job['status'],$reason);
        $expired=true;
    }
    return $canceled->rowCount()===1;
}

/** Return the still-pending check to the queue's usual time-limit handoff. */
function westy_mac_services_time_limit(PDO $pdo,array $item): void
{
    westy_mac_services_cancel($pdo,$item);
    tenant_query($pdo,"UPDATE westy_alert_queue_items SET status='draining',reason='time_limit'
        WHERE tenant_id=? AND id=? AND session_id=? AND status='active'",[tenant_require(),$item['id'],$item['session_id']]);
}

/** Only the atomically linked job and receipt can contribute a result to this case. */
function westy_mac_services_step(PDO $pdo,int $sid): void
{
    require_once __DIR__.'/native_management.php';
    require_once __DIR__.'/westy_case_verdict.php';
    $tid=tenant_require();
    $deliver=false;
    mp_active_tenant_write($pdo,$tid,static function()use($pdo,$tid,$sid,&$deliver):void {
        $case=westy_mac_services_case($pdo,$sid);
        if (!$case) {
            $item=westy_queue_item_for_session($pdo,$sid);
            if (westy_queue_mac_services($pdo,$item) && $item['status']==='active'
                && time()-strtotime($item['started_at'].' UTC')>=WESTY_QUEUE_ITEM_SECONDS
                && (westy_diag_session_get($pdo,$tid,$sid)['status']??null)==='active') westy_mac_services_time_limit($pdo,$item);
            return;
        }
        ['session'=>$s,'workflow'=>$w,'item'=>$item]=$case;
        westy_mac_services_assert_review($pdo,$item,$case['queue']);
        $agent=(int)$s['agent_id'];$owner=(int)$s['user_id'];
        $key=str_replace('-','',$w['id']); // One receipt identity for the whole workflow.
        $deadline=strtotime($item['started_at'].' UTC')+WESTY_QUEUE_ITEM_SECONDS;
        $timedOut=time()>=$deadline;
        $marker=$pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=?
            AND action='westy_mac_services_check' AND detail LIKE ? LIMIT 2 FOR UPDATE");
        $marker->execute([$tid,$agent,'session='.$sid.' job=%']);
        $links=$marker->fetchAll(PDO::FETCH_COLUMN);
        $summary=null;
        $reason='unreadable';
        if (!$links) {
            if ($timedOut) {westy_mac_services_time_limit($pdo,$item);return;}
            // A partial receipt, failed audit link or refused mint rolls back before the handoff commits.
            $pdo->exec('SAVEPOINT westy_mac_mint');
            try {
                mp_native_request($pdo,$agent,$owner,$key,json_decode(MP_NATIVE_MAC_SERVICES_PAYLOAD,true,8,JSON_THROW_ON_ERROR),'',$sid);
                $pdo->exec('RELEASE SAVEPOINT westy_mac_mint');
                return;
            } catch (Throwable $e) {
                if ($e instanceof Error) {
                    error_log('[milepost] westy_mac_services_mint_error');
                    $reason='mac_services_error';
                }
                if (!$pdo->inTransaction() || $e instanceof TenantScopeMissing || $e instanceof TenantNotScoped
                    || westy_stop_retryable_database_error($e) || ($e instanceof PDOException && (int)($e->errorInfo[1]??0)===3572)) throw $e;
                $pdo->exec('ROLLBACK TO SAVEPOINT westy_mac_mint');
            }
            $pdo->exec('RELEASE SAVEPOINT westy_mac_mint');
        } elseif (count($links)===1 && preg_match('/\Asession='.$sid.' job=([1-9][0-9]*)\z/',$links[0],$m)) {
            $row=westy_mac_services_job($pdo,$item);
            if ($row && (int)$row['job_id']===(int)$m[1]) {
                $pending=$row['status']==='running' || ($row['status']==='queued' && (int)$row['current_receipt']===1);
                $claimBy=(int)$row['minted']+MP_NATIVE_MAC_SERVICES_CLAIM_SECONDS;
                $answerBy=$row['picked']===null || (int)$row['picked']>=$claimBy?$claimBy:(int)$row['picked']+MP_NATIVE_MAC_SERVICES_RESULT_SECONDS;
                $observed=(int)($row['finished']??$row['db_now']);
                // Use the first deadline and the recorded finish time, even when the driver runs late.
                if ($timedOut && $deadline<=$answerBy && ($pending || $observed>$deadline)) {
                    westy_mac_services_time_limit($pdo,$item);
                    return;
                }
                if ($row['refusal']!==null) $reason=$row['refusal'];
                elseif ($observed>=$answerBy && ($row['canceled_at']===null || $row['status']==='expired')) {
                    $reason='mac_no_answer';
                    westy_mac_services_cancel($pdo,$item,'westy_mac_no_answer');
                } elseif ($row['canceled_at']===null && $pending) return;
                elseif ($row['canceled_at']===null && $row['status']==='done' && (string)$row['exit_code']==='0' && $row['finished']!==null && $row['picked']!==null) {
                    $output=$pdo->prepare('SELECT j.output FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=? AND j.id=?');
                    $output->execute([$tid,$agent,$row['job_id']]);
                    $summary=westy_mac_services_summary((string)$output->fetchColumn());
                    if ($summary!==null) $reason='mac_services';
                }
            }
        }
        if (westy_diag_session_close($pdo,$tid,$sid,'error',null,'escalation:'.$reason)) {
            $summary??=$reason==='unreadable'?westy_case_verdict_sentence('unreadable'):westy_queue_reason($reason);
            if (!westy_workflow_enqueue($pdo,$w,'escalate',$summary))
                throw new RuntimeException('Mac service check handoff changed');
            if ($reason==='mac_no_answer') {
                westy_queue_finish_item($pdo,$item,'needs_human',$reason);
                tenant_query($pdo,"UPDATE westy_alert_queues q SET active_tenant=NULL,status='completed',reason='complete',updated_at=UTC_TIMESTAMP()
                    WHERE q.tenant_id=? AND q.id=? AND q.status='running' AND q.active_item_id IS NULL
                    AND NOT EXISTS (SELECT 1 FROM westy_alert_queue_items i WHERE i.tenant_id=q.tenant_id AND i.queue_id=q.id
                        AND i.status IN ('pending','active','draining'))",[$tid,$item['queue_id']]);
                $deliver=true;
            } elseif ($reason!=='unreadable') tenant_query($pdo,"UPDATE westy_alert_queue_items SET reason=?
                WHERE tenant_id=? AND id=? AND session_id=? AND status='active'",[$reason,$tid,$item['id'],$sid]);
        }
    });
    if ($deliver) westy_workflow_deliver($pdo,$sid);
}
