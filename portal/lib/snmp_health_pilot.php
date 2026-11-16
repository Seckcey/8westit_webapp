<?php
/**
 * Owner-only admission contract for exact-device SNMPv3 health polling.
 *
 * This library deliberately contains no credential decryption and never queries encrypted values. The
 * CLI wrapper is the only caller allowed to cross the fixed config/systemd boundaries.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_health_monitoring.php';
require_once __DIR__ . '/snmp_polling.php';
require_once __DIR__ . '/snmp_health_pilot_stop.php';

const MP_SNMP_HEALTH_PILOT_KIND = 'milepost-snmp-health-pilot-v1';
const MP_SNMP_HEALTH_MONITORING_KIND = 'milepost-snmp-health-monitoring-v1';
const MP_SNMP_HEALTH_PILOT_CONFIRM = 'START_BOUNDED_SNMPV3_HEALTH_PILOT';
const MP_SNMP_HEALTH_PILOT_LOCK = 'milepost:snmp-health-pilot';
const MP_SNMP_HEALTH_COLLECTOR_MIN_VERSION = '1.21.0';
const MP_SNMP_HEALTH_PILOT_MAX_TARGETS = 16;
/**
 * Extra read-only SNMP operations that may run beside ongoing health monitoring. Each one needs its
 * own config switch AND an explicit per-device opt-in recorded in the ongoing admission; the
 * effective gate accepts the switch only while that opt-in names admitted devices. Key order is the
 * canonical order of the opt-in members in a sanitized admission.
 */
const MP_SNMP_HEALTH_OPT_INS=['interfaces_enabled'=>'interfaces_device_ids','lldp_topology_enabled'=>'lldp_device_ids',
    'alerts_enabled'=>'alerts_device_ids','rules_enabled'=>'rules_device_ids'];
/** Notification evidence must start after this opt-in, including on re-enable after a gap. */
const MP_SNMP_HEALTH_OPT_IN_STARTS=['alerts_enabled'=>'alerts_started_at','rules_enabled'=>'rules_started_at'];
/**
 * Legacy (phase 1) scan opt-in: whole discovery PROFILES, never devices, as a strictly increasing,
 * non-empty list of profile ids that must not include any admitted health target's profile. It is
 * still parsed and written by enable-discovery, but no longer decides what is scanned: every scan
 * needs its client's consent admission (network_scan_consents). It is not part of the health
 * identity, so writing or removing it never invalidates in-flight health work.
 */
const MP_SNMP_DISCOVERY_OPT_IN='discovery_profile_ids';
if(!defined('MP_SNMP_HEALTH_PILOT_STATE_PATH'))define('MP_SNMP_HEALTH_PILOT_STATE_PATH',
    '/srv/8west/apps/milepost/snmp-health-pilot-window.json');

function snmp_health_pilot_state_exists():bool
{
    $path=MP_SNMP_HEALTH_PILOT_STATE_PATH;
    clearstatcache(true,$path);
    return @lstat($path)!==false;
}

/** The reviewed Windows 1.x wire contract still requires an advertised collector capability. */
function snmp_health_pilot_agent_supported(array $agent): bool
{
    $version = trim((string)($agent['agent_version'] ?? ''));
    return mp_agent_platform($agent) === 'windows'
        && mp_agent_has_capability($agent, MP_SNMP_COLLECTOR_CAPABILITY)
        && preg_match('/^1\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})$/D', $version) === 1
        && version_compare($version, MP_SNMP_HEALTH_COLLECTOR_MIN_VERSION, '>=');
}

/** @return array{profile_id:int,collector_id:int,device_id:int,ip:string}|null */
function snmp_health_pilot_target_sanitize($raw): ?array
{
    if (!is_array($raw) || array_is_list($raw)) return null;
    $keys = array_keys($raw); sort($keys);
    if ($keys !== ['collector_id','device_id','ip','profile_id']) return null;
    $out = [];
    foreach (['profile_id','collector_id','device_id'] as $key) {
        $value = filter_var($raw[$key], FILTER_VALIDATE_INT);
        if ($value === false || (int)$value <= 0) return null;
        $out[$key] = (int)$value;
    }
    $ip = snmp_health_private_ipv4($raw['ip']);
    if ($ip === null) return null;
    return ['profile_id'=>$out['profile_id'], 'collector_id'=>$out['collector_id'],
        'device_id'=>$out['device_id'], 'ip'=>$ip];
}

/** @return list<array{profile_id:int,collector_id:int,device_id:int,ip:string}>|null */
function snmp_health_pilot_targets_sanitize($raw): ?array
{
    if (!is_array($raw) || !array_is_list($raw) || count($raw) < 1
        || count($raw) > MP_SNMP_HEALTH_PILOT_MAX_TARGETS) return null;
    $out=[]; $profiles=[]; $collectors=[]; $devices=[]; $ips=[];
    foreach ($raw as $item) {
        $target=snmp_health_pilot_target_sanitize($item); if ($target===null) return null;
        $profileKey=(string)$target['profile_id'];$collectorKey=(string)$target['collector_id'];
        if(isset($profiles[$profileKey])||isset($collectors[$collectorKey])
            ||isset($devices[(string)$target['device_id']])||isset($ips[$target['ip']]))return null;
        $profiles[$profileKey]=true;
        $collectors[$collectorKey]=true;
        $devices[(string)$target['device_id']]=true;
        $ips[$target['ip']]=true;
        $out[]=$target;
    }
    usort($out, static fn(array $a,array $b):int => ($a['profile_id']<=>$b['profile_id'])
        ?:($a['collector_id']<=>$b['collector_id'])?:($a['device_id']<=>$b['device_id'])?:strcmp($a['ip'],$b['ip']));
    return $out;
}

/** @return array{profile_id:int,collector_id:int,device_id:int,ip:string,credential_id:int,protocol_version:string,security_level:string,auth_protocol:string,privacy_protocol:string,polling_interval_sec:int}|null */
function snmp_health_pilot_contract_target_sanitize($raw):?array
{
    if(!is_array($raw)||array_is_list($raw))return null;$keys=array_keys($raw);sort($keys);
    if($keys!==['auth_protocol','collector_id','credential_id','device_id','ip','polling_interval_sec',
        'privacy_protocol','profile_id','protocol_version','security_level'])return null;
    $identity=snmp_health_pilot_target_sanitize([
        'profile_id'=>$raw['profile_id']??null,'collector_id'=>$raw['collector_id']??null,
        'device_id'=>$raw['device_id']??null,'ip'=>$raw['ip']??null,
    ]);
    $credentialId=filter_var($raw['credential_id']??null,FILTER_VALIDATE_INT);
    $interval=filter_var($raw['polling_interval_sec']??null,FILTER_VALIDATE_INT);
    $auth=(string)($raw['auth_protocol']??'');
    if($identity===null||$credentialId===false||(int)$credentialId<=0||$interval===false
        ||(int)$interval<30||(int)$interval>86400||(string)($raw['protocol_version']??'')!=='v3'
        ||(string)($raw['security_level']??'')!=='auth_priv'||!in_array($auth,['sha1','sha256'],true)
        ||(string)($raw['privacy_protocol']??'')!=='aes128')return null;
    return$identity+['credential_id'=>(int)$credentialId,'protocol_version'=>'v3','security_level'=>'auth_priv',
        'auth_protocol'=>$auth,'privacy_protocol'=>'aes128','polling_interval_sec'=>(int)$interval];
}

/** @return list<array<string,mixed>>|null */
function snmp_health_pilot_contract_targets_sanitize($raw):?array
{
    if(!is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>MP_SNMP_HEALTH_PILOT_MAX_TARGETS)return null;
    $out=[];$profiles=[];$collectors=[];$devices=[];$ips=[];
    foreach($raw as$item){
        $target=snmp_health_pilot_contract_target_sanitize($item);if($target===null)return null;
        $profileKey=(string)$target['profile_id'];$collectorKey=(string)$target['collector_id'];
        $deviceKey=(string)$target['device_id'];$ipKey=$target['ip'];
        if(isset($profiles[$profileKey])||isset($collectors[$collectorKey])||isset($devices[$deviceKey])||isset($ips[$ipKey]))return null;
        $profiles[$profileKey]=true;$collectors[$collectorKey]=true;$devices[$deviceKey]=true;$ips[$ipKey]=true;$out[]=$target;
    }
    usort($out,static fn(array$a,array$b):int=>($a['profile_id']<=>$b['profile_id'])
        ?:($a['collector_id']<=>$b['collector_id'])?:($a['device_id']<=>$b['device_id'])?:strcmp($a['ip'],$b['ip']));
    return$out;
}

/** @return list<array{profile_id:int,collector_id:int,device_id:int,ip:string}>|null */
function snmp_health_pilot_contract_targets_identity($raw):?array
{
    $safe=snmp_health_pilot_contract_targets_sanitize($raw);if($safe===null)return null;
    return array_map(static fn(array$t):array=>['profile_id'=>$t['profile_id'],'collector_id'=>$t['collector_id'],
        'device_id'=>$t['device_id'],'ip'=>$t['ip']],$safe);
}

/** @return array{tenant_id:int,client_id:int,agent_id:int,duration_hours:?int,targets:list<array<string,mixed>>}|null */
function snmp_health_pilot_spec_sanitize($raw, bool $requireDuration=false): ?array
{
    if (!is_array($raw) || array_is_list($raw)) return null;
    $allowed=['tenant_id','client_id','agent_id','duration_hours','targets'];
    foreach (array_keys($raw) as $key) if (!in_array($key,$allowed,true)) return null;
    $out=[];
    foreach (['tenant_id','client_id','agent_id'] as $key) {
        $value=filter_var($raw[$key]??null,FILTER_VALIDATE_INT);
        if ($value===false || (int)$value<=0) return null;
        $out[$key]=(int)$value;
    }
    $duration=null;
    if (array_key_exists('duration_hours',$raw) && $raw['duration_hours']!==null) {
        $value=filter_var($raw['duration_hours'],FILTER_VALIDATE_INT);
        if ($value===false || !in_array((int)$value,[24,48,72],true)) return null;
        $duration=(int)$value;
    }
    if ($requireDuration && $duration===null) return null;
    $targets=snmp_health_pilot_targets_sanitize($raw['targets']??null);
    if ($targets===null) return null;
    return $out+['duration_hours'=>$duration,'targets'=>$targets];
}

/**
 * Locate literal booleans inside the effective direct network_snmp member of the returned config.
 * Returned offsets allow the caller to change one gate token and preserve every other byte. The
 * optional overlay output identifies a proven composed overlay insertion point without evaluation.
 * @return array<string,array{value:bool,start:int,length:int}>|null
 */
