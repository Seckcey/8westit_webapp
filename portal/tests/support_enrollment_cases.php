<?php
/** Real customer transactions with an injected inbox boundary and lost-write faults. */
declare(strict_types=1);
require_once $libDir . '/support_enrollment.php';
$enrollmentRows=[]; $failEnrollmentSave=false;
function support_enrollment_locked(array $config,callable $operation): mixed { return $operation(); }
function support_enrollment_read(array $config,string $id): array {
    global $enrollmentRows;
    if (!isset($enrollmentRows[$id])) throw new RuntimeException('missing');
    return $enrollmentRows[$id];
}
function support_enrollment_save(array $config,array $row): void {
    global $enrollmentRows,$failEnrollmentSave;
    if ($failEnrollmentSave && $row['review']['state']==='created') { $failEnrollmentSave=false; throw new RuntimeException('lost acknowledgment'); }
    $enrollmentRows[$row['id']]=$row;
}
function support_test_refused(callable $operation): bool { try {$operation();return false;} catch(Throwable) {return true;} }
$signer=static fn(string $context,string $bytes): string => hash('sha256',$context.$bytes);
$admin=['id'=>901,'tenant_id'=>1,'role'=>'admin'];
$id=str_repeat('a',64);
$enrollmentRows[$id]=['schema_version'=>1,'id'=>$id,'provider'=>'8west','business'=>'Enrollment Fixture','name'=>'Fixture Owner',
    'email'=>'fixture@example.invalid','fingerprint'=>str_repeat('b',64),'review'=>['state'=>'pending']];
$run=static fn(callable $callback) => tenant_scope(1,$callback);
$planned=$run(fn()=>mp_support_enrollment_plan($pdo,[],1,$admin,$id,'enrollment-fixture',$signer));
operator_check($enrollmentRows[$id]['review']['state']==='pending','enrollment planning creates no customer or review outcome');
$count=(int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
$tampered=$planned; $tampered['customer_plan']['owner_invite_email']='attacker@example.invalid';
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_apply($pdo,[],1,$admin,$tampered,$signer))), 'changed approved contact refused');
operator_check(tenant_scope(2,fn()=>support_test_refused(fn()=>mp_support_enrollment_plan($pdo,[],2,['id'=>902,'tenant_id'=>2,'role'=>'admin'],$id,'stolen',$signer))), 'another MSP admin cannot claim 8west enrollment');
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_plan($pdo,[],1,['id'=>903,'tenant_id'=>1,'role'=>'tech'],$id,'stolen',$signer))), 'technician cannot approve enrollment');
$failEnrollmentSave=true;
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_apply($pdo,[],1,$admin,$planned,$signer))), 'lost final queue write is surfaced');
operator_check((int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn()===$count+1 && $enrollmentRows[$id]['review']['state']==='creating','database commit survives ambiguous queue acknowledgment');
$recovered=$run(fn()=>mp_support_enrollment_resume($pdo,[],1,$admin,$id));
operator_check(is_array($recovered) && $enrollmentRows[$id]['review']['state']==='created','exact binding and histories recover committed customer');
$again=$run(fn()=>mp_support_enrollment_apply($pdo,[],1,$admin,$planned,$signer));
operator_check($again===$recovered && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn()===$count+1,'repeated approval reuses exact customer');
$q=$pdo->prepare('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id=?');$q->execute([$recovered['customer_id']]);
operator_check((int)$q->fetchColumn()===1,'one identity outbox event after retries');
$q=$pdo->prepare('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id=?');$q->execute([$recovered['customer_id']]);
operator_check((int)$q->fetchColumn()===1,'one Safeharbor outbox event after retries');
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_decline($pdo,[],1,$admin,$id))),'cannot decline after creation');
$id2=str_repeat('c',64);$enrollmentRows[$id2]=array_replace($enrollmentRows[$id],['id'=>$id2,'business'=>'Enrollment Rollback','review'=>['state'=>'pending']]);
$plan2=$run(fn()=>mp_support_enrollment_plan($pdo,[],1,$admin,$id2,'enrollment-rollback',$signer));
$pdo->exec("CREATE TRIGGER enrollment_fail BEFORE INSERT ON managed_customer_identity_outbox BEGIN SELECT RAISE(ABORT,'synthetic'); END");
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_apply($pdo,[],1,$admin,$plan2,$signer))), 'identity outbox failure aborts approval');
$pdo->exec('DROP TRIGGER enrollment_fail');
operator_check((int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn()===$count+1,'outbox failure rolls back customer');
operator_check($run(fn()=>mp_support_enrollment_resume($pdo,[],1,$admin,$id2))===null && $enrollmentRows[$id2]['review']['state']==='pending','rolled-back attempt returns to fresh review');
$run(fn()=>mp_support_enrollment_decline($pdo,[],1,$admin,$id2));
operator_check($enrollmentRows[$id2]['review']['state']==='declined','decline records review without customer creation');
operator_check($run(fn()=>support_test_refused(fn()=>mp_support_enrollment_apply($pdo,[],1,$admin,$plan2,$signer))), 'declined request cannot be replayed into a customer');
