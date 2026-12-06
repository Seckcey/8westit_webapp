<?php
/** Explicit continuation identities; never an automatic retry or a historical-row rewrite. */
declare(strict_types=1);

/** Legacy dispatch remains available during an absent/partial successor migration. */
function westy_repair_continuation_columns(PDO $pdo): array
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return [];
    return $pdo->query("SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('automation_runs','westy_repair_attempts')
        AND COLUMN_NAME IN ('attempt_key','predecessor_run_id') ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll(PDO::FETCH_COLUMN);
}

/** Read-only classification of this migration's exact footprint, not an applier.
 * MySQL commits each ALTER independently. Select only the missing file after a
 * partial application; a fully applied schema must never replay either ALTER.
 */
function westy_repair_continuation_schema(PDO $pdo): array
{
    $hold=['state'=>'unexpected','migrations'=>[]];
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return $hold;
    $engines=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('automation_runs','westy_repair_attempts')")->fetchAll(PDO::FETCH_COLUMN);
    if(count($engines)!==2||array_values(array_unique($engines))!==['InnoDB'])return $hold;
    $columns=$pdo->query("SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME) AS name,COLUMN_TYPE,CHARACTER_SET_NAME,COLLATION_NAME,
        IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('automation_runs','westy_repair_attempts') AND COLUMN_NAME IN ('attempt_key','predecessor_run_id')
        ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    foreach($columns as $name=>$column){
        $expected=str_ends_with($name,'.attempt_key')
            ?['COLUMN_TYPE'=>'char(36)','CHARACTER_SET_NAME'=>'ascii','COLLATION_NAME'=>'ascii_bin','IS_NULLABLE'=>'NO','COLUMN_DEFAULT'=>'','EXTRA'=>'']
            :['COLUMN_TYPE'=>'int unsigned','CHARACTER_SET_NAME'=>null,'COLLATION_NAME'=>null,'IS_NULLABLE'=>'YES','COLUMN_DEFAULT'=>null,'EXTRA'=>''];
        if($column!==$expected)return $hold;
    }
    $indexParts=$pdo->query("SELECT CONCAT(TABLE_NAME,'.',INDEX_NAME) AS name,COLUMN_NAME,SEQ_IN_INDEX,NON_UNIQUE,SUB_PART,INDEX_TYPE,COLLATION,IS_VISIBLE
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND ((TABLE_NAME='automation_runs' AND INDEX_NAME IN ('uq_autorun','uq_autorun_unsent_predecessor'))
          OR (TABLE_NAME='westy_repair_attempts' AND INDEX_NAME IN ('PRIMARY','uq_westy_repair_run')))
        ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
    $keyParts=[];
    foreach($indexParts as $part){
        // Inspect every part before aggregation: filtering rows could hide an
        // added prefix/descending column that weakens the unique parent key.
        if((int)$part['NON_UNIQUE']!==0||$part['SUB_PART']!==null||$part['INDEX_TYPE']!=='BTREE'
            ||$part['COLLATION']!=='A'||$part['IS_VISIBLE']!=='YES'||$part['COLUMN_NAME']===null
            ||(int)$part['SEQ_IN_INDEX']!==count($keyParts[$part['name']]??[])+1)return $hold;
        $keyParts[$part['name']][]=$part['COLUMN_NAME'];
    }
    $keys=array_map(static fn(array $parts):string=>implode(',',$parts),$keyParts);
    if(($keys['westy_repair_attempts.uq_westy_repair_run']??'')!=='automation_run_id')return $hold;
    $foreign=$pdo->query("SELECT k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,
        r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
        WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME='automation_runs' AND k.CONSTRAINT_NAME='fk_autorun_unsent_predecessor'")->fetchAll(PDO::FETCH_ASSOC);
    $foreignOk=count($foreign)===1&&$foreign[0]['COLUMN_NAME']==='predecessor_run_id'
        &&$foreign[0]['REFERENCED_TABLE_SCHEMA']===$pdo->query('SELECT DATABASE()')->fetchColumn()
        &&$foreign[0]['REFERENCED_TABLE_NAME']==='automation_runs'&&$foreign[0]['REFERENCED_COLUMN_NAME']==='id'
        &&in_array($foreign[0]['UPDATE_RULE'],['NO ACTION','RESTRICT'],true)&&$foreign[0]['DELETE_RULE']==='RESTRICT';
    $checks=$pdo->query("SELECT t.CONSTRAINT_NAME,c.CHECK_CLAUSE,t.ENFORCED FROM information_schema.TABLE_CONSTRAINTS t
        JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME
        WHERE t.TABLE_SCHEMA=DATABASE() AND ((t.TABLE_NAME='automation_runs' AND t.CONSTRAINT_NAME='ck_autorun_unsent_key')
        OR (t.TABLE_NAME='westy_repair_attempts' AND t.CONSTRAINT_NAME='ck_westy_repair_attempt_key'))")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    // Preserve parentheses and operators; only MySQL's identifier quoting,
    // character-set introducers and whitespace are presentation differences.
    $checkMatches=static function(string $name,string $expected)use($checks):bool{
        $c=$checks[$name]??null;
        if($c===null||$c['ENFORCED']!=='YES')return false;
        $parts=preg_split("/('(?:''|[^'])*')/",str_replace("\\'","'",$c['CHECK_CLAUSE']),-1,PREG_SPLIT_DELIM_CAPTURE);
        foreach($parts as $n=>&$part)if($n%2===0)$part=preg_replace('/\s+|`|_(?:ascii|utf8mb4)$/','',$part);
        unset($part);
        return implode('',$parts)===$expected;
    };
    $pattern="'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'";
    $runCheck="(((attempt_key='')and(predecessor_run_idisnull))or(regexp_like(attempt_key,$pattern)and(predecessor_run_idisnotnull)))";
    $attemptCheck="((attempt_key='')orregexp_like(attempt_key,$pattern))";
    $runsOld=!isset($columns['automation_runs.attempt_key'])&&!isset($columns['automation_runs.predecessor_run_id'])
        &&($keys['automation_runs.uq_autorun']??'')==='automation_id,alert_id'
        &&!isset($keys['automation_runs.uq_autorun_unsent_predecessor'])&&!isset($checks['ck_autorun_unsent_key'])&&$foreign===[];
    $runsNew=isset($columns['automation_runs.attempt_key'],$columns['automation_runs.predecessor_run_id'])
        &&($keys['automation_runs.uq_autorun']??'')==='automation_id,alert_id,attempt_key'
        &&($keys['automation_runs.uq_autorun_unsent_predecessor']??'')==='predecessor_run_id'
        &&$foreignOk&&$checkMatches('ck_autorun_unsent_key',$runCheck);
    $attemptsOld=!isset($columns['westy_repair_attempts.attempt_key'])&&!isset($checks['ck_westy_repair_attempt_key'])
        &&($keys['westy_repair_attempts.PRIMARY']??'')==='workflow_id';
    $attemptsNew=isset($columns['westy_repair_attempts.attempt_key'])&&($keys['westy_repair_attempts.PRIMARY']??'')==='workflow_id,attempt_key'
        &&$checkMatches('ck_westy_repair_attempt_key',$attemptCheck);
    // Reject partial columns, reversed order, unexpected constraints or shape.
    $count=count($columns);
    if($runsOld&&$attemptsOld&&$count===0)return ['state'=>'original','migrations'=>[
        'portal/db/migrations/2026-11-04_westy_unsent_repair_runs.sql','portal/db/migrations/2026-11-04_westy_unsent_repair_attempts.sql']];
    if($runsNew&&$attemptsOld&&$count===2)return ['state'=>'runs_only','migrations'=>['portal/db/migrations/2026-11-04_westy_unsent_repair_attempts.sql']];
    if($runsNew&&$attemptsNew&&$count===3)return ['state'=>'complete','migrations'=>[]];
    return $hold;
}

function westy_repair_continuation_installed(PDO $pdo): bool
{
    return westy_repair_continuation_schema($pdo)['state']==='complete';
}

/** The ordinary configured reservation windows still count every original run. */
function westy_repair_successor_window(PDO $pdo,array $repair): void
{
    $a=mp_lock_row($pdo,'automations',(int)$repair['attempt']['automation_id']);
    if(!$a)throw new RuntimeException('continuation_repair_binding_changed');
    $q=$pdo->prepare('SELECT COUNT(*) FROM automation_runs WHERE automation_id=? AND created_at>=?');
    $q->execute([$a['id'],gmdate('Y-m-d 00:00:00')]);
    if((int)$a['max_per_day']>0&&(int)$q->fetchColumn()>=(int)$a['max_per_day'])throw new RuntimeException('continuation_repair_window');
    $q=$pdo->prepare('SELECT MAX(created_at) FROM automation_runs WHERE automation_id=? AND agent_id=?');
    $q->execute([$a['id'],$repair['attempt']['agent_id']]);$last=$q->fetchColumn();
    if((int)$a['cooldown_min']>0&&$last&&time()-strtotime($last.' UTC')<(int)$a['cooldown_min']*60)
        throw new RuntimeException('continuation_repair_window');
}

/** Re-prove the original bytes using its closed session, even after the workflow points to a successor.
 * The caller supplies a durable continuation archive or the currently locked original workflow.
 */
function westy_repair_predecessor_proof(PDO $pdo,array $w,array $item): array
{
    if(!$pdo->inTransaction())throw new LogicException('Repair predecessor proof requires a transaction');
    $tid=tenant_require();$sid=(int)$w['session_id'];$aid=(int)$w['agent_id'];$now=gmdate('Y-m-d H:i:s');
    $rows=tenant_query($pdo,"SELECT wr.*,ar.id AS run_id,ar.automation_id,ar.alert_id,ar.agent_id,ar.job_id,
        ar.created_at AS run_created_at,ar.attempt_key AS run_attempt_key,ar.predecessor_run_id
        FROM westy_repair_attempts wr JOIN automation_runs ar ON ar.id=wr.automation_run_id
        JOIN automations au ON au.id=ar.automation_id AND au.tenant_id=wr.tenant_id
        JOIN repair_executions ex ON ex.job_id=ar.job_id AND ex.tenant_id=wr.tenant_id AND ex.agent_id=ar.agent_id
        WHERE wr.tenant_id=? AND wr.workflow_id=? AND ar.alert_id=? AND ar.agent_id=? AND ex.session_id=? LIMIT 2 FOR UPDATE",
        [$tid,$w['id'],$w['alert_id'],$aid,$sid])->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==1)throw new RuntimeException('continuation_repair_binding_changed');
    $attempt=$rows[0];$job=(int)$attempt['job_id'];
    $execution=static fn(int $jid)=>tenant_query($pdo,"SELECT r.generation,r.tenant_id,r.agent_id,r.client_id,r.customer_id,r.job_id,r.owner_kind,r.subject_id,r.session_id,
        r.script_sha256,r.approval_fingerprint,r.created_at,r.expires_at,r.delivered_at,r.refused_at,(r.owner_token LIKE 'native:%') AS native,
        j.status,j.exit_code,j.picked_at,j.finished_at,SHA2(j.payload,256) AS payload_sha256,CHAR_LENGTH(COALESCE(j.output,'')) AS output_length,
        SHA2(COALESCE(j.output,''),256) AS result_sha256
        FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
        WHERE r.tenant_id=? AND r.session_id=? AND r.job_id=? FOR UPDATE",[$tid,$sid,$jid])->fetch(PDO::FETCH_ASSOC);
    $r=$execution($job);
    if(!$r||!in_array($attempt['state'],['failed','verified','recurrence'],true)||$attempt['attempt_key']!==$attempt['run_attempt_key']
        ||(int)$r['agent_id']!==$aid||(int)$r['client_id']!==(int)$item['client_id']||$r['customer_id']!==$w['customer_id']
        ||$r['owner_kind']!=='automation'||(int)$r['subject_id']!==(int)$attempt['automation_id']||(int)$r['native']!==0
        ||$r['finished_at']===null||$r['finished_at']>$now||$r['expires_at']>$now
        ||!hash_equals($attempt['script_sha256'],$r['script_sha256'])||!hash_equals($r['script_sha256'],$r['payload_sha256']))
        throw new RuntimeException('continuation_repair_unsent_not_proven');
    $unsent=$r['status']==='expired' && $r['picked_at']===null && $r['delivered_at']===null && $r['exit_code']===null && (int)$r['output_length']===0;
    if($unsent && ($attempt['state']!=='failed' || $attempt['verified_at']!==null))throw new RuntimeException('continuation_repair_unsent_not_proven');
    if(!$unsent && !westy_continuation_delivered($pdo,$r))throw new RuntimeException('continuation_unsettled_probe');
    if ($unsent) unset($r['result_sha256']);
    $approvals=tenant_query($pdo,"SELECT id,tenant_id,item_id,session_id,kind,subject_id,script_sha256,SHA2(script,256) AS body_sha256,
        policy_sha256,approval_fingerprint,status,job_id,created_at,expires_at,decided_by,decided_at
        FROM westy_queue_approvals WHERE tenant_id=? AND item_id=? AND session_id=? AND job_id=? LIMIT 2 FOR UPDATE",
        [$tid,$item['id'],$sid,$job])->fetchAll(PDO::FETCH_ASSOC);
    $a=$approvals[0]??null;$delivery=null;
    if ($a===null && !$unsent) {
        // A case-authorized automatic repair has no approval card. Its original delivery must
        // already name this session, generation and approved automation at the time of execution.
        $delivery=tenant_query($pdo,"SELECT d.id FROM ai_actions d JOIN repair_executions ex ON ex.tenant_id=d.tenant_id
            AND ex.agent_id=d.agent_id AND ex.client_id=d.client_id AND ex.job_id=d.job_id AND ex.generation=d.execution_generation AND ex.ai_staff_id=d.ai_staff_id
            AND ex.session_id=d.session_id AND ex.script_sha256=d.script_sha256
            JOIN automation_runs ar ON ar.id=? AND ar.job_id=ex.job_id AND ar.automation_id=ex.subject_id AND ar.agent_id=ex.agent_id AND ar.alert_id=?
            JOIN automation_run_outcomes o ON o.automation_run_id=ar.id AND o.approval_fingerprint=ex.approval_fingerprint AND o.trigger_rule_key=?
            WHERE d.tenant_id=? AND d.session_id=? AND d.job_id=? AND d.agent_id=? AND d.action='execution' AND d.phase='delivered'
            ORDER BY d.id LIMIT 1 FOR UPDATE",[$attempt['run_id'],$w['alert_id'],$item['rule_key'],$tid,$sid,$job,$aid])->fetchColumn();
        if (!$delivery) throw new RuntimeException('continuation_repair_approval_changed');
    } elseif(count($approvals)!==1 || $a['kind']!=='recipe'||$a['status']!=='consumed'||(int)$a['subject_id']!==(int)$attempt['automation_id']
        ||$a['decided_by']===null||$a['decided_at']===null||!hash_equals($r['script_sha256'],$a['script_sha256'])
        ||!hash_equals($r['script_sha256'],$a['body_sha256'])||!hash_equals((string)$r['approval_fingerprint'],$a['approval_fingerprint']))
        throw new RuntimeException('continuation_repair_approval_changed');
    if(endpoint_shell_installed($pdo)&&tenant_device_has_native_job($pdo,$aid,$job))throw new RuntimeException('continuation_repair_native_binding');
    $proof=['attempt'=>$attempt,'execution'=>$r,'approval'=>$a];
    if ($delivery!==null) $proof['delivery_action']=(int)$delivery;
    if(in_array($attempt['rollback_state']??null,['pending','dispatched'],true))throw new RuntimeException('continuation_unsettled_probe');
    if(!empty($attempt['rollback_job_id'])){
        $undo=$execution((int)$attempt['rollback_job_id']);
        if(!$undo || $undo['owner_kind']!=='rollback' || (int)$undo['subject_id']!==(int)$attempt['run_id'] || (int)$undo['native']!==0
            || (int)$undo['agent_id']!==$aid || (int)$undo['client_id']!==(int)$item['client_id'] || $undo['customer_id']!==$w['customer_id']
            || !hash_equals($undo['script_sha256'],$undo['payload_sha256'])
            || (endpoint_shell_installed($pdo) && tenant_device_has_native_job($pdo,$aid,(int)$undo['job_id'])))throw new RuntimeException('continuation_unsettled_probe');
        if ($undo['delivered_at']===null) {
            if ($undo['refused_at']===null || $undo['status']!=='expired' || $undo['picked_at']!==null || $undo['finished_at']===null
                || $undo['finished_at']>$now || $undo['expires_at']>$now || $undo['exit_code']!==null || (int)$undo['output_length']!==0)
                throw new RuntimeException('continuation_unsettled_probe');
            unset($undo['result_sha256']);
        } elseif (!westy_continuation_delivered($pdo,$undo)) throw new RuntimeException('continuation_unsettled_probe');
        $proof['rollback']=$undo;
    }
    return $proof;
}

/** Only the accepted, activated current assignee grant can select a nonempty attempt key. */
function westy_repair_successor_context(PDO $pdo,int $sid): ?array
{
    $w=westy_workflow_for_session($pdo,$sid);
    if(!$w)return null;
    $intent=westy_continuation_current($pdo,$w);
    if(!$intent||!isset($intent['history']['repair']))return null;
    if(!westy_repair_continuation_installed($pdo))throw new RuntimeException('continuation_existing_repair');
    $old=$intent['workflow'];$history=$intent['history'];
    $item=tenant_query($pdo,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(),$history['item_id']])->fetch(PDO::FETCH_ASSOC);
    $session=tenant_query($pdo,'SELECT id,tenant_id,user_id,agent_id,workflow_key,status,permission_snapshot,created_at,closed_at,
        SHA2(COALESCE(problem,\'\'),256) AS problem_sha256,SHA2(COALESCE(report,\'\'),256) AS report_sha256
        FROM westy_diag_sessions WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(),$old['session_id']])->fetch(PDO::FETCH_ASSOC);
    $queue=$item?westy_queue_get($pdo,$item['queue_id']):null;
    if(!$item||!$session||$item['status']!=='needs_human'||$item['reason']!=='needs_human'
        ||$item['finished_at']===null||$session['closed_at']===null
        ||$session['workflow_key']!==$w['id']||!hash_equals($history['item_sha256'],westy_reset_hash($item))
        ||!hash_equals(westy_reset_hash($history['session']),westy_reset_hash($session))
        ||!$queue||!hash_equals($history['queue_sha256'],westy_reset_hash($queue))
        ||$old['id']!==$w['id']||(int)$old['tenant_id']!==tenant_require()||$old['tenant_slug']!==$w['tenant_slug']
        ||$old['customer_id']!==$w['customer_id']||(int)$old['agent_id']!==(int)$w['agent_id']
        ||(int)$old['alert_id']!==(int)$w['alert_id']||(int)$old['ticket_id']!==(int)$w['ticket_id'])
        throw new RuntimeException('continuation_repair_history_changed');
    $proof=westy_repair_predecessor_proof($pdo,$old,$item);
    if(!hash_equals(westy_reset_hash($history['repair']),westy_reset_hash($proof)))throw new RuntimeException('continuation_repair_history_changed');
    return ['attempt_key'=>$intent['continuation_key'],'predecessor_run_id'=>(int)$proof['attempt']['run_id'],
        'automation_id'=>(int)$proof['attempt']['automation_id'],'workflow_id'=>$w['id'],'session_id'=>$sid];
}

/** Select one immutable attempt identity; never let a newer session read/update its predecessor. */
function westy_repair_current_attempt(PDO $pdo,array $w,bool $lock=false): ?array
{
    $key='';$columns=westy_repair_continuation_columns($pdo);
    if(in_array('westy_repair_attempts.attempt_key',$columns,true)){
        $intent=westy_continuation_current($pdo,$w);
        if($intent&&isset($intent['history']['repair']))$key=$intent['continuation_key'];
        $q=tenant_query($pdo,'SELECT * FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=? AND attempt_key=?'.($lock?' FOR UPDATE':''),
            [tenant_require(),$w['id'],$key]);
    }else $q=tenant_query($pdo,'SELECT * FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=?'.($lock?' FOR UPDATE':''),[tenant_require(),$w['id']]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