function snmp_health_pilot_config_literals(string $source,?array &$overlay=null): ?array
{
    $overlay=null;
    if ($source==='' || strlen($source)>2*1024*1024) return null;
    try{$raw=token_get_all($source,TOKEN_PARSE);}catch(ParseError$ignored){return null;}
    $tokens=[]; $offset=0;
    foreach ($raw as $token) {
        $text=is_array($token)?$token[1]:$token;
        $tokens[]=['id'=>is_array($token)?$token[0]:null,'text'=>$text,'start'=>$offset];
        $offset+=strlen($text);
    }
    $skip=static fn(array $t):bool => in_array($t['id'],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true);
    $next=static function(int $i)use($tokens,$skip):?int{
        for($j=$i+1;$j<count($tokens);$j++)if(!$skip($tokens[$j]))return$j; return null;
    };
    $significant=static function(int$start,int$end)use($tokens,$skip):array{
        $out=[];for($i=$start;$i<=$end;$i++)if(!$skip($tokens[$i]))$out[]=$i;return$out;
    };
    $literalKey=static function(int$i)use($tokens):?string{
        if(($tokens[$i]['id']??null)!==T_CONSTANT_ENCAPSED_STRING)return null;
        $text=$tokens[$i]['text'];$quote=$text[0]??'';
        if(strlen($text)<2||!in_array($quote,["'",'"'],true)||substr($text,-1)!==$quote
            ||str_contains(substr($text,1,-1),'\\'))return null;
        return substr($text,1,-1);
    };
    $pairs=['['=>']','('=>')','{'=>'}'];$closers=[']'=>true,')'=>true,'}'=>true];
    $opener=static function(array$token)use($pairs):?string{
        if($token['id']===null&&isset($pairs[$token['text']]))return$pairs[$token['text']];
        if(in_array($token['id'],[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true))return'}';
        if(defined('T_ATTRIBUTE')&&$token['id']===T_ATTRIBUTE)return']';
        return null;
    };
    $groupClose=static function(int $open)use($tokens,$opener,$closers):?int{
        $stack=[];
        for($i=$open;$i<count($tokens);$i++){
            $token=$tokens[$i];$text=$token['text'];$expected=$opener($token);
            if($expected!==null){$stack[]=$expected;continue;}
            if($token['id']===null&&isset($closers[$text])){
                if($stack===[]||array_pop($stack)!==$text)return null;
                if($stack===[])return $i;
            }
        }
        return null;
    };
    $container=static function(int$start)use($tokens,$next,$groupClose):?array{
        $open=$start;
        if(($tokens[$start]['id']??null)===T_ARRAY){
            $open=$next($start);if($open===null||$tokens[$open]['id']!==null||$tokens[$open]['text']!=='(')return null;
        }elseif($tokens[$start]['id']!==null||$tokens[$start]['text']!=='[')return null;
        $close=$groupClose($open);
        return$close===null?null:['open'=>$open,'close'=>$close];
    };
    $members=static function(int$open,int$close)use($tokens,$opener,$closers):?array{
        $ranges=[];$start=$open+1;$stack=[];
        for($i=$start;$i<$close;$i++){
            $token=$tokens[$i];$text=$token['text'];$expected=$opener($token);
            if($expected!==null){$stack[]=$expected;continue;}
            if($token['id']===null&&isset($closers[$text])){
                if($stack===[]||array_pop($stack)!==$text)return null;continue;
            }
            if($token['id']===null&&$text===','&&$stack===[]){$ranges[]=[$start,$i-1];$start=$i+1;}
        }
        if($stack!==[])return null;$ranges[]=[$start,$close-1];return$ranges;
    };
    $member=static function(array$range)use($tokens,$significant,$literalKey,$opener,$closers):?array{
        [$start,$end]=$range;$indices=$significant($start,$end);if($indices===[])return[];
        $stack=[];$arrow=null;
        foreach($indices as$i){
            $token=$tokens[$i];$text=$token['text'];$expected=$opener($token);
            if($expected!==null){$stack[]=$expected;continue;}
            if($token['id']===null&&isset($closers[$text])){
                if($stack===[]||array_pop($stack)!==$text)return null;continue;
            }
            if($token['id']===T_ELLIPSIS&&$stack===[])return null;
            if($token['id']===T_DOUBLE_ARROW&&$stack===[]){$arrow=$i;break;}
        }
        if($arrow===null)return null;$keyTokens=$significant($start,$arrow-1);
        $valueTokens=$significant($arrow+1,$end);
        if(count($keyTokens)!==1||$valueTokens===[])return null;
        $key=$literalKey($keyTokens[0]);if($key===null)return null;
        return['key'=>$key,'value_start'=>$valueTokens[0],'value_end'=>$valueTokens[count($valueTokens)-1],
            'value_tokens'=>$valueTokens];
    };

    /** Null means ambiguous syntax. An empty array means the literal has no direct SNMP member. */
    $networkMember=static function(array $array,bool $snmpOnly=false)use($members,$member):?array{
        $ranges=$members($array['open'],$array['close']);
        if($ranges===null)return null;
        $network=[];
        foreach($ranges as $range){
            $part=$member($range);
            if($part===null)return null;
            if($part===[])continue;
            if($part['key']!=='network_snmp'){
                if($snmpOnly)return null;
                continue;
            }
            if($network!==[])return null;
            $network=$part;
        }
        return $network;
    };
    $builtinCall=static function(int $start,string $name)use($tokens,$next,$groupClose,$members,$significant):?array{
        if(($tokens[$start]['id']??null)!==T_STRING||strtolower($tokens[$start]['text'])!==$name)return null;
        $open=$next($start);
        if($open===null||$tokens[$open]['id']!==null||$tokens[$open]['text']!=='(')return null;
        $close=$groupClose($open);
        if($close===null)return null;
        $ranges=$members($open,$close);
        if($ranges===null)return null;
        $args=[];
        foreach($ranges as $index=>[$first,$last]){
            $indices=$significant($first,$last);
            if($indices===[]){
                if($index!==array_key_last($ranges))return null;
                continue; // Empty final range after an optional trailing comma.
            }
            $args[]=$indices;
        }
        return ['close'=>$close,'args'=>$args];
    };

    $stack=[];$returns=[];$aliasedFunctions=false;
    foreach($tokens as$i=>$token){
        $text=$token['text'];$expected=$opener($token);
        if($stack===[]){
            if($token['id']===T_RETURN)$returns[]=$i;
            if(in_array($token['id'],[T_NAMESPACE,T_USE],true))$aliasedFunctions=true;
        }
        if($expected!==null){$stack[]=$expected;continue;}
        if($token['id']===null&&isset($closers[$text])){
            if($stack===[]||array_pop($stack)!==$text)return null;
        }
    }
    if($stack!==[]||count($returns)!==1)return null;
    $rootStart=$next($returns[0]);if($rootStart===null)return null;$root=$container($rootStart);
    if($root===null)return null;$rootEnd=$next($root['close']);
    if($rootEnd===null||$tokens[$rootEnd]['id']!==null)return null;
    $network=$networkMember($root);
    if($network===null)return null;
    $composed=$tokens[$rootEnd]['text']==='+';
    if($composed){
        // The recursive overlay sets only reviewed controller gates/extras in the dynamic SNMP array.
        // Any higher-precedence SNMP member would shadow it and must be refused.
        if($aliasedFunctions||$network!==[])return null;
        $rhs=$next($rootEnd);
        $replacement=$rhs===null?null:$builtinCall($rhs,'array_replace');
        if($replacement===null||count($replacement['args'])<2)return null;
        $end=$next($replacement['close']);
        if($end===null||$tokens[$end]['id']!==null||$tokens[$end]['text']!==';')return null;
        $overrides=$replacement['args'];
        $baseArg=array_shift($overrides);
        $base=$builtinCall($baseArg[0],'array_replace_recursive');
        if($base===null||$base['close']!==$baseArg[array_key_last($baseArg)]||count($base['args'])!==3)return null;
        [$variable,$required,$gateArg]=$base['args'];
        if(count($variable)!==1||$tokens[$variable[0]]['id']!==T_VARIABLE
            ||count($required)<2||$tokens[$required[0]]['id']!==T_REQUIRE)return null;

        foreach($overrides as $arg){
            $array=$container($arg[0]);
            if($array===null||$array['close']!==$arg[array_key_last($arg)])return null;
            if($networkMember($array)!==[])return null;
        }
        $gateArray=$container($gateArg[0]);
        if($gateArray===null||$gateArray['close']!==$gateArg[array_key_last($gateArg)])return null;
        $network=$networkMember($gateArray,true);
        if($network===null)return null;
    }elseif($tokens[$rootEnd]['text']!==';'){
        return null;
    }
    if($network===[])return null;
    $value=$container($network['value_start']);
    if($value===null||$value['close']!==$network['value_end'])return null;
    $overlayStart=$tokens[$value['open']]['start']+strlen($tokens[$value['open']]['text']);
    $networkMembers=$members($value['open'],$value['close']);
    if($networkMembers===null)return null;$found=[];$ambiguous=[];
    $core=['discovery_enabled','polling_enabled','allow_v2c'];$extras=array_keys(MP_SNMP_HEALTH_OPT_INS);
    foreach($networkMembers as$range){
        $part=$member($range);if($part===null)return null;if($part===[])continue;$key=$part['key'];
        $isCore=in_array($key,$core,true);$isExtra=in_array($key,$extras,true);
        if(!$isCore&&!$isExtra){
            if($composed)return null;
            continue;
        }
        $literal=null;
        if(count($part['value_tokens'])===1){
            $value=$part['value_tokens'][0];$word=strtolower($tokens[$value]['text']);
            if($tokens[$value]['id']===T_STRING&&in_array($word,['true','false'],true))$literal=$word==='true';
        }
        if($isCore||$composed){
            if(isset($found[$key])||$literal===null)return null;
        }elseif(isset($found[$key])||isset($ambiguous[$key])||$literal===null){
            /* An extra switch the controller cannot edit unambiguously is simply not offered for
               editing; it never makes the core gate parse (and so Stop) fail. */
            unset($found[$key]);$ambiguous[$key]=true;continue;
        }
        $found[$key]=['value'=>$literal,'start'=>$tokens[$value]['start'],'length'=>strlen($tokens[$value]['text'])];
    }
    foreach($core as$key)if(!isset($found[$key]))return null;
    if($composed)$overlay=['start'=>$overlayStart];
    return$found;
}

/**
 * Change only one extra-operation switch literal. Turning it on also requires the exact ongoing
 * health posture (v2c off, polling on). Turning it off is allowed in any drift, like
 * the emergency polling kill. Every other byte, including the three core gates, must round-trip.
 */
function snmp_health_pilot_config_extra_transition(string$source,string$switch,bool$expected,bool$desired):?string
{
    if(!isset(MP_SNMP_HEALTH_OPT_INS[$switch]))return null;
    $overlay=null;$literals=snmp_health_pilot_config_literals($source,$overlay);
    if($literals===null)return null;
    // Only the reviewed composed overlay can gain a missing notification literal. A tagged
    // prefix needs no comma/whitespace rewrite and its inverse restores every original byte.
    $insertable=$overlay!==null&&isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch]);
    $tag='/* snmp-health-insert:'.$switch.' */';
    if(!isset($literals[$switch])){
        if(!$insertable||$expected||!$desired||str_contains($source,$tag)
            ||$literals['allow_v2c']['value']!==false||$literals['polling_enabled']['value']!==true)return null;
        $updated=substr_replace($source,$tag."'".$switch."'=>true,",$overlay['start'],0);
        $check=snmp_health_pilot_config_literals($updated);
        return($check[$switch]['value']??null)===true?$updated:null;
    }
    if($literals[$switch]['value']!==$expected)return null;
    $restoreTag='/* snmp-health-restore:'.$switch.':';
    if(str_contains($source,$restoreTag)){
        if($desired||substr_count($source,$restoreTag)!==1)return null;
        $position=strpos($source,$restoreTag);$prior=substr($source,$position+strlen($restoreTag),5);
        $prefix=$restoreTag.$prior.' */';
        if(strtolower($prior)!=='false'||substr($source,$position,strlen($prefix))!==$prefix
            ||$position+strlen($prefix)!==$literals[$switch]['start'])return null;
        $updated=substr_replace($source,$prior,$position,strlen($prefix)+$literals[$switch]['length']);
        $check=snmp_health_pilot_config_literals($updated);
        return($check[$switch]['value']??null)===false?$updated:null;
    }
    if(!$desired&&$insertable&&str_contains($source,$tag)){
        $fragment=$tag."'".$switch."'=>".($expected?'true':'false').',';
        if(substr_count($source,$fragment)!==1)return null;
        $position=strpos($source,$fragment);
        if($position+strlen($tag."'".$switch."'=>")!==$literals[$switch]['start'])return null;
        $updated=substr_replace($source,'',$position,strlen($fragment));
        $check=snmp_health_pilot_config_literals($updated);
        if($check===null||isset($check[$switch]))return null;
        unset($literals[$switch]);
        foreach($literals as$key=>$slot)if(($check[$key]['value']??null)!==$slot['value'])return null;
        return$updated;
    }
    /* Discovery may already be on beside health by its own opt-in; the controller's runtime-after
       check proves the admission still opens the gate with both. */
    if($desired&&($literals['allow_v2c']['value']!==false||$literals['polling_enabled']['value']!==true))return null;
    if($expected===$desired)return$source;
    $slot=$literals[$switch];$replacement=$desired?'true':'false';
    $original=substr($source,$slot['start'],$slot['length']);
    // Preserve the spelling of an existing FALSE/False token as well as all surrounding bytes.
    if($desired&&$original!=='false')$replacement=$restoreTag.$original.' */true';
    $updated=substr_replace($source,$replacement,$slot['start'],$slot['length']);
    $check=snmp_health_pilot_config_literals($updated);
    if($check===null||($check[$switch]['value']??null)!==$desired)return null;
    foreach(['discovery_enabled','polling_enabled','allow_v2c']as$key)
        if($check[$key]['value']!==$literals[$key]['value'])return null;
    if(substr($source,0,$slot['start'])!==substr($updated,0,$slot['start'])
        ||substr($source,$slot['start']+$slot['length'])!==substr($updated,$slot['start']+strlen($replacement)))return null;
    return$updated;
}

