<?php
/**
 * Tenant-owned SNMP network-device availability incidents.
 *
 * Endpoint alerts are intentionally not reused here: their authoritative owner is agents.id.
 * Network incidents instead follow network_devices and carry a direct tenant stamp through their
 * policy, incident, and delivery rows. The ingest caller owns the transaction so the poll-state
 * transition, incident edge, and outbox rows commit or roll back together.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';

const MP_SNMP_NETWORK_ALERT_RULE = 'availability';

/** Exact admission scope for notification consumers; never infer a client from ambient context. */
function snmp_network_evaluation_scope(?array$window,string$switch,int$tenantId,int$clientId,
    int$profileId,int$deviceId,?DateTimeImmutable$now=null,bool$requireOptIn=true):?array
{
    if(!function_exists('snmp_health_pilot_window_sanitize'))require_once __DIR__.'/snmp_health_pilot.php';
    $safe=$window===null?null:snmp_health_pilot_window_sanitize($window,$now);
    if($safe===null||!isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch])
        ||$safe['tenant_id']!==$tenantId||$safe['client_id']!==$clientId)return null;
    $target=null;
    foreach($safe['targets']as$row)if($row['profile_id']===$profileId&&$row['device_id']===$deviceId)$target=$row;
    if($target===null)return null;
    if($requireOptIn&&$safe['kind']===MP_SNMP_HEALTH_MONITORING_KIND
        &&!in_array($deviceId,snmp_health_admission_opt_in($safe,$switch,$now),true))return null;
    return$safe;
}

