<?php
/** Shared disposable MySQL setup for repair cases under the installed queue policy. */
declare(strict_types=1);

function repair_test_queue_policy(PDO $p,string $customer): void
{
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
    mp_test_execute_sql_file($p,mp_test_migration('2026-11-17_westy_tenant_sponsors.sql'));
    s1_fixture_sponsor($p);
    $p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
    $p->exec("UPDATE westy_alert_workflows SET tenant_slug='8west' WHERE tenant_id=1");
    $p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
    $p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
    $p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,'alpha')")->execute([$customer]);
    foreach (['managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
        $p->exec('CREATE TABLE '.$table.'(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)');
        $p->prepare('INSERT INTO '.$table." VALUES(1,?,1,'active',UTC_TIMESTAMP())")->execute([$customer]);
    }
    $GLOBALS['CONFIG']['westy_queue']['enabled']=true;
    $GLOBALS['CONFIG']['westy_workflow']['escalation_assignees']['8west']=1;
}

function repair_test_selected_queue(PDO $p,string $customer,int $alertId,string $rule,string $message): string
{
    $queue=westy_workflow_uuid();
    $p->prepare("INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,active_tenant,active_item_id)
        VALUES(?,1,1,?,?,1,1)")->execute([$queue,westy_workflow_uuid(),hash('sha256','selected synthetic alert')]);
    $p->prepare("INSERT INTO westy_alert_queue_items(id,tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,
        rule_key,device_name,alert_message,status,session_id,started_at)
        VALUES(1,1,?,1,?,1,1,?,?,'Test computer',?,'active',1,UTC_TIMESTAMP())")->execute([$queue,$alertId,$customer,$rule,$message]);
    $p->prepare('INSERT INTO westy_automatic_queue_origins VALUES(1,?,0,UTC_TIMESTAMP())')->execute([$queue]);
    return $queue;
}
