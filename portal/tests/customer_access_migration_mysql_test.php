<?php
/** Customer access migration as plain SQL: no grants, every guard trigger, and legacy row preservation. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
ca_prerequisites($p);
copy(__DIR__.'/../resources/customer_system_temp.ps1',$root.'/resources/customer_system_temp.ps1');
$tempDevice=co_device();tenant_bind(1);
$p->beginTransaction();
try{
    $tempReceipt=mp_co_insert($p,$s,(int)$tempDevice['id'],'temp_preview',hash('sha256','migration-temp-preview'),time());
    $p->commit();
}catch(Throwable $error){if($p->inTransaction())$p->rollBack();throw $error;}
check($tempReceipt['recipe']==='temp_preview','migration fixture includes a real workspace receipt alongside legacy history');
$legacy=$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
ca_sql($p,mp_test_migration('2026-10-06_customer_subject_access.sql'));
check((int)$p->query('SELECT (SELECT COUNT(*) FROM customer_subject_access)+(SELECT COUNT(*) FROM customer_subject_access_events)')->fetchColumn()===0,
    'migration grants no customer access');
$triggers=$p->query('SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
$expectedTriggers=['cdo_customer_access_immutable','cpe_customer_access_immutable','cso_customer_access_immutable',
    'customer_subject_access_events_no_delete','customer_subject_access_events_no_update','customer_subject_access_insert_event',
    'customer_subject_access_no_delete','customer_subject_access_update','customer_subject_access_update_event'];
check(array_values(array_intersect($expectedTriggers,$triggers))===$expectedTriggers,'migration installs every customer access guard trigger');
$rows=$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
foreach($rows as &$row){check($row['customer_access_json']===null,'legacy receipt remains explicitly unbound');unset($row['customer_access_json']);}unset($row);
check($rows===$legacy,'migration preserves every legacy and workspace receipt field');
echo "PASS customer access migration grants nothing, installs its guards and keeps existing data\n";
