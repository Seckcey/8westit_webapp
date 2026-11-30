<?php
/** S3 identity and accounting. These helpers only restrict existing execution authority. */
declare(strict_types=1);
// A caller may already hold the stop fence (westy_sponsor.php requires it); never load a second copy.
if(!function_exists('westy_stop_lock'))require_once __DIR__.'/westy_stop.php';

const AI_STAFF_CAP_DEFAULTS = ['case_micro_usd'=>1000000,'client_month_micro_usd'=>20000000,
    'tenant_day_micro_usd'=>10000000,'device_day_actions'=>3,'client_day_actions'=>10,'tenant_day_actions'=>30];
const AI_STAFF_DIAGNOSE_ONLY_CAP_DEFAULTS = ['diagnose_only_device_rule_day'=>1,
    'diagnose_only_client_day'=>5,'diagnose_only_tenant_day'=>15];

/** These count cases, independently of the stored spend and action limits. */
function ai_staff_diagnose_only_caps():array
{
    $config=cfg('ai_staff',null);
    $overrides=is_array($config) && is_array($config['caps']??null)?$config['caps']:[];
    $caps=AI_STAFF_DIAGNOSE_ONLY_CAP_DEFAULTS;
    foreach($caps as $key=>$default){
        $value=$overrides[$key]??null;
        if(is_int($value) && $value>=0 && $value<=1000)$caps[$key]=$value;
    }
    return $caps;
}

final class AiStaffRefused extends RuntimeException {}

/** Nested legacy authority checks run before the final staff locks at mint/claim. */
final class AiStaffLockOrder
{
    public static ?WeakMap $depth=null;
}
function ai_staff_defer_role_lock(PDO $pdo,callable $fn):mixed
{
    AiStaffLockOrder::$depth??=new WeakMap();$depth=AiStaffLockOrder::$depth[$pdo]??0;
    AiStaffLockOrder::$depth[$pdo]=$depth+1;
    try{return $fn();}finally{AiStaffLockOrder::$depth[$pdo]=$depth;}
}
/** Delivery checks share the member row: they never queue behind each other and cannot deadlock on it,
 * while a Stop (which takes the row exclusively and holds nothing else first) waits for them to finish.
 * Every later check then reads the committed Stop, not a repeatable-read snapshot from before it. */
function ai_staff_share_lock(PDO $pdo):string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR SHARE':'';
}

function ai_staff_job_scope(PDO $pdo,?int $sid,callable $fn):mixed
{
    if($sid===null||!ai_staff_installed($pdo))return $fn();
    $session=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$sid])->fetch(PDO::FETCH_ASSOC);
    if(!$session)throw new AiStaffRefused('ai_actor_session');
    return ai_staff_session_scope($pdo,$session,$fn);
}

/** Legacy unattended driver start, before its session exists. Never called by a person's POST. */
function ai_staff_driver_start_scope(PDO $pdo,int $uid,int $agent,callable $fn):mixed
{
    if(!ai_staff_installed($pdo))return $fn();
    if(!ai_staff_intake_allowed($pdo))throw new AiStaffRefused('role_stopped');
    $actor=ai_staff_member($pdo,'l1_tech');
    if(!$actor)throw new AiStaffRefused('role_stopped');
    $actor['case_owner_user_id']=$uid;$actor['agent_id']=$agent;
    return ai_staff_scope($pdo,$actor,$fn);
}

function ai_staff_reservation_fence(PDO $pdo,?int $sid):void
{
    if($sid===null||!ai_staff_installed($pdo))return;
    // The outer reservation owns the final check, after its remaining case bindings.
    if((AiStaffLockOrder::$depth[$pdo]??0)>1)return;
    $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$sid])->fetch(PDO::FETCH_ASSOC);
    if(!$s)throw new AiStaffRefused('ai_actor_session');
    $actor=ai_staff_actor_for_session($pdo,$s,true);
    if($actor&&($actor['status']!=='active'||(int)($s['ai_staff_id']??0)!==(int)$actor['id']))throw new AiStaffRefused('role_stopped');
}

function ai_staff_installed(PDO $pdo):bool
{
    static $cache=null;
    $cache??=new WeakMap();
    if(isset($cache[$pdo]))return $cache[$pdo];
    try{
        tenant_query($pdo,'SELECT 1 FROM ai_staff_members WHERE tenant_id=? LIMIT 0',[tenant_require()]);
        return $cache[$pdo]=true;
    }catch(PDOException $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        if(westy_stop_missing_table($pdo,$e))return $cache[$pdo]=false;
        throw $e;
    }
}

function ai_staff_enabled(PDO $pdo):bool
{
    if(!ai_staff_installed($pdo))return false;
    $config=cfg('ai_staff',null);
    if($config!==null&&!is_array($config))throw new AiStaffRefused('ai_spend_unavailable');
    return ($config['enabled']??null)!==false;
}

function ai_staff_roles(?PDO $pdo=null):array
{
    $roles=['dispatcher'=>'Dispatcher','l1_tech'=>'L1 Technician','scribe'=>'Scribe',
        'billing_clerk'=>'Billing Clerk','supervisor'=>'Supervisor','patch_planner'=>'Update Planner'];
    // Roster setup can still run against the previous six-value ENUM during deployment.
    if($pdo!==null){
        try{tenant_query($pdo,'SELECT 1 FROM westy_runbooks WHERE tenant_id=? LIMIT 0',[tenant_require()]);}
        catch(PDOException $e){
            if(westy_stop_retryable_database_error($e))throw $e;
            if(westy_stop_missing_table($pdo,$e))return $roles;
            throw $e;
        }
    }
    return $roles+['reviewer'=>'Runbook Reviewer'];
}

function ai_staff_member(PDO $pdo,string $role,bool $lock=false):?array
{
    if(!array_key_exists($role,ai_staff_roles()))throw new InvalidArgumentException('Unknown AI staff role');
    if($lock&&!$pdo->inTransaction())throw new LogicException('AI staff locking read requires a transaction');
    return tenant_query($pdo,'SELECT * FROM ai_staff_members WHERE tenant_id=? AND role_key=?'.($lock?ai_staff_share_lock($pdo):''),
        [tenant_require(),$role])->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Strict attendance is resolved before the member lock (which is always acquired last). */
function ai_staff_actor_for_session(PDO $pdo,array $session,bool $lock=false):?array
{
    // Before the migration this is a no-op for every caller, exactly as S1 behaved.
    if(!ai_staff_installed($pdo))return null;
    if((int)($session['tenant_id']??0)!==tenant_require())throw new AiStaffRefused('ai_actor_tenant');
    require_once __DIR__.'/westy_autonomy.php';
    if(!westy_autonomy_unattended($pdo,(int)$session['id'],true))return null;
    // Lock order everywhere: the sponsor, then the member, then the caps.
    if($lock)ai_staff_sponsor_now($pdo);
    $member=ai_staff_member($pdo,'l1_tech',$lock);
    if(!$member)throw new AiStaffRefused('role_stopped');
    return $member+['case_owner_user_id'=>(int)$session['user_id'],'session_id'=>(int)$session['id'],
        'agent_id'=>(int)$session['agent_id']];
}

/** One case is one alert workflow, however many sessions continue it. A continuation binds its new
 * session to the same workflow id, so every session of the case shares one per-case cap. */
function ai_staff_case_key(array $session):string
{
    $key=$session['workflow_key']??null;
    return is_string($key)&&$key!==''?$key:'session:'.(int)$session['id'];
}

/** Who is responsible right now: the active sponsor, or nobody (null). It is read again for every row
 * that is written, so a row never names a sponsor who has withdrawn. The case owner is a different
 * fact and is stored in its own column.
 * Inside a transaction this locks the sponsor row and nothing else (FOR UPDATE OF s). It must never
 * lock a users row: a delivery locks the case owner's users row first and the sponsor row second, so
 * a reader that took them the other way round (as a plain FOR UPDATE on this join does) could
 * deadlock with it. The users row is only read here, to tell whether that person is still an active
 * administrator; the authority checks that depend on it lock it themselves, in their own order. */
function ai_staff_sponsor_now(PDO $pdo):?int
{
    try{return ai_staff_read_sponsor($pdo);}
    catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return null;}
}

