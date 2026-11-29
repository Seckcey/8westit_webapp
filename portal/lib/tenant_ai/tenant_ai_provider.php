<?php
/** Fixed provider transports for an already-resolved tenant credential. Never log payloads. */
declare(strict_types=1);
require_once __DIR__.'/tenant_ai_contract.php';
require_once __DIR__.'/tenant_ai_runner.php';

/** The provider registry: one fixed endpoint per lab and the wire shape it speaks. `capabilities` is what this
 * adapter can carry, whatever a model claims. `count_url` is the lab's input-count endpoint; where a lab has none,
 * `image_tokens` is the allowance held for each image (an estimate, not the lab's published figure). */
function westy_tenant_ai_providers(): array
{
    return [
        'openai'=>['label'=>'OpenAI','wire'=>'responses','url'=>'https://api.openai.com/v1/responses',
            'count_url'=>'https://api.openai.com/v1/responses/input_tokens','capabilities'=>WESTY_TENANT_AI_CAPABILITIES],
        'anthropic'=>['label'=>'Claude (Anthropic)','wire'=>'messages','url'=>'https://api.anthropic.com/v1/messages',
            'count_url'=>'https://api.anthropic.com/v1/messages/count_tokens','capabilities'=>WESTY_TENANT_AI_CAPABILITIES],
        // xAI speaks the Responses shape. It takes PDFs only as uploaded files, which this adapter never creates.
        'xai'=>['label'=>'Grok (xAI)','wire'=>'responses','url'=>'https://api.x.ai/v1/responses','count_url'=>null,
            'capabilities'=>['text','structured','tools','stream','image'],'image_tokens'=>8192],
        // Gemini Developer API, not Vertex. The model id is part of the path. Streaming is not adapted yet.
        'google'=>['label'=>'Gemini (Google)','wire'=>'gemini','url'=>'https://generativelanguage.googleapis.com/v1beta/models/',
            'count_url'=>'https://generativelanguage.googleapis.com/v1beta/models/','capabilities'=>['text','structured','tools','image','pdf']],
    ];
}

/** The checked selection plus how it is reached. A subscription goes to the runner whatever the lab; its turn is
 * never streamed and takes no PDF. Effective capabilities are the model's, cut to what the adapter can carry. */
function westy_tenant_ai_route(array $selection): array
{
    $selected=westy_tenant_ai_selected($selection);
    $spec=westy_tenant_ai_providers()[$selected['provider']];
    if($selected['auth']==='subscription')$spec=['wire'=>'runner','url'=>null,'count_url'=>null,
        'capabilities'=>['text','structured','tools','image'],'image_tokens'=>8192]+$spec;
    return $selected+['wire'=>$spec['wire'],'spec'=>$spec,
        'capabilities'=>array_values(array_intersect($selected['model_info']['capabilities'],$spec['capabilities']))];
}

/** Server-created content only; URLs and provider file IDs are deliberately unsupported. */
function westy_tenant_ai_content(array $parts,string $wire,string $role='user'): array
{
    $wire=['openai'=>'responses','xai'=>'responses','anthropic'=>'messages','google'=>'gemini'][$wire]??$wire;
    $out=[];
    foreach($parts as $part){
        $type=$part['type']??null;
        if($type==='text' && is_string($part['text']??null)){
            $out[]=match($wire){
                'responses'=>['type'=>$role==='assistant'?'output_text':'input_text','text'=>$part['text']],
                'gemini'=>['text'=>$part['text']],
                default=>['type'=>'text','text'=>$part['text']],
            };
            continue;
        }
        if($role!=='user' || !in_array($type,['image','pdf'],true))throw new InvalidArgumentException('invalid_content');
        $mime=$part['media_type']??null;$data=$part['data']??null;
        if(!is_string($mime) || !is_string($data) || strlen($data)>8388608
            || ($type==='image' && !in_array($mime,['image/png','image/jpeg','image/webp'],true))
            || ($type==='pdf' && $mime!=='application/pdf') || base64_decode($data,true)===false)
            throw new InvalidArgumentException('invalid_content');
        $out[]=match($wire){
            'responses'=>$type==='image'?['type'=>'input_image','image_url'=>'data:'.$mime.';base64,'.$data,'detail'=>'auto']
                :['type'=>'input_file','filename'=>'document.pdf','file_data'=>'data:application/pdf;base64,'.$data],
            'gemini'=>['inlineData'=>['mimeType'=>$mime,'data'=>$data]],
            'runner'=>['type'=>$type,'media_type'=>$mime,'data'=>$data],
            default=>['type'=>$type==='image'?'image':'document','source'=>['type'=>'base64','media_type'=>$mime,'data'=>$data]],
        };
    }
    if($out===[])throw new InvalidArgumentException('invalid_content');
    return $out;
}

/** Gemini 3 and later. Two things exist only there: media inside a function result, and a JSON schema in the
 * same request as function declarations. */
function westy_tenant_ai_gemini_series(string $model): bool
{
    return preg_match('/\Agemini-(?:[3-9]|[1-9][0-9])(?:[.-]|\z)/D',$model)===1;
}

