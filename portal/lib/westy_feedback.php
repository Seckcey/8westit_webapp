<?php
/** Read-only consumer of Safeharbor's existing private reply feedback. */
declare(strict_types=1);

const MP_FEEDBACK_CONTRACT = 'westy-feedback-review-v2';
const MP_FEEDBACK_SCOPE_CONTRACT = 'westy-feedback-scope-v1';
const MP_FEEDBACK_URL = 'https://safeharbor.8westit.com/api/westy_feedback_review.php';
const MP_FEEDBACK_EXPORT_ROWS = 1000;
const MP_FEEDBACK_CSV_BYTES = 4194304;

class MpFeedbackException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 503) { parent::__construct($reason); }
}

const MP_FEEDBACK_FILTERS = ['model','model_version','task','outcome','reaction','from','to'];
const MP_FEEDBACK_SORTS = [
    'date_desc'=>'Newest reaction first', 'date_asc'=>'Oldest reaction first',
    'model_asc'=>'Model', 'reaction_asc'=>'Reaction', 'task_asc'=>'Task', 'outcome_asc'=>'Outcome',
];

/** Only review controls are accepted here; computer-search controls remain independent. */
function mp_feedback_query(array $query): array
{
    $filters = [];
    foreach (MP_FEEDBACK_FILTERS as $key) {
        $value = $query['fb_'.$key] ?? '';
        $max = ['model'=>64,'model_version'=>64,'task'=>32,'outcome'=>24,'reaction'=>4,'from'=>10,'to'=>10][$key];
        if (!is_string($value) || strlen($value)>$max || preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new InvalidArgumentException('Invalid feedback filter.');
        }
        $filters[$key] = trim($value);
    }
    if (!in_array($filters['reaction'],['','up','down','none'],true)) throw new InvalidArgumentException('Invalid reaction.');
    if (!in_array($filters['model_version'],['','unknown'],true) || !in_array($filters['task'],['','saved_portal_turn'],true)
        || !in_array($filters['outcome'],['','complete','unavailable'],true)) throw new InvalidArgumentException('Invalid feedback filter.');
    foreach (['from','to'] as $key) {
        if ($filters[$key]==='') continue;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d',$filters[$key],new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d')!==$filters[$key]) throw new InvalidArgumentException('Use a valid date.');
    }
    if ($filters['from']!=='' && $filters['to']!=='' && $filters['from']>$filters['to']) {
        throw new InvalidArgumentException('The end date must follow the start date.');
    }
    $sort = $query['fb_sort'] ?? 'date_desc';
    if (!is_string($sort) || !isset(MP_FEEDBACK_SORTS[$sort])) throw new InvalidArgumentException('Invalid feedback order.');
    $rawPage = $query['fb_page'] ?? '1';
    if (!is_string($rawPage) || preg_match('/\A[1-9][0-9]{0,3}\z/D',$rawPage)!==1 || (int)$rawPage>1000) {
        throw new InvalidArgumentException('Invalid feedback page.');
    }
    return ['filters'=>$filters,'sort'=>$sort,'page'=>(int)$rawPage,'page_size'=>50];
}

/** Links carry only the agreed controls, never a token, actor or caller-supplied tenant. */
function mp_feedback_link(array $query, int $page, bool $export = false): string
{
    $params = [];
    foreach (MP_FEEDBACK_FILTERS as $key) if ($query['filters'][$key]!=='') $params['fb_'.$key]=$query['filters'][$key];
    $params['fb_sort']=$query['sort'];
    if (!$export) $params['fb_page']=$page;
    return ($export?'westy_feedback_export.php':'westy.php').'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986).($export?'':'#westy-feedback');
}

function mp_feedback_quick_link(array $query, string $reaction): string
{
    if (!in_array($reaction,['','down','up'],true)) throw new InvalidArgumentException('Invalid quick reaction filter.');
    $query['filters']['reaction']=$reaction;
    return mp_feedback_link($query,1);
}

function mp_feedback_export_filename(array $query): string
{
    return match ($query['filters']['reaction'] ?? '') {
        'down' => 'westy-feedback-not-helpful-first-1000.csv',
        'up' => 'westy-feedback-helpful-first-1000.csv',
        'none' => 'westy-feedback-cleared-first-1000.csv',
        default => 'westy-feedback-first-1000.csv',
    };
}

