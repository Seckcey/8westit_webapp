<?php
declare(strict_types=1);
require_once __DIR__.'/endpoint_terminal.php';
require_once __DIR__.'/westy_untrusted.php';

/** Only the signed customer service supplies authorized_task and human approval after its CSRF-bound UI. */
function endpoint_terminal_service(PDO $pdo,array $scope,array $binding,string $operation,array $input):array
{
    if(!endpoint_terminal_installed($pdo))throw new DesktopRefused('terminal_unavailable',503);
    if(!in_array($scope['role'],MP_CP_OPERATE_ROLES,true))throw new DesktopRefused('read_only',403);
    if(in_array($operation,['terminal_tasks','terminal_task_result','terminal_task_cancel'],true))
        return endpoint_terminal_recovery_service($pdo,$scope,$binding,$operation,$input);
    if($operation==='terminal_preferences')return endpoint_terminal_preferences($pdo,$scope,$binding,$input);
    $common=['run_id','conversation_id','origin_channel'];
    $keys=match($operation){
        'terminal_queue','terminal_review'=>[...$common,'request_key','device_reference','session_id','command','authorized_task','approved_fingerprint'],
        'terminal_input'=>[...$common,'action_id','request_key','chars','authorized_task','approved_fingerprint'],
        'terminal_result','terminal_cancel'=>[...$common,'action_id','request_key'],
        default=>throw new DesktopRefused('unsupported_action',400),
    };
    if(!desktop_keys($input,$keys)||!desktop_id($input['run_id'])||!desktop_id($input['conversation_id'])
        ||!in_array($input['origin_channel'],['portal','companion'],true))throw new DesktopRefused('invalid_request',400);
    if(in_array($operation,['terminal_queue','terminal_review','terminal_input'],true)){
        if(!desktop_id($input['request_key'])||!desktop_text($input['authorized_task'],12000)
            ||($input['approved_fingerprint']!==null&&(!is_string($input['approved_fingerprint'])||!preg_match('/\A[a-f0-9]{64}\z/D',$input['approved_fingerprint']))))throw new DesktopRefused('invalid_request',400);
    }
    if(in_array($operation,['terminal_queue','terminal_review'],true)){
        try{$command=endpoint_terminal_command($input['command']);}catch(InvalidArgumentException|TypeError){throw new DesktopRefused('invalid_request',400);}
        if(($input['session_id']!==null&&!desktop_id($input['session_id']))||!is_string($input['device_reference']))throw new DesktopRefused('invalid_request',400);
        if(endpoint_shell_scrub($command['command'])!==$command['command'])throw new DesktopRefused('sensitive_text',400);
        $request=$input;unset($request['approved_fingerprint']);
        $requestHash=hash('sha256',json_encode($request,JSON_THROW_ON_ERROR));
        $existing=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND client_id=? AND subject=? AND run_id=? AND request_key=?',[$binding['tenant_id'],$binding['client_id'],$scope['subject'],$input['run_id'],$input['request_key']])->fetch(PDO::FETCH_ASSOC);
        if($operation==='terminal_review'){
            if(!$existing)throw new DesktopRefused('action_unavailable');
            return endpoint_terminal_review_prepared($pdo,$scope,$binding,$input,$command,$requestHash,$existing);
        }
        if($input['approved_fingerprint']!==null)throw new DesktopRefused('prepare_requires_no_approval',400);
        if($existing){
            return desktop_transaction($pdo,static function()use($pdo,$existing,$scope,$binding,$input,$requestHash):array{
                $agent=desktop_agent($pdo,$binding['tenant_id'],(int)$existing['agent_id']);
                if((int)$agent['client_id']!==$binding['client_id'])throw new DesktopRefused('device_reassigned');
                $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? FOR UPDATE',[$binding['tenant_id'],$existing['action_id']])->fetch(PDO::FETCH_ASSOC);
                endpoint_terminal_request_owner($row,$scope,$binding,$input);
                if(!hash_equals($row['request_hash'],$requestHash))throw new DesktopRefused('request_changed');
                return endpoint_terminal_receipt(endpoint_shell_expire($pdo,$row));
            });
        }
        // Prepare is fast and cannot execute. The caller records this durable action
        // before requesting review. A lost prepare reply therefore cannot dispatch work.
        mp_co_agent($pdo,$binding+$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret']);
        $review=['decision'=>'approval','reason'=>'Policy review has not run.','phase'=>'pending','review_available'=>false,'review_sha256'=>null];
        return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input,$command,$review,$requestHash):array{
            $agent=mp_co_agent($pdo,$binding+$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret']);
            desktop_agent($pdo,$binding['tenant_id'],(int)$agent['id']);
            $values=[$binding['tenant_id'],$binding['client_id'],$agent['id']];
            if($input['session_id']!==null)$values[]=$input['session_id'];
            $sessions=tenant_query($pdo,"SELECT * FROM desktop_interactive_sessions WHERE tenant_id=? AND client_id=? AND agent_id=?
                AND state IN ('paired','stopped','active') AND expires_at>UTC_TIMESTAMP()".($input['session_id']===null?'':' AND session_id=?').' FOR UPDATE',$values)->fetchAll(PDO::FETCH_ASSOC);
            $sessions=array_values(array_filter($sessions,static fn(array $s):bool=>desktop_actor_matches(json_decode($s['actor_scope_json'],true),$scope)));
            if(count($sessions)!==1)throw new DesktopRefused(count($sessions)>1?'companion_ambiguous':'companion_offline');
            $session=$sessions[0];desktop_authority($pdo,$session,false,false);
            // The pairing belongs to this authenticated actor. A separate command
            // run need not inherit the current desktop task's conversation; its
            // own immutable run/origin binding is persisted below.
            $presence=endpoint_terminal_presence($binding['tenant_id'],(int)$agent['id'],$command['execution_context']==='system'?null:$session['session_id']);
            $seconds=endpoint_terminal_presence_seconds($binding['tenant_id'],(int)$agent['id'],$presence);
            if(!tenant_query($pdo,"SELECT session_id FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=? AND session_id=? AND policy_version=2 AND last_seen_at>UTC_TIMESTAMP()-INTERVAL {$seconds} SECOND FOR UPDATE",[$binding['tenant_id'],$agent['id'],$presence])->fetchColumn())throw new DesktopRefused('terminal_offline');
            if($command['tty']&&endpoint_terminal_tty_observed($pdo,(int)$agent['id'],$presence)===null)throw new DesktopRefused('terminal_tty_unsupported',409);
            $policy=westy_policy_read($pdo,true);
            $actor=['tenant_id'=>$binding['tenant_id'],'client_id'=>$binding['client_id'],'subject'=>$scope['subject'],'origin_channel'=>$input['origin_channel']];
            if($policy===null||!endpoint_terminal_allowed($policy['capabilities'],endpoint_terminal_personal($pdo,$actor),$command['execution_context']))throw new DesktopRefused('tool_restriction',403);
            endpoint_shell_desktop_idle($pdo,$session);
            repair_execution_assert_idle($pdo,(int)$agent['id'],false,null,null,$session);
            $row=['action_id'=>bin2hex(random_bytes(16)),'tenant_id'=>$binding['tenant_id'],'client_id'=>$binding['client_id'],'agent_id'=>(int)$agent['id'],
                'session_id'=>$session['session_id'],'subject'=>$scope['subject'],'actor_scope_json'=>$session['actor_scope_json'],
                'conversation_id'=>$input['conversation_id'],'run_id'=>$input['run_id'],'origin_channel'=>$input['origin_channel'],
                'request_key'=>$input['request_key'],'request_hash'=>$requestHash,'script_sha256'=>hash('sha256',$command['command']),
                'mode'=>'script','effect'=>$command['effect'],'state'=>'queued','approval_fingerprint'=>null,
                'job_id'=>null,'execution_generation'=>null,'staff_session_id'=>null,'staff_user_id'=>null,
                'created_at'=>gmdate('Y-m-d H:i:s'),'expires_at'=>gmdate('Y-m-d H:i:s',min(time()+900,strtotime($session['expires_at'].' UTC')))];
            $row=endpoint_terminal_insert($pdo,$row,$command,$review,'customer');
            endpoint_terminal_authority($pdo,$row);
            return endpoint_terminal_receipt($row);
        });
    }
    if(in_array($operation,['terminal_result','terminal_cancel'],true)){
        if(($input['action_id']===null)===($input['request_key']===null)
            ||($input['action_id']!==null&&!desktop_id($input['action_id']))
            ||($input['request_key']!==null&&!desktop_id($input['request_key'])))throw new DesktopRefused('invalid_request',400);
        if($input['action_id']===null){
            $found=tenant_query($pdo,'SELECT action_id FROM endpoint_shell_actions WHERE tenant_id=? AND client_id=? AND subject=? AND run_id=? AND request_key=?',
                [$binding['tenant_id'],$binding['client_id'],$scope['subject'],$input['run_id'],$input['request_key']])->fetchColumn();
            if($found===false)throw new DesktopRefused('action_unavailable');
            $input['action_id']=$found;
        }
    }
    if(!desktop_id($input['action_id']))throw new DesktopRefused('invalid_request',400);
    // Input risk review occurs outside locks, but exact ownership and all policy are rechecked inside.
    $review=null;$inputHash=null;
    if($operation==='terminal_input'){
        if(!is_string($input['chars'])||strlen($input['chars'])>16384||endpoint_shell_scrub($input['chars'])!==$input['chars'])throw new DesktopRefused('invalid_request',400);
        $prior=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=?',[$binding['tenant_id'],$input['action_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$prior)throw new DesktopRefused('action_unavailable');
        endpoint_terminal_request_owner($prior,$scope,$binding,$input);
        // S0b: refuse SYSTEM input before paying for a review; the locked recheck below still applies.
        if(endpoint_terminal_metadata($prior)['execution_context']!=='user')throw new DesktopRefused('terminal_system_input_refused',403);
        $priorProgress=$prior['terminal_progress_json']===null?[]:json_decode($prior['terminal_progress_json'],true);
        $review=endpoint_terminal_review($input['authorized_task'],['tool'=>'write_stdin','action_fingerprint'=>endpoint_terminal_metadata($prior)['fingerprint'],'chars'=>$input['chars']],
            ['stdout'=>mb_strcut($priorProgress['stdout']??'',-(WESTY_UNTRUSTED_FIELD_BYTES-100),null,'UTF-8'),'stderr'=>mb_strcut($priorProgress['stderr']??'',-2000,null,'UTF-8')],null,false,true);
        $request=$input;unset($request['approved_fingerprint']);$inputHash=hash('sha256',json_encode($request,JSON_THROW_ON_ERROR));
    }
    return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input,$operation,$review,$inputHash):array{
        $probe=tenant_query($pdo,'SELECT agent_id FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=?',[$binding['tenant_id'],$input['action_id']])->fetchColumn();
        if($probe===false)throw new DesktopRefused('action_unavailable');
        $agent=desktop_agent($pdo,$binding['tenant_id'],(int)$probe);
        if((int)$agent['client_id']!==$binding['client_id'])throw new DesktopRefused('device_reassigned');
        $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? FOR UPDATE',[$binding['tenant_id'],$input['action_id']])->fetch(PDO::FETCH_ASSOC);
        endpoint_terminal_request_owner($row,$scope,$binding,$input);
        $row=endpoint_shell_expire($pdo,$row);
        if($operation==='terminal_cancel'&&in_array($row['state'],['queued','claimed','running'],true))$row=endpoint_shell_terminate($pdo,$row,$row['state']==='running'?'unknown':'cancelled','terminal_portal_stop');
        if($operation!=='terminal_input')return endpoint_terminal_receipt($row);
        endpoint_terminal_authority($pdo,$row,true);
        if($row['state']!=='running')throw new DesktopRefused('terminal_not_running');
        if($review['decision']==='refuse')return ['contract'=>ENDPOINT_TERMINAL_CONTRACT,'state'=>'refused','reason'=>$review['reason'],'retry_allowed'=>false];
        $approved=$input['approved_fingerprint']!==null&&hash_equals($inputHash,$input['approved_fingerprint']);
        if($input['approved_fingerprint']!==null&&!$approved)throw new DesktopRefused('approval_changed');
        // S0b: input to a running process is model-written bytes with no server identity. It always
        // needs the customer's exact approval, and a SYSTEM process never takes input from this path.
        if(endpoint_terminal_metadata($row)['execution_context']!=='user')throw new DesktopRefused('terminal_system_input_refused',403);
        if((endpoint_terminal_requires_approval($pdo,$row,null,true)||endpoint_terminal_requires_approval($pdo,$row,$review,true))&&!$approved)return ['contract'=>ENDPOINT_TERMINAL_CONTRACT,'state'=>'awaiting_approval','approval_fingerprint'=>$inputHash,'chars'=>$input['chars'],'reason'=>$review['reason'],'retry_allowed'=>false];
        $old=$row['terminal_control_json']===null?null:json_decode($row['terminal_control_json'],true,16,JSON_THROW_ON_ERROR);
        if($old!==null&&$old['write_id']===$input['request_key']){
            if(!hash_equals($old['request_hash'],$inputHash))throw new DesktopRefused('request_changed');
            return ['contract'=>ENDPOINT_TERMINAL_CONTRACT,'state'=>'input_queued','input_sequence'=>$old['sequence'],'retry_allowed'=>false];
        }
        $progress=$row['terminal_progress_json']===null?null:json_decode($row['terminal_progress_json'],true,16,JSON_THROW_ON_ERROR);
        if(($progress['sequence']??0)<1)throw new DesktopRefused('terminal_starting');
        if($old!==null&&($progress['input_sequence']??0)!==$old['sequence'])throw new DesktopRefused('terminal_input_pending');
        $sequence=($old['sequence']??0)+1;if($sequence>120)throw new DesktopRefused('step_limit');
        $control=['sequence'=>$sequence,'write_id'=>$input['request_key'],'chars'=>$input['chars'],'released'=>true,'request_hash'=>$inputHash,'review'=>$review];
        tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_control_json=? WHERE tenant_id=? AND action_id=?',[json_encode($control,JSON_THROW_ON_ERROR),$row['tenant_id'],$row['action_id']]);
        endpoint_shell_event($pdo,$row,'terminal_input_queued',['sequence'=>$sequence,'input_sha256'=>hash('sha256',$input['chars']),'approved'=>$approved]);
        return ['contract'=>ENDPOINT_TERMINAL_CONTRACT,'state'=>'input_queued','input_sequence'=>$sequence,'retry_allowed'=>false];
    });
}
/** Review begins only after the origin has a durable action to cancel. A slow
 * provider can never resurrect cancellation, expiration, or a previously claimed action. */
