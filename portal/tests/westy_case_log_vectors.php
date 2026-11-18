<?php
/** Fixed shared inputs from S5 section 3.2; expected hashes live in the independent JSON fixture. */
declare(strict_types=1);
function s5_vectors():array
{
    $w=['id'=>'22222222-2222-4222-8222-222222222222','tenant_slug'=>'8west',
        'customer_id'=>'11111111-1111-4111-8111-111111111111','alert_id'=>4242];
    $rows=[
        [1,'2026-11-17T11:50:00Z','system:milepost','detect','Print Spooler service stopped.','unknown',null,'alert:4242',true],
        [2,'2026-11-17T11:52:00Z','ai-staff:8west:l1_tech:1','action','Restarted the Print Spooler service (café ✓ a/b).','svc_running:Spooler',str_repeat('a',64),'alert:4242;job:345;repair_execution:7',true],
        [3,'2026-11-17T11:58:00Z','ai-staff:8west:l1_tech:1','verify','Fresh monitoring confirms the service is running.','svc_running:Spooler',str_repeat('b',64),'alert:4242;job:345;outcome:9',false],
    ];
    $genesis=westy_case_log_genesis($w['id']);$previous=$genesis;$entries=[];$hashes=[];
    foreach ($rows as $row) {
        $e=array_combine(['seq','occurred_at','actor_key','kind','summary','cause_code','evidence_sha256','milepost_ref','customer_visible'],$row);
        $e['entry_sha256']=$previous=westy_case_log_hash($previous,$e);$hashes[]=$previous;$entries[]=$e;
    }
    $at='2026-11-17T12:00:00Z';
    $log=westy_case_log_json(westy_case_log_request($w,$entries,3,$previous,'33333333-3333-4333-8333-333333333333',$at));
    $qa=westy_case_log_json(westy_case_qa_request($w+['log_sha256'=>$previous],'passed','no_recurrence',str_repeat('b',64),'44444444-4444-4444-8444-444444444444',$at));
    $signature=static fn(string $body):string=>substr(westy_workflow_headers($body,1795000000)[3],strlen('X-8W-Signature: '));
    return ['genesis'=>$genesis,'entry_sha256'=>$hashes,'log_body'=>$log,'log_signature'=>$signature($log),'qa_body'=>$qa,'qa_signature'=>$signature($qa)];
}
