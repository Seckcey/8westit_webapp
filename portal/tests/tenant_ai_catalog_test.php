<?php
/** Reviewed catalog, signed resolver and approval compatibility. No database or provider calls. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$root=sys_get_temp_dir().'/mp-ai-catalog-'.bin2hex(random_bytes(8));
mkdir($root.'/portal/lib/tenant_ai',0700,true);mkdir($root.'/portal/config',0700,true);
register_shutdown_function(static function()use($root):void{
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item){if($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);
});
foreach(['bootstrap.php','tenancy.php','automation_approval.php','ai.php','ai_assistant_routing.php','westy_credentials.php',
    'tenant_ai/tenant_ai_client.php','tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_runner.php','tenant_ai/tenant_ai_contract.php'] as $file)
    copy(__DIR__.'/../lib/'.$file,$root.'/portal/lib/'.$file);
file_put_contents($root.'/portal/config/config.php','<?php return '.var_export(['db'=>['host'=>'127.0.0.1','port'=>1,'name'=>'synthetic_unreachable','user'=>'synthetic_unreachable','pass'=>'','charset'=>'utf8mb4']],true).';');
require $root.'/portal/lib/ai.php';
$n=0;
function check(bool $ok,string $label):void{global $n;++$n;if(!$ok)throw new RuntimeException($label);}
function refuses(callable $run):void{try{$run();}catch(InvalidArgumentException){check(true,'invalid selection rejected');return;}throw new RuntimeException('Expected invalid selection');}
$luna=westy_tenant_ai_selection('openai','gpt-6-luna','low');
check($luna===['provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low','catalog'=>'2026-10-04.1'],'existing credential compatibility unchanged');
$sol=westy_tenant_ai_selection('openai','gpt-6.1-sol','medium');
check($sol['catalog']===$luna['catalog'] && WESTY_TENANT_AI_CATALOG_REVIEW==='2026-11-20.1','additive review edition separate from credentials');
foreach(['gpt-6.1','gpt-6.1-sol-latest','new-unreviewed-model'] as $id)refuses(fn()=>westy_tenant_ai_selection('openai',$id,'medium'));
refuses(fn()=>westy_tenant_ai_selection('openai','gpt-6.1-sol','ultra'));
check(westy_tenant_ai_cost($sol,['input'=>200,'cached_input'=>60,'cache_write'=>40,'cache_write_1h'=>0,'output'=>30])===806,'standard Sol rates include cache writes and reads');
check(westy_tenant_ai_reserve($sol,1000,100)===3500,'reservation uses maximum billable input rate');
check(westy_tenant_ai_cost(westy_tenant_ai_selection('anthropic','claude-sonnet-5-5','medium'),
    ['input'=>0,'cached_input'=>1000000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>0])===100000,'Sonnet cache reads use the reviewed five-percent rate');
$body=westy_tenant_ai_body($sol,'Synthetic system',[['role'=>'user','content'=>[['type'=>'text','text'=>'Synthetic question']]]],
    ['stream'=>true,'tools'=>[['name'=>'desktop_observe','description'=>'Observe authorized desktop','input_schema'=>['type'=>'object','properties'=>new stdClass()]]],
     'schema'=>['type'=>'object','properties'=>new stdClass(),'additionalProperties'=>false]]);
check($body['model']==='gpt-6.1-sol' && $body['reasoning']['effort']==='medium','exact provider API model and effort');
check($body['stream']===true && $body['tools'][0]['type']==='function' && $body['text']['format']['type']==='json_schema','same streaming typed-tool and structured-output transport');
check($body['store']===false && $body['service_tier']==='default' && $body['parallel_tool_calls']===false,'existing provider execution policy unchanged');

$fixture=['status'=>'active','revision'=>4,'provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low','credential_version'=>1,'catalog'=>'2026-10-04.1'];
$transport=static function(array $headers,string $body)use(&$fixture):array{
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);$parsed=[];
    foreach($headers as $header){[$key,$value]=explode(': ',$header,2);$parsed[$key]=$value;}
    $data=['version'=>1,'app'=>'milepost','local_tenant_key'=>'17','tenant_id'=>99,'tenant_slug'=>'synthetic-msp']+$fixture;
    if($request['action']==='resolve')$data['api_key']='sk-'.str_repeat('synthetic',8);
    $raw=json_encode($data,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>$raw,'signature'=>westy_tenant_ai_signature('response',$parsed['X-8W-AI-Timestamp'],$parsed['X-8W-AI-Nonce'],$raw,str_repeat('a',64),200)];
};
$config=['enabled'=>true,'service_secret'=>str_repeat('a',64)];
$resolved=westy_tenant_ai_resolve($config,'milepost','17','status',4,$transport);
check($resolved['status']==='active' && $resolved['revision']===4 && $resolved['model']==='gpt-6-luna','existing signed revision4 remains resolvable');
check(!isset($resolved['api_key']),'status cannot expose credential');
$fixture['model']='gpt-6.1-sol';$fixture['effort']='medium';
check(westy_tenant_ai_resolve($config,'milepost','17','resolve',4,$transport)['model']==='gpt-6.1-sol','new choice resolves only after signed ID selection');
check(westy_tenant_ai_resolve($config,'milepost','18','resolve',4,$transport)['status']==='unavailable','cross-tenant signed response rejected');
check(westy_tenant_ai_resolve($config,'milepost','17','resolve',5,$transport)['status']==='revision_changed','stale requested revision rejected');
$fixture['model']='new-unreviewed-model';
check(westy_tenant_ai_resolve($config,'milepost','17','resolve',4,$transport)['status']==='unavailable','unknown model never becomes executable through signed discovery');

$material=['provider'=>'openai','model'=>'gpt-6-luna','tenant_ai_effort'=>'low','system_prompt'=>'Original system prompt',
    'diag_prompt'=>'Original diagnostic prompt','script_types'=>['powershell','bash']];
$fingerprint=ai_assistant_fingerprint($material);
$history=[['id'=>61,'fingerprint'=>$fingerprint,'decision'=>'approved']];
check(automation_approval_resolve($history,ai_assistant_fingerprint($material))===MP_APPROVAL_APPROVED,'unchanged current material keeps genuine approval');
$next=array_replace($material,['model'=>'gpt-6.1-sol','tenant_ai_effort'=>'medium']);
check(ai_assistant_fingerprint($next)!==$fingerprint,'model change has a different material fingerprint');
check(ai_assistant_prior_approval_same_behavior($history,$next),'existing explicit activation provenance can recognize unchanged non-provider behavior');
foreach(['system_prompt','diag_prompt'] as $key){$changed=$next;$changed[$key].=' changed';
    check(!ai_assistant_prior_approval_same_behavior($history,$changed),'changed '.$key.' requires genuine new review');}
$changed=$next;$changed['script_types'][]='python';
check(!ai_assistant_prior_approval_same_behavior($history,$changed),'script authority change invalidates prior approval');
$rejected=$history;$rejected[]=['id'=>62,'fingerprint'=>$fingerprint,'decision'=>'rejected'];
check(!ai_assistant_prior_approval_same_behavior($rejected,$next),'catalog cannot carry rejected approval');
check($history===[['id'=>61,'fingerprint'=>$fingerprint,'decision'=>'approved']],'compatibility proofs do not fabricate decisions');
echo "tenant_ai_catalog_test: $n checks passed\n";
