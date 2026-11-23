<?php
/** Hermetic Help health wire, tenant queries, rendering and retention tests. */
declare(strict_types=1);
require_once __DIR__.'/westy_admin_actions_sqlite_fixture.php';

[$pdo,$app,$admin] = wa_sqlite_settings_fixture();
foreach (['westy_help_health','westy_help_health_render','westy_feedback'] as $name) {
    copy(__DIR__.'/../lib/'.$name.'.php', $app.'/lib/'.$name.'.php');
}
require_once $app.'/lib/westy_help_health.php';
require_once $app.'/lib/westy_help_health_render.php';
require_once $app.'/lib/help_gap_questions.php';
function csrf_token(): string { return 'fixture-csrf'; }

foreach (['How now?', 'Please tell me WHERE it went', 'Can I open it?', 'explain what does this mean'] as $question) {
    wa_check(mp_help_gap_how_to($question), 'recognizes how-to wording inside a question');
}
foreach (['show the status','nowhere', 'You can install it', 'What happened?'] as $question) {
    wa_check(!mp_help_gap_how_to($question), 'ignores unrelated words and substrings');
}
$sensitive = "How\n test@example.invalid https://example.invalid/a 10.0.0.1\nC:\\Users\\Private\\a\n"
    ."\\\\server\\share\\file\npassword=hidden-value\nBearer fake-token\n".str_repeat('A',50)."\n".str_repeat(chr(96),3).'some code';
$scrubbed = mp_help_gap_text($sensitive);
foreach (['example.invalid','10.0.0.1','Private','server','hidden-value','fake-token',str_repeat('A',40),'some code',"\n"] as $secret) {
    wa_check(!str_contains($scrubbed,$secret), 'gap text removes a case-log sensitive field');
}
$cut = mp_help_gap_text('How '.str_repeat('猫',100));
wa_check(strlen($cut)===199 && mb_check_encoding($cut,'UTF-8'), '200-byte cap keeps a complete UTF-8 code point');
wa_check(mp_help_health_controls([])===[7,1] && mp_help_health_controls(['hh_days'=>'90','hh_page'=>'2'])===[90,2], 'default week and chosen window');
foreach ([['hh_days'=>'8'],['hh_days'=>[]],['hh_page'=>'0']] as $invalid) {
    try { mp_help_health_controls($invalid); $denied=false; } catch (InvalidArgumentException) { $denied=true; }
    wa_check($denied,'rejects malformed controls');
}
$actor = ['tenant_slug'=>'demo','token'=>'synthetic'];
$article = ['article_id'=>'mp-find-computer','cited'=>3,'up'=>1,'down'=>2,'votes_helpful'=>4,'votes_unhelpful'=>2];
$payload = ['ok'=>true,'contract'=>MP_FEEDBACK_CONTRACT,'tenant_slug'=>'demo','articles'=>[$article],
    'gaps'=>[['question'=>'Where is <help>?','count'=>3,'last_seen'=>gmdate('Y-m-d\TH:i:s\Z')]]];
