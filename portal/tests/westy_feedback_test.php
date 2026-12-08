<?php
/** Hermetic feedback consumer checks, also included by the existing Westy chat lane. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$feedbackStandalone = !function_exists('t');
if ($feedbackStandalone) {
    $PASS=0; $FAIL=0;
    function t(string $name, bool $condition): void {
        global $PASS,$FAIL;
        if ($condition) { $PASS++; echo "ok $name\n"; }
        else { $FAIL++; fwrite(STDERR,"FAIL $name\n"); }
    }
    function e(?string $value): string { return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8'); }
}
require_once dirname(__DIR__).'/lib/westy_feedback.php';
require_once dirname(__DIR__).'/lib/westy_feedback_render.php';

$feedbackDefault=mp_feedback_query([]);
t('feedback defaults are bounded and ordered by latest reaction', $feedbackDefault['page_size']===50 && $feedbackDefault['page']===1 && $feedbackDefault['sort']==='date_desc');
$feedbackQuery=mp_feedback_query(['fb_model'=>'model-example','fb_from'=>'2024-02-29','fb_to'=>'2024-03-01','fb_reaction'=>'down','fb_page'=>'2','tenant_id'=>'foreign','token'=>'SECRET']);
t('feedback filters preserve valid date bounds and ignore authority supplied in URLs', $feedbackQuery['filters']['from']==='2024-02-29' && $feedbackQuery['page']===2 && !str_contains(json_encode($feedbackQuery),'SECRET') && !isset($feedbackQuery['tenant_id']));
foreach ([['fb_from'=>'2025-02-29'],['fb_from'=>'2026-11-01','fb_to'=>'2026-10-01'],['fb_reaction'=>['up']],['fb_sort'=>'id; DROP TABLE'],['fb_page'=>'0'],['fb_page'=>'1001'],['fb_model'=>"model\nAuthorization: bad"]] as $bad) {
    try { mp_feedback_query($bad); $refused=false; }
    catch (InvalidArgumentException) { $refused=true; }
    t('feedback refuses malformed dates, controls, sorts or pages: '.json_encode($bad),$refused);
}
$feedbackLink=mp_feedback_link($feedbackQuery,3);
t('feedback paging preserves filters and carries no authority', str_contains($feedbackLink,'fb_page=3') && str_contains($feedbackLink,'fb_reaction=down') && str_ends_with($feedbackLink,'#westy-feedback') && !str_contains($feedbackLink,'token'));
t('feedback export always restarts the filtered set', !str_contains(mp_feedback_link($feedbackQuery,1,true),'fb_page') && str_starts_with(mp_feedback_link($feedbackQuery,1,true),'westy_feedback_export.php?'));
$feedbackQuickQuery=mp_feedback_query(['fb_model'=>'model-example','fb_from'=>'2024-02-29','fb_to'=>'2024-03-01','fb_sort'=>'model_asc',
    'fb_page'=>'2','fb_reaction'=>'up','token'=>'SECRET','tenant_id'=>'foreign']);
$feedbackQuickLink=mp_feedback_quick_link($feedbackQuickQuery,'down');
parse_str((string)parse_url($feedbackQuickLink,PHP_URL_QUERY),$feedbackQuickParams);
t('a quick reaction link changes only the reaction and page, preserving the filters and order',
    $feedbackQuickParams==['fb_model'=>'model-example','fb_from'=>'2024-02-29','fb_to'=>'2024-03-01','fb_sort'=>'model_asc','fb_page'=>'1','fb_reaction'=>'down']
    && substr_count($feedbackQuickLink,'fb_reaction=')===1 && str_starts_with($feedbackQuickLink,'westy.php?') && str_ends_with($feedbackQuickLink,'#westy-feedback'));
$feedbackAllLink=mp_feedback_quick_link(mp_feedback_query(['fb_reaction'=>'up']),'');
t('All reactions clears the reaction and still loads the table',!str_contains($feedbackAllLink,'fb_reaction=') && str_contains($feedbackAllLink,'fb_sort=date_desc'));
try { mp_feedback_quick_link($feedbackQuickQuery,'none'); $refused=false; }
catch (InvalidArgumentException) { $refused=true; }
t('the Cleared dropdown value is not a quick-filter choice',$refused);
foreach (['down'=>'westy-feedback-not-helpful-first-1000.csv','up'=>'westy-feedback-helpful-first-1000.csv',
    'none'=>'westy-feedback-cleared-first-1000.csv',''=>'westy-feedback-first-1000.csv'] as $reaction=>$filename) {
    $query=mp_feedback_query(['fb_reaction'=>$reaction,'fb_model'=>'../report"; filename=elsewhere.csv']);
    t('only the reaction selects the export name '.$filename,mp_feedback_export_filename($query)===$filename);
}
foreach (['=HYPERLINK("https://invalid.example")',' +SUM(1,2)','-1+2','@SUM(1,2)',"\t=1+2","\r=1+2","\n=1+2","\u{00A0}=1+2","\u{FEFF}=1+2"] as $formula) {
    t('feedback CSV neutralizes formula input '.json_encode($formula),str_starts_with(mp_feedback_csv_cell($formula),"'"));
}
t('feedback CSV preserves ordinary strings and null stays unknown',mp_feedback_csv_cell('model-1')==='model-1' && mp_feedback_csv_cell(null)==='');
ob_start();mp_feedback_render($feedbackDefault,null,'Feedback is temporarily unavailable.');$feedbackHtml=(string)ob_get_clean();
t('feedback unavailability cannot become a successful empty result',str_contains($feedbackHtml,'temporarily unavailable') && !str_contains($feedbackHtml,'No retained feedback'));
ob_start();mp_feedback_render($feedbackDefault,['items'=>[],'has_more'=>false]);$feedbackHtml=(string)ob_get_clean();
t('feedback empty results are truthful and no export is offered',str_contains($feedbackHtml,'No retained feedback') && !str_contains($feedbackHtml,'westy_feedback_export.php'));
$feedbackUnsafe=mp_feedback_query(['fb_model'=>'<script>private()</script>']);
ob_start();mp_feedback_render($feedbackUnsafe,null);$feedbackHtml=(string)ob_get_clean();
t('feedback form escapes caller text',!str_contains($feedbackHtml,'<script>') && str_contains($feedbackHtml,'&lt;script&gt;'));

$feedbackUser=['id'=>7,'tenant_id'=>11,'role'=>'tech','suite_subject'=>'t11u7'];
$feedbackSession=['auth_origin'=>'sso','suite_subject'=>'t11u7','suite_tenant_slug'=>'example-provider','suite_role'=>'msp_tech','suite_session_version'=>'1.2'];
$feedbackClaims=['sub'=>'t11u7','8west:tenant'=>'example-provider','8west:role'=>'msp_tech','8west:products'=>['milepost','safeharbor'],'8west:session_version'=>'1.2'];
$feedbackActor=mp_feedback_actor($feedbackUser,$feedbackSession,$feedbackClaims,'synthetic.header.signature',11);
t('feedback actor is the already verified local staff identity in the current tenant', $feedbackActor['tenant_slug']==='example-provider' && $feedbackActor['subject']==='t11u7');
foreach ([
    [$feedbackUser,array_replace($feedbackSession,['auth_origin'=>'local']),$feedbackClaims,'synthetic.header.signature',11],
    [$feedbackUser,$feedbackSession,array_replace($feedbackClaims,['sub'=>'t11u8']),'synthetic.header.signature',11],
    [$feedbackUser,$feedbackSession,array_replace($feedbackClaims,['8west:tenant'=>'other-provider']),'synthetic.header.signature',11],
    [$feedbackUser,$feedbackSession,array_replace($feedbackClaims,['8west:session_version'=>'1.3']),'synthetic.header.signature',11],
    [$feedbackUser,$feedbackSession,array_replace($feedbackClaims,['8west:products'=>['safeharbor']]),'synthetic.header.signature',11],
    [array_replace($feedbackUser,['role'=>'client']),$feedbackSession,$feedbackClaims,'synthetic.header.signature',11],
    [$feedbackUser,$feedbackSession,$feedbackClaims,'synthetic.header.signature',22],
    [$feedbackUser,$feedbackSession,$feedbackClaims,"synthetic.header.signature\r\nCookie: secret",11],
] as $index=>$args) {
    try { mp_feedback_actor(...$args); $refused=false; }
    catch (RuntimeException) { $refused=true; }
    t('feedback refuses local fallback, another actor/tenant/version/role or header injection '.$index,$refused);
}

$feedbackItem=[
    'id'=>'9007199254740993','response_id'=>str_repeat('a',64),'revision'=>2,'reaction'=>'down',
    'created_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-120),'reacted_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600),
    'provider'=>'example','model'=>'model-example','model_version'=>null,'catalog_version'=>'catalog-1','ai_revision'=>4,
    'task_kind'=>'saved_portal_turn','outcome'=>'complete','reason_code'=>'','context_kind'=>'saved_portal_turn',
    'conversation'=>str_repeat('b',32),'operation'=>str_repeat('c',32),'customer_id'=>'11111111-1111-4111-8111-111111111111',
    'context_summary'=>'Saved chat reply; recorded outcome complete.','context_available'=>false,
    'context_unavailable_reason'=>'no_existing_conversation_access','context_redacted'=>false,'context_truncated'=>false,
    'sources'=>['mp-find-computer'],'help_gap'=>false,
];
$feedbackReply=['ok'=>true,'contract'=>MP_FEEDBACK_CONTRACT,'tenant_slug'=>'example-provider','page'=>1,'page_size'=>50,
    'has_more'=>false,'row_count'=>1,'truncated'=>false,'items'=>[$feedbackItem]];
$feedbackTransport=static function(string $token,array $request) use (&$feedbackSentRequest,$feedbackReply): array {
    $feedbackSentRequest=$request; return ['status'=>200,'body'=>json_encode($feedbackReply,JSON_THROW_ON_ERROR)];
};
$feedbackData=mp_feedback_read($feedbackActor,$feedbackDefault,false,$feedbackTransport);
t('feedback consumes the exact safe response while preserving a BIGINT identifier', $feedbackData['items'][0]['id']==='9007199254740993' && $feedbackSentRequest['action']==='list');
t('v2 keeps first-cited guide IDs and the help gap flag', $feedbackSentRequest['contract']==='westy-feedback-review-v2'
    && $feedbackData['items'][0]['sources']===['mp-find-computer'] && $feedbackData['items'][0]['help_gap']===false);
foreach ([['sources'=>['x','x']],['sources'=>array_fill(0,6,'a')],['sources'=>['bad/id']],['sources'=>null],['help_gap'=>0]] as $badHelp) {
    try { mp_feedback_item(array_replace($feedbackItem,$badHelp)); $rejected=false; }
    catch (MpFeedbackException) { $rejected=true; }
    t('v2 rejects malformed help fields '.json_encode($badHelp),$rejected);
}
t('feedback request contains only contract, action, filters, order and bounded slice',mp_feedback_exact_keys($feedbackSentRequest,['contract','action','filters','sort','page','page_size']) && !str_contains(json_encode($feedbackSentRequest),'signature'));
foreach ([
    array_replace($feedbackReply,['tenant_slug'=>'other-provider']),
    array_replace($feedbackReply,['page'=>2]),
    array_replace($feedbackReply,['row_count'=>2]),
    array_replace($feedbackReply,['items'=>[array_replace($feedbackItem,['context_json'=>['prompt'=>'PRIVATE','api_key'=>'PRIVATE']])]]),
    array_replace($feedbackReply,['items'=>[array_replace($feedbackItem,['context_available'=>true])]]),
    array_replace($feedbackReply,['items'=>[array_replace($feedbackItem,['expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-1)])]]),
    array_replace($feedbackReply,['items'=>[array_replace($feedbackItem,['model_version'=>'invented-build'])]]),
    array_replace($feedbackReply,['items'=>[$feedbackItem,$feedbackItem],'row_count'=>2]),
] as $index=>$badReply) {
    try { mp_feedback_read($feedbackActor,$feedbackDefault,false,static fn()=>['status'=>200,'body'=>json_encode($badReply,JSON_THROW_ON_ERROR)]); $refused=false; }
    catch (MpFeedbackException) { $refused=true; }
    t('feedback refuses foreign scope, wrong slice, raw context, fabricated provenance, expiry or duplicates '.$index,$refused);
}
try {
    mp_feedback_read($feedbackActor,mp_feedback_query(['fb_model'=>'another-model']),false,$feedbackTransport); $refused=false;
} catch (MpFeedbackException) { $refused=true; }
t('feedback cannot display rows outside the requested filters',$refused);
$helpfulReply=array_replace($feedbackReply,['items'=>[array_replace($feedbackItem,['reaction'=>'up'])]]);
try {
    mp_feedback_read($feedbackActor,mp_feedback_query(['fb_reaction'=>'down']),false,
        static fn()=>['status'=>200,'body'=>json_encode($helpfulReply,JSON_THROW_ON_ERROR)]);
    $refused=false;
} catch (MpFeedbackException $error) { $refused=$error->reason==='feedback_unavailable'; }
t('a not-helpful read rejects a helpful row from the source',$refused);
mp_feedback_check_customers($feedbackData,[$feedbackItem['customer_id']]);
try { mp_feedback_check_customers($feedbackData,['22222222-2222-4222-8222-222222222222']); $refused=false; }
catch (MpFeedbackException) { $refused=true; }
t('feedback client visibility is checked again after the source read',$refused);
$feedbackExportReply=array_replace($feedbackReply,['page_size'=>1000,'has_more'=>true,'truncated'=>true]);
$feedbackExportCalls=0;
$feedbackExportQuery=mp_feedback_query(['fb_page'=>'7','fb_sort'=>'model_asc','fb_model'=>'model-example','fb_model_version'=>'unknown','fb_reaction'=>'down',
    'fb_from'=>substr($feedbackItem['reacted_at'],0,10),'fb_to'=>substr($feedbackItem['reacted_at'],0,10)]);
$feedbackExportData=mp_feedback_read($feedbackActor,$feedbackExportQuery,true,
    static function(string $token,array $request) use (&$feedbackExportCalls,&$feedbackExportRequest,$feedbackExportReply): array {
        $feedbackExportCalls++; $feedbackExportRequest=$request;
        return ['status'=>200,'body'=>json_encode($feedbackExportReply,JSON_THROW_ON_ERROR)];
    });
t('feedback filtered-set export uses one source read starting at the first match', $feedbackExportCalls===1 && $feedbackExportRequest['action']==='export' && $feedbackExportRequest['page']===1 && $feedbackExportRequest['page_size']===1000);
t('feedback export preserves the current filters and inclusive UTC date boundaries', $feedbackExportRequest['filters']===$feedbackExportQuery['filters'] && $feedbackExportRequest['sort']==='model_asc');
$feedbackExportData['items'][0]['context_summary']=' =HYPERLINK("https://example.invalid","Example")';
$feedbackCsv=mp_feedback_csv($feedbackExportData,$feedbackDefault);
$feedbackCsvStream=fopen('php://memory','w+'); fwrite($feedbackCsvStream,$feedbackCsv['body']); rewind($feedbackCsvStream);
$feedbackCsvColumns=fgetcsv($feedbackCsvStream,0,',','"',''); $feedbackCsvRow=fgetcsv($feedbackCsvStream,0,',','"',''); fclose($feedbackCsvStream);
$feedbackCsvValues=array_combine($feedbackCsvColumns,$feedbackCsvRow);
t('feedback CSV discloses actual count, cap and truncation',$feedbackCsv['count']===1 && $feedbackCsv['truncated']===true && $feedbackCsvValues['exported_count']==='1' && $feedbackCsvValues['row_cap']==='1000' && $feedbackCsvValues['export_truncated']==='true');
t('feedback CSV neutralizes free text and excludes private raw columns', str_starts_with($feedbackCsvValues['context_summary'],"'") && !in_array('context_json',$feedbackCsvColumns,true) && !in_array('prompt',$feedbackCsvColumns,true) && $feedbackCsvValues['model_version']==='');
$feedbackByteData=$feedbackExportData; $feedbackByteData['has_more']=false; $feedbackByteData['items']=[];
for($index=0;$index<1000;$index++) $feedbackByteData['items'][]=array_replace($feedbackItem,['context_summary'=>str_repeat('🔎',2000)]);
$feedbackByteCsv=mp_feedback_csv($feedbackByteData,$feedbackDefault);
t('feedback CSV byte cap counts real multibyte output and reports omitted matches',strlen($feedbackByteCsv['body'])<=MP_FEEDBACK_CSV_BYTES && $feedbackByteCsv['count']<1000 && $feedbackByteCsv['count']>400 && $feedbackByteCsv['truncated']);
ob_start();mp_feedback_render($feedbackDefault,$feedbackData);$feedbackHtml=(string)ob_get_clean();
t('feedback renders useful safe context with truthful unknown model and unavailable text',str_contains($feedbackHtml,'recorded outcome complete') && str_contains($feedbackHtml,'no existing conversation access') && str_contains($feedbackHtml,'Build: Unknown') && str_contains($feedbackHtml,'4 MiB'));
ob_start();mp_feedback_render($feedbackDefault,array_replace($feedbackData,['has_more'=>true]));$feedbackHtml=(string)ob_get_clean();
t('feedback renderer offers filtered next-page navigation',str_contains($feedbackHtml,'fb_page=2') && str_contains($feedbackHtml,'Next page'));

foreach ([
    ['before loading','',null,null],
    ['after a failed read','up',null,'Feedback is temporarily unavailable.'],
    ['with no matches','none',['items'=>[],'has_more'=>false],null],
    ['with matches','down',$feedbackData,null],
    ['with helpful matches','up',$helpfulReply,null],
] as [$state,$reaction,$data,$error]) {
    $query=mp_feedback_query(['fb_reaction'=>$reaction]);
    ob_start();mp_feedback_render($query,$data,$error);$feedbackHtml=(string)ob_get_clean();
    $doc=new DOMDocument();
    $doc->loadHTML($feedbackHtml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $links=[];
    foreach ($doc->getElementsByTagName('a') as $link) $links[trim($link->textContent)]=$link;
    foreach ([''=>'All reactions','down'=>'Not helpful','up'=>'Helpful'] as $choice=>$label) {
        $link=$links[$label]??null;
        t($label.' links to page one and marks the current reaction '.$state,$link!==null
            && $link->getAttribute('href')===mp_feedback_quick_link($query,$choice)
            && $link->getAttribute('aria-current')===($reaction===$choice?'true':''));
    }
    if (empty($data['items'])) {
        t('feedback offers no export '.$state,!str_contains($feedbackHtml,'westy_feedback_export.php'));
    } elseif ($reaction==='down') {
        $exportLink=$links['Export up to 1,000 not-helpful matches']??null;
        t('the not-helpful export label and link match the active filter',
            $exportLink!==null && $exportLink->getAttribute('href')===mp_feedback_link($query,1,true)
            && str_contains($exportLink->getAttribute('href'),'fb_reaction=down'));
    } else {
        $exportLink=$links['Export up to 1,000 matches']??null;
        t('helpful matches use the default export label and link to the filtered set',
            $exportLink!==null && $exportLink->getAttribute('href')===mp_feedback_link($query,1,true)
            && !str_contains($feedbackHtml,'Export up to 1,000 not-helpful matches'));
    }
}

$feedbackScopeOutput=[]; $feedbackScopeStatus=0;
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/westy_feedback_scope_test.php'),$feedbackScopeOutput,$feedbackScopeStatus);
if ($feedbackScopeStatus!==0) fwrite(STDERR,implode("\n",$feedbackScopeOutput)."\n");
t('feedback real issuer, active role/tenant, revocation, MFA and two-tenant scope checks',$feedbackScopeStatus===0);

if ($feedbackStandalone) { echo "$PASS passed, $FAIL failed\n"; exit($FAIL>0?1:0); }
