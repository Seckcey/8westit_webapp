<?php
/** Plain-language presentation for a client's SNMPv3 setup and discovered devices. */
declare(strict_types=1);

function snmp_client_uptime_label($ticks):string
{
    if(filter_var($ticks,FILTER_VALIDATE_INT)===false||(int)$ticks<0)return'Not reported';
    $seconds=intdiv((int)$ticks,100);$days=intdiv($seconds,86400);$hours=intdiv($seconds%86400,3600);
    $minutes=intdiv($seconds%3600,60);
    if($days>0)return$days.'d'.($hours>0?' '.$hours.'h':'');
    if($hours>0)return$hours.'h'.($minutes>0?' '.$minutes.'m':'');
    return$minutes>0?$minutes.'m':'Less than 1m';
}

function snmp_client_monitoring_overdue(?array$state,?DateTimeImmutable$now=null):bool
{
    if($state===null)return false;
    $attempt=trim((string)($state['last_attempt_at']??''));$due=trim((string)($state['next_poll_at']??''));
    if($attempt===''||$due==='')return false;
    try{$zone=new DateTimeZone('UTC');$attemptAt=new DateTimeImmutable($attempt,$zone);$dueAt=new DateTimeImmutable($due,$zone);
        $clock=$now??new DateTimeImmutable('now',$zone);}catch(Throwable$e){return false;}
    $cadence=$dueAt->getTimestamp()-$attemptAt->getTimestamp();if($cadence<1)return false;
    $grace=max(300,min(86400,$cadence*2));
    return$clock->getTimestamp()>$dueAt->getTimestamp()+$grace;
}

/** @return array{label:string,class:string,online:bool} */
function snmp_client_monitoring_label(bool$pollingOn,bool$profileOn,?array$state,?DateTimeImmutable$now=null):array
{
    if(!$pollingOn)return['label'=>'Monitoring off','class'=>'network-status-muted','online'=>false];
    if(!$profileOn)return['label'=>'Not monitored','class'=>'network-status-muted','online'=>false];
    if($state===null||($state['current_status']??'never')==='never')
        return['label'=>'Waiting for first check','class'=>'network-status-muted','online'=>false];
    if(snmp_client_monitoring_overdue($state,$now))
        return['label'=>'Check overdue','class'=>'network-status-warn','online'=>false];
    $status=(string)($state['current_status']??'');
    if($status==='reachable')return['label'=>'Responding','class'=>'network-status-ok','online'=>true];
    if($status==='unreachable')return['label'=>'Not responding','class'=>'network-status-bad','online'=>false];
    $misses=max(1,min(2,(int)($state['consecutive_failures']??1)));
    return['label'=>$misses===1?'Missed 1 check':'Missed 2 checks','class'=>'network-status-warn','online'=>false];
}

/** A retired inventory record can retain historical poll state, but it must never look live. */
function snmp_client_device_monitoring_label(
    array$device,bool$pollingOn,bool$profileOn,?array$state,?DateTimeImmutable$now=null
):array {
    if(($device['device_status']??'')==='retired')
        return['label'=>'Retired','class'=>'network-status-muted','online'=>false];
    return snmp_client_monitoring_label($pollingOn,$profileOn,$state,$now);
}

function snmp_client_profile_monitoring_on(bool$runtimeReady,array$profile):bool
{
    return$runtimeReady&&(int)($profile['is_enabled']??0)===1&&(int)($profile['collector_enabled']??0)===1;
}

/** @return array{label:string,class:string} */
function snmp_client_network_alert_label(bool$schemaReady,bool$runtimeOn,?array$state):array
{
    if(!$schemaReady)return['label'=>'Not ready','class'=>'network-status-warn'];
    $status=(string)($state['alert_status']??'');
    if($status==='open')return['label'=>'Open critical alert','class'=>'network-status-bad'];
    if($status==='acked')return['label'=>'Acknowledged alert','class'=>'network-status-warn'];
    if((int)($state['is_enabled']??0)!==1)return['label'=>'Off','class'=>'network-status-muted'];
    if(!$runtimeOn)return['label'=>'Globally off','class'=>'network-status-muted'];
    return(int)($state['notifications_enabled']??0)===1
        ?['label'=>'On · notifications on','class'=>'network-status-ok']
        :['label'=>'On · in-app only','class'=>'network-status-ok'];
}

/** @return array{label:string,class:string} */
function snmp_client_interface_rate_state(array$interface):array
{
    if((int)($interface['is_present']??1)!==1)
        return['label'=>'Missing','class'=>'network-status-warn'];
    return match((string)($interface['rate_state']??'')){
        'current'=>['label'=>'Current','class'=>'network-status-ok'],
        'learning'=>['label'=>'Learning','class'=>'network-status-muted'],
        'reset'=>['label'=>'Reset detected','class'=>'network-status-warn'],
        default=>['label'=>'Unavailable','class'=>'network-status-muted'],
    };
}

function snmp_client_interface_rate_label($bps,array$interface):string
{
    $state=snmp_client_interface_rate_state($interface)['label'];
    if($state!=='Current')return$state;
    if(!is_int($bps)&&!is_float($bps)&&!(is_string($bps)&&is_numeric($bps)))return'Unavailable';
    $rate=(float)$bps;if(!is_finite($rate)||$rate<0)return'Unavailable';
    $units=['bps','Kbps','Mbps','Gbps','Tbps'];$unit=0;
    while($rate>=1000&&$unit<count($units)-1){$rate/=1000;$unit++;}
    $precision=$rate>=100?0:($rate>=10?1:2);
    $formatted=number_format($rate,$precision,'.','');
    if($precision>0)$formatted=rtrim(rtrim($formatted,'0'),'.');
    return$formatted.' '.$units[$unit];
}

/** @return array{label:string,class:string} */
function snmp_client_interface_reliability_state(array$interface):array
{
    if((int)($interface['is_present']??1)!==1)
        return['label'=>'Missing','class'=>'network-status-warn'];
    return match((string)($interface['reliability_state']??'')){
        'current'=>['label'=>'Current','class'=>'network-status-ok'],
        'learning'=>['label'=>'Learning','class'=>'network-status-muted'],
        'reset'=>['label'=>'Reset detected','class'=>'network-status-warn'],
        default=>['label'=>'Unavailable','class'=>'network-status-muted'],
    };
}

function snmp_client_interface_event_rate_label($value,array$interface):string
{
    if(snmp_client_interface_reliability_state($interface)['label']!=='Current')return'Unavailable';
    if(!is_int($value)&&!is_float($value)&&!(is_string($value)&&is_numeric($value)))return'Unavailable';
    $rate=(float)$value;if(!is_finite($rate)||$rate<0)return'Unavailable';
    $precision=$rate>=100?0:($rate>=1?2:($rate>=0.001?3:6));
    $formatted=rtrim(rtrim(number_format($rate,$precision,'.',''),'0'),'.');
    return($formatted===''?'0':$formatted).' /s';
}