/** A CSV cell cannot become an Excel/Sheets formula, including after leading whitespace. */
function mp_feedback_csv_cell(mixed $value): string
{
    $text = $value===null ? '' : (string)$value;
    return preg_match('/\A[\p{Z}\p{Cf}\s]*[=+\-@]/u',$text)===1 || preg_match('/\A[\t\r\n]/',$text)===1 ? "'".$text : $text;
}

/** Claims must already have passed the configured issuer verifier on this request. */
function mp_feedback_actor(array $user, array $session, array $claims, string $token, int $tenantId): array
{
    $subject = $claims['sub'] ?? null;
    $slug = $claims['8west:tenant'] ?? null;
    $role = $claims['8west:role'] ?? null;
    $roles = ['owner'=>'admin','admin'=>'admin','tech'=>'tech','msp_owner'=>'admin','msp_admin'=>'admin','msp_tech'=>'tech'];
    if (($session['auth_origin'] ?? (isset($session['suite_subject'])?'sso':'local'))!=='sso'
        || !is_string($subject) || $subject==='' || ($user['suite_subject']??null)!==$subject
        || ($session['suite_subject']??null)!==$subject || !is_string($slug)
        || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$slug)!==1
        || ($session['suite_tenant_slug']??null)!==$slug || !is_string($role)
        || !isset($roles[$role]) || ($session['suite_role']??null)!==$role
        || ($user['role']??null)!==$roles[$role] || $tenantId<1 || (int)($user['tenant_id']??0)!==$tenantId
        || !is_array($claims['8west:products']??null) || !in_array('milepost',$claims['8west:products'],true)
        || strlen($token)>16384 || preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D',$token)!==1) {
        throw new RuntimeException('feedback_identity_unavailable');
    }
    // Match the existing session-version binding; absence does not invent a new issuer policy.
    if (isset($session['suite_session_version']) && ($session['suite_session_version']!==($claims['8west:session_version']??null))) {
        throw new RuntimeException('feedback_identity_unavailable');
    }
    return ['token'=>$token,'tenant_slug'=>$slug,'subject'=>$subject];
}

/** Caller has just used require_login(), including its live authorization-feed checks. */
function mp_feedback_current_actor(array $user, int $tenantId): array
{
    [$claims] = suite_sso_current_claims_reason();
    if (!is_array($claims) || !suite_sso_session_decision($user,auth_tenant_row($tenantId),$claims,$_SESSION)['ok']) {
        throw new RuntimeException('feedback_identity_unavailable');
    }
    $config = cfg('suite_sso',[]);
    $token = $_COOKIE[$config['cookie_name']??'ewid_token'] ?? '';
    if (!is_string($token)) throw new RuntimeException('feedback_identity_unavailable');
    return mp_feedback_actor($user,$_SESSION,$claims,$token,$tenantId);
}

/** No session creation, provisioning or claim changes: resolve the original verified principal. */
function mp_feedback_scope_actor(PDO $pdo, string $token, ?array $testFeed = null): array
{
    $sso = cfg('suite_sso',[]);
    if (!is_array($sso) || empty($sso['enabled'])) throw new MpFeedbackException('scope_unavailable');
    [$claims] = suite_jwt_verify_configured($token,$sso);
    if (!is_array($claims) || !suite_revocation_subject_valid($claims['sub']??null)) throw new MpFeedbackException('sign_in',401);
    if (array_key_exists('amr',$claims) && !suite_amr_valid($claims['amr'])) throw new MpFeedbackException('sign_in',401);
    $version = suite_sso_session_version_claim($claims);
    if (!$version['valid']) throw new MpFeedbackException('sign_in',401);
    $role = suite_sso_local_role($claims['8west:role']??null);
    if ($role===null || !in_array($role,['admin','tech'],true)
        || !is_array($claims['8west:products']??null) || !in_array('milepost',$claims['8west:products'],true)
        || !is_string($claims['8west:tenant']??null) || !mp_tenant_slug_valid($claims['8west:tenant'])) {
        throw new MpFeedbackException('not_permitted',403);
    }
    tenant_mode($pdo); // Preserve the existing mode/schema invariant; no tenant-one fallback.
    // Resolve the verified principal before a tenant is known. The issuer's numeric IDs never join local data.
    $user = tenant_resolve_by('suite_subject',$claims['sub'],$pdo);
    if (!$user || $user['role']!==$role || (int)$user['is_active']!==1) throw new MpFeedbackException('not_permitted',403);
    $tenantId = (int)($user['tenant_id']??0);
    $tenant = auth_tenant_row($tenantId,$pdo);
    if (!auth_tenant_access_decision($tenantId,$tenant)['ok'] || $tenant['slug']!==$claims['8west:tenant']) {
        throw new MpFeedbackException('not_permitted',403);
    }
    $decision = suite_revocation_decision($testFeed??suite_revocation_current($sso),$claims['sub'],$version['version']);
    if ($decision['action']!=='allow') throw new MpFeedbackException('authorization_unavailable',$decision['action']==='revoked'?403:503);
    if (suite_mfa_policy_mode($sso['mfa_policy_mode']??'report')==='enforce'
        && !suite_mfa_policy_evaluate($claims,time(),(int)($sso['mfa_max_age']??SUITE_MFA_POLICY_MAX_AGE))['compliant']) {
        throw new MpFeedbackException('not_permitted',403);
    }
    return ['subject'=>$claims['sub'],'tenant_slug'=>$tenant['slug'],'tenant_id'=>$tenantId,'user_id'=>(int)$user['id'],'role'=>$role];
}

