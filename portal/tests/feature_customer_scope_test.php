<?php
declare(strict_types=1);
$fixture=sys_get_temp_dir().'/mp-feature-scope-'.bin2hex(random_bytes(8));
mkdir($fixture,0700);mkdir($fixture.'/lib',0700);mkdir($fixture.'/config',0700);
foreach(['bootstrap.php','tenancy.php','feature_customer_scope.php'] as $file)copy(__DIR__.'/../lib/'.$file,$fixture.'/lib/'.$file);
file_put_contents($fixture.'/config/config.php',"<?php return [];\n");
register_shutdown_function(static function()use($fixture):void{
    foreach(['bootstrap.php','tenancy.php','feature_customer_scope.php'] as $file)unlink($fixture.'/lib/'.$file);
    unlink($fixture.'/config/config.php');rmdir($fixture.'/lib');rmdir($fixture.'/config');rmdir($fixture);
});
require_once $fixture.'/lib/feature_customer_scope.php';
$customer='d2cd5603-512e-46ab-b4c4-469563695b2e';
$other='f22fc65c-70ca-439e-b703-f85c82da885d';
$tenant=['id'=>1,'slug'=>'8west','status'=>'active','created_at'=>'2026-08-01 00:00:00'];
$scope=['tenant_ids'=>[1],'customer_ids'=>[$customer],'new_tenants_after'=>'2026-09-23 12:00:00'];
$check=static function(bool $value,string $name):void{if(!$value)throw new RuntimeException($name);};
$check(mp_feature_scope_matches(null,$tenant,$other),'legacy global behavior');
$check(mp_feature_scope_matches($scope,$tenant,$customer),'exact customer');
$check(!mp_feature_scope_matches($scope,$tenant,$other),'other customer');
$check(!mp_feature_scope_matches($scope,array_replace($tenant,['id'=>2]),$customer),'other tenant');
$check(!mp_feature_scope_matches($scope,array_replace($tenant,['status'=>'suspended']),$customer),'suspended tenant');
$check(!mp_feature_scope_matches([], $tenant,$customer),'empty scope');
$check(!mp_feature_scope_matches(mp_feature_config_scope(['scope'=>null]),$tenant,$customer),'explicit null is invalid');
$check(!mp_feature_scope_matches(['tenant_ids'=>['1'],'customer_ids'=>[$customer]],$tenant,$customer),'malformed scope');
$new=['id'=>42,'slug'=>'new-msp','status'=>'active','created_at'=>'2026-09-23 12:00:01'];
$check(mp_feature_scope_matches($scope,$new,null),'new MSP defaults');
$check(!mp_feature_scope_matches($scope,array_replace($new,['created_at'=>'2026-09-22 12:00:00']),null),'historical MSP excluded');
echo "customer-scoped feature and new-workspace checks passed\n";
if (in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    $db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE tenants(id INT,slug TEXT,status TEXT,created_at TEXT)');
    $db->exec('CREATE TABLE clients(id INT,tenant_id INT,suite_customer_id TEXT)');
    $db->prepare('INSERT INTO tenants VALUES(?,?,?,?)')->execute(array_values($tenant));
    $db->prepare('INSERT INTO tenants VALUES(?,?,?,?)')->execute(array_values($new));
    $q=$db->prepare('INSERT INTO clients VALUES(?,?,?)');
    $q->execute([2,1,$customer]);$q->execute([3,1,$other]);$q->execute([4,42,$customer]);
    $check(mp_feature_scoped_clients($db,$scope,1)===[2],'database client selection');
    $check(mp_feature_scoped_clients($db,$scope,42)===null,'new MSP complete scope');
    $check(mp_feature_scoped_clients($db,$scope,99)===[],'missing workspace');
    echo "database-backed customer isolation checks passed\n";
}