function snmp_client_interface_name(array$interface):string
{
    foreach(['if_alias','if_name','if_descr']as$key){$value=trim((string)($interface[$key]??''));if($value!=='')return$value;}
    return'Interface '.max(0,(int)($interface['if_index']??0));
}

function snmp_client_interface_detail(array$interface):string
{
    $primary=snmp_client_interface_name($interface);$parts=[];
    foreach(['if_name','if_descr']as$key){$value=trim((string)($interface[$key]??''));if($value!==''&&$value!==$primary&&!in_array($value,$parts,true))$parts[]=$value;}
    return implode(' · ',$parts);
}

/** @return array{label:string,class:string} */
function snmp_client_interface_link_state(array$interface):array
{
    if((int)($interface['is_present']??1)!==1)
        return['label'=>'Missing from latest snapshot','class'=>'network-status-warn'];
    $admin=(string)($interface['admin_status']??'unknown');$oper=(string)($interface['oper_status']??'unknown');
    if($admin==='down')return['label'=>'Disabled','class'=>'network-status-muted'];
    return match($oper){
        'up'=>['label'=>'Up','class'=>'network-status-ok'],
        'down','lower_layer_down'=>['label'=>'Down','class'=>'network-status-bad'],
        'testing'=>['label'=>'Testing','class'=>'network-status-warn'],
        'dormant'=>['label'=>'Dormant','class'=>'network-status-warn'],
        'not_present'=>['label'=>'Not present','class'=>'network-status-warn'],
        default=>['label'=>'Unknown','class'=>'network-status-muted'],
    };
}

function snmp_client_interface_speed_label($mbps):string
{
    if(filter_var($mbps,FILTER_VALIDATE_INT)===false||(int)$mbps<=0)return'Not reported';
    $speed=(int)$mbps;
    if($speed<1000)return$speed.' Mbps';
    $precision=$speed%1000===0?0:1;$formatted=number_format($speed/1000,$precision,'.','');
    if($precision>0)$formatted=rtrim(rtrim($formatted,'0'),'.');
    return$formatted.' Gbps';
}

/** Render only the latest saved per-interface state for one exact saved device. */
function render_snmp_client_interfaces(
    ?array$snapshot,bool$schemaReady,bool$runtimeOn,bool$retired,int$clientId=0,int$deviceId=0
):void
{
    $interfaces=is_array($snapshot['interfaces']??null)?$snapshot['interfaces']:[];
    $historyReady=($snapshot['history_schema_available']??false)===true;
    $panelId='network-interface-history-'.$deviceId;
    ?>
    <details class="network-interface-details">
      <summary><span>Interface details</span><small><?= !$schemaReady?'Unavailable':($runtimeOn&&!$retired?'Latest saved snapshot':'Collection off') ?></small></summary>
      <div class="network-interface-body">
      <?php if(!$schemaReady):?>
        <div class="alert">Interface information is unavailable. The protected interface database update is not installed.</div>
      <?php elseif($snapshot===null):?>
        <div class="mp-empty">No interface snapshot has been saved for this device.<?= $runtimeOn&&!$retired?' Waiting for the first interface check.':' Interface collection is off.' ?></div>
      <?php else:
        $runStatus=(string)($snapshot['run_status']??'');
        $observedAt=$runStatus==='completed'?trim((string)($snapshot['observed_at']??'')):'';
        $attemptAt=$runStatus!=='completed'?trim((string)($snapshot['finished_at']??'')):'';?>
        <?php if($retired):?><p class="muted small">This device is retired. The latest retained interface state is read-only history.</p>
        <?php elseif(!$runtimeOn):?><p class="muted small">Interface collection is off. These are the latest saved values, not live traffic.</p><?php endif;?>
        <?php if($runStatus==='running'):?><div class="alert">The latest interface check is in progress. Retained per-interface values may be older.</div>
        <?php elseif(in_array($runStatus,['failed','cancelled'],true)):?><div class="alert">The latest interface check did not complete. Retained per-interface values may be older.</div><?php endif;?>
        <?php if($observedAt!==''):?><p class="muted small">Snapshot observed <time datetime="<?= e($observedAt) ?>Z"><?= e(time_ago($observedAt)) ?></time>.</p><?php endif;?>
        <?php if($attemptAt!==''):?><p class="muted small">Latest interface attempt finished <time datetime="<?= e($attemptAt) ?>Z"><?= e(time_ago($attemptAt)) ?></time>.</p><?php endif;?>
        <?php if($interfaces):?>
          <table class="grid network-responsive-table network-interface-table"><thead><tr><th>Interface</th><th>Link state</th><th>Link speed</th><th>Inbound rate</th><th>Outbound rate</th><th>Traffic state</th><th>Error rate</th><th>Discard rate</th><th>Counter state</th><th>Last sampled</th><th>History</th></tr></thead><tbody>
          <?php foreach($interfaces as$interface):$link=snmp_client_interface_link_state($interface);$rate=snmp_client_interface_rate_state($interface);$reliability=snmp_client_interface_reliability_state($interface);$detail=snmp_client_interface_detail($interface);$sampled=trim((string)($interface['counter_observed_at']??$interface['last_seen_at']??$interface['updated_at']??''));$interfaceName=snmp_client_interface_name($interface);?>
            <tr>
              <td data-label="Interface"><strong><?= e($interfaceName) ?></strong><?php if($detail!==''):?><br><span class="muted small"><?= e($detail) ?></span><?php endif;?><br><span class="muted small">Index <?= max(0,(int)($interface['if_index']??0)) ?></span></td>
              <td data-label="Link state" class="<?= e($link['class']) ?>"><?= e($link['label']) ?></td>
              <td data-label="Link speed"><?= e(snmp_client_interface_speed_label($interface['high_speed_mbps']??null)) ?></td>
              <td data-label="Inbound rate"><?= e(snmp_client_interface_rate_label($interface['in_bps']??null,$interface)) ?></td>
              <td data-label="Outbound rate"><?= e(snmp_client_interface_rate_label($interface['out_bps']??null,$interface)) ?></td>
              <td data-label="Traffic state" class="<?= e($rate['class']) ?>"><?= e($rate['label']) ?></td>
              <td data-label="Error rate"><span class="network-interface-direction">In <?= e(snmp_client_interface_event_rate_label($interface['in_errors_per_sec']??null,$interface)) ?></span><span class="network-interface-direction">Out <?= e(snmp_client_interface_event_rate_label($interface['out_errors_per_sec']??null,$interface)) ?></span></td>
              <td data-label="Discard rate"><span class="network-interface-direction">In <?= e(snmp_client_interface_event_rate_label($interface['in_discards_per_sec']??null,$interface)) ?></span><span class="network-interface-direction">Out <?= e(snmp_client_interface_event_rate_label($interface['out_discards_per_sec']??null,$interface)) ?></span></td>
              <td data-label="Counter state" class="<?= e($reliability['class']) ?>"><?= e($reliability['label']) ?></td>
              <td data-label="Last sampled"><?php if($sampled!==''):?><time datetime="<?= e($sampled) ?>Z"><?= e(time_ago($sampled)) ?></time><?php else:?>Not yet<?php endif;?></td>
              <td data-label="History"><?php if($historyReady&&$clientId>0&&$deviceId>0):?><button type="button" class="btn-sm btn-ghost" data-snmp-interface-history data-client-id="<?= $clientId ?>" data-device-id="<?= $deviceId ?>" data-if-index="<?= max(0,(int)($interface['if_index']??0)) ?>" data-interface-name="<?= e($interfaceName) ?>" data-panel-id="<?= e($panelId) ?>">View</button><?php else:?><span class="muted small">Unavailable</span><?php endif;?></td>
            </tr>
          <?php endforeach;?></tbody></table>
          <?php if($historyReady&&$clientId>0&&$deviceId>0):?>
            <section id="<?= e($panelId) ?>" class="network-interface-history-panel" hidden aria-live="polite">
              <div class="network-interface-history-head"><div><strong data-history-title>Interface history</strong><span class="muted small">Exact saved interface only. Ports are never combined.</span></div><div class="network-interface-history-ranges" aria-label="History range"><?php foreach(['6h','24h','7d','30d','90d']as$range):?><button type="button" class="btn-sm btn-ghost" data-history-range="<?= $range ?>"><?= $range ?></button><?php endforeach;?></div></div>
              <p class="muted small" data-history-status>Select an interface to load its saved history.</p>
              <div class="network-interface-chart-grid">
                <figure><figcaption>Traffic rate</figcaption><svg data-history-chart="traffic" role="img" aria-label="Inbound and outbound traffic rate history"></svg><div class="network-interface-chart-legend"><span class="is-in">Inbound</span><span class="is-out">Outbound</span></div></figure>
                <figure><figcaption>Error and discard rate</figcaption><svg data-history-chart="reliability" role="img" aria-label="Inbound and outbound error and discard rate history"></svg><div class="network-interface-chart-legend"><span class="is-in-errors">Inbound errors</span><span class="is-out-errors">Outbound errors</span><span class="is-in-discards">Inbound discards</span><span class="is-out-discards">Outbound discards</span></div></figure>
              </div>
            </section>
          <?php else:?><div class="alert">Per-interface history is unavailable until the protected history database update is installed.</div><?php endif;?>
        <?php else:?><div class="mp-empty">No retained per-interface values are available.</div><?php endif;?>
      <?php endif;?>
      </div>
    </details>
    <?php
}

