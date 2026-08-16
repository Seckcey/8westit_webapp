<?php
/** Read-only, administrator-scoped chart data for one saved device interface. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/client_dashboard.php';
require_once __DIR__.'/../lib/snmp_interfaces.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'')!=='GET')json_err('GET required',405);
require_admin();
header('Cache-Control: no-store');

$readPositive=static function(string$key,int$maximum):int{
    $raw=$_GET[$key]??null;
    if(!is_string($raw)||preg_match('/^[1-9][0-9]*$/D',$raw)!==1)return 0;
    $value=(int)$raw;return$value>0&&$value<=$maximum?$value:0;
};
$clientId=$readPositive('client_id',2147483647);
$deviceId=$readPositive('device_id',PHP_INT_MAX);
$ifIndex=$readPositive('if_index',2147483647);
$range=is_string($_GET['range']??null)?$_GET['range']:'';
if($clientId<=0||$deviceId<=0||$ifIndex<=0||snmp_interface_history_source($range)===null)
    json_err('Invalid interface history request',400);
if(client_dashboard_find_client(db(),$clientId)===null)json_err('Not found',404);
try{
    $result=snmp_interface_history_series(
        db(),tenant_require(),$clientId,$deviceId,$ifIndex,$range
    );
    json_out(['ok'=>true]+$result);
}catch(InvalidArgumentException$e){json_err('Invalid interface history request',400);}
catch(RuntimeException$e){json_err('Interface history unavailable',404);}
catch(Throwable$e){error_log('snmp_interface_history_data: read failed');json_err('Read failed',500);}
