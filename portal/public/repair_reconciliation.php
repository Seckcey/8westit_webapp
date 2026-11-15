<?php
/** Deliberate administrator closeout of reviewed legacy tasks. No endpoint execution. */
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/jobs.php';
require_once __DIR__.'/../lib/repair_reconciliation.php';
enforce_https();
$user=require_admin();
$csrf=csrf_token();
$pdo=db();
$manifest=repair_reconciliation_manifest();
if (tenant_require()!==(int)$manifest['tenant_id']) { http_response_code(404); exit; }
$flash=$_SESSION['repair_closeout_flash']??null; unset($_SESSION['repair_closeout_flash']);
$tokens=$_SESSION['repair_closeout_reviews']??[];
$tokens=array_filter(is_array($tokens)?$tokens:[],static fn($t)=>is_array($t)&&($t['expires']??0)>time());
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    csrf_check();
    $key=(string)($_POST['review_token']??''); $review=$tokens[$key]??null; unset($tokens[$key]);
    $_SESSION['repair_closeout_reviews']=$tokens;
    try {
        if (($_POST['action']??'')!=='record' || !$review || (int)$review['actor']!==(int)$user['id']) throw new RuntimeException('Please reload and review this task again.');
        if (($_POST['confirm_unknown']??'')!=='yes') throw new RuntimeException('Confirm that this task ended with its original result still unknown.');
        $result=repair_reconciliation_record($pdo,(int)$review['job'],(int)$user['id'],$review['fingerprint']);
        $_SESSION['repair_closeout_flash']=['ok','Task '.$result['job_id'].' recorded as ended; original result unknown.'];
    } catch (Throwable $e) {
        audit((int)$user['id'],(int)$manifest['agent_id'],'repair_reconcile_refused','job='.(int)($review['job']??0));
        $_SESSION['repair_closeout_flash']=['err',$e instanceof PDOException?'Closeout unavailable. No changes were saved.':$e->getMessage()];
    }
    header('Location: repair_reconciliation.php'); exit;
}
$installed=repair_reconciliation_installed($pdo);
$enabled=$installed && repair_reconciliation_enabled();
$cards=[];
foreach ($manifest['jobs'] as $jobId=>$spec) {
    $card=['id'=>(int)$jobId,'description'=>$spec['description']];
    try {
        $pdo->beginTransaction();
        $context=repair_reconciliation_context($pdo,(int)$jobId,true);
        $card['recorded']=repair_reconciliation_released($pdo,(int)$jobId);
        $pdo->commit();
        $card['proof']=$context['proof'];
        if ($enabled && !$card['recorded']) {
            $key=bin2hex(random_bytes(24));
            $tokens[$key]=['job'=>(int)$jobId,'actor'=>(int)$user['id'],'fingerprint'=>$context['fingerprint'],'expires'=>time()+900];
            $card['token']=$key;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $card['error']=$e instanceof PDOException?'Evidence is unavailable. Closeout is refused.':$e->getMessage();
    }
    $cards[]=$card;
}
$_SESSION['repair_closeout_reviews']=array_slice($tokens,-16,null,true);
// Each card carries a one-time review_token, so the page draws the secret-page shell (self-only
// policy, no Westy, no search, nothing cached). Its forms post back to this page.
layout_header('Historical task closeout', $user, false, true);
?>
<?php mp_page_head('Historical task closeout', [
    'crumbs' => [['Clients & computers', 'clients.php'], [(string)$manifest['hostname'], 'agent.php?id=' . (int)$manifest['agent_id'] . '&tab=console']],
    'summary' => 'These four reviewed tasks ended after a later restart. Their original results are unknown. The reviewed device check found no remaining drill firewall rules. This records that conclusion; it does not mark a repair successful or run another task.',
]); ?>
<?php if ($flash): ?><div class="alert <?= e($flash[0]) ?>"><?= e($flash[1]) ?></div><?php endif; ?>
<?php if (!$enabled): ?><p class="alert">Closeout is not activated. You can review the evidence, but no records can be changed.</p><?php endif; ?>
<?php foreach ($cards as $card): ?>
<section class="card">
  <h3>Task <?= $card['id'] ?> — <?= e($card['description']) ?></h3>
  <?php if (isset($card['error'])): ?><p><?= e($card['error']) ?></p>
  <?php else: ?>
    <p>Device restarted at <?= e($card['proof']['boot_at']) ?> UTC. Evidence collected at <?= e($card['proof']['observed_at']) ?> UTC by diagnostic <?= (int)$manifest['evidence_job_id'] ?>.</p>
    <p><?= !empty($card['recorded'])?'Closeout recorded.':'Ready for administrator review.' ?> Original result: unknown.</p>
    <?php if (isset($card['token'])): ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="record">
      <input type="hidden" name="review_token" value="<?= e($card['token']) ?>">
      <p><label><input type="checkbox" name="confirm_unknown" value="yes" required> I reviewed task <?= $card['id'] ?>: it ended, but its original result is still unknown. Recording this may release its hold on future approved work.</label></p>
      <button type="submit" class="btn-primary">Record ended — result unknown</button>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endforeach; layout_footer(true); ?>
