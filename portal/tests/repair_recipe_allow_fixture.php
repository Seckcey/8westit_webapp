<?php
/** Use the same signed-in admin POST and durable decision as the client settings page. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);

function repair_fixture_temp_decision(PDO $pdo,int $client,int $user,bool $allow): void
{
    $before=[$_SERVER['REQUEST_METHOD']??null,$_POST,$GLOBALS['s1_fixture_user']??null];
    try {
        $GLOBALS['s1_fixture_user']=tenant_query($pdo,'SELECT * FROM users WHERE tenant_id=? AND id=?',
            [tenant_require(),$user])->fetch(PDO::FETCH_ASSOC);
        $_SERVER['REQUEST_METHOD']='POST';
        $_POST=['csrf'=>'synthetic-s1-csrf'];
        $revision=(int)(westy_client_policy_row($pdo,$client)['row']['revision']??0);
        if ($allow) client_autonomy_recipe_allow($pdo,$client,$revision,'maint_clear_temp','Allow the reviewed cleanup in this fixture');
        else client_autonomy_recipe_stop($pdo,$client,$revision,'maint_clear_temp','Exercise the unallowed cleanup path');
    } finally {
        [$_SERVER['REQUEST_METHOD'],$_POST,$GLOBALS['s1_fixture_user']]=$before;
    }
}

/** Add just the shipped policy table to older fixtures after their pre-autonomy assertions. */
function repair_fixture_install_temp_policy(PDO $pdo,int $client): void
{
    if (westy_client_policy_row($pdo,$client)['installed']) return;
    $pdo->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
    foreach (mp_test_sql_statements(file_get_contents(mp_test_migration('2026-11-19_client_autonomy.sql'))) as $sql) {
        if (preg_match('/^CREATE TABLE client_autonomy_policies \(/m',$sql)) {
            $pdo->exec($sql);
            return;
        }
    }
    throw new RuntimeException('Missing client autonomy policy definition');
}

/** Exercise the same real reservation before granting permission for the suite's positive path. */
function repair_fixture_allow_temp_dispatch(PDO $pdo,int $automation,array $alert,int $session): void
{
    require_once $GLOBALS['root'].'/lib/client_autonomy.php';
    $client=westy_recipe_allow_client($pdo,(int)$alert['agent_id']);
    repair_fixture_install_temp_policy($pdo,$client);
    if (westy_recipe_allowed($pdo,$client,'maint_clear_temp')) repair_fixture_temp_decision($pdo,$client,1,false);
    $before=(int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    $refused=automation_dispatch_candidate($automation,$alert,$session);
    check($refused===['ok'=>false,'reason'=>'recipe_not_allowed'] && (int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$before,
        "session $session client $client cleanup without an allow returns recipe_not_allowed and creates no job");
    repair_fixture_temp_decision($pdo,$client,1,true);
    check(westy_recipe_allowed($pdo,$client,'maint_clear_temp'),"administrator allowed the current cleanup for client $client");
}