/**
 * Change only the core `discovery_enabled` literal. Turning it on needs the ongoing health posture
 * (polling on, v2c off); turning it off is allowed in any drift. Every other byte, including the
 * other core gates and both extra switches, must round-trip.
 */
function snmp_health_pilot_config_discovery_transition(string$source,bool$expected,bool$desired):?string
{
    $literals=snmp_health_pilot_config_literals($source);
    if($literals===null||$literals['discovery_enabled']['value']!==$expected)return null;
    if($desired&&($literals['allow_v2c']['value']!==false||$literals['polling_enabled']['value']!==true))return null;
    if($expected===$desired)return$source;
    $slot=$literals['discovery_enabled'];$replacement=$desired?'true':'false';
    $updated=substr_replace($source,$replacement,$slot['start'],$slot['length']);
    $check=snmp_health_pilot_config_literals($updated);
    if($check===null||$check['discovery_enabled']['value']!==$desired)return null;
    foreach(array_merge(['polling_enabled','allow_v2c'],array_keys(MP_SNMP_HEALTH_OPT_INS))as$key)
        if(($check[$key]['value']??null)!==($literals[$key]['value']??null))return null;
    if(substr($source,0,$slot['start'])!==substr($updated,0,$slot['start'])
        ||substr($source,$slot['start']+$slot['length'])!==substr($updated,$slot['start']+strlen($replacement)))return null;
    return$updated;
}

function snmp_health_pilot_config_transition(string $source,bool $expected,bool $desired): ?string
{
    $literals=snmp_health_pilot_config_literals($source);
    if($literals===null||$literals['discovery_enabled']['value']!==false
        ||$literals['allow_v2c']['value']!==false||$literals['polling_enabled']['value']!==$expected)return null;
    if($expected===$desired)return$source;
    $slot=$literals['polling_enabled'];$replacement=$desired?'true':'false';
    $updated=substr_replace($source,$replacement,$slot['start'],$slot['length']);
    $check=snmp_health_pilot_config_literals($updated);
    if($check===null||$check['discovery_enabled']['value']!==false||$check['allow_v2c']['value']!==false
        ||$check['polling_enabled']['value']!==$desired)return null;
    if(substr($source,0,$slot['start'])!==substr($updated,0,$slot['start'])
        ||substr($source,$slot['start']+$slot['length'])!==substr($updated,$slot['start']+strlen($replacement)))return null;
    return$updated;
}

/** Emergency kill: change only polling true->false even when discovery/v2c have independently drifted. */
function snmp_health_pilot_config_kill_polling(string$source):?string
{
    $literals=snmp_health_pilot_config_literals($source);if($literals===null)return null;
    if($literals['polling_enabled']['value']===false)return$source;
    $slot=$literals['polling_enabled'];$updated=substr_replace($source,'false',$slot['start'],$slot['length']);
    $check=snmp_health_pilot_config_literals($updated);
    if($check===null||$check['polling_enabled']['value']!==false
        ||substr($source,0,$slot['start'])!==substr($updated,0,$slot['start'])
        ||substr($source,$slot['start']+$slot['length'])!==substr($updated,$slot['start']+5))return null;
    return$updated;
}

/**
 * Device ids opted in to one extra operation by a currently valid ongoing admission. A bounded
 * pilot, a stopping admission, a malformed state or an unknown switch always yields none.
 * @return list<int>
 */
function snmp_health_admission_opt_in(?array$window,string$switch,?DateTimeImmutable$now=null):array
{
    $member=MP_SNMP_HEALTH_OPT_INS[$switch]??null;
    if($member===null||$window===null)return[];
    $safe=snmp_health_pilot_window_sanitize($window,$now,false);
    if($safe===null||$safe['kind']!==MP_SNMP_HEALTH_MONITORING_KIND)return[];
    return$safe[$member]??[];
}

/**
 * Whether an admission lets one extra operation touch one exact device. A bounded pilot keeps its
 * original all-targets-until-the-deadline scope. Ongoing monitoring admits only devices that the
 * reviewed controller step opted in by name for that operation; one operation's opt-in never
 * admits another operation.
 */
function snmp_health_extra_window_admits(?array$window,string$switch,int$deviceId,?DateTimeImmutable$now=null):bool
{
    if($window===null||$deviceId<=0||!isset(MP_SNMP_HEALTH_OPT_INS[$switch]))return false;
    $safe=snmp_health_pilot_window_sanitize($window,$now,false);
    if($safe===null)return false;
    if($safe['kind']===MP_SNMP_HEALTH_PILOT_KIND)return snmp_health_pilot_window_deadline($safe,$now)!==null;
    return in_array($deviceId,snmp_health_admission_opt_in($safe,$switch,$now),true);
}

/**
 * The only expiry an extra operation's lease may get: the normal lease step, never past the
 * generation's total cap from its claim time, and never past a bounded pilot's deadline. Null
 * means stop now.
 */
function snmp_health_extra_lease_expiry(array$window,DateTimeImmutable$now,DateTimeImmutable$acquiredAt,
    int$leaseSec,int$maxSec):?DateTimeImmutable
{
    $safe=snmp_health_pilot_window_sanitize($window,$now,false);
    if($safe===null||$leaseSec<=0||$maxSec<=0||$acquiredAt>$now)return null;
    $expiry=$now->modify('+'.$leaseSec.' seconds');
    $cap=$acquiredAt->modify('+'.$maxSec.' seconds');
    if($cap<$expiry)$expiry=$cap;
    if($safe['kind']===MP_SNMP_HEALTH_PILOT_KIND){
        $deadline=snmp_health_pilot_window_deadline($safe,$now);
        if($deadline===null)return null;
        if($deadline<$expiry)$expiry=$deadline;
    }
    return$expiry>$now?$expiry:null;
}

/** The health-only identity of an admission: opt-ins change what may run beside health, not health. */
function snmp_health_admission_core(array$state):array
{
    foreach(MP_SNMP_HEALTH_OPT_INS as$member)unset($state[$member]);
    foreach(MP_SNMP_HEALTH_OPT_IN_STARTS as$member)unset($state[$member]);
    unset($state[MP_SNMP_DISCOVERY_OPT_IN]);
    return$state;
}

/**
 * Canonical admission with one opt-in replaced. An empty list removes the member. Null when the
 * result is not a valid ongoing admission (unknown switch, device outside the admitted targets).
 */
function snmp_health_admission_with_opt_in(array$window,string$switch,array$deviceIds,?DateTimeImmutable$now=null):?array
{
    $member=MP_SNMP_HEALTH_OPT_INS[$switch]??null;
    if($member===null||($window['kind']??null)!==MP_SNMP_HEALTH_MONITORING_KIND)return null;
    unset($window[$member]);
    $startMember=MP_SNMP_HEALTH_OPT_IN_STARTS[$switch]??null;
    if($startMember!==null){
        unset($window[$startMember]);
        if($deviceIds!==[])$window[$startMember]=snmp_collector_now($now)->format('Y-m-d\TH:i:s\Z');
    }
    if($deviceIds!==[]){sort($deviceIds,SORT_NUMERIC);$window[$member]=array_values($deviceIds);}
    return snmp_health_pilot_window_sanitize($window,$now,false,($window['status']??null)==='stopping');
}

/**
 * Device ids named by an extra-operation controller invocation, only when the invocation's tenant,
 * client and agent match an active ongoing admission and every named target is one of its exact
 * admitted targets (profile, collector, device and address). Null otherwise.
 * @return list<int>|null
 */
function snmp_health_extra_scope_device_ids(?array$admission,array$spec,bool$requireAll=false):?array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    $current=$admission===null?null:snmp_health_pilot_window_sanitize($admission,null,false);
    if($safe===null||$safe['duration_hours']!==null||$current===null
        ||$current['kind']!==MP_SNMP_HEALTH_MONITORING_KIND||$current['tenant_id']!==$safe['tenant_id']
        ||$current['client_id']!==$safe['client_id']||$current['agent_id']!==$safe['agent_id'])return null;
    $admitted=snmp_health_pilot_contract_targets_identity($current['targets']);
    if($admitted===null||($requireAll&&$safe['targets']!==$admitted))return null;
    $ids=[];
    foreach($safe['targets']as$target){
        if(!in_array($target,$admitted,true))return null;
        $ids[]=$target['device_id'];
    }
    sort($ids,SORT_NUMERIC);
    return$ids;
}

/** All additive tables consumed by an extra operation must exist before it may be switched on. */
function snmp_health_extra_schema_ready(PDO$pdo,string$switch):bool
{
    if($switch==='interfaces_enabled'){
        require_once __DIR__.'/snmp_interfaces.php';
        return snmp_interface_schema_available($pdo)&&snmp_interface_history_schema_available($pdo);
    }
    if($switch==='lldp_topology_enabled'){
        require_once __DIR__.'/snmp_lldp_topology.php';
        return snmp_lldp_schema_available($pdo);
    }
    if($switch==='alerts_enabled')return snmp_network_alerts_schema_available($pdo);
    if($switch==='rules_enabled'){
        require_once __DIR__.'/snmp_interfaces.php';
        return snmp_network_rules_schema_available($pdo)&&snmp_interface_schema_available($pdo)
            &&snmp_interface_history_schema_available($pdo);
    }
    return false;
}

