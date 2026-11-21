<?php
/** In-process, signed ID and provider responses. Replace only transport defaults in the private test copy. */
declare(strict_types=1);
function s15_fixture_transports(string $lib):void
{
    foreach(['client'=>['westy_tenant_ai_http','s15_id_http'],'provider'=>['westy_tenant_ai_provider_http','s15_provider_http']] as $file=>[$old,$new]){
        $path=$lib.'/tenant_ai/tenant_ai_'.$file.'.php';
        $source=str_replace("'".$old."'","'".$new."'",file_get_contents($path),$count);
        if($count<1)throw new LogicException('Missing synthetic transport boundary');
        file_put_contents($path,$source);
    }
}
function s15_reset_ai(array $roles=[]):void
{
    $GLOBALS['s15_ai']=['status'=>'active','revision'=>7,'roles'=>$roles,'requests'=>[],'calls'=>[],
        'data'=>['decision'=>'ordinary','reason'=>'Synthetic verification.'],'http'=>200];
    $GLOBALS['CONFIG']['tenant_ai']=['enabled'=>true,'service_secret'=>str_repeat('a',64)];
    $GLOBALS['CONFIG']['ai']=['enabled'=>true,'max_tokens'=>1024,'rate_limit'=>20];
}
function s15_fake_key(string $provider,?string $role):string
{
    return ($provider==='anthropic'?'sk-ant-api-':'sk-').'synthetic-fixture-only-'.($role??'base');
}
function s15_id_http(array $headers,string $body):array
{
    $f=&$GLOBALS['s15_ai'];
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $role=$request['role']??null;
    $f['requests'][]=[$request['action'],$role];
    $headers=array_column(array_map(static fn($h)=>explode(': ',$h,2),$headers),1,0);
    $stamp=$headers['X-8W-AI-Timestamp'];$nonce=$headers['X-8W-AI-Nonce'];$secret=str_repeat('a',64);
    if(!westy_tenant_ai_valid_signature($headers['X-8W-AI-Signature'],'request',$stamp,$nonce,$body,$secret))throw new LogicException('Invalid fixture request');
    $override=in_array($role,$f['roles'],true);
    $reply=['version'=>1,'app'=>'milepost','tenant_id'=>41,'tenant_slug'=>'synthetic','local_tenant_key'=>$request['local_tenant_key'],
        'status'=>$f['status'],'revision'=>$f['revision']];
    if($reply['status']==='active'){
        $reply+=['provider'=>$override?'anthropic':'openai','model'=>$override?'claude-sonnet-5-5':'gpt-6-luna',
            'effort'=>$override?'medium':'low','catalog'=>WESTY_TENANT_AI_CATALOG,'credential_version'=>1,'role_overrides'=>$f['roles']];
        if($role!==null)$reply+=['role'=>$role,'role_source'=>$override?'override':'base','base_provider'=>'openai'];
        if($request['action']==='resolve')$reply['api_key']=s15_fake_key($reply['provider'],$override?$role:null);
    }
    if(isset($f['change_reply']))$reply=($f['change_reply'])($reply,$request);
    $raw=json_encode($reply,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>$raw,'signature'=>westy_tenant_ai_signature('response',$stamp,$nonce,$raw,$secret,200)];
}
function s15_provider_http(array $selection,array $body,bool $countOnly=false):array
{
    $f=&$GLOBALS['s15_ai'];
    $role=($selection['role_source']??null)==='override'?$selection['role']:null;
    $f['calls'][]=['role'=>$selection['role']??null,'provider'=>$selection['provider'],'model'=>$selection['model'],
        'correct_key'=>hash_equals(s15_fake_key($selection['provider'],$role),$selection['api_key'])];
    if(isset($f['during_call']))($f['during_call'])($selection,$body);
    $text=json_encode($f['data'],JSON_THROW_ON_ERROR);
    $reply=['model'=>$selection['model'],'usage'=>['input_tokens'=>100,'output_tokens'=>10,'input_tokens_details'=>['cached_tokens'=>0,'cache_write_tokens'=>0]]];
    if($selection['provider']==='anthropic')$reply+=['stop_reason'=>'end_turn','content'=>[['type'=>'text','text'=>$text]]];
    else $reply+=['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]]]];
    return ['status'=>$f['http'],'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];
}