/** Current admin/tech client visibility: all existing clients in this one tenant. */
function mp_feedback_scope_customers(PDO $pdo, int $tenantId): array
{
    $q = tenant_prepare($pdo,'SELECT DISTINCT suite_customer_id FROM clients WHERE tenant_id=? AND suite_customer_id IS NOT NULL ORDER BY suite_customer_id LIMIT 10001',$tenantId);
    $q->execute([$tenantId]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids)>10000) throw new MpFeedbackException('scope_too_large');
    return array_values(array_filter($ids,static fn($id): bool => is_string($id)
        && preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/D',$id)===1));
}

/** The test feed is injection for hermetic fixtures only, never runtime configuration. */
function mp_feedback_scope_reply(PDO $pdo, string $token, ?array $testFeed = null): array
{
    $actor = mp_feedback_scope_actor($pdo,$token,$testFeed);
    $customers = mp_feedback_scope_customers($pdo,$actor['tenant_id']);
    if (mp_feedback_scope_actor($pdo,$token,$testFeed)!==$actor) throw new MpFeedbackException('scope_changed',409);
    return ['ok'=>true,'contract'=>MP_FEEDBACK_SCOPE_CONTRACT,'subject'=>$actor['subject'],
        'tenant_slug'=>$actor['tenant_slug'],'customer_ids'=>$customers];
}

/** A body cannot request or assert another actor, customer, tenant or role. */
function mp_feedback_scope_request(string $body): void
{
    try { $request=json_decode($body,true,4,JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new MpFeedbackException('invalid_request',400); }
    if (!is_array($request) || array_keys($request)!==['contract'] || $request['contract']!==MP_FEEDBACK_SCOPE_CONTRACT) {
        throw new MpFeedbackException('invalid_request',400);
    }
}

/** Fixed canonical TLS destination; the token never enters query strings, logs or the response. */
function mp_feedback_http(string $token, array $request, int $connectTimeout = 3, int $timeout = 20): array
{
    if (!function_exists('curl_init')) throw new MpFeedbackException('feedback_unavailable');
    $body = json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $raw = '';
    $ch = curl_init(MP_FEEDBACK_URL);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','Authorization: Bearer '.$token],
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>$connectTimeout,CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$raw): int {
            if (strlen($raw)+strlen($chunk)>8388608) return 0;
            $raw.=$chunk; return strlen($chunk);
        }]);
    try { $ok=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); }
    finally { curl_close($ch); }
    if ($ok===false) throw new MpFeedbackException('feedback_unavailable');
    return ['status'=>$status,'body'=>$raw];
}

/** Reuse an identical read only within this PHP request and the same verified client scope. */
function mp_feedback_scoped_transport(array $actor, int $tenantId, array $customers, int $timeout = 20, ?callable $http = null): Closure
{
    static $responses = [];
    $http ??= 'mp_feedback_http';
    $scope = hash('sha256', serialize([$actor, $tenantId, $customers]));
    return static function (string $token, array $request) use ($scope, $timeout, $http, &$responses): array {
        $key = $scope.serialize($request);
        if (!isset($responses[$key])) {
            try {
                $responses[$key] = $http($token, $request, 3, $timeout);
            } catch (Throwable $error) {
                $responses[$key] = $error;
            }
        }
        $response = $responses[$key];
        if ($response instanceof Throwable) throw $response;
        return $response;
    };
}

