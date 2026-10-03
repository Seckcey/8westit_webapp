<?php
/** Included by the actual MySQL repair harness after its four real cessation receipts exist. */
declare(strict_types=1);
$newCustomer='77777777-7777-4777-8777-777777777777';
$p->exec('ALTER TABLE agents ADD COLUMN agent_uid CHAR(36) NULL');
$fixtureUid='88888888-8888-4888-8888-888888888888';
$p->prepare('UPDATE agents SET agent_uid=? WHERE id=1')->execute([$fixtureUid]);
$p->prepare('INSERT INTO clients(id,tenant_id,suite_customer_id) VALUES(12,1,?)')->execute([$newCustomer]);
$oldJobs=$p->query('SELECT * FROM jobs WHERE id BETWEEN 20001 AND 20004 ORDER BY id')->fetchAll();
$oldReceipts=$p->query('SELECT * FROM repair_reconciliations ORDER BY job_id')->fetchAll();
$p->exec('UPDATE agents SET client_id=12 WHERE id=1');
check(!closeout_released(20001),'unreviewed customer move cannot reuse historical exception');
check(denied(static fn()=>closeout_review(20001)),'write-time reconciliation stays original-owner only');
$moveTime=gmdate('Y-m-d H:i:s');
$detail='v1 operator=Frankie-confirmed from_client=1 to_client=12 worker=synthetic-test';
$p->prepare("INSERT INTO audit_log(tenant_id,agent_id,user_id,action,detail,created_at) VALUES(1,1,NULL,'customer_device_assignment_corrected',?,?)")->execute([$detail,$moveTime]);
$moveId=(int)$p->lastInsertId();
$move=['version'=>1,'tenant_id'=>1,'agent_id'=>1,'agent_uid_sha256'=>hash('sha256',$fixtureUid),'from_client_id'=>1,'to_client_id'=>12,'to_customer_id'=>$newCustomer,
 'audit_id'=>$moveId,'audit_at'=>$moveTime,'audit_action'=>'customer_device_assignment_corrected','audit_detail'=>$detail];
