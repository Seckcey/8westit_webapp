<?php
/** Administrator-only Device scan page for one client: turn SNMP network scanning on or off, and see why it is or is not scanning. */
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
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    csrf_check();$action=(string)($_POST['action']??'');
    try{
        if($action==='turn_on'){
            $done=device_scan_turn_on(db(),tenant_require(),$clientId,(int)$user['id'],$_POST);
            $_SESSION['mp_flash']=['ok',($done['credential_created']?'SNMPv3 login saved. Milepost cannot show its password again. ':'')
                .'Device scan is on. The first scan starts the next time the computer checks in.'];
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

$status=device_scan_status(db(),tenant_require(),$clientId);
$computers=$status['state']==='unavailable'?[]:device_scan_computers(db(),tenant_require(),$clientId);
$credentials=$status['state']==='unavailable'?[]:device_scan_credentials(db(),tenant_require(),$clientId);
$eligible=array_values(array_filter($computers,static fn(array$c):bool=>$c['eligible']));
$chosen=null;foreach($eligible as$c)if($c['id']===$status['computer_id'])$chosen=$c;if($chosen===null)$chosen=$eligible[0]??null;
$range=$status['range']??($chosen['suggested_range']??'');
$csrf=csrf_token();
$when=static fn(?string$at):string=>$at===null||$at===''?'not finished':$at.' UTC';
layout_header('Device scan - '.(string)$client['name'],$user,false);
render_network_navigation($client,'device_scan',true);
if(is_array($flash)):?>
<div class="alert<?= ($flash[0]??'')==='ok'?' alert-ok':'' ?>" role="status"><?= e((string)($flash[1]??'')) ?></div>
<?php endif;?>
<section class="card" aria-labelledby="device-scan-status-title">
  <h3 id="device-scan-status-title">Device scan</h3>
  <p class="muted">A device scan finds switches, routers, printers and other network devices on this client's network, using an SNMPv3 login. One of the client's own computers runs it, at most once an hour.</p>
  <?php if($status['state']==='unavailable'):?>
    <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Device scan is not set up on this server yet.</div></div>
  <?php else:?>
    <dl class="kv">
      <dt>Status</dt><dd><?= e($status['state']==='on'?($status['reasons']===[]?'On':'On, but not scanning right now'):($status['state']==='needs_consent'?'Paused: needs permission again':'Off')) ?></dd>
      <?php if($status['range']!==null&&$status['state']!=='off'):?><dt>Range</dt><dd><?= e($status['range']) ?></dd><?php endif;?>
      <?php if($status['computer']!==null):?><dt>Computer</dt><dd><?= e($status['computer']) ?></dd><?php endif;?>
      <dt>Last scan</dt><dd><?= $status['last_scan']===null?'None yet':e($when($status['last_scan']['started_at']).' ('.$status['last_scan']['status'].')') ?></dd>
      <dt>Devices found</dt><dd><?= (int)$status['devices_found'] ?></dd>
    </dl>
    <?php if($status['reasons']!==[]):?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Why it is not scanning right now</div>
        <ul><?php foreach($status['reasons']as$reason):?><li><?= e($reason) ?></li><?php endforeach;?></ul></div>
    <?php endif;?>
    <?php if($status['state']!=='off'):?>
      <form method="post" data-confirm="Stop the device scan for this client?" data-confirm-body="Any scan in progress stops now. Devices already found stay saved." data-confirm-ok="Stop device scan" data-confirm-danger>
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="turn_off">
        <button type="submit" class="btn-danger">Stop device scan</button>
      </form>
    <?php endif;?>
  <?php endif;?>
</section>
<?php if($status['state']!=='unavailable'):?>
<section class="card" aria-labelledby="device-scan-setup-title">
  <h3 id="device-scan-setup-title"><?= $status['state']==='off'?"Scan this client's network for devices":'Change the device scan' ?></h3>
  <?php if($eligible===[]):?>
    <div class="mp-empty">No computer of this client can scan right now. A computer needs to be online, run Windows and the Milepost agent <?= e(MP_SNMP_DISCOVERY_MIN_AGENT_VERSION) ?> or newer, and be on a private network.</div>
    <?php if($computers!==[]):?><ul class="muted"><?php foreach($computers as$c):?><li><?= e($c['name'].': '.$c['reason']) ?></li><?php endforeach;?></ul><?php endif;?>
  <?php else:?>
  <form method="post" autocomplete="off" class="stack-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="turn_on">
    <label>Computer that scans<select name="agent_id" required>
      <?php foreach($computers as$c):?><option value="<?= (int)$c['id'] ?>" <?= $chosen!==null&&$c['id']===$chosen['id']?'selected':'' ?> <?= $c['eligible']?'':'disabled' ?>><?= e($c['name'].($c['local_ip']!==''?' ('.$c['local_ip'].')':'').($c['eligible']?' - suggests '.$c['suggested_range']:' - '.$c['reason'])) ?></option><?php endforeach;?>
    </select></label>
    <label>Range to scan<input name="range" required maxlength="18" value="<?= e((string)$range) ?>" inputmode="decimal" aria-describedby="device-scan-range-help"></label>
    <p class="muted small" id="device-scan-range-help">One private range of /22 or smaller that includes the computer's own address. The computer's network is filled in for you.</p>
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
    <label>Permission<input name="confirm" required maxlength="40" autocomplete="off" aria-describedby="device-scan-confirm-help"></label>
    <p class="muted small" id="device-scan-confirm-help">Type <strong>SCAN</strong> followed by the range, for example <code><?= e(device_scan_confirm_phrase($range!==''?(string)$range:'192.168.0.0/24')) ?></code>. Milepost records your permission for exactly that range.</p>
    <button type="submit" class="btn-primary"><?= $status['state']==='off'?'Turn on device scan':'Save and give permission again' ?></button>
  </form>
  <?php endif;?>
</section>
<?php endif;
layout_footer();
