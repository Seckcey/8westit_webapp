<?php
/**
 * Manual operator CLI; never install a recurring schedule for access changes.
 * EC2 usage: php /srv/8west/apps/milepost/current/cron/customer_subject_access.php --action=...
 * Plan by default. Applying requires the hash of the reviewed current plan.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/tenancy.php';
require_once __DIR__.'/../lib/customer_access_operator.php';
try {
    $options=[];
    foreach(array_slice($argv,1) as $argument){
        if(!preg_match('/\A--([a-z-]+)=(.*)\z/D',$argument,$match) || isset($options[$match[1]]))throw new InvalidArgumentException('Use unique --name=value options');
        $options[$match[1]]=$match[2];
    }
    $expected=['action','provider','customer','subject','session-version','identity-tenant','identity-role','customer-role','actor-user-id','reason'];
    $keys=array_keys($options);$allowed=[...$expected,'apply-plan'];
    if(array_diff($expected,$keys) || array_diff($keys,$allowed) || preg_match('/\A[1-9][0-9]{0,9}\z/D',$options['actor-user-id'])!==1)
        throw new InvalidArgumentException('Required: --action=grant|revoke --provider=SLUG --customer=UUID --subject=tNuN --session-version=N.N --identity-tenant=SLUG --identity-role=ROLE --customer-role=client_owner|client_admin|client_staff|client_viewer --actor-user-id=N --reason=TEXT; optional --apply-plan=SHA256');
    $request=['action'=>$options['action'],'provider_slug'=>$options['provider'],'customer_id'=>$options['customer'],'subject'=>$options['subject'],
        'session_version'=>$options['session-version'],'identity_tenant_slug'=>$options['identity-tenant'],'identity_role'=>$options['identity-role'],
        'customer_role'=>$options['customer-role'],'actor_user_id'=>(int)$options['actor-user-id'],'reason'=>$options['reason']];
    $result=isset($options['apply-plan'])?mp_ca_apply(db(),$request,$options['apply-plan']):mp_ca_plan(db(),$request);
    echo json_encode(['ok'=>true,'mode'=>isset($options['apply-plan'])?'applied':'plan','result'=>$result],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
} catch(Throwable $error){fwrite(STDERR,json_encode(['ok'=>false,'error'=>$error instanceof PDOException?'Customer access storage unavailable':$error->getMessage()],JSON_THROW_ON_ERROR)."\n");exit(1);}
