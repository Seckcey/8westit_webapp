<?php
/** Subscription transport: one model turn through the subscription runner, which drives the lab's own CLI for a
 * tenant's signed-in plan. Everything that depends on the Runner API's wire shape is in this file. Never log payloads. */
declare(strict_types=1);
require_once __DIR__.'/tenant_ai_contract.php';

const WESTY_TENANT_AI_RUNNER_TURN_PATH = '/v1/turn';
/** Reasons a runner may give for a failed turn. Anything else is reported as provider_unavailable. */
const WESTY_TENANT_AI_RUNNER_REASONS = ['credentials_refused','quota_unavailable','model_unavailable','provider_incomplete',
    'provider_invalid','provider_unavailable'];

/** The runner's address, this host's runner app name and its secret come only from the host's protected
 * configuration, never from a response. The address is the runner's Unix socket (unix:/absolute/path) or, for
 * development and tests, a loopback port. Nothing else is accepted. */
function westy_tenant_ai_runner_config(mixed $config): bool
{
    if (!is_array($config) || !is_string($config['secret']??null) || preg_match('/\A[0-9a-f]{64}\z/D',$config['secret'])!==1
        || !is_string($config['app']??null) || preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D',$config['app'])!==1
        || !is_string($config['url']??null)) return false;
    return preg_match('/\Ahttp:\/\/127\.0\.0\.1:[0-9]{1,5}\z/D',$config['url'])===1
        || (preg_match('/\Aunix:\/[A-Za-z0-9._\/-]{1,100}\z/D',$config['url'])===1 && !str_contains($config['url'],'..'));
}

/** The runner's HMAC: the ID resolver's construction under its own domain string, bound to the path. */
function westy_tenant_ai_runner_signature(string $direction, string $path, string $timestamp, string $nonce, string $body,
    string $secret, int $status = 0): string
{
    if (!in_array($direction,['request','response'],true) || preg_match('/\A[0-9a-f]{64}\z/D',$secret)!==1) {
        throw new InvalidArgumentException('invalid_service_configuration');
    }
    return hash_hmac('sha256',"8west-subscription-runner-v1\n".$direction."\nPOST\n".$path."\n"
        .$timestamp."\n".$nonce."\n".$status."\n".hash('sha256',$body),hex2bin($secret));
}

/** One signed POST. A reply whose own signature is missing or wrong is a failed call, whatever it says.
 * The runner stops a turn at 120 seconds by default; this waits a little longer. No redirects, no retries. */
function westy_tenant_ai_runner_http(array $config, array $request): array
{
    if (!westy_tenant_ai_runner_config($config)) return ['status'=>0,'body'=>''];
    $path=WESTY_TENANT_AI_RUNNER_TURN_PATH; $socket=str_starts_with($config['url'],'unix:')?substr($config['url'],5):null;
    $body=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $timestamp=(string)time(); $nonce=bin2hex(random_bytes(16)); $raw=''; $signature='';
    $curl=curl_init(($socket!==null?'http://runner':$config['url']).$path);
    $options=[CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
        // Never through a proxy from the environment: the body carries the connection reference.
        CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>150,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-8W-Runner-App: '.$config['app'],'X-8W-Runner-Timestamp: '.$timestamp,
            'X-8W-Runner-Nonce: '.$nonce,'X-8W-Runner-Signature: '
            .westy_tenant_ai_runner_signature('request',$path,$timestamp,$nonce,$body,$config['secret'])],
        CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$signature):int{
            if(strncasecmp($line,'X-8W-Runner-Signature:',22)===0)$signature=trim(substr($line,22));
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$raw):int{
            if(strlen($raw)+strlen($chunk)>4194304)return 0;$raw.=$chunk;return strlen($chunk);
        }];
    if ($socket!==null) $options[CURLOPT_UNIX_SOCKET_PATH]=$socket;
    curl_setopt_array($curl,$options);
    try{$ok=curl_exec($curl);$http=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);}finally{curl_close($curl);}
    if ($ok===false || preg_match('/\A[0-9a-f]{64}\z/D',$signature)!==1
        || !hash_equals(westy_tenant_ai_runner_signature('response',$path,$timestamp,$nonce,$raw,$config['secret'],$http),$signature))
        return ['status'=>0,'body'=>''];
    return ['status'=>$http,'body'=>$raw];
}

/** Disjoint counts, as everywhere else: input excludes cached input. A CLI that reports nothing leaves usage unknown. */
function westy_tenant_ai_runner_usage(mixed $usage): ?array
{
    if (!is_array($usage)) return null;
    $out=['input'=>$usage['input']??null,'cached_input'=>$usage['cached_input']??0,'cache_write'=>0,'cache_write_1h'=>0,
        'output'=>$usage['output']??null];
    foreach ($out as $count) if (!is_int($count) || $count<0 || $count>2000000) return null;
    return $out;
}

/** A replayed assistant turn in the runner's neutral shape. The record was made by westy_tenant_ai_runner_parse,
 * which keeps the arguments as the runner sent them. Replayed as made, every nested object and list is exact.
 * If a host stored the record as plain arrays, only the top-level arguments object is restored: below it an
 * empty object can no longer be told from an empty list and is sent as []. */