function snmp_client_network_rule_kind_label(string$kind):string
{
    return match($kind){
        'link_down'=>'Link down',
        'utilization'=>'Utilization',
        'error_rate'=>'Error rate',
        'discard_rate'=>'Discard rate',
        default=>'Unknown rule',
    };
}

function snmp_client_network_rule_direction_label(string$direction):string
{
    return match($direction){'in'=>'Inbound','out'=>'Outbound','any'=>'Either direction',default=>'Unknown'};
}

function snmp_client_network_rule_threshold_label(array$policy):string
{
    $kind=(string)($policy['rule_kind']??'');
    if($kind==='link_down')return'Admin up / operational down';
    $trigger=trim((string)($policy['threshold_value']??''));
    $clear=trim((string)($policy['clear_threshold_value']??''));
    $unit=$kind==='utilization'?'%':' packets/s';
    return snmp_client_network_rule_direction_label((string)($policy['direction']??''))
        .' · trigger ≥ '.($trigger!==''?$trigger:'?').$unit
        .' · clear ≤ '.($clear!==''?$clear:'?').$unit;
}

/** Administrator-only authoring and current-state view for exact saved interfaces. */
function render_snmp_client_network_rules(
    array$snapshot,bool$schemaReady,bool$runtimeOn,array$devices,array$interfaceSnapshots,string$csrf
):void {
    $policies=is_array($snapshot['policies']??null)?$snapshot['policies']:[];
    $targets=[];
    foreach($devices as$device){
        $deviceId=(int)($device['id']??0);
        if($deviceId<=0||(string)($device['device_status']??'')==='retired')continue;
        $deviceSnapshot=is_array($interfaceSnapshots[$deviceId]??null)?$interfaceSnapshots[$deviceId]:[];
        $snapshotRunId=(int)($deviceSnapshot['run_id']??0);
        if($snapshotRunId<=0||(string)($deviceSnapshot['run_status']??'')!=='completed')continue;
        $interfaces=is_array($deviceSnapshot['interfaces']??null)?$deviceSnapshot['interfaces']:[];
        foreach($interfaces as$interface){
            $ifIndex=(int)($interface['if_index']??0);
            if($ifIndex<=0||(int)($interface['is_present']??0)!==1
                ||(int)($interface['last_interface_run_id']??0)!==$snapshotRunId)continue;
            $targets[]=['value'=>$deviceId.':'.$ifIndex,
                'label'=>snmp_client_device_name($device).' — '.snmp_client_interface_name($interface)
                    .' (index '.$ifIndex.')'];
        }
    }
    ?>
    <section class="card network-rule-card" aria-labelledby="network-rule-title">
      <div class="card-head"><div><h3 id="network-rule-title">Interface alert rules</h3><p class="muted small">Exact saved-interface policies only. Rules evaluate only when that device later produces a complete interface snapshot; saving a policy never schedules collection. Unknown, learning, reset, missing, or invalid evidence never opens or clears an incident.</p></div></div>
      <?php if(!$schemaReady):?>
        <div class="alert">Interface alert rules are unavailable until the protected rule database update is installed.</div>
      <?php else:?>
        <?php if(!$runtimeOn):?><div class="mp-panel is-info"><div class="mp-panel-title">Rule evaluation is off</div><p>Policies may be prepared here, but the independent global rule gate and alert engine must both be enabled before a new incident can open.</p></div><?php endif;?>
        <?php if($policies):?>
          <table class="grid network-responsive-table"><thead><tr><th>Interface</th><th>Rule</th><th>Thresholds</th><th>Sustain / clear</th><th>Evidence state</th><th>Policy</th><th>Incident</th></tr></thead><tbody>
          <?php foreach($policies as$policy):
            $interface=trim((string)($policy['if_name']??''));if($interface==='')$interface=trim((string)($policy['if_alias']??''));
            if($interface==='')$interface='ifIndex '.(int)($policy['if_index']??0);
            $state=(string)($policy['condition_state']??'unknown');
            $stateClass=$state==='breach'?'network-status-bad':($state==='clear'?'network-status-ok':($state==='hold'?'network-status-warn':'network-status-muted'));
          ?>
            <tr>
              <td data-label="Interface"><strong><?= e($interface) ?></strong><br><span class="muted small">Device <?= (int)$policy['device_id'] ?> · index <?= (int)$policy['if_index'] ?></span></td>
              <td data-label="Rule"><strong><?= e(snmp_client_network_rule_kind_label((string)$policy['rule_kind'])) ?></strong><br><span class="muted small"><?= e(ucfirst((string)$policy['severity'])) ?></span></td>
              <td data-label="Thresholds"><?= e(snmp_client_network_rule_threshold_label($policy)) ?></td>
              <td data-label="Sustain / clear"><?= (int)$policy['sustain_count'] ?> / <?= (int)$policy['clear_count'] ?> complete samples</td>
              <td data-label="Evidence state" class="<?= e($stateClass) ?>"><?= e(ucfirst($state)) ?><?php if($policy['observed_value']!==null):?><br><span class="muted small"><?= e((string)$policy['observed_value']) ?></span><?php endif;?></td>
              <td data-label="Policy"><?= (int)$policy['is_enabled']===1?'Enabled':'Disabled' ?><br><span class="muted small"><?= (int)$policy['notifications_enabled']===1?'Notifications on':'Notifications off' ?></span></td>
              <td data-label="Incident"><?php if(!empty($policy['active_alert_id'])):?><a href="alerts.php"><?= e(strtoupper((string)$policy['active_alert_status'])) ?></a><?php else:?>None active<?php endif;?></td>
            </tr>
          <?php endforeach;?></tbody></table>
        <?php else:?><div class="mp-empty">No interface alert policies have been saved for this client.</div><?php endif;?>

        <?php if($targets&&$csrf!==''):?>
          <form method="post" class="form-grid network-rule-form">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_network_rule">
            <label class="span-2">Saved interface<select name="interface_target" required><option value="">Choose one interface</option><?php foreach($targets as$target):?><option value="<?= e($target['value']) ?>"><?= e($target['label']) ?></option><?php endforeach;?></select></label>
            <label>Rule<select name="rule_kind" required><option value="link_down">Link down</option><option value="utilization">Utilization</option><option value="error_rate">Error rate</option><option value="discard_rate">Discard rate</option></select></label>
            <label>Direction<select name="direction" required><option value="any">Either direction</option><option value="in">Inbound</option><option value="out">Outbound</option></select></label>
            <label>Severity<select name="severity" required><option value="warning">Warning</option><option value="critical">Critical</option></select></label>
            <label>Trigger threshold<input name="threshold_value" inputmode="decimal" placeholder="Blank for link down"></label>
            <label>Clear threshold<input name="clear_threshold_value" inputmode="decimal" placeholder="Lower than trigger"></label>
            <label>Sustain samples<input type="number" name="sustain_count" min="1" max="12" value="3" required></label>
            <label>Clear samples<input type="number" name="clear_count" min="1" max="12" value="2" required></label>
            <label class="check"><input type="checkbox" name="is_enabled" value="1"> Enable this exact policy</label>
            <label class="check"><input type="checkbox" name="notifications_enabled" value="1"> Queue email/webhook notifications</label>
            <div class="span-2"><button type="submit" class="btn-primary">Save or update exact rule</button><p class="muted small">Saving the same interface, rule, and direction updates that policy. Link-down requires “Either direction” and blank thresholds. Numeric rules require a clear threshold below the trigger.</p></div>
          </form>
        <?php else:?><div class="alert">A current saved interface snapshot is required before a policy can be authored.</div><?php endif;?>
      <?php endif;?>
    </section>
    <?php
}

