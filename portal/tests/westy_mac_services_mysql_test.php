<?php
/** Disposable native receipts, automatic intake, case driver and ticket outbox. */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
require_once $root.'/lib/native_management.php';
require_once $root.'/lib/westy_mac_services.php';
require_once $root.'/lib/westy_case_verdict.php';
require_once $root.'/lib/westy_automatic_retry.php';
$fixtureChecks=$pass;

final class MacServicesFaultStatement extends PDOStatement
{
    public static int $serviceOutputReads=0;
    protected function __construct(private string $match='') {}
    public function execute(?array $params=null):bool
    {
        if (str_starts_with($this->queryString,'SELECT j.output FROM jobs j JOIN agents a')) ++self::$serviceOutputReads;
        if ($this->match!=='' && str_contains($this->queryString,$this->match)) throw new TypeError('synthetic-private-error-detail');
        return parent::execute($params);
    }
}
$p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MacServicesFaultStatement::class]);
$withFault=static function(string $sql,string $code,callable $action)use($p,$root):mixed{
    $statements=$p->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $file=$root.'/'.$code.'.log';$previousLog=ini_set('error_log',$file);
    file_put_contents($file,'');
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MacServicesFaultStatement::class,[$sql]]);
    try {$result=$action();}
    finally {$p->setAttribute(PDO::ATTR_STATEMENT_CLASS,$statements);ini_set('error_log',$previousLog);}
    $log=file_get_contents($file);
    check(str_contains($log,'[milepost] '.$code) && !str_contains($log,'synthetic-private-error-detail')
        && !str_contains($log,MP_NATIVE_MAC_SERVICES_PAYLOAD),'unexpected error logs its fixed code without exception text or payload');
    return $result;
};
$withCloseFault=static fn(callable $action)=>$withFault("i.rule_key='native_failed_services'",'westy_mac_services_close_lookup_error',$action);
$p->exec('ALTER TABLE clients ADD UNIQUE KEY mac_fixture_client (tenant_id,id)');
$p->exec('ALTER TABLE agents ADD auth_token_hash CHAR(64) NULL');
mp_test_execute_sql_file($p,mp_test_migration('2026-09-24_native_agent_operations.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE tenant_id=? AND id=?')->execute([hash('sha256','synthetic-mac-device'),1,3]);
$agent=static fn(int $id=3):array=>tenant_query($p,'SELECT a.* FROM agents a JOIN clients c ON c.tenant_id=a.tenant_id AND c.id=a.client_id
    WHERE c.tenant_id=? AND a.id=?',[tenant_require(),$id])->fetch(PDO::FETCH_ASSOC);
$intake=static function()use($p):?array{
    $lock=diag_lock($p,'queue');
    if ($lock===null) throw new RuntimeException('Synthetic intake mutex unavailable');
    try {return westy_automatic_queue_start($p);} finally {diag_unlock($p,$lock);}
};
$readiness=static fn():array=>westy_queue_readiness($p,westy_queue_alert($p,100),true,null,1);
$poll=static function()use($root):array{
    if (!is_dir($root.'/public/api')) mkdir($root.'/public/api',0700,true);
    copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
    // The subprocess boots the real page against the disposable fixture with no test includes.
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
    $request=base64_encode(json_encode(['method'=>'GET','auth'=>'synthetic-mac-device'],JSON_THROW_ON_ERROR));
    $process=proc_open([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/jobs.php',$request],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$body=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    check(proc_close($process)===0 && $errors==='','standalone GET loads its dependencies and logs no fault');
    return json_decode($body,true,32,JSON_THROW_ON_ERROR);
};
$reset=static function()use($p,$resetS1):void{
    unset($GLOBALS['CONFIG']['ai_staff']);
    $p->exec("UPDATE agents SET os_name='Windows 11',capabilities_json='[\"powershell_jobs\"]' WHERE tenant_id=1 AND id=3");
    $resetS1();
    $p->exec("UPDATE client_autonomy_policies SET level_c0='auto',level_c1='auto',level_c2_updates='auto',level_c2='auto',
        level_c3='auto',level_c4='auto',stopped_at=NULL WHERE tenant_id=1 AND client_id=1");
    $p->exec("UPDATE alerts SET status='resolved' WHERE agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
    $p->exec("UPDATE alerts SET rule_key='native_failed_services',metric_key='native_failed_services',instance='',status='open'
        WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
    $p->exec("UPDATE agents SET os_name='macOS',capabilities_json='[\"native_jobs_macos\"]',agent_version='0.5.0' WHERE tenant_id=1 AND id=3");
    $GLOBALS['CONFIG']['native_agent_management']=['pilot_customers'=>[['tenant_id'=>1,'client_id'=>1]]];
    $GLOBALS['queue_online']=false; // Native jobs poll. No Windows realtime presence is available.
    $GLOBALS['queue_provider_requests']=[];
};
foreach (['mixed','completed_by_deadline','expired','error','garbage','demoted','demoted_after_result','demoted_before_send',
    'pilot_removed','lost_link','lost_unstamped_link','no_receipt','time_limit','tenant_stop','client_off','client_c0_off','queue_stop',
    'alert_cleared','claim_deadline','result_deadline','late_poll','late_result','held_lock','mint_fault','claim_fault'] as $scenario) {
    $reset();
    $readsBefore=MacServicesFaultStatement::$serviceOutputReads;
    if ($scenario==='mixed') {
        $p->prepare('INSERT INTO clients (id,tenant_id,suite_customer_id) VALUES (?,?,?)')->execute([21,2,westy_workflow_uuid()]);
        $p->prepare('INSERT INTO agents (id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence)
            SELECT ?,?,?,os_name,capabilities_json,agent_version,last_seen_at,presence FROM agents WHERE tenant_id=? AND id=?')->execute([21,2,21,1,3]);
        $p->prepare('INSERT INTO alerts (id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
            SELECT ?,?,l.rule_key,l.metric_key,l.instance,l.severity,l.status,l.opened_at,l.message FROM alerts l JOIN agents a ON a.id=l.agent_id
            WHERE a.tenant_id=? AND l.id=?')->execute([201,21,1,100]);
        $GLOBALS['CONFIG']['native_agent_management']['pilot_customers'][]=['tenant_id'=>2,'client_id'=>21];
    }
    $events=[];
    $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$events):?array {
        $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        if ($request['action']!=='status') $events[]=$request;
        return null;
    };
    if ($scenario==='mixed') {
        $other->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $other->beginTransaction();
        tenant_query($other,'SELECT COUNT(*) FROM westy_diag_sessions WHERE tenant_id=?',[1])->fetchColumn();
    }
    $queue=$intake();
    check($queue!==null && $readiness()===[],'pilot Mac is admitted with a fresh heartbeat');
    westy_queue_tick($p);
    $item=queue_item($queue);$sid=(int)$item['session_id'];
    $session=westy_diag_session_get($p,1,$sid);
    check($sid>0 && (int)$session['user_id']===(int)$queue['user_id'],'normal case belongs to the automatic queue owner');
    if ($scenario==='mixed') {
        $boundKey=str_replace('-','',westy_workflow_for_session($p,$sid)['id']);
        $input=json_decode(MP_NATIVE_MAC_SERVICES_PAYLOAD,true,8,JSON_THROW_ON_ERROR);
        foreach ([[1,bin2hex(random_bytes(16))],[2,$boundKey]] as [$requester,$key]) {
            check(denied(static fn()=>mp_active_tenant_write($p,1,
                static fn()=>mp_native_request($p,3,$requester,$key,$input,'',$sid))),'case mint refuses another identity or receipt key');
        }
    }
    if ($scenario==='no_receipt') $p->exec("CREATE TRIGGER mac_no_receipt BEFORE INSERT ON native_job_requests FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic receipt failure'");
    if ($scenario==='held_lock') {
        $other->beginTransaction();
        try {
            tenant_query($other,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND session_id=? FOR UPDATE',[1,$sid])->fetchColumn();
            westy_queue_tick($p);
            check(!tenant_query($p,'SELECT job_id FROM native_job_requests WHERE tenant_id=? AND agent_id=?',[1,3])->fetchColumn()
                && (int)westy_queue_tick_errors($p,$item)['failures']===0,'a busy workflow defers the first mint without spending a tick failure');
        } finally {$other->rollBack();}
    }
    try {
        if ($scenario==='mint_fault') $withFault('INSERT INTO native_job_requests','westy_mac_services_mint_error',static fn()=>westy_queue_tick($p));
        else westy_queue_tick($p);
    } finally {if ($scenario==='no_receipt') $p->exec('DROP TRIGGER mac_no_receipt');}
    $jobs=$p->prepare('SELECT j.* FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=?');
    $jobs->execute([1,3]);$rows=$jobs->fetchAll(PDO::FETCH_ASSOC);
    check(count($rows)===(in_array($scenario,['no_receipt','mint_fault'],true)?0:1),'exact job count for '.$scenario);
    if ($rows) {
        $job=$rows[0];$jid=(int)$job['id'];
        check($job['job_type']==='macos_operation' && $job['payload']==='{"schema":"milepost.native_job.v1","operation":"services","args":{},"timeout_seconds":30}'
            && $job['status']==='queued' && (int)$job['created_by_ai_staff_id']>0,'one canonical, polling, AI-stamped job');
        $receipt=tenant_query($p,'SELECT * FROM native_job_requests WHERE tenant_id=? AND agent_id=? AND job_id=?',[1,3,$jid])->fetch();
        check($receipt && (int)$receipt['requested_by']===(int)$queue['user_id'] && (int)$receipt['client_id']===1
            && $receipt['payload_sha256']===hash('sha256',$job['payload']),'native receipt belongs to the case owner and exact bytes');
        $marker=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_mac_services_check' AND detail=?");
        $marker->execute([1,3,'session='.$sid.' job='.$jid]);
        check((int)$marker->fetchColumn()===1,'one case/job audit link');
        if ($scenario==='mixed') {
            $tryLiveClose=static function()use($p,$sid):bool {
                try {westy_diag_session_close($p,1,$sid,'aborted',null);}
                catch (TypeError $e) {return $e->getMessage()==='synthetic-private-error-detail';}
                return false;
            };
            $refused=$withCloseFault($tryLiveClose);
            check($refused && westy_diag_session_get($p,1,$sid)['status']==='active',
                'a broken route lookup cannot close a case with a live native receipt');
            $beforeClose=westy_diag_session_get($p,1,$sid);
            $p->beginTransaction();
            try {
                check($withCloseFault($tryLiveClose) && $p->inTransaction(),'refusal preserves the caller transaction');
                $jobs->execute([1,3]);
                check(westy_diag_session_get($p,1,$sid)===$beforeClose && $jobs->fetch(PDO::FETCH_ASSOC)===$job
                    && tenant_query($p,'SELECT * FROM native_job_requests WHERE tenant_id=? AND job_id=?',[1,$jid])->fetch()===$receipt,
                    'the caller can still read the unchanged session, job and receipt before rollback');
            } finally {
                check($p->rollBack(),'the caller can roll back cleanly after the refused close');
            }
            try {
                check(westy_diag_session_close($other,1,$sid,'aborted',null,'escalation:stopped'),'early handoff closes the case even when its caller has an older snapshot');
                $retired=tenant_query($other,"SELECT j.status,r.canceled_at FROM native_job_requests r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
                    WHERE r.tenant_id=? AND r.job_id=? FOR UPDATE",[1,$jid])->fetch();
                check($retired && $retired['status']==='expired' && $retired['canceled_at']!==null,'job and receipt retire inside the case close');
            } finally {$other->rollBack();}
            $jobs->execute([1,3]);
            check($jobs->fetch()['status']==='queued' && westy_diag_session_get($p,1,$sid)['status']==='active'
                && tenant_query($p,'SELECT canceled_at FROM native_job_requests WHERE tenant_id=? AND job_id=?',[1,$jid])->fetchColumn()===null,'rollback restores all three rows together');
        }
        westy_queue_tick($p);$jobs->execute([1,3]);
        check(count($jobs->fetchAll())===1,'another tick while queued cannot mint a second job');
        if ($scenario==='demoted') $p->exec("UPDATE users SET role='viewer' WHERE tenant_id=1 AND id=1");
        if ($scenario==='pilot_removed') $GLOBALS['CONFIG']['native_agent_management']['pilot_customers']=[];
        if (in_array($scenario,['lost_link','lost_unstamped_link'],true)) {
            $p->prepare("DELETE FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_mac_services_check' AND detail=?")
                ->execute([1,3,'session='.$sid.' job='.$jid]);
            if ($scenario==='lost_unstamped_link') $p->prepare('UPDATE jobs j JOIN agents a ON a.id=j.agent_id SET j.created_by_ai_staff_id=NULL WHERE a.tenant_id=? AND j.id=?')->execute([1,$jid]);
        }
        if ($scenario==='expired') tenant_query($p,'UPDATE native_job_requests SET expires_at=NOW()-INTERVAL 1 SECOND WHERE tenant_id=? AND job_id=?',[1,$jid]);
        if ($scenario==='tenant_stop') mp_active_tenant_write($p,1,static function()use($p):void{
            $state=westy_intake_state($p,true);
            westy_intake_update($p,$state['revision'],$state['after_alert_id'],true,1);
        });
        if ($scenario==='queue_stop') {
            westy_queue_control($p,$queue['id'],1,'admin','stop');
            $jobs->execute([1,3]);
            check(westy_diag_session_get($p,1,$sid)['status']==='active' && $jobs->fetch()['status']==='expired'
                && tenant_query($p,'SELECT canceled_at FROM native_job_requests WHERE tenant_id=? AND job_id=?',[1,$jid])->fetchColumn()!==null,
                'Stop retires the receipt and job before the case close');
            $p->beginTransaction();
            try {
                check($withCloseFault(static fn()=>westy_diag_session_close($p,1,$sid,'aborted',null,'escalation:stopped'))
                    && westy_diag_session_get($p,1,$sid)['status']==='aborted','the case closes despite a broken lookup after Stop');
            } finally {$p->rollBack();} // The normal Stop tick below still closes the case itself.
        }
        if ($scenario==='client_off') {
            require_once $root.'/lib/client_autonomy.php';
            $previous=[$_SERVER['REQUEST_METHOD']??null,$_POST,$GLOBALS['s1_fixture_user']??null];
            try {
                $_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'synthetic-s1-csrf'];
                $GLOBALS['s1_fixture_user']=tenant_query($p,'SELECT * FROM users WHERE tenant_id=? AND id=?',[1,1])->fetch();
                $policy=client_autonomy_westy_off($p,1);
                check($policy['level_c0']==='auto' && client_autonomy_westy_summary($p,1,$policy)['state']==='off',
                    'the real client switch is off even with read-only diagnostics enabled');
            } finally {[$_SERVER['REQUEST_METHOD'],$_POST,$GLOBALS['s1_fixture_user']]=$previous;}
        }
        if ($scenario==='client_c0_off') {
            check(tenant_query($p,"UPDATE client_autonomy_policies SET level_c0='off' WHERE tenant_id=? AND client_id=?",[1,1])->rowCount()===1,'client C0 switched off');
        }
        if ($scenario==='alert_cleared') $p->exec("UPDATE alerts SET status='resolved' WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
        if (in_array($scenario,['tenant_stop','client_off','client_c0_off','queue_stop','alert_cleared'],true)) {
            check(!mp_active_tenant_write($p,1,static fn()=>mp_native_claim_allowed($p,$agent(),$job)),'claim is refused before the next driver tick for '.$scenario);
            westy_queue_tick($p);$jobs->execute([1,3]);
            check($jobs->fetch()['status']==='expired' && tenant_query($p,'SELECT canceled_at FROM native_job_requests WHERE tenant_id=? AND job_id=?',[1,$jid])->fetchColumn()!==null,
                'case end alone expires the queued job and cancels its receipt before any claim for '.$scenario);
        }
        if (in_array($scenario,['claim_deadline','late_poll'],true)) tenant_query($p,'UPDATE native_job_requests SET created_at=NOW()-INTERVAL 300 SECOND WHERE tenant_id=? AND job_id=?',[1,$jid]);
        if ($scenario==='held_lock') {
            $other->beginTransaction();
            try {
                // Interrupt the raw close immediately before its first shared session read.
                $statements=$p->getAttribute(PDO::ATTR_STATEMENT_CLASS);
                $p->beginTransaction();
                try {
                    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MacServicesFaultStatement::class,['FROM westy_diag_sessions WHERE id = ? AND tenant_id = ? FOR SHARE']]);
                    $interrupted=false;
                    try {westy_diag_session_close($p,1,$sid,'aborted',null);}
                    catch (TypeError $e) {$interrupted=$e->getMessage()==='synthetic-private-error-detail';}
                    $probe=$other->prepare('SELECT id FROM tenants WHERE id=? FOR SHARE NOWAIT');
                    $lockError=0;
                    try {$probe->execute([1]);}
                    catch (PDOException $e) {$lockError=(int)($e->errorInfo[1]??0);}
                    check($interrupted && $lockError===3572,'raw close already holds the exclusive tenant lock before locking the session');
                } finally {$p->setAttribute(PDO::ATTR_STATEMENT_CLASS,$statements);$p->rollBack();}
                tenant_query($other,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND session_id=? FOR UPDATE',[1,$sid])->fetchColumn();
                check(!mp_active_tenant_write($p,1,static fn()=>mp_native_claim_or_expire($p,$agent(),$job)),'held workflow lock defers a poll');
                westy_queue_tick($p);$jobs->execute([1,3]);
                check($jobs->fetch()['status']==='queued' && (int)westy_queue_tick_errors($p,$item)['failures']===0,'3572 preserves the job and tick error budget');
                tenant_query($other,'SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND id=? FOR UPDATE',[1,$item['id']])->fetchColumn();
                $wait=(int)$p->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
                $log=$root.'/close-lock-wait.log';$previousLog=ini_set('error_log',$log);
                try {
                    $p->exec('SET SESSION innodb_lock_wait_timeout=1');
                    $p->beginTransaction();
                    $lockError=0;
                    try {westy_diag_session_close($p,1,$sid,'aborted',null);}
                    catch (PDOException $e) {$lockError=(int)($e->errorInfo[1]??0);}
                    check($lockError===1205 && (!is_file($log) || !str_contains(file_get_contents($log),'westy_mac_services_close_lookup_error')),
                        'a route lock timeout refuses the live close without logging a lookup fault');
                } finally {
                    if ($p->inTransaction()) $p->rollBack();
                    $p->exec('SET SESSION innodb_lock_wait_timeout='.$wait);
                    ini_set('error_log',$previousLog);
                }
            } finally {$other->rollBack();}
        }
        if ($scenario==='time_limit') {
            tenant_query($p,'UPDATE westy_alert_queue_items SET started_at=UTC_TIMESTAMP()-INTERVAL 3 HOUR WHERE tenant_id=? AND id=?',[1,$item['id']]);
        } elseif ($scenario!=='claim_deadline') {
            if (in_array($scenario,['mixed','demoted'],true)) {
                $reply=$poll();$allowed=isset($reply['job']);
                check($reply['ok']===true && array_key_exists('job',$reply) && ($scenario==='mixed'
                    ? (int)$reply['job']['id']===$jid && $reply['job']['payload']===$job['payload'] : $reply['job']===null),'real agent GET honors the current case owner');
            } else {
                $claim=static fn()=>mp_active_tenant_write($p,1,static fn()=>mp_native_claim_or_expire($p,$agent(),$job));
                $allowed=$scenario==='claim_fault'?$withFault('log.detail AS case_link','westy_mac_services_claim_error',$claim):$claim();
            }
            check($allowed===!in_array($scenario,['expired','demoted','pilot_removed','lost_link','lost_unstamped_link','claim_fault',
                'tenant_stop','client_off','client_c0_off','queue_stop','alert_cleared','late_poll'],true),'native claim rechecks receipt, pilot, case and role for '.$scenario);
            if ($allowed) {
                if ($scenario!=='mixed') $p->prepare("UPDATE jobs j JOIN agents a ON a.id=j.agent_id SET j.status='running',j.picked_at=NOW() WHERE a.tenant_id=? AND j.id=?")->execute([1,$jid]);
                $jobs->execute([1,3]);check($jobs->fetch()['status']==='running','allowed job reached running');
                $bytes=$scenario==='garbage'?'synthetic invalid row':"- 3 synthetic.service\n- 4 com.apple.example\nPrivate unparsed text";
                if (in_array($scenario,['result_deadline','late_result'],true)) {
                    tenant_query($p,'UPDATE native_job_requests SET created_at=NOW()-INTERVAL 181 SECOND WHERE tenant_id=? AND job_id=?',[1,$jid]);
                    $p->prepare('UPDATE jobs j JOIN agents a ON a.id=j.agent_id SET j.picked_at=NOW()-INTERVAL 180 SECOND WHERE a.tenant_id=? AND j.id=?')->execute([1,$jid]);
                    if ($scenario==='late_result') check(mp_native_result($p,$agent(),$jid,'done',0,$bytes)===false,'late native POST is refused even before the timeout tick');
                } else check(mp_native_result($p,$agent(),$jid,$scenario==='error'?'error':'done',$scenario==='error'?1:0,$bytes)===true,
                    'native result reader accepts the bound agent and receipt');
                if ($scenario==='demoted_before_send') westy_queue_tick($p);
                if (in_array($scenario,['demoted_after_result','demoted_before_send'],true)) $p->exec("UPDATE users SET role='viewer' WHERE tenant_id=1 AND id=1");
                if ($scenario==='completed_by_deadline') {
                    // A late driver tick still reads a result received before the two-hour case deadline.
                    tenant_query($p,'UPDATE westy_alert_queue_items SET started_at=UTC_TIMESTAMP()-INTERVAL 121 MINUTE WHERE tenant_id=? AND id=?',[1,$item['id']]);
                    tenant_query($p,"UPDATE native_job_requests r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
                        SET r.created_at=NOW()-INTERVAL 598 SECOND,j.picked_at=NOW()-INTERVAL 299 SECOND,j.finished_at=NOW()-INTERVAL 120 SECOND
                        WHERE r.tenant_id=? AND r.job_id=?",[1,$jid]);
                }
            } else {
                $jobs->execute([1,3]);check($jobs->fetch()['status']==='expired','refused native claim expires the actual job');
            }
        }
    }
    $shortTimeout=in_array($scenario,['claim_deadline','result_deadline','late_poll','late_result'],true);
    if ($shortTimeout) {
        $p->exec("INSERT INTO alerts (id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
            SELECT 202,agent_id,'cpu','cpu','',severity,'open',UTC_TIMESTAMP(),'Synthetic next case' FROM alerts
            WHERE id=1 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
        $GLOBALS['queue_online']=true;
        westy_queue_tick($p);
        check(westy_queue_active($p)===null,'timed-out Mac releases its tenant on the timeout tick');
        $lock=diag_lock($p,'queue');
        check($lock!==null,'scheduler owns queue mutex for the following tick');
        try {westy_workflow_schedule_tick($p);} finally {diag_unlock($p,$lock);}
        $next=westy_queue_active($p);
        check($next && $next['id']!==$queue['id'] && (int)queue_item($next)['alert_id']===202,'following scheduler tick admits the other Windows case');
    } else for ($i=0;$i<5;++$i) westy_queue_tick($p);
    $actions=array_column($events,'action');
    check($actions===['claim','escalate'] && !$GLOBALS['queue_provider_requests'],'one claim then handoff, zero model calls for '.$scenario);
    check(!str_contains($events[1]['summary'],'Private') && westy_workflow_for_session($p,$sid)['remote_state']==='needs_human','ticket stays with a technician');
    $stopReasons=['demoted'=>'permission_changed','demoted_after_result'=>'permission_changed','demoted_before_send'=>'permission_changed',
        'tenant_stop'=>'policy_restricted','client_off'=>'policy_restricted','client_c0_off'=>'policy_restricted','queue_stop'=>'stopped','alert_cleared'=>'alert_resolved','time_limit'=>'time_limit'];
    if (isset($stopReasons[$scenario])) {
        check(MacServicesFaultStatement::$serviceOutputReads-$readsBefore===($scenario==='demoted_before_send'?1:0),'no service output is read after authority is withdrawn for '.$scenario);
        check(queue_item($queue)['reason']===$stopReasons[$scenario] && !str_contains($events[1]['summary'],'synthetic.service'),'stopped handoff withholds service findings for '.$scenario);
        if ($scenario==='demoted') check(westy_diag_session_get($p,1,$sid)['status']==='aborted' && $events[1]['summary']===westy_workflow_closed_summary($p,westy_workflow_for_session($p,$sid)),'demoted requester follows the normal stopped handoff');
    } elseif ($shortTimeout) {
        check(MacServicesFaultStatement::$serviceOutputReads===$readsBefore,'timeout never reads service output');
        check($events[1]['summary']==='The Mac did not answer the services read. A technician should check the computer.' && queue_item($queue)['reason']==='mac_no_answer','timeout has a distinct handoff and no service list');
    } else {
        $reason=match($scenario) {
            'mixed','completed_by_deadline','held_lock'=>'mac_services',
            'mint_fault','claim_fault'=>'mac_services_error',
            default=>'unreadable',
        };
        $summary=match($reason) {
            'mac_services'=>westy_mac_services_summary($bytes),
            'mac_services_error'=>westy_queue_reason($reason),
            default=>westy_case_verdict_sentence('unreadable'),
        };
        check($events[1]['summary']===$summary && westy_diag_session_get($p,1,$sid)['status']==='error','exact terminal handoff');
        $cause=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_session_closed' AND detail=?");
        $cause->execute([1,3,'session='.$sid.' cause=escalation:'.$reason]);
        check((int)$cause->fetchColumn()===1,'one close with the expected cause');
        $w=westy_workflow_for_session($p,$sid);
        $entry=tenant_query($p,"SELECT cause_code FROM westy_case_log_entries WHERE tenant_id=? AND case_id=? AND kind='escalate'",[1,$w['id']])->fetchColumn();
        check($entry==='escalation:'.$reason,'case log preserves the local handoff reason');
        if ($reason==='mac_services') check(queue_item($queue)['reason']==='mac_services' && MacServicesFaultStatement::$serviceOutputReads===$readsBefore+1,
            'one authorized result read and a distinct needs_human.mac_services outcome');
    }
    if ($shortTimeout || isset($stopReasons[$scenario]) && !in_array($scenario,['demoted_after_result','demoted_before_send'],true)) {
        $jobs->execute([1,3]);$ended=$jobs->fetch();
        check($ended['status']==='expired' && tenant_query($p,'SELECT canceled_at FROM native_job_requests WHERE tenant_id=? AND job_id=?',[1,$jid])->fetchColumn()!==null,'case end cancels receipt and expires job for '.$scenario);
        check(!mp_active_tenant_write($p,1,static fn()=>mp_native_claim_or_expire($p,$agent(),$job))
            && mp_native_result($p,$agent(),$jid,'done',0,'- 1 synthetic.late')===false,'ended case refuses later poll and output for '.$scenario);
    }
    $jobs->execute([1,3]);
    check(count($jobs->fetchAll())===count($rows) && $intake()===null,'no repeat job or later readmission');
    check(westy_retry_eligible($p,westy_workflow_for_session($p,$sid),queue_item($queue),time()+86400)==='handoff_decision',
        'the same workflow stays with the technician after the retry backoff');
    if ($scenario==='mixed') {
        $untouched=$p->prepare("SELECT l.status,(SELECT COUNT(*) FROM jobs j WHERE j.agent_id=a.id) AS jobs,
            (SELECT COUNT(*) FROM westy_alert_workflows w WHERE w.tenant_id=a.tenant_id AND w.agent_id=a.id) AS cases_opened,
            (SELECT COUNT(*) FROM native_job_requests r WHERE r.tenant_id=a.tenant_id AND r.agent_id=a.id) AS receipts
            FROM alerts l JOIN agents a ON a.id=l.agent_id WHERE a.tenant_id=? AND a.id=? AND l.id=?");
        $untouched->execute([2,21,201]);$foreign=$untouched->fetch();
        check($foreign && $foreign['status']==='open' && (int)$foreign['jobs']===0 && (int)$foreign['cases_opened']===0
            && (int)$foreign['receipts']===0,'a second pilot Mac in another tenant stays untouched through the successful handoff');
    }
}

$reset();
$queued=$intake();
check($queued!==null,'admitted before the competing operator job');
$operatorJob=mp_native_request($p,3,1,bin2hex(random_bytes(16)),['schema'=>'milepost.native_job.v1','operation'=>'services'],'');
westy_queue_tick($p);
$deferred=queue_item($queued);
check($deferred['status']==='deferred' && $deferred['reason']==='device_busy' && $deferred['session_id']===null,'a competing native job between intake and start defers the item');
$operatorQuery=$p->prepare('SELECT j.* FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND j.id=?');
$operatorQuery->execute([1,$operatorJob]);$operator=$operatorQuery->fetch();
check(mp_active_tenant_write($p,1,static fn()=>mp_native_claim_or_expire($p,$agent(),$operator)),'the independent operator retains the regular services claim');

foreach (['outside_pilot','windows','other_rule','version','capability','offline','old','closed','no_sponsor','cap','busy','running','other_tenant'] as $scenario) {
    $reset();
    if ($scenario==='outside_pilot') $GLOBALS['CONFIG']['native_agent_management']['pilot_customers']=[];
    if ($scenario==='windows') $p->exec("UPDATE agents SET os_name='Windows 11',agent_version='1.27.0',capabilities_json='[\"powershell_jobs\"]' WHERE tenant_id=1 AND id=3");
    if ($scenario==='other_rule') $p->exec("UPDATE alerts SET rule_key='cpu',metric_key='cpu' WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
    if ($scenario==='version') $p->exec("UPDATE agents SET agent_version='0.4.0' WHERE tenant_id=1 AND id=3");
    if ($scenario==='capability') $p->exec("UPDATE agents SET capabilities_json='[]' WHERE tenant_id=1 AND id=3");
    if ($scenario==='offline') $p->exec('UPDATE agents SET last_seen_at=NOW()-INTERVAL 1 HOUR WHERE tenant_id=1 AND id=3');
    if ($scenario==='old') $p->exec('UPDATE alerts SET opened_at=UTC_TIMESTAMP()-INTERVAL 7 DAY WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)');
    if ($scenario==='closed') $p->exec("UPDATE alerts SET status='resolved' WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
    if ($scenario==='no_sponsor') s1_fixture_sponsor($p,1,false);
    if ($scenario==='cap') $GLOBALS['CONFIG']['ai_staff']['caps']=['diagnose_only_tenant_day'=>0];
    if (in_array($scenario,['busy','running'],true)) {
        $otherJob=mp_native_request($p,3,1,bin2hex(random_bytes(16)),['schema'=>'milepost.native_job.v1','operation'=>'diagnostics'],'');
        if ($scenario==='running') $p->prepare("UPDATE jobs j JOIN agents a ON a.id=j.agent_id SET j.status='running' WHERE a.tenant_id=? AND j.id=?")->execute([1,$otherJob]);
    }
    if ($scenario==='other_tenant') {
        $p->exec("UPDATE alerts SET status='resolved' WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
        $p->prepare("INSERT INTO alerts (id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
            SELECT ?,?,l.rule_key,l.metric_key,l.instance,l.severity,'open',UTC_TIMESTAMP(),l.message
            FROM alerts l JOIN agents a ON a.id=l.agent_id WHERE a.tenant_id=? AND l.id=?")->execute([201,21,1,100]);
        $GLOBALS['CONFIG']['native_agent_management']['pilot_customers'][]=['tenant_id'=>2,'client_id'=>21];
    }
    if (in_array($scenario,['outside_pilot','windows','version','capability'],true)) check(in_array('unsupported_device',$readiness(),true),'unsupported reason '.$scenario);
    if (in_array($scenario,['busy','running'],true)) check(in_array('device_busy',$readiness(),true),'busy native job prevents admission');
    check($intake()===null,'no queue for '.$scenario);
    $q=$p->prepare("SELECT COUNT(*) FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND j.created_by_ai_staff_id IS NOT NULL");
    $q->execute([$scenario==='other_tenant'?2:1]);
    check((int)$q->fetchColumn()===0,'no Westy job for '.$scenario);
}
printf("Mac services automatic queue: %d assertions passed (%d including fixture).\n",$pass-$fixtureChecks,$pass);