$transport = static function (string $token, array $request) use ($payload): array {
    wa_check($token==='synthetic' && $request===['contract'=>'westy-feedback-review-v2','action'=>'help_health','period'=>30],
        'health uses the bearer and the closed v2 request');
    return ['status'=>200,'body'=>json_encode($payload)];
};
wa_check(mp_feedback_health_read($actor,30,$transport)===$payload, 'accepts the shipped health envelope');
foreach ([
    [403,$payload],[409,$payload],[503,$payload],[200,['tenant_slug'=>'foreign']+$payload],[200,['contract'=>'westy-feedback-review-v1']+$payload],
    [200,['gaps'=>[['question'=>str_repeat('x',201),'count'=>1,'last_seen'=>'bad']]]+$payload],
    [200,['articles'=>[['votes_unhelpful'=>-1]+$article]]+$payload],[200,$payload+['raw'=>'private']],
] as [$status,$body]) {
    try { mp_feedback_health_read($actor,7,static fn()=>['status'=>$status,'body'=>json_encode($body)]); $denied=false; }
    catch (MpFeedbackException) { $denied=true; }
    wa_check($denied,'refuses unavailable, wrong-scope and malformed portal responses');
}
$now = strtotime('2026-11-23 13:00 UTC');
$catalog = [];
foreach (['older'=>91,'boundary'=>90,'future'=>-1,'future-coastmark'=>100] as $id=>$age) {
    $catalog[$id] = ['app'=>$id==='future-coastmark'?'coastmark':'milepost','title'=>$id,
        'last_verified'=>['date'=>gmdate('Y-m-d',$now-$age*86400)]];
}
$stale = mp_help_health_stale($catalog,$now);
wa_check(array_column($stale,'key')===['older'] && $stale[0]['metric']===91,'stale after 90 UTC dates and never for Coastmark');
$pdo->exec("ALTER TABLE users ADD COLUMN username TEXT;
    CREATE TABLE help_health_marks(tenant_id INT,row_kind TEXT,row_key TEXT,state TEXT,metric INT,user_id INT,updated_at TEXT);
    CREATE TABLE help_gap_questions(tenant_id INT,surface TEXT,question TEXT,created_at TEXT,expires_at TEXT);
    CREATE TABLE help_article_votes(tenant_id INT,article_id TEXT,helpful INT,updated_at TEXT,expires_at TEXT);
    CREATE TABLE ai_supervisor_reviews(tenant_id INT,case_id TEXT,verdict TEXT,created_at TEXT);
    CREATE TABLE westy_runbooks(tenant_id INT,id INT,title TEXT);
    CREATE TABLE westy_runbook_recalls(tenant_id INT,case_id TEXT,runbook_id INT);
    INSERT INTO westy_runbooks VALUES(1,10,'Print guide'),(2,10,'Foreign book'),(1,20,'Passing book');
    INSERT INTO westy_runbook_recalls VALUES(1,'a',10),(1,'b',10),(1,'c',20),(1,'only-there',10),(2,'other',10),(1,'old',10);
    INSERT INTO ai_supervisor_reviews VALUES(1,'a','fault_zero','2026-11-21'),(1,'b','void','2026-11-20'),(1,'c','passed','2026-11-21'),
        (2,'a','void','2026-11-21'),(2,'only-there','void','2026-11-21'),(2,'other','void','2026-11-21'),(1,'old','void','2026-10-20');
    INSERT INTO help_gap_questions VALUES(1,'technician','Where is <help>?','2026-11-22','2027-02-20'),
        (1,'technician','expired','2026-11-22','2026-11-23 13:00:00'),(2,'technician','Foreign question','2026-11-22','2027-02-20'),
        (1,'technician','Older question','2026-11-01','2027-01-30');
    INSERT INTO help_article_votes VALUES(1,'mp-find-computer',0,'2026-11-22','2027-11-01'),(1,'mp-find-computer',1,'2026-11-22','2027-11-01'),
        (2,'mp-find-computer',0,'2026-11-22','2027-11-01');");
$remote = $payload + ['items'=>[['id'=>'123','sources'=>['mp-find-computer','historical-guide']]],'more'=>true];
$view = mp_help_health_view($pdo,$admin,1,7,1,static fn()=>$remote,$now);
$localKey = 'gap/'.mp_help_health_gap_key('technician','Where is <help>?');
$portalKey = 'gap/'.mp_help_health_gap_key('customer','Where is <help>?');
wa_check($view['rows'][$localKey]['metric']===1 && $view['rows'][$portalKey]['metric']===3 && $localKey!==$portalKey,'same question stays labelled by surface');
wa_check($view['rows']['runbook_failed/10']['title']==='Print guide' && $view['rows']['runbook_failed/10']['metric']===2
    && !isset($view['rows']['runbook_failed/20']), 'joins only this tenant and case and counts both failing verdicts');
wa_check($view['rows']['unhelpful_guide/mp-find-computer']['metric']===3 && $view['more']
    && str_contains($view['rows']['disliked_answer/123']['detail'],'historical-guide'), 'combines votes and lists the guides cited in a disliked answer');
wa_check(!str_contains(json_encode($view),'Foreign') && !str_contains(json_encode($view),'expired')
    && !str_contains(json_encode($view),'Older question'),'other tenants, expired questions and older activity are absent');
$offline = static fn()=>throw new MpFeedbackException('feedback_unavailable');
$view = mp_help_health_view($pdo,$admin,1,30,1,$offline,$now);
ob_start(); mp_help_health_render($view,30,1,null); $html = ob_get_clean();
wa_check(!$view['remote_available'] && isset($view['rows'][$localKey]) && !isset($view['rows'][$portalKey])
    && str_contains($html,'Customer portal data is unavailable right now') && str_contains($html,'Older question')
    && str_contains($html,'Where is &lt;help&gt;?') && !str_contains($html,'Where is <help>?'), 'an offline portal leaves escaped local issues and a single notice');
foreach ([49=>false,50=>false,51=>true,100=>true,149=>true,150=>false] as $metric=>$hidden) {
    wa_check(mp_help_health_hidden(['state'=>'dismissed','metric'=>100],$metric)===$hidden,'dismissal boundary at '.$metric);
}
wa_check(!mp_help_health_hidden(['state'=>'marked','metric'=>100],100)
    && mp_help_health_hidden(['state'=>'dismissed','metric'=>100],20,false), 'marked rows remain visible and a missing vote source cannot undo a dismissal');
echo $GLOBALS['wa_checks']." Help health checks passed\n";