/** *_ok retains strict opt-in checks; overall ok allows notification warnings beside ongoing health. */
function snmp_health_pilot_runtime_preflight(array$raw,bool$expectedPolling,bool$ongoing=false,?array$window=null):array
{
    $discovery=($raw['discovery_enabled']??null)===false;
    /* Scanning beside ongoing monitoring: every runtime scan is consent-scoped per client, so a
       literal true is accepted beside a loaded ongoing admission without a file opt-in. The legacy
       `discovery_profile_ids` count is still reported. Callers without an admission (start, audit)
       stay strict. */
    $discoveryProfiles=$ongoing&&is_array($window)?count(is_array($window[MP_SNMP_DISCOVERY_OPT_IN]??null)?$window[MP_SNMP_DISCOVERY_OPT_IN]:[]):0;
    $discoveryOk=$discovery||(($raw['discovery_enabled']??null)===true&&$ongoing&&is_array($window)
        &&($window['kind']??null)===MP_SNMP_HEALTH_MONITORING_KIND);
    $polling=($raw['polling_enabled']??null)===$expectedPolling;
    $v2c=($raw['allow_v2c']??null)===false;
    /* Interface collection never hitchhikes on the health controller's polling transition: absence
       is its documented false default. Beside ongoing monitoring only, a literal true is accepted
       when the admission itself carries an explicit per-device interface opt-in. A caller that
       passes no admission (start, audit, post-start verification) therefore stays strict. */
    $interfaces=($raw['interfaces_enabled']??false)===false;
    $interfaceDevices=$ongoing?count(snmp_health_admission_opt_in($window,'interfaces_enabled')):0;
    $interfacesOk=$interfaces||(($raw['interfaces_enabled']??null)===true&&$interfaceDevices>0);
    /* Link mapping follows the same rule with its own opt-in; it never depends on port listing. */
    $lldp=($raw['lldp_topology_enabled']??false)===false;
    $lldpDevices=$ongoing?count(snmp_health_admission_opt_in($window,'lldp_topology_enabled')):0;
    $lldpOk=$lldp||(($raw['lldp_topology_enabled']??null)===true&&$lldpDevices>0);
    $rules=($raw['rules_enabled']??false)===false;
    $ruleDevices=$ongoing?snmp_health_admission_opt_in($window,'rules_enabled'):[];
    $rulesOk=$rules||(($raw['rules_enabled']??null)===true&&$ruleDevices!==[]);
    // Collection dependencies affect rule evaluation, never ongoing health eligibility.
    $rulesInterfacesOk=($raw['interfaces_enabled']??null)===true&&$interfacesOk
        &&array_diff($ruleDevices,snmp_health_admission_opt_in($window,'interfaces_enabled'))===[];
    $key=snmp_polling_master_secret($raw)!==null;
    $alerts=($raw['alerts_enabled']??false)===false;
    $alertDevices=$ongoing?count(snmp_health_admission_opt_in($window,'alerts_enabled')):0;
    $alertsOk=$alerts||(($raw['alerts_enabled']??null)===true&&$alertDevices>0);
    /* Notification consumers enforce their own opt-ins. A hand flip or a config/admission read
       across disable/compensation must not cancel a health run. No-admission callers stay strict. */
    $ongoingAdmission=$ongoing&&($window['kind']??null)===MP_SNMP_HEALTH_MONITORING_KIND;
    $rulesHealthOk=$rulesOk||($ongoingAdmission&&($raw['rules_enabled']??null)===true);
    $alertsHealthOk=$alertsOk||($ongoingAdmission&&($raw['alerts_enabled']??null)===true);
    return['ok'=>$discoveryOk&&$polling&&$v2c&&$interfacesOk&&$lldpOk&&$rulesHealthOk&&$key&&$alertsHealthOk,'discovery_off'=>$discovery,
        'discovery_ok'=>$discoveryOk,'discovery_opted_in'=>$discoveryProfiles,
        'polling_expected'=>$polling,'v2c_off'=>$v2c,'interfaces_off'=>$interfaces,'interfaces_ok'=>$interfacesOk,
        'interfaces_opted_in'=>$interfaceDevices,
        'lldp_off'=>$lldp,'lldp_ok'=>$lldpOk,'lldp_opted_in'=>$lldpDevices,
        'rules_off'=>$rules,'rules_ok'=>$rulesOk,'rules_opted_in'=>count($ruleDevices),
        'rules_interfaces_ok'=>$rulesInterfacesOk,
        'alerts_off'=>$alerts,'alerts_ok'=>$alertsOk,'alerts_opted_in'=>$alertDevices,'key_ready'=>$key];
}

/** Plain-language names for health blockers and notification warnings. */
const MP_SNMP_MONITORING_GATE_LABELS=[
    'stop_requested'=>'A monitoring Stop that has not finished',
    'polling_enabled'=>'Ongoing checks (polling_enabled)',
    'discovery_enabled'=>'Network scanning (discovery_enabled)',
    'allow_v2c'=>'SNMP v2c (allow_v2c)',
    'interfaces_enabled'=>'Port listing (interfaces_enabled)',
    'lldp_topology_enabled'=>'Link mapping (lldp_topology_enabled)',
    'rules_enabled'=>'Interface alert rules (rules_enabled)',
    'alerts_enabled'=>'Network availability alerts (alerts_enabled)',
    'credential_master_key_b64'=>'SNMP credential key (credential_master_key_b64)',
    'admission_unreadable'=>'The monitoring admission on the server (snmp-health-pilot-window.json)',
];

/**
 * Explain, without changing anything, whether the effective SNMP gate is refusing recurring health
 * polling for the loaded admission, and which switch causes it. It replays the exact inputs that
 * snmp_foundation_settings() hands to snmp_foundation_effective_gates(), so `blocked` cannot drift
 * from the real gate. Pure: the caller supplies raw network_snmp config, the sanitized admission
 * from snmp_health_pilot_window_load() (or null) and whether the STOP marker is present.
 * @return array{admitted:bool,kind:?string,tenant_id:?int,client_id:?int,targets:int,blocked:bool,stop_requested:bool,blocking:list<array{switch:string,label:string,state:string}>,warnings:list<array{switch:string,label:string,state:string}>,line:string}
 */
function snmp_health_monitoring_gate_status(array$raw,?array$window,bool$stopRequested,?array$refusedState=null):array
{
    $kind=is_array($window)&&in_array($window['kind']??null,[MP_SNMP_HEALTH_PILOT_KIND,MP_SNMP_HEALTH_MONITORING_KIND],true)
        ?(string)$window['kind']:null;
    $admitted=$kind!==null&&!$stopRequested;
    $out=['admitted'=>$admitted,'kind'=>$admitted?$kind:null,
        'tenant_id'=>$admitted?(int)($window['tenant_id']??0):null,
        'client_id'=>$admitted?(int)($window['client_id']??0):null,
        'targets'=>$admitted&&is_array($window['targets']??null)?count($window['targets']):0,
        'blocked'=>false,'stop_requested'=>$stopRequested,'admission_unreadable'=>false,'blocking'=>[],'warnings'=>[],'line'=>''];
    $reason=static function(string$switch,string$state)use(&$out):void{
        $out['blocking'][]=['switch'=>$switch,'label'=>MP_SNMP_MONITORING_GATE_LABELS[$switch],'state'=>$state];
    };
    if($stopRequested){
        /* STOP hides the admission from every request path, so its owner is unknown here. */
        $out['blocked']=true;$reason('stop_requested','present');
        $out['line']='snmp-monitoring-gate: blocked by stop_requested (a Stop has not finished; no admission is readable)';
        return$out;
    }
    if(!$admitted&&$refusedState!==null){
        /* The admission file exists but every request path refuses it (malformed, forged opt-in,
           wrong ownership, expired pilot, a rollback below the opt-in schema): health is off. The
           owner below is read only to scope the warning and authorizes nothing. */
        $out['blocked']=true;$out['admission_unreadable']=true;
        $out['tenant_id']=$refusedState['tenant_id'];$out['client_id']=$refusedState['client_id'];
        $reason('admission_unreadable','unreadable');
        $out['line']='snmp-monitoring-gate: blocked by admission_unreadable (the admission file exists but is refused;'
            .' tenant='.($refusedState['tenant_id']??'unknown').' client='.($refusedState['client_id']??'unknown').')';
        return$out;
    }
    if(!$admitted){$out['line']='snmp-monitoring-gate: no active admission';return$out;}
    $discovery=($raw['discovery_enabled']??false)===true;
    $polling=($raw['polling_enabled']??false)===true;
    $v2c=($raw['allow_v2c']??false)===true;
    $ongoing=$kind===MP_SNMP_HEALTH_MONITORING_KIND;
    $preflight=snmp_health_pilot_runtime_preflight($raw,true,true,$window);
    $optedIn=$ongoing&&$discovery&&$preflight['ok'];
    $effective=snmp_foundation_effective_gates($discovery,$polling,$v2c,true,false,!$ongoing||$preflight['ok'],true,$optedIn);
    $out['blocked']=$effective['polling']!==true;
    if(!$polling)$reason('polling_enabled','off');
    if($ongoing){
        foreach(['discovery_ok'=>'discovery_enabled','v2c_off'=>'allow_v2c','interfaces_ok'=>'interfaces_enabled',
            'lldp_ok'=>'lldp_topology_enabled','rules_ok'=>'rules_enabled','alerts_ok'=>'alerts_enabled']as$flag=>$switch){
            if($preflight[$flag]===true)continue;
            $state=($raw[$switch]??null)!==true?'not_off':(isset(MP_SNMP_HEALTH_OPT_INS[$switch])?'on_without_opt_in':'on');
            if(in_array($switch,['alerts_enabled','rules_enabled'],true)&&$state==='on_without_opt_in'){
                $out['warnings'][]=['switch'=>$switch,'label'=>MP_SNMP_MONITORING_GATE_LABELS[$switch],'state'=>$state];
                continue;
            }
            $reason($switch,$state);
        }
        if(($raw['rules_enabled']??null)===true&&$preflight['rules_opted_in']>0&&!$preflight['rules_interfaces_ok'])
            $out['warnings'][]=['switch'=>'rules_enabled','label'=>MP_SNMP_MONITORING_GATE_LABELS['rules_enabled'],
                'state'=>'interfaces_required'];
        if($preflight['key_ready']!==true)$reason('credential_master_key_b64','missing');
    }else{
        if($discovery)$reason('discovery_enabled','on');
        if($v2c)$reason('allow_v2c','on');
    }
    $scope=($ongoing?'ongoing':'bounded pilot').' admission tenant='.$out['tenant_id'].' client='.$out['client_id']
        .' targets='.$out['targets'];
    $out['line']=$out['blocked']
        ?'snmp-monitoring-gate: blocked by '.implode(',',array_column($out['blocking'],'switch')).' ('.$scope.')'
        :'snmp-monitoring-gate: polling allowed ('.$scope.')';
    foreach($out['warnings']as$warning)
        $out['line'].='; '.$warning['switch'].' warning: '.$warning['state'].' (health polling unaffected)';
    return$out;
}

/** Live wrapper for request paths and the controller. Never throws; an unreadable state reads as no admission. */
function snmp_health_monitoring_gate_status_current(?array$raw=null):array
{
    if($raw===null){$configured=cfg('network_snmp',[]);$raw=is_array($configured)?$configured:[];}
    $stop=snmp_health_pilot_stop_marker_present();$window=null;
    if(!$stop){try{$window=snmp_health_pilot_window_load();}catch(Throwable$ignored){$window=null;}}
    $refused=!$stop&&$window===null?snmp_health_pilot_refused_state_peek():null;
    return snmp_health_monitoring_gate_status($raw,$window,$stop,$refused);
}

/**
 * When the fixed admission path holds an object that snmp_health_pilot_window_load() refuses,
 * return just enough to scope a warning: the claimed tenant and client when they are positive
 * integers, otherwise null each. Null when nothing is there. This never authorizes any work.
 * @return array{tenant_id:?int,client_id:?int}|null
 */
function snmp_health_pilot_refused_state_peek():?array
{
    if(!snmp_health_pilot_state_exists())return null;
    $out=['tenant_id'=>null,'client_id'=>null];$path=MP_SNMP_HEALTH_PILOT_STATE_PATH;
    if(is_link($path)||!is_file($path)||(int)@filesize($path)>8192)return$out;
    $json=@file_get_contents($path,false,null,0,8193);
    $decoded=is_string($json)?json_decode($json,true,32):null;
    if(!is_array($decoded))return$out;
    return snmp_health_pilot_refused_state_owner($decoded);
}

