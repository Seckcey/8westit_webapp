<?php
/** Structural checks in addition to the protected applier's exact object-name checks. */
declare(strict_types=1);
function unifi_mig_invariants(PDO $pdo, string $database): array
{
    $errors = [];
    $types = [
        'id'=>['int unsigned','NO'], 'tenant_id'=>['int unsigned','NO'], 'client_id'=>['int unsigned','NO'],
        'public_ref'=>['char(32)','NO'], 'label'=>['varchar(120)','NO'], 'console_id'=>['varchar(80)','NO'],
        'unifi_site_id'=>['char(36)','YES'], 'local_site_id'=>['int unsigned','YES'],
        'available_sites_json'=>['json','NO'], 'key_enc'=>['varbinary(2080)','NO'],
        'revision'=>['int unsigned','NO'], 'is_enabled'=>['tinyint(1)','NO'],
        'last_attempt_at'=>['datetime','YES'], 'last_success_at'=>['datetime','YES'], 'next_sync_at'=>['datetime','YES'],
        'failure_code'=>['varchar(40)','NO'], 'snapshot_json'=>['json','YES'], 'created_by'=>['int unsigned','YES'],
        'created_at'=>['datetime','NO'], 'updated_at'=>['datetime','NO'],
    ];
    $q = $pdo->prepare("SELECT column_name,column_type,is_nullable,column_default,extra
        FROM information_schema.columns WHERE table_schema=? AND table_name='unifi_connections'");
    $q->execute([$database]);
    foreach ($q->fetchAll() as $row) {
        $name = $row['column_name'];
        $type = preg_replace('/^int\(\d+\)/', 'int', strtolower($row['column_type']));
        if (($types[$name] ?? null) !== [$type, $row['is_nullable']]) $errors[] = 'column definition drift: ' . $name;
        if ($name === 'is_enabled' && (string)$row['column_default'] !== '0') $errors[] = 'enabled default drift';
        if ($name === 'revision' && (string)$row['column_default'] !== '1') $errors[] = 'revision default drift';
        if ($name === 'id' && !str_contains($row['extra'], 'auto_increment')) $errors[] = 'id generation drift';
    }
    $indexes = [
        'PRIMARY'=>[0,'id'], 'uq_unifi_ref'=>[0,'public_ref'], 'uq_unifi_site'=>[0,'tenant_id,console_id,unifi_site_id'],
        'idx_unifi_customer'=>[1,'tenant_id,client_id,id'], 'idx_unifi_due'=>[1,'tenant_id,is_enabled,next_sync_at'],
        'fk_unifi_client'=>[1,'client_id'], 'fk_unifi_local_site'=>[1,'local_site_id'], 'fk_unifi_user'=>[1,'created_by'],
    ];
    $q = $pdo->prepare("SELECT index_name,non_unique,GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_list
        FROM information_schema.statistics WHERE table_schema=? AND table_name='unifi_connections'
        GROUP BY index_name,non_unique");
    $q->execute([$database]);
    foreach ($q->fetchAll() as $row) {
        if (($indexes[$row['index_name']] ?? null) !== [(int)$row['non_unique'], $row['columns_list']]) $errors[] = 'index definition drift';
    }
    $foreign = ['fk_unifi_tenant'=>['tenant_id','tenants','RESTRICT'],
        'fk_unifi_client'=>['client_id','clients','RESTRICT'], 'fk_unifi_local_site'=>['local_site_id','sites','RESTRICT'],
        'fk_unifi_user'=>['created_by','users','SET NULL']];
    $q = $pdo->prepare("SELECT k.constraint_name,k.column_name,k.referenced_table_name,k.referenced_column_name,r.delete_rule
        FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
        ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name AND r.table_name=k.table_name
        WHERE k.table_schema=? AND k.table_name='unifi_connections' AND k.referenced_table_name IS NOT NULL");
    $q->execute([$database]);
    foreach ($q->fetchAll() as $row) {
        if (($foreign[$row['constraint_name']] ?? null) !== [$row['column_name'], $row['referenced_table_name'], $row['delete_rule']]
            || $row['referenced_column_name'] !== 'id') $errors[] = 'foreign key definition drift';
    }
    return array_values(array_unique($errors));
}
