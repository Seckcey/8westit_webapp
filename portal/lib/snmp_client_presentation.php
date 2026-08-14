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

/** @param array<string,mixed> $device */
function render_snmp_client_device(array$device,?array$healthState,bool$pollingOn,bool$profileOn):void
{
    $monitoring=snmp_client_device_monitoring_label($device,$pollingOn,$profileOn,$healthState);
    $ip=trim((string)($device['ip_address']??''));
    ?>
    <article class="network-device-row">
      <div class="network-device-main">
        <span class="network-device-dot<?= $monitoring['online']?' is-online':($monitoring['class']==='network-status-bad'?' is-offline':'') ?>" aria-hidden="true"></span>
        <div><strong><?= e(snmp_client_device_name($device)) ?></strong><span><?= e(snmp_client_device_description($device)) ?></span></div>
      </div>
      <dl class="network-device-facts">
        <div><dt>IP address</dt><dd><?= e($ip!==''?$ip:'Not reported') ?></dd></div>
        <div><dt>Site</dt><dd><?= e((string)($device['site_name']??'All client sites')) ?></dd></div>
        <div><dt>Monitoring</dt><dd class="<?= e($monitoring['class']) ?>"><?= e($monitoring['label']) ?></dd></div>
        <div><dt>Last monitoring check</dt><dd><?php if(!empty($healthState['last_attempt_at'])):?><time datetime="<?= e((string)$healthState['last_attempt_at']) ?>Z"><?= e(time_ago((string)$healthState['last_attempt_at'])) ?></time><?php else:?>Not yet<?php endif;?></dd></div>
        <div><dt>Last found by scan</dt><dd><?php if(!empty($device['last_seen_at'])):?><time datetime="<?= e((string)$device['last_seen_at']) ?>Z"><?= e(time_ago((string)$device['last_seen_at'])) ?></time><?php else:?>Not yet<?php endif;?></dd></div>
        <div><dt>Last known uptime</dt><dd><?= e(snmp_client_uptime_label($healthState['sys_uptime_ticks']??null)) ?></dd></div>
        <div><dt>Last response time</dt><dd><?= isset($healthState['response_ms'])&&$healthState['response_ms']!==null?e((string)(int)$healthState['response_ms']).' ms':'Not reported' ?></dd></div>
      </dl>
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
    $monitoringReady=($data['monitoring_ready']??false)===true;
    $activeProfiles=[];foreach($profiles as$p)if(snmp_client_profile_monitoring_on($monitoringReady,$p))$activeProfiles[(int)$p['id']]=true;
    $activeChecks=count($activeProfiles);
    $readyLogins=count(array_filter($credentials,static fn(array$c):bool=>(int)($c['is_active']??0)===1));
    $hasActiveTest=false;foreach($tests as$t)if(in_array((string)($t['request_status']??''),['queued','running'],true))$hasActiveTest=true;
    ?>
    <div class="page-head network-page-head">
      <div><h2>Network monitoring</h2><p class="page-sub"><?= e((string)($client['name']??'')) ?> · Secure, read-only checks for routers, switches, and access points.</p></div>
      <a class="btn-ghost" href="client.php?id=<?= $clientId ?>">Back to client</a>
    </div>

    <?php if($flash):?><div class="alert<?= $flash[0]==='ok'?' alert-ok':'' ?>" role="status"><?= e((string)$flash[1]) ?></div><?php endif;?>

    <div class="network-summary" aria-label="Network monitoring summary">
      <div><strong><?= count($devices) ?></strong><span><?= count($devices)===1?'network device saved':'network devices saved' ?></span></div>
      <div><strong><?= $readyLogins ?></strong><span><?= $readyLogins===1?'saved login ready':'saved logins ready' ?></span></div>
      <div><strong><?= $activeChecks>0?'On':'Off' ?></strong><span><?= $activeChecks>0?e($activeChecks===1?'1 ongoing check':$activeChecks.' ongoing checks'):'ongoing monitoring' ?></span></div>
    </div>

    <section class="card network-devices-card" aria-labelledby="network-devices-title">
      <div class="card-head"><div><h3 id="network-devices-title">Saved network devices</h3><p class="muted small">A saved device is not automatically monitored. “Last found by scan” and “Last monitoring check” are separate.</p></div></div>
      <?php if(!$healthSchemaReady):?><div class="alert">Monitoring history is not ready yet. An administrator must finish the protected database update first.</div><?php endif;?>
      <?php if($devices):?>
        <div class="network-device-list"><?php foreach($devices as$device){$profileId=(int)($device['discovery_profile_id']??0);$deviceId=(int)($device['id']??0);render_snmp_client_device($device,$healthStates[$deviceId]??null,$monitoringReady,isset($activeProfiles[$profileId]));}?></div>
      <?php else:?>
        <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true">&#128268;</span>No network devices have been saved yet.<br><span class="small">A successful connection test confirms the login. A separately approved network scan saves the device here.</span></div>
      <?php endif;?>
    </section>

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
