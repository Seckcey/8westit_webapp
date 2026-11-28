<?php
/** Version 2 answers in the host: four labs, API key or subscription, runner configuration, receipts and
 * AI staff spend. Signed 8 West ID replies, lab replies and the runner are in-process fixtures. No network. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$lib=sys_get_temp_dir().'/milepost-ai-v2-'.bin2hex(random_bytes(8));
mkdir($lib.'/tenant_ai',0700,true);
$files=['ai.php','ai_staff.php','tenancy.php','automation_approval.php','westy_credentials.php','westy_autonomy.php',
    'westy_workflow_policy.php','westy_probe_policy.php','westy_sponsor.php','westy_stop.php','westy_untrusted.php',
    'tenant_ai/tenant_ai_contract.php','tenant_ai/tenant_ai_client.php','tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_runner.php'];
register_shutdown_function(static function()use($lib,$files):void{
    foreach([...$files,'bootstrap.php'] as $file)if(is_file($lib.'/'.$file))unlink($lib.'/'.$file);
    rmdir($lib.'/tenant_ai');rmdir($lib);
});
foreach($files as $file)copy(__DIR__.'/../lib/'.$file,$lib.'/'.$file);
file_put_contents($lib.'/bootstrap.php','<?php');
// Only the three network boundaries are replaced in the private copy: 8 West ID, the lab and the runner.
foreach(['client'=>["'westy_tenant_ai_http'","'v2_id_http'"],'provider'=>["'westy_tenant_ai_provider_http'","'v2_lab_http'"],
    'runner'=>[':westy_tenant_ai_runner_http($config,$request)',':v2_runner_http($config,$request)']] as $file=>[$old,$new]){
    $path=$lib.'/tenant_ai/tenant_ai_'.$file.'.php';
    $source=str_replace($old,$new,file_get_contents($path),$count);
    if($count!==1)throw new LogicException('Missing synthetic transport boundary in '.$file);
    file_put_contents($path,$source);
}
function db():PDO{return $GLOBALS['fixturePdo'];}
function cfg(string $name,mixed $default=null):mixed{return $GLOBALS['CONFIG'][$name]??$default;}
function westy_policy_read(PDO $p,bool $lock=false):array{return [];}
function westy_queue_item_for_session(PDO $p,int $id):?array{return null;}
require $lib.'/ai.php';require $lib.'/ai_staff.php';
$checks=0;
function v2_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);++$GLOBALS['checks'];echo "PASS $label\n";}

const V2_RATES=['input'=>2000000,'cached_input'=>500000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>6000000];
const V2_CONNECTION='c_'.'synthetic-runner-connection-reference-000001';
const V2_RUNNER=['url'=>'unix:/run/8west-subscription-runner/runner.sock','app'=>'milepost','secret'=>
    'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'];
function v2_info(array $over=[]):array
{
    return $over+['label'=>'Synthetic model','efforts'=>['low','high'],'default_effort'=>'low','max_input_tokens'=>200000,
        'max_output_tokens'=>16000,'capabilities'=>['text','structured','tools','image'],'rates'=>V2_RATES,'rates_basis'=>'provider'];
}
/** The selections 8 West ID can answer with in this suite. */
function v2_answers():array
{
    $subscription=['rates'=>null,'rates_basis'=>'subscription','capabilities'=>['text','structured','tools']];
    return [
        'v1'=>['version'=>1,'provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low','catalog'=>WESTY_TENANT_AI_CATALOG],
        'xai'=>['version'=>2,'provider'=>'xai','auth'=>'api_key','model'=>'grok-4-7','effort'=>'high',
            'model_info'=>v2_info(['label'=>'Grok 4.7']),'key'=>'xai-'.str_repeat('synthetic',4)],
        'google'=>['version'=>2,'provider'=>'google','auth'=>'api_key','model'=>'gemini-3-pro','effort'=>'low',
            'model_info'=>v2_info(['label'=>'Gemini 3 Pro','max_output_tokens'=>4000]),'key'=>'AIza'.str_repeat('Synthetic',4)],
        'unpriced'=>['version'=>2,'provider'=>'openai','auth'=>'api_key','model'=>'gpt-9-unlisted','effort'=>'low',
            'model_info'=>v2_info(['rates'=>null,'rates_basis'=>'unknown']),'key'=>'sk-'.str_repeat('synthetic',4)],
        'subscription'=>['version'=>2,'provider'=>'openai','auth'=>'subscription','model'=>'gpt-6.2-sol','effort'=>'low',
            'model_info'=>v2_info($subscription),'runner'=>['connection'=>V2_CONNECTION]],
        'claude_plan'=>['version'=>2,'provider'=>'anthropic','auth'=>'subscription','model'=>'claude-opus-5-5','effort'=>'low',
            'model_info'=>v2_info($subscription),'runner'=>['connection'=>V2_CONNECTION]],
    ];
}
function v2_use(string $answer,?array $runner=null):void
{
    $GLOBALS['v2']=['answer'=>$answer,'revision'=>($GLOBALS['v2']['revision']??10)+1,'lab'=>[],'runner'=>[],'usage'=>true,'resolve'=>null];
    $GLOBALS['CONFIG']['tenant_ai']=['enabled'=>true,'service_secret'=>str_repeat('a',64)]+($runner===null?[]:['runner'=>$runner]);
    $GLOBALS['CONFIG']['ai']=['enabled'=>true,'max_tokens'=>8000,'rate_limit'=>20];
}
function v2_id_http(array $headers,string $body):array
{
    $f=&$GLOBALS['v2'];
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $headers=array_column(array_map(static fn($h)=>explode(': ',$h,2),$headers),1,0);
    $stamp=$headers['X-8W-AI-Timestamp'];$nonce=$headers['X-8W-AI-Nonce'];$secret=str_repeat('a',64);
    if(!westy_tenant_ai_valid_signature($headers['X-8W-AI-Signature'],'request',$stamp,$nonce,$body,$secret))throw new LogicException('Invalid fixture request');
    // The request is the same for both answer versions.
    if($request['version']!==1)throw new LogicException('The request format must not change');
    $name=$request['action']==='resolve'&&$f['resolve']!==null?$f['resolve']:$f['answer'];
    $answer=v2_answers()[$name];$key=$answer['key']??null;$runner=$answer['runner']??null;unset($answer['key'],$answer['runner']);
    $reply=['version'=>$answer['version'],'app'=>'milepost','tenant_id'=>41,'tenant_slug'=>'synthetic','local_tenant_key'=>$request['local_tenant_key'],
        'status'=>'active','revision'=>$f['revision'],'credential_version'=>1,'role_overrides'=>[]]+$answer;
    if($request['action']==='resolve'){
        if($runner!==null)$reply['runner']=$runner;
        else $reply['api_key']=$key??'sk-'.str_repeat('synthetic',4);
    }
    $raw=json_encode($reply,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>$raw,'signature'=>westy_tenant_ai_signature('response',$stamp,$nonce,$raw,$secret,200)];
}
function v2_lab_http(array $selection,array $body,bool $countOnly=false):array
{
    $f=&$GLOBALS['v2'];
    [$url,$headers]=westy_tenant_ai_endpoint(westy_tenant_ai_route($selection),$selection['api_key']??null);
    $f['lab'][]=['provider'=>$selection['provider'],'url'=>$url,'auth_header'=>explode(':',$headers[1])[0],'body'=>$body];
    $text=json_encode(['decision'=>'ordinary'],JSON_THROW_ON_ERROR);
    if($selection['provider']==='google'){
        $reply=['modelVersion'=>$selection['model'],'candidates'=>[['finishReason'=>'STOP','content'=>['role'=>'model','parts'=>[['text'=>$text]]]]],
            'usageMetadata'=>['promptTokenCount'=>100,'candidatesTokenCount'=>10,'totalTokenCount'=>110]];
    }elseif($selection['provider']==='anthropic'){
        $reply=['model'=>$selection['model'],'stop_reason'=>'end_turn','content'=>[['type'=>'text','text'=>$text]],
            'usage'=>['input_tokens'=>100,'output_tokens'=>10]];
    }else{
        $reply=['model'=>$selection['model'],'status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]]],
            'usage'=>['input_tokens'=>100,'output_tokens'=>10,'total_tokens'=>110,'input_tokens_details'=>['cached_tokens'=>0,'cache_write_tokens'=>0]]];
    }
    return ['status'=>200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];
}
function v2_runner_http(array $config,array $request):array
{
    $f=&$GLOBALS['v2'];
    $f['runner'][]=['config'=>$config,'request'=>$request];
    return ['status'=>200,'body'=>json_encode(['ok'=>true,'model'=>$request['model'],'text'=>json_encode(['decision'=>'ordinary']),
        'tool_calls'=>[],'usage'=>$f['usage']?['input'=>5200,'cached_input'=>0,'output'=>40]:null],JSON_THROW_ON_ERROR)];
}