function westy_tenant_ai_runner_replay(array $output): array
{
    $content=[]; $calls=[];
    foreach ($output as $item) {
        if (is_object($item)) $item=get_object_vars($item);
        $type=is_array($item)?($item['type']??null):null; $arguments=is_array($item)?($item['arguments']??null):null;
        if ($type==='text' && is_string($item['text']??null)) $content[]=['type'=>'text','text'=>$item['text']];
        elseif ($type==='tool_call' && is_string($item['id']??null) && is_string($item['name']??null)
            && ($arguments instanceof stdClass || is_array($arguments))) {
            // The arguments were a JSON object when parsed. A record a host stored as plain arrays may have turned
            // {} or {"0":"a"} into a list, so they are always sent back as an object.
            $calls[]=['id'=>$item['id'],'name'=>$item['name'],'arguments'=>(object)$arguments];
        } else throw new InvalidArgumentException('invalid_messages');
    }
    $message=['role'=>'assistant','content'=>$content];
    if ($calls!==[]) $message['tool_calls']=$calls;
    return $message;
}

/** The same result shape as a lab reply. Known usage on a subscription costs nothing per token. */
function westy_tenant_ai_runner_parse(array $selection, int $http, string $raw): array
{
    $failed=static fn(string $reason):array=>['ok'=>false,'reason'=>$reason,'usage'=>null];
    $selected=westy_tenant_ai_selected($selection);
    try{$json=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){return $failed('provider_unavailable');}
    if ($http!==200 || !is_array($json)) return $failed('provider_unavailable');
    if (($json['ok']??null)!==true) {
        $reason=$json['reason']??null;
        return $failed(in_array($reason,WESTY_TENANT_AI_RUNNER_REASONS,true)?$reason:'provider_unavailable');
    }
    // The CLI must have run the selected exact model, not a substitute.
    if (($json['model']??null)!==$selected['model']) return $failed('provider_model_mismatch');
    $usage=westy_tenant_ai_runner_usage($json['usage']??null);
    $receipt=['usage'=>$usage,'provider'=>$selected['provider'],'model'=>$selected['model'],
        'cost_micro_usd'=>$usage===null?null:0,'auth'=>'subscription'];
    $text=$json['text']??''; $wire=$json['tool_calls']??[]; $calls=[]; $output=[];
    $original=json_decode($raw,false,64)->tool_calls??[];
    if (!is_string($text) || strlen($text)>262144 || !mb_check_encoding($text,'UTF-8') || !is_array($wire) || !array_is_list($wire)
        || count($wire)>1 || ($text==='' && $wire===[])) return ['ok'=>false,'reason'=>'provider_invalid']+$receipt;
    if ($text!=='') $output[]=['type'=>'text','text'=>$text];
    foreach ($wire as $index=>$call) {
        $id=is_array($call)?($call['id']??null):null; $name=is_array($call)?($call['name']??null):null;
        $arguments=is_array($call)?($call['arguments']??null):null;
        // Arguments are a JSON object, never a list. Dispatch gets plain arrays; the replay keeps the exact objects.
        $exact=is_array($original) && is_object($original[$index]??null)?($original[$index]->arguments??null):null;
        if (!is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,200}\z/D',$id)!==1 || !is_string($name)
            || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D',$name)!==1 || !is_array($arguments) || !($exact instanceof stdClass))
            return ['ok'=>false,'reason'=>'provider_invalid']+$receipt;
        $calls[]=['id'=>$id,'name'=>$name,'arguments'=>$arguments];
        $output[]=['type'=>'tool_call','id'=>$id,'name'=>$name,'arguments'=>$exact];
    }
    $replay=['role'=>'provider','output'=>$output];
    foreach (['provider','model','effort','revision','credential_version'] as $field) $replay[$field]=$selection[$field]??null;
    $replay['auth']='subscription';
    return ['ok'=>true,'text'=>$text,'tool_calls'=>$calls,'continuation'=>$replay]+$receipt;
}

/** Sends one turn. The connection reference travels only to the runner, as the first field of its request.
 * Never retried: a lost reply may already have used the plan's quota. */
function westy_tenant_ai_runner_turn(array $selection, array $body, mixed $config, ?callable $transport = null): array
{
    $runner=$selection['runner']??null;
    if (!westy_tenant_ai_runner_connection($runner) || ($transport===null && !westy_tenant_ai_runner_config($config)))
        return ['ok'=>false,'reason'=>'needs_setup','usage'=>null];
    $request=['connection'=>$runner['connection']]+$body;
    $response=$transport!==null?$transport($selection,$request):westy_tenant_ai_runner_http($config,$request);
    if (!is_array($response) || !is_string($response['body']??null) || strlen($response['body'])>4194304)
        return ['ok'=>false,'reason'=>'provider_unavailable','usage'=>null];
    return westy_tenant_ai_runner_parse($selection,(int)($response['status']??0),$response['body']);
}
