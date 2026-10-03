<?php
/**
 * Explicit administrator operation; never scheduled and never a browser endpoint.
 * Operator invocation: php /srv/8west/apps/milepost/current/cron/westy_retire_handoff.php
 * Supply the exact reviewed options from docs/WESTY_ALERT_QUEUE.md. Do not add a cron entry.
 */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/westy_diag_driver.php';
$options=getopt('', ['tenant:','user:','session:','workflow:','pending-sha256:','authorization:','confirm:']);
$tid=filter_var($options['tenant']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$uid=filter_var($options['user']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$sid=filter_var($options['session']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$tid || !$uid || !$sid) { fwrite(STDERR,"Exact tenant, administrator and session IDs are required.\n"); exit(2); }
$queueLock=null;$sessionLock=null;$pdo=null;
try {
    tenant_bind($tid);$pdo=db();
    $queueLock=diag_lock($pdo,'queue');
    if ($queueLock===null) throw new RuntimeException('The queue is busy.');
    $sessionLock=diag_lock($pdo,'session:'.$sid);
    if ($sessionLock===null) throw new RuntimeException('The session is busy.');
    $w=westy_workflow_for_session($pdo,$sid);
    if (!$w) throw new RuntimeException('The session has no workflow.');
    $applied=false;
    if (isset($options['confirm'])) {
        if ($options['confirm']!=='RETIRE UNCLAIMED WESTY HANDOFF') throw new RuntimeException('The retirement confirmation does not match.');
        $w=westy_workflow_retire_unclaimed($pdo,$sid,$uid,(string)($options['workflow']??''),
            (string)($options['pending-sha256']??''),(string)($options['authorization']??''));
        $applied=true;
    }
    echo json_encode(['applied'=>$applied,'tenant_id'=>$tid,'session_id'=>$sid,'workflow_id'=>$w['id'],
        'pending_sha256'=>is_string($w['pending_payload'])?hash('sha256',$w['pending_payload']):null,
        'remote_state'=>$w['remote_state'],'remote_version'=>(int)$w['remote_version'],
        'attempts'=>(int)$w['attempts'],'operator_retired'=>westy_workflow_operator_retired($w)],JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $error) {
    fwrite(STDERR,($error instanceof PDOException?'Retirement storage is unavailable.':$error->getMessage())."\n");
    exit(1);
} finally {
    if ($pdo instanceof PDO) {diag_unlock($pdo,$sessionLock);diag_unlock($pdo,$queueLock);}
    tenant_unbind();
}