/** One function call in a Gemini reply part, or null. Gemini 3 and later give each call an id; where there is none,
 * or it is not a safe token, a stable one is derived so the tool result can be matched to its call. */
function westy_tenant_ai_gemini_call(mixed $part): ?array
{
    $part=json_decode(json_encode($part,JSON_THROW_ON_ERROR),true,34,JSON_THROW_ON_ERROR);
    $call=is_array($part)?($part['functionCall']??null):null;
    if($call===null)return null;
    $wireId=is_array($call)?($call['id']??null):null;$name=is_array($call)?($call['name']??null):null;
    $arguments=is_array($call)?($call['args']??[]):null;
    if(!is_string($name) || !is_array($arguments) || ($wireId!==null && !is_string($wireId)))throw new RuntimeException('invalid');
    $id=$wireId!==null && preg_match('/\A[a-zA-Z0-9_-]{1,200}\z/D',$wireId)===1?$wireId
        :'call_'.substr(hash('sha256',json_encode([$wireId,$name,$arguments],JSON_THROW_ON_ERROR)),0,24);
    return ['id'=>$id,'wire_id'=>$wireId,'name'=>$name,'arguments'=>$arguments];
}

/** Private replay records originate only from this parser, never from browser request bodies. */
function westy_tenant_ai_messages(array $messages,array $selection): array
{
    $route=westy_tenant_ai_route($selection);$wire=$route['wire'];$provider=$route['provider'];$out=[];$calls=[];
    if($messages===[] || count($messages)>100)throw new InvalidArgumentException('invalid_messages');
    foreach($messages as $message){
        if(($message['role']??null)==='provider'){
            foreach(['provider','model','effort','revision','credential_version'] as $field){
                if(!array_key_exists($field,$message) || $message[$field]!==($selection[$field]??null))
                    throw new InvalidArgumentException('conversation_configuration_changed');
            }
            // A record made before auth modes existed is an API-key record.
            if(($message['auth']??'api_key')!==$route['auth'])throw new InvalidArgumentException('conversation_configuration_changed');
            if(!is_array($message['output']??null))throw new InvalidArgumentException('invalid_messages');
            if($wire==='responses')array_push($out,...$message['output']);
            elseif($wire==='gemini'){
                foreach($message['output'] as $part){
                    try{$call=westy_tenant_ai_gemini_call($part);}catch(Throwable){throw new InvalidArgumentException('invalid_messages');}
                    if($call!==null)$calls[$call['id']]=$call;
                }
                $out[]=['role'=>'model','parts'=>$message['output']];
            }
            elseif($wire==='runner')$out[]=westy_tenant_ai_runner_replay($message['output']);
            else $out[]=['role'=>'assistant','content'=>$message['output']];
        }elseif(($message['role']??null)==='tool'){
            $id=$message['call_id']??null;$failed=($message['is_error']??false)===true;
            if(!is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,200}\z/D',$id)!==1)throw new InvalidArgumentException('invalid_tool_result');
            $content=westy_tenant_ai_content($message['content']??[],$wire);
            if($wire==='responses' && $provider==='openai')$out[]=['type'=>'function_call_output','call_id'=>$id,'output'=>$content];
            elseif($wire==='responses'){
                // xAI documents a text result only; images follow as the next user input.
                $text=[];$media=[];
                foreach($content as $part){if($part['type']==='input_text')$text[]=$part['text'];else $media[]=$part;}
                $out[]=['type'=>'function_call_output','call_id'=>$id,'output'=>$text===[]?'See the attached image.':implode("\n",$text)];
                if($media!==[])$out[]=['role'=>'user','content'=>$media];
            }elseif($wire==='gemini'){
                // Gemini matches a result to its call by function name, and by id where the call had one.
                $call=$calls[$id]??null;$text=[];$media=[];
                if($call===null)throw new InvalidArgumentException('invalid_tool_result');
                foreach($content as $part){if(isset($part['text']))$text[]=$part['text'];else $media[]=$part;}
                $response=['name'=>$call['name'],'response'=>[$failed?'error':'output'=>implode("\n",$text)]];
                if($call['wire_id']!==null)$response=['id'=>$call['wire_id']]+$response;
                // Gemini takes a tool's image or PDF as parts nested in the function result, from Gemini 3 on.
                if($media!==[]){
                    if(!westy_tenant_ai_gemini_series($route['model']))throw new InvalidArgumentException('unsupported_request');
                    $response['parts']=$media;
                }
                $out[]=['role'=>'user','parts'=>[['functionResponse'=>$response]]];
            }elseif($wire==='runner'){
                // The runner takes an image on a user message only, so a tool's image follows its text result.
                $text=[];$media=[];
                foreach($content as $part){if($part['type']==='text')$text[]=$part;else $media[]=$part;}
                $out[]=['role'=>'tool','call_id'=>$id,'is_error'=>$failed,
                    'content'=>$text===[]?[['type'=>'text','text'=>'See the attached image.']]:$text];
                if($media!==[])$out[]=['role'=>'user','content'=>$media];
            }
            else $out[]=['role'=>'user','content'=>[['type'=>'tool_result','tool_use_id'=>$id,'content'=>$content,'is_error'=>$failed]]];
        }else{
            $role=$message['role']??null;
            if(!in_array($role,['user','assistant'],true))throw new InvalidArgumentException('invalid_messages');
            $content=westy_tenant_ai_content($message['content']??[],$wire,$role);
            $out[]=$wire==='gemini'?['role'=>$role==='assistant'?'model':'user','parts'=>$content]:['role'=>$role,'content'=>$content];
        }
    }
    return $out;
}

