<?php
declare(strict_types=1);
require __DIR__.'/westy_case_log_fixture.php';
require __DIR__.'/westy_case_log_vectors.php';
require __DIR__.'/westy_case_log_cases.php';
$vectors=s5_vectors();$fixture=file_get_contents(__DIR__.'/fixtures/westy_case_log_v4.json');
s5_check(westy_case_log_json($vectors)===$fixture,'M4/M13 independent shared vectors and signing byte for byte');
$q=json_decode($vectors['log_body'],true,32,JSON_THROW_ON_ERROR);
s5_check(westy_case_log_ref(['outcome'=>9,'job'=>345,'alert'=>4242,'probe'=>null])==='alert:4242;job:345;outcome:9','M4 fixed reference order');
s5_check(westy_case_log_ref([])===null,'M4 absent references are null');
foreach (['seq'=>2,'occurred_at'=>'2026-11-17T11:50:01Z','actor_key'=>'milepost-user:7','kind'=>'finding','summary'=>'Changed.',
    'cause_code'=>'other','evidence_sha256'=>str_repeat('c',64),'milepost_ref'=>'alert:1','customer_visible'=>false] as $key=>$value) {
    s5_check(westy_case_log_hash($vectors['genesis'],array_replace($q['entries'][0],[$key=>$value]))!==$vectors['entry_sha256'][0],'M4 tampered '.$key.' changes hash');
}
$actors = ['system:milepost','milepost-user:1','milepost-user:4294967295','ai-staff:8west:l1_tech:1','ai-staff:'.str_repeat('a',240)];
$case = ['id'=>$q['workflow_key'],'tenant_slug'=>$q['tenant_slug'],'customer_id'=>$q['customer_id'],'alert_id'=>4242];
$build = static function (mixed $actor) use ($case,$q): array {
    $rows = $q['entries'];
    $rows[1]['actor_key'] = $actor;
    return westy_case_log_request($case,$rows,null,null,$q['event_key'],$q['occurred_at']);
};
foreach ($actors as $actor) {
    s5_check($build($actor)['entries'][1]['actor_key'] === $actor,'M6 valid wire actor preserved');
}
foreach (['system:other','system:milepost ','safeharbor-user:1','milepost-user:0','milepost-user:01','milepost-user:-1',
    'milepost-user:1.5','milepost-user:+1',"milepost-user:1\n",'ai-staff:','ai-staff:Upper','ai-staff:a.b',
    'ai-staff:é','ai-staff:'.str_repeat('a',241),42,null] as $actor) {
    $refused = false;
    try { $build($actor); } catch (InvalidArgumentException $e) { $refused = $e->getMessage() === 'case_log_actor_key'; }
    s5_check($refused,'M6 payload builder refuses invalid actor on a later row');
}

// Independent receiver predicates from the v4 contract. Each has a positive control.
$patterns = [
    'credential'=>'/\b(?:password|passwd|secret|token|(?:access|refresh)[_ -]?token|api[_ -]?key|authorization|client[_ -]?secret)["\x27]?\s*[:=]\s*[^\r\n]+/i',
    'bearer or long run'=>'/\bBearer\s+\S+|\b[A-Za-z0-9+_\/-]{40,}={0,2}/i',
    'url'=>'~https?://[^\s<>"\x27]+~i',
    'email'=>'/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',
    'ip'=>'/\b(?:\d{1,3}\.){3}\d{1,3}\b/',
];
$emergent = ['credential'=>"to\x01ken: sample",'bearer or long run'=>"Bea\x01rer sample",'url'=>"https:\x01//example.invalid/private",
    'email'=>"person@\x01example.invalid",'ip'=>"192.0.\x012.1"];
foreach ($emergent as $name=>$input) {
    s5_check(preg_match($patterns[$name],$input) === 0 && preg_match($patterns[$name],westy_case_text($input)) === 1,
        'M5 positive control for '.$name.' exposed after control removal');
}
$hash = hash('sha256','synthetic evidence');
$inputs = ['password=synthetic-value','Bearer sample','https://example.invalid/private','person@example.invalid','192.0.2.1',
    'C:\\private\\name.txt','/private/name.txt',"```\nsynthetic code\n```","a\x00\x01\tb\nc",
    "Reference $hash recorded.",str_repeat('a',22)."\x01".str_repeat('b',22),str_repeat('✓',990).' 192.0.2.1z',...array_values($emergent)];
