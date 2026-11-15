<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/westy_hardware.php';
require_once __DIR__.'/../lib/westy_cleanup_stop.php';
enforce_https();
$user=require_login();
mp_hw_actor(db(),(int)$user['id']);
$id=(int)($_GET['id']??0);
$agent=mp_hw_device(db(),$id,false);
$error=null;$message=null;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    csrf_check();
    try{
        if(($_POST['action']??'')==='contact'){
            mp_hw_save_contact(db(),$id,(int)$user['id'],(string)($_POST['email']??''),(int)($_POST['revision']??-1));
            $message='Email for this computer saved.';
        }elseif(in_array($_POST['action']??'',['stop_cleanup','allow_cleanup'],true)){
            mp_cleanup_save_stop(db(),$id,(int)$user['id'],$_POST['action']==='stop_cleanup',(int)($_POST['revision']??-1),trim((string)($_POST['reason']??'')),'staff:'.(int)$user['id']);
            $message=$_POST['action']==='stop_cleanup'?'Known cleanup is stopped for this computer.':'The explicit cleanup stop has been cleared.';
        }elseif(($_POST['action']??'')==='outcome'){
            $workflow=(string)($_POST['workflow']??'');[$w,$current]=mp_hw_lineage(db(),$workflow,false);
            if((int)$current['id']!==$id)throw new RuntimeException('The selected ticket belongs to another computer.');
            $finding=mp_hw_record(db(),$workflow,(int)($_POST['job']??0),(string)($_POST['constraint']??''),
                (string)($_POST['choice']??''),(string)($_POST['basis']??''),trim((string)($_POST['reason']??'')),(int)$user['id']);
            // Durable metadata handoff only. Mail delivery belongs to Safeharbor's existing outbox.
            $finding=mp_hw_deliver(db(),$finding['finding_key']);
            $message=$finding['delivery_state']==='accepted'?'Hardware outcome recorded on the original support ticket.':'Hardware outcome saved; the ticket handoff is pending.';
        }else throw new InvalidArgumentException('Choose a supported action.');
    }catch(Throwable $e){$error=$e instanceof PDOException?'The saved hardware outcome is unavailable.':(in_array($e->getMessage(),['device_binding_changed','workflow_binding_changed','staff_access_changed'],true)?'The computer or your access changed. Reload this page.':$e->getMessage());}
}
$contact=mp_hw_contact(db(),$id,false);
$contactCurrent=$contact&&(int)$contact['client_id']===(int)$agent['client_id']&&$contact['customer_id']===$agent['suite_customer_id']&&hash_equals($contact['agent_identity_sha256'],hash('sha256',$agent['agent_uid']));
$workflows=tenant_query(db(),'SELECT id,ticket_id,remote_state FROM westy_alert_workflows WHERE tenant_id=? AND agent_id=? AND customer_id=? AND ticket_id IS NOT NULL ORDER BY updated_at DESC LIMIT 20',
    [tenant_require(),$id,$agent['suite_customer_id']])->fetchAll(PDO::FETCH_ASSOC);
$jobs=db()->prepare("SELECT j.id,j.finished_at FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=? AND j.status='done' AND j.exit_code=0 AND j.finished_at IS NOT NULL ORDER BY j.id DESC LIMIT 30");
$jobs->execute([tenant_require(),$id]);$jobs=$jobs->fetchAll(PDO::FETCH_ASSOC);
$findings=tenant_query(db(),'SELECT f.finding_key,f.decision_revision,f.source_job_id,f.delivery_state,f.last_error,f.created_at FROM westy_hardware_findings f JOIN westy_alert_workflows w ON w.id=f.workflow_id AND w.tenant_id=? WHERE f.tenant_id=? AND w.agent_id=? ORDER BY f.id DESC LIMIT 20',
    [tenant_require(),tenant_require(),$id])->fetchAll(PDO::FETCH_ASSOC);