function westy_tenant_ai_body(array $selection,string $system,array $messages,array $options=[]): array
{
    $route=westy_tenant_ai_route($selection);$wire=$route['wire'];$provider=$route['provider'];
    $model=$route['model'];$effort=$route['effort'];
    $limit=$options['max_output_tokens']??4000;
    if(!is_int($limit) || $limit<1 || $limit>WESTY_TENANT_AI_MAX_OUTPUT_TOKENS || strlen($system)>100000)throw new InvalidArgumentException('invalid_budget');
    // A model that allows less output than the caller asked for is asked for what it allows.
    $limit=min($limit,westy_tenant_ai_limits($selection)['max_output_tokens']);
    // A model is never asked for something its answer says it cannot do, and nothing is quietly left out instead.
    $can=static fn(string $capability):bool=>in_array($capability,$route['capabilities'],true);
    if((!empty($options['tools']) && !$can('tools')) || (isset($options['schema']) && !$can('structured'))
        || (($options['stream']??false)===true && !$can('stream')))throw new InvalidArgumentException('unsupported_request');
    foreach($messages as $message){
        foreach(is_array($message['content']??null)?$message['content']:[] as $part){
            $type=is_array($part)?($part['type']??null):null;
            if(in_array($type,['image','pdf'],true) && !$can($type))throw new InvalidArgumentException('unsupported_request');
        }
    }
    // Gemini combines a JSON schema with function declarations only from Gemini 3 on.
    if($wire==='gemini' && !empty($options['tools']) && isset($options['schema']) && !westy_tenant_ai_gemini_series($model))
        throw new InvalidArgumentException('unsupported_request');
    $input=westy_tenant_ai_messages($messages,$selection);
    $format=isset($options['schema'])?['type'=>'json_schema','name'=>'westy_reply','strict'=>true,'schema'=>$options['schema']]:null;
    if($wire==='responses' && $provider==='openai'){
        $body=['model'=>$model,'instructions'=>$system,'input'=>$input,'max_output_tokens'=>$limit,
            'reasoning'=>['effort'=>$effort],'store'=>false,'background'=>false,'service_tier'=>'default',
            'include'=>['reasoning.encrypted_content']];
        // A model with no effort control is not a reasoning model: it takes neither field.
        if($effort==='')unset($body['reasoning'],$body['include']);
        if($format!==null)$body['text']=['format'=>$format];
    }elseif($wire==='responses'){
        if($system!=='')array_unshift($input,['role'=>'system','content'=>$system]);
        $body=['model'=>$model,'input'=>$input,'max_output_tokens'=>$limit,'store'=>false,'include'=>['reasoning.encrypted_content']];
        if($effort!=='')$body['reasoning']=['effort'=>$effort];
        if($format!==null)$body['text']=['format'=>$format];
    }elseif($wire==='gemini'){
        // The model id is in the path. Gemini counts thinking inside maxOutputTokens.
        $config=['maxOutputTokens'=>$limit];
        if($effort!=='')$config['thinkingConfig']=['thinkingLevel'=>$effort];
        if(isset($options['schema'])){$config['responseMimeType']='application/json';$config['responseJsonSchema']=$options['schema'];}
        $body=['contents'=>$input,'generationConfig'=>$config];
        if($system!=='')$body['systemInstruction']=['parts'=>[['text'=>$system]]];
    }elseif($wire==='runner'){
        // The connection reference is a credential and is added by the runner transport, never by this builder.
        $body=['provider'=>$provider,'model'=>$model,'effort'=>$effort,'system'=>$system,'messages'=>$input,'max_output_tokens'=>$limit];
        if(isset($options['schema']))$body['schema']=$options['schema'];
    }else{
        $body=['model'=>$model,'system'=>$system,'messages'=>$input,'max_tokens'=>$limit,'service_tier'=>'standard_only'];
        if($effort!==''){
            $body['thinking']=['type'=>'adaptive'];$body['output_config']=['effort'=>$effort];
        }
        if(isset($options['schema']))$body['output_config']['format']=['type'=>'json_schema','schema'=>$options['schema']];
    }
    if(!empty($options['tools'])){
        if(!is_array($options['tools']) || count($options['tools'])>64)throw new InvalidArgumentException('invalid_tools');
        $declarations=[];
        foreach($options['tools'] as $tool){
            if(!is_string($tool['name']??null) || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D',$tool['name'])!==1
                || !is_string($tool['description']??null) || !is_array($tool['input_schema']??null))throw new InvalidArgumentException('invalid_tools');
            if($wire==='responses'){
                $function=['type'=>'function','name'=>$tool['name'],'description'=>$tool['description'],'parameters'=>$tool['input_schema']];
                // xAI treats every function as strict and documents no switch for it.
                $body['tools'][]=$provider==='openai'?$function+['strict'=>false]:$function;
            }elseif($wire==='gemini')$declarations[]=['name'=>$tool['name'],'description'=>$tool['description'],'parametersJsonSchema'=>$tool['input_schema']];
            elseif($wire==='runner')$body['tools'][]=['name'=>$tool['name'],'description'=>$tool['description'],'input_schema'=>$tool['input_schema']];
            else $body['tools'][]=$tool;
        }
        if($wire==='responses')$body['parallel_tool_calls']=false;
        // Gemini has no switch for one call at a time; the parser keeps the first call of a turn.
        elseif($wire==='gemini')$body['tools']=[['functionDeclarations'=>$declarations]];
        elseif($wire==='messages')$body['tool_choice']=['type'=>'auto','disable_parallel_tool_use'=>true];
    }
    if(($options['stream']??false)===true)$body['stream']=true;
    if(strlen(json_encode($body,JSON_THROW_ON_ERROR))>12582912)throw new InvalidArgumentException('input_limit');
    return $body;
}

