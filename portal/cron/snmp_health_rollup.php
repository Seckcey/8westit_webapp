<?php
/**
 * CLI-only retention and rollup maintenance for recurring SNMP health metrics.
 *
 * Production scheduling is an explicit runtime operation recorded in the interface-history closeout;
 * migration/deploy never installs or activates it. The current EC2 path is
 * /srv/8west/apps/milepost/current/cron/snmp_health_rollup.php. It refuses to run unless an operator or
 * the reviewed schedule chooses exactly --dry-run (read-only counts) or --apply (idempotent rollups
 * followed by bounded pruning). The SNMP polling gate and every profile/collector remain unchanged.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit("Forbidden\n");}
$dry=in_array('--dry-run',$argv??[],true);$apply=in_array('--apply',$argv??[],true);
if($dry===$apply){fwrite(STDERR,"Usage: php snmp_health_rollup.php --dry-run|--apply\n");exit(2);}
$mpHeartbeat = null;
if ($apply && is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('snmp_health_rollup', 900);
}

require_once __DIR__.'/../lib/snmp_health_monitoring.php';
require_once __DIR__.'/../lib/snmp_interfaces.php';
require_once __DIR__.'/../lib/snmp_lldp_topology.php';
$line=static function(string$message):void{fwrite(STDOUT,'['.gmdate('Y-m-d H:i:s')."Z] $message\n");};
try{$pdo=db();$configured=cfg('network_snmp',[]);$raw=is_array($configured)?$configured:[];
    $retention=snmp_health_retention($raw);if(!snmp_health_retention_is_sane($retention))throw new RuntimeException('invalid retention');
    $clock=time();$cuts=snmp_health_retention_cutoffs($clock,$raw);
    $interfaceHistoryRetention=snmp_interface_history_retention($raw);
    if(!snmp_interface_history_retention_is_sane($interfaceHistoryRetention))
        throw new RuntimeException('invalid interface history retention');
    $interfaceHistoryCuts=snmp_interface_history_cutoffs($clock,$raw);
    $currentHour=gmdate('Y-m-d H:00:00',$clock);$currentDay=gmdate('Y-m-d 00:00:00',$clock);
    $interfaceReady=snmp_interface_schema_available($pdo);
    $interfaceHistoryReady=$interfaceReady&&snmp_interface_history_lifecycle_schema_present($pdo);
    $lldpReady=snmp_lldp_schema_available($pdo);
    $result=mp_run_active_tenants($pdo,function()use($pdo,$dry,$cuts,$interfaceHistoryCuts,$currentHour,$currentDay,
        $line,$interfaceReady,$interfaceHistoryReady,$lldpReady):void{
        $tenantId=tenant_require();
        if($dry){
            $raw=tenant_prepare($pdo,'SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=? AND observed_at<?',$tenantId);
            $raw->execute([$tenantId,$cuts['raw']]);
            $hour=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups
                WHERE tenant_id=? AND bucket_kind='hour' AND bucket_start<?",$tenantId);
            $hour->execute([$tenantId,$cuts['hour']]);
            $day=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups
                WHERE tenant_id=? AND bucket_kind='day' AND bucket_start<?",$tenantId);
            $day->execute([$tenantId,$cuts['day']]);
            $runs=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_poll_runs r
                WHERE r.tenant_id=? AND r.run_status IN ('completed','partial','failed','cancelled')
                  AND r.finished_at<? AND NOT EXISTS(SELECT 1 FROM network_device_poll_state s
                    WHERE s.tenant_id=r.tenant_id AND s.last_poll_run_id=r.id)",$tenantId);
            $runs->execute([$tenantId,$cuts['raw']]);
            $interfaceRuns=0;
            $interfaceHistoryRaw=0;$interfaceHistoryHour=0;$interfaceHistoryDay=0;
            if($interfaceReady){
                $interfaceHistoryRunGuard=$interfaceHistoryReady
                    ?"AND NOT EXISTS(SELECT 1 FROM network_interface_metric_samples m
                        WHERE m.tenant_id=r.tenant_id AND m.interface_run_id=r.id)":'';
                $ifRuns=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_interface_runs r
                    WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled')
                      AND r.finished_at<?
                      AND NOT EXISTS(SELECT 1 FROM network_interfaces i
                        WHERE i.tenant_id=r.tenant_id AND i.last_interface_run_id=r.id)
                      $interfaceHistoryRunGuard
                      AND EXISTS(SELECT 1 FROM network_interface_runs newer
                        WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
                          AND (newer.scheduled_at>r.scheduled_at
                            OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id)))",$tenantId);
                $ifRuns->execute([$tenantId,$cuts['raw']]);$interfaceRuns=(int)$ifRuns->fetchColumn();
            }
            if($interfaceHistoryReady){
                $ifRaw=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_interface_metric_samples
                    WHERE tenant_id=? AND observed_at<?",$tenantId);
                $ifRaw->execute([$tenantId,$interfaceHistoryCuts['raw']]);$interfaceHistoryRaw=(int)$ifRaw->fetchColumn();
                $ifHour=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
                    WHERE tenant_id=? AND bucket_kind='hour' AND bucket_start<?",$tenantId);
                $ifHour->execute([$tenantId,$interfaceHistoryCuts['hour']]);$interfaceHistoryHour=(int)$ifHour->fetchColumn();
                $ifDay=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
                    WHERE tenant_id=? AND bucket_kind='day' AND bucket_start<?",$tenantId);
                $ifDay->execute([$tenantId,$interfaceHistoryCuts['day']]);$interfaceHistoryDay=(int)$ifDay->fetchColumn();
            }
            $lldpRuns=0;
            if($lldpReady){
                $lldpSt=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_lldp_runs r
                    WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled')
                      AND r.finished_at<?
                      AND NOT EXISTS(SELECT 1 FROM network_lldp_neighbors n
                        WHERE n.tenant_id=r.tenant_id AND n.last_lldp_run_id=r.id)
                      AND EXISTS(SELECT 1 FROM network_lldp_runs newer
                        WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
                          AND (newer.scheduled_at>r.scheduled_at
                            OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id)))",$tenantId);
                $lldpSt->execute([$tenantId,$cuts['raw']]);$lldpRuns=(int)$lldpSt->fetchColumn();
            }
            $line('tenant '.$tenantId.' dry-run: raw='.(int)$raw->fetchColumn()
                .' hourly='.(int)$hour->fetchColumn().' daily='.(int)$day->fetchColumn()
                .' poll_runs='.(int)$runs->fetchColumn().' interface_runs='.$interfaceRuns
                .' interface_raw='.$interfaceHistoryRaw.' interface_hourly='.$interfaceHistoryHour
                .' interface_daily='.$interfaceHistoryDay
                .' lldp_runs='.$lldpRuns.' aged candidates found; apply remains representation-gated');
            return;
        }
        /* A collector crash must not leave a run permanently running. Only rows whose exact
           generation is no longer the profile's live lease are cancelled, in a fixed-size batch. */
        /* Select at most 1,000 IDs and recheck the exact generation/expiry predicate in the same
           UPDATE. A lease renewed between planning and execution therefore cannot be closed. */
        $close=tenant_prepare($pdo,"UPDATE network_poll_runs r
            JOIN (
              SELECT selected.id FROM (
                SELECT r0.id FROM network_poll_runs r0
                JOIN network_scan_profiles p0 ON p0.tenant_id=r0.tenant_id AND p0.id=r0.profile_id
                WHERE r0.tenant_id=? AND p0.tenant_id=? AND r0.run_status IN ('queued','running')
                  AND (p0.lease_owner_agent_id IS NULL OR p0.lease_generation<>r0.lease_generation
                    OR p0.lease_expires_at IS NULL OR p0.lease_expires_at<NOW())
                ORDER BY r0.id LIMIT 1000
              ) selected
            ) stale ON stale.id=r.id
            JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
            SET r.run_status='cancelled',r.failure_code='',
                r.finished_at=GREATEST(COALESCE(r.started_at,r.scheduled_at),NOW())
            WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status IN ('queued','running')
              AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW())",$tenantId);
        $close->execute([$tenantId,$tenantId,$tenantId,$tenantId]);$staleClosed=$close->rowCount();
        $staleInterfacesClosed=$interfaceReady?snmp_interface_close_stale_runs($pdo,$tenantId):0;
        $staleLldpClosed=$lldpReady?snmp_lldp_close_stale_runs($pdo,$tenantId):0;
        /* Roll exactly one complete UTC hour per invocation. The cursor is inferred from the
           newest durable hourly bucket; MIN skips empty gaps without rescanning retained history. */
        $lastHour=tenant_prepare($pdo,"SELECT MAX(bucket_start) FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='hour'",$tenantId);
        $lastHour->execute([$tenantId]);$lastHourAt=(string)($lastHour->fetchColumn()?:'');
        $hourLower=$lastHourAt===''?'1970-01-01 00:00:00':gmdate('Y-m-d H:i:s',strtotime($lastHourAt.' UTC')+3600);
        $nextRaw=tenant_prepare($pdo,'SELECT MIN(observed_at) FROM network_device_metric_samples
            WHERE tenant_id=? AND observed_at>=? AND observed_at<?',$tenantId);
        $nextRaw->execute([$tenantId,$hourLower,$currentHour]);$nextRawAt=(string)($nextRaw->fetchColumn()?:'');
        $hourBucket=$nextRawAt===''?'':gmdate('Y-m-d H:00:00',strtotime($nextRawAt.' UTC'));
        $hourEnd=$hourBucket===''?'':gmdate('Y-m-d H:i:s',strtotime($hourBucket.' UTC')+3600);
        if($hourBucket!==''){
            $hour=tenant_prepare($pdo,"INSERT INTO network_device_metric_rollups
                (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,
                 maximum_value,value_sum,average_value,first_observed_at,last_observed_at)
                SELECT s.tenant_id,s.device_id,'hour',?,s.metric_key,COUNT(*),MIN(s.metric_value),MAX(s.metric_value),
                 SUM(s.metric_value),AVG(s.metric_value),MIN(s.observed_at),MAX(s.observed_at)
                FROM network_device_metric_samples s
                WHERE s.tenant_id=? AND s.observed_at>=? AND s.observed_at<?
                GROUP BY s.tenant_id,s.device_id,s.metric_key
                ON DUPLICATE KEY UPDATE sample_count=VALUES(sample_count),minimum_value=VALUES(minimum_value),
                 maximum_value=VALUES(maximum_value),value_sum=VALUES(value_sum),average_value=VALUES(average_value),
                 first_observed_at=VALUES(first_observed_at),last_observed_at=VALUES(last_observed_at)",$tenantId);
            $hour->execute([$hourBucket,$tenantId,$hourBucket,$hourEnd]);
        }
        $hourCursor=tenant_prepare($pdo,"SELECT MAX(bucket_start) FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='hour'",$tenantId);
        $hourCursor->execute([$tenantId]);$maxHour=(string)($hourCursor->fetchColumn()?:'');
        $hourProcessedThrough=$maxHour===''?'':gmdate('Y-m-d H:i:s',strtotime($maxHour.' UTC')+3600);

        /* Roll exactly one complete UTC day, and never outrun the hourly cursor. */
        $lastDay=tenant_prepare($pdo,"SELECT MAX(bucket_start) FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='day'",$tenantId);
        $lastDay->execute([$tenantId]);$lastDayAt=(string)($lastDay->fetchColumn()?:'');
        $dayLower=$lastDayAt===''?'1970-01-01 00:00:00':gmdate('Y-m-d H:i:s',strtotime($lastDayAt.' UTC')+86400);
        $hourReadyDay=$hourProcessedThrough===''?'1970-01-01 00:00:00':gmdate('Y-m-d 00:00:00',strtotime($hourProcessedThrough.' UTC'));
        $dayUpper=$hourReadyDay<$currentDay?$hourReadyDay:$currentDay;
        $nextHour=tenant_prepare($pdo,"SELECT MIN(bucket_start) FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='hour' AND bucket_start>=? AND bucket_start<?",$tenantId);
        $nextHour->execute([$tenantId,$dayLower,$dayUpper]);$nextHourAt=(string)($nextHour->fetchColumn()?:'');
        $dayBucket=$nextHourAt===''?'':gmdate('Y-m-d 00:00:00',strtotime($nextHourAt.' UTC'));
        $dayEnd=$dayBucket===''?'':gmdate('Y-m-d H:i:s',strtotime($dayBucket.' UTC')+86400);
        if($dayBucket!==''){
            $day=tenant_prepare($pdo,"INSERT INTO network_device_metric_rollups
                (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,
                 maximum_value,value_sum,average_value,first_observed_at,last_observed_at)
                SELECT h.tenant_id,h.device_id,'day',?,h.metric_key,SUM(h.sample_count),MIN(h.minimum_value),
                 MAX(h.maximum_value),SUM(h.value_sum),SUM(h.value_sum)/SUM(h.sample_count),
                 MIN(h.first_observed_at),MAX(h.last_observed_at)
                FROM network_device_metric_rollups h
                WHERE h.tenant_id=? AND h.bucket_kind='hour' AND h.bucket_start>=? AND h.bucket_start<?
                GROUP BY h.tenant_id,h.device_id,h.metric_key
                ON DUPLICATE KEY UPDATE sample_count=VALUES(sample_count),minimum_value=VALUES(minimum_value),
                 maximum_value=VALUES(maximum_value),value_sum=VALUES(value_sum),average_value=VALUES(average_value),
                 first_observed_at=VALUES(first_observed_at),last_observed_at=VALUES(last_observed_at)",$tenantId);
            $day->execute([$dayBucket,$tenantId,$dayBucket,$dayEnd]);
        }
        $dayCursor=tenant_prepare($pdo,"SELECT MAX(bucket_start) FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='day'",$tenantId);
        $dayCursor->execute([$tenantId]);$maxDay=(string)($dayCursor->fetchColumn()?:'');
        $dayProcessedThrough=$maxDay===''?'':gmdate('Y-m-d H:i:s',strtotime($maxDay.' UTC')+86400);
        /* Every destructive tier is batch-bounded. A delayed first run makes progress without one
           giant transaction; a later invocation continues where this one stopped. */
        $rawPruneBefore=$hourProcessedThrough===''?'1970-01-01 00:00:00':min($cuts['raw'],$hourProcessedThrough);
        $hourPruneBefore=$dayProcessedThrough===''?'1970-01-01 00:00:00':min($cuts['hour'],$dayProcessedThrough);
        $pruneRaw=tenant_prepare($pdo,'DELETE FROM network_device_metric_samples
            WHERE tenant_id=? AND observed_at<? ORDER BY observed_at,id LIMIT 5000',$tenantId);
        $pruneRaw->execute([$tenantId,$rawPruneBefore]);
        $pruneHour=tenant_prepare($pdo,"DELETE FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='hour' AND bucket_start<?
            ORDER BY bucket_start,metric_key LIMIT 5000",$tenantId);
        $pruneHour->execute([$tenantId,$hourPruneBefore]);
        $pruneDay=tenant_prepare($pdo,"DELETE FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='day' AND bucket_start<?
            ORDER BY bucket_start,metric_key LIMIT 5000",$tenantId);
        $pruneDay->execute([$tenantId,$cuts['day']]);
        $interfaceHourBucket=null;$interfaceDayBucket=null;
        $interfaceHistoryPruned=['raw'=>0,'hour'=>0,'day'=>0];
        if($interfaceHistoryReady){
            $interfaceHourBucket=snmp_interface_history_roll_hour($pdo,$tenantId,$currentHour);
            $interfaceDayBucket=snmp_interface_history_roll_day(
                $pdo,$tenantId,$currentDay,$interfaceHourBucket
            );
            $interfaceHistoryPruned=snmp_interface_history_prune(
                $pdo,$tenantId,$interfaceHistoryCuts
            );
        }
        $runIds=tenant_prepare($pdo,"SELECT r.id FROM network_poll_runs r
            WHERE r.tenant_id=? AND r.run_status IN ('completed','partial','failed','cancelled')
              AND r.finished_at<? AND NOT EXISTS(SELECT 1 FROM network_device_poll_state s
                WHERE s.tenant_id=r.tenant_id AND s.last_poll_run_id=r.id)
            ORDER BY r.run_status,r.finished_at,r.id LIMIT 1000",$tenantId);
        $runIds->execute([$tenantId,$rawPruneBefore]);$expiredRuns=array_map('intval',$runIds->fetchAll(PDO::FETCH_COLUMN));
        $runsPruned=0;
        if($expiredRuns){$marks=implode(',',array_fill(0,count($expiredRuns),'?'));
            $deleteRuns=tenant_prepare($pdo,"DELETE FROM network_poll_runs
                WHERE tenant_id=? AND id IN ($marks)",$tenantId);
            $deleteRuns->execute(array_merge([$tenantId],$expiredRuns));$runsPruned=$deleteRuns->rowCount();}
        $interfaceRunsPruned=0;
        if($interfaceReady){
            /* Interface rows are latest-state only and have no health rollup dependency. Their
               run evidence therefore uses the raw retention cutoff directly, even for a tenant
               with no health samples/hourly cursor. */
            $interfaceRunsPruned=snmp_interface_prune_runs($pdo,$tenantId,$cuts['raw']);
        }
        $lldpRunsPruned=$lldpReady?snmp_lldp_prune_runs($pdo,$tenantId,$cuts['raw']):0;
        $more=tenant_prepare($pdo,"SELECT
            EXISTS(SELECT 1 FROM network_device_metric_samples ms WHERE ms.tenant_id=? AND ms.observed_at<? LIMIT 1)
            OR EXISTS(SELECT 1 FROM network_device_metric_rollups hr WHERE hr.tenant_id=? AND hr.bucket_kind='hour' AND hr.bucket_start<? LIMIT 1)
            OR EXISTS(SELECT 1 FROM network_device_metric_rollups dr WHERE dr.tenant_id=? AND dr.bucket_kind='day' AND dr.bucket_start<? LIMIT 1)
            OR EXISTS(SELECT 1 FROM network_poll_runs r WHERE r.tenant_id=?
                AND r.run_status IN ('completed','partial','failed','cancelled') AND r.finished_at<?
                AND NOT EXISTS(SELECT 1 FROM network_device_poll_state s
                    WHERE s.tenant_id=r.tenant_id AND s.last_poll_run_id=r.id) LIMIT 1) AS more",$tenantId);
        $more->execute([$tenantId,$rawPruneBefore,$tenantId,$hourPruneBefore,$tenantId,$cuts['day'],$tenantId,$rawPruneBefore]);
        $retentionBacklog=(int)$more->fetchColumn();
        $interfaceRetentionBacklog=0;
        if($interfaceReady){
            $interfaceRetentionBacklog=snmp_interface_retention_backlog($pdo,$tenantId,$cuts['raw'])?1:0;
        }
        $interfaceHistoryBacklog=$interfaceHistoryReady&&snmp_interface_history_backlog(
            $pdo,$tenantId,$currentHour,$currentDay,$interfaceHistoryCuts
        )?1:0;
        $lldpRetentionBacklog=$lldpReady&&snmp_lldp_retention_backlog($pdo,$tenantId,$cuts['raw'])?1:0;
        $hourBacklog=tenant_prepare($pdo,'SELECT EXISTS(SELECT 1 FROM network_device_metric_samples
            WHERE tenant_id=? AND observed_at>=? AND observed_at<? LIMIT 1)',$tenantId);
        $hourBacklog->execute([$tenantId,$hourProcessedThrough===''?'1970-01-01 00:00:00':$hourProcessedThrough,$currentHour]);
        $dayBacklog=tenant_prepare($pdo,"SELECT EXISTS(SELECT 1 FROM network_device_metric_rollups
            WHERE tenant_id=? AND bucket_kind='hour' AND bucket_start>=? AND bucket_start<? LIMIT 1)",$tenantId);
        $dayBacklog->execute([$tenantId,$dayProcessedThrough===''?'1970-01-01 00:00:00':$dayProcessedThrough,$dayUpper]);
        $staleBacklog=tenant_prepare($pdo,"SELECT EXISTS(SELECT 1 FROM network_poll_runs r
            JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
            WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status IN ('queued','running')
              AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW()) LIMIT 1)",$tenantId);
        $staleBacklog->execute([$tenantId,$tenantId]);
        $interfaceStaleBacklog=0;
        if($interfaceReady){
            $ifStale=tenant_prepare($pdo,"SELECT EXISTS(SELECT 1 FROM network_interface_runs r
                JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
                WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status='running'
                  AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                    OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW()) LIMIT 1)",$tenantId);
            $ifStale->execute([$tenantId,$tenantId]);$interfaceStaleBacklog=(int)$ifStale->fetchColumn();
        }
        $lldpStaleBacklog=0;
        if($lldpReady){
            $lldpStale=tenant_prepare($pdo,"SELECT EXISTS(SELECT 1 FROM network_lldp_runs r
                JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
                WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status='running'
                  AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                    OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW()) LIMIT 1)",$tenantId);
            $lldpStale->execute([$tenantId,$tenantId]);$lldpStaleBacklog=(int)$lldpStale->fetchColumn();
        }
        $moreWork=$retentionBacklog||(int)$hourBacklog->fetchColumn()||(int)$dayBacklog->fetchColumn()
            ||(int)$staleBacklog->fetchColumn()||$interfaceRetentionBacklog||$interfaceStaleBacklog
            ||$interfaceHistoryBacklog
            ||$lldpRetentionBacklog||$lldpStaleBacklog;
        $line('tenant '.$tenantId.' apply: stale_closed='.$staleClosed
            .' interface_stale_closed='.$staleInterfacesClosed.' lldp_stale_closed='.$staleLldpClosed
            .' raw_pruned='.$pruneRaw->rowCount()
            .' hourly_pruned='.$pruneHour->rowCount().' daily_pruned='.$pruneDay->rowCount()
            .' poll_runs_pruned='.$runsPruned.' interface_runs_pruned='.$interfaceRunsPruned
            .' interface_raw_pruned='.$interfaceHistoryPruned['raw']
            .' interface_hourly_pruned='.$interfaceHistoryPruned['hour']
            .' interface_daily_pruned='.$interfaceHistoryPruned['day']
            .' lldp_runs_pruned='.$lldpRunsPruned
            .' hour_bucket='.($hourBucket===''?'none':$hourBucket)
            .' day_bucket='.($dayBucket===''?'none':$dayBucket)
            .' interface_hour_bucket='.($interfaceHourBucket??'none')
            .' interface_day_bucket='.($interfaceDayBucket??'none')
            .' more_work='.($moreWork?1:0));
    });
    if(($result['exit_code']??1)!==0)throw new RuntimeException('tenant work failed');
    $line($dry?'done (read-only dry-run)':'done (rollups refreshed and retention applied)');
}catch(Throwable$e){$line('FAILED: internal_error=1');$mpHeartbeat?->finish(1); exit(1);}