/** @return array{tenant_id:?int,client_id:?int} */
function snmp_health_pilot_refused_state_owner(array$decoded):array
{
    $id=static fn($v):?int=>is_int($v)&&$v>0?$v:null;
    return['tenant_id'=>$id($decoded['tenant_id']??null),'client_id'=>$id($decoded['client_id']??null)];
}

function snmp_health_pilot_utc(string$value):?DateTimeImmutable
{
    if(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$value)!==1)return null;
    $utc=new DateTimeZone('UTC');$time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,$utc);
    $errors=DateTimeImmutable::getLastErrors();
    if($time===false||($errors!==false&&($errors['warning_count']!==0||$errors['error_count']!==0))
        ||$time->format('Y-m-d\TH:i:s\Z')!==$value)return null;
    return$time;
}

/** @return array<string,mixed>|null exact, secret-free pilot or ongoing admission */
function snmp_health_pilot_window_sanitize($raw,?DateTimeImmutable$now=null,bool$allowExpired=false,
    bool$allowStopping=false):?array
{
    if(!is_array($raw)||array_is_list($raw))return null;
    $kind=$raw['kind']??null;
    $ongoing=$kind===MP_SNMP_HEALTH_MONITORING_KIND;
    if(!$ongoing&&$kind!==MP_SNMP_HEALTH_PILOT_KIND)return null;
    $status=$raw['status']??null;
    if($status!=='active'&&!($allowStopping&&$ongoing&&$status==='stopping'))return null;
    $keys=array_keys($raw);sort($keys);
    $common=['agent_id','client_id','duration_hours','expires_at','kind','started_at','status','targets','tenant_id'];
    /* Opt-in members are optional and exist only on an ongoing admission; an empty member is not
       canonical (absence means no device), so it is refused rather than normalised. */
    $optInMembers=array_values(array_filter($keys,static fn(string$key):bool=>in_array($key,MP_SNMP_HEALTH_OPT_INS,true)
        ||in_array($key,MP_SNMP_HEALTH_OPT_IN_STARTS,true)
        ||$key===MP_SNMP_DISCOVERY_OPT_IN));
    if($optInMembers!==[]&&!$ongoing)return null;
    $keys=array_values(array_diff($keys,$optInMembers));
    if($keys!==($ongoing?array_merge(['admission_id'],$common):$common))return null;
    if($ongoing&&($raw['duration_hours']!==null||$raw['expires_at']!==null||!is_string($raw['admission_id'])
        ||preg_match('/^[a-f0-9]{32}$/D',$raw['admission_id'])!==1))return null;
    $contracts=snmp_health_pilot_contract_targets_sanitize($raw['targets']??null);
    $spec=snmp_health_pilot_spec_sanitize(['tenant_id'=>$raw['tenant_id']??null,'client_id'=>$raw['client_id']??null,
        'agent_id'=>$raw['agent_id']??null,'duration_hours'=>$raw['duration_hours']??null,
        'targets'=>$contracts===null?null:snmp_health_pilot_contract_targets_identity($contracts)],!$ongoing);
    $started=is_string($raw['started_at'])?snmp_health_pilot_utc($raw['started_at']):null;
    $clock=snmp_collector_now($now);
    if($spec===null||$contracts===null||$started===null||$started>$clock)return null;
    if(!$ongoing){
        $expires=is_string($raw['expires_at'])?snmp_health_pilot_utc($raw['expires_at']):null;
        if($expires===null||$expires->getTimestamp()-$started->getTimestamp()!==$spec['duration_hours']*3600
            ||(!$allowExpired&&$expires<=$clock))return null;
    }
    $state=['kind'=>$kind,'status'=>$status,'tenant_id'=>$spec['tenant_id'],
        'client_id'=>$spec['client_id'],'agent_id'=>$spec['agent_id'],'duration_hours'=>$spec['duration_hours'],
        'started_at'=>$raw['started_at'],'expires_at'=>$raw['expires_at'],
        'targets'=>$contracts];
    if($ongoing)$state['admission_id']=$raw['admission_id'];
    if($optInMembers!==[]){
        $admitted=array_map(static fn(array$target):int=>$target['device_id'],$contracts);
        foreach(MP_SNMP_HEALTH_OPT_INS as$member){
            if(!array_key_exists($member,$raw))continue;
            $ids=snmp_health_admission_opt_in_sanitize($raw[$member],$admitted);
            if($ids===null)return null;
            $state[$member]=$ids;
        }
        foreach(MP_SNMP_HEALTH_OPT_IN_STARTS as$switch=>$member){
            $idsMember=MP_SNMP_HEALTH_OPT_INS[$switch];
            if(array_key_exists($idsMember,$raw)!==array_key_exists($member,$raw))return null;
            if(!array_key_exists($member,$raw))continue;
            $since=is_string($raw[$member])?snmp_health_pilot_utc($raw[$member]):null;
            if($since===null||$since<$started||$since>$clock)return null;
            $state[$member]=$raw[$member];
        }
        if(array_diff($state['rules_device_ids']??[],$state['interfaces_device_ids']??[])!==[])return null;
        if(array_key_exists(MP_SNMP_DISCOVERY_OPT_IN,$raw)){
            $healthProfiles=array_map(static fn(array$target):int=>$target['profile_id'],$contracts);
            $ids=snmp_discovery_admission_opt_in_sanitize($raw[MP_SNMP_DISCOVERY_OPT_IN],$healthProfiles);
            if($ids===null)return null;
            $state[MP_SNMP_DISCOVERY_OPT_IN]=$ids;
        }
    }
    return $state;
}

/**
 * Discovery profile ids: a strictly increasing, non-empty list of positive ints, disjoint from the
 * admitted health profiles. Anything else (an overlap with health included) fails the whole
 * admission closed, which stops health and every scan alike rather than guessing.
 * @return list<int>|null
 */
function snmp_discovery_admission_opt_in_sanitize($raw,array$healthProfileIds):?array
{
    if(!is_array($raw)||!array_is_list($raw)||$raw===[]||count($raw)>MP_SNMP_HEALTH_PILOT_MAX_TARGETS)return null;
    $previous=0;
    foreach($raw as$id){
        if(!is_int($id)||$id<=$previous||in_array($id,$healthProfileIds,true))return null;
        $previous=$id;
    }
    return$raw;
}

/**
 * A per-device opt-in is a strictly increasing, non-empty list of admitted device ids. Anything else
 * (strings, duplicates, unsorted, a device outside the admission) fails the whole admission closed.
 * @return list<int>|null
 */
function snmp_health_admission_opt_in_sanitize($raw,array$admittedDeviceIds):?array
{
    if(!is_array($raw)||!array_is_list($raw)||$raw===[]||count($raw)>MP_SNMP_HEALTH_PILOT_MAX_TARGETS)return null;
    $previous=0;
    foreach($raw as$id){
        if(!is_int($id)||$id<=$previous||!in_array($id,$admittedDeviceIds,true))return null;
        $previous=$id;
    }
    return$raw;
}

/** True only when the post-read path still names the exact opened file and safety metadata. */
function snmp_health_pilot_state_file_unchanged($opened,$after):bool
{
    if(!is_array($opened)||!is_array($after))return false;
    foreach(['dev','ino','uid','gid','mode','nlink','size','mtime','ctime']as$key)
        if(!array_key_exists($key,$opened)||!array_key_exists($key,$after)
            ||(int)$after[$key] !== (int)$opened[$key])return false;
    return true;
}

/** Read only the fixed persistent state file, requiring root:eightwest-milepost 0640 under root:eightwest-milepost 0755. */
function snmp_health_pilot_window_load(?DateTimeImmutable$now=null,bool$allowExpired=false,
    ?string$operationLockToken=null,bool$allowStopping=false):?array
{
    $lockOwned=$operationLockToken!==null&&snmp_health_pilot_operation_lock_owned($operationLockToken);
    if(!$lockOwned&&snmp_health_pilot_stop_marker_present())return null;
    $path=MP_SNMP_HEALTH_PILOT_STATE_PATH;$parent=dirname($path);
    if(is_link($parent)||is_link($path)||!function_exists('posix_getgrnam'))return null;
    $group=posix_getgrnam('eightwest-milepost');if(!is_array($group)||!isset($group['gid']))return null;$gid=(int)$group['gid'];
    clearstatcache(true,$path);
    $dir=@lstat($parent);$before=@lstat($path);
    if(!is_array($dir)||!is_array($before)||(($dir['mode']??0)&0170000)!==0040000
        ||(($before['mode']??0)&0170000)!==0100000||(int)$dir['uid']!==0||(int)$before['uid']!==0
        ||(int)$dir['gid']!==$gid||(int)$before['gid']!==$gid
        ||(($dir['mode']??0)&07777)!==0755||(($before['mode']??0)&07777)!==0640||(int)$before['nlink']!==1)return null;
    $handle=@fopen($path,'rb');if($handle===false)return null;
    try{
        $opened=fstat($handle);if(!snmp_health_pilot_state_file_unchanged($before,$opened)
            ||(int)$opened['size']<2||(int)$opened['size']>8192)return null;
        $json=stream_get_contents($handle,8193);if(!is_string($json)||strlen($json)>8192)return null;
        clearstatcache(true,$path);$after=@lstat($path);
        if(is_link($path)||!snmp_health_pilot_state_file_unchanged($opened,$after))return null;
        $lockStillOwned=$operationLockToken!==null&&snmp_health_pilot_operation_lock_owned($operationLockToken);
        if(!$lockStillOwned&&snmp_health_pilot_stop_marker_present())return null;
    }finally{fclose($handle);}
    try{$decoded=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable$e){return null;}
    return snmp_health_pilot_window_sanitize($decoded,$now,$allowExpired,$allowStopping&&$lockStillOwned);
}

function snmp_health_pilot_window_allows(array$state,int$tenantId,int$clientId,int$agentId,int$profileId,
    ?DateTimeImmutable$now=null):bool
{
    $safe=snmp_health_pilot_window_sanitize($state,$now,false);
    if($safe===null||$safe['tenant_id']!==$tenantId||$safe['client_id']!==$clientId||$safe['agent_id']!==$agentId)return false;
    foreach($safe['targets']as$target)if($target['profile_id']===$profileId)return true;
    return false;
}

function snmp_health_pilot_window_allows_agent(array$state,int$tenantId,int$clientId,int$agentId,
    ?DateTimeImmutable$now=null):bool
{
    $safe=snmp_health_pilot_window_sanitize($state,$now,false);
    return$safe!==null&&$safe['tenant_id']===$tenantId&&$safe['client_id']===$clientId&&$safe['agent_id']===$agentId;
}

/** @return array<string,mixed>|null */
function snmp_health_pilot_window_contract(array$state,int$tenantId,int$clientId,int$agentId,int$profileId,
    ?DateTimeImmutable$now=null):?array
{
    $safe=snmp_health_pilot_window_sanitize($state,$now,false);
    if($safe===null||$safe['tenant_id']!==$tenantId||$safe['client_id']!==$clientId||$safe['agent_id']!==$agentId)return null;
    foreach($safe['targets']as$target)if($target['profile_id']===$profileId)return$target;
    return null;
}