/** A null result proves absence. An unreadable row cannot justify a permanent case note. */
function ai_staff_read_sponsor(PDO $pdo):?int
{
    $lock=$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE OF s':'';
    $id=tenant_query($pdo,"SELECT s.user_id FROM westy_tenant_sponsors s
        JOIN users u ON u.id=s.user_id AND u.tenant_id=s.tenant_id
        WHERE s.tenant_id=? AND s.revoked_at IS NULL AND s.accepted_at IS NOT NULL
        AND u.is_active=1 AND u.role='admin'".$lock,[tenant_require()])->fetchColumn();
    return $id===false||$id===null?null:(int)$id;
}

function ai_staff_current():?array
{
    $stack=$GLOBALS['ai_staff_actor_stack']??[];
    return $stack?end($stack)['actor']:null;
}

function ai_staff_scope(PDO $pdo,array $actor,callable $fn):mixed
{
    if((int)($actor['tenant_id']??0)!==tenant_require()||(int)($actor['id']??0)<1
        ||!isset(ai_staff_roles()[$actor['role_key']??'']))throw new AiStaffRefused('ai_actor_tenant');
    if(!ai_staff_installed($pdo))return $fn();
    $GLOBALS['ai_staff_actor_stack'][]=['pdo'=>$pdo,'actor'=>$actor];
    try{return $fn();}
    finally{array_pop($GLOBALS['ai_staff_actor_stack']);}
}

/** All writers use the same tenant check. A platform-level audit remains unstamped. */
function ai_staff_stamp(PDO $pdo,?int $tenant):?int
{
    $actor=ai_staff_current();
    if(!$actor||$tenant===null)return null;
    $stack=$GLOBALS['ai_staff_actor_stack'];$frame=end($stack);
    if($frame['pdo']!==$pdo||(int)$actor['tenant_id']!==$tenant||$tenant!==tenant_require())throw new AiStaffRefused('ai_actor_tenant');
    return (int)$actor['id'];
}

/** Fixed INSERT grammar only. The identity is part of the original INSERT, never a later repair.
 * Limit, on purpose: one row, a plain column list, and VALUES made of placeholders and literals. A
 * function call or anything else with a bracket in VALUES (NOW(), COALESCE(?,?)), a second row, or an
 * ON DUPLICATE KEY clause is refused with a LogicException for every caller, AI scope or not, so a
 * writer that outgrows this grammar fails on its first run instead of losing its stamp. */
function ai_staff_insert(PDO $pdo,string $sql,array $params,?int $tenant=null):PDOStatement
{
    if(!preg_match('/\A\s*INSERT INTO (westy_alert_workflows|westy_diag_sessions|repair_executions|westy_repair_attempts|automation_runs|endpoint_shell_actions)\s*\(([^)]+)\)\s*VALUES\s*\(([^)]+)\)\s*\z/is',$sql,$m))
        throw new LogicException('AI stamp requires a reviewed single-row INSERT');
    $columns=array_map('trim',explode(',',$m[2]));$values=array_map('trim',explode(',',$m[3]));$bindings=[];$position=0;
    foreach($columns as $n=>$column){
        $value=$values[$n]??'';
        if($value==='?')$bindings[$column]=$params[$position++]??null;
        elseif(str_starts_with($value,':'))$bindings[$column]=$params[substr($value,1)]??null;
    }
    // Outside an AI scope this is the caller's own INSERT, exactly as it was before S3.
    $id=null;
    if(ai_staff_current()!==null){
        $tenant??=tenant_require();
        if($tenant!==tenant_require()||(array_key_exists('tenant_id',$bindings)&&(int)$bindings['tenant_id']!==$tenant))throw new AiStaffRefused('ai_actor_tenant');
        $id=ai_staff_stamp($pdo,$tenant);
    }
    if($id!==null){
        if(ai_staff_current()['role_key']!=='l1_tech')throw new AiStaffRefused('ai_actor_role');
        $named=!array_is_list($params);
        $sql='INSERT INTO '.$m[1].' ('.$m[2].',ai_staff_id) VALUES ('.$m[3].','.($named?':ai_staff_id':'?').')';
        if($named)$params['ai_staff_id']=$id;else $params[]=$id;
    }
    if(tenant_sql_scoped_tables($sql))return tenant_query($pdo,$sql,$params);
    $q=$pdo->prepare($sql);$q->execute($params);return $q;
}

function ai_staff_audit_columns(PDO $pdo):bool
{
    static $cache=null;$cache??=new WeakMap();
    if(isset($cache[$pdo]))return $cache[$pdo];
    try{$pdo->query('SELECT actor_type,ai_staff_id,on_behalf_of_user_id,case_owner_user_id FROM audit_log LIMIT 0');return $cache[$pdo]=true;}
    catch(PDOException $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        if(($e->errorInfo[1]??null)===1054||westy_stop_missing_table($pdo,$e)
            ||($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&str_contains($e->getMessage(),'no such column')))return false;
        throw $e;
    }
}

/** Entry to an unattended driver. Adoption is one-way and never changes a non-null identity. */
function ai_staff_session_scope(PDO $pdo,array $session,callable $fn):mixed
{
    $actor=ai_staff_actor_for_session($pdo,$session);
    if(!$actor)return $fn();
    if(isset($session['ai_staff_id'])&&(int)$session['ai_staff_id']!==(int)$actor['id'])throw new AiStaffRefused('ai_actor_changed');
    tenant_query($pdo,'UPDATE westy_diag_sessions SET ai_staff_id=? WHERE tenant_id=? AND id=? AND ai_staff_id IS NULL',
        [$actor['id'],tenant_require(),$session['id']]);
    return ai_staff_scope($pdo,$actor,$fn);
}

function ai_staff_caps(PDO $pdo,bool $lock=false):array
{
    if($lock&&!$pdo->inTransaction())throw new LogicException('AI caps locking read requires a transaction');
    $row=tenant_query($pdo,'SELECT * FROM ai_staff_caps WHERE tenant_id=?'.($lock?westy_stop_lock($pdo):''),[tenant_require()])->fetch(PDO::FETCH_ASSOC);
    $config=cfg('ai_staff',null);
    if(!$row||($config!==null&&!is_array($config)))throw new AiStaffRefused('ai_spend_unavailable');
    $overrides=$config['caps']??[];
    if(!is_array($overrides)||array_diff_key($overrides,AI_STAFF_CAP_DEFAULTS+AI_STAFF_DIAGNOSE_ONLY_CAP_DEFAULTS+['settings_tenant_day'=>20,'settings_client_day'=>3]))throw new AiStaffRefused('ai_spend_unavailable');
    $caps=[];
    foreach(AI_STAFF_CAP_DEFAULTS as $key=>$default){
        $value=$row[$key]??null;
        if(!(is_int($value)||is_string($value)&&ctype_digit($value))||(float)$value<0||(float)$value>1000000000)
            throw new AiStaffRefused('ai_spend_unavailable');
        $caps[$key]=(int)$value;
        if(array_key_exists($key,$overrides)){
            if(!is_int($overrides[$key])||$overrides[$key]<0||$overrides[$key]>1000000000)throw new AiStaffRefused('ai_spend_unavailable');
            $caps[$key]=min($caps[$key],$overrides[$key]);
        }
    }
    return $caps;
}

/** Three sums, one per cap, each over its own index (case, client month, tenant day). No row leaves
 * the database. Inside a transaction they are locking reads: a plain read would answer from the
 * snapshot the transaction took when it began and miss a reservation committed since then. */
function ai_staff_spend_totals(PDO $pdo,string $caseKey,?int $client,bool $mspReview=false):array
{
    $day=gmdate('Y-m-d').' 00:00:00';$month=gmdate('Y-m-01').' 00:00:00';
    $case=tenant_query($pdo,'SELECT COALESCE(SUM(COALESCE(cost_micro_usd,reserve_micro_usd)),0) FROM ai_spend_ledger
        WHERE tenant_id=? AND case_key=?'.($pdo->inTransaction()?ai_staff_share_lock($pdo):''),[tenant_require(),$caseKey])->fetchColumn();
    // A computer with no client is its own group: NULL is matched as NULL, never as "any client".
    $clientMonth=0;
    if(!$mspReview){
        $group=$client===null?'client_id IS NULL AND session_id IS NOT NULL':'client_id=?';
        $params=$client===null?[tenant_require(),$month]:[tenant_require(),$client,$month];
        $clientMonth=(int)tenant_query($pdo,'SELECT COALESCE(SUM(COALESCE(cost_micro_usd,reserve_micro_usd)),0) FROM ai_spend_ledger
            WHERE tenant_id=? AND '.$group.' AND created_at>=?'.($pdo->inTransaction()?ai_staff_share_lock($pdo):''),$params)->fetchColumn();
    }
    $tenantDay=tenant_query($pdo,'SELECT COALESCE(SUM(COALESCE(cost_micro_usd,reserve_micro_usd)),0) FROM ai_spend_ledger
        WHERE tenant_id=? AND created_at>=?'.($pdo->inTransaction()?ai_staff_share_lock($pdo):''),[tenant_require(),$day])->fetchColumn();
    return ['case_micro_usd'=>(int)$case,'client_month_micro_usd'=>$clientMonth,'tenant_day_micro_usd'=>(int)$tenantDay];
}

function ai_staff_spend_check(array $caps,array $totals,int $reserve=0,bool $mspReview=false):void
{
    foreach(['case_micro_usd'=>'ai_cap_case','client_month_micro_usd'=>'ai_cap_client','tenant_day_micro_usd'=>'ai_cap_tenant'] as $key=>$reason){
        if($mspReview && $key==='client_month_micro_usd')continue;
        if($totals[$key]+$reserve>$caps[$key])throw new AiStaffRefused($reason);
    }
}

/** Prices the complete serialized input conservatively (bytes, not estimated tokens). */
function ai_staff_reserve_amount(array $selection,string $system,string $user,array $schema,int $output):array
{
    require_once __DIR__.'/tenant_ai/tenant_ai_contract.php';
    $input=strlen($system)+strlen($user)+strlen(json_encode($schema,JSON_THROW_ON_ERROR))+1024;
    if(array_key_exists('_tenant_ai_model_info',$selection)){
        // A version 2 selection brings its own limits and rates in the signed answer. Only a subscription has
        // no per-token charge and holds 0. An API key is billed per token, so it needs a signed input and
        // output rate above zero: with no rates (the shared hold would fall back to the highest reviewed
        // rates, which a dearer model exceeds while its real cost stays unknown) or a zero rate there is no
        // honest worst case, and unattended work does not call the model.
        $auth=$selection['_tenant_ai_auth']??null;$info=$selection['_tenant_ai_model_info'];
        $signed=['provider'=>$selection['provider']??null,'auth'=>$auth,'model'=>$selection['model']??null,
            'effort'=>$selection['effort']??null,'model_info'=>$info];
        try{
            if($auth!=='subscription'){
                // The rule lives in ai.php, which built this selection. Without it nothing is priced.
                if(!function_exists('ai_tenant_api_key_priced')||!ai_tenant_api_key_priced($info))throw new AiStaffRefused('ai_spend_unavailable');
                // The shared hold prices input at the dearest of the plain and cache-write rates. A cached
                // read is input too, so a signed cached rate above those is held as well.
                if(is_int($info['rates']['cached_input']??null))
                    $signed['model_info']['rates']['input']=max($info['rates']['input'],$info['rates']['cached_input']);
            }
            $hold=westy_tenant_ai_reservation($signed,$input,$output);
        }catch(Throwable){throw new AiStaffRefused('ai_spend_unavailable');}
        // `estimate` stays true for a price 8 West ID signed as an estimate (`estimated_rates`) and for xAI
        // reasoning its output limit may not cover (`xai_reasoning`): both hold a signed, published rate.
        if(in_array('unknown_rates',$hold['estimate_reasons'],true)||($hold['micro_usd']===0)!==($auth==='subscription'))
            throw new AiStaffRefused('ai_spend_unavailable');
        return ['amount'=>$hold['micro_usd'],'no_charge'=>$auth==='subscription',
            'estimate'=>$hold['estimate'],'estimate_reasons'=>$hold['estimate_reasons']];
    }
    $entry=westy_tenant_ai_catalog()[$selection['provider']??'']['models'][$selection['model']??'']??null;
    // A model the catalog cannot price has no honest worst case, so unattended work does not call it.
    if(!$entry)throw new AiStaffRefused('ai_spend_unavailable');
    if($input>$entry['max_input_tokens']||$output<1||$output>$entry['max_output_tokens'])throw new AiStaffRefused('ai_spend_unavailable');
    $rate=max($entry['rates']['input'],$entry['rates']['cache_write'],$entry['rates']['cache_write_1h']);
    return ['amount'=>(int)ceil(($input*$rate+$output*$entry['rates']['output'])/1000000)];
}

/** No transaction may cross the provider call. Caps serialize every reservation for a tenant. */
function ai_staff_spend_reserve(PDO $pdo,array $actor,array $selection,string $purpose,array $reserve):int
{
    if($pdo->inTransaction())throw new AiStaffRefused('ai_spend_unavailable');
    // Only a signed version 2 subscription holds zero, and it holds nothing else. An API key always holds an amount.
    $amount=$reserve['amount']??null;
    $noCharge=($reserve['no_charge']??null)===true&&array_key_exists('_tenant_ai_model_info',$selection)
        &&($selection['_tenant_ai_auth']??null)==='subscription';
    if(!in_array($purpose,['planner','reviewer','supervisor'],true)||!is_int($amount)||$amount<0
        ||($amount===0)!==$noCharge||(($reserve['no_charge']??null)===true)!==$noCharge
        ||(int)$actor['tenant_id']!==tenant_require())throw new AiStaffRefused('ai_spend_unavailable');
    if(!ai_staff_enabled($pdo))throw new AiStaffRefused('staff_stopped');
    if((int)(ai_config()['rate_limit']??20)<=0)throw new AiStaffRefused('ai_rate_limit_required');
    $mspReview=($actor['role_key']??null)==='reviewer';
    $role=$purpose==='supervisor'?'supervisor':'l1_tech';
    $client=$owner=$sessionId=$agent=null;
    if($mspReview){
        if($purpose!=='reviewer'||($selection['_tenant_ai_role']??null)!=='reviewer'
            ||($selection['_tenant_ai_role_source']??null)!=='override'||($selection['_tenant_ai_status']??null)!=='active'
            ||(int)($actor['runbook_id']??0)<1||empty($actor['runbook_claim']))throw new AiStaffRefused('ai_actor_role');
        $role='reviewer';
        $case='runbook:'.$actor['runbook_id'];
    }else{
        $sessionId=(int)($actor['session_id']??0);
        if($sessionId<1)throw new AiStaffRefused('ai_spend_unavailable');
        $agent=$actor['agent_id'];
        $q=$pdo->prepare('SELECT client_id FROM agents WHERE tenant_id=? AND id=?');$q->execute([tenant_require(),$agent]);
        $client=$q->fetchColumn();if($client===false)throw new AiStaffRefused('ai_spend_unavailable');$client=$client===null?null:(int)$client;
        // The session row owns the case and its operator.
        $session=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$sessionId])->fetch(PDO::FETCH_ASSOC);
        if(!$session)throw new AiStaffRefused('ai_spend_unavailable');
        $case=ai_staff_case_key($session);
        $owner=(int)$session['user_id'];
        if($purpose==='supervisor' && (($actor['role_key']??null)!=='supervisor' || (isset($actor['case_key']) && $case!==$actor['case_key'])
            || (int)$session['agent_id']!==(int)$agent))throw new AiStaffRefused('ai_spend_unavailable');
    }
    $pdo->beginTransaction();
    try{
        if($mspReview && !tenant_query($pdo,"SELECT id FROM westy_runbooks WHERE tenant_id=? AND id=? AND status='reviewing' AND reason_code=?"
            .ai_staff_share_lock($pdo),[tenant_require(),$actor['runbook_id'],$actor['runbook_claim']])->fetchColumn())
            throw new AiStaffRefused('ai_spend_unavailable');
        // Lock order: the sponsor, then the member, then the caps.
        $sponsor=ai_staff_sponsor_now($pdo);
        $member=ai_staff_member($pdo,$role,true);
        if(!$member||$member['status']!=='active'||(int)$member['id']!==(int)$actor['id'])throw new AiStaffRefused('role_stopped');
        $caps=ai_staff_caps($pdo,true);
        ai_staff_spend_check($caps,ai_staff_spend_totals($pdo,$case,$client,$mspReview),(int)$reserve['amount'],$mspReview);
        tenant_query($pdo,'INSERT INTO ai_spend_ledger(tenant_id,ai_staff_id,on_behalf_of_user_id,case_owner_user_id,session_id,case_key,client_id,agent_id,purpose,provider,model,ai_revision,reserve_micro_usd)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[tenant_require(),$actor['id'],$sponsor,$owner,$sessionId,$case,$client,$agent,
                $purpose,$selection['provider'],$selection['model'],$selection['_tenant_ai_revision']??null,$reserve['amount']]);
        $id=(int)$pdo->lastInsertId();$pdo->commit();return $id;
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        if(westy_stop_retryable_database_error($e))throw $e;
        if($e instanceof AiStaffRefused)throw $e;
        throw new AiStaffRefused('ai_spend_unavailable',0,$e);
    }
}

function ai_staff_spend_settle(PDO $pdo,int $id,array $receipt,array $selection=[]):void
{
    if($pdo->inTransaction())throw new AiStaffRefused('ai_spend_unavailable');
    if(!is_int($receipt['cost_micro_usd']??null)||$receipt['cost_micro_usd']<0||!is_array($receipt['usage']??null))return;
    require_once __DIR__.'/tenant_ai/tenant_ai_contract.php';
    if(array_key_exists('_tenant_ai_model_info',$selection)){
        // Version 2: the cost is checked against the rates of the selection that was reserved. A subscription
        // turn with known usage is 0. A receipt for another provider, model or auth mode keeps the hold.
        if(($receipt['provider']??null)!==($selection['provider']??null)||($receipt['model']??null)!==($selection['model']??null)
            ||($receipt['auth']??'api_key')!==($selection['_tenant_ai_auth']??null))return;
        // An API key with no signed price above zero is never settled, least of all at 0.
        if($selection['_tenant_ai_auth']!=='subscription'&&(!function_exists('ai_tenant_api_key_priced')
            ||!ai_tenant_api_key_priced($selection['_tenant_ai_model_info'])))return;
        try{
            $cost=westy_tenant_ai_cost(['provider'=>$selection['provider'],'auth'=>$selection['_tenant_ai_auth'],'model'=>$selection['model'],
                'effort'=>$selection['effort']??null,'model_info'=>$selection['_tenant_ai_model_info']],$receipt['usage']);
        }catch(Throwable){return;}
    }else{
        $entry=westy_tenant_ai_catalog()[$receipt['provider']??'']['models'][$receipt['model']??'']??null;
        if(!$entry)return;
        $cost=westy_tenant_ai_cost(['provider'=>$receipt['provider'],'model'=>$receipt['model'],'effort'=>$entry['default_effort']],$receipt['usage']);
    }
    if($cost===null||$cost!==$receipt['cost_micro_usd'])return;
    // Use the actual known cost only after a usable, matching provider receipt.
    tenant_query($pdo,'UPDATE ai_spend_ledger SET cost_micro_usd=?,usage_json=?,settled_at=?
        WHERE tenant_id=? AND id=? AND provider=? AND model=?
        AND cost_micro_usd IS NULL AND usage_json IS NULL AND settled_at IS NULL',
        [$receipt['cost_micro_usd'],json_encode($receipt['usage'],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s'),
            tenant_require(),$id,$receipt['provider']??'',$receipt['model']??'']);
}

/** The provider refused the call before any inference ran, so nothing was spent and the reservation
 * settles at zero. ai_provider_complete() sets rejected_before_inference only when that is certain:
 * the call was never sent, or the provider answered 401, 403, 404 or 429. A timeout, a dropped
 * connection, a 5xx or an unusable answer may have been billed, so it keeps its full reserve. */
function ai_staff_spend_release(PDO $pdo,int $id):void
{
    if($pdo->inTransaction())throw new AiStaffRefused('ai_spend_unavailable');
    tenant_query($pdo,'UPDATE ai_spend_ledger SET cost_micro_usd=0,settled_at=?
        WHERE tenant_id=? AND id=? AND cost_micro_usd IS NULL AND usage_json IS NULL AND settled_at IS NULL',
        [gmdate('Y-m-d H:i:s'),tenant_require(),$id]);
}

/** Review and planner spend share the case caps. Only an active scoped Supervisor can buy a sample. */
function ai_staff_complete(PDO $pdo,string $purpose,string $system,string $user,array $schema,array $selection,?callable $provider=null):array
{
    $provider??=static fn()=>ai_provider_complete($system,$user,$schema,$selection,tenant_require(),$selection['_tenant_ai_revision']??null);
    $actor=ai_staff_current();
    if(isset($selection['_tenant_ai_role']) && $selection['_tenant_ai_role']!==$purpose)
        return ['ok'=>false,'ai_staff_refusal'=>'ai_actor_role'];
    if($purpose==='supervisor' && (($actor['role_key']??null)!=='supervisor'
        || ($selection['_tenant_ai_role']??null)!=='supervisor' || ($selection['_tenant_ai_status']??null)!=='active'
        || ($selection['_tenant_ai_role_source']??null)!=='override' || !ai_staff_installed($pdo)))
        return ['ok'=>false,'ai_staff_refusal'=>'ai_actor_role'];
    if(!$actor||!ai_staff_installed($pdo))return $provider($system,$user,$schema);
    try{
        if($purpose==='supervisor'||($actor['role_key']??null)==='reviewer')ai_staff_stamp($pdo,tenant_require());
        // The same ceiling ai_provider_complete() sends: clamped for a tenant connection, as configured otherwise.
        $configured=(int)(ai_config()['max_tokens']??8000);
        $output=($selection['_tenant_ai_status']??'')==='internal_legacy'?$configured:min(16000,max(1024,$configured));
        // A version 2 model may allow less output; ai_tenant_output_tokens() cuts the call the same way.
        $info=$selection['_tenant_ai_model_info']??null;
        if(is_array($info)&&is_int($info['max_output_tokens']??null))$output=max(1,min($output,$info['max_output_tokens']));
        if($output<1)throw new AiStaffRefused('ai_spend_unavailable');
        $bound=ai_staff_reserve_amount($selection,$system,$user,$schema,$output);
        $id=ai_staff_spend_reserve($pdo,$actor,$selection,$purpose,$bound);
    }catch(Throwable $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        return ['ok'=>false,'ai_staff_refusal'=>$e instanceof AiStaffRefused?$e->getMessage():'ai_spend_unavailable'];
    }
    $receipt=$provider($system,$user,$schema);
    try{
        if(($receipt['ok']??null)===false&&($receipt['rejected_before_inference']??null)===true&&!isset($receipt['usage']))ai_staff_spend_release($pdo,$id);
        else ai_staff_spend_settle($pdo,$id,$receipt,$selection);
    }catch(Throwable $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        return ['ok'=>false,'ai_staff_refusal'=>'ai_spend_unavailable','provider_attempted'=>true];
    }
    // Version 2 only: whether the hold was a bound or an estimate, and why, travels with the receipt.
    // The ledger records the amount alone; it has no column for this.
    if(array_key_exists('estimate',$bound))$receipt['spend_hold']=['micro_usd'=>$bound['amount'],
        'estimate'=>$bound['estimate'],'estimate_reasons'=>$bound['estimate_reasons']];
    return $receipt;
}

function ai_staff_event(PDO $pdo,?int $id,string $event,?int $user,string $reason,array $detail=[]):void
{
    if(!$pdo->inTransaction())throw new LogicException('AI member events require the state transaction');
    tenant_query($pdo,'INSERT INTO ai_staff_member_events(tenant_id,ai_staff_id,event,actor_user_id,reason,detail) VALUES(?,?,?,?,?,?)',
        [tenant_require(),$id,$event,$user,mb_substr($reason,0,512),json_encode($detail,JSON_THROW_ON_ERROR)]);
}

function ai_staff_action(PDO $pdo,array $actor,string $phase,string $action,array $record=[]):void
{
    if(!$pdo->inTransaction())throw new LogicException('AI actions require the state transaction');
    if((int)$actor['tenant_id']!==tenant_require())throw new AiStaffRefused('ai_actor_tenant');
    $s4=ai_staff_autonomy_columns($pdo);
    $class=$record['action_class']??'C0';
    $settings=in_array($class,['A1','A2'],true);
    if(is_string($class)&&str_starts_with($class,'A')&&!$settings)throw new AiStaffRefused('settings_class_unavailable');
    if(!$s4&&!$settings)$class=$class==='C0'?'C0':'C1';
    $params=[tenant_require(),$actor['id'],$actor['actor_key'],ai_staff_sponsor_now($pdo),$actor['case_owner_user_id']??null,
        $record['actor_user_id']??null,$record['session_id']??$actor['session_id']??null,$record['client_id']??null,$record['agent_id']??$actor['agent_id']??null,
        $record['job_id']??null,$record['generation']??null,$record['script_sha256']??null,$phase,$class,$action,
        $record['outcome']??null,json_encode($record['detail']??[],JSON_THROW_ON_ERROR)];
    if($s4){$params[]=$record['effective_level']??null;$params[]=$record['client_policy_rev']??null;}
    if($s4){
        $insert=tenant_query($pdo,'INSERT INTO ai_actions(tenant_id,ai_staff_id,actor_key,on_behalf_of_user_id,case_owner_user_id,actor_user_id,session_id,client_id,agent_id,job_id,execution_generation,script_sha256,phase,action_class,action,outcome,detail,effective_level,client_policy_rev)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$params);
    }else{
        $insert=tenant_query($pdo,'INSERT INTO ai_actions(tenant_id,ai_staff_id,actor_key,on_behalf_of_user_id,case_owner_user_id,actor_user_id,session_id,client_id,agent_id,job_id,execution_generation,script_sha256,phase,action_class,action,outcome,detail)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$params);
    }
    // A permissive MySQL session can coerce an unknown ENUM to ''. Verify our own insert
    // under its transaction even on a partially migrated installation.
    if($settings){
        if($insert->rowCount()!==1)throw new AiStaffRefused('settings_class_unavailable');
        $id=(int)$pdo->lastInsertId();
        $stored=tenant_query($pdo,'SELECT action_class FROM ai_actions WHERE tenant_id=? AND id=?',[tenant_require(),$id])->fetchColumn();
        if($stored!==$class)throw new AiStaffRefused('settings_class_unavailable');
    }
}

/** Recorded class cannot be relaxed by a provider's read_only label. */
function ai_staff_execution_class(PDO $pdo,array $r):string
{
    $q=$pdo->prepare('SELECT payload FROM jobs WHERE id=? AND agent_id=?');$q->execute([$r['job_id'],$r['agent_id']]);$payload=$q->fetchColumn();
    if(($r['owner_kind']??null)==='rollback')return ai_staff_execution_recipe($pdo,$r,$payload)['action_class']??'C4';
    require_once __DIR__.'/westy_autonomy.php';
    $recipe=ai_staff_execution_recipe($pdo,$r,$payload);
    if($recipe!==null)return $recipe['action_class'];
    $stage=null;
    if(($r['owner_kind']??'')==='westy'){
        $q=$pdo->prepare('SELECT * FROM westy_diag_probes WHERE id=? AND session_id=?');$q->execute([$r['subject_id'],$r['session_id']]);$probe=$q->fetch(PDO::FETCH_ASSOC);
        $review=$probe?json_decode((string)($probe['terminal_review_json']??''),true):null;
        $stage=$review['stage']??null;
    }
    return $payload===false?'C4':westy_autonomy_class((string)$payload,$stage);
}

/** Match a current server recipe to the exact job bytes; neither payload JSON nor a ledger class
 * is an authority source. A non-catalog script takes the conservative C4 class.
 */
function ai_staff_execution_recipe(PDO $pdo,array $r,mixed $payload):?array
{
    if(!is_string($payload))return null;
    require_once __DIR__.'/repair_recipes.php';
    if(($r['owner_kind']??null)==='rollback'){
        $rule=tenant_query($pdo,'SELECT o.trigger_rule_key FROM westy_repair_attempts wr
            JOIN automation_run_outcomes o ON o.automation_run_id=wr.automation_run_id
            WHERE wr.tenant_id=? AND wr.automation_run_id=?',[tenant_require(),$r['subject_id']??0])->fetchColumn();
        $recipe=westy_repair_recipe((string)$rule);
        $undo=$recipe?westy_repair_rollback_catalog($recipe):null;
        return $undo && hash_equals($undo['body'],$payload)?$recipe:null;
    }
    if(($r['owner_kind']??null)!=='automation')return null;
    require_once __DIR__.'/script_catalog.php';
    $script=tenant_query($pdo,'SELECT a.match_rule,s.catalog_key,s.body FROM automations a JOIN scripts s ON s.id=a.script_id AND s.tenant_id=a.tenant_id
        WHERE a.tenant_id=? AND s.tenant_id=? AND a.id=?',[tenant_require(),tenant_require(),$r['subject_id']??0])->fetch(PDO::FETCH_ASSOC);
    if(!$script||!hash_equals($script['body'],$payload))return null;
    if (in_array($script['catalog_key'],array_column(MP_UPDATE_SERVICES,'fix'),true)) {
        $rule=(string)$script['match_rule'];
        $recipe=westy_repair_recipe($rule);
        return ($recipe['catalog_key']??null)===$script['catalog_key'] && mp_catalog_update_service($rule,$payload)?$recipe:null;
    }
    if (in_array($script['catalog_key'], MP_DEVICE_WIDE_HELPERS, true)) {
        $rule = (string)$script['match_rule'];
        return (MP_DEVICE_WIDE_HELPERS[$rule] ?? null) === $script['catalog_key'] && mp_catalog_device_wide_helper($rule, $payload)
            ? westy_repair_recipe($rule) : null;
    }
    if (mp_catalog_data_drive_letter($script['catalog_key'] ?? '') !== null) {
        // Percentage and free-GB alerts share the same bytes. Preserve the exact rule on the receipt.
        $rule = (string)$script['match_rule'];
        $recipe = westy_repair_recipe($rule);
        return ($recipe['catalog_key'] ?? null) === $script['catalog_key'] && mp_catalog_data_drive_cleanup($rule,$payload) ? $recipe : null;
    }
    foreach(westy_repair_recipes() as $recipe)if($recipe['catalog_key']===$script['catalog_key']){
        foreach(mp_builtin_script_catalog() as $entry)
            if($entry['key']===$recipe['catalog_key']&&hash_equals($entry['body'],$payload))return $recipe;
    }
    return null;
}

/** Code ships before S4's atomic ai_actions ALTER. Pre-S4 history keeps its old enum until then. */
function ai_staff_autonomy_columns(PDO $pdo):bool
{
    try{tenant_query($pdo,'SELECT effective_level FROM ai_actions WHERE tenant_id=? LIMIT 0',[tenant_require()]);return true;}
    catch(PDOException $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        if(($e->errorInfo[1]??null)===1054||($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&str_contains($e->getMessage(),'no such column')))return false;
        throw $e;
    }
}

function ai_staff_execution_event(PDO $pdo,array $r,string $phase,?string $outcome=null):void
{
    if(!ai_staff_installed($pdo))return;
    $actor=$phase==='refused'?ai_staff_current():null;
    if(!$actor&&empty($r['ai_staff_id']))return;
    $actor??=tenant_query($pdo,'SELECT * FROM ai_staff_members WHERE tenant_id=? AND id=?',[tenant_require(),$r['ai_staff_id']])->fetch(PDO::FETCH_ASSOC);
    $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$r['session_id']??null])->fetch(PDO::FETCH_ASSOC);
    if(!$actor||!$s){
        // A refusal or an outcome has already happened: it is recorded when it can be attributed and
        // never blocks the state it describes. Reserving or delivering without an identity fails closed.
        if(in_array($phase,['refused','settled'],true))return;
        throw new AiStaffRefused($actor?'ai_actor_session':'ai_actor_tenant');
    }
    $actor['case_owner_user_id']=(int)$s['user_id'];
    $r['action_class']=ai_staff_execution_class($pdo,$r);$r['outcome']=$outcome;
    if(ai_staff_autonomy_columns($pdo)&&in_array($phase,['reserved','delivered'],true)){
        require_once __DIR__.'/westy_autonomy.php';
        $q=$pdo->prepare('SELECT payload FROM jobs WHERE id=? AND agent_id=?');$q->execute([$r['job_id'],$r['agent_id']]);
        $effective=westy_autonomy_effective($pdo,$s,$r['action_class'],ai_staff_execution_recipe($pdo,$r,$q->fetchColumn()));
        $r['effective_level']=$effective['level'];$r['client_policy_rev']=$effective['client_revision'];
    }
    ai_staff_action($pdo,$actor,$phase,'execution',$r);
}

/** Receipt entry (claim, native start and real result); never derives identity from posted fields. */
function ai_staff_receipt_scope(PDO $pdo,int $job,int $agent,callable $fn):mixed
{
    if(!ai_staff_installed($pdo))return $fn();
    $r=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=? AND agent_id=?',[tenant_require(),$job,$agent])->fetch(PDO::FETCH_ASSOC);
    if(!$r||empty($r['session_id']))return $fn();
    // An endpoint's claim or result must never fail here. With no session or no roster the work runs
    // unscoped: ai_staff_claim_check() still refuses delivery, and a result is always recorded.
    $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$r['session_id']])->fetch(PDO::FETCH_ASSOC);
    if(!$s)return $fn();
    try{$actor=ai_staff_actor_for_session($pdo,$s);}catch(AiStaffRefused){$actor=null;}
    return $actor?ai_staff_scope($pdo,$actor,$fn):$fn();
}

function ai_staff_settle_job(PDO $pdo,int $job,int $agent,string $outcome):void
{
    if(!ai_staff_installed($pdo))return;
    if(!$pdo->inTransaction())throw new LogicException('Job outcome and AI settlement must share a transaction');
    $r=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=? AND agent_id=?',[tenant_require(),$job,$agent])->fetch(PDO::FETCH_ASSOC);
    if(!$r||empty($r['ai_staff_id']))return;
    // A later real result may resolve an unknown outcome. Keep both facts; never rewrite history.
    $previous=tenant_query($pdo,"SELECT outcome FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='settled' ORDER BY id DESC LIMIT 1",[tenant_require(),$job])->fetchColumn();
    if($previous!==false&&$previous===$outcome)return;
    ai_staff_execution_event($pdo,$r,'settled',$outcome);
}

/** A result or a refusal has already happened on the device, and storing it comes first. The AI
 * side of it (the stamp, the settled row) is written inside a savepoint: if that fails for a reason
 * a retry cannot fix, only the savepoint is undone, the failure is logged, and the caller's own
 * writes stay in the transaction and commit. A retryable database error still goes to the caller.
 * Other records that must never undo the work they describe use it too, and name themselves in $what. */
function ai_staff_record_after(PDO $pdo,callable $record,string $what='AI staff record skipped after a device receipt'):bool
{
    $inside=$pdo->inTransaction();
    if($inside)$pdo->exec('SAVEPOINT ai_staff_record');
    try{
        $record();
        if($inside)$pdo->exec('RELEASE SAVEPOINT ai_staff_record');
        return true;
    }catch(Throwable $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        if($inside)$pdo->exec('ROLLBACK TO SAVEPOINT ai_staff_record');
        error_log('[milepost] '.$what.' ('.get_class($e).')');
        return false;
    }
}

/** Run after every ordinary authority/busy check, before delivery, with staff/caps locks LAST. */
function ai_staff_claim_check(PDO $pdo,array $r):?string
{
    if(empty($r['session_id'])||!ai_staff_installed($pdo))return null;
    try{
        $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?',[tenant_require(),$r['session_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$s)throw new AiStaffRefused('ai_actor_session');
        $actor=ai_staff_actor_for_session($pdo,$s,true);
        if(!$actor)return empty($r['ai_staff_id'])?null:'ai_actor_changed';
        if($actor['status']!=='active')return 'role_stopped';
        if((int)($r['ai_staff_id']??0)!==(int)$actor['id'])return 'ai_actor_changed';
        $caps=ai_staff_caps($pdo,true);
        $client=isset($r['client_id'])?(int)$r['client_id']:null;
        ai_staff_spend_check($caps,ai_staff_spend_totals($pdo,ai_staff_case_key($s),$client));
        $class=ai_staff_execution_class($pdo,$r);
        if($class!=='C0'){
            $day=gmdate('Y-m-d').' 00:00:00';
            // This receipt's own delivery is never counted against it: the native route rechecks a receipt
            // after it is delivered, and that recheck must give the answer the delivery itself was given.
            // Three counts, each over its own index. They are locking reads for the same reason the sums are.
            // A delivered row with no job is still a delivered fix and is counted.
            $tenantDay=tenant_query($pdo,"SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND phase='delivered' AND action_class<>'C0' AND created_at>=? AND (job_id IS NULL OR job_id<>?) AND action_class NOT IN ('A1','A2')".ai_staff_share_lock($pdo),
                [tenant_require(),$day,(int)$r['job_id']])->fetchColumn();
            $device=tenant_query($pdo,"SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND phase='delivered' AND action_class<>'C0' AND created_at>=? AND (job_id IS NULL OR job_id<>?) AND action_class NOT IN ('A1','A2') AND agent_id=?".ai_staff_share_lock($pdo),
                [tenant_require(),$day,(int)$r['job_id'],(int)$r['agent_id']])->fetchColumn();
            $clientDay=$client===null
                ?tenant_query($pdo,"SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND phase='delivered' AND action_class<>'C0' AND created_at>=? AND (job_id IS NULL OR job_id<>?) AND action_class NOT IN ('A1','A2') AND client_id IS NULL".ai_staff_share_lock($pdo),
                    [tenant_require(),$day,(int)$r['job_id']])->fetchColumn()
                :tenant_query($pdo,"SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND phase='delivered' AND action_class<>'C0' AND created_at>=? AND (job_id IS NULL OR job_id<>?) AND action_class NOT IN ('A1','A2') AND client_id=?".ai_staff_share_lock($pdo),
                    [tenant_require(),$day,(int)$r['job_id'],$client])->fetchColumn();
            $counts=['device_day_actions'=>(int)$device,'client_day_actions'=>(int)$clientDay,'tenant_day_actions'=>(int)$tenantDay];
            foreach(['device_day_actions','client_day_actions','tenant_day_actions'] as $key)
                if((int)$counts[$key]>=$caps[$key])return 'ai_cap_'.$key;
        }
        return null;
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return $e instanceof AiStaffRefused?$e->getMessage():'ai_spend_unavailable';}
}

/** "12.50" is 12500000 micro-USD. Whole dollars and cents only; anything else is null. */
function ai_staff_usd_to_micro(mixed $value):?int
{
    if(!is_string($value)||!preg_match('/\A(\d{1,4})(?:\.(\d{1,2}))?\z/',trim($value),$m))return null;
    return (int)$m[1]*1000000+(int)str_pad($m[2]??'',2,'0')*10000;
}

/** Signed-in POST is the sole setup/control entry; callers cannot name another human. */
function ai_staff_post_actor(PDO $pdo,bool $admin):array
{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('AI staff changes require a signed-in POST.');
    csrf_check();$user=current_user();
    if(!$user||(int)($user['tenant_id']??0)!==tenant_require())throw new RuntimeException('Current MSP access is required.');
    $actor=tenant_query($pdo,"SELECT * FROM users WHERE tenant_id=? AND id=? AND is_active=1",[tenant_require(),$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$actor||!in_array($actor['role'],$admin?['admin']:['admin','tech'],true))throw new RuntimeException('Your current MSP role cannot make this AI staff change.');
    if(ai_staff_current()!==null)throw new RuntimeException('AI staff cannot make human settings decisions.');
    return $actor;
}

function ai_staff_roster_ensure(PDO $pdo,int $adminUserId):void
{
    $user=ai_staff_post_actor($pdo,true);
    if((int)$user['id']!==$adminUserId||!in_array($_POST['action']??null,['ai_staff_setup','sponsor_accept'],true))throw new RuntimeException('Set up AI staff from your own settings POST.');
    if(!ai_staff_installed($pdo))return;
    mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$adminUserId):void{
        $q=$pdo->prepare('SELECT slug FROM tenants WHERE id=?');$q->execute([tenant_require()]);$slug=$q->fetchColumn();
        if(!is_string($slug)||$slug==='')throw new RuntimeException('MSP identity unavailable.');
        foreach(ai_staff_roles($pdo) as $role=>$name){
            if(ai_staff_member($pdo,$role,true))continue;
            tenant_query($pdo,'INSERT INTO ai_staff_members(tenant_id,role_key,display_name,actor_key,created_by) VALUES(?,?,?,?,?)',
                [tenant_require(),$role,$name,'ai-staff:'.$slug.':'.$role.':1',$adminUserId]);
            ai_staff_event($pdo,(int)$pdo->lastInsertId(),'created',$adminUserId,'Set up by signed-in administrator');
        }
        tenant_query($pdo,'INSERT INTO ai_staff_caps(tenant_id) VALUES(?) ON DUPLICATE KEY UPDATE tenant_id=tenant_id',[tenant_require()]);
        mp_audit_write($pdo,tenant_require(),$adminUserId,null,'ai_staff_setup','AI staff roster ensured','',true);
    });
}