/** Re-read device ownership and the live admission inside the producer's tenant-first transaction. */
function snmp_network_evaluation_admission(PDO$pdo,int$tenantId,int$deviceId,string$switch,
    ?array$admission=null,?DateTimeImmutable$now=null,bool$requireOptIn=true):?array
{
    if(!function_exists('snmp_health_pilot_window_load'))require_once __DIR__.'/snmp_health_pilot.php';
    $window=$admission??snmp_health_pilot_window_load($now);
    if($window===null||($window['tenant_id']??null)!==$tenantId)return null;
    $st=tenant_prepare($pdo,'SELECT d.client_id,d.discovery_profile_id FROM network_devices d
        JOIN network_scan_profiles p ON p.tenant_id=d.tenant_id AND p.client_id=d.client_id AND p.id=d.discovery_profile_id
        WHERE d.tenant_id=? AND d.id=?',$tenantId);
    $st->execute([$tenantId,$deviceId]);$device=$st->fetch();
    return!is_array($device)?null:snmp_network_evaluation_scope($window,$switch,$tenantId,(int)$device['client_id'],
        (int)$device['discovery_profile_id'],$deviceId,$now,$requireOptIn);
}

/**
 * Notification consumers own no leases. Serialize with producers/delivery via the tenant row,
 * discard only this exact scope's pending notifications, and optionally publish the opt-in while
 * that fence is held. No health state, policy or historical incident is reset.
 */
function snmp_network_notification_quiesce(PDO$pdo,array$spec,string$switch,?callable$publish=null):array
{
    $rules=$switch==='rules_enabled';
    if(!$rules&&$switch!=='alerts_enabled')throw new InvalidArgumentException('invalid notification switch');
    if($rules&&!function_exists('snmp_network_rules_lifecycle_schema_present'))require_once __DIR__.'/snmp_network_rules.php';
    if($pdo->inTransaction())throw new RuntimeException('notification transition already active');
    $pdo->beginTransaction();
    try{
        $lock=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');$lock->execute([$spec['tenant_id']]);
        if($lock->fetchColumn()===false)throw new RuntimeException('notification tenant missing');
        $ready=$rules?snmp_network_rules_lifecycle_schema_present($pdo):snmp_network_alerts_lifecycle_schema_present($pdo);
        $skipped=0;
        if($ready){
            $st=$rules?tenant_prepare($pdo,"UPDATE network_rule_deliveries q
                JOIN network_rule_alerts a ON a.tenant_id=q.tenant_id AND a.id=q.network_rule_alert_id
                JOIN network_devices d ON d.tenant_id=a.tenant_id AND d.id=a.device_id
                SET q.status='skipped',q.last_error='Stopped at SNMP rules opt-in boundary'
                WHERE q.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=? AND d.id=? AND q.status='pending'",$spec['tenant_id'])
                :tenant_prepare($pdo,"UPDATE network_alert_deliveries q
                JOIN network_alerts a ON a.tenant_id=q.tenant_id AND a.id=q.network_alert_id
                JOIN network_devices d ON d.tenant_id=a.tenant_id AND d.id=a.device_id
                SET q.status='skipped',q.last_error='Stopped at SNMP alerts opt-in boundary'
                WHERE q.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=? AND d.id=? AND q.status='pending'",$spec['tenant_id']);
            foreach($spec['targets']as$target){
                $st->execute([$spec['tenant_id'],$spec['client_id'],$target['profile_id'],$target['device_id']]);
                $skipped+=$st->rowCount();
            }
        }
        if($publish!==null)$publish();
        $pdo->commit();return['deliveries_skipped'=>$skipped];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** A recovery across re-enable is useful only if this exact tenant/incident's opening was sent. */
function snmp_network_incident_open_sent(PDO$pdo,int$tenantId,int$alertId,bool$rules,bool$peopleOnly=false):bool
{
    $channels = $peopleOnly ? " AND channel IN ('email','webhook')" : '';
    $st=$rules?tenant_prepare($pdo,"SELECT 1 FROM network_rule_deliveries
        WHERE tenant_id=? AND network_rule_alert_id=? AND event='open' AND status='sent'".$channels." LIMIT 1",$tenantId)
        :tenant_prepare($pdo,"SELECT 1 FROM network_alert_deliveries
        WHERE tenant_id=? AND network_alert_id=? AND event='open' AND status='sent'".$channels." LIMIT 1",$tenantId);
    $st->execute([$tenantId,$alertId]);return$st->fetchColumn()!==false;
}

/** True admits, false proves exclusion; null holds unreadable/transient admission state for retry. */
function snmp_network_delivery_admitted(PDO$pdo,int$tenantId,int$alertId,string$event,bool$rules,
    ?array$admission=null,?DateTimeImmutable$now=null,string$channel='email'):?bool
{
    if(!function_exists('snmp_health_pilot_window_load'))require_once __DIR__.'/snmp_health_pilot.php';
    try{$loaded=$admission??snmp_health_pilot_window_load($now);}
    catch(Throwable$e){return null;}
    $loaded=$loaded===null?null:snmp_health_pilot_window_sanitize($loaded,$now);
    if($loaded===null)return null;
    if(!in_array($event,['open','resolve'],true))return false;
    $st=$rules?tenant_prepare($pdo,'SELECT device_id,opened_at,resolved_at FROM network_rule_alerts WHERE tenant_id=? AND id=?',$tenantId)
        :tenant_prepare($pdo,'SELECT device_id,opened_at,resolved_at FROM network_alerts WHERE tenant_id=? AND id=?',$tenantId);
    $st->execute([$tenantId,$alertId]);$alert=$st->fetch();if(!is_array($alert))return false;
    $switch=$rules?'rules_enabled':'alerts_enabled';
    $window=snmp_network_evaluation_admission($pdo,$tenantId,(int)$alert['device_id'],$switch,$loaded,$now);
    if($window===null)return false;
    if($window['kind']===MP_SNMP_HEALTH_MONITORING_KIND){
        $at=$alert[$event==='open'?'opened_at':'resolved_at'];
        $since=snmp_health_pilot_utc($window[MP_SNMP_HEALTH_OPT_IN_STARTS[$switch]])->format('Y-m-d H:i:s');
        if(!is_string($at)||$at<=$since)return false;
        // A ticket alone cannot admit a new email or webhook across an opt-in boundary.
        if($event==='resolve' && $channel!=='svc' && (string)$alert['opened_at']<=$since)
            return snmp_network_incident_open_sent($pdo,$tenantId,$alertId,$rules,true);
    }
    if($event!=='resolve' || $channel!=='svc')return true;
    // Within either kind of window, a ticket recovery needs its own opening. Availability may
    // recover while that opening is still pending. Let the opening reach a decision first.
    $open=$rules?tenant_prepare($pdo,"SELECT status FROM network_rule_deliveries
        WHERE tenant_id=? AND network_rule_alert_id=? AND event='open' AND channel='svc' AND target=''",$tenantId)
        :tenant_prepare($pdo,"SELECT status FROM network_alert_deliveries
        WHERE tenant_id=? AND network_alert_id=? AND event='open' AND channel='svc' AND target=''",$tenantId);
    $open->execute([$tenantId,$alertId]);
    return match($open->fetchColumn()){'sent'=>true,'pending'=>null,default=>false};
}

/** The same optional service module is used by the endpoint alert sender. */
function snmp_network_ticket_enabled(PDO $pdo): bool
{
    if (!is_file(__DIR__.'/svc_notify.php')) return false;
    require_once __DIR__.'/svc_notify.php';
    // The source column is installed last, after both delivery tables can store the channel.
    return svc_enabled() && svc_outbox_has_source($pdo);
}

/** Exact, fail-closed master gate. Integers and truthy strings never activate alerting. */
function snmp_network_alerts_enabled(?array $networkSettings = null, ?array $alertSettings = null): bool
{
    if ($networkSettings === null) {
        $raw = cfg('network_snmp', []);
        $networkSettings = is_array($raw) ? $raw : [];
    }
    if ($alertSettings === null) {
        $raw = cfg('alerts', []);
        $alertSettings = is_array($raw) ? $raw : [];
    }
    return ($networkSettings['alerts_enabled'] ?? false) === true
        && ($alertSettings['enabled'] ?? false) === true;
}

/** Three-table availability probe for safe code-before-schema and gate-off recovery handling. */
function snmp_network_alerts_schema_available(PDO $pdo): bool
{
    try {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $st = $pdo->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type='table'
                  AND name IN('network_alert_policies','network_alerts','network_alert_deliveries')"
            );
        } else {
            $st = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.tables
                  WHERE table_schema=DATABASE()
                    AND table_name IN('network_alert_policies','network_alerts','network_alert_deliveries')"
            );
        }
        return $st instanceof PDOStatement && (int)$st->fetchColumn() === 3;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Strict lifecycle probe: true absence is additive-deploy compatible, but a partial family or
 * metadata failure must abort retirement so an active incident/outbox cannot outlive its device.
 */
function snmp_network_alerts_lifecycle_schema_present(PDO $pdo): bool
{
    return mp_lifecycle_optional_tables_present(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table'
          AND name IN('network_alert_policies','network_alerts','network_alert_deliveries')",
        "SELECT COUNT(*) FROM information_schema.tables
          WHERE table_schema=DATABASE()
            AND table_name IN('network_alert_policies','network_alerts','network_alert_deliveries')",
        3
    );
}

/** PURE lifecycle decision for one serialized device-health observation. */
function snmp_network_alert_decision(string $oldStatus, string $newStatus, bool $hasActive): string
{
    if ($newStatus === 'reachable' && $hasActive) return 'resolve';
    if ($newStatus === 'unreachable') return $hasActive ? 'update' : 'open';
    return 'none';
}

/** Safe fixed-vocabulary incident text; no SNMP payload or credential data enters the message. */
function snmp_network_alert_message(int $consecutiveFailures, string $failureCode): string
{
    $failures = max(3, min(65_535, $consecutiveFailures));
    $reason = [
        'timeout' => 'timeout',
        'auth_report_rejected' => 'authentication report rejected',
        'transport_error' => 'transport error',
        'protocol_error' => 'protocol error',
    ][$failureCode] ?? 'poll failure';
    return "SNMP device unreachable after {$failures} consecutive checks ({$reason})";
}

/** Compact webhook target format shared with the existing dispatcher, kept network-specific. */
function snmp_network_alert_webhook_target_string(array $webhook): string
{
    $type = strtolower((string)($webhook['type'] ?? 'generic'));
    if ($type === 'telegram') {
        $token = trim((string)($webhook['token'] ?? ''));
        $chat = trim((string)($webhook['chat_id'] ?? ''));
        return ($token !== '' && $chat !== '') ? ('telegram|' . $token . '|' . $chat) : '';
    }
    $url = trim((string)($webhook['url'] ?? ''));
    if ($url === '' || preg_match('#^https://#i', $url) !== 1) return '';
    if (!in_array($type, ['slack', 'discord', 'teams', 'generic'], true)) $type = 'generic';
    return $type . '|' . $url;
}

/**
 * Enqueue open/resolve notifications inside the caller's tenant-locked transaction.
 * Recipients are resolved from the alert's direct lineage, never from an ambient or submitted id.
 */
function snmp_network_alert_enqueue(
    PDO $pdo,
    int $tenantId,
    int $alertId,
    string $event,
    ?string $suppressReason = null,
    bool $openingBeforeOptIn = false
): void
{
    if (!in_array($event, ['open', 'resolve'], true)) {
        throw new InvalidArgumentException('invalid network alert event');
    }
    if ($tenantId !== tenant_require()) {
        throw new TenantLifecycleInvalid('network alert enqueue is outside the bound tenant');
    }

    $lineage = tenant_prepare(
        $pdo,
        'SELECT na.notification_snapshot_enabled
           FROM network_alerts na
          WHERE na.tenant_id=? AND na.id=? FOR UPDATE',
        $tenantId
    );
    $lineage->execute([$tenantId, $alertId]);
    $snapshot = $lineage->fetchColumn();
    if ($snapshot === false) throw new TenantScopeMissing('network alert lineage is missing');
    if ((int)$snapshot !== 1) return;

    $recipients = mp_alert_recipients($pdo, $tenantId);
    $insert = tenant_prepare(
        $pdo,
        'INSERT INTO network_alert_deliveries
            (tenant_id,network_alert_id,event,channel,target,status,last_error,next_try_at)
         VALUES(?,?,?,?,?,?,?,?)',
        $tenantId
    );
    $now = gmdate('Y-m-d H:i:s');
    $deliveryStatus = $suppressReason === null ? 'pending' : 'skipped';
    $deliveryError = $suppressReason === null ? '' : mb_substr($suppressReason, 0, 255);
    if (snmp_network_ticket_enabled($pdo)) {
        $insert->execute([$tenantId, $alertId, $event, 'svc', '', $deliveryStatus, $deliveryError, $now]);
    }
    if ($suppressReason === null && $openingBeforeOptIn && !snmp_network_incident_open_sent($pdo,$tenantId,$alertId,false,true)) {
        $deliveryStatus = 'skipped';
        $deliveryError = 'No opening email or webhook was sent before monitoring resumed';
    }
    $email = array_values(array_unique(array_filter(
        array_map(static fn($v): string => trim((string)$v), $recipients['email_to'] ?? []),
        static fn(string $v): bool => $v !== ''
    )));
    if ($email !== []) {
        $insert->execute([
            $tenantId, $alertId, $event, 'email', mb_substr(implode(',', $email), 0, 255),
            $deliveryStatus, $deliveryError, $now,
        ]);
    }

    $targets = [];
    foreach (($recipients['webhooks'] ?? []) as $webhook) {
        if (!is_array($webhook)) continue;
        $target = snmp_network_alert_webhook_target_string($webhook);
        if ($target === '' || isset($targets[$target])) continue;
        $targets[$target] = true;
        $insert->execute([
            $tenantId, $alertId, $event, 'webhook', mb_substr($target, 0, 255),
            $deliveryStatus, $deliveryError, $now,
        ]);
    }
}

/** Terminalize unsent notification work for one incident while its owning transaction is locked. */
function snmp_network_alert_skip_pending(
    PDO $pdo,
    int $tenantId,
    int $alertId,
    string $reason
): int {
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('network alert delivery shutdown requires a transaction');
    }
    if ($tenantId !== tenant_require()) {
        throw new TenantLifecycleInvalid('network alert delivery shutdown is outside the bound tenant');
    }
    $skip = tenant_prepare(
        $pdo,
        "UPDATE network_alert_deliveries d
            SET d.status='skipped',d.last_error=?
          WHERE d.tenant_id=? AND d.network_alert_id=? AND d.status='pending'",
        $tenantId
    );
    $skip->execute([mb_substr($reason, 0, 255), $tenantId, $alertId]);
    return $skip->rowCount();
}

/** Terminalize every unsent notification for one device, including earlier resolved incidents. */
function snmp_network_alert_skip_device_pending(
    PDO $pdo,
    int $tenantId,
    int $deviceId,
    string $reason
): int {
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('network device delivery shutdown requires a transaction');
    }
    if ($tenantId !== tenant_require() || $deviceId <= 0) {
        throw new TenantLifecycleInvalid('network device delivery shutdown is outside the bound tenant');
    }
    $skip = tenant_prepare(
        $pdo,
        "UPDATE network_alert_deliveries d
           JOIN network_alerts na
             ON na.tenant_id=d.tenant_id AND na.id=d.network_alert_id
            SET d.status='skipped',d.last_error=?
          WHERE d.tenant_id=? AND na.tenant_id=? AND na.device_id=? AND d.status='pending'",
        $tenantId
    );
    $skip->execute([mb_substr($reason, 0, 255), $tenantId, $tenantId, $deviceId]);
    return $skip->rowCount();
}

/**
 * Apply one health edge. The caller must already hold the tenant registry lock and the device's
 * network_device_poll_state row, and must keep this call inside that same transaction.
 *
 * @return 'disabled'|'retired'|'none'|'opened'|'updated'|'resolved'
 */
function snmp_network_alert_transition(
    PDO $pdo,
    int $tenantId,
    int $profileId,
    int $deviceId,
    int $pollRunId,
    string $oldStatus,
    string $newStatus,
    int $consecutiveFailures,
    string $failureCode,
    string $observedAt,
    bool $allowOpenAndNotify = true,
    ?array $admission = null,
    ?DateTimeImmutable $now = null
): string {
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('network alert transition requires the health transaction');
    }
    if ($pollRunId <= 0) throw new InvalidArgumentException('invalid network alert poll run');
    if ($tenantId !== tenant_require()) {
        throw new TenantLifecycleInvalid('network alert transition is outside the bound tenant');
    }
    $window=snmp_network_evaluation_admission($pdo,$tenantId,$deviceId,'alerts_enabled',$admission,$now,false);
    if($window===null||!in_array($profileId,array_column($window['targets'],'profile_id'),true))return 'disabled';
    $optedIn=$window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND
        ||in_array($deviceId,snmp_health_admission_opt_in($window,'alerts_enabled',$now),true);
    $allowOpenAndNotify=$allowOpenAndNotify&&$optedIn;$since=null;
    if($window['kind']===MP_SNMP_HEALTH_MONITORING_KIND&&$optedIn){
        $since=snmp_health_pilot_utc($window['alerts_started_at'])->format('Y-m-d H:i:s');
        $run=tenant_prepare($pdo,'SELECT started_at FROM network_poll_runs
            WHERE tenant_id=? AND profile_id=? AND id=? AND collector_agent_id=?',$tenantId);
        $run->execute([$tenantId,$profileId,$pollRunId,$window['agent_id']]);$started=$run->fetchColumn();
        // Same-second and in-flight pre-opt-in runs belong to the old evidence window.
        if(!is_string($started)||$started<=$since)return 'disabled';
        if($newStatus==='unreachable'){
            $recent=tenant_prepare($pdo,"SELECT t.target_status FROM network_poll_run_targets t
                JOIN network_poll_runs r ON r.tenant_id=t.tenant_id AND r.id=t.poll_run_id
                WHERE t.tenant_id=? AND t.device_id=? AND r.profile_id=? AND r.collector_agent_id=?
                  AND r.started_at>? AND r.id<=? AND (r.id=? OR r.run_status IN('completed','partial','failed'))
                ORDER BY r.id DESC LIMIT 3",$tenantId);
            $recent->execute([$tenantId,$deviceId,$profileId,$window['agent_id'],$since,$pollRunId,$pollRunId]);
            $results=$recent->fetchAll(PDO::FETCH_COLUMN);
            if(count($results)!==3||array_filter($results,static fn($status):bool=>$status!=='failed')!==[])return 'warming_up';
        }
    }

    $policySt = tenant_prepare(
        $pdo,
        'SELECT p.id,p.is_enabled,p.notifications_enabled,d.device_status
           FROM network_alert_policies p
           JOIN network_devices d
             ON d.tenant_id=p.tenant_id AND d.id=p.device_id
          WHERE p.tenant_id=? AND d.tenant_id=? AND d.discovery_profile_id=? AND d.id=?
          FOR UPDATE',
        $tenantId
    );
    $policySt->execute([$tenantId, $tenantId, $profileId, $deviceId]);
    $policy = $policySt->fetch();
    if (!is_array($policy)) return 'disabled';

    $activeSt = tenant_prepare(
        $pdo,
        "SELECT na.id,na.notification_snapshot_enabled,na.opened_at
           FROM network_alerts na
          WHERE na.tenant_id=? AND na.device_id=? AND na.rule_key='availability'
            AND na.status IN('open','acked')
          FOR UPDATE",
        $tenantId
    );
    $activeSt->execute([$tenantId, $deviceId]);
    $active = $activeSt->fetch();
    if(!$optedIn&&!is_array($active))return 'disabled';
    if(is_array($active)&&$since!==null&&(string)$active['opened_at']<=$since
        &&!snmp_network_incident_open_sent($pdo,$tenantId,(int)$active['id'],false))$allowOpenAndNotify=false;
    if ((string)$policy['device_status'] === 'retired') {
        if (!is_array($active)) return 'retired';
        $retirementReason = 'Stopped because the network device was retired';
        snmp_network_alert_skip_device_pending($pdo, $tenantId, $deviceId, $retirementReason);
        $retire = tenant_prepare(
            $pdo,
            "UPDATE network_alerts na
                SET na.status='resolved',na.last_poll_run_id=?,na.last_observed_at=?,
                    na.resolved_at=?,na.resolution_reason='retired'
              WHERE na.tenant_id=? AND na.id=? AND na.status IN('open','acked')",
            $tenantId
        );
        $retire->execute([$pollRunId,$observedAt,$observedAt,$tenantId,(int)$active['id']]);
        if($retire->rowCount()!==1)throw new RuntimeException('network alert retirement lost ownership');
        snmp_network_alert_enqueue($pdo, $tenantId, (int)$active['id'], 'resolve', $retirementReason);
        $disable = tenant_prepare(
            $pdo,
            'UPDATE network_alert_policies p
                SET p.is_enabled=0,p.notifications_enabled=0
              WHERE p.tenant_id=? AND p.id=? AND (p.is_enabled=1 OR p.notifications_enabled=1)',
            $tenantId
        );
        $disable->execute([$tenantId, (int)$policy['id']]);
        return 'retired';
    }
    if (is_array($active) && !$allowOpenAndNotify) {
        snmp_network_alert_skip_pending(
            $pdo,
            $tenantId,
            (int)$active['id'],
            'Stopped because SNMP network alerts are disabled'
        );
    }
    $decision = snmp_network_alert_decision($oldStatus, $newStatus, is_array($active));

    if ($decision === 'resolve') {
        $update = tenant_prepare(
            $pdo,
            "UPDATE network_alerts na
                SET na.status='resolved',na.last_poll_run_id=?,na.last_observed_at=?,
                    na.resolved_at=?,na.resolution_reason='recovered'
              WHERE na.tenant_id=? AND na.id=? AND na.status IN('open','acked')",
            $tenantId
        );
        $update->execute([$pollRunId, $observedAt, $observedAt, $tenantId, (int)$active['id']]);
        if ($update->rowCount() !== 1) throw new RuntimeException('network alert resolution lost ownership');
        snmp_network_alert_enqueue(
            $pdo,
            $tenantId,
            (int)$active['id'],
            'resolve',
            $allowOpenAndNotify ? null : 'Stopped because SNMP network alerts are disabled',
            $since !== null && (string)$active['opened_at'] <= $since
        );
        return 'resolved';
    }

    if ($newStatus !== 'unreachable') return 'none';
    if ($consecutiveFailures < 3 || $consecutiveFailures > 65_535) {
        throw new InvalidArgumentException('invalid network alert failure count');
    }
    if (!in_array($failureCode, ['timeout','auth_report_rejected','transport_error','protocol_error'], true)) {
        throw new InvalidArgumentException('invalid network alert failure code');
    }

    $message = snmp_network_alert_message($consecutiveFailures, $failureCode);
    if ($decision === 'update') {
        $update = tenant_prepare(
            $pdo,
            'UPDATE network_alerts na
                SET na.last_poll_run_id=?,na.last_failure_code=?,na.last_consecutive_failures=?,
                    na.message=?,na.last_observed_at=?
              WHERE na.tenant_id=? AND na.id=? AND na.status IN(\'open\',\'acked\')',
            $tenantId
        );
        $update->execute([
            $pollRunId, $failureCode, $consecutiveFailures, mb_substr($message, 0, 255), $observedAt,
            $tenantId, (int)$active['id'],
        ]);
        $updatedRows = $update->rowCount();
        if ($updatedRows === 0) {
            $owned = tenant_prepare(
                $pdo,
                "SELECT na.id FROM network_alerts na
                  WHERE na.tenant_id=? AND na.id=? AND na.status IN('open','acked')
                  FOR UPDATE",
                $tenantId
            );
            $owned->execute([$tenantId, (int)$active['id']]);
            if ((int)$owned->fetchColumn() !== (int)$active['id']) {
                throw new RuntimeException('network alert update lost ownership');
            }
        } elseif ($updatedRows !== 1) {
            throw new RuntimeException('network alert update lost ownership');
        }
        return 'updated';
    }

    if (!$allowOpenAndNotify || (int)$policy['is_enabled'] !== 1) return 'disabled';
    $insert = tenant_prepare(
        $pdo,
        "INSERT INTO network_alerts
            (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,rule_key,severity,status,
             notification_snapshot_enabled,last_failure_code,last_consecutive_failures,message,
             opened_at,last_observed_at)
         VALUES(?,?,?,?,?,?,'critical','open',?,?,?,?,?,?)",
        $tenantId
    );
    $insert->execute([
        $tenantId, (int)$policy['id'], $deviceId, $pollRunId, $pollRunId,
        MP_SNMP_NETWORK_ALERT_RULE,
        (int)$policy['notifications_enabled'], $failureCode, $consecutiveFailures,
        mb_substr($message, 0, 255), $observedAt, $observedAt,
    ]);
    $alertId = (int)$pdo->lastInsertId();
    if ($alertId <= 0) throw new RuntimeException('network alert insert failed');
    snmp_network_alert_enqueue($pdo, $tenantId, $alertId, 'open');
    return 'opened';
}

/**
 * Retire one exact saved device and close any active availability incident in the same tenant-first
 * transaction. Retirement is administrative evidence, never a fabricated successful poll, so every
 * unsent open/recovery delivery is terminalized, active interface work is cancelled, and the last
 * poll-run/interface evidence is retained.
 *
 * @return array{changed:bool,alert_resolved:bool,deliveries_skipped:int,policies_disabled:int}
 */
function snmp_network_device_retire(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    int $deviceId,
    ?DateTimeImmutable $now = null
): array {
    if ($tenantId !== tenant_require() || $clientId <= 0 || $deviceId <= 0) {
        throw new TenantLifecycleInvalid('network device retirement is outside the bound tenant');
    }
    $clock = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $retiredAt = $clock->format('Y-m-d H:i:s');

    return mp_active_tenant_write(
        $pdo,
        $tenantId,
        static function (PDO $transactionPdo) use (
            $tenantId,
            $clientId,
            $deviceId,
            $retiredAt
        ): array {
            $deviceSt = tenant_prepare(
                $transactionPdo,
                'SELECT d.id,d.device_status,d.updated_at FROM network_devices d
                  WHERE d.tenant_id=? AND d.client_id=? AND d.id=? FOR UPDATE',
                $tenantId
            );
            $deviceSt->execute([$tenantId, $clientId, $deviceId]);
            $device = $deviceSt->fetch();
            if (!is_array($device)) throw new DomainException('Saved network device not found.');

            $changed = (string)$device['device_status'] !== 'retired';
            $alertResolved = false;
            $deliveriesSkipped = 0;
            $policiesDisabled = 0;
            $reason = 'Stopped because the network device was retired';

            if (snmp_network_alerts_lifecycle_schema_present($transactionPdo)) {
                $policy = tenant_prepare(
                    $transactionPdo,
                    'SELECT p.id FROM network_alert_policies p
                      WHERE p.tenant_id=? AND p.device_id=? FOR UPDATE',
                    $tenantId
                );
                $policy->execute([$tenantId, $deviceId]);
                $policyRow = $policy->fetch();

                $active = tenant_prepare(
                    $transactionPdo,
                    "SELECT na.id,na.opened_at,na.last_observed_at,na.acked_at FROM network_alerts na
                      WHERE na.tenant_id=? AND na.device_id=? AND na.rule_key='availability'
                        AND na.status IN('open','acked') FOR UPDATE",
                    $tenantId
                );
                $active->execute([$tenantId, $deviceId]);
                $activeRow = $active->fetch();
                $deliveriesSkipped = snmp_network_alert_skip_device_pending(
                    $transactionPdo,
                    $tenantId,
                    $deviceId,
                    $reason
                );
                if (is_array($activeRow)) {
                    $alertId = (int)$activeRow['id'];
                    $effectiveRetiredAt = $retiredAt;
                    foreach (['opened_at','last_observed_at','acked_at'] as $timeField) {
                        $observed = (string)($activeRow[$timeField] ?? '');
                        if ($observed > $effectiveRetiredAt) $effectiveRetiredAt = $observed;
                    }
                    $resolve = tenant_prepare(
                        $transactionPdo,
                        "UPDATE network_alerts na
                            SET na.status='resolved',na.last_observed_at=?,na.resolved_at=?,
                                na.resolution_reason='retired'
                          WHERE na.tenant_id=? AND na.id=? AND na.status IN('open','acked')",
                        $tenantId
                    );
                    $resolve->execute([$effectiveRetiredAt, $effectiveRetiredAt, $tenantId, $alertId]);
                    if ($resolve->rowCount() !== 1) {
                        throw new RuntimeException('network alert retirement lost ownership');
                    }
                    snmp_network_alert_enqueue(
                        $transactionPdo,
                        $tenantId,
                        $alertId,
                        'resolve',
                        $reason
                    );
                    $alertResolved = true;
                }

                if (is_array($policyRow)) {
                    $disable = tenant_prepare(
                        $transactionPdo,
                        'UPDATE network_alert_policies p
                            SET p.is_enabled=0,p.notifications_enabled=0
                          WHERE p.tenant_id=? AND p.device_id=?
                            AND (p.is_enabled=1 OR p.notifications_enabled=1)',
                        $tenantId
                    );
                    $disable->execute([$tenantId, $deviceId]);
                    $policiesDisabled = $disable->rowCount();
                }
            }

            /* The interface slice is additive and may be deployed before its protected schema. Load
               its code when present, then let its exact schema probe decide whether there is work to
               cancel. This call stays inside the already tenant-first/device-locked transaction and
               must precede the irreversible device-status transition. */
            if (!function_exists('snmp_interface_cancel_device_runs')) {
                $interfaceLibrary = __DIR__ . '/snmp_interfaces.php';
                if (is_file($interfaceLibrary)) require_once $interfaceLibrary;
            }
            $deviceRetiredAt = max($retiredAt, (string)($device['updated_at'] ?? ''));
            if (function_exists('snmp_interface_cancel_device_runs')) {
                snmp_interface_cancel_device_runs(
                    $transactionPdo,
                    $tenantId,
                    $deviceId,
                    $deviceRetiredAt
                );
            }
            if (!function_exists('snmp_lldp_cancel_device_runs')) {
                $lldpLibrary = __DIR__ . '/snmp_lldp_topology.php';
                if (is_file($lldpLibrary)) require_once $lldpLibrary;
            }
            if (function_exists('snmp_lldp_cancel_device_runs')) {
                snmp_lldp_cancel_device_runs(
                    $transactionPdo,
                    $tenantId,
                    $deviceId,
                    $deviceRetiredAt
                );
            }
            /* Typed interface rules are a separate additive family. A genuine absence is a
               mixed-deploy no-op; a partial family or metadata error aborts retirement so no
               active incident or pending delivery can survive behind a retired device. */
            if (!function_exists('snmp_network_rules_lifecycle_schema_present')) {
                $ruleLibrary = __DIR__ . '/snmp_network_rules.php';
                if (is_file($ruleLibrary)) require_once $ruleLibrary;
            }
            if (function_exists('snmp_network_rules_lifecycle_schema_present')
                && snmp_network_rules_lifecycle_schema_present($transactionPdo)) {
                snmp_network_rules_retire_device(
                    $transactionPdo,
                    $tenantId,
                    $deviceId,
                    $deviceRetiredAt
                );
            }

            if ($changed) {
                $retire = tenant_prepare(
                    $transactionPdo,
                    "UPDATE network_devices d SET d.device_status='retired',d.updated_at=?
                      WHERE d.tenant_id=? AND d.client_id=? AND d.id=? AND d.device_status<>'retired'",
                    $tenantId
                );
                $retire->execute([$deviceRetiredAt, $tenantId, $clientId, $deviceId]);
                if ($retire->rowCount() !== 1) {
                    throw new RuntimeException('network device retirement lost ownership');
                }
            }

            return [
                'changed'=>$changed,
                'alert_resolved'=>$alertResolved,
                'deliveries_skipped'=>$deliveriesSkipped,
                'policies_disabled'=>$policiesDisabled,
            ];
        }
    );
}

/** Count unacknowledged network incidents for badges. Pre-migration remains endpoint-only. */
function snmp_network_alerts_open_count(): int
{
    $pdo = db();
    if (!snmp_network_alerts_schema_available($pdo)) return 0;
    try {
        $st = tenant_prepare(
            $pdo,
            "SELECT COUNT(*) FROM network_alerts na WHERE na.tenant_id=? AND na.status='open'"
        );
        $st->execute([tenant_require()]);
        return (int)$st->fetchColumn();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) { throw new RuntimeException('network alert count unavailable', 0, $e); }
}

/** Tenant-bounded, presentation-safe network incident reader. */
/**
 * $clientId (optional) narrows the list to one client's equipment inside the tenant-bound query and before
 * the LIMIT, bound as a parameter, so a busy client cannot crowd another client's alerts out of it (the
 * client filter on the Alerts page, audit D D12).
 */
function snmp_network_alerts_list(string $status = 'active', int $limit = 200, ?int $clientId = null): array
{
    $limit = max(1, min(500, $limit));
    $where = "na.status IN('open','acked')";
    if ($status === 'resolved') $where = "na.status='resolved'";
    elseif ($status === 'all') $where = '1=1';
    $pdo = db();
    if (!snmp_network_alerts_schema_available($pdo)) return [];
    try {
        $st = tenant_prepare(
            $pdo,
            "SELECT na.id,na.device_id,nd.discovery_profile_id AS profile_id,
                    na.opened_poll_run_id,na.last_poll_run_id,
                    na.rule_key,na.severity,na.status,
                    na.last_failure_code,na.last_consecutive_failures,na.message,na.opened_at,
                    na.last_observed_at,na.acked_at,na.acked_by,na.resolved_at,na.resolution_reason,
                    nd.sys_name,nd.vendor,nd.model,nd.device_status,
                    p.name AS profile_name,c.id AS client_id,c.name AS client_name,
                    s.id AS site_id,s.name AS site_name,u.full_name AS acked_by_name,
                    (SELECT nda.ip_address FROM network_device_addresses nda
                      WHERE nda.tenant_id=na.tenant_id AND nda.device_id=na.device_id
                      ORDER BY nda.is_primary DESC,nda.id LIMIT 1) AS ip_address
               FROM network_alerts na
               JOIN network_devices nd ON nd.tenant_id=na.tenant_id AND nd.id=na.device_id
               JOIN network_scan_profiles p
                 ON p.tenant_id=na.tenant_id AND p.id=nd.discovery_profile_id
               JOIN clients c ON c.tenant_id=na.tenant_id AND c.id=nd.client_id
               LEFT JOIN sites s ON s.id=nd.site_id AND s.client_id=c.id
               LEFT JOIN users u ON u.tenant_id=na.tenant_id AND u.id=na.acked_by
              WHERE na.tenant_id=? AND nd.tenant_id=? AND p.tenant_id=? AND c.tenant_id=?
                AND {$where}" . ($clientId !== null ? ' AND nd.client_id=?' : '') . "
              ORDER BY FIELD(na.status,'open','acked','resolved'),na.opened_at DESC,na.id DESC
              LIMIT {$limit}",
            tenant_require()
        );
        $tenantId = tenant_require();
        $st->execute($clientId !== null ? [$tenantId, $tenantId, $tenantId, $tenantId, $clientId] : [$tenantId, $tenantId, $tenantId, $tenantId]);
        return $st->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) { throw new RuntimeException('network alert list unavailable', 0, $e); }
}

/** Read exact-device policy and active-incident state for one client integration page. */
function snmp_network_alert_client_states(PDO $pdo, int $tenantId, int $clientId): array
{
    if ($tenantId !== tenant_require() || $clientId <= 0) {
        throw new TenantLifecycleInvalid('network alert client state is outside the bound tenant');
    }
    if (!snmp_network_alerts_schema_available($pdo)) return [];
    $st = tenant_prepare(
        $pdo,
        "SELECT d.id AS device_id,p.id AS policy_id,p.is_enabled,p.notifications_enabled,
                na.id AS alert_id,na.status AS alert_status,na.opened_at,na.acked_at
           FROM network_devices d
           LEFT JOIN network_alert_policies p
             ON p.tenant_id=d.tenant_id AND p.device_id=d.id
           LEFT JOIN network_alerts na
             ON na.tenant_id=d.tenant_id AND na.device_id=d.id
            AND na.status IN('open','acked')
          WHERE d.tenant_id=? AND d.client_id=?
          ORDER BY d.id",
        $tenantId
    );
    $st->execute([$tenantId, $clientId]);
    $out = [];
    foreach ($st->fetchAll() as $row) $out[(int)$row['device_id']] = $row;
    return $out;
}

/** Acknowledge only an open incident owned by both the bound tenant and the acting user. */
function snmp_network_alert_ack(
    int $alertId,
    int $userId,
    ?DateTimeImmutable $now = null
): bool
{
    if ($alertId <= 0 || $userId <= 0) return false;
    $tenantId = tenant_require();
    $clock = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $ackedAt = $clock->format('Y-m-d H:i:s');
    return mp_active_tenant_write(
        db(),
        $tenantId,
        static function (PDO $pdo) use ($tenantId, $alertId, $userId, $ackedAt): bool {
            $st = tenant_prepare(
                $pdo,
                "UPDATE network_alerts na
                   JOIN users u ON u.id=? AND u.tenant_id=?
                    SET na.status='acked',na.acked_at=GREATEST(?,na.opened_at),na.acked_by=u.id
                  WHERE na.tenant_id=? AND na.id=? AND na.status='open'",
                $tenantId
            );
            $st->execute([$userId, $tenantId, $ackedAt, $tenantId, $alertId]);
            return $st->rowCount() === 1;
        }
    );
}
