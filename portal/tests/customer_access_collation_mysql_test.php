<?php
/** The access tables keep their explicit collation under either database default; history survives. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
ca_prerequisites($p);
copy(__DIR__.'/../resources/customer_system_temp.ps1',$root.'/resources/customer_system_temp.ps1');
$tempDevice=co_device();tenant_bind(1);$p->beginTransaction();
try{mp_co_insert($p,$s,(int)$tempDevice['id'],'temp_preview',hash('sha256','collation-preservation'),time());$p->commit();}
catch(Throwable $error){if($p->inTransaction())$p->rollBack();throw $error;}
$history=[];
foreach(['customer_device_operations','customer_portal_enrollments','customer_security_orders'] as $table)
    $history[$table]=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();

$databaseCollation=getenv('MILEPOST_TEST_ACCESS_DB_COLLATION')?:'utf8mb4_unicode_ci';
if(!in_array($databaseCollation,['utf8mb4_unicode_ci','utf8mb4_0900_ai_ci'],true))throw new RuntimeException('Unsupported synthetic database default');
// Alter only this disposable database's default, leaving all historical tables/rows intact.
$p->exec('ALTER DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE '.$databaseCollation);
ca_sql($p,mp_test_migration('2026-10-06_customer_subject_access.sql'));
foreach(['customer_subject_access','customer_subject_access_events'] as $table){
    $collation=(string)$p->query('SELECT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='.$p->quote($table))->fetchColumn();
    check($collation==='utf8mb4_unicode_ci' && (int)$p->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,
        'explicit collation and empty access state are independent of database defaults: '.$table);
}
$text=$p->query("SELECT column_name,collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='customer_subject_access' AND column_name IN ('status','reason') ORDER BY column_name")->fetchAll(PDO::FETCH_NUM);
check($text===[['reason','utf8mb4_unicode_ci'],['status','utf8mb4_unicode_ci']],'access text columns keep the explicit collation');
foreach($history as $table=>$before){
    $after=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();
    foreach($after as &$row){check($row['customer_access_json']===null,'historical receipt remains unbound');unset($row['customer_access_json']);}unset($row);
    check($after===$before,'all historical receipt fields survive the migration: '.$table);
}
echo "PASS customer access migration keeps its explicit collation under $databaseCollation\n";
