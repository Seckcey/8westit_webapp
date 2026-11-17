<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/westy_capability_policy.php';
require_once __DIR__.'/../lib/westy_diag_driver.php';
require_once __DIR__.'/../lib/westy_sponsor.php';
enforce_https();$user=require_login();
if(($user['role']??'')!=='admin'){http_response_code(403);exit('A workspace administrator manages these settings.');}
$error=null;$saved=false;$resumed=false;$sponsorSaved=false;$policy=westy_policy_read(db());
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    csrf_check();
    $lock=diag_lock(db(),'queue');
    try{
        if($lock===null)throw new RuntimeException('Westy is updating its queue. Try again shortly.');
        if(in_array($_POST['action']??null,['sponsor_accept','sponsor_withdraw'],true)){
            westy_sponsor_settings_post(db());$sponsorSaved=true;
        }else{
        $revision=$_POST['revision']??'';
        if(!is_string($revision)||!preg_match('/^[0-9]{1,12}$/D',$revision))throw new InvalidArgumentException('Reload the current settings before saving.');
        if(($_POST['action']??'save')==='resume'){
            westy_intake_resume(db(),(int)$user['id'],(int)$revision);$resumed=true;
        }elseif(($_POST['action']??'save')==='save'){
        $selected=$_POST['capabilities']??[];
        if(!is_array($selected)||!array_is_list($selected)||count(array_filter($selected,'is_string'))!==count($selected)
            ||array_diff($selected,array_keys(westy_capability_catalog()))||count($selected)!==count(array_unique($selected)))throw new InvalidArgumentException('Choose only the listed capabilities.');
        $values=array_fill_keys(array_keys(westy_capability_catalog()),false);
        foreach($selected as $key)$values[$key]=true;
        $policy=westy_policy_save(db(),(int)$user['id'],(int)$revision,$values);$saved=true;
        }else throw new InvalidArgumentException('Choose a listed action.');
        }
    }catch(InvalidArgumentException|RuntimeException $e){$error=$e instanceof PDOException?'Settings could not be saved. Reload and try again.':$e->getMessage();$policy=westy_policy_read(db());}
    finally{diag_unlock(db(),$lock);}
}
$intake=$policy===null?null:westy_intake_state(db());
$sponsor=westy_sponsor_active(db());$sponsorName=null;
if($sponsor)$sponsorName=tenant_query(db(),"SELECT COALESCE(NULLIF(full_name,''),username) FROM users WHERE tenant_id=? AND id=?",[tenant_require(),$sponsor['user_id']])->fetchColumn();
$assistantApproval=function_exists('ai_assistant_approval_state')?ai_assistant_approval_state():null;
layout_header('Westy settings',$user);
?>
<div class="westy-capabilities">
<?php mp_page_head('Westy settings', [
    'summary' => 'Set what Westy may do for this workspace.',
    'actions' => function (): void { ?><a class="btn-ghost" href="work_queue.php">View work queue</a><?php },
]); ?>
<?php if($saved):?><p class="alert alert-ok" role="status">Westy settings saved. New work and command delivery use these restrictions.</p><?php endif;?>
<?php if($resumed):?><p class="alert alert-ok" role="status">Automatic alert investigation resumed. New eligible alerts can enter the queue.</p><?php endif;?>
<?php if($sponsorSaved):?><p class="alert alert-ok" role="status">Sponsor responsibility updated. Pending actions will recheck the current sponsor.</p><?php endif;?>
<?php if($error!==null):?><div class="alert" role="alert"><p><?= e($error) ?></p><a class="btn-ghost" href="westy_settings.php">Reload current settings</a></div><?php endif;?>
<div class="mp-callout"><div><strong>Westy always asks before deleting, restarting or doing anything it can't prove is safe.</strong><p>Turning something on here never skips that.</p></div></div>
<p class="muted">Capabilities need a supported, connected computer, current access and the required service setup. Existing personal “Ask first” choices remain in effect. <a href="account.php#westy">My preferences</a>.</p>
<section class="card settings-section"><h2>Sponsor</h2>
<?php if($sponsor):?><p><?= e((string)$sponsorName) ?> accepted responsibility for unattended Westy work at <?= e($sponsor['accepted_at']) ?> UTC.</p>
<?php else:?><p>There is no active sponsor. Automatic alert queues still open with an administrator as case owner, but every action waits for a named person's approval. Personal Auto preferences do not sponsor unattended work.</p><?php endif;?>
<p>Accepting makes you responsible for unattended work within the MSP settings and reviewed action rules. You can accept only for yourself. Any administrator can withdraw the sponsorship.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sponsor_accept"><button class="btn-primary" type="submit">Accept responsibility as sponsor</button></form>
<?php if($sponsor):?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sponsor_withdraw"><button class="btn-ghost" type="submit">Withdraw sponsorship</button></form><?php endif;?>
</section>
<?php if($policy===null):?><p class="alert" role="alert">The capability settings migration has not been installed. Existing settings remain active.</p><?php else:?>
<?php if($intake['stopped']):?><section class="card settings-section"><h2>Alert investigation is stopped</h2><p>Saving capability settings leaves this Stop decision in place. Resume when the current queue has finished stopping. Stopped, deferred and previously attempted items will not restart automatically.</p><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="resume"><input type="hidden" name="revision" value="<?= (int)$intake['revision'] ?>"><button class="btn-primary" type="submit">Resume alert investigation</button></form></section><?php endif;?>
<?php
// Presentation only: the catalog and stored policy remain the source of labels, help and checked states.
$capabilityCatalog=westy_capability_catalog();
$capabilityGroups=[
    'Look'=>['diagnostics','automatic_diagnostics','alert_automation','network_topology'],
    'Updates'=>['automatic_updates'],
    'Fix'=>['low_risk_actions','temporary_cleanup','print_repair','shell_commands','file_access','system_tools'],
    'Use the screen'=>['screen_read','computer_use'],
];
?>
<form method="post" class="card settings-section"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="revision" value="<?= (int)$policy['revision'] ?>">
<?php foreach($capabilityGroups as $heading=>$keys):?>
<fieldset class="westy-capability-group"><legend><?= e($heading) ?></legend>
<?php foreach($keys as $key):$description=$capabilityCatalog[$key];?><label class="check settings-check"><input type="checkbox" name="capabilities[]" value="<?= e($key) ?>"<?= $policy['capabilities'][$key]?' checked':'' ?> aria-labelledby="capability-label-<?= e($key) ?>" aria-describedby="capability-help-<?= e($key) ?>"><span><strong id="capability-label-<?= e($key) ?>"><?= e($description['label']) ?></strong><span class="muted small" id="capability-help-<?= e($key) ?>"><?= e($description['help']) ?></span></span></label><?php endforeach;?>
</fieldset>
<?php endforeach;?>
<p class="muted">Restrictions take effect before new commands are delivered. A command already delivered may still be running; its outcome must be reconciled before conflicting work.</p>
<div class="settings-actions"><button class="btn-primary" type="submit">Save Westy settings</button><button class="btn-ghost" type="reset">Cancel changes</button></div></form>
<?php endif;?>
<section class="card settings-section"><h2>AI provider and model</h2><p>Manage your workspace’s AI connection in 8 West ID.</p><a class="btn-ghost" href="https://id.8westit.com/ai-settings.php">Open AI settings in 8 West ID</a>
<?php if($assistantApproval!==null&&($assistantApproval['state']??'')!=='approved'):?><p>Your recorded assistant review does not currently permit this configuration. If you changed its provider, model or reasoning effort, review the current configuration. Existing restrictions remain in place until that review.</p><a class="btn-ghost" href="automation_approvals.php?focus=assistant#assistant">Review current assistant configuration</a><?php endif;?></section>
</div>
<?php layout_footer(); ?>