$p=$fixturePdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$p->exec("CREATE TABLE ai_staff_members(id INT,tenant_id INT,role_key TEXT,status TEXT); INSERT INTO ai_staff_members VALUES(1,1,'l1_tech','active');
    CREATE TABLE ai_staff_caps(tenant_id INT,case_micro_usd INT,client_month_micro_usd INT,tenant_day_micro_usd INT,device_day_actions INT,client_day_actions INT,tenant_day_actions INT);
    INSERT INTO ai_staff_caps VALUES(1,5000000,20000000,10000000,3,10,30);
    CREATE TABLE agents(id INT,tenant_id INT,client_id INT); INSERT INTO agents VALUES(1,1,NULL);
    CREATE TABLE westy_diag_sessions(id INT,tenant_id INT,user_id INT,agent_id INT,workflow_key TEXT);
    INSERT INTO westy_diag_sessions VALUES(11,1,5,1,'case-one');
    CREATE TABLE westy_alert_workflows(tenant_id INT,session_id INT);
    CREATE TABLE ai_spend_ledger(id INTEGER PRIMARY KEY,tenant_id INT,ai_staff_id INT,on_behalf_of_user_id INT,case_owner_user_id INT,
        session_id INT,case_key TEXT,client_id INT,agent_id INT,purpose TEXT CHECK(purpose IN ('planner','reviewer','supervisor')),provider TEXT,
        model TEXT,ai_revision INT,reserve_micro_usd INT,cost_micro_usd INT,usage_json TEXT,settled_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$schema=['type'=>'object','properties'=>['decision'=>['type'=>'string']],'required'=>['decision'],'additionalProperties'=>false];

tenant_scope(1,static function()use($p,$schema):void{
    $f=&$GLOBALS['v2'];
    $ask=static fn(?array $selection=null):array=>ai_provider_complete('Synthetic system','Synthetic question',$schema,$selection??ai_resolve_selection([]));
    $last=static fn():array=>$p->query('SELECT * FROM ai_spend_ledger ORDER BY id DESC LIMIT 1')->fetch();
    $actor=ai_staff_member($p,'l1_tech')+['session_id'=>11,'agent_id'=>1];
    $staff=static fn(array $selection):array=>ai_staff_scope($p,$actor,
        static fn()=>ai_staff_complete($p,'planner','Synthetic system','Synthetic question',$schema,$selection));

    // ── Version 1 is unchanged ──
    v2_use('v1');
    $v1=ai_resolve_selection([]);
    v2_check($v1===['provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low','_tenant_ai_revision'=>$f['revision'],'_tenant_ai_status'=>'active'],
        'a version 1 selection has exactly the fields it always had');
    v2_check(ai_provider_catalog()===['openai'=>['label'=>'OpenAI','default_model'=>'gpt-6-luna',
        'models'=>[['id'=>'gpt-6-luna','label'=>'gpt-6-luna','efforts'=>['low']]]]],'the version 1 picker entry is unchanged');
    v2_check(ai_enabled() && ai_provider_ready('openai') && !ai_provider_ready('xai') && ai_tenant_readiness(1)['ready']===true
        && !array_key_exists('auth',ai_tenant_readiness(1)),'version 1 readiness is unchanged and names no auth mode');
    $r=$ask();
    v2_check($r===['ok'=>true,'data'=>['decision'=>'ordinary'],'usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>10],
        'cost_micro_usd'=>15,'provider'=>'openai','model'=>'gpt-6-luna','ai_revision'=>$f['revision']],'a version 1 call returns the same result and receipt, with no auth field');
    v2_check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://api.openai.com/v1/responses' && $f['lab'][0]['body']['max_output_tokens']===8000
        && $f['runner']===[],'a version 1 call goes to the OpenAI Responses route with the configured output allowance');
    v2_check(ai_staff_reserve_amount($v1,'system','user',['type'=>'object'],8000)===['amount'=>4132],'a version 1 hold is the same number, with no extra fields');
    $r=$staff($v1);$row=$last();
    v2_check($r['ok'] && (int)$row['reserve_micro_usd']>0 && (int)$row['cost_micro_usd']===15 && $row['settled_at']!==null,'a version 1 AI staff call reserves and settles as before');

    // ── Version 2, API key: xAI ──
    v2_use('xai');
    $xai=ai_resolve_selection([]);
    v2_check($xai['provider']==='xai' && $xai['model']==='grok-4-7' && $xai['_tenant_ai_auth']==='api_key'
        && $xai['_tenant_ai_model_info']['label']==='Grok 4.7' && !isset($xai['api_key']),'a version 2 xAI answer is accepted and carries no key');
    v2_check(ai_provider_catalog()===['xai'=>['label'=>'Grok (xAI)','default_model'=>'grok-4-7',
        'models'=>[['id'=>'grok-4-7','label'=>'Grok 4.7','efforts'=>['high']]]]],'the picker names the third lab and the model label from 8 West ID');
    $public=ai_tenant_readiness(1);
    v2_check($public['ready']===true && $public['auth']==='api_key' && $public['model_label']==='Grok 4.7'
        && !isset($public['api_key']) && !isset($public['model_info']) && ai_provider_ready('xai'),'readiness exposes the auth mode and label only');
    $r=$ask();
    v2_check($r['ok'] && $r['data']===['decision'=>'ordinary'] && $r['provider']==='xai' && $r['auth']==='api_key' && $r['cost_micro_usd']===260,
        'the xAI call succeeds and is priced from the rates in the signed answer');
    v2_check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://api.x.ai/v1/responses' && $f['lab'][0]['auth_header']==='Authorization'
        && $f['lab'][0]['body']['model']==='grok-4-7' && $f['lab'][0]['body']['reasoning']['effort']==='high' && $f['runner']===[],
        'the xAI call is dispatched to the xAI Responses route with its own key');
    $hold=ai_staff_reserve_amount($xai,'Synthetic system','Synthetic question',$schema,8000);
    v2_check($hold['amount']>0 && $hold['estimate']===true && $hold['estimate_reasons']===['xai_reasoning'] && $hold['no_charge']===false,
        'an xAI hold is marked as an estimate');
    $r=$staff($xai);$row=$last();
    v2_check($r['ok'] && $row['provider']==='xai' && (int)$row['reserve_micro_usd']===$hold['amount'] && (int)$row['cost_micro_usd']===260
        && $row['settled_at']!==null,'an AI staff xAI call holds the estimate and settles at the known cost');

    // ── Version 2, API key: Gemini ──
    v2_use('google');
    $google=ai_resolve_selection([]);
    $r=$ask($google);
    v2_check($r['ok'] && $r['provider']==='google' && $r['auth']==='api_key' && is_int($r['cost_micro_usd']),'a version 2 Gemini answer is accepted and the call succeeds');
    v2_check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro:generateContent'
        && $f['lab'][0]['auth_header']==='x-goog-api-key' && $f['lab'][0]['body']['generationConfig']['maxOutputTokens']===4000,
        'the Gemini call is dispatched to generateContent, with the output allowance cut to the model limit');
    v2_check(ai_provider_catalog()['google']['label']==='Gemini (Google)','the picker names the fourth lab');

    // ── Version 2, API key with no known price ──
    v2_use('unpriced');
    $unpriced=ai_resolve_selection([]);
    $hold=ai_staff_reserve_amount($unpriced,'Synthetic system','Synthetic question',$schema,8000);
    v2_check($hold['estimate']===true && $hold['estimate_reasons']===['unknown_rates'] && $hold['amount']>0,'an unknown price holds the highest reviewed rates as an estimate');
    $r=$staff($unpriced);$row=$last();
    v2_check($r['ok'] && $r['cost_micro_usd']===null && $r['usage']!==null && $row['cost_micro_usd']===null && $row['settled_at']===null
        && (int)$row['reserve_micro_usd']===$hold['amount'],'a call whose cost is unknown keeps its whole hold');

    // ── Subscription with no runner configured: needs setup, never a fallback ──
    v2_use('subscription');
    $plan=ai_resolve_selection([]);
    v2_check($plan['_tenant_ai_auth']==='subscription' && $plan['_tenant_ai_model_info']['rates']===null,'a subscription answer is accepted');
    $public=ai_tenant_readiness(1);
    v2_check(!ai_enabled() && !ai_provider_ready('openai') && $public['ready']===false && $public['status']==='active' && $public['auth']==='subscription'
        && !str_contains(json_encode($public),V2_CONNECTION),'with no runner configured a subscription selection is not ready');
    $r=$ask($plan);
    v2_check($r['ok']===false && $r['reason']==='needs_setup' && $r['rejected_before_inference']===true && $r['usage']===null
        && $r['cost_micro_usd']===null && !isset($r['data']),'the call reports needs_setup');
    v2_check($f['lab']===[] && $f['runner']===[],'nothing was sent to a lab, a house key or a runner');
    $r=$staff($plan);$row=$last();
    v2_check($r['ok']===false && $r['reason']==='needs_setup' && (int)$row['reserve_micro_usd']===0 && (int)$row['cost_micro_usd']===0
        && $row['settled_at']!==null && $row['usage_json']===null,'an AI staff call that needs setup is released at zero');
    foreach([['url'=>'https://runner.example/turn']+V2_RUNNER,['secret'=>'short']+V2_RUNNER,array_diff_key(V2_RUNNER,['app'=>1]),[]] as $bad){
        v2_use('subscription',$bad);
        $r=$ask();
        v2_check(!ai_enabled() && $r['ok']===false && ($r['reason']??null)==='needs_setup' && $f['runner']===[] && $f['lab']===[],
            'a malformed runner setting is the same as none');
    }

    // ── Subscription with this host's runner configured ──
    v2_use('subscription',V2_RUNNER);
    $plan=ai_resolve_selection([]);
    v2_check(ai_enabled() && ai_provider_ready('openai') && ai_tenant_readiness(1)['ready']===true,'with a runner configured the subscription selection is ready');
    $r=$ask($plan);
    v2_check($r['ok'] && $r['data']===['decision'=>'ordinary'] && $r['auth']==='subscription' && $r['cost_micro_usd']===0
        && $r['usage']===['input'=>5200,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>40],'a subscription turn costs 0 and records its tokens');
    v2_check(count($f['runner'])===1 && $f['lab']===[] && $f['runner'][0]['config']===V2_RUNNER
        && $f['runner'][0]['request']['connection']===V2_CONNECTION && $f['runner'][0]['request']['provider']==='openai'
        && $f['runner'][0]['request']['model']==='gpt-6.2-sol' && !isset($f['runner'][0]['request']['api_key']),
        'the turn went to the runner with this host’s own settings and the connection reference, not to a lab');
    v2_check(!str_contains(json_encode($r),V2_CONNECTION) && !str_contains(json_encode($plan),V2_CONNECTION)
        && !str_contains(json_encode($r),V2_RUNNER['secret']),'neither the connection reference nor the runner secret is in a selection or a result');
    $hold=ai_staff_reserve_amount($plan,'system','user',$schema,8000);
    v2_check($hold===['amount'=>0,'no_charge'=>true,'estimate'=>false,'estimate_reasons'=>[]],'a subscription holds nothing');
    $r=$staff($plan);$row=$last();
    v2_check($r['ok'] && (int)$row['reserve_micro_usd']===0 && (int)$row['cost_micro_usd']===0 && $row['settled_at']!==null
        && json_decode($row['usage_json'],true)['input']===5200,'an AI staff subscription turn is recorded at zero cost with its tokens');
    $f['usage']=false;
    $r=$staff($plan);$row=$last();
    v2_check($r['ok'] && $r['usage']===null && $r['cost_micro_usd']===null && $row['cost_micro_usd']===null && $row['usage_json']===null
        && (int)$row['reserve_micro_usd']===0,'a subscription turn with no reported usage stays unknown, never invented');
    $refused=null;
    try{ai_staff_scope($p,$actor,static fn()=>ai_staff_spend_reserve($p,$actor,$v1,'planner',['amount'=>0]));}
    catch(AiStaffRefused $e){$refused=$e->getMessage();}
    v2_check($refused==='ai_spend_unavailable','a zero hold is still refused unless the signed selection has no charge');

    // ── A Claude plan uses the runner too, never the Messages API ──
    v2_use('claude_plan',V2_RUNNER);
    $r=$ask();
    v2_check($r['ok'] && count($f['runner'])===1 && $f['lab']===[] && $f['runner'][0]['request']['provider']==='anthropic','a Claude plan is sent to the runner');

    // ── The auth mode is part of the selection ──
    v2_use('xai',V2_RUNNER);
    $selection=ai_resolve_selection([]);
    $r=$ask(array_replace($selection,['_tenant_ai_auth'=>'subscription']));
    v2_check($r['ok']===false && $r['rejected_before_inference']===true && $f['lab']===[] && $f['runner']===[],'a selection whose auth mode differs from the signed answer is refused before inference');
    $stripped=array_diff_key($selection,['_tenant_ai_auth'=>1,'_tenant_ai_model_info'=>1]);
    $refused=null;try{ai_staff_reserve_amount($stripped,'system','user',$schema,8000);}catch(AiStaffRefused $e){$refused=$e->getMessage();}
    v2_check($refused==='ai_spend_unavailable','a model outside the frozen catalog with no signed description cannot be reserved');
    $refused=null;try{ai_staff_reserve_amount(array_replace($selection,['_tenant_ai_model_info'=>['label'=>'x']]),'system','user',$schema,8000);}
    catch(AiStaffRefused $e){$refused=$e->getMessage();}
    v2_check($refused==='ai_spend_unavailable','a malformed model description cannot be reserved');
});
echo $checks." tenant AI version 2 host checks passed.\n";