function snmp_client_lldp_identifier_label(int$subtype,string$hex):string
{
    $hex=strtolower(trim($hex));
    if($hex==='')return'Not reported';
    if(($subtype===3||$subtype===4)&&strlen($hex)===12&&ctype_xdigit($hex))
        return strtoupper(implode(':',str_split($hex,2)));
    if(function_exists('snmp_lldp_identifier_text')){
        $text=snmp_lldp_identifier_text($hex);
        if($text!==null)return$text;
    }
    return strtoupper($hex);
}

function snmp_client_lldp_remote_name(array$neighbor):string
{
    $name=trim((string)($neighbor['remote_system_name']??''));
    return$name!==''?$name:snmp_client_lldp_identifier_label(
        (int)($neighbor['remote_chassis_id_subtype']??0),(string)($neighbor['remote_chassis_id_hex']??'')
    );
}

function snmp_client_lldp_local_port(array$neighbor):string
{
    $desc=trim((string)($neighbor['local_port_desc']??''));
    if($desc!=='')return$desc;
    $label=snmp_client_lldp_identifier_label(
        (int)($neighbor['local_port_id_subtype']??0),(string)($neighbor['local_port_id_hex']??'')
    );
    return$label!=='Not reported'?$label:'LLDP port '.max(0,(int)($neighbor['local_port_num']??0));
}

function snmp_client_lldp_remote_port(array$neighbor):string
{
    $desc=trim((string)($neighbor['remote_port_desc']??''));
    return$desc!==''?$desc:snmp_client_lldp_identifier_label(
        (int)($neighbor['remote_port_id_subtype']??0),(string)($neighbor['remote_port_id_hex']??'')
    );
}

