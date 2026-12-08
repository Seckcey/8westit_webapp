<?php
/** Real allow/Stop transactions and delivery decisions in the disposable two-tenant repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
define('WESTY_S4_TEST_BOOTSTRAP', true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once $root.'/lib/client_autonomy.php';
require_once $root.'/lib/westy_recipe_allow.php';

$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p, mp_test_migration('2026-11-19_client_autonomy.sql'));
$p->exec('ALTER TABLE jobs ADD script_run_id INT UNSIGNED NULL');
$p->exec("INSERT INTO users(id,tenant_id,is_active,role) VALUES(71,1,1,'tech')");
$p->exec("INSERT INTO clients(id,tenant_id) VALUES(12,1),(22,2)");
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf'=>'synthetic-s1-csrf'];
$failures = 0;
$expect = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) $failures++;
};
// Convert the round-zero domain refusal to an observation, without swallowing SQL or PHP errors.
$succeeds = static function (callable $write): bool {
    try { $write(); return true; } catch (DomainException) { return false; }
};
$catalog = array_column(mp_builtin_script_catalog(), 'body', 'key');
$record = $p->prepare("INSERT INTO audit_log(tenant_id,user_id,action,detail,actor_type,ai_staff_id,created_at)
    VALUES(?,?,'client_recipe_allow',?,?,?,?)");
foreach (WESTY_ALLOW_RECIPES as $key) {
    $body = $catalog[$key] ?? null;
    $expect(is_string($body) && isset(MP_SCRIPT_CATALOG_PINS[$key]), "$key is available for the two-tenant cases");
    if (!is_string($body) || !isset(MP_SCRIPT_CATALOG_PINS[$key])) continue;
    $pin = MP_SCRIPT_CATALOG_PINS[$key];
    $detail = static fn(int $client, string $state): string => "client=$client recipe=$key pin=$pin state=$state";
    $allowed = static fn(): bool => westy_recipe_allowed($p, 1, $key);
    $job = ['payload'=>$body];
    $agent = ['id'=>1, 'client_id'=>1, 'tenant_id'=>1];
    $delivery = static fn(string $owner, ?int $session=null): bool =>
        westy_recipe_allow_delivery_ok($p, ['owner_kind'=>$owner, 'session_id'=>$session], $job, $agent);
    $expect(!$allowed(), "$key starts without an allow");
    $expect($delivery('operator'), "$key operator receipt delivers without an allow");
    foreach (['automation', 'schedule', 'westy', 'rollback', 'unrecognised'] as $owner) {
        $expect(!$delivery($owner), "$key refuses an unallowed $owner receipt");
    }
    $expect(!$delivery('automation', 1), "$key session receipt without an approved card refuses");
    // Call the actual mint directly, bypassing the friendly tick skip. A general queue or
    // provenance error is not evidence of a recipe refusal. Every trial rolls back its writes.
    foreach (['unmarked'=>[], 'auto probe'=>['execution'=>['kind'=>'westy','session_id'=>1,'probe_id'=>1]],
        'sessionless'=>['execution'=>['kind'=>'automation','subject_id'=>1]],
        'session'=>['execution'=>['kind'=>'automation','subject_id'=>1,'session_id'=>1]],
        'schedule'=>['execution'=>['kind'=>'schedule','subject_id'=>1]]] as $entry=>$options) {
        $p->beginTransaction();
        try {
            $before = (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
            $typed = false;
            try { mp_job_insert($p, 1, null, 'powershell', $body, $options); }
            catch (WestyRecipeNotAllowed) { $typed = true; }
            catch (RuntimeException|LogicException) { /* A different refusal fails the assertion. */ }
            $expect($typed && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn() === $before,
                "$key $entry cannot mint through the guard without an allow");
        } finally { $p->rollBack(); }
    }
    $p->beginTransaction();
    try {
        $record->execute([2, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
        $record->execute([1, 1, $detail(12, 'allowed'), 'user', null, '2020-01-03']);
        $expect(!$allowed(), "$key another tenant and client 12 cannot allow client 1");
        $record->execute([1, 1, $detail(12, 'stopped'), 'user', null, '2020-01-03']);
        $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
        $expect($allowed() && !westy_recipe_allowed($p, 12, $key), "$key human allow is client-specific");
        $expect($delivery('schedule') && !westy_recipe_allow_skip($p, 1, $body), "$key allowed unattended run can reserve and deliver");
        $expect(!$delivery('rollback') && !$delivery('unrecognised'), "$key an allow cannot authorize a rollback or unknown owner");
        foreach ([
            ['ai_staff', 1, 9, $detail(1, 'allowed')], ['system', null, null, $detail(1, 'stopped')],
            ['user', 1, null, $detail(1, 'allowed').' extra'],
            ['user', 1, null, str_replace($pin, str_repeat('0', 64), $detail(1, 'allowed'))],
            ['ai_staff', 1, 9, $detail(1, 'stopped')],
        ] as [$actor, $user, $staff, $text]) {
            $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-04']);
            $record->execute([1, $user, $text, $actor, $staff, '2020-01-01']);
            $expect(!$allowed(), "$key newest ID wins even with earlier timestamp, $actor: $text");
        }
    } finally { $p->rollBack(); }
    $expect(!$allowed(), "$key removing the allow leaves no permission");

    // A plain read pins the reader's repeatable-read snapshot. A locking read must see a later Stop.
    $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
    $other->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $other->beginTransaction();
    try {
        $snapshot = $other->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action=? ORDER BY id DESC LIMIT 1");
        $snapshot->execute([1,'client_recipe_allow']);
        $sawAllow = $snapshot->fetchColumn() === $detail(1,'allowed');
        $record->execute([1, 1, $detail(1, 'stopped'), 'user', null, '2020-01-04']);
        $snapshot->execute([1,'client_recipe_allow']);
        $expect($sawAllow && $snapshot->fetchColumn() === $detail(1,'allowed')
            && !westy_recipe_allowed($other, 1, $key), "$key an older transaction sees the committed Stop");
    } finally { $other->rollBack(); }
    $GLOBALS['s1_fixture_user'] = ['id'=>71, 'role'=>'tech', 'tenant_id'=>1];
    $revision = (int)(westy_client_policy_row($p, 1)['row']['revision'] ?? 0);
    $expect(!$succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, $key, 'Test request')), "$key technician cannot allow");
    $GLOBALS['s1_fixture_user'] = ['id'=>1, 'role'=>'admin', 'tenant_id'=>1];
    $expect(!$succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, 'other', 'Test request')), 'unknown recipe refuses');
    $expect($succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, $key, 'Reviewed test fix')) && $allowed(),
        "$key administrator allows and the committed audit decision reads true");
    $baseId = $key === 'maint_clear_temp' ? 210 : 220;
    foreach (['unmarked','manual without receipt','operator receipt','saved run','picked','unrelated'] as $offset=>$kind) {
        $id = $baseId + $offset;
        repair_test_seed_unknown_job($p, $id, 1, $kind === 'unrelated' ? 'Write-Output 1' : $body, 120,
            $kind === 'manual without receipt' || $kind === 'operator receipt' ? 1 : null);
        $p->prepare("UPDATE jobs SET status=?,picked_at=?,finished_at=NULL,script_run_id=? WHERE id=? AND agent_id=?")
            ->execute([$kind === 'picked' ? 'running' : 'queued', $kind === 'picked' ? gmdate('Y-m-d H:i:s') : null,
                $kind === 'saved run' ? 17 : null, $id, 1]);
        if ($kind === 'operator receipt') {
            $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at)
                VALUES(1,1,1,?,?,?,'operator',?,UTC_TIMESTAMP()+INTERVAL 1 HOUR)")
                ->execute([$customer, $id, hash('sha256', "operator $id"), hash('sha256', $body)]);
        }
    }
    $GLOBALS['s1_fixture_user'] = ['id'=>71, 'role'=>'tech', 'tenant_id'=>1];
    $expect($succeeds(fn()=>client_autonomy_recipe_stop($p, 1, 0, $key, 'Stop test fix')) && !$allowed(),
        "$key technician can stop with a stale revision");
    $jobs = $p->prepare('SELECT status,output FROM jobs WHERE agent_id=? AND id BETWEEN ? AND ? ORDER BY id');
    $jobs->execute([1,$baseId,$baseId+5]);
    $rows = $jobs->fetchAll(PDO::FETCH_ASSOC);
    $expect(array_column($rows,'status') === ['expired','expired','queued','queued','running','queued']
        && $rows[0]['output'] === 'Stopped by staff before delivery.' && $rows[1]['output'] === $rows[0]['output'],
        "$key Stop cancels unpicked matches, preserves positive operator and saved-run proof, picked jobs and unrelated work");
}
exit($failures ? 1 : 0);
