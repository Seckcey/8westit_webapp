<?php
/** Administrator-only, client-scoped Network Integrations & Secrets page. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/snmp_client_secrets.php';
enforce_https();

$rawQuery=array_key_exists('QUERY_STRING',$_SERVER)?(string)$_SERVER['QUERY_STRING']:null;
$clientId=client_dashboard_requested_id($_GET,$rawQuery);
$returnTo=$clientId===null?null:network_integrations_return_path($clientId);
$user=require_login($returnTo);
if(($user['role']??'')!=='admin'){http_response_code(403);exit('This page is for administrators only.');}

function network_integrations_unavailable(array$user):void
{
    http_response_code(404);layout_header('Network integrations unavailable',$user,false);
    echo '<div class="page-head"><h2>Network integrations unavailable</h2><a class="btn-ghost" href="clients.php">Back to clients</a></div>';
    echo '<div class="mp-panel is-info" role="status"><div class="mp-panel-title">This client integration page is not available.</div></div>';
    layout_footer();exit;
}
if($clientId===null)network_integrations_unavailable($user);
$client=client_dashboard_find_client(db(),$clientId);if($client===null)network_integrations_unavailable($user);

$flash=$_SESSION['mp_flash']??null;unset($_SESSION['mp_flash']);
$redirect=static function()use($clientId):never{header('Location: '.network_integrations_return_path($clientId));exit;};

if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    csrf_check();$action=(string)($_POST['action']??'');$safeAudit='';
    try{
        if($action==='create_credential'){
            $id=snmp_client_credential_create(db(),tenant_require(),$clientId,(int)$user['id'],$_POST);
            $safeAudit="client#$clientId credential#$id";$_SESSION['mp_flash']=['ok','SNMPv3 credential stored. Its password cannot be read back.'];
        }elseif($action==='rotate_credential'){
            $id=(int)($_POST['credential_id']??0);
            snmp_client_credential_rotate(db(),tenant_require(),$clientId,$id,(int)$user['id'],$_POST['password']??null,$_POST['password_confirm']??null);
            $safeAudit="client#$clientId credential#$id";$_SESSION['mp_flash']=['ok','SNMPv3 password replaced. Run a new one-target test before relying on it.'];
        }elseif($action==='disable_credential'){
            $id=(int)($_POST['credential_id']??0);snmp_client_credential_disable(db(),tenant_require(),$clientId,$id,(int)$user['id']);
            $safeAudit="client#$clientId credential#$id";$_SESSION['mp_flash']=['ok','SNMPv3 credential disabled.'];
        }elseif($action==='create_profile'){
            $id=snmp_client_profile_create(db(),tenant_require(),$clientId,(int)$user['id'],$_POST);
            $safeAudit="client#$clientId profile#$id";$_SESSION['mp_flash']=['ok','Disabled SNMPv3 profile and collector binding created. Discovery remains off.'];
        }elseif($action==='bind_profile'){
            $profileId=(int)($_POST['profile_id']??0);$credentialId=(int)($_POST['credential_id']??0);$agentId=(int)($_POST['agent_id']??0);
            snmp_client_profile_bind(db(),tenant_require(),$clientId,$profileId,$credentialId,$agentId,(int)$user['id']);
            $safeAudit="client#$clientId credential#$credentialId profile#$profileId agent#$agentId";
            $_SESSION['mp_flash']=['ok','Credential and collector bound. Discovery and recurring polling remain disabled.'];
        }elseif($action==='test_credential'){
            $profileId=(int)($_POST['profile_id']??0);$credentialId=(int)($_POST['credential_id']??0);$agentId=(int)($_POST['agent_id']??0);
            $testId=snmp_client_credential_test_queue(db(),tenant_require(),$clientId,$profileId,$credentialId,$agentId,(int)$user['id'],$_POST['target']??null);
            $target=snmp_client_secret_target($_POST['target']??null)??'';$safeAudit="client#$clientId credential#$credentialId profile#$profileId agent#$agentId test#$testId target=$target";
            $_SESSION['mp_flash']=['ok','One-target SNMPv3 test queued. The collector will return only a reviewed safe result category.'];
        }elseif($action==='cancel_test'){
            $testId=(int)($_POST['test_id']??0);snmp_client_credential_test_cancel(db(),tenant_require(),$clientId,$testId,(int)$user['id']);
            $safeAudit="client#$clientId test#$testId";$_SESSION['mp_flash']=['ok','Credential test cancelled.'];
        }else throw new DomainException('Unknown action.');
        audit((int)$user['id'],null,'snmp_client_'.$action,$safeAudit);
    }catch(DomainException$e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
    catch(PDOException$e){
        $_SESSION['mp_flash']=['err',(($e->errorInfo[0]??'')==='23000')
            ?'That label, profile, binding, or active test already exists.'
            :'The Network Integrations & Secrets schema is not ready or the request was refused.'];
    }catch(Throwable$e){$_SESSION['mp_flash']=['err','The protected network integration request was refused.'];}
    if(isset($_POST['password'])&&is_string($_POST['password'])&&function_exists('sodium_memzero'))@sodium_memzero($_POST['password']);
    if(isset($_POST['password_confirm'])&&is_string($_POST['password_confirm'])&&function_exists('sodium_memzero'))@sodium_memzero($_POST['password_confirm']);
    $redirect();
}

$schemaReady=true;$data=['credentials'=>[],'profiles'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[]];
try{$data=snmp_client_secret_page_data(db(),tenant_require(),$clientId);}catch(Throwable$e){if(snmp_client_secret_schema_missing($e))$schemaReady=false;else throw$e;}
$credentials=$data['credentials'];$profiles=$data['profiles'];$sites=$data['sites'];$agents=array_values(array_filter($data['agents'],'snmp_polling_agent_supported'));
$csrf=csrf_token();$hasActiveTest=false;foreach($data['tests']as$t)if(in_array($t['request_status'],['queued','running'],true))$hasActiveTest=true;
layout_header('Network Integrations & Secrets - '.(string)$client['name'],$user,false);
?>
<div class="page-head">
  <div><p class="muted small">Client settings</p><h2>Network Integrations &amp; Secrets</h2><p class="page-sub"><?= e((string)$client['name']) ?></p></div>
  <a class="btn-ghost" href="client.php?id=<?= $clientId ?>">Back to client</a>
</div>
<?php if($flash):?><div class="alert<?= $flash[0]==='ok'?' alert-ok':'' ?>"><?= e((string)$flash[1]) ?></div><?php endif;?>
<div class="mp-panel is-info" role="status">
  <div class="mp-panel-title">SNMPv3 setup is safe by default</div>
  <div class="mp-panel-sub">Passwords are encrypted and never displayed again. Profiles and collectors created here remain disabled. A test contacts one exact private /32 only; it does not enable discovery or recurring polling. SNMPv1/v2c is unavailable here.</div>
</div>
<?php if(!$schemaReady):?>
<div class="alert">The protected client-secrets migration has not been applied. No credential action is available.</div>
<?php else:?>
<section class="card">
  <div class="card-head"><div><h3>SNMPv3 credentials</h3><p class="muted small">Non-secret metadata and latest safe test status only.</p></div></div>
  <?php if($credentials):?><table class="grid"><thead><tr><th>Label</th><th>Username</th><th>Security</th><th>State</th><th>Last test</th><th>Actions</th></tr></thead><tbody>
  <?php foreach($credentials as$c):?>
    <tr><td><?= e((string)$c['label']) ?></td><td><?= e((string)$c['username']) ?></td><td><?= e(strtoupper((string)$c['auth_protocol']).' / '.strtoupper((string)$c['privacy_protocol'])) ?></td>
      <td><?= (int)$c['is_active']===1?'<span class="pill pill-on">Active</span>':'<span class="pill pill-off">Disabled</span>' ?></td>
      <td><?= e(snmp_client_secret_result_label((string)$c['last_test_code'])) ?><?php if($c['last_tested_at']):?><br><span class="muted small"><?= e(time_ago((string)$c['last_tested_at'])) ?></span><?php endif;?></td>
      <td><?php if((int)$c['is_active']===1):?>
        <details><summary class="btn-sm btn-ghost">Rotate password</summary><form method="post" autocomplete="off" class="stack-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="rotate_credential"><input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>">
          <label>New SNMPv3 password<input type="password" name="password" minlength="8" maxlength="255" required autocomplete="new-password"></label>
          <label>Confirm password<input type="password" name="password_confirm" minlength="8" maxlength="255" required autocomplete="new-password"></label><button class="btn-primary">Replace password</button>
        </form></details>
        <form method="post" data-confirm="Disable this credential? Its bound disabled profiles will keep the metadata but cannot test or poll.">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="disable_credential"><input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>"><button class="btn-sm btn-ghost">Disable</button>
        </form><?php endif;?></td></tr>
  <?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No SNMPv3 credentials stored for this client.</div><?php endif;?>
</section>

<section class="card"><h3>Add an SNMPv3 credential</h3>
  <form method="post" autocomplete="off" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="create_credential">
    <label>Label<input name="label" maxlength="64" required placeholder="Main router SNMPv3"></label>
    <label>Username<input name="username" maxlength="64" required autocomplete="off" placeholder="milepost_ro"></label>
    <label>Security level<select name="security_level"><option value="auth_priv">Authentication + privacy</option><option value="auth_no_priv">Authentication only</option></select></label>
    <label>Authentication<select name="auth_protocol"><option value="sha256">SHA-256</option><option value="sha1">SHA-1 compatibility</option></select></label>
    <label>SNMPv3 password<input type="password" name="password" minlength="8" maxlength="255" required autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirm" minlength="8" maxlength="255" required autocomplete="new-password"></label>
    <button class="btn-primary">Store credential</button>
  </form><p class="muted small">For authentication + privacy, Milepost uses this password for both SNMPv3 auth and AES-128 privacy, matching devices such as UniFi that provide one SNMPv3 password.</p>
</section>

<section class="card"><div class="card-head"><div><h3>Disabled monitoring scopes</h3><p class="muted small">Binding never enables a profile or collector.</p></div></div>
  <?php if($profiles):?><table class="grid"><thead><tr><th>Profile</th><th>Site</th><th>Scope</th><th>Credential</th><th>Collector</th><th>State</th></tr></thead><tbody>
  <?php foreach($profiles as$p):$bound=array_values(array_filter($credentials,static fn($c)=>(int)$c['id']===(int)$p['credential_id']));?>
    <tr><td><?= e((string)$p['name']) ?></td><td><?= e((string)($p['site_name']??'All client sites')) ?></td><td><?= e(implode(', ',json_decode((string)$p['cidrs_json'],true)?:[])) ?></td>
      <td><?= e((string)($bound[0]['label']??'Not bound')) ?></td><td><?= e((string)($p['agent_hostname']??'Not bound')) ?></td>
      <td><?= (int)$p['is_enabled']===0&&(int)($p['collector_enabled']??0)===0?'<span class="pill">Disabled</span>':'<span class="pill pill-off">Managed outside this page</span>' ?></td></tr>
    <?php if((int)$p['is_enabled']===0):?><tr><td colspan="6"><form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="bind_profile"><input type="hidden" name="profile_id" value="<?= (int)$p['id'] ?>">
      <label>Credential<select name="credential_id" required><?php foreach($credentials as$c)if((int)$c['is_active']===1):?><option value="<?= (int)$c['id'] ?>"<?= (int)$c['id']===(int)$p['credential_id']?' selected':'' ?>><?= e((string)$c['label']) ?></option><?php endif;?></select></label>
      <label>Collector computer<select name="agent_id" required><?php foreach($agents as$a)if($p['site_id']===null||(int)$p['site_id']===(int)($a['site_id']??0)):?><option value="<?= (int)$a['id'] ?>"<?= (int)$a['id']===(int)($p['agent_id']??0)?' selected':'' ?>><?= e((string)($a['display_name']?:$a['hostname'])) ?></option><?php endif;?></select></label><button class="btn-sm btn-ghost">Save disabled binding</button>
    </form>
    <?php if((int)($p['credential_id']??0)>0&&(int)($p['agent_id']??0)>0):?><form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="test_credential"><input type="hidden" name="profile_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="credential_id" value="<?= (int)$p['credential_id'] ?>"><input type="hidden" name="agent_id" value="<?= (int)$p['agent_id'] ?>">
      <label>One private target (/32)<input name="target" required placeholder="192.168.0.1/32"></label><button class="btn-primary">Test credential</button>
    </form><?php endif;?></td></tr><?php endif;?>
  <?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No SNMPv3 monitoring scopes yet.</div><?php endif;?>
</section>

<section class="card"><h3>Create a disabled monitoring scope</h3><form method="post" class="inline-form">
  <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="create_profile">
  <label>Profile name<input name="name" maxlength="128" required placeholder="Main office network"></label>
  <label>Site<select name="site_id"><option value="">All client sites</option><?php foreach($sites as$s):?><option value="<?= (int)$s['id'] ?>"><?= e((string)$s['name']) ?></option><?php endforeach;?></select></label>
  <label>Private CIDR scope<input name="cidrs" required placeholder="192.168.0.0/24"></label>
  <label>Credential<select name="credential_id" required><option value="">Choose</option><?php foreach($credentials as$c)if((int)$c['is_active']===1):?><option value="<?= (int)$c['id'] ?>"><?= e((string)$c['label']) ?></option><?php endif;?></select></label>
  <label>Collector computer<select name="agent_id" required><option value="">Choose</option><?php foreach($agents as$a):?><option value="<?= (int)$a['id'] ?>"><?= e((string)($a['display_name']?:$a['hostname'])) ?> (<?= e((string)$a['agent_version']) ?>)</option><?php endforeach;?></select></label>
  <button class="btn-primary">Create disabled scope</button></form>
</section>

<section class="card"><h3>Credential tests</h3><?php if($data['tests']):?><table class="grid"><thead><tr><th>When</th><th>Credential</th><th>Target</th><th>Collector</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach($data['tests']as$t):?><tr><td><?= e((string)$t['requested_at']) ?> UTC</td><td><?= e((string)$t['label']) ?></td><td><?= e((string)$t['target_cidr']) ?></td><td><?= e((string)$t['agent_hostname']) ?></td><td><?= e(in_array($t['request_status'],['queued','running'],true)?ucfirst((string)$t['request_status']):((string)$t['request_status']==='completed'?snmp_client_secret_result_label((string)$t['result_code']):'Cancelled')) ?></td><td><?php if(in_array($t['request_status'],['queued','running'],true)):?><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="cancel_test"><input type="hidden" name="test_id" value="<?= (int)$t['id'] ?>"><button class="btn-sm btn-ghost">Cancel</button></form><?php endif;?></td></tr><?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No one-target tests requested.</div><?php endif;?></section>

<section class="card"><h3>Secret-free receipts</h3><?php if($data['receipts']):?><table class="grid"><thead><tr><th>When</th><th>Event</th><th>Credential</th><th>Profile / target</th><th>Outcome</th><th>Actor</th></tr></thead><tbody>
<?php foreach($data['receipts']as$r):?><tr><td><?= e((string)$r['occurred_at']) ?> UTC</td><td><?= e(str_replace('_',' ',(string)$r['event_type'])) ?></td><td><?= e((string)$r['label']) ?></td><td><?= e(trim((string)($r['profile_name']??'').' '.(string)($r['target_cidr']??''))) ?></td><td><?= e((string)$r['outcome_code']==='none'?'--':snmp_client_secret_result_label((string)$r['outcome_code'])) ?></td><td><?= e((string)($r['actor_name']??'System')) ?></td></tr><?php endforeach;?></tbody></table><?php else:?><div class="mp-empty">No lifecycle receipts yet.</div><?php endif;?></section>
<?php if($hasActiveTest):?><script>setTimeout(function(){location.reload();},5000);</script><?php endif;?>
<script>document.addEventListener('submit',function(e){var f=e.target;if(f&&f.matches&&f.matches('form[data-confirm]')&&!confirm(f.getAttribute('data-confirm')))e.preventDefault();});</script>
<?php endif;layout_footer();