$movePath=$root.'/resources/repair_assignment_continuity_20261003.json';
file_put_contents($movePath,json_encode($move,JSON_THROW_ON_ERROR));
check(closeout_released(20001),'exact audited move preserves existing cessation fact');
$missingAudit=$move;$missingAudit['audit_id']=$moveId+100000;
file_put_contents($movePath,json_encode($missingAudit,JSON_THROW_ON_ERROR));check(!closeout_released(20001),'missing pinned assignment audit refuses');file_put_contents($movePath,json_encode($move,JSON_THROW_ON_ERROR));
$p->exec("UPDATE audit_log SET created_at=created_at+INTERVAL 1 SECOND WHERE id=$moveId");check(!closeout_released(20001),'changed assignment timestamp refuses');$p->prepare('UPDATE audit_log SET created_at=? WHERE id=?')->execute([$moveTime,$moveId]);
$p->exec("UPDATE agents SET agent_uid='99999999-9999-4999-8999-999999999999' WHERE id=1");check(!closeout_released(20001),'changed stable device identity refuses continuity');$p->prepare('UPDATE agents SET agent_uid=? WHERE id=1')->execute([$fixtureUid]);
$p->exec("UPDATE audit_log SET detail='changed' WHERE id=$moveId");check(!closeout_released(20001),'altered assignment audit refuses');$p->prepare('UPDATE audit_log SET detail=? WHERE id=?')->execute([$detail,$moveId]);
$p->exec("UPDATE audit_log SET user_id=1 WHERE id=$moveId");check(!closeout_released(20001),'different assignment authority refuses');$p->exec("UPDATE audit_log SET user_id=NULL WHERE id=$moveId");
$p->exec('UPDATE agents SET client_id=13 WHERE id=1');check(!closeout_released(20001),'different destination refuses');$p->exec('UPDATE agents SET client_id=12 WHERE id=1');
$p->exec("UPDATE clients SET suite_customer_id='changed' WHERE id=12");check(!closeout_released(20001),'destination customer identity change refuses');$p->prepare('UPDATE clients SET suite_customer_id=? WHERE id=12')->execute([$newCustomer]);
$p->exec("INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(1,1,'enroll_reattach','synthetic later generation')");$laterId=(int)$p->lastInsertId();check(!closeout_released(20001),'later enrollment generation requires review');$p->exec('DELETE FROM audit_log WHERE id='.$laterId);
foreach(['token_reset','archive','customer_device_assignment_corrected'] as $laterAction){
 $p->prepare('INSERT INTO audit_log(tenant_id,agent_id,user_id,action,detail) VALUES(1,1,1,?,?)')->execute([$laterAction,'synthetic actual lifecycle action']);$laterId=(int)$p->lastInsertId();
 check(!closeout_released(20001),'actual '.$laterAction.' lifecycle audit requires review');$p->exec('DELETE FROM audit_log WHERE id='.$laterId);
}
$p->exec("UPDATE jobs SET payload='changed' WHERE id=20001");check(!closeout_released(20001),'historical command tampering still refuses after move');$p->exec("UPDATE jobs SET payload='synthetic historical task 20001' WHERE id=20001");
$p->exec("UPDATE jobs SET output='unverified claim' WHERE id=20000");check(!closeout_released(20001),'altered cessation evidence refuses after move');$p->prepare('UPDATE jobs SET output=? WHERE id=20000')->execute([$proofOutput]);
$p->exec("UPDATE jobs SET status='error',exit_code=17,output='late actual result' WHERE id=20001");check(!closeout_released(20001),'late actual result supersedes unknown-result fact after move');$p->exec("UPDATE jobs SET status='expired',exit_code=NULL,output=NULL WHERE id=20001");
check(denied(static fn()=>closeout_review(20001)),'valid audited move never grants new reconciliation-write authority');
$savedReceiptTime=$p->query('SELECT created_at FROM repair_reconciliations WHERE job_id=20001')->fetchColumn();
$p->prepare('UPDATE repair_reconciliations SET created_at=? WHERE job_id=20001')->execute([gmdate('Y-m-d H:i:s',strtotime($moveTime.' UTC')+1)]);
check(!closeout_released(20001),'new receipt after move cannot borrow historical continuity');$p->prepare('UPDATE repair_reconciliations SET created_at=? WHERE job_id=20001')->execute([$savedReceiptTime]);
// New commands still get immutable current-customer receipts; old receipts cannot cross the move.
$GLOBALS['CONFIG']['repair_execution']['enabled']=true;
$newJob=mp_job_insert($p,1,1,'powershell','synthetic current customer operation');
$newReceipt=$p->query('SELECT * FROM repair_executions WHERE job_id='.$newJob)->fetch();
check((int)$newReceipt['client_id']===12&&$newReceipt['customer_id']===$newCustomer,'new receipt binds current customer only');
check(denied(static fn()=>mp_job_insert(db(),1,1,'cmd','competing operation')),'current unsettled owner still blocks new admission');
$p->prepare('UPDATE repair_executions SET client_id=1,customer_id=? WHERE job_id=?')->execute([$customer,$newJob]);
$p->beginTransaction();check(!repair_execution_claim($p,$newJob,1),'old customer authority cannot deliver after historical recognition');$p->commit();
$refusal=$p->query('SELECT delivered_at,refused_at FROM repair_executions WHERE job_id='.$newJob)->fetch();check($refusal['delivered_at']===null&&$refusal['refused_at']!==null,'old customer claim refusal remains durable without delivery');
$freshJob=mp_job_insert($p,1,1,'powershell','synthetic freshly authorized current customer operation');
$p->beginTransaction();check(repair_execution_claim($p,$freshJob,1),'fresh current-customer receipt still follows canonical claim');$p->commit();
$p->exec("UPDATE jobs SET status='expired',picked_at=UTC_TIMESTAMP() WHERE id=$freshJob");
check(denied(static fn()=>mp_job_insert(db(),1,1,'cmd','unknown current timeout')),'delivered current timeout is never released by historical exception');
$p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE id=$freshJob");
check($p->query('SELECT * FROM jobs WHERE id BETWEEN 20001 AND 20004 ORDER BY id')->fetchAll()===$oldJobs,'all original historical job rows preserved');
check($p->query('SELECT * FROM repair_reconciliations ORDER BY job_id')->fetchAll()===$oldReceipts,'all original cessation receipts and fingerprints preserved');
$p->exec('UPDATE agents SET client_id=1 WHERE id=1');
unlink($movePath);
