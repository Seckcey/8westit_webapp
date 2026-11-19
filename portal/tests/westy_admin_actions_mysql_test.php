<?php
/** Real MySQL ENUMs, append-only history, rollback and two independent PHP request processes. */
declare(strict_types=1);
require __DIR__.'/westy_admin_actions_fixture.php';
require_once __DIR__.'/sql_file.php';

/** MySQL has materialized this buffered SELECT before the independent editor is allowed to write. */
final class WaPolicyReadStatement extends PDOStatement
{
    protected function __construct(private Closure $afterRead) {}

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if ($ok && str_contains($this->queryString, 'FROM policies t')) ($this->afterRead)();
        return $ok;
    }
}

$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (getenv('CI') !== 'true' || !in_array($host,['localhost','127.0.0.1'],true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$dsn = 'mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
$connect = static fn(string $database='')=>new PDO($dsn.($database===''?'':';dbname='.$database),
    getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS') ?: '',
    [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$child = ($argv[1] ?? null) === 'request';
$schema = $child ? ($argv[2] ?? '') : $base.'_settings_'.bin2hex(random_bytes(4));
if (!preg_match('/\A'.preg_quote($base,'/').'_settings_[a-f0-9]{8}\z/D',$schema)) exit(2);
$signIn = static function () use ($connect,$schema): PDO {
    $p=$GLOBALS['wa_pdo']=$connect($schema); $p->exec("SET time_zone='+00:00'");
    $root = wa_application();
    require_once "$root/lib/ai_staff.php";
    $GLOBALS['wa_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
    $_SERVER['REQUEST_METHOD']='POST'; $_POST=['csrf'=>'synthetic-form'];
    $GLOBALS['CONFIG']=[];
    return $p;
};
if ($child) {
    $p=$signIn();
    $key=$argv[3];
    $action=['key'=>'builtin_fix_off','args'=>json_encode(['catalog_key'=>$key],JSON_THROW_ON_ERROR)];
    $result=wa_checked($p,static fn()=>westy_admin_chat_action($p,current_user(),'Turn off '.$key.'.',$action,false,
        static function () use ($action): array {
            // The normal candidate has been validated. The parent controls commit order without a sleep.
            fwrite(STDOUT,"READY\n"); fflush(STDOUT);
            if (trim((string)fgets(STDIN))!=='continue') throw new RuntimeException('Worker barrier closed');
            return ['ok'=>true,'data'=>['action'=>$action]];
        }));
    echo $result['reason'] . "\n";
    exit(0);
}
$spawn = static function (string $key) use ($schema): array {
    $proc=proc_open([PHP_BINARY,__FILE__,'request',$schema,$key],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not start fixture request');
    stream_set_timeout($pipes[1],20);
    if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('Fixture request did not reach confirmation');
    return [$proc,$pipes];
};
$release = static function (array $worker): void {
    fwrite($worker[1][0],"continue\n"); fclose($worker[1][0]);
};
$finish = static function (array $worker): string {
    [$proc,$pipes]=$worker;
    $reason=trim((string)fgets($pipes[1])); fclose($pipes[1]);
    $error=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc)!==0 || $reason==='') throw new RuntimeException('Fixture request failed: '.$error);
    return $reason;
};

$server=$connect();
$server->exec("CREATE DATABASE \x60$schema\x60 CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
try {
    $p=$signIn();
    $setup="CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(64),status VARCHAR(20));
        CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,role VARCHAR(20),is_active TINYINT);
        CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,UNIQUE KEY uq_client(tenant_id,id));
        CREATE TABLE westy_tenant_sponsors(tenant_id INT PRIMARY KEY,user_id INT,accepted_at DATETIME,revoked_at DATETIME);
        CREATE TABLE westy_automatic_intake(tenant_id INT PRIMARY KEY,revision INT,after_alert_id INT,stopped INT);
        CREATE TABLE westy_automatic_queue_origins(tenant_id INT,queue_id INT,policy_revision INT);
        CREATE TABLE westy_tenant_policies(tenant_id INT,revision INT,capabilities_json JSON);
        CREATE TABLE policies(id INT PRIMARY KEY,tenant_id INT,name VARCHAR(80),description VARCHAR(80),doc_json JSON);
        CREATE TABLE policy_assignments(tenant_id INT,policy_id INT,scope_type VARCHAR(20),scope_id INT,is_enabled TINYINT);
        CREATE TABLE automation_approval_decisions(id INT PRIMARY KEY,tenant_id INT,note VARCHAR(40));
        CREATE TABLE audit_log(id INT AUTO_INCREMENT PRIMARY KEY,tenant_id INT,user_id INT,agent_id INT,action VARCHAR(64),detail VARCHAR(512),ip VARCHAR(45),
            actor_type VARCHAR(20),ai_staff_id INT,on_behalf_of_user_id INT,case_owner_user_id INT);
        INSERT INTO tenants VALUES(1,'fixture','active'); INSERT INTO users VALUES(1,1,'admin',1);
        INSERT INTO westy_tenant_sponsors VALUES(1,1,UTC_TIMESTAMP(),NULL);
        INSERT INTO westy_automatic_intake VALUES(1,1,0,0);
        INSERT INTO automation_approval_decisions VALUES(1,1,'must survive'),(2,2,'other tenant');";
    foreach (mp_test_sql_statements($setup) as $sql) $p->exec($sql);
    // Use the shipped S3 tables and immutable-history triggers, then the entire S4 migration.
    $s3=file_get_contents(mp_test_migration('2026-11-18_ai_staff_registry.sql'));
    foreach (mp_test_sql_statements($s3) as $sql) {
        if (preg_match('/\bCREATE (?:TABLE (?:ai_actions|ai_staff_members|ai_staff_caps)\s*\(|TRIGGER ai_actions_)/i',$sql)) $p->exec($sql);
    }
    $p->exec("INSERT INTO ai_staff_members(id,tenant_id,role_key,display_name,actor_key) VALUES(7,1,'l1_tech','Synthetic Westy','fixture:l1')");
    $p->exec('INSERT INTO ai_staff_caps(tenant_id) VALUES(1)');
    $actor=ai_staff_member($p,'l1_tech');
    $checkLegacy = static function () use ($p,$actor): void {
        $p->beginTransaction();
        try {
            $threw=false;
            try { ai_staff_action($p,$actor,'recorded','synthetic',['action_class'=>'A2']); }
            catch (Throwable $e) { $threw=true; }
            wa_check($threw,'a predecessor ENUM refused A2');
        } finally { $p->rollBack(); }
    };
    $mode=$p->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    foreach (['STRICT_TRANS_TABLES',''] as $sqlMode) { $p->exec('SET SESSION sql_mode='.$p->quote($sqlMode)); $checkLegacy(); }
    $p->exec('SET SESSION sql_mode='.$p->quote($mode));
    mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
    $checkLegacy();
    $p->beginTransaction(); ai_staff_action($p,$actor,'recorded','fixture',['action_class'=>'C1']); $p->commit();
    $history=$p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll();
    $migration=mp_test_migration('2026-11-19_westy_admin_actions.sql');
    mp_test_execute_sql_file($p,$migration);
    wa_check($p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll()===$history,'migration preserved old history');
    wa_reason('builtin_fix_off',['catalog_key'=>'fix_restart_spooler'],'saved');
    wa_reason('builtin_fix_on',['catalog_key'=>'fix_restart_spooler'],'saved');
    $history=$p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll();
    $overrides=$p->query('SELECT * FROM westy_recipe_overrides')->fetchAll();
    mp_test_execute_sql_file($p,$migration);
    wa_check($p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll()===$history
        && $p->query('SELECT * FROM westy_recipe_overrides')->fetchAll()===$overrides
        && array_column($history,'action_class')===['C1','A1','A2'],'migration rerun preserves both new classes and overrides');
    foreach (['UPDATE ai_actions SET action=action','DELETE FROM ai_actions'] as $sql) {
        $blocked=false; try { $p->exec($sql); } catch (PDOException $e) { $blocked=$e->getCode()==='45000'; }
        wa_check($blocked,'immutable trigger after migration');
    }
    foreach (['audit_log','ai_actions'] as $table) {
        $p->exec("CREATE TRIGGER fixture_refusal BEFORE INSERT ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic'");
        try {
            $audit=$p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll();
            wa_reason('builtin_fix_off',['catalog_key'=>'fix_restart_spooler'],'storage_unavailable');
            wa_check($p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll()===$audit
                && $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll()===$history
                && $p->query('SELECT * FROM westy_recipe_overrides')->fetchAll()===$overrides,'transaction rollback at '.$table);
        } finally { $p->exec('DROP TRIGGER fixture_refusal'); }
    }

    $approvalBefore=wa_approvals($p);
    $worker=$spawn('fix_restart_spooler');
    $p->beginTransaction();
    $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
    $p->exec('UPDATE westy_automatic_intake SET stopped=1 WHERE tenant_id=1');
    $release($worker); $p->commit();
    wa_check($finish($worker)==='intake_stopped' && $p->query('SELECT * FROM westy_recipe_overrides')->fetchAll()===$overrides
        && $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll()===$history,'Stop committed after validation refused before the write');
    $p->exec('UPDATE westy_automatic_intake SET stopped=0 WHERE tenant_id=1');
    $p->prepare('INSERT INTO policies VALUES(1,1,?,?,?)')->execute(['Office','Keep this',
        '{"thresholds":{},"patch_settings":{"0":"retain"},"future":9007199254740997,"monitor_services":["Existing"]}']);
    $siblings=static fn()=>$p->query("SELECT CAST(JSON_REMOVE(doc_json,'$.monitor_services','$.monitor_event_logs') AS CHAR) FROM policies WHERE id=1")->fetchColumn();
    $before=$siblings();
    wa_reason('policy_monitor_add',['policy'=>'Office','list'=>'monitor_services','values'=>['Spooler']],'saved');
    wa_check($siblings()===$before,'MySQL retained every sibling JSON value on add');
    wa_reason('policy_monitor_remove',['policy'=>'Office','list'=>'monitor_services','values'=>['Existing']],'saved');
    wa_reason('policy_event_logs_set',['policy'=>'Office','enabled'=>true,'interval_minutes'=>17],'saved');
    $policy=$p->query('SELECT name,description,doc_json FROM policies WHERE id=1')->fetch();
    $doc=json_decode($policy['doc_json'],true,512,JSON_THROW_ON_ERROR);
    wa_check($siblings()===$before && $policy['name']==='Office' && $policy['description']==='Keep this'
        && $doc['monitor_services']===['Spooler'] && $doc['monitor_event_logs']['enabled']===true
        && $doc['monitor_event_logs']['interval_minutes']===17,'MySQL retained JSON types and untouched policy fields');

    $p->exec("INSERT INTO policies VALUES(2,1,'Desk policy','Concurrent edit','{}')");
    $editor = $connect($schema);
    $editor->exec('SET SESSION innodb_lock_wait_timeout=2');
    $edit = $editor->prepare('UPDATE policies SET name=?,doc_json=? WHERE tenant_id=1 AND id=2');
    $statementClass = $p->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $settingsHistory = static fn() => [
        $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll(),
        $p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll(),
    ];
    foreach ([
        ['Desk policy','Désk policy','Spooler','target_missing'],
        ['Désk policy','DÉSK POLICY','WinRM','saved'],
    ] as [$requestedName,$newName,$service,$expected]) {
        $before = $settingsHistory();
        $edited = false;
        $afterRead = static function () use ($edit,$newName,$service,&$edited): void {
            if ($edited) return;
            $edit->execute([$newName,json_encode(['monitor_services'=>[$service]],JSON_THROW_ON_ERROR)]);
            $edited = true;
        };
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS, [WaPolicyReadStatement::class,[$afterRead]]);
        try {
            wa_reason('policy_monitor_add',['policy'=>$requestedName,'list'=>'monitor_services','values'=>['BITS']],$expected);
        } finally {
            $p->setAttribute(PDO::ATTR_STATEMENT_CLASS, $statementClass);
        }
        wa_check($edited, 'independent edit committed between candidate selection and the primary-key lock');
        $current = $p->query('SELECT name,doc_json FROM policies WHERE tenant_id=1 AND id=2')->fetch();
        $services = json_decode($current['doc_json'],true,512,JSON_THROW_ON_ERROR)['monitor_services'];
        wa_check($current['name'] === $newName && $services === ($expected === 'saved' ? [$service,'BITS'] : [$service]),
            'locked read rechecks the exact folded name and supplies the current monitor list: '.$expected);
        if ($expected === 'target_missing') {
            wa_check($settingsHistory() === $before, 'concurrent rename wrote no settings audit or ledger');
        }
    }

    foreach (['DÉSK POLICY',2] as $target) {
        $p->beginTransaction();
        $editor->beginTransaction();
        try {
            $row = westy_admin_target($p,'policy',$target);
            $other = $editor->query('SELECT id FROM policies WHERE tenant_id=1 AND id=1 FOR UPDATE NOWAIT')->fetchColumn();
            $locked = false;
            try { $editor->query('SELECT id FROM policies WHERE tenant_id=1 AND id=2 FOR UPDATE NOWAIT'); }
            catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 3572) throw $e; // ER_LOCK_NOWAIT
                $locked = true;
            }
            wa_check((int)$row['id'] === 2 && (int)$other === 1 && $locked, 'lookup locks only the chosen policy: '.$target);
        } finally {
            $editor->rollBack();
            $p->rollBack();
        }
    }

    $count=static fn()=>(int)$p->query("SELECT COUNT(*) FROM ai_actions WHERE tenant_id=1 AND phase='recorded' AND action_class IN ('A1','A2')")->fetchColumn();
    $p->beginTransaction();
    for ($i=$count();$i<19;$i++) ai_staff_action($p,$actor,'recorded','synthetic',['action_class'=>'A1']);
    $p->commit();
    wa_check($count()===19,'two requests begin at nineteen');
    $one=$spawn('fix_restart_spooler'); $two=$spawn('maint_clear_temp');
    $p->beginTransaction(); $p->query('SELECT tenant_id FROM ai_staff_caps WHERE tenant_id=1 FOR UPDATE')->fetchColumn();
    $release($one); $release($two); $p->commit();
    $results=[$finish($one),$finish($two)]; sort($results);
    wa_check($results===['saved','settings_cap'] && $count()===20
        && (int)$p->query('SELECT COUNT(*) FROM westy_recipe_overrides WHERE disabled=1')->fetchColumn()===1,'two real requests admitted exactly one last change');
    wa_check(wa_approvals($p)===$approvalBefore,'approval content and count survived concurrent actions');
    echo 'PASS '.$GLOBALS['wa_checks']." MySQL settings checks\n";
} finally {
    if (isset($p) && $p->inTransaction()) $p->rollBack();
    $server->exec("DROP DATABASE \x60$schema\x60");
}
