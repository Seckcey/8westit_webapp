<?php
/** Server-only ID resolver. No endpoint override, redirects, global-key fallback, or persistent cache. */
declare(strict_types=1);
require_once __DIR__.'/tenant_ai_contract.php';

/** In a version 2 answer a JSON list must be a list and an object an object. Associative decoding alone cannot
 * tell {"0":"low"} from ["low"], so the shape is read from the object decoding. */
function westy_tenant_ai_wire_model_info(mixed $info): bool
{
    return $info instanceof stdClass && is_array($info->efforts??null) && is_array($info->capabilities??null)
        && (($info->rates??null)===null || $info->rates instanceof stdClass);
}

/** Transport injection is for hermetic tests; runtime configuration cannot supply a transport.
 * The request is always version 1. The answer is version 1 (the frozen catalog, an API key) or version 2
 * (any model of four labs with its own model_info, by API key or by a subscription runner connection). */
function westy_tenant_ai_resolve(array $config, string $app, string $localKey, string $action = 'resolve',
    ?int $revision = null, ?callable $transport = null, ?string $role = null): array
{
    $request=westy_tenant_ai_request($app,$localKey,$action,$revision,$role);
    $secret=$config['service_secret']??null;
    if (($config['enabled']??false)!==true || !is_string($secret) || preg_match('/\A[0-9a-f]{64}\z/D',$secret)!==1) {
        return ['status'=>'unavailable'];
    }
    $timestamp=(string)time(); $nonce=bin2hex(random_bytes(16));
    $body=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $headers=['Content-Type: application/json','X-8W-AI-App: '.$app,'X-8W-AI-Timestamp: '.$timestamp,
        'X-8W-AI-Nonce: '.$nonce,'X-8W-AI-Signature: '.westy_tenant_ai_signature('request',$timestamp,$nonce,$body,$secret)];
    try {
        $response=($transport ?? 'westy_tenant_ai_http')($headers,$body);
        $code=$response['status']??0; $raw=$response['body']??''; $sig=$response['signature']??'';
        if (!is_int($code) || !is_string($raw) || strlen($raw)>16384 || !is_string($sig)
            || !westy_tenant_ai_valid_signature($sig,'response',$timestamp,$nonce,$raw,$secret,$code)) return ['status'=>'unavailable'];
        $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if ($code!==200 || !is_array($data) || !in_array($data['version']??null,WESTY_TENANT_AI_ANSWER_VERSIONS,true) || ($data['app']??null)!==$app
            || ($data['local_tenant_key']??null)!==$localKey || !is_int($data['tenant_id']??null) || $data['tenant_id']<1
            || !is_string($data['tenant_slug']??null) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$data['tenant_slug'])!==1
            || !in_array($data['status']??null,['unconfigured','skipped','disabled','active','internal_legacy','revision_changed'],true)
            || !is_int($data['revision']??null) || $data['revision']<0) return ['status'=>'unavailable'];
        // Only an active answer has a second shape.
        $v2=$data['version']===2;
        if ($v2 && $data['status']!=='active') return ['status'=>'unavailable'];
        if ($data['status']==='internal_legacy' && (($config['internal_tenant_id']??null)!==$data['tenant_id']
            || ($config['internal_local_tenant_key']??null)!==$localKey)) return ['status'=>'unavailable'];
        $fields=['version','app','local_tenant_key','tenant_id','tenant_slug','status','revision'];
        if ($data['status']==='active') {
            $overrides=[];
            if (array_key_exists('role_overrides',$data)) {
                // Associative decoding turns {} and objects with consecutive numeric keys into PHP lists.
                $wire=json_decode($raw,false,16,JSON_THROW_ON_ERROR);
                $overrides=westy_tenant_ai_role_overrides($wire->role_overrides);
                if ($overrides===null) return ['status'=>'unavailable'];
                $fields[]='role_overrides';
            }
            if ($role!==null) {
                if (($data['role']??null)!==$role || !in_array($data['role_source']??null,['override','base'],true)) {
                    return ['status'=>'unavailable'];
                }
                // A version 1 answer knows only the two labs of the frozen catalog, checked exactly where it always
                // was, so its outcome never differs. Another lab arrives as version 2.
                $family=static function(mixed $provider)use($v2):string{
                    $lab=westy_tenant_ai_family($provider);
                    if (!$v2 && !isset(westy_tenant_ai_catalog()[$lab])) throw new InvalidArgumentException('invalid_selection');
                    return $lab;
                };
                $baseFamily=$family($data['base_provider']??null);
                $listed=in_array($role,$overrides,true);
                if ($data['role_source']==='base') {
                    if (($data['provider']??null)!==$data['base_provider'] || $listed) return ['status'=>'unavailable'];
                } elseif ($role==='l1_tech' || !$listed || (in_array($role,WESTY_TENANT_AI_INDEPENDENT_ROLES,true)
                    && $family($data['provider']??null)===$baseFamily)) return ['status'=>'unavailable'];
                $fields=array_merge($fields,['role','role_source','base_provider']);
            }
            if ($revision!==null && $revision!==$data['revision']) return ['status'=>'revision_changed'];
            if (!is_int($data['credential_version']??null) || $data['credential_version']<1) return ['status'=>'unavailable'];
            if ($v2) {
                if (!westy_tenant_ai_wire_model_info(json_decode($raw,false,16,JSON_THROW_ON_ERROR)->model_info??null)) return ['status'=>'unavailable'];
                $selection=westy_tenant_ai_selection_v2($data['provider']??null,$data['auth']??null,$data['model']??null,
                    $data['effort']??null,$data['model_info']??null);
                // Hosts receive the checked model_info, never the raw one.
                $data['model_info']=$selection['model_info'];
                $fields=array_merge($fields,['provider','auth','model','effort','model_info','credential_version']);
                // Exactly one credential, and the one its auth mode names. A status check never carries either.
                if ($action==='resolve') {
                    $credential=$selection['auth']==='subscription'?'runner':'api_key';
                    if (array_key_exists($credential==='runner'?'api_key':'runner',$data)
                        || !($credential==='runner'?westy_tenant_ai_runner_connection($data['runner']??null)
                            :westy_tenant_ai_api_key($selection['provider'],$data['api_key']??null))) return ['status'=>'unavailable'];
                    $fields[]=$credential;
                }
            } else {
                $selection=westy_tenant_ai_selection($data['provider']??null,$data['model']??null,$data['effort']??null);
                if (($data['catalog']??null)!==$selection['catalog']) return ['status'=>'unavailable'];
                if ($action==='resolve' && !westy_tenant_ai_api_key($selection['provider'],$data['api_key']??null)) return ['status'=>'unavailable'];
                $fields=array_merge($fields,['provider','model','effort','catalog','credential_version']);
                // A status check can never accidentally send a credential to a presentation caller.
                if ($action==='resolve') $fields[]='api_key';
            }
            // The MSP may lift the host's monthly budget. Any other value keeps that budget.
            if (($data['spend_limit']??null)==='none') $fields[]='spend_limit';
            // A monthly amount from 8 West ID, in whole US cents ($1 to $100,000). The host counts against it.
            // A malformed amount is refused outright, never read as no limit.
            if (array_key_exists('spend_limit_cents',$data)) {
                $cents=$data['spend_limit_cents'];
                if (!is_int($cents) || $cents<100 || $cents>10000000) return ['status'=>'unavailable'];
                $fields[]='spend_limit_cents';
            }
        }
        return array_intersect_key($data,array_flip($fields));
    } catch (Throwable) { return ['status'=>'unavailable']; }
}