function mp_feedback_exact_keys(array $value, array $keys): bool
{
    $actual=array_keys($value); sort($actual); sort($keys); return $actual===$keys;
}

function mp_feedback_utc(mixed $value): bool
{
    if (!is_string($value)) return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,new DateTimeZone('UTC'));
    return $date!==false && $date->format('Y-m-d\TH:i:s\Z')===$value;
}

function mp_feedback_article_id(mixed $id): bool
{
    return is_string($id) && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $id) === 1;
}

/** A closed field projection is shared by HTML and CSV; accidental raw payloads are refused. */
function mp_feedback_item(array $item): array
{
    $keys=['id','response_id','revision','reaction','created_at','reacted_at','expires_at','provider','model','model_version',
        'catalog_version','ai_revision','task_kind','outcome','reason_code','context_kind','conversation','operation','customer_id',
        'context_summary','context_available','context_unavailable_reason','context_redacted','context_truncated','sources','help_gap'];
    if (!mp_feedback_exact_keys($item,$keys) || !is_string($item['id']) || preg_match('/\A[1-9][0-9]{0,19}\z/D',$item['id'])!==1
        || !is_int($item['revision']) || $item['revision']<1 || !in_array($item['reaction'],['up','down','none'],true)
        || !is_string($item['response_id']) || preg_match('/\A[a-f0-9]{64}\z/D',$item['response_id'])!==1
        || !is_string($item['customer_id']) || preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/D',$item['customer_id'])!==1) {
        throw new MpFeedbackException('feedback_unavailable');
    }
    if (!is_bool($item['help_gap']) || !is_array($item['sources']) || !array_is_list($item['sources']) || count($item['sources'])>5) {
        throw new MpFeedbackException('feedback_unavailable');
    }
    $seen = [];
    foreach ($item['sources'] as $id) {
        if (!mp_feedback_article_id($id) || isset($seen[$id])) throw new MpFeedbackException('feedback_unavailable');
        $seen[$id] = true;
    }
    foreach (['conversation','operation'] as $field) {
        if (!is_string($item[$field]) || preg_match('/\A[a-f0-9]{32}\z/D',$item[$field])!==1) throw new MpFeedbackException('feedback_unavailable');
    }
    foreach (['created_at','reacted_at','expires_at'] as $field) if (!mp_feedback_utc($item[$field])) throw new MpFeedbackException('feedback_unavailable');
    if ($item['created_at']>$item['reacted_at'] || $item['expires_at']<=gmdate('Y-m-d\TH:i:s\Z') || $item['model_version']!==null || ($item['ai_revision']!==null
        && (!is_int($item['ai_revision']) || $item['ai_revision']<1 || $item['ai_revision']>9007199254740991))) throw new MpFeedbackException('feedback_unavailable');
    foreach (['provider'=>16,'model'=>64,'catalog_version'=>32] as $field=>$length) {
        if ($item[$field]!==null && (!is_string($item[$field]) || strlen($item[$field])>$length
            || preg_match('/\A[\x20-\x7e]+\z/D',$item[$field])!==1)) throw new MpFeedbackException('feedback_unavailable');
    }
    if ($item['task_kind']!=='saved_portal_turn' || $item['context_kind']!=='saved_portal_turn'
        || !in_array($item['outcome'],['complete','unavailable'],true) || !is_string($item['reason_code'])
        || preg_match('/\A[\x20-\x7e]{0,40}\z/D',$item['reason_code'])!==1
        || $item['context_available']!==false || !in_array($item['context_unavailable_reason'],['no_existing_conversation_access','no_safe_projection'],true)
        || $item['context_redacted']!==false || $item['context_truncated']!==false || !is_string($item['context_summary'])
        || preg_match('//u',$item['context_summary'])!==1 || mb_strlen($item['context_summary'],'UTF-8')>2000
        || preg_match('/[\x00-\x1f\x7f]/',$item['context_summary'])) throw new MpFeedbackException('feedback_unavailable');
    return array_intersect_key($item,array_fill_keys($keys,true));
}