/** @return list<array{device_id:int,ip:string}>|null */
function snmp_health_pilot_window_targets(array$state,int$tenantId,int$clientId,int$agentId,int$profileId,
    ?DateTimeImmutable$now=null):?array
{
    $safe=snmp_health_pilot_window_sanitize($state,$now,false);
    if($safe===null||$safe['tenant_id']!==$tenantId||$safe['client_id']!==$clientId||$safe['agent_id']!==$agentId)return null;
    $out=[];foreach($safe['targets']as$target)if($target['profile_id']===$profileId)
        $out[]=['device_id'=>$target['device_id'],'ip'=>$target['ip']];
    return$out===[]?null:$out;
}

function snmp_health_pilot_window_deadline(array$state,?DateTimeImmutable$now=null):?DateTimeImmutable
{
    $safe=snmp_health_pilot_window_sanitize($state,$now,false);
    return $safe!==null&&$safe['kind']===MP_SNMP_HEALTH_PILOT_KIND
        ?snmp_health_pilot_utc($safe['expires_at']):null;
}

/** Ongoing admission still limits each operation to the caller's short lease or envelope expiry. */
function snmp_health_poll_expiry(array $state, DateTimeImmutable $expiry, DateTimeImmutable $now): ?DateTimeImmutable
{
    $safe=snmp_health_pilot_window_sanitize($state,$now);
    if($safe===null||$expiry<=$now)return null;
    if($safe['kind']===MP_SNMP_HEALTH_MONITORING_KIND)return $expiry;
    $deadline=snmp_health_pilot_utc($safe['expires_at']);
    return $deadline<$expiry?$deadline:$expiry;
}

/** Recheck the protected admission after taking DB locks and before publishing work or a result. */
function snmp_health_poll_admission_current(array $expected, ?array $pilotState, ?DateTimeImmutable $now=null): bool
{
    $clock=snmp_collector_now($now);
    $current=$pilotState===null?snmp_health_pilot_window_load($clock):snmp_health_pilot_window_sanitize($pilotState,$clock);
    $wanted=snmp_health_pilot_window_sanitize($expected,$clock);
    /* Adding or removing an extra-operation opt-in rewrites the admission but never changes health
       scope, so an in-flight health generation stays valid. Every other member still must match. */
    return $current!==null&&$wanted!==null&&snmp_health_admission_core($current)===snmp_health_admission_core($wanted);
}

/**
 * Re-read the exact persistent pilot binding without selecting encrypted credential material.
 * One non-retired device per profile and one enabled collector remain hard pilot constraints.
 * @return array<string,mixed>|null
 */
function snmp_health_pilot_runtime_contract_row(PDO$pdo,int$tenantId,int$clientId,int$agentId,array$contract):?array
{
    $safe=snmp_health_pilot_contract_target_sanitize($contract);
    if($safe===null||$tenantId<=0||$clientId<=0||$agentId<=0)return null;
    $st=tenant_prepare($pdo,"SELECT p.id AS profile_id,p.site_id,p.credential_id,p.cidrs_json,p.protocol_policy,
            p.polling_interval_sec,p.is_enabled AS profile_enabled,nc.id AS collector_id,nc.agent_id,
            nc.is_enabled AS collector_enabled,cr.id AS credential_id_check,cr.protocol_version,
            cr.security_level,cr.auth_protocol,cr.privacy_protocol,cr.is_active AS credential_active,
            d.id AS device_id,d.site_id AS device_site_id,a.ip_address AS ip
        FROM network_scan_profiles p
        JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id AND nc.id=? AND nc.agent_id=?
        JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
        JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id
            AND d.discovery_profile_id=p.id AND d.id=? AND d.device_status<>'retired'
        JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id
            AND a.is_primary=1 AND a.ip_address=?
        WHERE p.tenant_id=? AND p.client_id=? AND p.id=?
          AND NOT EXISTS(SELECT 1 FROM network_devices d2 WHERE d2.tenant_id=p.tenant_id
            AND d2.client_id=p.client_id AND d2.discovery_profile_id=p.id AND d2.device_status<>'retired' AND d2.id<>d.id)
          AND NOT EXISTS(SELECT 1 FROM network_device_addresses a2 WHERE a2.tenant_id=d.tenant_id
            AND a2.device_id=d.id AND a2.is_primary=1 AND a2.id<>a.id)
          AND NOT EXISTS(SELECT 1 FROM network_collectors nc2 WHERE nc2.tenant_id=p.tenant_id
            AND nc2.profile_id=p.id AND nc2.is_enabled=1 AND nc2.id<>nc.id)
        FOR UPDATE",$tenantId);
    $st->execute([$safe['collector_id'],$agentId,$safe['device_id'],$safe['ip'],$tenantId,$clientId,$safe['profile_id']]);
    $rows=$st->fetchAll();return is_array($rows)&&count($rows)===1&&is_array($rows[0])?$rows[0]:null;
}

function snmp_health_pilot_runtime_contract_matches(array$contract,array$row,int$agentId,?int$agentSiteId):bool
{
    $safe=snmp_health_pilot_contract_target_sanitize($contract);if($safe===null||$agentId<=0)return false;
    $cidrs=json_decode((string)($row['cidrs_json']??''),true);
    $site=($row['site_id']??null)===null?null:(int)$row['site_id'];
    $deviceSite=($row['device_site_id']??null)===null?null:(int)$row['device_site_id'];
    return(int)($row['profile_id']??0)===$safe['profile_id']&&(int)($row['collector_id']??0)===$safe['collector_id']
        &&(int)($row['agent_id']??0)===$agentId&&(int)($row['credential_id']??0)===$safe['credential_id']
        &&(int)($row['credential_id_check']??0)===$safe['credential_id']&&(int)($row['device_id']??0)===$safe['device_id']
        &&(string)($row['ip']??'')===$safe['ip']&&(int)($row['polling_interval_sec']??0)===$safe['polling_interval_sec']
        &&(string)($row['protocol_policy']??'')==='v3_only'&&(int)($row['profile_enabled']??0)===1
        &&(int)($row['collector_enabled']??0)===1&&(int)($row['credential_active']??0)===1
        &&(string)($row['protocol_version']??'')===$safe['protocol_version']
        &&(string)($row['security_level']??'')===$safe['security_level']
        &&(string)($row['auth_protocol']??'')===$safe['auth_protocol']
        &&(string)($row['privacy_protocol']??'')===$safe['privacy_protocol']
        &&snmp_profile_cidrs_sanitize($cidrs,1)===[$safe['ip'].'/32']
        &&($site===null||$site===$agentSiteId)&&($deviceSite===null||$deviceSite===$site);
}

/** @param array{exit:int,stdout:string,stderr?:string} $result */
function snmp_health_pilot_schema_introspection_ok(array$result):bool
{
    if(($result['exit']??1)!==0||!is_string($result['stdout']??null))return false;
    try{$decoded=json_decode($result['stdout'],true,64,JSON_THROW_ON_ERROR);}catch(Throwable$e){return false;}
    $expected=['network_poll_runs','network_poll_run_targets','network_device_poll_state',
        'network_device_metric_samples','network_device_metric_rollups'];
    return is_array($decoded)&&($decoded['action']??null)==='introspect'
        &&($decoded['schema_ok']??false)===true&&($decoded['drift']??true)===false
        &&($decoded['present_tables']??null)===$expected
        &&(!array_key_exists('mismatches',$decoded)||$decoded['mismatches']===[]);
}

/** @return list<string> */
function snmp_health_pilot_autostop_command(array$spec):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,true);if($safe===null)throw new InvalidArgumentException('invalid pilot spec');
    $cmd=['/usr/bin/systemd-run','--collect','--unit=milepost-snmp-health-pilot-autostop',
        '--on-active='.$safe['duration_hours'].'h','--timer-property=AccuracySec=60s','--property=Type=oneshot',
        '/usr/bin/php','/srv/8west/apps/milepost/current/cron/snmp_health_pilot.php','stop',
        '--tenant-id='.$safe['tenant_id'],'--client-id='.$safe['client_id'],'--agent-id='.$safe['agent_id'],'--automatic'];
    foreach($safe['targets']as$t)$cmd[]='--target='.$t['profile_id'].':'.$t['collector_id'].':'.$t['device_id'].':'.$t['ip'];
    return$cmd;
}

function snmp_health_pilot_lock(PDO$pdo):bool
{
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)');$st->execute([MP_SNMP_HEALTH_PILOT_LOCK]);return(int)$st->fetchColumn()===1;
}
function snmp_health_pilot_unlock(PDO$pdo):void
{
    try{$st=$pdo->prepare('SELECT RELEASE_LOCK(?)');$st->execute([MP_SNMP_HEALTH_PILOT_LOCK]);}catch(Throwable$ignored){}
}

/** @return list<int> all registered tenants, including suspended/closed tenants */
function snmp_health_pilot_tenant_ids(PDO$pdo):array
{
    $rows=$pdo->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval',is_array($rows)?$rows:[]);
}

/**
 * Fixed per-tenant queries used to prove the global runtime is quiet. The query kind is enumerated;
 * caller-supplied table, column, SQL, and state names never reach the driver.
 * @return list<int>
 */
