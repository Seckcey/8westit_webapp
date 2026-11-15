<?php
/**
 * Administrator-only Device scan page for one client: choose the client's networks to scan (offered
 * from its UniFi, or added by hand), give typed permission for exactly those networks, and see why
 * each one is or is not scanning. Checking the networks saves nothing; only the permission step does.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/network_navigation.php';
require_once __DIR__ . '/../lib/snmp_device_scan.php';
enforce_https();

$rawQuery=array_key_exists('QUERY_STRING',$_SERVER)?(string)$_SERVER['QUERY_STRING']:null;
$clientId=client_dashboard_requested_id($_GET,$rawQuery);
$user=require_admin($clientId===null?null:device_scan_return_path($clientId));

if($clientId===null||($client=client_dashboard_find_client(db(),$clientId))===null){
    http_response_code(404);layout_header('Device scan unavailable',$user,false);
    echo '<div class="page-head"><h2>Device scan unavailable</h2><a class="btn-ghost" href="clients.php">Back to clients</a></div>';
    echo '<div class="mp-panel is-info" role="status"><div class="mp-panel-title">This client is not available.</div></div>';
    layout_footer();exit;
}

$flash=$_SESSION['mp_flash']??null;unset($_SESSION['mp_flash']);
$plan=null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    csrf_check();$action=(string)($_POST['action']??'');
    if($action==='check'){
        /* Step 1 checks the chosen networks and saves nothing, so the result is shown right here. */
        try{$plan=device_scan_plan(db(),tenant_require(),$clientId,$_POST);}
        catch(Throwable$e){$plan=['computer'=>null,'ranges'=>[],'phrase'=>null,'errors'=>['Milepost could not check these networks.']];}
    }else{
        try{
            if($action==='turn_on'){
                $done=device_scan_turn_on(db(),tenant_require(),$clientId,(int)$user['id'],$_POST);
                $networks=count($done['profile_ids']);
                $_SESSION['mp_flash']=['ok',($done['credential_created']?'SNMPv3 login saved. Milepost cannot show its password again. ':'')
                    .'Device scan is on for '.$networks.' network'.($networks===1?'':'s').'. The first scan starts the next time the computer checks in.'];
            }elseif($action==='turn_off'){
                $done=device_scan_turn_off(db(),tenant_require(),$clientId,(int)$user['id']);
                $_SESSION['mp_flash']=['ok',$done['changed']?'Device scan is off. Any scan in progress was stopped.':'Device scan was already off.'];
            }else throw new DomainException('Unknown action.');
        }catch(DomainException$e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
        catch(PDOException$e){
            $_SESSION['mp_flash']=['err',(($e->errorInfo[0]??'')==='23000')
                ?'An SNMPv3 login with that name already exists for this client.'
                :'Milepost could not save this Device scan request.'];
        }catch(Throwable$e){$_SESSION['mp_flash']=['err','Milepost could not save this Device scan request.'];}
        foreach(['password','password_confirm']as$secretField)
            if(isset($_POST[$secretField])&&is_string($_POST[$secretField])&&function_exists('sodium_memzero'))@sodium_memzero($_POST[$secretField]);
        header('Location: '.device_scan_return_path($clientId));exit;
    }
}