function mp_feedback_matches_filters(array $item, array $filters): bool
{
    foreach (['model'=>'model','task'=>'task_kind','outcome'=>'outcome','reaction'=>'reaction'] as $filter=>$field) {
        if ($filters[$filter]!=='' && $item[$field]!==$filters[$filter]) return false;
    }
    if ($filters['model_version']!=='' && ($filters['model_version']==='unknown'
        ? $item['model_version']!==null : $item['model_version']!==$filters['model_version'])) return false;
    $day=substr($item['reacted_at'],0,10);
    return ($filters['from']==='' || $day>=$filters['from']) && ($filters['to']==='' || $day<=$filters['to']);
}

/** Both review actions share the same authenticated, size-limited response envelope. */
function mp_feedback_response(array $actor, array $request, ?callable $transport): array
{
    $response = ($transport??'mp_feedback_http')($actor['token'],$request);
    if (is_array($response) && in_array($response['status']??null,[401,403],true)) throw new MpFeedbackException('feedback_not_permitted',403);
    if (is_array($response) && ($response['status']??null)===409) throw new MpFeedbackException('scope_changed',409);
    if (!is_array($response) || ($response['status']??null)!==200 || !is_string($response['body']??null) || strlen($response['body'])>8388608) {
        throw new MpFeedbackException('feedback_unavailable');
    }
    try { $data=json_decode($response['body'],true,8,JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new MpFeedbackException('feedback_unavailable'); }
    if (!is_array($data) || ($data['ok']??null)!==true || ($data['contract']??null)!==MP_FEEDBACK_CONTRACT
        || ($data['tenant_slug']??null)!==$actor['tenant_slug']) throw new MpFeedbackException('feedback_unavailable');
    return $data;
}

function mp_feedback_health_read(array $actor, int $days, ?callable $transport = null): array
{
    if (!in_array($days, [7,30,90], true)) throw new InvalidArgumentException('Choose 7, 30 or 90 days.');
    $data = mp_feedback_response($actor, ['contract'=>MP_FEEDBACK_CONTRACT,'action'=>'help_health','period'=>$days], $transport);
    if (!mp_feedback_exact_keys($data, ['ok','contract','tenant_slug','articles','gaps'])
        || !is_array($data['articles']) || !array_is_list($data['articles'])
        || !is_array($data['gaps']) || !array_is_list($data['gaps']) || count($data['gaps'])>50) {
        throw new MpFeedbackException('feedback_unavailable');
    }
    $seen = [];
    $counts = ['cited','up','down','votes_helpful','votes_unhelpful'];
    foreach ($data['articles'] as $row) {
        if (!is_array($row) || !mp_feedback_exact_keys($row, ['article_id', ...$counts])
            || !mp_feedback_article_id($row['article_id']) || isset($seen[$row['article_id']])) throw new MpFeedbackException('feedback_unavailable');
        $seen[$row['article_id']] = true;
        foreach ($counts as $field) {
            if (!is_int($row[$field]) || $row[$field]<0 || $row[$field]>4294967295) throw new MpFeedbackException('feedback_unavailable');
        }
    }
    $seen = [];
    foreach ($data['gaps'] as $row) {
        if (!is_array($row) || !mp_feedback_exact_keys($row, ['question','count','last_seen'])
            || !is_string($row['question']) || trim($row['question'])==='' || strlen($row['question'])>200
            || preg_match('/[\x00-\x1f\x7f]/', $row['question']) || isset($seen[$row['question']])
            || !is_int($row['count']) || $row['count']<1 || $row['count']>4294967295 || !mp_feedback_utc($row['last_seen'])) {
            throw new MpFeedbackException('feedback_unavailable');
        }
        $seen[$row['question']] = true;
    }
    return $data;
}

/** The response must describe the exact actor tenant and requested slice, never an inferred scope. */
function mp_feedback_read(array $actor, array $query, bool $export = false, ?callable $transport = null): array
{
    $request = ['contract'=>MP_FEEDBACK_CONTRACT,'action'=>$export?'export':'list','filters'=>$query['filters'],'sort'=>$query['sort'],
        'page'=>$export?1:$query['page'],'page_size'=>$export?MP_FEEDBACK_EXPORT_ROWS:$query['page_size']];
    $data = mp_feedback_response($actor, $request, $transport);
    if (!mp_feedback_exact_keys($data,['ok','contract','tenant_slug','page','page_size','has_more','row_count','truncated','items'])
        || $data['page']!==$request['page'] || $data['page_size']!==$request['page_size'] || !is_bool($data['has_more'])
        || !is_array($data['items']) || !array_is_list($data['items']) || count($data['items'])>$request['page_size']
        || $data['row_count']!==count($data['items']) || $data['truncated']!==$data['has_more']) {
        throw new MpFeedbackException('feedback_unavailable');
    }
    $seen=[];
    foreach ($data['items'] as &$item) {
        if (!is_array($item)) throw new MpFeedbackException('feedback_unavailable');
        $item=mp_feedback_item($item);
        if (!mp_feedback_matches_filters($item,$query['filters'])) throw new MpFeedbackException('feedback_unavailable');
        if (isset($seen[$item['response_id']])) throw new MpFeedbackException('feedback_unavailable');
        $seen[$item['response_id']]=true;
    }
    unset($item);
    return $data;
}

/** A client removed while the source read was in flight makes the whole slice stale. */
function mp_feedback_check_customers(array $data, array $customers): void
{
    $allowed=array_fill_keys($customers,true);
    foreach ($data['items'] as $item) if (!isset($allowed[$item['customer_id']])) throw new MpFeedbackException('scope_changed',409);
}

/** Build once in memory: no partial download on failure and no persistent export copy. */
function mp_feedback_csv(array $data, array $query): array
{
    $columns=['id','customer_id','reaction','revision','created_at','reacted_at','expires_at','provider','model','model_version','catalog_version',
        'ai_revision','task_kind','outcome','reason_code','context_kind','context_summary','context_available','context_unavailable_reason',
        'context_redacted','context_truncated','conversation','operation','response_id'];
    $stream=fopen('php://memory','w+');
    if ($stream===false) throw new MpFeedbackException('export_unavailable');
    $truncated=$data['has_more']; $rows=[];
    try {
        $facts=['exported_count','row_cap','export_truncated','filter_model','filter_model_version','filter_task','filter_outcome','filter_reaction','filter_from_utc','filter_through_utc','sort'];
        fputcsv($stream,[...$columns,...$facts],',','"','',"\r\n");
        $size=ftell($stream);
        $measureSuffix=[(string)MP_FEEDBACK_EXPORT_ROWS,(string)MP_FEEDBACK_EXPORT_ROWS,'false'];
        foreach (MP_FEEDBACK_FILTERS as $key) $measureSuffix[]=mp_feedback_csv_cell($query['filters'][$key]);
        $measureSuffix[]=mp_feedback_csv_cell($query['sort']);
        // Measure real CSV bytes (including multibyte text, quotes, filters and count facts).
        foreach ($data['items'] as $item) {
            $row=[];
            foreach ($columns as $key) $row[]=mp_feedback_csv_cell(is_bool($item[$key])?($item[$key]?'true':'false'):$item[$key]);
            ftruncate($stream,0); rewind($stream);
            fputcsv($stream,[...$row,...$measureSuffix],',','"','',"\r\n");
            $rowBytes=ftell($stream);
            if ($size+$rowBytes>MP_FEEDBACK_CSV_BYTES) { $truncated=true; break; }
            $rows[]=$row; $size+=$rowBytes;
        }
        ftruncate($stream,0); rewind($stream);
        fputcsv($stream,[...$columns,...$facts],',','"','',"\r\n");
        $suffix=[(string)count($rows),(string)MP_FEEDBACK_EXPORT_ROWS,$truncated?'true':'false'];
        foreach (MP_FEEDBACK_FILTERS as $key) $suffix[]=mp_feedback_csv_cell($query['filters'][$key]);
        $suffix[]=mp_feedback_csv_cell($query['sort']);
        foreach ($rows as $row) fputcsv($stream,[...$row,...$suffix],',','"','',"\r\n");
        rewind($stream); $csv=stream_get_contents($stream);
        if (!is_string($csv) || strlen($csv)>MP_FEEDBACK_CSV_BYTES) throw new MpFeedbackException('export_unavailable');
        return ['body'=>$csv,'count'=>count($rows),'truncated'=>$truncated];
    } finally { fclose($stream); }
}

function mp_feedback_error_message(string $reason): string
{
    return match ($reason) {
        'feedback_identity_unavailable'=>'Sign in through 8 West ID with your current support account to review feedback.',
        'feedback_not_permitted'=>'Reply feedback requires your current support access in both Milepost and Safeharbor.',
        'scope_changed'=>'Your permitted clients changed during this read. Refresh the feedback results.',
        default=>'Reply feedback is temporarily unavailable. Your other Westy sections remain available.',
    };
}