/** Render the latest complete LLDP neighbor snapshot for one exact saved device. */
function render_snmp_client_lldp_neighbors(
    ?array$snapshot,bool$schemaReady,bool$runtimeOn,bool$retired,array$deviceNames
):void {
    $neighbors=is_array($snapshot['neighbors']??null)?$snapshot['neighbors']:[];
    ?>
    <details class="network-lldp-details">
      <summary><span>LLDP neighbors</span><small><?= !$schemaReady?'Unavailable':($runtimeOn&&!$retired?'Latest saved snapshot':'Collection off') ?></small></summary>
      <div class="network-lldp-body">
      <?php if(!$schemaReady):?>
        <div class="alert">LLDP topology is unavailable. The protected topology database update is not installed.</div>
      <?php elseif($snapshot===null):?>
        <div class="mp-empty">No LLDP snapshot has been saved for this device.<?= $runtimeOn&&!$retired?' Waiting for the first topology check.':' LLDP collection is off.' ?></div>
      <?php else:
        $runStatus=(string)($snapshot['run_status']??'');
        $observedAt=$runStatus==='completed'?trim((string)($snapshot['observed_at']??'')):'';
        $attemptAt=$runStatus!=='completed'?trim((string)($snapshot['finished_at']??'')):'';
        $presentCount=max(0,(int)($snapshot['neighbor_count']??0));?>
        <?php if($retired):?><p class="muted small">This device is retired. The latest retained LLDP snapshot is read-only history.</p>
        <?php elseif(!$runtimeOn):?><p class="muted small">LLDP collection is off. These are the latest saved neighbors, not a live topology scan.</p><?php endif;?>
        <?php if($runStatus==='running'):?><div class="alert">The latest LLDP check is in progress. Retained neighbor values may be older.</div>
        <?php elseif(in_array($runStatus,['failed','cancelled'],true)):?><div class="alert">The latest LLDP check did not complete. Retained neighbor values may be older.</div><?php endif;?>
        <?php if($observedAt!==''):?><p class="muted small">Snapshot observed <time datetime="<?= e($observedAt) ?>Z"><?= e(time_ago($observedAt)) ?></time> · <?= $presentCount ?> currently advertised <?= $presentCount===1?'neighbor':'neighbors' ?>.</p><?php endif;?>
        <?php if($attemptAt!==''):?><p class="muted small">Latest LLDP attempt finished <time datetime="<?= e($attemptAt) ?>Z"><?= e(time_ago($attemptAt)) ?></time>.</p><?php endif;?>
        <?php if($neighbors):?>
          <table class="grid network-responsive-table network-lldp-table"><thead><tr><th>Local port</th><th>Remote system</th><th>Remote port</th><th>Saved-device match</th><th>Snapshot state</th><th>Last seen</th></tr></thead><tbody>
          <?php foreach($neighbors as$neighbor):$resolved=(int)($neighbor['resolved_device_id']??0);$present=(int)($neighbor['is_present']??0)===1;$lastSeen=trim((string)($neighbor['last_seen_at']??''));?>
            <tr>
              <td data-label="Local port"><strong><?= e(snmp_client_lldp_local_port($neighbor)) ?></strong><?php if(($neighbor['resolved_if_index']??null)!==null):?><br><span class="muted small">Interface index <?= (int)$neighbor['resolved_if_index'] ?></span><?php endif;?></td>
              <td data-label="Remote system"><strong><?= e(snmp_client_lldp_remote_name($neighbor)) ?></strong></td>
              <td data-label="Remote port"><?= e(snmp_client_lldp_remote_port($neighbor)) ?></td>
              <td data-label="Saved-device match"><?php if($resolved>0&&isset($deviceNames[$resolved])):?><a href="#network-device-<?= $resolved ?>"><?= e((string)$deviceNames[$resolved]) ?></a><?php else:?>Unresolved<?php endif;?></td>
              <td data-label="Snapshot state" class="<?= $present?'network-status-ok':'network-status-muted' ?>"><?= $present?'Present':'Missing' ?></td>
              <td data-label="Last seen"><?php if($lastSeen!==''):?><time datetime="<?= e($lastSeen) ?>Z"><?= e(time_ago($lastSeen)) ?></time><?php else:?>Not yet<?php endif;?></td>
            </tr>
          <?php endforeach;?></tbody></table>
        <?php elseif($runStatus==='completed'):?><div class="mp-empty">This complete snapshot contains no LLDP neighbors.</div>
        <?php else:?><div class="mp-empty">No retained LLDP neighbors are available.</div><?php endif;?>
      <?php endif;?>
      </div>
    </details>
    <?php
}

/** @param array<int,array<string,mixed>> $snapshots @param array<int,string> $deviceNames */
function render_snmp_client_lldp_adjacency(array$snapshots,array$deviceNames,bool$schemaReady):void
{
    if(!$schemaReady)return;
    $links=[];
    foreach($snapshots as$deviceId=>$snapshot){
        foreach(is_array($snapshot['neighbors']??null)?$snapshot['neighbors']:[]as$neighbor){
            $remoteId=(int)($neighbor['resolved_device_id']??0);
            if((int)($neighbor['is_present']??0)!==1||$remoteId<=0||$remoteId===(int)$deviceId)continue;
            $low=min((int)$deviceId,$remoteId);$high=max((int)$deviceId,$remoteId);$key=$low.':'.$high;
            $links[$key]=[$low,$high];
        }
    }
    if(!$links)return;
    ksort($links,SORT_NATURAL);?>
    <section class="card network-lldp-adjacency" aria-labelledby="network-lldp-adjacency-title">
      <div class="card-head"><div><h3 id="network-lldp-adjacency-title">Resolved LLDP links</h3><p class="muted small">Only exact, unique chassis identities within this client are linked. Ambiguous or unknown neighbors remain unresolved.</p></div></div>
      <ul><?php foreach($links as[$left,$right]):?><li><a href="#network-device-<?= $left ?>"><?= e($deviceNames[$left]??('Device '.$left)) ?></a><span aria-hidden="true">↔</span><a href="#network-device-<?= $right ?>"><?= e($deviceNames[$right]??('Device '.$right)) ?></a></li><?php endforeach;?></ul>
    </section>
    <?php
}

/** @param array<string,mixed> $device */
function render_snmp_client_device(
    array$device,?array$healthState,bool$pollingOn,bool$profileOn,
    bool$alertSchemaReady=true,bool$alertRuntimeOn=false,?array$alertState=null,string$csrf='',
    bool$interfaceSchemaReady=false,bool$interfaceRuntimeOn=false,?array$interfaceSnapshot=null,
    bool$lldpSchemaReady=false,bool$lldpRuntimeOn=false,?array$lldpSnapshot=null,array$deviceNames=[],int$clientId=0
):void
{
    $monitoring=snmp_client_device_monitoring_label($device,$pollingOn,$profileOn,$healthState);
    $alerting=snmp_client_network_alert_label($alertSchemaReady,$alertRuntimeOn,$alertState);
    $ip=trim((string)($device['ip_address']??''));
    $deviceId=(int)($device['id']??0);
    ?>
    <article class="network-device-row" id="network-device-<?= $deviceId ?>">
      <div class="network-device-main">
        <span class="network-device-dot<?= $monitoring['online']?' is-online':($monitoring['class']==='network-status-bad'?' is-offline':'') ?>" aria-hidden="true"></span>
        <div><strong><?= e(snmp_client_device_name($device)) ?></strong><span><?= e(snmp_client_device_description($device)) ?></span></div>
      </div>
      <dl class="network-device-facts">
        <div><dt>IP address</dt><dd><?= e($ip!==''?$ip:'Not reported') ?></dd></div>
        <div><dt>Site</dt><dd><?= e((string)($device['site_name']??'All client sites')) ?></dd></div>
        <div><dt>Monitoring</dt><dd class="<?= e($monitoring['class']) ?>"><?= e($monitoring['label']) ?></dd></div>
        <div><dt>Availability alert</dt><dd class="<?= e($alerting['class']) ?>"><?php if(!empty($alertState['alert_id'])):?><a href="alerts.php"><?= e($alerting['label']) ?></a><?php else:?><?= e($alerting['label']) ?><?php endif;?></dd></div>
        <div><dt>Last monitoring check</dt><dd><?php if(!empty($healthState['last_attempt_at'])):?><time datetime="<?= e((string)$healthState['last_attempt_at']) ?>Z"><?= e(time_ago((string)$healthState['last_attempt_at'])) ?></time><?php else:?>Not yet<?php endif;?></dd></div>
        <div><dt>Last found by scan</dt><dd><?php if(!empty($device['last_seen_at'])):?><time datetime="<?= e((string)$device['last_seen_at']) ?>Z"><?= e(time_ago((string)$device['last_seen_at'])) ?></time><?php else:?>Not yet<?php endif;?></dd></div>
        <div><dt>Last known uptime</dt><dd><?= e(snmp_client_uptime_label($healthState['sys_uptime_ticks']??null)) ?></dd></div>
        <div><dt>Last response time</dt><dd><?= isset($healthState['response_ms'])&&$healthState['response_ms']!==null?e((string)(int)$healthState['response_ms']).' ms':'Not reported' ?></dd></div>
      </dl>
      <?php render_snmp_client_interfaces($interfaceSnapshot,$interfaceSchemaReady,$interfaceRuntimeOn,($device['device_status']??'')==='retired',$clientId,$deviceId);?>
      <?php render_snmp_client_lldp_neighbors($lldpSnapshot,$lldpSchemaReady,$lldpRuntimeOn,($device['device_status']??'')==='retired',$deviceNames);?>
      <?php if(($device['device_status']??'')!=='retired'&&$csrf!==''):?>
        <form method="post" class="network-device-actions" onsubmit="return confirm('Retire this saved network device? Future monitoring and alerts stay off, and history is retained.');">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="retire_device">
          <input type="hidden" name="device_id" value="<?= $deviceId ?>">
          <button type="submit" class="btn-sm btn-danger">Retire saved device</button>
        </form>
      <?php endif;?>
    </article>
    <?php
}

