<?php
/**
 * Simple Westy Companion sign-in (Frank's ruling, 2026-11-15): any employee may sign in on any
 * computer of their own company with no per-device invite, a viewer may sign in and chat but never
 * act, another company's computer is refused with a plain reason, and the anti-hijack checks hold.
 */
declare(strict_types=1);
require __DIR__.'/desktop_sessions_mysql_test.php';
$why=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
$windowsSession=20;
$fresh=static function()use($p,&$windowsSession):array{
    // Keep these synthetic pairings under the per-computer pairing rate limit.
    $p->exec('UPDATE desktop_interactive_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE');
    $windowsSession++;
    return desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001',
        'logon_sid'=>'S-1-5-5-9-'.$windowsSession,'windows_session'=>$windowsSession,'companion_version'=>'0.1.0']);
};
$as=static fn(array $actor)=>static fn(string $action,array $input)=>desktop_service_dispatch($p,['action'=>$action,'scope'=>$actor,'input'=>$input]);
$row=static function(string $id)use($p):array{$q=$p->prepare('SELECT * FROM desktop_interactive_sessions WHERE session_id=?');$q->execute([$id]);return $q->fetch();};
tenant_bind(1);

// Staff: every computer of their own company, with no invite. This schema has no invite table at
// all, so any lookup there would fail the test.
dx_check($p->query("SHOW TABLES LIKE 'customer_device_access'")->fetchColumn()===false,'no per-device invite table exists in this fixture');
$staff=array_replace($scope,['subject'=>'t10u13','role'=>'client_staff']);$staffSvc=$as($staff);
$staffPair=$fresh();
$preview=$staffSvc('preview',['session_id'=>$staffPair['pairing_id']]);
dx_check($preview['device_name']==='Synthetic PC'&&$preview['state']==='pairing'&&$row($staffPair['pairing_id'])['actor_scope_json']===null,
    'the sign-in page can name the computer before anyone approves, without claiming the pairing');
dx_check($staffSvc('bind',['session_id'=>$staffPair['pairing_id']])['state']==='paired','staff sign in on an own-company computer without an invite');
$staffTask=$staffSvc('start',array_replace($start,['session_id'=>$staffPair['pairing_id'],'request_key'=>bin2hex(random_bytes(16))]));
dx_check($staffTask['state']==='consent_pending','staff get full use: a computer task can start, still behind local consent');
$staffSvc('stop',['session_id'=>$staffPair['pairing_id'],'task_id'=>$staffTask['task_id']]);

// Anti-hijack: the first person to sign in owns the pairing; a coworker cannot take it over.
dx_check($why(fn()=>$svc('bind',['session_id'=>$staffPair['pairing_id']]))==='pairing_already_used','a coworker cannot take over a pairing someone already signed in on');
dx_check($why(fn()=>$svc('state',['session_id'=>$staffPair['pairing_id']]))==='actor_unavailable','a coworker cannot read another person\'s pairing');
dx_check($why(fn()=>$svc('preview',['session_id'=>$staffPair['pairing_id']]))==='pairing_already_used','a coworker previewing a used pairing is told it is taken');
$ownPreview=$staffSvc('preview',['session_id'=>$staffPair['pairing_id']]);
dx_check($ownPreview['state']==='stopped'&&$ownPreview['device_name']==='Synthetic PC','the person signed in on it can still preview it after their task stopped');