/** Text uses a conservative byte bound. Media is counted by the selected provider where it has a counting
 * endpoint, including extracted PDF text/pages; compressed file size is never a token estimate. Where there is
 * no such endpoint, each image holds a fixed allowance and a PDF is refused. */
function westy_tenant_ai_input_bound(array $selection,array $body,?callable $counter=null,int $limit=200000): int
{
    if($limit<1 || $limit>200000)throw new RuntimeException('input_limit');
    $route=westy_tenant_ai_route($selection);$wire=$route['wire'];$spec=$route['spec'];
    $limit=min($limit,westy_tenant_ai_limits($selection)['max_input_tokens']);
    $media=['parts'=>0,'bytes'=>0,'pdf'=>false];
    $find=static function(mixed $value)use(&$find,&$media):void {
        if(is_object($value))$value=get_object_vars($value);
        if(!is_array($value))return;
        $type=$value['type']??null;$inline=$value['inlineData']??null;
        if(is_object($inline))$inline=get_object_vars($inline);
        if(is_array($inline) || (is_string($type) && in_array($type,['input_image','input_file','image','document','pdf'],true))){
            $data=is_array($inline)?($inline['data']??''):($value['image_url']??$value['file_data']??$value['data']??$value['source']['data']??'');
            ++$media['parts'];$media['bytes']+=is_string($data)?strlen($data):0;
            if(in_array($type,['input_file','document','pdf'],true) || (is_array($inline) && ($inline['mimeType']??null)==='application/pdf'))$media['pdf']=true;
            return;
        }
        foreach($value as $child)$find($child);
    };
    $find($body);
    $bytes=strlen(json_encode($body,JSON_THROW_ON_ERROR));
    if($media['parts']===0)$bound=$bytes+2048;
    elseif($spec['count_url']!==null){
        $keys=match($wire){
            'responses'=>['model','input','instructions','tools','tool_choice','text','reasoning','parallel_tool_calls'],
            'gemini'=>['contents','systemInstruction','tools','generationConfig'],
            default=>['model','messages','system','tools','tool_choice','thinking','output_config'],
        };
        $countBody=array_intersect_key($body,array_flip($keys));
        if($wire==='gemini')$countBody=['generateContentRequest'=>['model'=>'models/'.$route['model']]+$countBody];
        $response=($counter??static fn(array $s,array $b):array=>westy_tenant_ai_provider_http($s,$b,true))($selection,$countBody);
        if(($response['status']??0)!==200 || !is_string($response['body']??null))throw new RuntimeException('input_count_unavailable');
        $count=json_decode($response['body'],true,16,JSON_THROW_ON_ERROR)[$wire==='gemini'?'totalTokens':'input_tokens']??null;
        if(!is_int($count) || $count<0 || $count>200000)throw new RuntimeException('input_limit');
        // Claude documents a small difference between estimate and final count.
        $bound=$count+max(2048,(int)ceil($count*.05));
    }else{
        if($media['pdf'] || !is_int($spec['image_tokens']??null))throw new RuntimeException('input_count_unavailable');
        $bound=max(0,$bytes-$media['bytes'])+$media['parts']*$spec['image_tokens']+2048;
    }
    if($bound>$limit)throw new RuntimeException('input_limit');
    return $bound;
}

/** Counts are disjoint. OpenAI, xAI and Gemini report input that includes cache reads (and OpenAI cache writes);
 * Anthropic input excludes them. Reasoning is billed as output wherever a lab reports it apart from the visible reply. */
