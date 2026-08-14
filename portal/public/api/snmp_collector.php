<?php
/** POST /api/snmp_collector.php — claim/renew/release one fenced SNMP discovery lease. */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';
require_once __DIR__ . '/../../lib/snmp_client_secrets.php';
require_once __DIR__ . '/../../lib/snmp_health_assignment.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')json_err('POST required',405);
$agent=require_agent();tenant_bind(tenant_of_agent($agent));
$raw=file_get_contents('php://input')?:'';if(strlen($raw)>8192)json_err('Payload too large',413);
$in=json_decode($raw,true);if(!is_array($in))json_err('Invalid request');
$action=(string)($in['action']??'');
try{
    if($action==='claim'){
        if(!snmp_polling_agent_supported($agent))json_out(['ok'=>true,'status'=>'unsupported']);
        $claim=snmp_credential_test_claim(db(),(int)$agent['id']);
        $isTest=($claim['status']??'')==='assigned';
        $isHealth=false;
        if(!$isTest){
            $healthReady=snmp_health_runtime_ready(null,db());$discoveryReady=snmp_polling_runtime_ready();
            if(!$healthReady&&!$discoveryReady)json_out(['ok'=>true,'status'=>'disabled']);
            if($healthReady){$claim=snmp_health_claim(db(),(int)$agent['id']);$isHealth=($claim['status']??'')==='assigned';}
            if(!$isHealth&&$discoveryReady)$claim=snmp_collector_claim(db(),(int)$agent['id']);
        }
        if(($claim['status']??'')!=='assigned')json_out(['ok'=>true]+$claim);
        $bearer=bearer_token()??'';
        try{$material=$isTest
            ?snmp_credential_test_materialize(db(),(int)$agent['id'],$bearer,$claim['lease'])
            :($isHealth
                ?snmp_health_materialize_assignment(db(),(int)$agent['id'],$bearer,$claim['lease'])
                :snmp_polling_materialize_assignment(db(),(int)$agent['id'],$bearer,$claim['lease']));}
        catch(Throwable$e){
            try{
                if($isTest)snmp_credential_test_release(db(),(int)$agent['id'],(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);
                else snmp_collector_release(db(),(int)$agent['id'],(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);
            }catch(Throwable$ignored){}
            throw$e;
        }
        $lease=$claim['lease'];
        unset($lease['test_id'],$lease['tenant_id'],$lease['client_id'],$lease['site_id'],$lease['credential_id'],$lease['credential_protocol']);
        $lease['run_id']=$material['run_id'];$lease['credential']=$material['credential'];
        if($isHealth){
            $lease['operation']='health_poll';$lease['targets']=$material['targets'];
            $lease['limits']=['max_hosts'=>MP_SNMP_HEALTH_MAX_TARGETS,'max_concurrency'=>8,'timeout_ms'=>1500,
                'retries'=>1,'deadline_sec'=>60,'max_report_devices'=>MP_SNMP_HEALTH_MAX_TARGETS];
        }else{
            $lease['operation']='discovery';
            $lease['limits']=['max_hosts'=>4096,'max_concurrency'=>32,'timeout_ms'=>1000,
                'retries'=>1,'deadline_sec'=>90,'max_report_devices'=>MP_SNMP_MAX_REPORT_DEVICES];
        }
        json_out(['ok'=>true,'status'=>'assigned','lease'=>$lease]);
    }
    $token=(string)($in['lease_token']??'');$generation=(int)($in['generation']??0);
    if($generation<=0)json_err('Invalid request');
    if($action==='renew'){
        $test=snmp_credential_test_renew(db(),(int)$agent['id'],$token,$generation);
        if(!empty($test['matched'])){unset($test['matched']);json_out(['ok'=>true]+$test);}
        $health=snmp_health_pilot_renew(db(),(int)$agent['id'],$token,$generation);
        if(!empty($health['matched'])){unset($health['matched']);json_out(['ok'=>true]+$health);}
        json_out(['ok'=>true]+snmp_collector_renew(db(),(int)$agent['id'],$token,null,null,$generation));
    }
    if($action==='release'){
        $test=snmp_credential_test_release(db(),(int)$agent['id'],$token,$generation);
        if(!empty($test['matched'])){unset($test['matched']);json_out(['ok'=>true]+$test);}
        json_out(['ok'=>true]+snmp_collector_release(db(),(int)$agent['id'],$token,$generation));
    }
    json_err('Invalid request');
}catch(InvalidArgumentException$e){json_err('Invalid request');}
catch(Throwable$e){error_log('snmp_collector: operation failed');json_err('Collector unavailable',503);}
