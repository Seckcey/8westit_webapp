<?php
/** Smarter Alerts v1 — hermetic SQLite workflow tests. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmp = sys_get_temp_dir() . '/mp-alert-workflow-' . bin2hex(random_bytes(8));
@mkdir($tmp . '/lib', 0700, true);
copy(dirname(__DIR__) . '/lib/alert_workflow.php', $tmp . '/lib/alert_workflow.php');
$stub = <<<'PHP'
<?php
declare(strict_types=1);
function db(): PDO { global $TEST_PDO; return $TEST_PDO; }
function tenant_require(): int { return 1; }
function tenant_prepare(PDO $pdo,string $sql,?int $tenantId=null): PDOStatement { return $pdo->prepare($sql); }
function mp_active_tenant_write(PDO $pdo,int $tenantId,callable $fn) { return $fn($pdo); }
PHP;
file_put_contents($tmp . '/lib/bootstrap.php', $stub);
register_shutdown_function(static function() use ($tmp): void {
    @unlink($tmp . '/lib/alert_workflow.php'); @unlink($tmp . '/lib/bootstrap.php'); @rmdir($tmp . '/lib'); @rmdir($tmp);
});

$TEST_PDO = new PDO('sqlite::memory:');
$TEST_PDO->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$TEST_PDO->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,username TEXT,full_name TEXT,role TEXT,is_active INTEGER);
CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER);
CREATE TABLE alerts(id INTEGER PRIMARY KEY,agent_id INTEGER);
CREATE TABLE network_alerts(id INTEGER PRIMARY KEY,tenant_id INTEGER);
CREATE TABLE network_rule_alerts(id INTEGER PRIMARY KEY,tenant_id INTEGER);
CREATE TABLE alert_deliveries(id INTEGER PRIMARY KEY,tenant_id INTEGER,alert_id INTEGER,status TEXT,last_error TEXT);
CREATE TABLE network_alert_deliveries(id INTEGER PRIMARY KEY,tenant_id INTEGER,network_alert_id INTEGER,status TEXT,last_error TEXT);
CREATE TABLE network_rule_deliveries(id INTEGER PRIMARY KEY,tenant_id INTEGER,network_rule_alert_id INTEGER,status TEXT,last_error TEXT);
CREATE TABLE alert_workflows(tenant_id INTEGER,source_type TEXT,source_id INTEGER,assigned_user_id INTEGER,muted_until TEXT,muted_by INTEGER,updated_by INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(tenant_id,source_type,source_id));");
$TEST_PDO->exec("INSERT INTO users VALUES(10,1,'frankie','Frankie','admin',1),(11,1,'tech','Tech One','tech',1),(20,2,'foreign','Foreign','admin',1);
INSERT INTO agents VALUES(7,1),(8,2); INSERT INTO alerts VALUES(100,7),(200,8);
INSERT INTO network_alerts VALUES(300,1); INSERT INTO network_rule_alerts VALUES(400,1);
INSERT INTO alert_deliveries VALUES(1,1,100,'pending','');
INSERT INTO network_alert_deliveries VALUES(2,1,300,'pending','');
INSERT INTO network_rule_deliveries VALUES(3,1,400,'pending','');");

require $tmp . '/lib/alert_workflow.php';
$PASS=0;$FAIL=0;
function awt(string $name,bool $ok): void { global $PASS,$FAIL; if($ok){$PASS++;echo "  ok  $name\n";}else{$FAIL++;echo "FAIL  $name\n";} }

awt('schema detected', alert_workflow_schema_available($TEST_PDO));
awt('same-tenant endpoint exists', alert_workflow_source_exists($TEST_PDO,1,'endpoint',100));
awt('foreign endpoint is invisible', !alert_workflow_source_exists($TEST_PDO,1,'endpoint',200));
awt('unknown source refused', !alert_workflow_source_exists($TEST_PDO,1,'other',100));
awt('same-tenant assignee accepted', alert_workflow_assign('endpoint',100,11,10,$TEST_PDO));
awt('foreign assignee refused', !alert_workflow_assign('endpoint',100,20,10,$TEST_PDO));
$rows=alert_workflow_attach([['id'=>100,'resource_kind'=>'agent']],$TEST_PDO,time());
awt('presentation attaches assignee', $rows[0]['assigned_user_id']===11 && $rows[0]['assigned_user_name']==='Tech One');
awt('invalid mute duration refused', !alert_workflow_mute('endpoint',100,17,10,$TEST_PDO));
awt('endpoint mute accepted', alert_workflow_mute('endpoint',100,60,10,$TEST_PDO));
awt('endpoint pending delivery skipped', $TEST_PDO->query("SELECT status FROM alert_deliveries WHERE id=1")->fetchColumn()==='skipped');
$reason=alert_workflow_mute_reason($TEST_PDO,1,'endpoint',100,gmdate('Y-m-d H:i:s'));
awt('dispatch sees active mute', is_string($reason) && str_contains($reason,'Muted by technician until'));
awt('network mute accepted and skips its outbox', alert_workflow_mute('network',300,15,10,$TEST_PDO)
    && $TEST_PDO->query("SELECT status FROM network_alert_deliveries WHERE id=2")->fetchColumn()==='skipped');
awt('interface mute accepted and skips its outbox', alert_workflow_mute('network_rule',400,15,10,$TEST_PDO)
    && $TEST_PDO->query("SELECT status FROM network_rule_deliveries WHERE id=3")->fetchColumn()==='skipped');
awt('unmute clears dispatch hold', alert_workflow_mute('endpoint',100,0,10,$TEST_PDO)
    && alert_workflow_mute_reason($TEST_PDO,1,'endpoint',100,gmdate('Y-m-d H:i:s'))===null);
$users=alert_workflow_users($TEST_PDO);
awt('assignee list is tenant-bounded', count($users)===2 && array_column($users,'id')===[10,11]);

echo "\n";
if($FAIL){echo "SMARTER ALERT WORKFLOW TESTS FAILED: $FAIL of ".($PASS+$FAIL)." failed.\n";exit(1);}
echo "SMARTER ALERT WORKFLOW TESTS PASSED: all $PASS checks passed.\n";