function endpoint_terminal_review_prepared(PDO $pdo,array $scope,array $binding,array $input,array $command,string $requestHash,array $existing,?callable $reviewer=null):array
{
    $prepared=desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input,$requestHash,$existing):array{
        $agent=desktop_agent($pdo,$binding['tenant_id'],(int)$existing['agent_id']);
        if((int)$agent['client_id']!==$binding['client_id'])throw new DesktopRefused('device_reassigned');
        $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? FOR UPDATE',[$binding['tenant_id'],$existing['action_id']])->fetch(PDO::FETCH_ASSOC);
        endpoint_terminal_request_owner($row,$scope,$binding,$input);
        if(!hash_equals($row['request_hash'],$requestHash))throw new DesktopRefused('request_changed');
        $row=endpoint_shell_expire($pdo,$row);$meta=endpoint_terminal_metadata($row);$phase=$meta['review']['phase']??'ready';
        if($row['state']!=='queued')return ['row'=>$row];
        endpoint_terminal_authority($pdo,$row);
        if($phase==='approval'){
            if($input['approved_fingerprint']===null)return ['row'=>$row];
            if(!hash_equals($requestHash,$input['approved_fingerprint']))throw new DesktopRefused('approval_changed');
            return ['row'=>$row,'review'=>$meta['review'],'approved'=>true];
        }
        if($phase!=='pending')return ['row'=>$row];
        if($input['approved_fingerprint']!==null)throw new DesktopRefused('approval_not_prepared');
        $meta['review']['phase']='reviewing';$row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
        tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_json=? WHERE tenant_id=? AND action_id=?',[$row['terminal_json'],$row['tenant_id'],$row['action_id']]);
        return ['row'=>$row,'review_now'=>true,'approved'=>false];
    });
    if(!isset($prepared['review_now'])&&!isset($prepared['review']))return endpoint_terminal_receipt($prepared['row']);
    $review=$prepared['review']??endpoint_terminal_review($input['authorized_task'],$command,
        ['prior_unknown_tasks'=>endpoint_terminal_recovery_evidence($pdo,(int)$prepared['row']['agent_id'])],$reviewer,false,true);
    return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input,$command,$requestHash,$prepared,$review):array{
        $agent=desktop_agent($pdo,$binding['tenant_id'],(int)$prepared['row']['agent_id']);
        if((int)$agent['client_id']!==$binding['client_id'])throw new DesktopRefused('device_reassigned');
        $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? FOR UPDATE',[$binding['tenant_id'],$prepared['row']['action_id']])->fetch(PDO::FETCH_ASSOC);
        endpoint_terminal_request_owner($row,$scope,$binding,$input);$row=endpoint_shell_expire($pdo,$row);
        if($row['state']!=='queued')return endpoint_terminal_receipt($row);
        $meta=endpoint_terminal_metadata($row);
        if(($meta['review']['phase']??'ready')!==($prepared['approved']?'approval':'reviewing'))return endpoint_terminal_receipt($row);
        endpoint_terminal_authority($pdo,$row);
        if($review['decision']==='refuse'){
            $meta['review']=$review+['phase'=>'refused'];$row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
            tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_json=? WHERE tenant_id=? AND action_id=?',[$row['terminal_json'],$row['tenant_id'],$row['action_id']]);
            return endpoint_terminal_receipt(endpoint_shell_terminate($pdo,$row,'refused','terminal_review_refused'));
        }
        $meta['review']=$review;$meta['review']['phase']='ready';$row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
        if(endpoint_terminal_requires_approval($pdo,$row)&&!$prepared['approved']){
            $meta['review']['phase']='approval';$row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
            tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_json=? WHERE tenant_id=? AND action_id=?',[$row['terminal_json'],$row['tenant_id'],$row['action_id']]);
            return endpoint_terminal_receipt($row);
        }
        $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
        $renewable=($meta['lease_version']??null)===1;
        if(!endpoint_terminal_runtime_fits($session,$command['timeout_seconds'],time(),$renewable))
            return endpoint_terminal_receipt(endpoint_terminal_connection_refusal($pdo,$row));
        $expiry=$renewable?min(time()+300,strtotime($session['expires_at'].' UTC')):time()+$command['timeout_seconds'];
        $payload=endpoint_terminal_payload($command,$row['action_id'],$row['run_id'],$row['session_id'],$expiry,$renewable);
        $meta['fingerprint']=endpoint_terminal_fingerprint($payload);
        desktop_transient_forget($row['payload_id']);
        $row['payload_id']=desktop_transient_put(['contract'=>ENDPOINT_TERMINAL_CONTRACT,'payload_json'=>$payload,'fingerprint'=>$meta['fingerprint']]);
        $row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);$row['expires_at']=gmdate('Y-m-d H:i:s',$expiry);
        $row['approval_fingerprint']=$prepared['approved']?$meta['fingerprint']:null;
        tenant_query($pdo,'UPDATE endpoint_shell_actions SET payload_id=?,terminal_json=?,expires_at=?,approval_fingerprint=? WHERE tenant_id=? AND action_id=?',
            [$row['payload_id'],$row['terminal_json'],$row['expires_at'],$row['approval_fingerprint'],$row['tenant_id'],$row['action_id']]);
        endpoint_shell_event($pdo,$row,'terminal_reviewed',['decision'=>$review['decision'],'approved'=>$prepared['approved'],'fingerprint'=>$meta['fingerprint']]);
        return endpoint_terminal_receipt($row);
    });
}