function westy_tenant_ai_usage(string $provider,mixed $usage): ?array
{
    if(!is_array($usage))return null;
    $write1h=0;
    if($provider==='google'){
        $prompt=$usage['promptTokenCount']??null;$cached=$usage['cachedContentTokenCount']??0;$tool=$usage['toolUsePromptTokenCount']??0;
        $reply=$usage['candidatesTokenCount']??0;$thoughts=$usage['thoughtsTokenCount']??0;$total=$usage['totalTokenCount']??null;
        foreach([$prompt,$cached,$tool,$reply,$thoughts,$total??0] as $n)if(!is_int($n) || $n<0 || $n>4000000)return null;
        if($cached>$prompt)return null;
        // The total settles whether thinking was counted inside the reply; the larger reading is charged.
        $input=$prompt-$cached+$tool;$write=0;$output=max($reply+$thoughts,$total===null?0:$total-$prompt-$tool);
    }elseif($provider==='xai'){
        $input=$usage['input_tokens']??null;$output=$usage['output_tokens']??null;$total=$usage['total_tokens']??null;
        $cached=$usage['input_tokens_details']['cached_tokens']??0;$write=0;
        foreach([$input,$output,$cached,$total??0] as $n)if(!is_int($n) || $n<0 || $n>4000000)return null;
        if($cached>$input)return null;
        if($total!==null)$output=max($output,$total-$input);
        $input-=$cached;
    }else{
        $input=$usage['input_tokens']??null;$output=$usage['output_tokens']??null;
        $cached=$provider==='openai'?($usage['input_tokens_details']['cached_tokens']??null):($usage['cache_read_input_tokens']??0);
        $write=$provider==='openai'?($usage['input_tokens_details']['cache_write_tokens']??null):($usage['cache_creation_input_tokens']??0);
        foreach([$input,$output,$cached,$write] as $n)if(!is_int($n) || $n<0 || $n>2000000)return null;
        if($provider==='openai'){
            if($cached+$write>$input)return null;$input-=$cached+$write;
        }elseif($write>0){
            $write1h=$usage['cache_creation']['ephemeral_1h_input_tokens']??null;
            $write5m=$usage['cache_creation']['ephemeral_5m_input_tokens']??null;
            if(!is_int($write1h) || !is_int($write5m) || $write1h<0 || $write5m<0 || $write1h+$write5m!==$write)return null;
            $write=$write5m;
        }
    }
    foreach([$input,$cached,$write,$output] as $n)if($n<0 || $n>2000000)return null;
    return ['input'=>$input,'cached_input'=>$cached,'cache_write'=>$write,'cache_write_1h'=>$write1h,'output'=>$output];
}

/** Closed projections: a provider-supplied string is reported only when it is in these lists, never reflected. */
const WESTY_TENANT_AI_ERROR_TYPES=['invalid_request_error','authentication_error','permission_error','not_found_error','request_too_large',
    'rate_limit_error','api_error','overloaded_error','server_error','insufficient_quota','billing_error','timeout_error'];
const WESTY_TENANT_AI_ERROR_CODES=['model_not_found','invalid_api_key','insufficient_quota','rate_limit_exceeded','unsupported_parameter',
    'unsupported_value','unknown_parameter','invalid_value','invalid_type','missing_required_parameter','context_length_exceeded','server_error'];
/** Request fields emitted by westy_tenant_ai_body; tools/input/messages may carry one bounded array index. */
const WESTY_TENANT_AI_ERROR_PARAMS=['model','instructions','input','max_output_tokens','reasoning','reasoning.effort','store','background',
    'service_tier','include','text','tools','parallel_tool_calls','stream','system','messages','max_tokens','thinking','output_config',
    'output_config.effort','tool_choice'];

function westy_tenant_ai_stream_error_param(string $param): ?string
{
    if(in_array($param,WESTY_TENANT_AI_ERROR_PARAMS,true))return $param;
    if(preg_match('/\A(tools|input|messages)\[([0-9]{1,3})\](?:[.\[][A-Za-z0-9_.\[\]-]{0,120})?\z/D',$param,$match)===1)return $match[1].'['.(int)$match[2].']';
    return null;
}

/** The content-free part of a lab's error document: its type, machine code and parameter, each from a closed list. */
function westy_tenant_ai_provider_error(mixed $json): array
{
    $error=is_array($json)?($json['error']??null):null;$known=[];
    if(!is_array($error))return [];
    foreach(['type'=>WESTY_TENANT_AI_ERROR_TYPES,'code'=>WESTY_TENANT_AI_ERROR_CODES] as $field=>$allowed)
        if(is_string($error[$field]??null))$known[$field]=in_array($error[$field],$allowed,true)?$error[$field]:'unclassified';
    if(is_string($error['param']??null))$known['param']=westy_tenant_ai_stream_error_param($error['param'])??'unclassified';
    return $known===[]?[]:['provider_error'=>$known];
}

