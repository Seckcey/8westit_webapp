<?php
/** Real automatic candidate SQL and cron/intake control flow, using a disposable two-tenant DB. CI only. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || !$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$schema = 'milepost_alert_age_test_' . bin2hex(random_bytes(6));
$config = ['db' => ['host' => $host, 'port' => (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306), 'name' => $schema,
    'user' => getenv('MILEPOST_TEST_DB_USER'), 'pass' => getenv('MILEPOST_TEST_DB_PASS') ?: '', 'charset' => 'utf8mb4'],
    'automation' => ['enabled' => true]];
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$dsn = 'mysql:host=' . $host . ';port=' . $config['db']['port'];
$admin = new PDO($dsn, $config['db']['user'], $config['db']['pass'], $options);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
$root = sys_get_temp_dir() . '/mp-alert-age-mysql-' . bin2hex(random_bytes(8));
$checks = 0;
function aam_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
function aam_run(string $file): void {
    $p = proc_open([PHP_BINARY, $file], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('Unable to start autonomous age fixture');
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($p) !== 0 || $err !== '' || str_contains($out, 'internal_error=')) throw new RuntimeException('Autonomous age fixture failed');
}
try {
    $pdo = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $config['db']['user'], $config['db']['pass'], $options);
    $pdo->exec("SET time_zone='+00:00'");
    foreach ([
        'tenants(id INT PRIMARY KEY,status VARCHAR(10))',
        'clients(id INT PRIMARY KEY,tenant_id INT,suite_customer_id VARCHAR(40))',
        'agents(id INT PRIMARY KEY,tenant_id INT,client_id INT,is_archived INT,is_isolated INT,isolated INT,os_name VARCHAR(40),last_seen_at DATETIME)',
        'alerts(id INT PRIMARY KEY,agent_id INT,rule_key VARCHAR(40),metric_key VARCHAR(40),instance VARCHAR(40),severity VARCHAR(20),status VARCHAR(10),opened_at DATETIME)',
        'automations(id INT PRIMARY KEY,tenant_id INT,is_enabled INT,max_per_day INT)',
        'users(id INT PRIMARY KEY,tenant_id INT,is_active INT,role VARCHAR(10),westy_permission VARCHAR(10))',
        'westy_alert_workflows(id INT PRIMARY KEY,tenant_id INT,alert_id INT)',
        'westy_alert_queue_items(id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,queue_id INT,alert_id INT,status VARCHAR(20),reason VARCHAR(40),session_id INT,
            started_at DATETIME,finished_at DATETIME,agent_id INT,client_id INT,customer_id VARCHAR(40),rule_key VARCHAR(40))',
        'westy_alert_queues(id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,created_at DATETIME,status VARCHAR(20),reason VARCHAR(40),active_tenant INT)',
        'westy_automatic_queue_origins(tenant_id INT,queue_id INT,policy_revision INT,created_at DATETIME)',
        'dispatched(tenant_id INT,alert_id INT)', 'intake(tenant_id INT,alert_id INT)', 'continued(tenant_id INT,detail TEXT)',
    ] as $table) $pdo->exec('CREATE TABLE ' . $table . ' ENGINE=InnoDB');
    $pdo->exec("INSERT INTO tenants VALUES(1,'active'),(2,'active'); INSERT INTO clients VALUES(1,1,'synthetic-one'),(2,2,'synthetic-two');
        INSERT INTO agents VALUES(1,1,1,0,0,0,'Windows 11',UTC_TIMESTAMP()),(2,2,2,0,0,0,'Windows 11',UTC_TIMESTAMP());
        INSERT INTO automations VALUES(1,1,1,0),(2,2,1,0); INSERT INTO users VALUES(1,1,1,'admin','auto'),(2,2,1,'admin','auto')");
    $insert = $pdo->prepare("INSERT INTO alerts VALUES(?,?,'cpu','cpu','','warning',?,?)");
    foreach ([1 => 0, 2 => 100] as $agent => $offset) {
        foreach ([[1, 'open', 60], [2, 'open', 25200], [3, 'acked', 60], [4, 'acked', 25200], [5, 'open', 2700], [90, 'open', 60]] as [$id, $state, $age]) {
            $insert->execute([$offset + $id, $agent, $state, gmdate('Y-m-d H:i:s', time() - $age)]);
        }
        // These old low-id candidates would starve id 90 if age filtering happened after LIMIT 50.
        foreach (range(10, 89) as $id) $insert->execute([$offset + $id, $agent, 'open', gmdate('Y-m-d H:i:s', time() - 25200)]);
    }
    $before = $pdo->query('SELECT * FROM alerts ORDER BY id')->fetchAll();
    foreach (['lib', 'cron', 'config'] as $dir) { if (!mkdir($root . '/' . $dir, 0700, true)) throw new RuntimeException('Unable to create age fixture'); }
    copy(__DIR__ . '/../cron/automation_run.php', $root . '/cron/automation_run.php');
    foreach (['automation_alert_age.php', 'westy_automatic_queue.php','ai_staff.php','westy_stop.php','westy_routes.php','westy_queue_policy.php'] as $file) copy(__DIR__ . '/../lib/' . $file, $root . '/lib/' . $file);
    copy(__DIR__ . '/fixtures/tenant_context_memo.php', $root . '/lib/tenant_context_memo.php');
    $runtime = <<<'PHP'
<?php
declare(strict_types=1);
require_once __DIR__.'/tenant_context_memo.php';
$CONFIG = require __DIR__.'/../config/config.php';
function cfg(string $key, mixed $default=null): mixed {global $CONFIG;return $CONFIG[$key]??$default;}
function db(): PDO {static $p;if(!$p){$d=cfg('db');$p=new PDO('mysql:host='.$d['host'].';port='.$d['port'].';dbname='.$d['name'].';charset=utf8mb4',$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$p->exec("SET time_zone='+00:00'");}return $p;}
function tenant_require(): int {return $GLOBALS['tenant'];}
function tenant_query(PDO $p,string $sql,array $args=[]): PDOStatement {$s=$p->prepare($sql);$s->execute($args);return $s;}
function mp_run_active_tenants(PDO $p,callable $fn): array {$count=0;foreach([1,2] as $t){$GLOBALS['tenant']=$t;$fn();$count++;}return ['attempted'=>$count,'failed'=>0,'exit_code'=>0];}
function automation_enabled(): bool {return true;}
function self_healing_v2_policy_attach_many(PDO $p,array $autos): array {return $autos;}
function automation_matches(array $a,array $al): bool {return true;}
function automation_approval_guarded(): void {}
function automation_dispatch_candidate(int $id,array $al): array {tenant_query(db(),'INSERT INTO dispatched VALUES(?,?)',[tenant_require(),$al['id']]);return ['ok'=>true];}
function westy_policy_read(PDO $p,bool $lock=false): array {return ['revision'=>1,'capabilities'=>['alert_automation'=>true,'diagnostics'=>true,'automatic_diagnostics'=>true]];}
function westy_queue_enabled(): bool {return true;}
function westy_queue_active(PDO $p): ?array {return null;}
function westy_intake_state(PDO $p,bool $lock=false): array {return ['stopped'=>false,'revision'=>1,'after_alert_id'=>0];}
function ai_tenant_readiness(int $t): array {return ['ready'=>true];}
function westy_policy_user_level(PDO $p,int $id,string $level): string {return 'auto';}
function westy_queue_alert(PDO $p,int $id): ?array {$al=tenant_query($p,'SELECT al.*,c.suite_customer_id FROM alerts al JOIN agents a ON a.id=al.agent_id JOIN clients c ON c.id=a.client_id WHERE al.id=? AND a.tenant_id=?',[$id,tenant_require()])->fetch();$a=tenant_query($p,'SELECT * FROM agents WHERE id=?',[$al['agent_id']])->fetch();return ['alert'=>$al,'agent'=>$a];}
function westy_adaptive_intake_ready(PDO $p,array $a): bool {return true;}
function westy_queue_readiness(PDO $p,array $c,bool $live=false): array {return [];}
function mp_active_tenant_write(PDO $p,int $t,callable $fn): mixed {$p->beginTransaction();try{$r=$fn();$p->commit();return $r;}catch(Throwable $e){$p->rollBack();throw $e;}}
function westy_policy_allows(PDO $p,string $cap): bool {return true;}
function westy_intake_update(PDO $p,int $revision,int $cursor,bool $stopped): void {}
function westy_workflow_uuid(): string {return 'synthetic';}
function westy_sponsor_active(PDO $p,bool $lock=false): ?array {return ['user_id'=>tenant_require()];}
function westy_queue_start(PDO $p,int $uid,array $ids,string $request,bool $automatic=false): array {
    $tid=tenant_require();tenant_query($p,"INSERT INTO westy_alert_queues(tenant_id,created_at,status,reason) VALUES(?,UTC_TIMESTAMP(),'completed','complete')",[$tid]);
    $qid=(int)$p->lastInsertId();
    foreach($ids as $id){
        tenant_query($p,'INSERT INTO intake VALUES(?,?)',[$tid,$id]);
        $ctx=westy_queue_alert($p,$id);
        tenant_query($p,"INSERT INTO westy_alert_queue_items(tenant_id,queue_id,alert_id,status,reason,finished_at,agent_id,client_id,customer_id,rule_key)
            VALUES(?,?,?,'deferred','device_offline',UTC_TIMESTAMP(),?,?,?,?)",[$tid,$qid,$id,$ctx['agent']['id'],$ctx['agent']['client_id'],$ctx['alert']['suite_customer_id'],$ctx['alert']['rule_key']]);
    }
    return tenant_query($p,'SELECT id,created_at FROM westy_alert_queues WHERE tenant_id=? AND id=?',[$tid,$qid])->fetch();
}
function repair_execution_staff_assert_idle(PDO $p,int $agent,int $uid):void{if(!$p->inTransaction())throw new LogicException('expected protected admission');}
function mp_audit_write(PDO $p,int $tenant,?int $uid,?int $agent,string $action,string $detail,string $ip,bool $required):void{
    if($action==='westy_queue_continued'&&$required)tenant_query($p,'INSERT INTO continued VALUES(?,?)',[$tenant,$detail]);
}
function westy_queue_event(PDO $p,array $q,string $event,string $reason,int $uid): void {}
PHP;
    file_put_contents($root . '/lib/runtime.php', $runtime);
    foreach (['automation.php', 'tenancy.php', 'automation_approval.php', 'automation_dispatch.php', 'westy_adaptive.php'] as $file) {
        file_put_contents($root . '/lib/' . $file, "<?php require_once __DIR__.'/runtime.php';");
    }
    file_put_contents($root . '/queue.php', "<?php require __DIR__.'/lib/runtime.php'; require __DIR__.'/lib/westy_automatic_queue.php'; mp_run_active_tenants(db(),static function():void{westy_automatic_queue_start(db());});");
    foreach ([360, 30] as $minutes) {
        $config['automation'] = ['enabled' => true];
        if ($minutes !== 360) $config['automation']['max_alert_age_min'] = $minutes;
        file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
        $pdo->exec('DELETE FROM dispatched; DELETE FROM intake; DELETE FROM westy_automatic_queue_origins; DELETE FROM westy_alert_queue_items; DELETE FROM westy_alert_queues');
        aam_run($root . '/cron/automation_run.php');
        aam_run($root . '/queue.php');
        $dispatchIds = $pdo->query('SELECT alert_id FROM dispatched ORDER BY alert_id')->fetchAll(PDO::FETCH_COLUMN);
        $intakeIds = $pdo->query('SELECT alert_id FROM intake ORDER BY alert_id')->fetchAll(PDO::FETCH_COLUMN);
        $expectedDispatch = $minutes === 360 ? [1,5,90,101,105,190] : [1,90,101,190];
        $expectedIntake = $minutes === 360 ? [1,3,5,90,101,103,105,190] : [1,3,90,101,103,190];
        aam_check($dispatchIds === $expectedDispatch, 'actual runner selects only in-window open alerts across tenants');
        aam_check($intakeIds === $expectedIntake, 'actual automatic intake filters open/acked age before LIMIT without starving recent alerts');
        aam_check($pdo->query('SELECT * FROM alerts ORDER BY id')->fetchAll() === $before, 'skipped alerts and all alert history stay available to humans');
        aam_check((int)$pdo->query('SELECT COUNT(*) FROM dispatched d JOIN alerts al ON al.id=d.alert_id JOIN agents a ON a.id=al.agent_id WHERE d.tenant_id<>a.tenant_id')->fetchColumn() === 0, 'age policy preserves exact tenant ownership');
        // The device previously deferred alert 4 while it was fresh. None of the other
        // seven-hour alerts, including tenant two's matching low IDs, acquire its exception.
        $pdo->exec("INSERT INTO westy_alert_queues(tenant_id,created_at,status,reason) VALUES(1,UTC_TIMESTAMP()-INTERVAL 7 HOUR,'completed','complete')");
        $previous=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO westy_automatic_queue_origins VALUES(1,?,1,UTC_TIMESTAMP()-INTERVAL 7 HOUR)')->execute([$previous]);
        $pdo->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,alert_id,status,reason,finished_at,agent_id,client_id,customer_id,rule_key)
            VALUES(1,?,4,'deferred','device_offline',UTC_TIMESTAMP()-INTERVAL 7 HOUR,1,1,'synthetic-one','cpu')")->execute([$previous]);
        aam_run($root.'/queue.php');aam_run($root.'/queue.php');
        aam_check((int)$pdo->query('SELECT COUNT(*) FROM intake WHERE tenant_id=1 AND alert_id=4')->fetchColumn()===1
            && (int)$pdo->query("SELECT COUNT(*) FROM continued WHERE tenant_id=1 AND detail LIKE '% alert=4 % aged=1'")->fetchColumn()===1,
            'one prior in-window queue permits exactly one late intake even after another offline defer');
        $pdo->exec('DELETE FROM continued');
    }
} finally {
    foreach (['lib', 'cron', 'config'] as $dir) {
        foreach (glob($root . '/' . $dir . '/*.php') ?: [] as $file) unlink($file);
        if (is_dir($root . '/' . $dir)) rmdir($root . '/' . $dir);
    }
    if (is_file($root . '/queue.php')) unlink($root . '/queue.php');
    if (is_dir($root)) rmdir($root);
    $admin->exec("DROP DATABASE `$schema`");
}
echo "AUTOMATION ALERT AGE MYSQL TESTS PASSED: $checks checks\n";