function endpoint_terminal_request_owner(array $row,array $scope,array $binding,array $input):void
{
    if((int)$row['tenant_id']!==$binding['tenant_id']||(int)$row['client_id']!==$binding['client_id']||$row['subject']!==$scope['subject']
        ||!desktop_actor_matches(json_decode($row['actor_scope_json'],true),$scope)||$row['run_id']!==$input['run_id']
        ||$row['conversation_id']!==$input['conversation_id']||$row['origin_channel']!==$input['origin_channel']||$row['terminal_json']===null)
        throw new DesktopRefused('actor_unavailable',403);
}
function endpoint_terminal_preferences(PDO $pdo,array $scope,array $binding,array $input):array
{
    if(!desktop_keys($input,[])&&!desktop_keys($input,['revision','restrictions'])
        &&!desktop_keys($input,['revision','restrictions','execution_guard'])
        &&!desktop_keys($input,['revision','restrictions','execution_guard','yolo']))throw new DesktopRefused('invalid_request',400);
    if(array_key_exists('yolo',$input)&&!is_bool($input['yolo']))throw new DesktopRefused('invalid_request',400);
    return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input):array{
        $current=mp_cp_binding($pdo,mp_cp_config(cfg('customer_portal',[])),desktop_scope($scope),true);
        if($current['tenant_id']!==$binding['tenant_id']||$current['client_id']!==$binding['client_id'])throw new DesktopRefused('actor_unavailable');
        tenant_bind($binding['tenant_id']);
        $row=tenant_query($pdo,'SELECT tool_revision,tool_restrictions_json FROM endpoint_shell_preferences WHERE tenant_id=? AND client_id=? AND subject=? FOR UPDATE',[$binding['tenant_id'],$binding['client_id'],$scope['subject']])->fetch(PDO::FETCH_ASSOC);
        $revision=$row?(int)$row['tool_revision']:0;
        $saved=endpoint_execution_preferences_decode($row?$row['tool_restrictions_json']:null);
        $restrictions=$saved['restrictions'];$guard=$saved['execution_guard'];$yolo=$saved['yolo'];
        if($input!==[]){
            if(!is_int($input['revision'])||$input['revision']!==$revision)throw new DesktopRefused('preferences_changed');
            try{$restrictions=endpoint_terminal_restrictions($input['restrictions']);}catch(InvalidArgumentException){throw new DesktopRefused('invalid_request',400);}
            // Older clients cannot erase an explicit Deny or change the saved YOLO choice.
            if(array_key_exists('execution_guard',$input)){
                if(!in_array($input['execution_guard'],['allow','deny'],true))throw new DesktopRefused('invalid_request',400);
                $guard=$input['execution_guard'];
            }
            if(array_key_exists('yolo',$input)){
                $yolo=$input['yolo'];
            }
            $revision++;
            tenant_query($pdo,'INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,automatic_diagnostics,tool_revision,tool_restrictions_json,updated_at) VALUES(?,?,?,1,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE tool_revision=VALUES(tool_revision),tool_restrictions_json=VALUES(tool_restrictions_json),updated_at=UTC_TIMESTAMP()',[$binding['tenant_id'],$binding['client_id'],$scope['subject'],$revision,json_encode($restrictions+['execution_guard'=>$guard,'yolo'=>$yolo],JSON_THROW_ON_ERROR)]);
            mp_cp_audit($pdo,$binding,'tool_restrictions','revision='.$revision);
        }
        return ['revision'=>$revision,'restrictions'=>$restrictions,'execution_guard'=>$guard,'yolo'=>$yolo,'general_commands_available'=>$restrictions['commands']&&$restrictions['files']&&$restrictions['repairs']];
    });
}