/** xAI and Gemini report a wrong key as a plain bad request; both shapes were read from the live services. */
function westy_tenant_ai_refused_key(string $provider,int $http,mixed $error): bool
{
    if($http!==400 || !is_array($error))return false;
    if($provider==='xai')return is_string($error['error']??null) && stripos($error['error'],'api key')!==false;
    if($provider!=='google' || !is_array($error['error']??null) || !is_array($error['error']['details']??null))return false;
    foreach($error['error']['details'] as $detail)if(is_array($detail) && ($detail['reason']??null)==='API_KEY_INVALID')return true;
    return false;
}

/** The reply must name the selected model. OpenAI and Anthropic echo it exactly. xAI and Gemini may answer an
 * alias with its dated or numbered version, which is accepted; a different model never is. */
function westy_tenant_ai_model_echo(array $route,mixed $echo): bool
{
    if(!is_string($echo))return false;
    if($route['wire']==='gemini' && str_starts_with($echo,'models/'))$echo=substr($echo,7);
    if($echo===$route['model'])return true;
    return in_array($route['provider'],['xai','google'],true) && str_starts_with($echo,$route['model'])
        && preg_match('/\A(?:-(?:[0-9]{1,8}|preview|latest|exp))+\z/D',substr($echo,strlen($route['model'])))===1;
}