$status=device_scan_status(db(),tenant_require(),$clientId);
$unavailable=$status['state']==='unavailable';
$computers=$unavailable?[]:device_scan_computers(db(),tenant_require(),$clientId);
$credentials=$unavailable?[]:device_scan_credentials(db(),tenant_require(),$clientId);
$unifi=$unavailable?['state'=>'none','observed_at'=>null,'message'=>'','networks'=>[]]:device_scan_unifi_choices(db(),tenant_require(),$clientId);
$eligible=array_values(array_filter($computers,static fn(array$c):bool=>$c['eligible']));
$wanted=$plan['computer']['id']??$status['computer_id'];
$chosen=null;foreach($eligible as$c)if($c['id']===$wanted)$chosen=$c;if($chosen===null)$chosen=$eligible[0]??null;
$picked=$plan!==null?array_column($plan['ranges'],'cidr'):array_column($status['ranges'],'cidr');
if($picked===[]&&$plan===null&&$chosen!==null&&$chosen['suggested_range']!==null)$picked=[$chosen['suggested_range']];
$offered=array_column(array_filter($unifi['networks'],static fn(array$n):bool=>$n['usable']),'cidr');
$typed=implode("\n",array_values(array_diff($picked,$offered)));
$csrf=csrf_token();
$when=static fn(?string$at):string=>$at===null||$at===''?'not finished':$at.' UTC';
layout_header('Device scan - '.(string)$client['name'],$user,false);
render_network_navigation($client,'device_scan',true,client_dashboard_lead($user,$client,'network_integrations.php?id='.$clientId));   // the client's row, with Network marked
if(is_array($flash)):?>
<div class="alert<?= ($flash[0]??'')==='ok'?' alert-ok':'' ?>" role="status"><?= e((string)($flash[1]??'')) ?></div>
<?php endif;?>
<section class="card" aria-labelledby="device-scan-status-title">
  <h3 id="device-scan-status-title">Device scan</h3>
  <p class="muted">A device scan finds switches, routers, printers and other network devices on this client's networks, using an SNMPv3 login. One of the client's own computers runs it: one network at a time, each at most once an hour.</p>
  <?php if($unavailable):?>
    <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Device scan is not set up on this server yet.</div></div>
  <?php else:?>
    <dl class="kv">
      <dt>Status</dt><dd><?= e($status['state']==='on'?($status['reasons']===[]?'On':'On, but not scanning everything right now'):($status['state']==='needs_consent'?'Paused: needs permission again':'Off')) ?></dd>
      <?php if($status['computer']!==null):?><dt>Computer</dt><dd><?= e($status['computer']) ?></dd><?php endif;?>
      <dt>Last scan</dt><dd><?= $status['last_scan']===null?'None yet':e($when($status['last_scan']['started_at']).' ('.$status['last_scan']['status'].')') ?></dd>
      <dt>Devices found</dt><dd><?= (int)$status['devices_found'] ?></dd>
    </dl>
    <?php if($status['state']!=='off'&&$status['ranges']!==[]):?>
      <table class="table"><caption class="sr-only">Networks in this device scan</caption>
        <thead><tr><th scope="col">Network</th><th scope="col">Allowed because</th><th scope="col">Last scan</th></tr></thead><tbody>
        <?php foreach($status['ranges']as$net):?>
          <tr><td><?= e($net['cidr']) ?></td><td><?= e($net['rule']===null?'Not scanning':device_scan_rule_words($net['rule'])) ?></td>
            <td><?= $net['last_scan']===null?'None yet':e($when($net['last_scan']['started_at']).' ('.$net['last_scan']['status'].', '.$net['last_scan']['devices_identified'].' devices)') ?></td></tr>
        <?php endforeach;?>
      </tbody></table>
    <?php endif;?>
    <?php if($status['reasons']!==[]):?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Why it is not scanning everything right now</div>
        <ul><?php foreach($status['reasons']as$reason):?><li><?= e($reason) ?></li><?php endforeach;?></ul></div>
    <?php endif;?>
    <?php if($status['state']!=='off'):?>
      <form method="post" data-confirm="Stop the device scan for this client?" data-confirm-body="Every network stops being scanned, and any scan in progress stops now. Devices already found stay saved." data-confirm-ok="Stop device scan" data-confirm-danger>
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="turn_off">
        <button type="submit" class="btn-danger">Stop device scan</button>
      </form>
    <?php endif;?>
  <?php endif;?>
</section>
<?php if(!$unavailable):?>
<section class="card" aria-labelledby="device-scan-setup-title">
  <h3 id="device-scan-setup-title">Networks to scan</h3>
  <?php if($eligible===[]):?>
    <div class="mp-empty">No computer of this client can scan right now. A computer needs to be online, run Windows and the Milepost agent <?= e(MP_SNMP_DISCOVERY_MIN_AGENT_VERSION) ?> or newer, and be on a private network.</div>
    <?php if($computers!==[]):?><ul class="muted"><?php foreach($computers as$c):?><li><?= e($c['name'].': '.$c['reason']) ?></li><?php endforeach;?></ul><?php endif;?>
  <?php else:?>
  <form method="post" autocomplete="off" class="stack-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="check">
    <label>Computer that scans<select name="agent_id" required>
      <?php foreach($computers as$c)echo device_scan_computer_option($c,$chosen!==null&&$c['id']===$chosen['id']);?>
    </select></label>
    <fieldset><legend>Networks from UniFi</legend>
      <?php if($unifi['state']==='none'):?><p class="muted small">This client has no UniFi connection. Add its networks by hand below.</p>
      <?php elseif($unifi['state']==='not_read'||$unifi['state']==='failed'):?><p class="muted small">UniFi has not shared this client's networks yet.<?= e($unifi['message']!==''?' '.$unifi['message']:'') ?> You can add networks by hand below.</p>
      <?php elseif($unifi['state']==='stale'):?><p class="muted small">UniFi was last read more than 24 hours ago (<?= e((string)$unifi['observed_at']) ?> UTC), so its networks cannot be used until it is read again.</p><?php endif;?>
      <?php foreach($unifi['networks']as$net):?>
        <label class="check"><input type="checkbox" name="ranges[]" value="<?= e($net['cidr']) ?>"<?= in_array($net['cidr'],$picked,true)&&$net['usable']?' checked':'' ?><?= $net['usable']?'':' disabled' ?>>
          <?= e(($net['name']!==''?$net['name']:'Unnamed network').($net['vlan_id']!==null?' (VLAN '.$net['vlan_id'].')':'').($net['cidr']!==''?' '.$net['cidr']:'').($net['note']!==''?' - '.$net['note']:'')) ?></label>
      <?php endforeach;?>
      <?php if($unifi['networks']!==[]):?><p class="muted small">UniFi only suggests networks. Nothing is scanned until you give permission below.</p><?php endif;?>
    </fieldset>
    <label>Other networks<textarea name="extra" rows="3" maxlength="400" aria-describedby="device-scan-extra-help"><?= e($typed) ?></textarea></label>
    <p class="muted small" id="device-scan-extra-help">One per line, for example 192.168.3.0/24. Each must be private and /22 or smaller, at most <?= (int)MP_SNMP_DISCOVERY_CLIENT_MAX_RANGES ?> networks in all. A network that is not the computer's own must come from UniFi, have another of this client's computers on it, or start with the same two numbers as the computer's address.</p>
    <button type="submit" class="btn-ghost">Check these networks</button>
  </form>
  <?php endif;?>