$csrf=csrf_token();
$stop=mp_cleanup_stop_row(db(),$id);
$stopRevision=(int)(tenant_query(db(),'SELECT revision FROM westy_device_cleanup_stops WHERE tenant_id=? AND agent_id=?',[tenant_require(),$id])->fetchColumn()?:0);
layout_header('Hardware upgrade outcome',$user);
?>
<?php mp_page_head('Hardware upgrade outcome', ['crumbs' => [['Clients & computers', 'clients.php'], ['Computer', 'agent.php?id=' . $id]]]); ?>
<?php if($error): ?><div class="flash err"><?= e($error) ?></div><?php endif; ?>
<?php if($message): ?><div class="flash ok"><?= e($message) ?></div><?php endif; ?>
<section class="card">
  <h2>Email for this computer</h2>
  <p>Designate the person who should receive hardware upgrade options for this computer. Safeharbor checks this address again before sending. Leave it blank to remove the link.</p>
  <p><?= $contactCurrent&&$contact['email']!==null?'An email for this computer is linked.':($contact&&!$contactCurrent?'The old email link belongs to an earlier assignment of this computer. Save a current link before sending.':'No email for this computer is linked.') ?></p>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="contact">
    <input type="hidden" name="revision" value="<?= $contact?(int)$contact['revision']:0 ?>">
    <label>Email for this computer<input type="email" name="email" maxlength="190" value="<?= e($contactCurrent?($contact['email']??''):'') ?>" autocomplete="off"></label>
    <button class="btn btn-primary">Save email</button>
  </form>
</section>
<section class="card">
  <h2>Cleanup instruction</h2>
  <p><?= $stop&&(int)$stop['stopped']===1?'The owner stopped known disk cleanup, deletion and cache reclaim for this computer.':'Known cleanup follows the ordinary authorized workflow.' ?> Other checks and repairs remain available. A hardware outcome does not change this instruction.</p>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $stopRevision ?>">
    <input type="hidden" name="action" value="<?= $stop&&(int)$stop['stopped']===1?'allow_cleanup':'stop_cleanup' ?>">
    <label>Owner instruction and reason<textarea name="reason" maxlength="1000" rows="3" required></textarea></label>
    <button class="btn btn-primary"><?= $stop&&(int)$stop['stopped']===1?'Allow cleanup':'Stop cleanup on this computer' ?></button>
  </form>
</section>
<section class="card">
  <h2>Record an evidenced hardware decision</h2>
  <p>Use a completed check from this computer and explain the measured hardware constraint. A full disk or a single high memory reading alone does not prove an upgrade is required. The original support ticket stays unresolved.</p>
  <?php if(!$workflows||!$jobs): ?><p>A support ticket and a successful completed device check are needed to record the evidence.</p><?php else: ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="outcome">
    <label>Original support ticket<select name="workflow" required><?php foreach($workflows as $w): ?><option value="<?= e($w['id']) ?>">Ticket <?= (int)$w['ticket_id'] ?></option><?php endforeach; ?></select></label>
    <label>Completed evidence check<select name="job" required><?php foreach($jobs as $j): ?><option value="<?= (int)$j['id'] ?>">Job <?= (int)$j['id'] ?> — <?= e($j['finished_at']) ?> UTC</option><?php endforeach; ?></select></label>
    <label>Hardware constraint<select name="constraint"><option value="storage_capacity">Storage capacity</option><option value="memory_capacity">Memory capacity</option><option value="hardware_failure">Diagnosed component failure</option><option value="unsupported_hardware">Unsupported hardware capability</option></select></label>
    <label>Decision basis<select name="basis"><option value="technician_assessment">Technician assessment of measured evidence</option><option value="owner_preserve_data">Owner chose a storage upgrade and retention of required data</option></select></label>
    <label>Preferred option<select name="choice"><option value="component_upgrade">Assess a compatible component upgrade</option><option value="replace_computer">Compare a replacement computer</option></select></label>
    <label>Evidence and reason<textarea name="reason" maxlength="1000" rows="4" required></textarea></label>
    <button class="btn btn-primary">Record hardware outcome</button>
  </form>
  <?php endif; ?>
</section>
<section class="card"><h2>Recorded outcomes</h2>
<?php if(!$findings): ?><p>No hardware outcome has been recorded.</p><?php else: ?><ul><?php foreach($findings as $f): ?><li><?= e($f['created_at']) ?> UTC — evidence job <?= (int)$f['source_job_id'] ?> — <?= e(str_replace('_',' ',$f['delivery_state'])) ?>. This is ticket handoff status; email delivery is recorded in Safeharbor.</li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php layout_footer(); ?>