/**
 * @param array<string,mixed> $client
 * @param array<string,mixed> $data
 * @param array{0:string,1:string}|null $flash
 */
function render_snmp_client_page(array$client,int$clientId,array$data,string$csrf,bool$schemaReady,?array$flash,bool$healthSchemaReady=true):void
{
    $credentials=is_array($data['credentials']??null)?$data['credentials']:[];
    $profiles=is_array($data['profiles']??null)?$data['profiles']:[];
    $sites=is_array($data['sites']??null)?$data['sites']:[];
    $agents=is_array($data['agents']??null)?array_values(array_filter($data['agents'],'snmp_polling_agent_supported')):[];
    $tests=is_array($data['tests']??null)?$data['tests']:[];
    $receipts=is_array($data['receipts']??null)?$data['receipts']:[];
    $devices=is_array($data['devices']??null)?$data['devices']:[];
    $healthStates=is_array($data['health_states']??null)?$data['health_states']:[];
    $networkAlertStates=is_array($data['network_alert_states']??null)?$data['network_alert_states']:[];
    $networkAlertSchemaReady=($data['network_alert_schema_ready']??false)===true;
    $networkAlertRuntimeOn=($data['network_alert_runtime_on']??false)===true;
    $interfaceSnapshot=is_array($data['interface_snapshot']??null)?$data['interface_snapshot']:['schema_available'=>false,'devices'=>[]];
    $interfaceSchemaReady=($interfaceSnapshot['schema_available']??false)===true;
    $interfaceDeviceSnapshots=is_array($interfaceSnapshot['devices']??null)?$interfaceSnapshot['devices']:[];
    $interfaceRuntimeDeviceIds=is_array($data['interface_runtime_device_ids']??null)
        ?array_fill_keys(array_map('intval',$data['interface_runtime_device_ids']),true):[];
    $networkRuleSnapshot=is_array($data['network_rule_snapshot']??null)
        ?$data['network_rule_snapshot']:['schema_available'=>false,'policies'=>[]];
    $networkRuleSchemaReady=($networkRuleSnapshot['schema_available']??false)===true;
    $networkRuleRuntimeOn=($data['network_rule_runtime_on']??false)===true;
    $lldpSnapshot=is_array($data['lldp_snapshot']??null)?$data['lldp_snapshot']:['schema_available'=>false,'devices'=>[]];
    $lldpSchemaReady=($lldpSnapshot['schema_available']??false)===true;
    $lldpDeviceSnapshots=is_array($lldpSnapshot['devices']??null)?$lldpSnapshot['devices']:[];
    $lldpRuntimeDeviceIds=is_array($data['lldp_runtime_device_ids']??null)
        ?array_fill_keys(array_map('intval',$data['lldp_runtime_device_ids']),true):[];
    $deviceNames=[];foreach($devices as$device)$deviceNames[(int)($device['id']??0)]=snmp_client_device_name($device);
    $monitoringReady=($data['monitoring_ready']??false)===true;
    $activeProfiles=[];foreach($profiles as$p)if(snmp_client_profile_monitoring_on($monitoringReady,$p))$activeProfiles[(int)$p['id']]=true;
    $activeChecks=count($activeProfiles);
    $readyLogins=count(array_filter($credentials,static fn(array$c):bool=>(int)($c['is_active']??0)===1));
    $hasActiveTest=false;foreach($tests as$t)if(in_array((string)($t['request_status']??''),['queued','running'],true))$hasActiveTest=true;
    ?>
    <div class="page-head network-page-head">
      <div><h2>Network monitoring</h2><p class="page-sub"><?= e((string)($client['name']??'')) ?> · Secure, read-only checks for routers, switches, and access points.</p></div>
      <div><a class="btn-primary" href="unifi_network.php?id=<?= $clientId ?>">UniFi Network</a>
      <a class="btn-ghost" href="client.php?id=<?= $clientId ?>">Back to client</a></div>
    </div>

    <?php if($flash):?><div class="alert<?= $flash[0]==='ok'?' alert-ok':'' ?>" role="status"><?= e((string)$flash[1]) ?></div><?php endif;?>

    <div class="network-summary" aria-label="Network monitoring summary">
      <div><strong><?= count($devices) ?></strong><span><?= count($devices)===1?'network device saved':'network devices saved' ?></span></div>
      <div><strong><?= $readyLogins ?></strong><span><?= $readyLogins===1?'saved login ready':'saved logins ready' ?></span></div>
      <div><strong><?= $activeChecks>0?'On':'Off' ?></strong><span><?= $activeChecks>0?e($activeChecks===1?'1 ongoing check':$activeChecks.' ongoing checks'):'ongoing monitoring' ?></span></div>
    </div>

    <section class="card network-devices-card" aria-labelledby="network-devices-title">
      <div class="card-head"><div><h3 id="network-devices-title">Saved network devices</h3><p class="muted small">A saved device is not automatically monitored. “Last found by scan” and “Last monitoring check” are separate. Availability alerts are independently default-off and require an approved exact-device policy.</p></div></div>
      <?php if(!$healthSchemaReady):?><div class="alert">Monitoring history is not ready yet. An administrator must finish the protected database update first.</div><?php endif;?>
      <?php if($devices):?>
        <div class="network-device-list"><?php foreach($devices as$device){$profileId=(int)($device['discovery_profile_id']??0);$deviceId=(int)($device['id']??0);render_snmp_client_device($device,$healthStates[$deviceId]??null,$monitoringReady,isset($activeProfiles[$profileId]),$networkAlertSchemaReady,$networkAlertRuntimeOn,$networkAlertStates[$deviceId]??null,$csrf,$interfaceSchemaReady,isset($interfaceRuntimeDeviceIds[$deviceId]),$interfaceDeviceSnapshots[$deviceId]??null,$lldpSchemaReady,isset($lldpRuntimeDeviceIds[$deviceId]),$lldpDeviceSnapshots[$deviceId]??null,$deviceNames,$clientId);}?></div>
      <?php else:?>
        <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true">&#128268;</span>No network devices have been saved yet.<br><span class="small">A successful connection test confirms the login. A separately approved network scan saves the device here.</span></div>
      <?php endif;?>
    </section>
    <?php render_snmp_client_network_rules(
        $networkRuleSnapshot,$networkRuleSchemaReady,$networkRuleRuntimeOn,
        $devices,$interfaceDeviceSnapshots,$csrf
    );?>
    <?php render_snmp_client_lldp_adjacency($lldpDeviceSnapshots,$deviceNames,$lldpSchemaReady);?>

    <section class="card network-how" aria-labelledby="network-how-title">
      <div class="card-head"><div><h3 id="network-how-title">How setup works</h3><p class="muted small">Saving setup information does not start ongoing monitoring.</p></div></div>
      <ol class="network-steps">
        <li><span>1</span><div><strong>Save the SNMP login</strong><p>Enter the username and password configured on the network device.</p></div></li>
        <li><span>2</span><div><strong>Add the device or network</strong><p>Choose which client site and computer will run the check.</p></div></li>
        <li><span>3</span><div><strong>Test the connection</strong><p>Milepost checks one device and reports only whether it connected.</p></div></li>
        <li><span>4</span><div><strong>Turn on ongoing checks</strong><p>An administrator enables the approved devices after setup and testing are complete.</p></div></li>
      </ol>
      <p class="network-safety-note"><strong>Important:</strong> This is not an SSH login or a vendor cloud account. Only SNMPv3 is supported on this page.</p>
    </section>

    <?php if(!$schemaReady):?>
      <div class="alert">Network setup is not available yet. An administrator must finish the protected database update first.</div>
    <?php else:?>
    <section class="card" aria-labelledby="saved-logins-title">
      <div class="card-head"><div><h3 id="saved-logins-title">Saved SNMP logins</h3><p class="muted small">Passwords are encrypted when saved and are never displayed again.</p></div></div>
      <?php if($credentials):?><table class="grid network-logins network-responsive-table"><thead><tr><th>Login name</th><th>SNMP username</th><th>Security</th><th>Ready to test</th><th>Last connection</th><th>Actions</th></tr></thead><tbody>
      <?php foreach($credentials as$c):$active=(int)$c['is_active']===1;?>
        <tr><td data-label="Login name"><strong><?= e((string)$c['label']) ?></strong></td><td data-label="SNMP username"><?= e((string)$c['username']) ?></td><td data-label="Security">SNMPv3 · <?= e(strtoupper((string)$c['auth_protocol'])) ?><?= (string)$c['privacy_protocol']!=='none'?' · '.e(strtoupper((string)$c['privacy_protocol'])):'' ?></td>
          <td data-label="Ready to test"><?= $active?'<span class="pill pill-on"><b>Ready</b></span>':'<span class="pill pill-off">Unavailable</span>' ?></td>
          <td data-label="Last connection"><?= e(snmp_client_secret_result_label((string)$c['last_test_code'])) ?><?php if($c['last_tested_at']):?><br><span class="muted small"><?= e(time_ago((string)$c['last_tested_at'])) ?></span><?php endif;?></td>
          <td data-label="Actions"><?php if($active):?><div class="row-actions">
            <details class="network-inline-details"><summary class="btn-sm btn-ghost">Change password</summary><form method="post" autocomplete="off" class="stack-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="rotate_credential"><input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>">
              <label>New SNMP password<input type="password" name="password" minlength="8" maxlength="255" required autocomplete="new-password"></label>
              <label>Confirm new password<input type="password" name="password_confirm" minlength="8" maxlength="255" required autocomplete="new-password"></label><button class="btn-primary">Save new password</button>
            </form></details>
            <form method="post" data-confirm="Make this saved SNMP login unavailable? Existing setup records will remain, but they cannot be tested.">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="disable_credential"><input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>"><button class="btn-sm btn-ghost">Disable</button>
            </form></div><?php endif;?></td></tr>
      <?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No SNMP login has been saved for this client.</div><?php endif;?>
    </section>

    <details class="card network-config-card" id="add-snmp-login">
      <summary><span>Add an SNMP login</span><small>Save the username and password configured on the network device.</small></summary>
      <div class="network-config-body">
        <form method="post" autocomplete="off" class="network-form-grid">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="create_credential">
          <label>Name this login<input name="label" maxlength="64" required placeholder="Main office network"></label>
          <label>SNMP username<input name="username" maxlength="64" required autocomplete="off" placeholder="milepost_ro"></label>
          <label>SNMP password<input type="password" name="password" minlength="8" maxlength="255" required autocomplete="new-password"></label>
          <label>Confirm password<input type="password" name="password_confirm" minlength="8" maxlength="255" required autocomplete="new-password"></label>
          <details class="mp-adv network-advanced"><summary>Security options</summary><div class="network-form-grid">
            <label>Protection<select name="security_level"><option value="auth_priv">Password + encryption (recommended)</option><option value="auth_no_priv">Password only</option></select></label>
            <label>Password method<select name="auth_protocol"><option value="sha256">SHA-256</option><option value="sha1">SHA-1 (for older devices)</option></select></label>
          </div><p class="muted small">Encrypted connections use AES-128. Choose the same password method shown in the device's SNMPv3 settings.</p></details>
          <div class="network-form-action"><button class="btn-primary">Save SNMP login</button></div>
        </form>
        <p class="network-form-help">Use the SNMPv3 login created on the router, switch, or access point. Do not use an SSH password or vendor cloud password.</p>
      </div>
    </details>

    <section class="card" aria-labelledby="targets-title">
      <div class="card-head"><div><h3 id="targets-title">Devices and networks to check</h3><p class="muted small">Each item stays off until monitoring is approved separately.</p></div></div>
      <?php if($profiles):?><div class="network-target-list">
      <?php foreach($profiles as$p):$bound=array_values(array_filter($credentials,static fn($c)=>(int)$c['id']===(int)$p['credential_id']));$scope=json_decode((string)$p['cidrs_json'],true)?:[];$isOn=snmp_client_profile_monitoring_on($monitoringReady,$p);$assigned=trim((string)($p['enabled_agent_names']??''));?>
        <article class="network-target">
          <div class="network-target-head"><div><strong><?= e((string)$p['name']) ?></strong><span><?= e((string)($p['site_name']??'All client sites')) ?></span></div><span class="pill<?= $isOn?' pill-on':' pill-off' ?>"><?= $isOn?'Monitoring enabled':'Not monitoring' ?></span></div>
          <dl class="network-target-facts"><div><dt>Address</dt><dd><?= e(implode(', ',array_map('snmp_client_secret_scope_label',$scope))) ?></dd></div><div><dt>SNMP login</dt><dd><?= e((string)($bound[0]['label']??'Not selected')) ?></dd></div><div><dt>Computers assigned</dt><dd><?= e($assigned!==''?$assigned:(string)($p['agent_hostname']??'Not selected')) ?></dd></div></dl>
          <?php if((int)$p['is_enabled']===0):?><details class="mp-adv"><summary>Change setup or test connection</summary><div class="network-target-actions">
            <form method="post" class="inline-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="bind_profile"><input type="hidden" name="profile_id" value="<?= (int)$p['id'] ?>">
              <label>Saved SNMP login<select name="credential_id" required><?php foreach($credentials as$c)if((int)$c['is_active']===1):?><option value="<?= (int)$c['id'] ?>"<?= (int)$c['id']===(int)$p['credential_id']?' selected':'' ?>><?= e((string)$c['label']) ?></option><?php endif;?></select></label>
              <label>Computer that runs the check<select name="agent_id" required><?php foreach($agents as$a)if($p['site_id']===null||(int)$p['site_id']===(int)($a['site_id']??0)):?><option value="<?= (int)$a['id'] ?>"<?= (int)$a['id']===(int)($p['agent_id']??0)?' selected':'' ?>><?= e((string)($a['display_name']?:$a['hostname'])) ?></option><?php endif;?></select></label><button class="btn-sm btn-ghost">Save setup</button>
            </form>
            <?php if((int)($p['credential_id']??0)>0&&(int)($p['agent_id']??0)>0):?><form method="post" class="inline-form network-test-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="test_credential"><input type="hidden" name="profile_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="credential_id" value="<?= (int)$p['credential_id'] ?>"><input type="hidden" name="agent_id" value="<?= (int)$p['agent_id'] ?>">
              <label>Device IP address<input name="target" required inputmode="decimal" placeholder="192.168.0.51"></label><button class="btn-primary">Test connection</button>
            </form><?php endif;?></div></details><?php endif;?>
        </article>
      <?php endforeach;?></div><?php else:?><div class="mp-empty">No device or private network has been added yet.</div><?php endif;?>
    </section>

    <details class="card network-config-card" id="add-network-target">
      <summary><span>Add a device or private network</span><small>Choose what Milepost may check and which client computer will perform the check.</small></summary>
      <div class="network-config-body"><form method="post" class="network-form-grid">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="create_profile">
        <label>Name<input name="name" maxlength="128" required placeholder="Server closet access point"></label>
        <label>Site<select name="site_id"><option value="">All client sites</option><?php foreach($sites as$s):?><option value="<?= (int)$s['id'] ?>"><?= e((string)$s['name']) ?></option><?php endforeach;?></select></label>
        <label>Device IP or private network<input name="cidrs" required placeholder="192.168.0.51"></label>
        <label>Saved SNMP login<select name="credential_id" required><option value="">Choose a login</option><?php foreach($credentials as$c)if((int)$c['is_active']===1):?><option value="<?= (int)$c['id'] ?>"><?= e((string)$c['label']) ?></option><?php endif;?></select></label>
        <label>Computer that runs the check<select name="agent_id" required><option value="">Choose a computer</option><?php foreach($agents as$a):?><option value="<?= (int)$a['id'] ?>"><?= e((string)($a['display_name']?:$a['hostname'])) ?> (agent <?= e((string)$a['agent_version']) ?>)</option><?php endforeach;?></select></label>
        <div class="network-form-action"><button class="btn-primary">Save device or network</button></div>
      </form><p class="network-form-help">For one device, enter its IP address, such as 192.168.0.51. A technician may enter a private CIDR range when needed.</p></div>
    </details>

    <section class="card" aria-labelledby="connection-history-title"><div class="card-head"><div><h3 id="connection-history-title">Connection test history</h3><p class="muted small">These tests check one device and do not add it to inventory or start monitoring.</p></div></div>
      <?php if($tests):?><table class="grid network-responsive-table"><thead><tr><th>Started</th><th>SNMP login</th><th>Device</th><th>Checked by</th><th>Result</th><th></th></tr></thead><tbody>
      <?php foreach($tests as$t):$requestStatus=(string)$t['request_status'];?><tr><td data-label="Started"><?= e((string)$t['requested_at']) ?> UTC</td><td data-label="SNMP login"><?= e((string)$t['label']) ?></td><td data-label="Device"><?= e(snmp_client_secret_scope_label((string)$t['target_cidr'])) ?></td><td data-label="Checked by"><?= e((string)$t['agent_hostname']) ?></td><td data-label="Result"><?= e(in_array($requestStatus,['queued','running'],true)?($requestStatus==='queued'?'Waiting for computer':'Checking now'):($requestStatus==='completed'?snmp_client_secret_result_label((string)$t['result_code']):'Cancelled')) ?></td><td data-label="Actions"><?php if(in_array($requestStatus,['queued','running'],true)):?><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="cancel_test"><input type="hidden" name="test_id" value="<?= (int)$t['id'] ?>"><button class="btn-sm btn-ghost">Cancel</button></form><?php endif;?></td></tr><?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No connection test has been run yet.</div><?php endif;?>
    </section>

    <details class="card network-history"><summary><span>Security activity</span><small>A password-free record of setup changes and connection tests.</small></summary>
      <div class="network-history-body"><?php if($receipts):?><table class="grid network-responsive-table"><thead><tr><th>When</th><th>What happened</th><th>SNMP login</th><th>Device or network</th><th>Result</th><th>By</th></tr></thead><tbody>
      <?php foreach($receipts as$r):?><tr><td data-label="When"><?= e((string)$r['occurred_at']) ?> UTC</td><td data-label="What happened"><?= e(snmp_client_secret_event_label((string)$r['event_type'])) ?></td><td data-label="SNMP login"><?= e((string)$r['label']) ?></td><td data-label="Device or network"><?= e(trim((string)($r['profile_name']??'').' '.snmp_client_secret_scope_label((string)($r['target_cidr']??'')))) ?></td><td data-label="Result"><?= e((string)$r['outcome_code']==='none'?'—':snmp_client_secret_result_label((string)$r['outcome_code'])) ?></td><td data-label="By"><?= e((string)($r['actor_name']??'System')) ?></td></tr><?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No setup activity has been recorded yet.</div><?php endif;?></div>
    </details>

    <?php if($hasActiveTest):?><script>setTimeout(function(){location.reload();},5000);</script><?php endif;?>
    <script>document.addEventListener('submit',function(e){var f=e.target;if(f&&f.matches&&f.matches('form[data-confirm]')&&!confirm(f.getAttribute('data-confirm')))e.preventDefault();});</script>
    <?php endif;
}