function westy_tenant_ai_parse(array $selection,int $http,array $json,?array $replayOutput=null): array
{
    $error=['ok'=>false,'reason'=>match($http){401,403=>'credentials_refused',404=>'model_unavailable',429=>'quota_unavailable',default=>'provider_unavailable'},'usage'=>null];
    if($http!==200)return $error;
    $route=westy_tenant_ai_route($selection);$wire=$route['wire'];$provider=$route['provider'];$model=$route['model'];
    // A provider must return the selected exact model, not an unreviewed substitute.
    if(!westy_tenant_ai_model_echo($route,$wire==='gemini'?($json['modelVersion']??null):($json['model']??null)))
        return ['ok'=>false,'reason'=>'provider_model_mismatch','usage'=>null];
    $usage=westy_tenant_ai_usage($provider,$wire==='gemini'?($json['usageMetadata']??null):($json['usage']??null));
    // Only a version 2 answer names its auth mode; a version 1 result is exactly as before.
    $auth=array_key_exists('auth',$selection)?['auth'=>$route['auth']]:[];
    $receipt=['usage'=>$usage,'provider'=>$provider,'model'=>$model,
        'cost_micro_usd'=>$usage===null?null:westy_tenant_ai_cost($selection,$usage)]+$auth;
    $output=match($wire){'responses'=>$json['output']??null,'gemini'=>$json['candidates'][0]['content']['parts']??null,default=>$json['content']??null};
    $complete=match($wire){
        'responses'=>($json['status']??null)==='completed',
        'gemini'=>($json['candidates'][0]['finishReason']??null)==='STOP',
        default=>in_array($json['stop_reason']??null,['end_turn','tool_use'],true),
    };
    if(!is_array($output) || !$complete)return ['ok'=>false,'reason'=>'provider_incomplete']+$receipt;
    $text='';$calls=[];$replayOutput??=$output;
    try{
        foreach($output as $index=>$item){
            $type=$item['type']??null;
            if($wire==='gemini'){
                $call=westy_tenant_ai_gemini_call($item);
                if($call!==null){
                    // Gemini may ask for several functions at once. Tools run one at a time here, so the first
                    // call is kept and the rest are left out of the replay; the model asks again if it needs them.
                    if($calls===[])$calls[]=['id'=>$call['id'],'name'=>$call['name'],'arguments'=>$call['arguments']];
                    else unset($replayOutput[$index]);
                }elseif(is_string($item['text']??null) && ($item['thought']??false)!==true)$text.=$item['text'];
            }elseif($wire==='responses' && $type==='message'){
                foreach($item['content']??[] as $part){
                    if(($part['type']??null)==='refusal')throw new RuntimeException('refused');
                    if(($part['type']??null)==='output_text')$text.=$part['text'];
                }
            }elseif($wire==='messages' && $type==='text')$text.=$item['text'];
            elseif(($wire==='responses' && $type==='function_call') || ($wire==='messages' && $type==='tool_use')){
                $id=$wire==='responses'?($item['call_id']??null):($item['id']??null);$name=$item['name']??null;
                $args=$wire==='responses'?json_decode($item['arguments']??'',true,32,JSON_THROW_ON_ERROR)
                    :json_decode(json_encode($item['input']??null,JSON_THROW_ON_ERROR),true,32,JSON_THROW_ON_ERROR);
                if(!is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,200}\z/D',$id)!==1 || !is_string($name)
                    || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D',$name)!==1 || !is_array($args))throw new RuntimeException('invalid');
                $calls[]=['id'=>$id,'name'=>$name,'arguments'=>$args];
            }
        }
        if($calls!==[] && preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D',$calls[0]['name'])!==1)throw new RuntimeException('invalid');
        if(strlen($text)>262144 || !mb_check_encoding($text,'UTF-8') || count($calls)>1 || ($text==='' && $calls===[]))throw new RuntimeException('invalid');
    }catch(Throwable){return ['ok'=>false,'reason'=>'provider_invalid']+$receipt;}
    // Dispatch arguments are normalized arrays; private replay retains the
    // provider's original JSON objects and arrays, including an empty input {}.
    // Only Gemini's parts are renumbered, after a parallel call was left out. Every other record keeps its keys.
    $replay=['role'=>'provider','output'=>array_map(static fn(mixed $item):mixed=>is_object($item)?get_object_vars($item):$item,
        $wire==='gemini'?array_values($replayOutput):$replayOutput)];
    foreach(['provider','model','effort','revision','credential_version'] as $field)$replay[$field]=$selection[$field]??null;
    return ['ok'=>true,'text'=>$text,'tool_calls'=>$calls,'continuation'=>$replay+$auth,'usage'=>$usage,
        'provider'=>$provider,'model'=>$model,'cost_micro_usd'=>$usage===null?null:westy_tenant_ai_cost($selection,$usage)]+$auth;
}

/** True when the resolved answer carries what its auth mode needs to dispatch: a well-formed API key, or a runner
 * connection plus this host's own runner configuration (or a test transport). */
function westy_tenant_ai_dispatchable(array $selection,array $options=[],bool $transport=false): bool
{
    if(($selection['status']??null)!=='active')return false;
    if(westy_tenant_ai_auth($selection)==='subscription')return array_key_exists('model_info',$selection)
        && westy_tenant_ai_runner_connection($selection['runner']??null)
        && ($transport || westy_tenant_ai_runner_config($options['runner']??null));
    return !isset($selection['runner']) && westy_tenant_ai_api_key($selection['provider']??'',$selection['api_key']??null);
}

/** No retries: a lost response may already have been billed. Fixed transport, standard tier. */
function westy_tenant_ai_complete(array $selection,string $system,array $messages,array $options=[],?callable $transport=null): array
{
    try{
        if(!westy_tenant_ai_dispatchable($selection,$options,$transport!==null))return ['ok'=>false,'reason'=>'needs_setup','usage'=>null];
        $route=westy_tenant_ai_route($selection);
        $body=westy_tenant_ai_body($selection,$system,$messages,$options);
        westy_tenant_ai_input_bound($selection,$body,$options['count_transport']??null,$options['max_input_tokens']??200000);
        if($route['wire']==='runner')return westy_tenant_ai_runner_turn($selection,$body,$options['runner']??null,$transport);
        $response=($transport??'westy_tenant_ai_provider_http')($selection,$body);
        if(!is_string($response['body']??null) || strlen($response['body'])>4194304)return ['ok'=>false,'reason'=>'provider_unavailable','usage'=>null];
        $http=(int)($response['status']??0);
        if(array_key_exists('auth',$selection) && $http!==200 && $http>=100 && $http<=599){
            // A version 2 refusal is named by its status, with the same content-free diagnostics a failed stream
            // carries. The lab's message, body and headers are never returned. A version 1 selection takes the
            // path below, whose outcomes and result shapes have not changed.
            $document=json_decode(substr($response['body'],0,16384),true,16);
            if(westy_tenant_ai_refused_key($route['provider'],$http,$document))return ['ok'=>false,'reason'=>'credentials_refused','usage'=>null,'http'=>$http];
            return westy_tenant_ai_parse($selection,$http,[])+['http'=>$http]+westy_tenant_ai_provider_error($document);
        }
        $json=json_decode($response['body'],true,64,JSON_THROW_ON_ERROR);
        $original=json_decode($response['body'],false,64,JSON_THROW_ON_ERROR);
        $output=match($route['wire']){'responses'=>$original->output??null,'gemini'=>$original->candidates[0]->content->parts??null,default=>$original->content??null};
        return is_array($json)?westy_tenant_ai_parse($selection,$http,$json,is_array($output)?$output:null):['ok'=>false,'reason'=>'provider_invalid','usage'=>null];
    }catch(Throwable){return ['ok'=>false,'reason'=>'provider_unavailable','usage'=>null];}
}

/** The fixed endpoint and headers for a lab call. The key is checked again here because it becomes a header. */
function westy_tenant_ai_endpoint(array $route,mixed $key,bool $countOnly=false): array
{
    $spec=$route['spec'];$url=$countOnly?$spec['count_url']:$spec['url'];
    if($url===null || !westy_tenant_ai_api_key($route['provider'],$key))throw new RuntimeException('provider_unavailable');
    $headers=['Content-Type: application/json'];
    if($route['provider']==='anthropic'){
        $headers[]='x-api-key: '.$key;
        $headers[]='anthropic-version: 2023-06-01';
    }elseif($route['provider']==='google'){
        $headers[]='x-goog-api-key: '.$key;
        $url.=rawurlencode($route['model']).($countOnly?':countTokens':':generateContent');
    }else $headers[]='Authorization: Bearer '.$key;
    return [$url,$headers];
}

function westy_tenant_ai_provider_http(array $selection,array $body,bool $countOnly=false): array
{
    [$endpoint,$headers]=westy_tenant_ai_endpoint(westy_tenant_ai_route($selection),$selection['api_key']??null,$countOnly);$raw='';
    $curl=curl_init($endpoint);
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$countOnly?15:90,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$raw):int{
            if(strlen($raw)+strlen($chunk)>4194304)return 0;$raw.=$chunk;return strlen($chunk);
        }]);
    try{$ok=curl_exec($curl);$http=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);}finally{curl_close($curl);}
    return ['status'=>$ok===false?0:$http,'body'=>$ok===false?'':$raw];
}

