<?php
/**
 * Administrator notice for a silently refused SNMP health gate.
 *
 * snmp_foundation_settings() fails closed: while ongoing health monitoring is admitted, any extra
 * network_snmp switch without its required admission turns polling off. This must not be
 * silent. This file only reads and explains; it never changes a gate, a config file or a row.
 */
declare(strict_types=1);
require_once __DIR__.'/snmp_health_pilot.php';

/**
 * Shown only to an administrator of the tenant that owns the admission and, on a client-scoped page,
 * only for that client, so one MSP never learns about another MSP's monitoring.
 */
function snmp_monitoring_gate_notice_visible(array$status,array$user,int$tenantId,?int$clientId=null):bool
{
    /* A refused admission file counts as admitted for this purpose: health is off, and saying so is
       the point. Its claimed owner scopes the warning; with no readable owner nothing is shown on a
       page (the controller audit still prints it). */
    $admitted=($status['admitted']??false)===true||($status['admission_unreadable']??false)===true;
    return($user['role']??'')==='admin'&&$admitted&&($status['blocked']??false)===true
        &&$tenantId>0&&($status['tenant_id']??null)===$tenantId
        &&($clientId===null||($status['client_id']??null)===$clientId);
}

/** @return array<string,mixed>|null the status to render, or null when nothing should be shown */
function snmp_monitoring_gate_notice(array$user,int$tenantId,?int$clientId=null,?array$status=null):?array
{
    if(($user['role']??'')!=='admin')return null;
    try{$status??=snmp_health_monitoring_gate_status_current();}catch(Throwable$ignored){return null;}
    return snmp_monitoring_gate_notice_visible($status,$user,$tenantId,$clientId)?$status:null;
}

function snmp_monitoring_gate_state_words(string$state):string
{
    return match($state){'on'=>'is on','off'=>'is off','missing'=>'is missing','present'=>'is still in place',
        'on_without_opt_in'=>'is on, but no admitted device is opted in to it',
        'interfaces_required'=>'requires port listing to be on for the same admitted devices',
        'unreadable'=>'exists but cannot be read or does not pass validation, so every check is off',
        default=>'is not set to off'};
}

function render_snmp_monitoring_gate_notice(?array$status):void
{
    if($status===null)return;
    $targets=(int)($status['targets']??0);
    ?>
    <section class="mp-panel is-bad snmp-monitoring-gate" role="alert" aria-labelledby="snmp-monitoring-gate-title">
      <div class="mp-panel-title" id="snmp-monitoring-gate-title">Network health checks are not running</div>
      <?php if(($status['admission_unreadable']??false)===true):?>
      <div class="mp-panel-sub">Milepost cannot use the approval record for ongoing network monitoring, so it has turned every check off on purpose:</div>
      <?php else:?>
      <div class="mp-panel-sub">Ongoing monitoring is approved for <?= $targets===1?'1 network device':e((string)$targets).' network devices' ?>, but a server setting is blocking every check. Milepost turns checks off on purpose while any of these is set:</div>
      <?php endif;?>
      <ul class="small"><?php foreach(($status['blocking']??[])as$reason):?>
        <li><strong><?= e((string)($reason['label']??'')) ?></strong> <?= e(snmp_monitoring_gate_state_words((string)($reason['state']??''))) ?></li>
      <?php endforeach;?></ul>
      <div class="mp-panel-sub">Checks start again by themselves once the setting is corrected on the Milepost server. The SNMP monitoring controller's audit shows the same list.</div>
    </section>
    <?php
}