function westy_tenant_ai_http(array $headers, string $body): array
{
    $raw=''; $signature='';
    $curl=curl_init(WESTY_TENANT_AI_URL);
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HEADERFUNCTION=>static function($ch,string $line) use (&$signature): int {
            if (strncasecmp($line,'X-8W-AI-Signature:',18)===0) $signature=trim(substr($line,18));
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$raw): int {
            if (strlen($raw)+strlen($chunk)>16384) return 0;
            $raw.=$chunk; return strlen($chunk);
        }]);
    $ok=curl_exec($curl); $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
    return ['status'=>$ok===false?0:$status,'body'=>$raw,'signature'=>$signature];
}

/** Only this allowlist is safe to expose in a browser, report or diagnostic. */
function westy_tenant_ai_public_status(array $resolved): array
{
    $public=array_intersect_key($resolved,array_flip(['status','provider','auth','model','effort','revision','credential_version',
        'role','role_source','role_overrides']));
    // A version 2 answer names its model. Rates, limits, the key and the runner connection stay private.
    if (is_array($resolved['model_info']??null) && is_string($resolved['model_info']['label']??null)) {
        $public['model_label']=$resolved['model_info']['label'];
    }
    return $public;
}

/** Engine configuration is reconstructed, never merged over a house credential. $runner is this host's own
 * subscription runner configuration (url, app and secret); a subscription selection needs it to dispatch. */
function westy_tenant_ai_engine_config(array $resolved,array $legacy=[],?array $runner=null): array
{
    if(($resolved['status']??null)==='internal_legacy')return ['tenant_ai'=>$resolved]+$legacy;
    if(($resolved['status']??null)!=='active')return ['enabled'=>false,'provider'=>'','tenant_ai'=>$resolved];
    return ['enabled'=>true,'provider'=>$resolved['provider'],'model'=>$resolved['model'],'effort'=>$resolved['effort'],
        'max_tokens'=>4000,'timeout'=>90,'tenant_ai'=>$resolved,'allow_stub'=>false]
        +($runner===null?[]:['tenant_ai_runner'=>$runner]);
}
