<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../lib/alert_ignore.php';
require_once __DIR__.'/../lib/work_queue.php';
require_once __DIR__.'/fixtures/alert_functions.php';
eval(alert_test_functions(['alert_default_thresholds','alert_human_resolve_only','alert_resolve','alerts_open_count','alerts_attention_count','alerts_active_count_for_agent']));
function tenant_prepare(PDO $pdo,string $sql,?int $tenantId=null): PDOStatement {return $pdo->prepare($sql);}
function tenant_require(): int { return 1; }
function db(): PDO { global $pdo; return $pdo; }
function snmp_network_alerts_open_count(): int { return 2; }
function snmp_network_rule_alerts_open_count(): int { return 3; }
function mp_active_tenant_write(PDO $pdo,int $tenantId,callable $fn) { $pdo->beginTransaction();try{$result=$fn($pdo);$pdo->commit();return $result;}catch(Throwable $e){$pdo->rollBack();throw $e;} }
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,role TEXT,is_active INTEGER);
CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER);
CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,is_archived INTEGER);
CREATE TABLE alerts(id INTEGER PRIMARY KEY,agent_id INTEGER,rule_key TEXT,status TEXT,metric_key TEXT DEFAULT 'disk_pct',last_val REAL,resolved_at TEXT);
CREATE TABLE alert_ignores(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,scope TEXT,agent_id INTEGER,client_id INTEGER,alert_id INTEGER,rule_key TEXT,created_by INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,restored_by INTEGER,restored_at TEXT);
INSERT INTO users VALUES(1,1,'admin',1),(2,1,'tech',1),(3,2,'admin',1),(4,1,'viewer',1),(5,1,'admin',0);
INSERT INTO clients VALUES(1,1),(2,2),(3,1);
INSERT INTO agents VALUES(10,1,1,0),(11,1,1,0),(12,1,3,0),(20,2,2,0);
INSERT INTO alerts(id,agent_id,rule_key,status) VALUES(100,10,'disk_pct:C:','open'),(101,11,'disk_pct:C:','open'),(102,10,'disk_pct:D:','open'),(200,20,'disk_pct:C:','open'),(103,12,'disk_pct:C:','open');");
$checks=0;
function check(bool $ok,string $message): void {global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
$status = static fn(int $id): string => $pdo->query("SELECT status FROM alerts WHERE id=$id")->fetchColumn();
check(!alert_ignore_save($pdo,1,100,'client',2),'tech cannot ignore a whole client');
check((int)$pdo->query('SELECT COUNT(*) FROM alert_ignores')->fetchColumn()===0,'client denial inserted no rule');
check(alert_ignore_save($pdo,1,100,'once',1),'save once');
check($status(100)==='open' && !alert_ignore_blocks_open($pdo,10,'disk_pct:C:','disk_pct'),'once leaves the occurrence open and does not block a new occurrence');
check(alert_ignore_reason($pdo,1,100)!==null,'once suppresses current alert');
check(alert_ignore_reason($pdo,1,101)===null,'once leaves sibling device');
$pdo->exec("UPDATE alerts SET status='resolved' WHERE id=100;
    INSERT INTO alerts(id,agent_id,rule_key,status) VALUES(104,10,'disk_pct:C:','open'),(106,10,'disk_pct:C:','acked'),(107,10,'disk_pct:c:','open');");
check(alert_ignore_reason($pdo,1,104)===null,'new occurrence after recovery returns');
check(alert_ignore_save($pdo,1,104,'device',2),'tech can save device decision');
check((int)$pdo->query("SELECT COUNT(*) FROM alerts WHERE id IN (104,106) AND status='resolved' AND resolved_at IS NOT NULL")->fetchColumn()===2,'device ignore closes and dates both open and acknowledged matches');
check($status(101)==='open' && $status(102)==='open' && $status(107)==='open' && $status(200)==='open','device ignore leaves other computers, exact rules and tenants alone');
check(alert_ignore_blocks_open($pdo,10,'disk_pct:C:') && !alert_ignore_blocks_open($pdo,11,'disk_pct:C:','disk_pct')
    && !alert_ignore_blocks_open($pdo,10,'disk_pct:c:','disk_pct'),'device blocks just its exact rule on that computer');
check(alert_ignore_reason($pdo,1,104)!==null,'device suppression');
check(alert_ignore_reason($pdo,1,102)===null,'different disk instance remains visible');
check(alert_ignore_reason($pdo,1,101)===null,'other device remains visible');
$pdo->exec("INSERT INTO alerts(id,agent_id,rule_key,status) VALUES(108,10,'disk_pct:C:','acked');");
check(alert_ignore_save($pdo,1,101,'client',1),'save client');
check($status(101)==='resolved' && $status(108)==='resolved' && $status(103)==='open' && $status(200)==='open','client save closes matches on both client computers only');
check(alert_ignore_reason($pdo,1,101)!==null,'existing client device suppressed');
$pdo->exec("INSERT INTO agents VALUES(13,1,1,0);INSERT INTO alerts(id,agent_id,rule_key,status) VALUES(105,13,'disk_pct:C:','open');");
check(!alert_ignore_save($pdo,1,105,'client',2),'existing client rule does not authorize a tech to save it');
check(alert_ignore_blocks_open($pdo,13,'disk_pct:C:','disk_pct') && !alert_ignore_blocks_open($pdo,12,'disk_pct:C:','disk_pct'),'a new computer inherits its own client rule');
check(alert_ignore_reason($pdo,1,105)!==null,'future device inherits client decision');
check(alert_ignore_reason($pdo,1,103)===null,'other client remains visible');
check(alert_ignore_reason($pdo,2,200)===null,'other tenant remains visible');
check(!alert_ignore_save($pdo,1,200,'client',1),'foreign alert rejected');
check(!alert_ignore_save($pdo,1,105,'client',3),'foreign actor rejected');
check(!alert_ignore_save($pdo,1,105,'client',4),'viewer rejected');
check(!alert_ignore_save($pdo,1,105,'client',5),'inactive actor rejected');
check(!alert_ignore_save($pdo,1,105,'all',1),'invalid scope rejected');
check(alert_ignore_save($pdo,1,105,'client',1) && $status(105)==='resolved','duplicate decision accepted and closes a newly opened match');
check(alert_ignore_save($pdo,1,101,'client',1),'retrying the original standing decision succeeds after its alert closed');
check(!alert_ignore_save($pdo,1,101,'device',1),'a closed source cannot create a new standing decision');
check((int)$pdo->query('SELECT COUNT(*) FROM alert_ignores')->fetchColumn()===3,'duplicate did not insert twice');
$clientRule=(int)$pdo->query("SELECT id FROM alert_ignores WHERE scope='client'")->fetchColumn();
check(!alert_ignore_restore($pdo,2,$clientRule,3),'foreign restore rejected');
check(alert_ignore_restore($pdo,1,$clientRule,2),'restore client rule');
check(!alert_ignore_blocks_open($pdo,11,'disk_pct:C:','disk_pct') && $status(101)==='resolved','restore removes the block without reopening history');
check((int)$pdo->query("SELECT restored_by FROM alert_ignores WHERE scope='client'")->fetchColumn()===2,'tech restored the admin client rule');
check(alert_ignore_reason($pdo,1,101)===null,'restored client alerts visible');
check(alert_ignore_reason($pdo,1,104)!==null,'overlapping device decision retained');
check($status(104)==='resolved','a standing device ignore keeps its incident closed');
$rows=[['id'=>104,'agent_id'=>10,'client_id'=>1,'tenant_id'=>1,'rule_key'=>'disk_pct:C:','status'=>'open','message'=>'Disk full','severity'=>'warning','opened_at'=>'2026-09-22 10:00:00']];
$attached=alert_ignore_attach($pdo,1,$rows);
$snapshot=work_queue_snapshot($attached,[],[['id'=>10,'_online'=>true]],[],false);
check($snapshot['totals']['items']===0,'ignored row removed from attention count');
$pdo->exec("INSERT INTO alerts(id,agent_id,rule_key,status,metric_key) VALUES(110,10,'offline','open','offline');");
check(alert_ignore_save($pdo,1,110,'device',1),'ignore offline type');
$agents=alert_ignore_queue_agents($pdo,1,[['id'=>10,'client_id'=>1,'_online'=>false]],[]);
$snapshot=work_queue_snapshot([],[],$agents,[],false);
check($snapshot['totals']['offline']===0,'offline duplicate respects persistent decision even before a new alert opens');
$pdo->exec('UPDATE agents SET client_id=3 WHERE id=13');
check(alert_ignore_reason($pdo,1,105)===null,'moving devices does not carry old client rules');
check(alert_ignore_save($pdo,1,103,'once',2),'tech can ignore a single alert');
check((int)$pdo->query("SELECT COUNT(*) FROM alert_ignores WHERE created_by=2 AND scope='once' AND alert_id=103")->fetchColumn()===1,'tech once rule persisted');
$pdo->exec("INSERT INTO alert_ignores(tenant_id,scope,agent_id,rule_key) VALUES(2,'device',10,'cpu');
    INSERT INTO alert_ignores(tenant_id,scope,client_id,rule_key) VALUES(2,'client',1,'mem');");
check(!alert_ignore_blocks_open($pdo,10,'cpu','cpu') && !alert_ignore_blocks_open($pdo,10,'mem','mem'),'foreign decisions cannot block a computer or client with the same id');
check(!alert_ignore_blocks_open(new PDO('sqlite::memory:'),10,'cpu','cpu'),'no ignore table means no block');
$humanMetric = alert_test_human_metric();
foreach ([[120,$humanMetric.':probe',$humanMetric,'device'],[121,'isolated_device_silent','host_isolation','client']] as [$id,$rule,$metric,$scope]) {
    $pdo->prepare("INSERT INTO alerts(id,agent_id,rule_key,status,metric_key) VALUES(?,10,?,'open',?)")->execute([$id,$rule,$metric]);
    check(alert_ignore_save($pdo,1,$id,$scope,1) && $status($id)==='open',"$metric stays open on save");
    check(!alert_ignore_blocks_open($pdo,10,$rule,$metric) && alert_ignore_reason($pdo,1,$id)!==null,"$metric stays hidden in the queue and can still open");
}
$pdo->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status) VALUES(130,10,'mem','mem','open'),(131,10,'mem','mem','acked');
    CREATE TRIGGER fail_close BEFORE UPDATE OF status ON alerts WHEN OLD.id=131 BEGIN SELECT RAISE(ABORT,'fixture close failure'); END;");
try {
    alert_ignore_save($pdo,1,130,'device',1);
    throw new RuntimeException('Expected the synthetic close to fail');
} catch (PDOException $error) {
    check(str_contains($error->getMessage(),'fixture close failure') && $status(130)==='open' && $status(131)==='acked'
        && !alert_ignore_blocks_open($pdo,10,'mem','mem'),'a failed closure rolls back the new decision and all matching closures');
}

// Seed old, still-open ignored rows directly: resolving on save must not mask a broken badge filter.
$pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$countSchema = "CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INT,client_id INT,is_archived INT);
    CREATE TABLE alerts(id INTEGER PRIMARY KEY,agent_id INT,rule_key TEXT,status TEXT);
    INSERT INTO agents VALUES(10,1,1,0),(11,1,1,0),(12,1,3,1),(20,2,2,0);
    INSERT INTO alerts VALUES(1,10,'once','open'),(2,10,'device','open'),(3,11,'client','open'),(4,11,'restored','open'),
        (5,11,'DEVICE','open'),(6,11,'acked','acked'),(7,12,'archived','open'),(8,20,'foreign','open'),(9,10,'once','open');";
$pdo->exec($countSchema);
check(alerts_open_count()===6+5 && alerts_attention_count()===7,'before the ignore table both counts omit archived and foreign computers and retain their own statuses');
$pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec($countSchema . "CREATE TABLE alert_ignores(tenant_id INT,scope TEXT,agent_id INT,client_id INT,alert_id INT,rule_key TEXT,restored_at TEXT);
    INSERT INTO alert_ignores VALUES(1,'once',10,NULL,1,'once',NULL),(1,'device',10,NULL,NULL,'device',NULL),
        (1,'client',NULL,1,NULL,'client',NULL),(1,'device',11,NULL,NULL,'restored','2026-12-01'),
        (2,'device',11,NULL,NULL,'DEVICE',NULL);");
check(alerts_open_count()===3+5,'open badge omits all three active scopes, keeps other occurrences, and adds both network counts');
check(alerts_attention_count()===4,'attention still includes acknowledgements and excludes network alerts');
check(alerts_active_count_for_agent(10)===3 && alerts_active_count_for_agent(12)===0,'computer count includes its ignored occurrences and is zero when archived');
echo "ALERT IGNORE TESTS PASSED: $checks checks\n";