foreach ($inputs as $input) {
    $clean = westy_case_log_material('finding',$input,[])['summary'];
    s5_check($clean !== $input && $clean !== '' && $clean === trim($clean) && mb_strlen($clean,'UTF-8') <= 1000
        && preg_match('/[\p{Cc}\p{Cf}]/u',$clean) === 0,'M5 scrubbed, trimmed, bounded summary');
    foreach ($patterns as $name=>$pattern) s5_check(preg_match($pattern,$clean) === 0,'M5 receiver accepts '.$name.' check');
}
s5_check(westy_case_log_summary('  Safe café.  ') === 'Safe café.','M5 preserves ordinary text after trim');
s5_check(westy_case_log_summary(" \t\x00\n\u{00a0}") === '[details removed]','M5 exact fallback for empty scrubbed text');
s5_check(westy_case_log_summary(str_repeat('✓',999).' word') === str_repeat('✓',999),'M5 trims whitespace exposed by bounding');
s5_check(mb_strlen(westy_case_log_summary(str_repeat('é',1200)))===1000,'M5 Unicode character bound');
$model=['kind'=>'action','cause_code'=>'invented','customer_visible'=>true,'actor_key'=>'ai-staff:other:supervisor:1','actor_type'=>'user'];
// The caller may not request visibility for a disallowed kind, even accidentally.
$refused=false;try{westy_case_log_material('finding','Untrusted model text.',$model);}catch(InvalidArgumentException $e){$refused=$e->getMessage()==='case_log_visibility';}
s5_check($refused,'M6 disallowed customer visibility is refused');
$m=westy_case_log_material('action','Untrusted model text.',array_replace($model,['customer_visible'=>false]));
s5_check($m['kind']==='action' && $m['cause_code']==='unknown' && $m['customer_visible']===false && !isset($m['actor_key']),'M6 model-shaped options cannot assign authority or visibility');
$r=s5_receipt($vectors['log_body']);s5_check(westy_case_log_receipt_valid($q,$r,30),'M10 positive receipt control');
foreach ($r as $key=>$value) {
    $bad=array_replace($r,[$key=>match(true){is_int($value)=>$value+1,is_bool($value)=>'true',$value===null=>str_repeat('c',64),default=>'wrong'}]);
    s5_check(!westy_case_log_receipt_valid($q,$bad,30),'M10 wrong receipt field '.$key.' refused');
}
$p=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
s5_fixture($p);s5_cases($p);
$partial=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
s5_fixture($partial);
$partial->exec('ALTER TABLE westy_alert_workflows RENAME COLUMN log_sealed_seq TO unavailable_seal');
s5_check(tenant_scope(1,static fn()=>westy_case_log_available($partial))===false,'M7 both tables exist but a required column is absent');
$absent=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
s5_fixture($absent,false);
tenant_scope(1,static function()use($absent):void {
    $w=s5_case($absent);
    s5_check(!westy_case_log_available($absent),'M7 absent schema');
    westy_workflow_enqueue($absent,$w,'claim','Pre-migration workflow still queues.');
    s5_check(westy_case_log_case($absent,$w['id'])['pending_payload']!==null,'M7 pre-migration workflow preserved');
    s5_check(westy_case_log_step($absent,$w['id'],'no:table','note','No-op.')===null && westy_case_log_sync($absent,$w)===null
        && westy_case_log_seal($absent,$w)===null && westy_case_log_deliver($absent)===null && westy_case_log_tick($absent)===0
        && westy_case_qa_enqueue($absent,$w,'passed','test')===null && westy_case_log_timeline($absent,1)===null,'M7 all writers delivery QA and timeline no-op');
});
echo $s5Checks." S5 pure/storage checks passed\n";