function snmp_health_pilot_active_ids(PDO$pdo,int$tenantId,string$kind,array$exceptProfileIds=[]):array
{
    if($tenantId<=0)throw new InvalidArgumentException('invalid pilot tenant');
    foreach($exceptProfileIds as$id)if(!is_int($id)||$id<=0)throw new InvalidArgumentException('invalid excluded profile');
    $except=$exceptProfileIds===[]?'':' AND %s NOT IN ('.implode(',',array_fill(0,count($exceptProfileIds),'?')).')';
    if($kind==='profiles')
        $statement=tenant_prepare($pdo,'SELECT id FROM network_scan_profiles WHERE tenant_id=? AND is_enabled=1'.sprintf($except,'id').' ORDER BY id',$tenantId);
    elseif($kind==='collectors')
        $statement=tenant_prepare($pdo,'SELECT id FROM network_collectors WHERE tenant_id=? AND is_enabled=1'.sprintf($except,'profile_id').' ORDER BY id',$tenantId);
    elseif($kind==='leases')
        $statement=tenant_prepare($pdo,'SELECT id FROM network_scan_profiles WHERE tenant_id=? AND (lease_owner_agent_id IS NOT NULL OR lease_token_hash IS NOT NULL OR lease_acquired_at IS NOT NULL OR lease_renewed_at IS NOT NULL OR lease_expires_at IS NOT NULL) ORDER BY id',$tenantId);
    elseif($kind==='credential_tests')
        $statement=tenant_prepare($pdo,"SELECT id FROM network_credential_tests WHERE tenant_id=? AND request_status IN ('queued','running') ORDER BY id",$tenantId);
    elseif($kind==='discovery_runs')
        $statement=tenant_prepare($pdo,"SELECT id FROM network_scan_runs WHERE tenant_id=? AND run_status IN ('queued','running') ORDER BY id",$tenantId);
    elseif($kind==='health_runs')
        $statement=tenant_prepare($pdo,"SELECT id FROM network_poll_runs WHERE tenant_id=? AND run_status IN ('queued','running') ORDER BY id",$tenantId);
    elseif($kind==='interface_runs'){
        if(!snmp_collector_interface_runs_available($pdo))return[];
        $statement=tenant_prepare($pdo,"SELECT id FROM network_interface_runs
            WHERE tenant_id=? AND run_status='running' ORDER BY id",$tenantId);
    }
    elseif($kind==='lldp_runs'){
        if(!snmp_collector_lldp_runs_available($pdo))return[];
        $statement=tenant_prepare($pdo,"SELECT id FROM network_lldp_runs
            WHERE tenant_id=? AND run_status='running' ORDER BY id",$tenantId);
    }
    else throw new InvalidArgumentException('invalid fixed active query');
    $params=[$tenantId];if(in_array($kind,['profiles','collectors'],true))$params=array_merge($params,$exceptProfileIds);
    $statement->execute($params);$rows=$statement->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval',is_array($rows)?$rows:[]);
}

function snmp_health_pilot_global_quiet(PDO$pdo,string$kind,bool$exceptScanAdmissions=false,array$targetProfileIds=[]):bool
{
    foreach(snmp_health_pilot_tenant_ids($pdo)as$tenantId){
        $except=$exceptScanAdmissions?snmp_health_pilot_scan_admission_ids($pdo,$tenantId,$targetProfileIds):[];
        if(snmp_health_pilot_active_ids($pdo,$tenantId,$kind,$except)!==[])return false;
    }
    return true;
}

/**
 * Ongoing monitoring may start beside per-client scan admissions: enabled profile and collector
 * rows of a profile whose consent is VALID right now do not count against "everything is off".
 * Rows of a profile with no consent, or a lapsed or revoked one, still count. Live leases and
 * unfinished runs always count, admitted or not (Stop and disable-scanning cancel them first).
 * A start target is never excluded.
 * @return list<int>
 */
function snmp_health_pilot_scan_admission_ids(PDO$pdo,int$tenantId,array$targetProfileIds):array
{
    require_once __DIR__.'/snmp_discovery_consent.php';
    return array_values(array_diff(snmp_discovery_admitted_profile_ids($pdo,$tenantId),array_map('intval',$targetProfileIds)));
}

/** @return array{ok:bool,checks:array<string,mixed>,targets:list<array<string,mixed>>,contract_targets:list<array<string,mixed>>} */
function snmp_health_pilot_db_preflight(PDO$pdo,array$spec,?DateTimeImmutable$now=null,?array$rawSettings=null):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);if($safe===null)throw new InvalidArgumentException('invalid pilot spec');
    $clock=snmp_collector_now($now);$settings=snmp_foundation_settings($rawSettings);
    $checks=['tenant_active'=>false,'client_match'=>false,'agent_match'=>false,'agent_supported'=>false,
        'agent_fresh'=>false,'all_profiles_off'=>false,'all_collectors_off'=>false,'all_leases_clear'=>false,
        'no_credential_tests'=>false,'no_discovery_work'=>false,'no_health_work'=>false,
        'no_interface_work'=>false,'no_lldp_work'=>false,'exact_targets'=>false];
    $tenant=tenant_prepare($pdo,'SELECT t.status,c.id AS client_id FROM tenants t JOIN clients c ON c.tenant_id=t.id WHERE t.id=? AND c.tenant_id=? AND c.id=?',$safe['tenant_id']);
    $tenant->execute([$safe['tenant_id'],$safe['tenant_id'],$safe['client_id']]);$owner=$tenant->fetch();
    $checks['tenant_active']=is_array($owner)&&(string)$owner['status']==='active';
    $checks['client_match']=is_array($owner)&&(int)$owner['client_id']===$safe['client_id'];
    $agentSt=$pdo->prepare('SELECT id,tenant_id,client_id,site_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json FROM agents WHERE id=? AND tenant_id=? AND client_id=?');
    $agentSt->execute([$safe['agent_id'],$safe['tenant_id'],$safe['client_id']]);$agent=$agentSt->fetch();
    $checks['agent_match']=is_array($agent)&&(int)$agent['is_archived']===0&&mp_agent_platform($agent)==='windows';
    $checks['agent_supported']=is_array($agent)&&snmp_health_pilot_agent_supported($agent);
    $freshAfter=$clock->modify('-'.$settings['collector_stale_after_sec'].' seconds')->format('Y-m-d H:i:s');
    $checks['agent_fresh']=is_array($agent)&&(string)($agent['last_seen_at']??'')>=$freshAfter;

    /* Ongoing monitoring may start beside per-client scan admissions (their rows only); a finite
       pilot still needs every profile and collector off. */
    $ongoingStart=$safe['duration_hours']===null;
    $targetProfiles=array_values(array_unique(array_map(static fn(array$t):int=>(int)$t['profile_id'],$safe['targets'])));
    $checks['all_profiles_off']=snmp_health_pilot_global_quiet($pdo,'profiles',$ongoingStart,$targetProfiles);
    $checks['all_collectors_off']=snmp_health_pilot_global_quiet($pdo,'collectors',$ongoingStart,$targetProfiles);
    $checks['all_leases_clear']=snmp_health_pilot_global_quiet($pdo,'leases');
    $checks['no_credential_tests']=snmp_health_pilot_global_quiet($pdo,'credential_tests');
    $checks['no_discovery_work']=snmp_health_pilot_global_quiet($pdo,'discovery_runs');
    $checks['no_health_work']=snmp_health_pilot_global_quiet($pdo,'health_runs');
    /* Code may precede the additive interface migration; the fixed probe makes absence quiet while
       any present running interface generation blocks a new pilot start. */
    $checks['no_interface_work']=snmp_health_pilot_global_quiet($pdo,'interface_runs');
    $checks['no_lldp_work']=snmp_health_pilot_global_quiet($pdo,'lldp_runs');

    $observed=[];$contracts=[];$exact=true;
    foreach($safe['targets']as$target){
        $st=tenant_prepare($pdo,"SELECT p.id AS profile_id,p.client_id,p.site_id,p.credential_id,p.cidrs_json,p.protocol_policy,p.polling_interval_sec,p.is_enabled AS profile_enabled,
                p.lease_owner_agent_id,p.lease_token_hash,p.lease_acquired_at,p.lease_renewed_at,p.lease_expires_at,
                nc.id AS collector_id,nc.agent_id,nc.is_enabled AS collector_enabled,
                cr.protocol_version,cr.security_level,cr.auth_protocol,cr.privacy_protocol,cr.is_active AS credential_active,
                d.id AS device_id,d.client_id AS device_client_id,d.site_id AS device_site_id,d.discovery_profile_id,d.device_status,a.ip_address
            FROM network_scan_profiles p
            JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id AND nc.id=?
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id AND d.discovery_profile_id=p.id AND d.id=?
            JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1 AND a.ip_address=?
            WHERE p.tenant_id=? AND p.client_id=? AND p.id=?",$safe['tenant_id']);
        $st->execute([$target['collector_id'],$target['device_id'],$target['ip'],$safe['tenant_id'],$safe['client_id'],$target['profile_id']]);$row=$st->fetch();
        $cidrs=is_array($row)?json_decode((string)$row['cidrs_json'],true):null;
        $rowOk=is_array($row)&&(int)$row['collector_id']===$target['collector_id']&&(int)$row['agent_id']===$safe['agent_id']
            &&(int)$row['profile_enabled']===0&&(int)$row['collector_enabled']===0
            &&$row['lease_owner_agent_id']===null&&$row['lease_token_hash']===null&&$row['lease_acquired_at']===null
            &&$row['lease_renewed_at']===null&&$row['lease_expires_at']===null
            &&(string)$row['protocol_policy']==='v3_only'&&(string)$row['protocol_version']==='v3'
            &&(string)$row['security_level']==='auth_priv'&&in_array((string)$row['auth_protocol'],['sha1','sha256'],true)
            &&(string)$row['privacy_protocol']==='aes128'&&(int)$row['credential_active']===1
            &&(int)$row['device_client_id']===$safe['client_id']&&(int)$row['discovery_profile_id']===$target['profile_id']
            &&(string)$row['device_status']!=='retired'&&(string)$row['ip_address']===$target['ip']
            &&snmp_profile_cidrs_sanitize($cidrs,1)===[$target['ip'].'/32']
            &&($row['site_id']===null||(int)$row['site_id']===(int)($agent['site_id']??0))
            &&($row['device_site_id']===null||(int)$row['device_site_id']===(int)($row['site_id']??0));
        if(!$rowOk)$exact=false;
        $observed[]=['profile_id'=>$target['profile_id'],'collector_id'=>$target['collector_id'],
            'device_id'=>$target['device_id'],'ip'=>$target['ip'],'ok'=>$rowOk];
        if($rowOk)$contracts[]=['profile_id'=>$target['profile_id'],'collector_id'=>$target['collector_id'],
            'device_id'=>$target['device_id'],'ip'=>$target['ip'],'credential_id'=>(int)$row['credential_id'],
            'protocol_version'=>(string)$row['protocol_version'],'security_level'=>(string)$row['security_level'],
            'auth_protocol'=>(string)$row['auth_protocol'],'privacy_protocol'=>(string)$row['privacy_protocol'],
            'polling_interval_sec'=>(int)$row['polling_interval_sec']];
    }
    $profileIds=array_column($safe['targets'],'profile_id');$marks=implode(',',array_fill(0,count($profileIds),'?'));
    $storedSt=tenant_prepare($pdo,"SELECT d.discovery_profile_id AS profile_id,d.id AS device_id,a.ip_address AS ip
        FROM network_devices d JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1
        WHERE d.tenant_id=? AND d.client_id=? AND d.device_status<>'retired' AND d.discovery_profile_id IN ($marks)
        ORDER BY d.discovery_profile_id,d.id",$safe['tenant_id']);
    $storedSt->execute(array_merge([$safe['tenant_id'],$safe['client_id']],$profileIds));$stored=[];
    foreach($storedSt->fetchAll()as$row)$stored[]=['profile_id'=>(int)$row['profile_id'],'device_id'=>(int)$row['device_id'],'ip'=>(string)$row['ip']];
    $wanted=array_map(static fn(array$t):array=>['profile_id'=>$t['profile_id'],'device_id'=>$t['device_id'],'ip'=>$t['ip']],$safe['targets']);
    $checks['exact_targets']=$exact&&$stored===$wanted;
    $ok=!in_array(false,$checks,true);$contractTargets=snmp_health_pilot_contract_targets_sanitize($contracts);
    return['ok'=>$ok&&$contractTargets!==null,'checks'=>$checks,'targets'=>$observed,
        'contract_targets'=>$contractTargets??[]];
}

/** Enable exactly the selected disabled profile/collector pairs in one transaction. */
function snmp_health_pilot_db_start(PDO$pdo,array$spec,?DateTimeImmutable$now,?array$rawSettings,
    array$expectedContracts,bool$ongoing=false):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,!$ongoing);
    if($safe===null||($ongoing&&$safe['duration_hours']!==null))throw new InvalidArgumentException('invalid pilot spec');
    $expected=snmp_health_pilot_contract_targets_sanitize($expectedContracts);
    if($expected===null)throw new InvalidArgumentException('invalid pilot contract');
    if($pdo->inTransaction())throw new RuntimeException('pilot transaction already active');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
    try{
        $pre=snmp_health_pilot_db_preflight($pdo,$safe,$now,$rawSettings);
        if(!$pre['ok']||$pre['contract_targets']!==$expected)throw new DomainException('pilot preflight refused');
        $activated=[];foreach($safe['targets']as$t){
            if(isset($activated[$t['profile_id']]))continue;$activated[$t['profile_id']]=true;
            $p=tenant_prepare($pdo,'UPDATE network_scan_profiles SET is_enabled=1 WHERE tenant_id=? AND client_id=? AND id=? AND is_enabled=0 AND lease_owner_agent_id IS NULL',$safe['tenant_id']);
            $p->execute([$safe['tenant_id'],$safe['client_id'],$t['profile_id']]);if($p->rowCount()!==1)throw new RuntimeException('profile activation refused');
            $c=tenant_prepare($pdo,'UPDATE network_collectors SET is_enabled=1 WHERE tenant_id=? AND id=? AND profile_id=? AND agent_id=? AND is_enabled=0',$safe['tenant_id']);
            $c->execute([$safe['tenant_id'],$t['collector_id'],$t['profile_id'],$safe['agent_id']]);if($c->rowCount()!==1)throw new RuntimeException('collector activation refused');
        }
        $pdo->commit();return['profiles_enabled'=>count($activated),'collectors_enabled'=>count($activated)];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Turn one extra operation off for exact admitted profiles: cancel its running generations and
 * clear only the profile leases those exact generations still hold. Health runs, health leases,
 * profiles and collectors are never touched, so ongoing health monitoring keeps polling.
 * Notification consumers instead quiesce scoped pending deliveries and hold no leases.
 * @return array<string,int>
 */
function snmp_health_extra_db_disable(PDO$pdo,array$spec,string$switch):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    if($safe===null||!isset(MP_SNMP_HEALTH_OPT_INS[$switch]))throw new InvalidArgumentException('invalid extra scope');
    /* These consumers hold no polling leases. Quiesce their pending deliveries only, retaining
       incidents, policies and health evidence. The enable step also uses this to discard old mail. */
    if(isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch])){
        return snmp_network_notification_quiesce($pdo,$safe,$switch);
    }
    if($switch==='interfaces_enabled'){
        if(!snmp_collector_interface_runs_available($pdo))return['runs_cancelled'=>0,'leases_cleared'=>0];
    }elseif($switch==='lldp_topology_enabled'){
        if(!snmp_collector_lldp_runs_available($pdo))return['runs_cancelled'=>0,'leases_cleared'=>0];
    }else throw new InvalidArgumentException('invalid extra operation');
    if($pdo->inTransaction())throw new RuntimeException('extra transaction already active');
    $profileIds=array_values(array_unique(array_map('intval',array_column($safe['targets'],'profile_id'))));
    sort($profileIds,SORT_NUMERIC);$marks=implode(',',array_fill(0,count($profileIds),'?'));
    $pdo->beginTransaction();
    try{
        /* Same lock order as producers and Stop: tenant registry row, then the exact profiles. */
        $tenantLock=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $tenantLock->execute([$safe['tenant_id']]);
        if((string)($tenantLock->fetchColumn()?:'')==='')throw new DomainException('extra tenant fence refused');
        $profileLock=tenant_prepare($pdo,"SELECT id FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND id IN ($marks) ORDER BY id FOR UPDATE",$safe['tenant_id']);
        $profileLock->execute(array_merge([$safe['tenant_id'],$safe['client_id']],$profileIds));
        if(array_map('intval',$profileLock->fetchAll(PDO::FETCH_COLUMN))!==$profileIds)
            throw new DomainException('extra profile fence refused');
        $runs=$switch==='interfaces_enabled'
            ?tenant_prepare($pdo,"SELECT id,profile_id,collector_agent_id,lease_generation FROM network_interface_runs
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running' ORDER BY id FOR UPDATE",$safe['tenant_id'])
            :tenant_prepare($pdo,"SELECT id,profile_id,collector_agent_id,lease_generation FROM network_lldp_runs
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running' ORDER BY id FOR UPDATE",$safe['tenant_id']);
        $runs->execute(array_merge([$safe['tenant_id']],$profileIds));$running=$runs->fetchAll();
        if($switch==='interfaces_enabled'&&snmp_collector_interface_state_available($pdo)){
            $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                    i.updated_at=GREATEST(i.updated_at,?)
                WHERE r.tenant_id=? AND r.profile_id IN ($marks) AND r.run_status='running'",$safe['tenant_id']);
            $quiet->execute(array_merge([snmp_collector_db_time(snmp_collector_now()),$safe['tenant_id']],$profileIds));
        }
        $cancel=$switch==='interfaces_enabled'
            ?tenant_prepare($pdo,"UPDATE network_interface_runs
                SET run_status='cancelled',failure_code='',interface_count=0,sys_uptime_ticks=NULL,
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running'",$safe['tenant_id'])
            :tenant_prepare($pdo,"UPDATE network_lldp_runs
                SET run_status='cancelled',failure_code='',neighbor_count=0,sys_uptime_ticks=NULL,
                    remote_table_change_ticks=NULL,local_chassis_subtype=NULL,local_chassis_id_hex='',
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running'",$safe['tenant_id']);
        $cancel->execute(array_merge([$safe['tenant_id']],$profileIds));$cancelled=$cancel->rowCount();
        $cleared=0;
        foreach(is_array($running)?$running:[]as$run){
            $clear=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                    lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND client_id=? AND id=? AND lease_owner_agent_id=? AND lease_generation=?',$safe['tenant_id']);
            $clear->execute([$safe['tenant_id'],$safe['client_id'],(int)$run['profile_id'],
                (int)$run['collector_agent_id'],(int)$run['lease_generation']]);
            $cleared+=$clear->rowCount();
        }
        $pdo->commit();return['runs_cancelled'=>$cancelled,'leases_cleared'=>$cleared];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Cancel only selected unfinished health runs, disable exact rows, and clear only their leases.
 * A caller that already matched the invocation to the root-owned state may treat device/address
 * drift as evidence instead of authorization; tenant/client/profile/collector/agent fences remain
 * mandatory in either mode.
 */
function snmp_health_pilot_db_stop(PDO$pdo,array$spec,bool$stateScopeMatched=false):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);if($safe===null)throw new InvalidArgumentException('invalid pilot spec');
    if($pdo->inTransaction())throw new RuntimeException('pilot transaction already active');
    $profileIds=array_values(array_unique(array_map('intval',array_column($safe['targets'],'profile_id'))));
    sort($profileIds,SORT_NUMERIC);$marks=implode(',',array_fill(0,count($profileIds),'?'));
    $pdo->beginTransaction();
    try{
        /* Producers take the tenant registry row before agent/profile locks. Stop must use that
           same order so an in-flight claim/materializer either finishes before this cancellation
           sweep or starts only after the profiles have been disabled and their leases cleared. */
        $tenantLock=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $tenantLock->execute([$safe['tenant_id']]);
        if((string)($tenantLock->fetchColumn()?:'')==='')throw new DomainException('pilot stop tenant fence refused');
        $profileLock=tenant_prepare($pdo,"SELECT id FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND id IN ($marks) ORDER BY id FOR UPDATE",$safe['tenant_id']);
        $profileLock->execute(array_merge([$safe['tenant_id'],$safe['client_id']],$profileIds));
        $lockedProfileIds=array_map('intval',$profileLock->fetchAll(PDO::FETCH_COLUMN));
        if($lockedProfileIds!==$profileIds)throw new DomainException('pilot stop profile fence refused');
        $mappingDrift=[];
        foreach($safe['targets']as$t){
            $fence=tenant_prepare($pdo,'SELECT COUNT(*) FROM network_scan_profiles p
                JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id
                WHERE p.tenant_id=? AND p.client_id=? AND p.id=?
                  AND nc.id=? AND nc.agent_id=?',$safe['tenant_id']);
            $fence->execute([$safe['tenant_id'],$safe['client_id'],$t['profile_id'],$t['collector_id'],$safe['agent_id']]);
            if((int)$fence->fetchColumn()!==1)throw new DomainException('pilot stop owner fence refused');
            $mapping=tenant_prepare($pdo,'SELECT COUNT(*) FROM network_devices d
                JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id
                    AND a.is_primary=1 AND a.ip_address=?
                WHERE d.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=? AND d.id=?',$safe['tenant_id']);
            $mapping->execute([$t['ip'],$safe['tenant_id'],$safe['client_id'],$t['profile_id'],$t['device_id']]);
            if((int)$mapping->fetchColumn()!==1){
                if(!$stateScopeMatched)throw new DomainException('pilot stop scope refused');
                $mappingDrift[]=['profile_id'=>$t['profile_id'],'collector_id'=>$t['collector_id'],
                    'device_id'=>$t['device_id'],'ip'=>$t['ip']];
            }
        }
        $cancel=tenant_prepare($pdo,"UPDATE network_poll_runs SET run_status='cancelled',failure_code='',targets_attempted=0,
                targets_reachable=0,targets_failed=0,is_truncated=0,
                finished_at=GREATEST(COALESCE(started_at,scheduled_at),NOW())
            WHERE tenant_id=? AND profile_id IN ($marks) AND run_status IN ('queued','running')",$safe['tenant_id']);
        $cancel->execute(array_merge([$safe['tenant_id']],$profileIds));$cancelled=$cancel->rowCount();
        $interfacesCancelled=0;
        if(snmp_collector_interface_runs_available($pdo)){
            if(snmp_collector_interface_state_available($pdo)){
                $at=snmp_collector_db_time(snmp_collector_now());
                $quietInterfaces=tenant_prepare($pdo,"UPDATE network_interfaces i
                    JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                    SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                        i.updated_at=GREATEST(i.updated_at,?)
                    WHERE r.tenant_id=? AND r.profile_id IN ($marks) AND r.run_status='running'",$safe['tenant_id']);
                $quietInterfaces->execute(array_merge([$at,$safe['tenant_id']],$profileIds));
            }
            $cancelInterfaces=tenant_prepare($pdo,"UPDATE network_interface_runs
                SET run_status='cancelled',failure_code='',interface_count=0,sys_uptime_ticks=NULL,
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running'",$safe['tenant_id']);
            $cancelInterfaces->execute(array_merge([$safe['tenant_id']],$profileIds));
            $interfacesCancelled=$cancelInterfaces->rowCount();
        }
        $lldpCancelled=0;
        if(snmp_collector_lldp_runs_available($pdo)){
            $cancelLldp=tenant_prepare($pdo,"UPDATE network_lldp_runs
                SET run_status='cancelled',failure_code='',neighbor_count=0,sys_uptime_ticks=NULL,
                    remote_table_change_ticks=NULL,local_chassis_subtype=NULL,local_chassis_id_hex='',
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status='running'",$safe['tenant_id']);
            $cancelLldp->execute(array_merge([$safe['tenant_id']],$profileIds));
            $lldpCancelled=$cancelLldp->rowCount();
        }
        $disabled=[];foreach($safe['targets']as$t){
            if(isset($disabled[$t['profile_id']]))continue;$disabled[$t['profile_id']]=true;
            $c=tenant_prepare($pdo,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND id=? AND profile_id=? AND agent_id=?',$safe['tenant_id']);
            $c->execute([$safe['tenant_id'],$t['collector_id'],$t['profile_id'],$safe['agent_id']]);
            $p=tenant_prepare($pdo,'UPDATE network_scan_profiles SET is_enabled=0,lease_owner_agent_id=NULL,lease_token_hash=NULL,
                    lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND client_id=? AND id=?',$safe['tenant_id']);
            $p->execute([$safe['tenant_id'],$safe['client_id'],$t['profile_id']]);
        }
        $verify=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_scan_profiles p LEFT JOIN network_collectors nc
            ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id
            WHERE p.tenant_id=? AND p.client_id=? AND p.id IN ($marks)
              AND (p.is_enabled<>0 OR nc.is_enabled<>0 OR p.lease_owner_agent_id IS NOT NULL OR p.lease_token_hash IS NOT NULL
                OR p.lease_acquired_at IS NOT NULL OR p.lease_renewed_at IS NOT NULL OR p.lease_expires_at IS NOT NULL)",$safe['tenant_id']);
        $verify->execute(array_merge([$safe['tenant_id'],$safe['client_id']],$profileIds));
        if((int)$verify->fetchColumn()!==0)throw new RuntimeException('pilot stop verification refused');
        $pdo->commit();return['runs_cancelled'=>$cancelled,'interface_runs_cancelled'=>$interfacesCancelled,
            'lldp_runs_cancelled'=>$lldpCancelled,
            'profiles_disabled'=>count($profileIds),
            'leases_cleared'=>count($profileIds),'target_mapping_drift'=>$mappingDrift];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