// Viewer: sign in and chat only.
$viewer=array_replace($scope,['subject'=>'t10u13','role'=>'client_viewer']);$viewerSvc=$as($viewer);
$viewerPair=$fresh();$vid=$viewerPair['pairing_id'];
dx_check($viewerSvc('preview',['session_id'=>$vid])['device_name']==='Synthetic PC','a viewer can see which computer they are signing in on');
dx_check($viewerSvc('bind',['session_id'=>$vid])['state']==='paired','a viewer can sign in to Westy Companion');
dx_check($viewerSvc('state',['session_id'=>$vid])['session_id']===$vid,'a viewer keeps the connection state the chat needs');
$task=['session_id'=>$vid,'task_id'=>str_repeat('a',32),'request_key'=>str_repeat('b',32)];
foreach([
    'start'=>array_replace($start,['session_id'=>$vid,'request_key'=>str_repeat('9',32)]),
    'start_auto'=>array_replace($start,['session_id'=>$vid,'request_key'=>str_repeat('8',32)]),
    'observe'=>$task,'windows'=>$task,'observation'=>$task,
    'select'=>$task+['inventory_id'=>str_repeat('c',32),'window'=>'1','process_id'=>1],
    'launch'=>$task+['inventory_id'=>str_repeat('c',32),'application'=>'notepad','arguments'=>[]],
    'action'=>$task+['action'=>['kind'=>'focus']],
    'cua'=>$task+['method'=>'click','params_json'=>'{}'],
    'control_start'=>[],'control_activate'=>[],'control_result'=>[],'control_cancel'=>[],
] as $action=>$input)
    dx_check($why(fn()=>$viewerSvc($action,$input))==='read_only','a viewer cannot act on the computer: '.$action);
dx_check($row($vid)['task_id']===null,'refused viewer requests leave no task behind');
$viewerRow=$row($vid);
foreach([[true,true],[false,true],[false,false]] as [$control,$screen])
    dx_check($why(fn()=>desktop_transaction($p,fn()=>desktop_authority($p,$viewerRow,$control,$screen)))==='read_only',
        'a viewer pairing carries no screen, control or tool authority, even directly');
dx_check((int)desktop_transaction($p,fn()=>desktop_authority($p,$viewerRow,false,null))['id']===1,'a viewer pairing keeps presence and renewal authority');
dx_check($viewerSvc('sign_out',['session_id'=>$vid])['state']==='revoked','a viewer can sign out');

// Another company's computer: a plain reason, never the other company's name, and nothing changes.
$otherCompany=array_replace($scope,['customer_id'=>$uuid(11),'identity_tenant_slug'=>'beta']);$otherSvc=$as($otherCompany);
$foreign=$fresh();
dx_check($why(fn()=>$otherSvc('bind',['session_id'=>$foreign['pairing_id']]))==='wrong_company','another company\'s employee is told the computer belongs to a different company');
dx_check($why(fn()=>$otherSvc('preview',['session_id'=>$foreign['pairing_id']]))==='wrong_company','the preview tells another company the same, naming nothing');
dx_check($row($foreign['pairing_id'])['state']==='pairing'&&$row($foreign['pairing_id'])['actor_scope_json']===null,'the refused bind leaves the pairing unused');
dx_check($why(fn()=>$otherSvc('state',['session_id'=>$foreign['pairing_id']]))==='session_unavailable','other actions still treat another company\'s pairing as missing');
dx_check($why(fn()=>$otherSvc('bind',['session_id'=>str_repeat('7',32)]))==='session_unavailable','a pairing that does not exist is not reported as another company\'s');
dx_check($svc('bind',['session_id'=>$foreign['pairing_id']])['state']==='paired','the computer\'s own company can still sign in on it');
dx_check($why(fn()=>$otherSvc('bind',['session_id'=>$foreign['pairing_id']]))==='session_unavailable','a pairing already in use tells another company nothing');
$unused=$fresh();tenant_unbind();
dx_check(tenant_scope(2,fn()=>desktop_pairing_other_company($p,$unused['pairing_id'],2,20))===false,'another provider never learns a pairing exists');
tenant_bind(1);
$p->exec('UPDATE agents SET client_id=11 WHERE id=1');
dx_check($why(fn()=>$svc('state',['session_id'=>$foreign['pairing_id']]))!==null,'a computer moved to another company ends the earlier company\'s pairing');
$p->exec('UPDATE agents SET client_id=10 WHERE id=1');

// Revocation still ends a staff sign-in at the next check.
$live=$fresh();$staffSvc('bind',['session_id'=>$live['pairing_id']]);
dx_feed(['t10u12'=>'1.1','t10u13'=>'2.1']);
dx_check($why(fn()=>$staffSvc('state',['session_id'=>$live['pairing_id']]))!==null,'a revoked staff sign-in is refused at the next check');
dx_feed();
echo "PASS $checks simple Companion sign-in assertions\n";
