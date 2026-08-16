<?php
/** Bounded interface reliability samples, rollups, and chart-source decisions. */
declare(strict_types=1);

const MP_SNMP_INTERFACE_HISTORY_RAW_DAYS = 2;
const MP_SNMP_INTERFACE_HISTORY_HOUR_DAYS = 90;
const MP_SNMP_INTERFACE_HISTORY_DAY_DAYS = 730;

/** Both additive history tables are required for the v2 report contract. */
function snmp_interface_history_schema_available(PDO $pdo): bool
{
    $st=$pdo->prepare("SELECT COUNT(DISTINCT table_name) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN
          ('network_interface_metric_samples','network_interface_metric_rollups')");
    $st->execute();
    return(int)$st->fetchColumn()===2;
}

/** Strict absent-vs-partial/error probe for tenant lifecycle registration. */
function snmp_interface_history_lifecycle_schema_present(PDO $pdo): bool
{
    return mp_lifecycle_optional_tables_present(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table'
          AND name IN('network_interface_metric_samples','network_interface_metric_rollups')",
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
          AND table_name IN('network_interface_metric_samples','network_interface_metric_rollups')",
        2
    );
}

/** @return array{raw_days:int,hour_days:int,day_days:int} */
function snmp_interface_history_retention(?array $raw=null): array
{
    $settings=is_array($raw)?$raw:[];
    $bound=static function($value,int$default,int$minimum,int$maximum):int{
        return is_int($value)?max($minimum,min($maximum,$value)):$default;
    };
    return[
        'raw_days'=>$bound($settings['interface_history_raw_days']??null,
            MP_SNMP_INTERFACE_HISTORY_RAW_DAYS,1,14),
        'hour_days'=>$bound($settings['interface_history_hour_days']??null,
            MP_SNMP_INTERFACE_HISTORY_HOUR_DAYS,7,365),
        'day_days'=>$bound($settings['interface_history_day_days']??null,
            MP_SNMP_INTERFACE_HISTORY_DAY_DAYS,90,1825),
    ];
}

function snmp_interface_history_retention_is_sane(array $retention): bool
{
    $raw=(int)($retention['raw_days']??0);$hour=(int)($retention['hour_days']??0);
    $day=(int)($retention['day_days']??0);
    return $raw>=1&&$raw<$hour&&$hour<$day&&$day<=1825;
}

/** @return array{raw:string,hour:string,day:string} */
function snmp_interface_history_cutoffs(int$clock,?array$raw=null): array
{
    $retention=snmp_interface_history_retention($raw);
    return[
        'raw'=>gmdate('Y-m-d H:i:s',$clock-$retention['raw_days']*86400),
        'hour'=>gmdate('Y-m-d H:i:s',$clock-$retention['hour_days']*86400),
        'day'=>gmdate('Y-m-d H:i:s',$clock-$retention['day_days']*86400),
    ];
}

/** @return array{source:string,bucket_kind:?string,window_secs:int,bucket_secs:int}|null */
function snmp_interface_history_source(string $range): ?array
{
    return match($range){
        '6h'=>['source'=>'raw','bucket_kind'=>null,'window_secs'=>21600,'bucket_secs'=>900],
        '24h'=>['source'=>'raw','bucket_kind'=>null,'window_secs'=>86400,'bucket_secs'=>1800],
        '7d'=>['source'=>'rollup','bucket_kind'=>'hour','window_secs'=>604800,'bucket_secs'=>3600],
        '30d'=>['source'=>'rollup','bucket_kind'=>'hour','window_secs'=>2592000,'bucket_secs'=>3600],
        '90d'=>['source'=>'rollup','bucket_kind'=>'day','window_secs'=>7776000,'bucket_secs'=>86400],
        default=>null,
    };
}

function snmp_interface_decimal_divide6(string $numerator,int $divisor): string
{
    if($divisor<1||$divisor>MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_TICKS)
        throw new InvalidArgumentException('reliability rate divisor out of range');
    $quotient='';$remainder=0;
    foreach(str_split($numerator)as$digit){$value=$remainder*10+(ord($digit)-48);
        $quotient.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    $quotient=ltrim($quotient,'0');if($quotient==='')$quotient='0';$fraction='';
    for($i=0;$i<6;$i++){$value=$remainder*10;$fraction.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    return$quotient.'.'.$fraction;
}

function snmp_interface_identity_changed(?array$prior,int$ifType,string$macAddress): bool
{
    if($prior===null)return false;
    if((int)($prior['is_present']??0)!==1)return true;
    $oldMac=(string)($prior['mac_address']??'');
    return($ifType>0&&(int)($prior['if_type']??0)!==$ifType)
        ||($oldMac!==''&&$macAddress!==''&&!hash_equals($oldMac,$macAddress));
}

function snmp_interface_uint32_value($value): ?int
{
    if(is_int($value))return$value>=0&&$value<=4294967295?$value:null;
    if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1)return null;
    if(strlen($value)>10||(strlen($value)===10&&strcmp($value,'4294967295')>0))return null;
    return(int)$value;
}

/** @return array{state:string,in_discards_per_sec:?string,in_errors_per_sec:?string,out_discards_per_sec:?string,out_errors_per_sec:?string} */
function snmp_interface_reliability_transition(
    ?array$priorSample,array$current,int$uptime,?int$discontinuity,bool$identityChanged
): array {
    $none=['state'=>'unavailable','in_discards_per_sec'=>null,'in_errors_per_sec'=>null,
        'out_discards_per_sec'=>null,'out_errors_per_sec'=>null];
    $keys=['in_discards','in_errors','out_discards','out_errors'];
    foreach($keys as$key){$value=$current[$key]??null;
        if(!is_int($value)||$value<0||$value>4294967295)return$none;}
    if($discontinuity===null||$discontinuity<0||$discontinuity>4294967295)return$none;
    $empty=static fn(string$state):array=>['state'=>$state,'in_discards_per_sec'=>null,
        'in_errors_per_sec'=>null,'out_discards_per_sec'=>null,'out_errors_per_sec'=>null];
    if($priorSample===null)return$empty('learning');
    if($identityChanged)return$empty('learning');
    $priorDisc=snmp_interface_uint32_value($priorSample['counter_discontinuity_ticks']??null);
    foreach($keys as$key){$prior=$priorSample[$key]??null;
        if(snmp_interface_uint32_value($prior)===null)return$empty('learning');}
    if($priorDisc===null)return$empty('learning');
    if($priorDisc!==$discontinuity)return$empty('reset');
    $priorUptime=snmp_interface_uint32_value($priorSample['sys_uptime_ticks']??null);
    if($priorUptime===null)return$empty('learning');
    if($uptime<$priorUptime)return$empty('reset');
    foreach($keys as$key)if((int)$current[$key]<(int)$priorSample[$key])return$none;
    $elapsedTicks=$uptime-$priorUptime;
    if($elapsedTicks<1||$elapsedTicks>MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_TICKS)return$none;
    $rates=[];
    foreach($keys as$key){$delta=(string)((int)$current[$key]-(int)$priorSample[$key]);
        $rates[$key.'_per_sec']=snmp_interface_decimal_divide6($delta.'00',$elapsedTicks);}
    return['state'=>'current']+$rates;
}

/** @return array<int,array<string,mixed>> keyed by if_index */
function snmp_interface_prior_metric_samples(PDO$pdo,int$tenantId,int$deviceId): array
{
    $st=tenant_prepare($pdo,"SELECT s.* FROM network_interface_metric_samples s
        JOIN network_interfaces i ON i.tenant_id=s.tenant_id AND i.device_id=s.device_id
          AND i.if_index=s.if_index AND i.last_interface_run_id=s.interface_run_id
        WHERE s.tenant_id=? AND s.device_id=? ORDER BY s.if_index",$tenantId);
    $st->execute([$tenantId,$deviceId]);$out=[];
    foreach($st->fetchAll()as$row)$out[(int)$row['if_index']]=$row;
    return$out;
}

function snmp_interface_metric_sample_insert(
    PDO$pdo,int$tenantId,int$deviceId,int$runId,string$observedAt,int$uptime,
    array$item,array$traffic,array$reliability
): void {
    $st=tenant_prepare($pdo,"INSERT INTO network_interface_metric_samples
        (tenant_id,device_id,if_index,interface_run_id,observed_at,sys_uptime_ticks,
         counter_discontinuity_ticks,in_octets,out_octets,in_discards,in_errors,out_discards,out_errors,
         traffic_state,in_bps,out_bps,reliability_state,in_discards_per_sec,in_errors_per_sec,
         out_discards_per_sec,out_errors_per_sec)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",$tenantId);
    $st->execute([$tenantId,$deviceId,$item['if_index'],$runId,$observedAt,$uptime,
        $item['counter_discontinuity_ticks'],$item['in_octets'],$item['out_octets'],
        $item['in_discards'],$item['in_errors'],$item['out_discards'],$item['out_errors'],
        $traffic['state'],$traffic['in_bps'],$traffic['out_bps'],$reliability['state'],
        $reliability['in_discards_per_sec'],$reliability['in_errors_per_sec'],
        $reliability['out_discards_per_sec'],$reliability['out_errors_per_sec']]);
    if($st->rowCount()!==1)throw new RuntimeException('interface metric sample insert lost ownership');
}

/** @return array<int,array<string,mixed>> keyed by if_index for one exact completed run. */
function snmp_interface_metric_samples_for_run(PDO$pdo,int$tenantId,int$deviceId,int$runId): array
{
    $st=tenant_prepare($pdo,"SELECT if_index,traffic_state,reliability_state,
            in_discards,in_errors,out_discards,out_errors,
            in_discards_per_sec,in_errors_per_sec,out_discards_per_sec,out_errors_per_sec
        FROM network_interface_metric_samples
        WHERE tenant_id=? AND device_id=? AND interface_run_id=? ORDER BY if_index",$tenantId);
    $st->execute([$tenantId,$deviceId,$runId]);$out=[];
    foreach($st->fetchAll()as$row){$ifIndex=(int)$row['if_index'];$row['if_index']=$ifIndex;$out[$ifIndex]=$row;}
    return$out;
}

/** @return array<string,array{column:string,state:string}> */
function snmp_interface_history_metrics(): array
{
    return[
        'in_bps'=>['column'=>'in_bps','state'=>'traffic_state'],
        'out_bps'=>['column'=>'out_bps','state'=>'traffic_state'],
        'in_discards_per_sec'=>['column'=>'in_discards_per_sec','state'=>'reliability_state'],
        'in_errors_per_sec'=>['column'=>'in_errors_per_sec','state'=>'reliability_state'],
        'out_discards_per_sec'=>['column'=>'out_discards_per_sec','state'=>'reliability_state'],
        'out_errors_per_sec'=>['column'=>'out_errors_per_sec','state'=>'reliability_state'],
    ];
}

/** Roll the earliest complete UTC hour that still has an unrepresented numeric sample. */
function snmp_interface_history_roll_hour(PDO$pdo,int$tenantId,string$currentHour): ?string
{
    $missing=[];
    foreach(snmp_interface_history_metrics()as$key=>$spec){$column=$spec['column'];
        $missing[]="(s.$column IS NOT NULL AND NOT EXISTS(SELECT 1 FROM network_interface_metric_rollups r
            WHERE r.tenant_id=s.tenant_id AND r.device_id=s.device_id AND r.if_index=s.if_index
              AND r.bucket_kind='hour' AND r.bucket_start=DATE_FORMAT(s.observed_at,'%Y-%m-%d %H:00:00')
              AND r.metric_key='$key'))";}
    $next=tenant_prepare($pdo,"SELECT MIN(DATE_FORMAT(s.observed_at,'%Y-%m-%d %H:00:00'))
        FROM network_interface_metric_samples s WHERE s.tenant_id=? AND s.observed_at<?
          AND (".implode(' OR ',$missing).')',$tenantId);
    $next->execute([$tenantId,$currentHour]);$bucket=(string)($next->fetchColumn()?:'');
    if($bucket==='')return null;
    $end=gmdate('Y-m-d H:i:s',strtotime($bucket.' UTC')+3600);
    foreach(snmp_interface_history_metrics()as$key=>$spec){$column=$spec['column'];
        $upsert=tenant_prepare($pdo,"INSERT INTO network_interface_metric_rollups
            (tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key,sample_count,
             minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at)
            SELECT s.tenant_id,s.device_id,s.if_index,'hour',?,'$key',COUNT(*),MIN(s.$column),
             MAX(s.$column),SUM(s.$column),AVG(s.$column),MIN(s.observed_at),MAX(s.observed_at)
            FROM network_interface_metric_samples s
            WHERE s.tenant_id=? AND s.observed_at>=? AND s.observed_at<? AND s.$column IS NOT NULL
            GROUP BY s.tenant_id,s.device_id,s.if_index
            ON DUPLICATE KEY UPDATE sample_count=VALUES(sample_count),minimum_value=VALUES(minimum_value),
             maximum_value=VALUES(maximum_value),value_sum=VALUES(value_sum),average_value=VALUES(average_value),
             first_observed_at=VALUES(first_observed_at),last_observed_at=VALUES(last_observed_at)",$tenantId);
        $upsert->execute([$bucket,$tenantId,$bucket,$end]);
    }
    return$bucket;
}

/**
 * Roll the earliest complete UTC day whose hourly evidence is fully materialized but not yet reflected in
 * its day row. A partially recovered old day is never published or used to authorize hour pruning.
 */
function snmp_interface_history_roll_day(
    PDO$pdo,int$tenantId,string$currentDay,?string$changedHourBucket=null
): ?string {
    unset($changedHourBucket); // Kept in the signature for the maintenance caller; the DB cursor is authoritative.
    $next=tenant_prepare($pdo,"SELECT MIN(candidate.day_start) FROM (
          SELECT DATE_FORMAT(h.bucket_start,'%Y-%m-%d 00:00:00') AS day_start
          FROM network_interface_metric_rollups h
          LEFT JOIN network_interface_metric_rollups d ON d.tenant_id=h.tenant_id
            AND d.device_id=h.device_id AND d.if_index=h.if_index AND d.bucket_kind='day'
            AND d.bucket_start=DATE_FORMAT(h.bucket_start,'%Y-%m-%d 00:00:00')
            AND d.metric_key=h.metric_key
          WHERE h.tenant_id=? AND h.bucket_kind='hour' AND h.bucket_start<?
          GROUP BY h.device_id,h.if_index,day_start,h.metric_key,d.sample_count
          HAVING d.sample_count IS NULL OR d.sample_count<>SUM(h.sample_count)
        ) candidate",$tenantId);
    $next->execute([$tenantId,$currentDay]);$bucket=(string)($next->fetchColumn()?:'');
    if($bucket==='')return null;
    $end=gmdate('Y-m-d H:i:s',strtotime($bucket.' UTC')+86400);
    $missing=[];
    foreach(snmp_interface_history_metrics()as$key=>$spec){$column=$spec['column'];
        $missing[]="(s.$column IS NOT NULL AND NOT EXISTS(SELECT 1 FROM network_interface_metric_rollups r
            WHERE r.tenant_id=s.tenant_id AND r.device_id=s.device_id AND r.if_index=s.if_index
              AND r.bucket_kind='hour' AND r.bucket_start=DATE_FORMAT(s.observed_at,'%Y-%m-%d %H:00:00')
              AND r.metric_key='$key'))";}
    $ready=tenant_prepare($pdo,"SELECT NOT EXISTS(SELECT 1 FROM network_interface_metric_samples s
        WHERE s.tenant_id=? AND s.observed_at>=? AND s.observed_at<?
          AND (".implode(' OR ',$missing).") LIMIT 1)",$tenantId);
    $ready->execute([$tenantId,$bucket,$end]);
    if((int)$ready->fetchColumn()!==1)return null;
    foreach(array_keys(snmp_interface_history_metrics())as$key){
        $upsert=tenant_prepare($pdo,"INSERT INTO network_interface_metric_rollups
            (tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key,sample_count,
             minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at)
            SELECT h.tenant_id,h.device_id,h.if_index,'day',?,'$key',SUM(h.sample_count),
             MIN(h.minimum_value),MAX(h.maximum_value),SUM(h.value_sum),SUM(h.value_sum)/SUM(h.sample_count),
             MIN(h.first_observed_at),MAX(h.last_observed_at)
            FROM network_interface_metric_rollups h
            WHERE h.tenant_id=? AND h.bucket_kind='hour' AND h.metric_key='$key'
              AND h.bucket_start>=? AND h.bucket_start<?
            GROUP BY h.tenant_id,h.device_id,h.if_index
            ON DUPLICATE KEY UPDATE sample_count=VALUES(sample_count),minimum_value=VALUES(minimum_value),
             maximum_value=VALUES(maximum_value),value_sum=VALUES(value_sum),average_value=VALUES(average_value),
             first_observed_at=VALUES(first_observed_at),last_observed_at=VALUES(last_observed_at)",$tenantId);
        $upsert->execute([$bucket,$tenantId,$bucket,$end]);
    }
    return$bucket;
}

/** @return array{raw:int,hour:int,day:int} */
function snmp_interface_history_prune(PDO$pdo,int$tenantId,array$cutoffs,int$limit=5000): array
{
    $limit=max(1,min(5000,$limit));$represented=[];
    foreach(snmp_interface_history_metrics()as$key=>$spec){$column=$spec['column'];
        $represented[]="(s0.$column IS NULL OR EXISTS(SELECT 1 FROM network_interface_metric_rollups r
            WHERE r.tenant_id=s0.tenant_id AND r.device_id=s0.device_id AND r.if_index=s0.if_index
              AND r.bucket_kind='hour' AND r.bucket_start=DATE_FORMAT(s0.observed_at,'%Y-%m-%d %H:00:00')
              AND r.metric_key='$key'))";}
    $raw=tenant_prepare($pdo,"DELETE s FROM network_interface_metric_samples s JOIN (
          SELECT selected.id FROM (SELECT s0.id FROM network_interface_metric_samples s0
            WHERE s0.tenant_id=? AND s0.observed_at<? AND ".implode(' AND ',$represented)."
            ORDER BY s0.observed_at,s0.id LIMIT $limit) selected
        ) expired ON expired.id=s.id WHERE s.tenant_id=?",$tenantId);
    $raw->execute([$tenantId,$cutoffs['raw'],$tenantId]);
    $hour=tenant_prepare($pdo,"DELETE h FROM network_interface_metric_rollups h JOIN (
          SELECT selected.tenant_id,selected.device_id,selected.if_index,selected.bucket_start,selected.metric_key
          FROM (SELECT h0.tenant_id,h0.device_id,h0.if_index,h0.bucket_start,h0.metric_key
            FROM network_interface_metric_rollups h0
            JOIN network_interface_metric_rollups d0 ON d0.tenant_id=h0.tenant_id
              AND d0.device_id=h0.device_id AND d0.if_index=h0.if_index AND d0.bucket_kind='day'
              AND d0.bucket_start=DATE_FORMAT(h0.bucket_start,'%Y-%m-%d 00:00:00')
              AND d0.metric_key=h0.metric_key
              AND d0.sample_count=(SELECT SUM(h1.sample_count) FROM network_interface_metric_rollups h1
                WHERE h1.tenant_id=h0.tenant_id AND h1.device_id=h0.device_id
                  AND h1.if_index=h0.if_index AND h1.bucket_kind='hour'
                  AND h1.bucket_start>=DATE_FORMAT(h0.bucket_start,'%Y-%m-%d 00:00:00')
                  AND h1.bucket_start<DATE_FORMAT(h0.bucket_start,'%Y-%m-%d 00:00:00')+INTERVAL 1 DAY
                  AND h1.metric_key=h0.metric_key)
            WHERE h0.tenant_id=? AND h0.bucket_kind='hour' AND h0.bucket_start<?
            ORDER BY h0.bucket_start,h0.device_id,h0.if_index,h0.metric_key LIMIT $limit) selected
        ) expired ON expired.tenant_id=h.tenant_id AND expired.device_id=h.device_id
          AND expired.if_index=h.if_index AND expired.bucket_start=h.bucket_start
          AND expired.metric_key=h.metric_key
        WHERE h.tenant_id=? AND h.bucket_kind='hour'",$tenantId);
    $hour->execute([$tenantId,$cutoffs['hour'],$tenantId]);
    $day=tenant_prepare($pdo,"DELETE d FROM network_interface_metric_rollups d JOIN (
          SELECT selected.tenant_id,selected.device_id,selected.if_index,selected.bucket_start,selected.metric_key
          FROM (SELECT d0.tenant_id,d0.device_id,d0.if_index,d0.bucket_start,d0.metric_key
            FROM network_interface_metric_rollups d0
            WHERE d0.tenant_id=? AND d0.bucket_kind='day' AND d0.bucket_start<?
            ORDER BY d0.bucket_start,d0.device_id,d0.if_index,d0.metric_key LIMIT $limit) selected
        ) expired ON expired.tenant_id=d.tenant_id AND expired.device_id=d.device_id
          AND expired.if_index=d.if_index AND expired.bucket_start=d.bucket_start
          AND expired.metric_key=d.metric_key
        WHERE d.tenant_id=? AND d.bucket_kind='day'",$tenantId);
    $day->execute([$tenantId,$cutoffs['day'],$tenantId]);
    return['raw'=>$raw->rowCount(),'hour'=>$hour->rowCount(),'day'=>$day->rowCount()];
}

function snmp_interface_history_backlog(
    PDO$pdo,int$tenantId,string$currentHour,string$currentDay,array$cutoffs
): bool {
    $missing=[];
    foreach(snmp_interface_history_metrics()as$key=>$spec){$column=$spec['column'];
        $missing[]="(s.$column IS NOT NULL AND NOT EXISTS(SELECT 1 FROM network_interface_metric_rollups r
            WHERE r.tenant_id=s.tenant_id AND r.device_id=s.device_id AND r.if_index=s.if_index
              AND r.bucket_kind='hour' AND r.bucket_start=DATE_FORMAT(s.observed_at,'%Y-%m-%d %H:00:00')
              AND r.metric_key='$key'))";}
    $st=tenant_prepare($pdo,"SELECT
        EXISTS(SELECT 1 FROM network_interface_metric_samples s WHERE s.tenant_id=? AND s.observed_at<?
          AND (".implode(' OR ',$missing).") LIMIT 1)
        OR EXISTS(SELECT 1 FROM network_interface_metric_rollups h
          LEFT JOIN network_interface_metric_rollups d ON d.tenant_id=h.tenant_id
            AND d.device_id=h.device_id AND d.if_index=h.if_index AND d.bucket_kind='day'
            AND d.bucket_start=DATE_FORMAT(h.bucket_start,'%Y-%m-%d 00:00:00')
            AND d.metric_key=h.metric_key
          WHERE h.tenant_id=? AND h.bucket_kind='hour' AND h.bucket_start<?
          GROUP BY h.device_id,h.if_index,DATE_FORMAT(h.bucket_start,'%Y-%m-%d 00:00:00'),
            h.metric_key,d.sample_count
          HAVING d.sample_count IS NULL OR d.sample_count<>SUM(h.sample_count) LIMIT 1)
        OR EXISTS(SELECT 1 FROM network_interface_metric_samples oldraw
          WHERE oldraw.tenant_id=? AND oldraw.observed_at<? LIMIT 1)
        OR EXISTS(SELECT 1 FROM network_interface_metric_rollups oldhour
          WHERE oldhour.tenant_id=? AND oldhour.bucket_kind='hour' AND oldhour.bucket_start<? LIMIT 1)
        OR EXISTS(SELECT 1 FROM network_interface_metric_rollups oldday
          WHERE oldday.tenant_id=? AND oldday.bucket_kind='day' AND oldday.bucket_start<? LIMIT 1) AS more",$tenantId);
    $st->execute([$tenantId,$currentHour,$tenantId,$currentDay,$tenantId,$cutoffs['raw'],
        $tenantId,$cutoffs['hour'],$tenantId,$cutoffs['day']]);
    return(bool)$st->fetchColumn();
}

/** Exact tenant/client/device/interface chart series; no cross-interface aggregation. */
function snmp_interface_history_series(
    PDO$pdo,int$tenantId,int$clientId,int$deviceId,int$ifIndex,string$range,?DateTimeImmutable$now=null
): array {
    $source=snmp_interface_history_source($range);
    if($tenantId<=0||$clientId<=0||$deviceId<=0||$ifIndex<=0||$source===null)
        throw new InvalidArgumentException('invalid interface history scope');
    if(!snmp_interface_history_schema_available($pdo))throw new RuntimeException('interface history unavailable');
    $scope=tenant_prepare($pdo,"SELECT i.if_name,i.if_alias,i.if_descr FROM network_interfaces i
        JOIN network_devices d ON d.tenant_id=i.tenant_id AND d.id=i.device_id
        WHERE i.tenant_id=? AND d.tenant_id=? AND d.client_id=? AND i.device_id=? AND i.if_index=?",$tenantId);
    $scope->execute([$tenantId,$tenantId,$clientId,$deviceId,$ifIndex]);$interface=$scope->fetch();
    if(!is_array($interface))throw new RuntimeException('interface history scope not found');
    $clock=$now??new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $cutoff=$clock->modify('-'.$source['window_secs'].' seconds')->format('Y-m-d H:i:s');
    $series=[];foreach(array_keys(snmp_interface_history_metrics())as$key)$series[$key]=[];
    if($source['source']==='raw'){
        $st=tenant_prepare($pdo,"SELECT observed_at,in_bps,out_bps,in_discards_per_sec,in_errors_per_sec,
                out_discards_per_sec,out_errors_per_sec FROM network_interface_metric_samples
            WHERE tenant_id=? AND device_id=? AND if_index=? AND observed_at>=?
            ORDER BY observed_at,id LIMIT 2048",$tenantId);
        $st->execute([$tenantId,$deviceId,$ifIndex,$cutoff]);
        foreach($st->fetchAll()as$row)foreach(array_keys($series)as$key)
            if($row[$key]!==null)$series[$key][]=['at'=>(string)$row['observed_at'],'value'=>(string)$row[$key]];
    }else{
        $st=tenant_prepare($pdo,"SELECT bucket_start,metric_key,average_value,minimum_value,maximum_value,sample_count
            FROM network_interface_metric_rollups WHERE tenant_id=? AND device_id=? AND if_index=?
              AND bucket_kind=? AND bucket_start>=? ORDER BY bucket_start,metric_key LIMIT 5000",$tenantId);
        $st->execute([$tenantId,$deviceId,$ifIndex,$source['bucket_kind'],$cutoff]);
        foreach($st->fetchAll()as$row){$key=(string)$row['metric_key'];if(!isset($series[$key]))continue;
            $series[$key][]=['at'=>(string)$row['bucket_start'],'value'=>(string)$row['average_value'],
                'minimum'=>(string)$row['minimum_value'],'maximum'=>(string)$row['maximum_value'],
                'samples'=>(int)$row['sample_count']];}
    }
    return['range'=>$range,'source'=>$source['source'],'bucket_kind'=>$source['bucket_kind'],
        'device_id'=>$deviceId,'if_index'=>$ifIndex,'interface'=>$interface,'series'=>$series];
}
