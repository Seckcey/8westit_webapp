<?php
/** Synthetic gallery evidence only, loaded in the gallery's private copied portal. */
declare(strict_types=1);
if(!defined('MP_SCRIPT_RUN_GALLERY_COPY')||MP_SCRIPT_RUN_GALLERY_COPY!==true){http_response_code(404);exit;}
require_once __DIR__.'/../lib/script_run_web.php';
$user=script_run_web_user();
if(($_COOKIE['mp_gallery_dataset']??'')!=='approvals_done'){http_response_code(400);exit('wrong dataset');}
$pdo=db();
if((int)$pdo->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()>0)exit('already seeded');
$query=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND client_id=? AND is_archived=0 ORDER BY id');
$query->execute([1,10]);$agents=$query->fetchAll(PDO::FETCH_ASSOC);
$windows=array_values(array_filter($agents,static fn(array $a):bool=>mp_agent_job_decision($a,'powershell')['ok']));
$other=array_values(array_filter($agents,static fn(array $a):bool=>!mp_agent_job_decision($a,'powershell')['ok']));
if(count($windows)<3||!$other)throw new RuntimeException('gallery needs three compatible computers and one incompatible computer');
$ids=array_map('intval',array_column(array_merge(array_slice($windows,0,3),array_slice($other,0,1)),'id'));
$now=gmdate('Y-m-d H:i:s');$sent=gmdate('Y-m-d H:i:s',time()-30);$slot=gmdate('Y-m-d H:i:s',time()+330);
for($case=1;$case<=5;$case++){
    $review=script_run_prepare($pdo,(int)$user['id'],3,10,$ids,script_run_options([]));
    $id=script_run_create($pdo,(int)$user['id'],$review['key'],$review['hash'],$review);
    if($id!==$case)throw new RuntimeException('gallery run IDs changed');
    $rows=tenant_query($pdo,'SELECT * FROM script_run_targets WHERE tenant_id=? AND run_id=? ORDER BY agent_id',[1,$id])->fetchAll(PDO::FETCH_ASSOC);
    $eligible=array_values(array_filter($rows,static fn(array $t):bool=>$t['state']==='pending'));
    foreach($eligible as $i=>$target){
        $state=match($case){
            1=>['succeeded','sent','pending'][$i], 2=>['failed','unknown','pending'][$i],
            3=>['succeeded','failed','unknown'][$i], 4=>'pending', 5=>$i===0?'succeeded':'pending',
        };
        $reason=$state==='pending'?($case===4?'script_version_changed':($case===1?'computer_busy':'')):($state==='unknown'?'result_timeout':'');
        $job=null;$exit=$state==='succeeded'?0:($state==='failed'?1:null);
        if($state!=='pending'){
            $q=$pdo->prepare('INSERT INTO jobs(agent_id,created_by,job_type,payload,status,script_run_id,picked_at,exit_code,output,created_at)
                VALUES(?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$target['agent_id'],1,'powershell',$review['script']['script_body'],$state==='sent'?'running':($state==='unknown'?'expired':($exit===0?'done':'error')),
                $id,$sent,$exit,"Synthetic result only.\n<script>window.scriptRunUnsafe = true;</script>\n".str_repeat('long output ',40),$sent]);
            $job=(int)$pdo->lastInsertId();
        }
        $pdo->prepare('UPDATE script_run_targets SET state=?,reason_code=?,job_id=?,exit_code=?,sent_at=?,slot_expires_at=?,result_received_at=?,finished_at=? WHERE tenant_id=? AND run_id=? AND agent_id=?')
            ->execute([$state,$reason,$job,$exit,$job?$sent:null,$state==='sent'?$slot:null,
                in_array($state,['succeeded','failed'],true)?$now:null,in_array($state,['succeeded','failed','unknown'],true)?$now:null,1,$id,$target['agent_id']]);
    }
    if($case===2)$pdo->prepare("UPDATE script_runs SET paused_at=?,pause_reason='outcome_threshold',resume_sample_floor=5 WHERE tenant_id=1 AND id=?")->execute([$now,$id]);
    if($case===3)$pdo->prepare("UPDATE script_runs SET phase='closed',closed_at=?,settled_at=?,close_reason='complete' WHERE tenant_id=1 AND id=?")->execute([$now,$now,$id]);
    if($case===4)$pdo->prepare('UPDATE script_runs SET script_body=?,script_sha256=?,script_version=1 WHERE tenant_id=1 AND id=?')->execute(['Write-Output previous',hash('sha256','Write-Output previous'),$id]);
    if($case===5)$pdo->prepare("UPDATE script_runs SET phase='awaiting_release',pilot_agent_id=? WHERE tenant_id=1 AND id=?")->execute([$eligible[0]['agent_id'],$id]);
}
echo 'seeded five synthetic script runs';