</section>
<?php if($plan!==null):?>
<section class="card" aria-labelledby="device-scan-permission-title">
  <h3 id="device-scan-permission-title">Give permission</h3>
  <?php if($plan['errors']!==[]):?>
    <div class="alert" role="alert"><ul><?php foreach($plan['errors']as$problem):?><li><?= e($problem) ?></li><?php endforeach;?></ul></div>
  <?php endif;?>
  <?php if($plan['ranges']!==[]):?>
    <table class="table"><caption class="sr-only">Networks checked</caption>
      <thead><tr><th scope="col">Network</th><th scope="col">Why Milepost can scan it</th></tr></thead><tbody>
      <?php foreach($plan['ranges']as$row):?><tr><td><?= e($row['cidr']) ?></td><td><?= e($row['ok']?device_scan_rule_words($row['rule']):$row['reason']) ?></td></tr><?php endforeach;?>
    </tbody></table>
  <?php endif;?>
  <?php if($plan['errors']===[]&&$plan['phrase']!==null&&$plan['computer']!==null):?>
  <form method="post" autocomplete="off" class="stack-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="turn_on">
    <input type="hidden" name="agent_id" value="<?= (int)$plan['computer']['id'] ?>">
    <?php foreach($plan['ranges']as$row):?><input type="hidden" name="ranges[]" value="<?= e($row['cidr']) ?>"><?php endforeach;?>
    <fieldset><legend>SNMPv3 login</legend>
      <?php foreach($credentials as$i=>$cred):?>
        <label class="check"><input type="radio" name="credential_id" value="<?= (int)$cred['id'] ?>" <?= ($status['credential_id']===$cred['id']||($status['credential_id']===null&&$i===0))?'checked':'' ?>> <?= e($cred['label']) ?></label>
      <?php endforeach;?>
      <label class="check"><input type="radio" name="credential_id" value="new" <?= $credentials===[]?'checked':'' ?>> Add a new SNMPv3 login (authPriv)</label>
      <div class="form-grid">
        <label>Login name<input name="label" maxlength="64" placeholder="For example: Core switches"></label>
        <label>SNMP username<input name="username" maxlength="64" autocomplete="off"></label>
        <label>Authentication<select name="auth_protocol"><option value="sha256">SHA-256</option><option value="sha1">SHA-1</option></select></label>
        <label>Password<input type="password" name="password" minlength="8" maxlength="255" autocomplete="new-password"></label>
        <label>Confirm password<input type="password" name="password_confirm" minlength="8" maxlength="255" autocomplete="new-password"></label>
      </div>
      <p class="muted small">New logins use authPriv with AES-128, with the same password for authentication and privacy. Milepost stores the password encrypted and cannot show it again.</p>
    </fieldset>
    <div class="mp-panel is-info"><div class="mp-panel-title">The computer sends the SNMPv3 login name to every address in these networks.</div>
      <p>Only list networks that belong to this client.</p></div>
    <label>Permission<input name="confirm" required maxlength="<?= (int)MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX ?>" autocomplete="off" spellcheck="false" aria-describedby="device-scan-confirm-help"></label>
    <p class="muted small" id="device-scan-confirm-help">Type <strong>SCAN</strong> followed by every network, exactly as shown: <code><?= e($plan['phrase']) ?></code>. Milepost records your permission for exactly these networks. Changing the list needs your permission again.</p>
    <button type="submit" class="btn-primary"><?= $status['state']==='off'?'Turn on device scan':'Save and give permission again' ?></button>
  </form>
  <?php endif;?>
</section>
<?php endif;?>
<?php endif;
layout_footer();
