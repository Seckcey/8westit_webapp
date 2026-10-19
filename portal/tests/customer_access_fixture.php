<?php
/** Actual additive migration on disposable schemas only. */
declare(strict_types=1);
if(!defined('WESTY_QUEUE_TEST_BOOTSTRAP') || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
require_once __DIR__.'/sql_file.php';
function ca_sql(PDO $pdo,string $file): void {
    mp_test_execute_sql_file($pdo,$file);
}
function ca_workspace_recipes_installed(PDO $pdo): bool {
    $clause=(string)$pdo->query("SELECT check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() AND constraint_name='ck_cdo_recipe'")->fetchColumn();
    return str_contains($clause,'temp_preview');
}
function ca_prerequisites(PDO $pdo,bool $includeWorkspace=true): void {
    $exists=static fn(string $table):bool=>(bool)$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=".$pdo->quote($table))->fetchColumn();
    if(!$exists('enrollment_keys'))$pdo->exec('CREATE TABLE enrollment_keys (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,client_id INT UNSIGNED,label VARCHAR(128),key_value CHAR(64),bundle_rustdesk INT DEFAULT 1,expires_at DATETIME,is_active INT DEFAULT 1,use_count INT DEFAULT 0) ENGINE=InnoDB');
    if(!$exists('customer_portal_enrollments'))ca_sql($pdo,mp_test_migration('2026-10-03_customer_portal_enrollments.sql'));
    if(!$exists('customer_device_operations'))ca_sql($pdo,mp_test_migration('2026-10-03_customer_device_operations.sql'));
    if($includeWorkspace){
        if(!ca_workspace_recipes_installed($pdo))ca_sql($pdo,mp_test_migration('2026-10-04_customer_workspace_recipes.sql'));
        if(!ca_workspace_recipes_installed($pdo))throw new RuntimeException('Workspace recipe prerequisite required');
    }
    if(!$exists('customer_security_orders')){
        $pdo->exec(file_get_contents(__DIR__.'/../db/migrations/2026-09-11_bitdefender_deployments.sql'));
        ca_sql($pdo,mp_test_migration('2026-10-03_customer_security_orders.sql'));
    }
}
function ca_install(PDO $pdo): void {
    ca_prerequisites($pdo);
    ca_sql($pdo,mp_test_migration('2026-10-06_customer_subject_access.sql'));
}
function ca_change(PDO $pdo,array $request,string $action='grant'): array {
    $request['action']=$action;
    $bound=tenant_bound();
    try {$plan=mp_ca_plan($pdo,$request);return mp_ca_apply($pdo,$request,$plan['sha256']);}
    finally {if($bound!==null)tenant_bind($bound);}
}
function ca_access(array $receipt,array $request):array {
    return ['reference'=>$receipt['reference'],'generation'=>$receipt['generation'],
        'identity_tenant_slug'=>$request['identity_tenant_slug'],'identity_role'=>$request['identity_role']];
}
