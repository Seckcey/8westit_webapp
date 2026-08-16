<?php
/** POST /api/snmp_report.php — fenced, tenant-derived SNMP discovery, health, or interface ingestion. */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';
require_once __DIR__ . '/../../lib/snmp_client_secrets.php';
require_once __DIR__ . '/../../lib/snmp_health_assignment.php';
require_once __DIR__ . '/../../lib/snmp_interfaces.php';
require_once __DIR__ . '/../../lib/snmp_lldp_topology.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')json_err('POST required',405);
$agent=require_agent();tenant_bind(tenant_of_agent($agent));
$raw=file_get_contents('php://input')?:'';if(strlen($raw)>1_000_000)json_err('Payload too large',413);
$in=json_decode($raw,true);if(!is_array($in))json_err('Invalid report');
try{
    if(($in['kind']??null)===MP_SNMP_LLDP_REPORT_KIND){
        $result=snmp_lldp_ingest_report(db(),(int)$agent['id'],$in);json_out(['ok'=>true]+$result);
    }
    if(($in['kind']??null)===MP_SNMP_INTERFACE_REPORT_KIND){
        $result=snmp_interface_ingest_report(db(),(int)$agent['id'],$in);json_out(['ok'=>true]+$result);
    }
    if(($in['kind']??null)===MP_SNMP_HEALTH_REPORT_KIND){
        if(!snmp_polling_enabled())json_out(['ok'=>true,'status'=>'disabled','targets'=>0]);
        $result=snmp_health_ingest_report(db(),(int)$agent['id'],$in);json_out(['ok'=>true]+$result);
    }
    $test=snmp_credential_test_ingest_report(db(),(int)$agent['id'],$in);
    if($test!==null)json_out(['ok'=>true]+$test);
    if(!snmp_discovery_enabled())json_out(['ok'=>true,'status'=>'disabled','devices'=>0]);
    $result=snmp_polling_ingest_report(db(),(int)$agent['id'],$in);json_out(['ok'=>true]+$result);
}
catch(InvalidArgumentException$e){json_err('Invalid report');}
catch(Throwable$e){error_log('snmp_report: store failed');json_err('Store failed',500);}
