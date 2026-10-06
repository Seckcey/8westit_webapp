<?php
/** Actual additive migration on disposable schemas only. */
declare(strict_types=1);
if(!defined('WESTY_QUEUE_TEST_BOOTSTRAP') || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
function ca_sql(PDO $pdo,string $file): void {
    $delimiter=';';$buffer='';
    foreach(preg_split('/\R/',file_get_contents($file)) as $line){
        if(trim($line)==='' || str_starts_with(ltrim($line),'--'))continue;
        if(preg_match('/^\s*DELIMITER\s+(\S+)/i',$line,$m)){$delimiter=$m[1];continue;}
        $buffer.=$line."\n";$trim=rtrim($buffer);
        if(str_ends_with($trim,$delimiter)){$pdo->exec(substr($trim,0,-strlen($delimiter)));$buffer='';}
    }
    if(trim($buffer)!=='')throw new RuntimeException('Unterminated migration');
}
function ca_prerequisites(PDO $pdo,bool $includeWorkspace=true): void {
    $exists=static fn(string $table):bool=>(bool)$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=".$pdo->quote($table))->fetchColumn();
    if(!$exists('enrollment_keys'))$pdo->exec('CREATE TABLE enrollment_keys (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,client_id INT UNSIGNED,label VARCHAR(128),key_value CHAR(64),bundle_rustdesk INT DEFAULT 1,expires_at DATETIME,is_active INT DEFAULT 1,use_count INT DEFAULT 0) ENGINE=InnoDB');
    if(!$exists('customer_portal_enrollments'))ca_sql($pdo,__DIR__.'/../db/migrations/2026-10-03_customer_portal_enrollments.sql');
    if(!$exists('customer_device_operations')){
        require_once __DIR__.'/../../tools/deploy/customer_device_operations_migration_contract.php';
        foreach(cdo_split_statements(cdo_exec_section(file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_device_operations.sql'))) as $sql)$pdo->exec($sql);
    }
    if($includeWorkspace){
        require_once __DIR__.'/../../tools/deploy/customer_workspace_migration_contract.php';
        $schema=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        if(cw_snapshot($pdo,$schema)['state']==='ready')
            cw_apply($pdo,$schema,file_get_contents(__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql'));
        if(cw_snapshot($pdo,$schema)['state']!=='applied')throw new RuntimeException('Exact workspace prerequisite required');
    }
    if(!$exists('customer_security_orders')){
        $pdo->exec(file_get_contents(__DIR__.'/../db/migrations/2026-09-11_bitdefender_deployments.sql'));
        require_once __DIR__.'/../../tools/deploy/customer_security_orders_migration_contract.php';
        foreach(cso_split_statements(cso_exec_section(file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_security_orders.sql'))) as $sql)$pdo->exec($sql);
    }
}
function ca_install(PDO $pdo): void {
    ca_prerequisites($pdo);
    if(getenv('MILEPOST_TEST_EXPORT_ACCESS_CATALOG')==='YES'){
        ca_sql($pdo,__DIR__.'/../db/migrations/2026-10-06_customer_subject_access.sql');return;
    }
    require_once __DIR__.'/../../tools/deploy/customer_subject_access_migration_contract.php';
    $plan=csa_plan($pdo);csa_apply($pdo,$plan['sha256'],static function(array $event):void{});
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