function ai_staff_settings_post(PDO $pdo):void
{
    $action=$_POST['action']??null;
    if(!in_array($action,['ai_staff_setup','ai_staff_stop','ai_staff_resume','ai_staff_caps'],true))throw new InvalidArgumentException('Choose a listed AI staff action.');
    $user=ai_staff_post_actor($pdo,$action!=='ai_staff_stop');
    if(!ai_staff_installed($pdo))throw new RuntimeException('AI staff storage is not installed.');
    if($action==='ai_staff_setup'){ai_staff_roster_ensure($pdo,(int)$user['id']);return;}
    if($pdo->inTransaction())throw new LogicException('AI staff settings require their own transaction');
    $values=[];$id=filter_var($_POST['ai_staff_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($action==='ai_staff_caps'){
        foreach(AI_STAFF_CAP_DEFAULTS as $key=>$default){
            $max=str_ends_with($key,'actions')?10000:1000000000;
            // The page posts spend caps in dollars (case_usd); the stored unit stays micro-USD.
            $raw=$_POST[$key]??null;$dollars=str_ends_with($key,'_micro_usd')?substr($key,0,-10).'_usd':null;
            if($raw===null&&$dollars!==null)$raw=ai_staff_usd_to_micro($_POST[$dollars]??null);
            $value=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>$max]]);
            if($value===false)throw new InvalidArgumentException('Enter a dollar amount up to $1,000 for each spend cap and a whole number for each fix cap.');
            $values[$key]=$value;
        }
    }elseif($id===false)throw new InvalidArgumentException('Choose a member of this MSP.');
    $pdo->beginTransaction();$member=null;
    try{
        if($action==='ai_staff_caps'){
            ai_staff_caps($pdo,true);
            tenant_query($pdo,'UPDATE ai_staff_caps SET case_micro_usd=?,client_month_micro_usd=?,tenant_day_micro_usd=?,device_day_actions=?,client_day_actions=?,tenant_day_actions=?,updated_by=?,updated_at=? WHERE tenant_id=?',
                [...array_values($values),(int)$user['id'],gmdate('Y-m-d H:i:s'),tenant_require()]);
            ai_staff_event($pdo,null,'caps_changed',(int)$user['id'],'Administrator changed caps',$values);
            mp_audit_write($pdo,tenant_require(),(int)$user['id'],null,'ai_staff_caps',json_encode($values,JSON_THROW_ON_ERROR),'',true);
        }else{
            $member=tenant_query($pdo,'SELECT * FROM ai_staff_members WHERE tenant_id=? AND id=?'.westy_stop_lock($pdo),[tenant_require(),$id])->fetch(PDO::FETCH_ASSOC);
            if(!$member)throw new InvalidArgumentException('Choose a member of this MSP.');
            $stop=$action==='ai_staff_stop';$now=gmdate('Y-m-d H:i:s');
            tenant_query($pdo,'UPDATE ai_staff_members SET status=?,stopped_by=?,stopped_at=?,stop_reason=?,updated_at=? WHERE tenant_id=? AND id=?',
                [$stop?'stopped':'active',$stop?$user['id']:null,$stop?$now:null,$stop?'Stopped by a signed-in staff member':null,$now,tenant_require(),$id]);
            ai_staff_event($pdo,(int)$id,$stop?'stopped':'resumed',(int)$user['id'],$stop?'Signed-in Stop':'Signed-in Resume; queue and intake stay stopped');
            // A person's Stop or Resume is their own act: the member history and the audit trail record it.
            // ai_actions holds only what AI staff did.
            mp_audit_write($pdo,tenant_require(),(int)$user['id'],null,$stop?'ai_staff_stop':'ai_staff_resume','member='.$id,'',true);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($action==='ai_staff_stop'&&$member['role_key']==='l1_tech')ai_staff_retry_queue_stop($pdo);
}

/** Stop is already durable. Cancellation failure is retried by the next queue tick. */
function ai_staff_retry_queue_stop(PDO $pdo):void
{
    try{
        if(!ai_staff_installed($pdo))return;
        $member=ai_staff_member($pdo,'l1_tech');
        if(!$member||$member['status']==='active'||empty($member['stopped_by']))return;
        $q=westy_queue_active($pdo);if(!$q||$q['status']==='stopping')return;
        // The queue Stop is recorded for the person who stopped the role, never for the queue's owner.
        // westy_queue_control() rechecks that they are still active staff who may stop this queue.
        $by=tenant_query($pdo,'SELECT id,role FROM users WHERE tenant_id=? AND id=? AND is_active=1',[tenant_require(),$member['stopped_by']])->fetch(PDO::FETCH_ASSOC);
        if(!$by)return;
        westy_queue_control($pdo,$q['id'],(int)$by['id'],(string)$by['role'],'stop');
    }catch(WestyQueueRefused){
        // That person may not stop this queue (a technician who does not own it). Delivery is already
        // fenced by the role Stop, and westy_queue_tick() holds the queue until an administrator acts.
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;error_log('[milepost] AI role Stop committed; queue cancellation deferred');}
}

function ai_staff_intake_allowed(PDO $pdo,bool $lock=false):bool
{
    try{
        if(!ai_staff_installed($pdo))return true;
        if(!ai_staff_enabled($pdo)||(int)(ai_config()['rate_limit']??20)<=0)return false;
        foreach(['dispatcher','l1_tech'] as $role){$member=ai_staff_member($pdo,$role,$lock);if(!$member||$member['status']!=='active')return false;}
        ai_staff_caps($pdo,$lock);
        return true;
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return false;}
}
