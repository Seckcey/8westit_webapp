<?php
/** Exercise the shipping migration, routes and expiry against a disposable two-MSP database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/sql_file.php';
require_once __DIR__.'/help_route_fixture.php';

$host = (string)getenv('MILEPOST_TEST_DB_HOST');
if (getenv('CI')!=='true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || !in_array($host, ['localhost','127.0.0.1'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', (string)getenv('MILEPOST_TEST_DB_NAME'))) {
    fwrite(STDERR, "Requires the disposable CI MySQL database.\n");
    exit(2);
}
$schema = 'milepost_help_health_test_'.bin2hex(random_bytes(6));
$dir = sys_get_temp_dir().'/'.$schema;
$dsn = 'mysql:host='.$host.';port='.(int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$server = new PDO($dsn,getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS'),$options);
$checks = 0;
function health_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    $checks++;
}
$files = ['lib/westy_help_health.php','lib/westy_feedback.php','lib/help_gap_questions.php','lib/westy_workflow_learning.php',
    'lib/westy_lesson_sources.php','lib/westy_routes.php','lib/repair_recipes.php','lib/script_catalog.php',
    'lib/westy_workflow_policy.php','lib/endpoint_shell_policy.php','public/westy_help_health_action.php','public/westy_help_health_export.php'];
$server->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
try {
    mkdir($dir);
    $connection = 'const HEALTH_TEST_DSN='.var_export($dsn.';dbname='.$schema,true).";\n".<<<'PHP'
function db(): PDO {
    static $pdo;
    return $pdo ??= new PDO(HEALTH_TEST_DSN,getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
PHP;
    help_fixture_install($dir, dirname(__DIR__).'/resources/help', $connection);
    foreach ($files as $file) copy(dirname(__DIR__).'/'.$file, $dir.'/'.$file);
    // The route uses its normal lookup and save. Replace only outbound HTTP in the private fixture.
    $feedbackFile = $dir.'/lib/westy_feedback.php';
    $feedback = str_replace('function mp_feedback_http(', 'function unused_fixture_http(', file_get_contents($feedbackFile), $replaced);
    if ($replaced !== 1) throw new LogicException('Missing HTTP fixture boundary');
    file_put_contents($feedbackFile, $feedback);
    $auth = file_get_contents(dirname(__DIR__).'/lib/auth.php');
    if (preg_match('/^function require_admin\(.*?^\}/ms',$auth,$guard)!==1) throw new LogicException('Missing administrator guard');
    file_put_contents($dir.'/lib/auth.php', "\n".$guard[0]."\n".<<<'PHP'
require_once __DIR__.'/tenancy.php';
tenant_bind((int)current_user()['tenant_id']);
$_SESSION = ['suite_subject'=>'fixture-admin','suite_role'=>'admin','suite_tenant_slug'=>'north'];
$_COOKIE['ewid_token'] = 'fixture.admin.token';
function require_login(?string $returnTo = null): array { return current_user() + ['suite_subject'=>'fixture-admin']; }
function auth_tenant_row(int $id): array { return ['id'=>$id]; }
function suite_sso_session_decision(): array { return ['ok'=>true]; }
function suite_sso_current_claims_reason(): array {
    global $fixture;
    if (!isset($fixture['portalStatus'])) error_log('Unexpected portal access for a local row');
    return [['sub'=>'fixture-admin','8west:tenant'=>'north','8west:role'=>'admin','8west:products'=>['milepost']]];
}
function mp_feedback_http(string $token, array $request, int $connect, int $timeout): array {
    global $fixture;
    $status = $fixture['portalStatus'] ?? 503;
    $body = ['ok'=>true,'contract'=>MP_FEEDBACK_CONTRACT,'tenant_slug'=>'north','gaps'=>[],'articles'=>[
        ['article_id'=>'co-chat','cited'=>0,'up'=>0,'down'=>0,'votes_helpful'=>0,'votes_unhelpful'=>8],
    ]];
    return ['status'=>$status,'body'=>json_encode($body)];
}
PHP, FILE_APPEND);
    require_once $dir.'/lib/tenancy.php';
    require_once $dir.'/lib/westy_help_health.php';
    require_once $dir.'/lib/help_gap_questions.php';
    $pdo = db();
    foreach (mp_test_sql_statements(file_get_contents(dirname(__DIR__).'/db/schema.sql')) as $statement) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (users|tenants) \(/mi',$statement)) $pdo->exec($statement);
    }
    $pdo->exec("ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1;
        CREATE TABLE clients(tenant_id INT,suite_customer_id CHAR(36));
        INSERT INTO clients VALUES(1,'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')");
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-11-26_help_article_votes.sql'));
    foreach ([1,2] as $pass) mp_test_execute_sql_file($pdo, mp_test_migration('2026-11-28_help_health.sql'));
    $pdo->exec("INSERT INTO tenants(id,slug,name) VALUES(1,'north','North'),(2,'south','South');
        INSERT INTO users(id,tenant_id,username,password_hash,role) VALUES(11,1,'north-admin','','admin'),(12,1,'north-tech','','tech'),(21,2,'south-admin','','admin')");
    $admin = ['id'=>11,'tenant_id'=>1,'role'=>'admin'];
    $second = ['id'=>21,'tenant_id'=>2,'role'=>'admin'];
    $gap = '=Where is the map?';
    $record = static fn(array $user, string $question, array $matches = []) =>
        tenant_scope($user['tenant_id'], static fn()=>mp_help_gap_record($user,$question,$matches,$pdo));
    $waits = static fn()=>$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout,@@SESSION.lock_wait_timeout')->fetch(PDO::FETCH_NUM);
    $before = $waits();
    $pdo->beginTransaction();
    $record($admin,'How is a partial match recorded?', [['id'=>'x','covers'=>false]]);
    $record($admin,'How is a covered match recorded?', [['id'=>'x','covers'=>true]]);
    $record($admin,'How is a legacy match recorded?', [['id'=>'x']]);
    health_check($pdo->query('SELECT question FROM help_gap_questions')->fetchAll(PDO::FETCH_COLUMN) === ['How is a partial match recorded?'],
        'only the explicitly uncovered match inserts a gap');
    $pdo->rollBack();
    for ($i=0; $i<4; $i++) $record($admin,$gap);
    $record($second,'Where is the foreign map?');
    $record(['id'=>21,'tenant_id'=>1,'role'=>'admin'],'How to forge membership?');
    health_check($before===$waits() && (int)$pdo->query('SELECT COUNT(*) FROM help_gap_questions')->fetchColumn()===5,
        'bounded gap recording restores session waits and checks current membership');
    health_check((int)$pdo->query('SELECT MIN(TIMESTAMPDIFF(DAY,created_at,expires_at)) FROM help_gap_questions')->fetchColumn()===90,
        'stored gap lifetime is 90 days');
    $key = mp_help_health_gap_key('technician',$gap);
    $post = ['csrf'=>'test-session-token','hh_days'=>'7','hh_page'=>'1','kind'=>'gap','key'=>$key,'state'=>'marked'];
    $route = static function (string $role, int $id, int $tenant, array $post, ?int $portalStatus = null) use ($dir): int {
        [$status,$body,$log] = help_fixture_request($dir,'westy_help_health_action.php',
            ['role'=>$role,'userId'=>$id,'tenantId'=>$tenant,'method'=>'POST','post'=>$post,'portalStatus'=>$portalStatus]);
        health_check($log==='', 'action emits no diagnostic or question text');
        if ($portalStatus === 503) health_check($body==='Customer portal data is unavailable right now, try again', 'remote outage has a retry message');
        return $status;
    };
    $download = static function (string $role, int $id, int $tenant) use ($dir): array {
        return help_fixture_request($dir,'westy_help_health_export.php',['role'=>$role,'userId'=>$id,'tenantId'=>$tenant,'method'=>'GET']);
    };
    foreach (['marked','dismissed'] as $state) {
        health_check($route('tech',12,1,['state'=>$state]+$post)===403, 'technician is forbidden to '.$state);
    }
    health_check($download('tech',12,1)[0]===403 && $route('admin',11,1,['csrf'=>'wrong']+$post)===403,
        'administrator export and form CSRF are enforced');
    health_check($route('admin',21,2,$post+['tenant_id'=>1])===404, 'foreign gap key and caller tenant cannot address a row');
    $pdo->exec("INSERT INTO help_article_votes(tenant_id,user_id,article_id,helpful,created_at,updated_at,expires_at)
        VALUES(1,11,'co-chat',0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 DAY),
        (1,11,'mp-find-computer',0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 DAY);
        INSERT INTO help_health_marks(tenant_id,row_kind,row_key,state,metric,user_id) VALUES(1,'unhelpful_guide','co-chat','marked',8,11)");
    foreach (['marked','dismissed'] as $state) {
        health_check($route('admin',11,1,['kind'=>'unhelpful_guide','key'=>'mp-find-computer','state'=>$state]+$post)===303,
            'staff-only votes can be '.$state.' during an outage');
        foreach ([['gap',mp_help_health_gap_key('customer',$gap)],['disliked_answer','123'],['unhelpful_guide','co-chat'],
            ['unhelpful_guide','formerly-shared-guide']] as [$kind,$rowKey]) {
            health_check($route('admin',11,1,['kind'=>$kind,'key'=>$rowKey,'state'=>$state]+$post,503)===503,
                "$state $kind waits for its source even when the row is absent locally");
        }
    }
    $baseline = $pdo->query("SELECT state,metric FROM help_health_marks WHERE row_key='co-chat'")->fetch();
    health_check($baseline['state']==='marked' && (int)$baseline['metric']===8
        && (int)$pdo->query('SELECT COUNT(*) FROM help_health_marks')->fetchColumn()===2,
        'both failed actions preserve the complete metric and leave absent rows unsaved');
    health_check($route('admin',11,1,['kind'=>'gap','key'=>mp_help_health_gap_key('customer',$gap)]+$post,200)===404,
        'a healthy source confirms a customer question is absent');
    health_check($route('admin',11,1,['kind'=>'unhelpful_guide','key'=>'co-chat']+$post,200)===303
        && (int)$pdo->query("SELECT metric FROM help_health_marks WHERE row_key='co-chat'")->fetchColumn()===9,
        'after recovery the saved metric includes all eight portal votes and the local vote');
    health_check($route('admin',11,1,$post+['metric'=>999,'title'=>'forged'])===303, 'mark uses the current source metric');
    [$status,$csv,$log] = $download('admin',11,1);
    health_check($status===200 && $log==='' && str_contains($csv,"'".$gap)
        && str_contains($csv,',4,north-admin,') && !str_contains($csv,'forged'), 'marked-only CSV neutralizes formulas and records the actor, actual count and time');
    health_check(!str_contains($download('admin',21,2)[1],$key), 'another MSP cannot export the mark');
    $offline = static fn()=>throw new RuntimeException('fixture offline');
    $rows = static fn()=>mp_help_health_view($pdo,$admin,1,7,1,$offline)['rows'];
    health_check($route('admin',11,1,['state'=>'dismissed']+$post)===303 && !isset($rows()['gap/'.$key])
        && !str_contains($download('admin',11,1)[1],$key), 'dismissal hides the row and removes it from CSV');
    $record($admin,$gap);
    health_check(!isset($rows()['gap/'.$key]), '4 to 5 stays dismissed');
    $record($admin,$gap);
    health_check($rows()['gap/'.$key]['metric']===6, '4 to 6 returns at exactly 50 percent');
    health_check($route('admin',11,1,$post)===303, 'resurfaced issue can be marked again');
    $pdo->exec("UPDATE help_gap_questions SET expires_at=UTC_TIMESTAMP() WHERE tenant_id=1;
        INSERT INTO help_gap_questions(tenant_id,user_id,surface,question,created_at) VALUES
        (2,21,'technician','Foreign expired row',UTC_TIMESTAMP()-INTERVAL 91 DAY),
        (1,12,'technician','Retained row',UTC_TIMESTAMP())");
    health_check(mp_help_gap_expire($pdo,1)===6 && mp_help_gap_expire($pdo,1)===0
        && (int)$pdo->query('SELECT COUNT(*) FROM help_gap_questions WHERE tenant_id=2')->fetchColumn()===2,
        'expiry is rerunnable, keeps unexpired rows and never crosses MSPs');
    $csv = $download('admin',11,1)[1];
    health_check(str_contains($csv,$key) && str_contains($csv,'Question text unavailable') && !str_contains($csv,$gap),
        'expiry removes question text even when its decision remains marked');
    $pdo->exec('DELETE FROM users WHERE id IN (11,12)');
    health_check($pdo->query('SELECT user_id FROM help_health_marks WHERE tenant_id=1')->fetchColumn()===null
        && $pdo->query('SELECT user_id FROM help_gap_questions WHERE tenant_id=1')->fetchColumn()===null,
        'removing a user clears both optional user references');
    $pdo->exec('DELETE FROM tenants WHERE id=1');
    health_check((int)$pdo->query('SELECT COUNT(*) FROM help_health_marks')->fetchColumn()===0
        && (int)$pdo->query('SELECT COUNT(*) FROM help_gap_questions')->fetchColumn()===2, 'tenant erasure cascades only that MSP');
    echo "$checks Help health MySQL checks passed\n";
} finally {
    $server->exec("DROP DATABASE $schema");
    foreach ($files as $file) if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    if (is_dir($dir)) { help_fixture_cleanup($dir); rmdir($dir); }
}