/** Only explicit Test connection invokes these synthetic, bounded requests: paid on an API key, counted against the
 * plan on a subscription. A subscription test passes `runner` (this host's runner configuration) in $options.
 *
 * A version 1 selection (no `auth` key: a frozen catalog model) sends the one plain 1,024-token request it always
 * has, and its results are exactly as before. A version 2 selection (it has an `auth` key) can be any model a lab
 * lists, so the test proves what AI staff use: one request that must call a small typed function and one that must
 * answer a small JSON schema, for each of those two capabilities its route has, with 1,024 output tokens each
 * (2,048 in all for two requests). A version 2 model with neither capability gets the plain request.
 *
 * Result: `state` valid, failed or uncertain, and `reason`. A valid version 2 result lists what was proven in
 * `tested` (from tools, structured, text). A failed result names a definite, repeatable outcome:
 * credentials_refused, model_unavailable, quota_unavailable; and for version 2 also capability_unsupported (the
 * model answered but did not call the function or follow the schema) or request_unsupported (the lab refused the
 * request with HTTP 400 and either gave an unsupported or unknown parameter or value code, or named a parameter;
 * nothing was generated or billed). Those two carry `capability`, the step that failed, and request_unsupported
 * carries `param` when the lab named a known field. Any other HTTP 400 (a billing problem, a failed precondition)
 * is uncertain, as it always was. A CLI may report no usage, so only an API-key step requires it. */
function westy_tenant_ai_test_connection(array $selection,array $options=[],?callable $transport=null): array
{
    $uncertain=['state'=>'uncertain','reason'=>'connection_uncertain'];
    $versioned=array_key_exists('auth',$selection);
    try{
        $limit=westy_tenant_ai_limits($selection)['max_output_tokens'];
        $steps=$versioned?array_values(array_intersect(['tools','structured'],westy_tenant_ai_route($selection)['capabilities'])):[];
    }catch(Throwable){return $uncertain;}
    if($steps===[])$steps=['text'];
    $budget=min($limit,1024);
    // Every property required and no others allowed: the strict form each lab accepts.
    $schema=['type'=>'object','properties'=>['status'=>['type'=>'string','enum'=>['ok']]],'required'=>['status'],'additionalProperties'=>false];
    $subscription=westy_tenant_ai_auth($selection)==='subscription';
    foreach($steps as $step){
        [$system,$extra]=match($step){
            'tools'=>['Call the function connection_test with status "ok". Do not answer in text.',
                ['tools'=>[['name'=>'connection_test','description'=>'Reports that the connection works.','input_schema'=>$schema]]]],
            'structured'=>['Reply with the JSON object {"status":"ok"} and nothing else.',['schema'=>$schema]],
            default=>['Reply with exactly OK.',[]],
        };
        $result=westy_tenant_ai_complete(['status'=>'active']+$selection,$system,[
            ['role'=>'user','content'=>[['type'=>'text','text'=>'Connection test.']]]],
            ['max_output_tokens'=>$budget]+$extra+array_intersect_key($options,['runner'=>true]),$transport);
        $answered=($result['ok']??false)===true;
        $proven=$answered && match($step){
            'tools'=>($result['tool_calls'][0]['name']??null)==='connection_test' && ($result['tool_calls'][0]['arguments']??null)===['status'=>'ok'],
            'structured'=>json_decode($result['text'],true)===['status'=>'ok'],
            default=>trim($result['text'])==='OK',
        };
        if($proven && ($result['usage']!==null || $subscription))continue;
        $reason=$result['reason']??'test_incomplete';
        if(in_array($reason,['credentials_refused','model_unavailable','quota_unavailable'],true))return ['state'=>'failed','reason'=>$reason];
        // Only a refusal that is about the request's parameters is definite. Any other 400 stays uncertain.
        $error=$result['provider_error']??[];
        if($versioned && ($result['http']??null)===400 && (array_key_exists('param',$error)
            || in_array($error['code']??null,['unsupported_parameter','unsupported_value','unknown_parameter'],true))){
            $param=$error['param']??null;
            return ['state'=>'failed','reason'=>'request_unsupported','capability'=>$step]
                +(is_string($param) && $param!=='unclassified'?['param'=>$param]:[]);
        }
        // The model answered, or its answer had the wrong shape: it does not do what this step asks.
        if($versioned && $step!=='text' && !$proven && ($answered || $reason==='provider_invalid'))
            return ['state'=>'failed','reason'=>'capability_unsupported','capability'=>$step];
        return $uncertain;
    }
    return ['state'=>'valid','reason'=>'ok']+($versioned?['tested'=>$steps]:[]);
}
