<?php
declare(strict_types=1);
require_once __DIR__ . '/automation_standing_fixture.php';

final class StandingTestSqlite extends PDO
{
    public ?PDOException $policyReadFailure = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->policyReadFailure !== null && str_contains($query, 'FROM automation_standing_policy WHERE')) throw $this->policyReadFailure;
        return parent::prepare(preg_replace('/ FOR (?:SHARE|UPDATE)$/D', '', $query), $options);
    }
}

$pdo = new StandingTestSqlite('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$fixtureRoot = standing_test_application($pdo);
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
wa_check(count($catalog) === count(MP_SCRIPT_CATALOG_PINS) && !array_diff_key(MP_SCRIPT_CATALOG_PINS, $catalog), 'pin set equals catalog');
foreach ($catalog as $key => $entry) wa_check(mp_catalog_pin_ok($entry), 'body pin for ' . $key);

$medium = ['tenant_id' => 1, 'enabled' => 1, 'max_risk' => 'medium', 'revision' => 6];
$low = ['max_risk' => 'low'] + $medium;
foreach (['d','e','f','g','h'] as $letter) {
    $drive = standing_test_script($catalog['maint_recycle_cleanup_'.$letter]);
    wa_check(automation_standing_covers_script($drive, $medium, $catalog)
        && !automation_standing_covers_script($drive, $low, $catalog), 'medium policy required for drive '.$letter);
}
$off = ['enabled' => 0] + $medium;
$entry = $catalog['fix_restart_spooler'];
$script = standing_test_script($entry);
$lowScript = standing_test_script($catalog['maint_flush_dns']);
wa_check(automation_standing_covers_script($script, $medium, $catalog), 'current medium script');
wa_check(automation_standing_covers_script($lowScript, $low, $catalog), 'low script at low ceiling');
wa_check(automation_standing_covers_script($lowScript, $medium, $catalog), 'low script at medium ceiling');
wa_check(!automation_standing_covers_script($script, $low, $catalog), 'actual medium risk above ceiling');
wa_check(!automation_standing_covers_script(standing_test_script($catalog['maint_clear_print_queue']), $medium, $catalog), 'high never covered');
wa_check(automation_standing_covers_script(standing_test_script($catalog['diag_restart_overdue']), $low, $catalog), 'pinned restart check is covered at low');
wa_check(automation_standing_covers_script(standing_test_script($catalog['diag_system_drive_cleanup_due']), $low, $catalog), 'low standing policy covers the pinned cleanup diagnostic');
wa_check(automation_standing_covers_script(standing_test_script($catalog['fix_component_cleanup_low_disk']), $medium, $catalog)
    && !automation_standing_covers_script(standing_test_script($catalog['fix_component_cleanup_low_disk']), $low, $catalog), 'medium standing policy covers the pinned fix');
wa_check(!automation_standing_covers_script(standing_test_script($catalog['fix_restart_overdue']), $medium, $catalog), 'computer restart requires independent approval');
$memoryScript=standing_test_script($catalog['maint_memory_helper_restart']);
wa_check(automation_standing_covers_script($memoryScript,$medium,$catalog)
    && !automation_standing_covers_script($memoryScript,$low,$catalog)
    && !automation_standing_covers_script(['body'=>$memoryScript['body'].' '] + $memoryScript,$medium,$catalog),
    'memory requires the current exact built-in and medium standing coverage');
$cpuScript=standing_test_script($catalog['maint_cpu_helper_restart']);
wa_check(automation_standing_covers_script($cpuScript,$medium,$catalog)
    && !automation_standing_covers_script($cpuScript,$low,$catalog)
    && !automation_standing_covers_script(['body'=>$cpuScript['body'].' '] + $cpuScript,$medium,$catalog)
    && !automation_standing_covers_script(['body'=>$memoryScript['body']] + $cpuScript,$medium,$catalog),
    'only the separately pinned CPU helper qualifies at medium');
foreach ([
    'edited body' => ['body' => $script['body'] . "\n# fixture"],
    'wrong risk on row' => ['risk_level' => 'low'],
    'AI author' => ['generated_by_ai' => 1],
    'unknown author' => ['generated_by_ai' => null],
    'global row' => ['tenant_id' => null],
    'other tenant' => ['tenant_id' => 2],
    'malformed tenant' => ['tenant_id' => '1x'],
    'missing provenance' => ['catalog_revision' => null],
    'different catalog revision' => ['catalog_revision' => str_repeat('b', 64)],
    'invalid import date' => ['catalog_imported_at' => '2026-02-31 01:02:03'],
    'community publication' => ['community_publication_id' => 1],
    'community publisher' => ['community_publisher_tenant_id' => 2],
    'legacy copy' => ['catalog_key' => null],
] as $label => $delta) {
    wa_check(!automation_standing_covers_script($delta + $script, $medium, $catalog), $label);
}
foreach ([null, $off, ['enabled' => 'yes'] + $medium, ['max_risk' => 'high'] + $medium,
    ['max_risk' => 'unknown'] + $medium, ['revision' => 0] + $medium, ['revision' => 'broken'] + $medium,
    ['tenant_id' => null] + $medium] as $policy) {
    wa_check(!automation_standing_covers_script($script, $policy, $catalog), 'missing, off or invalid policy');
}
wa_check(!automation_standing_covers_script($script, $medium, []), 'entry removed');
foreach ([
    'missing pin' => ['key' => 'fixture_new_key'],
    'different pin' => ['body' => $entry['body'] . "\n# new upstream revision"],
    'community key' => ['key' => 'community_example'],
] as $label => $delta) {
    $candidate = $delta + $entry;
    $copy = standing_test_script($candidate);
    wa_check(mp_catalog_entry_status($candidate, $copy) === 'up_to_date', "$label fixture is an exact import");
    wa_check(!mp_catalog_pin_ok($candidate), "$label pin refused");
    wa_check(!automation_standing_covers_script($copy, $medium, [$candidate['key'] => $candidate]), "$label excluded from policy");
}
$fingerprint = automation_approval_script_fingerprint($script);
$historical=['id'=>12,'script_id'=>7,'name'=>'Sample fix','match_rule'=>'svc_running:Spooler','match_severity'=>'any',
    'scope_type'=>'client','scope_id'=>1,'cooldown_min'=>60,'max_per_day'=>3];
wa_check(automation_approval_automation_fingerprint($historical,$fingerprint)==='9c774676bb33448c94af7f729efbd17d148b4064a1f9e012b5392cc05323a9b1',
    'legacy automation approval bytes');
$historical['v2_policy']=self_healing_v2_profile_bind(12,$entry['self_heal'],'svc_running:Spooler')['policy'];
wa_check(automation_approval_automation_fingerprint($historical,$fingerprint)==='8b0aee4b473ae0fac0d1b205a094a5736ab3610d21984b1f32450ccc77d7b350',
    'instanced automation approval bytes');
$whole=$historical;
$whole['match_rule']='mem';
$whole['v2_policy']=array_replace($historical['v2_policy'],['match_rule_key'=>'mem','match_metric_key'=>'mem','match_instance'=>'']);
$wholeFp=automation_approval_automation_fingerprint($whole,$fingerprint);
$whole['v2_policy']['match_instance']=null;
wa_check(strlen($wholeFp)===64 && automation_approval_automation_fingerprint($whole,$fingerprint)===$wholeFp
    && self_healing_v2_policy_validate($whole['v2_policy'])['policy']['match_instance']==='',
    'device-wide approvals canonically fingerprint the literal empty instance');
$whole['match_rule']='cpu';
$whole['v2_policy']=array_replace($whole['v2_policy'],['match_rule_key'=>'cpu','match_metric_key'=>'cpu','match_instance'=>'']);
$cpuFp=automation_approval_automation_fingerprint($whole,$fingerprint);
$whole['v2_policy']['match_instance']=null;
wa_check(strlen($cpuFp)===64 && $cpuFp!==$wholeFp && automation_approval_automation_fingerprint($whole,$fingerprint)===$cpuFp,
    'CPU and memory approvals retain distinct fingerprints for the same canonical empty instance');
$restored = ['version' => 8] + $script;
wa_check(automation_standing_covers_script($restored, $medium, $catalog), 'an exact copy at a later local version is covered');
wa_check(!automation_standing_covers_script(['body' => $script['body'] . ' '] + $restored, $medium, $catalog), 'one changed byte in the same later version excludes it');
wa_check(automation_approval_script_fingerprint($restored) !== $fingerprint, 'restoring exact material does not restore a personal approval fingerprint');
$approved = [['id' => 1, 'fingerprint' => $fingerprint, 'decision' => 'approved']];
$rejected = [['id' => 2, 'fingerprint' => $fingerprint, 'decision' => 'rejected']];
$stale = [['id' => 3, 'fingerprint' => str_repeat('a', 64), 'decision' => 'approved']];
$broken = [['id' => 4, 'fingerprint' => $fingerprint, 'decision' => 'invalid']];
$ai = ['generated_by_ai' => 1, 'review_required' => 1, 'ai_review_status' => 'pending'] + $script;
foreach ([
    [$script, [], MP_APPROVAL_UNREVIEWED, MP_APPROVAL_APPROVED, 'standing'],
    [$script, $stale, MP_APPROVAL_STALE, MP_APPROVAL_APPROVED, 'standing'],
    [$script, $approved, MP_APPROVAL_APPROVED, MP_APPROVAL_APPROVED, 'person'],
    [$script, array_merge($approved, $rejected), MP_APPROVAL_REJECTED, MP_APPROVAL_REJECTED, null],
    [$script, $broken, MP_APPROVAL_MALFORMED, MP_APPROVAL_MALFORMED, null],
    [$script, null, MP_APPROVAL_STORAGE, MP_APPROVAL_STORAGE, null],
    [null, [], MP_APPROVAL_MISSING_REFERENCE, MP_APPROVAL_MISSING_REFERENCE, null],
    [$ai, [], MP_APPROVAL_AI_REVIEW, MP_APPROVAL_AI_REVIEW, null],
    [['id' => 0] + $script, [], MP_APPROVAL_MALFORMED, MP_APPROVAL_MALFORMED, null],
] as [$candidate, $decisions, $personal, $effective, $source]) {
    wa_check(automation_approval_script_state($candidate, $decisions) === $personal, 'original personal state ' . $personal);
    wa_check(automation_approval_script_state($candidate, $decisions, $off) === $personal, 'explicit Off returns ' . $personal);
    wa_check(automation_approval_script_state($candidate, $decisions, $medium) === $effective, 'standing precedence for ' . $personal);
    wa_check(automation_standing_approval_source($personal, 'script', null, $candidate, $medium, $decisions) === $source, 'attribution for ' . $personal);
}
wa_check(automation_approval_label(MP_APPROVAL_APPROVED, 'standing') === 'Approved by the built-in scripts policy', 'policy attribution has no operator name');
wa_check(automation_approval_label(MP_APPROVAL_APPROVED, 'person') === 'Approved', 'personal label preserved');
wa_check(automation_approval_script_fingerprint($script) === $fingerprint, 'coverage leaves the material fingerprint intact');

$profile = $entry['self_heal'];
$rule = $profile['triggers'][0]['rule_key'];
$subject = ['id' => 12, 'tenant_id' => 1, 'script_id' => 7, 'name' => 'Print service', 'match_rule' => $rule,
    'cooldown_min' => $profile['cooldown_min'], 'max_per_day' => $profile['max_per_day'], 'is_enabled' => 1,
    'v2_policy' => self_healing_v2_profile_bind(12, $profile, $rule)['policy']];
wa_check(automation_standing_covers_subject('automation', $subject, $script, $medium, $catalog), 'exact v2 subject covered');
wa_check(!automation_standing_covers_subject('automation', ['v2_policy' => null] + $subject, $script, $medium, $catalog), 'legacy automation');
wa_check(!automation_standing_covers_subject('automation', ['script_id' => 8] + $subject, $script, $medium, $catalog), 'wrong script reference');
wa_check(!automation_standing_covers_subject('automation', ['tenant_id' => 2] + $subject, $script, $medium, $catalog), 'wrong subject owner');
wa_check(!automation_standing_covers_subject('automation', $subject, $script, $low, $catalog), 'script above ceiling blocks subject coverage');
wa_check(!automation_standing_covers_subject('schedule', $subject, $script, $medium, $catalog), 'a schedule is never covered');
wa_check(automation_approval_subject_state('schedule', $subject, $script, [], $medium) === MP_APPROVAL_UNREVIEWED, 'schedule needs its own click');
$drift = ['max_per_day' => $profile['max_per_day'] + 1] + $subject;
wa_check(automation_approval_subject_state('automation', $drift, $script, [], $medium) === MP_APPROVAL_MALFORMED, 'drifted v2 profile stays malformed');
$subjectFp = automation_approval_automation_fingerprint($subject, $fingerprint);
foreach ([['approved', MP_APPROVAL_APPROVED], ['rejected', MP_APPROVAL_REJECTED], ['broken', MP_APPROVAL_MALFORMED]] as [$decision, $state]) {
    $decisions = [['id' => 7, 'fingerprint' => $subjectFp, 'decision' => $decision]];
    wa_check(automation_approval_subject_state('automation', $subject, $script, $decisions, $medium) === $state, 'subject decision ' . $decision);
}
$subjectState = automation_approval_subject_state('automation', $subject, $script, [], $medium, scriptDecisions: []);
wa_check($subjectState === MP_APPROVAL_APPROVED && automation_approval_subject_state('automation', $subject, $script, $stale, $medium, scriptDecisions: []) === $subjectState, 'unreviewed and stale subject');
wa_check(automation_approval_subject_state('automation', $subject, $script, null, $medium) === MP_APPROVAL_STORAGE, 'unavailable subject decisions');
wa_check(automation_approval_subject_state('automation', $subject, null, [], $medium) === MP_APPROVAL_MISSING_REFERENCE, 'missing subject reference');
wa_check(!automation_approval_gate($subjectState, automation_approval_script_state($script, $rejected, $medium))['ok'], 'rejection blocks a policy-covered item');
$rejectionNote = 'A person rejected an earlier version, so the built-in scripts policy does not apply. Approve the current version to use it.';
$oldFp = str_repeat('b', 64);
$oldYes = ['id' => 10, 'fingerprint' => $oldFp, 'decision' => 'approved'];
$oldNo = ['id' => 20, 'fingerprint' => $oldFp, 'decision' => 'rejected'];
$newYes = ['id' => 30] + $oldYes;
$unknown = ['id' => 40, 'decision' => 'unexpected'] + $oldNo;
wa_check(automation_standing_latest_decision([['id'=>'18446744073709551614'] + $oldNo, ['id'=>'18446744073709551615'] + $oldYes]) === 'approved',
    'decision IDs retain their unsigned BIGINT ordering above the PHP integer limit');
foreach ([[$oldNo, $oldYes], [$oldYes, $oldNo], [$unknown, $oldNo, $oldYes], [$oldYes, $oldNo, $unknown],
    [$oldNo, $newYes, $oldYes]] as $history) {
    $allows = in_array($newYes, $history, true);
    $explainsRejection = !$allows && !in_array($unknown, $history, true);
    $states = automation_approval_material_states('automation', $subject, $script, [], $history, $medium);
    wa_check($states['script_state'] === ($allows ? MP_APPROVAL_APPROVED : MP_APPROVAL_STALE)
        && $states['subject_state'] === ($allows ? MP_APPROVAL_APPROVED : MP_APPROVAL_UNREVIEWED)
        && ($states['standing_approval']['item'] ?? null) === ($allows ? 'standing' : null),
        'only the highest script decision ID controls standing approval for either side');
    wa_check(($states['rejection_note'] ?? null) === ($explainsRejection ? $rejectionNote : null), 'only a known rejection gets the rejection note');
    $states = automation_approval_material_states('automation', $subject, $script, $history, [], $medium);
    wa_check($states['subject_state'] === ($allows ? MP_APPROVAL_APPROVED : MP_APPROVAL_STALE)
        && $states['script_state'] === MP_APPROVAL_APPROVED
        && ($states['rejection_note'] ?? null) === ($explainsRejection ? $rejectionNote : null),
        'only the highest fix decision ID controls its standing approval');
}
wa_check(automation_approval_subject_state('automation', $subject, $script, [], $medium) === MP_APPROVAL_UNREVIEWED,
    'missing script history cannot supply standing approval to a fix');
$currentYes = ['id' => 50, 'fingerprint' => $fingerprint, 'decision' => 'approved'];
wa_check(automation_approval_script_state($script, [$oldNo, $currentYes], $medium, $source) === MP_APPROVAL_APPROVED && $source === 'person',
    'a personal approval of the current version supersedes an old rejection');
wa_check(automation_approval_subject_state('automation', $subject, $script, [$oldNo, ['fingerprint'=>$subjectFp] + $currentYes],
    $medium, $source, []) === MP_APPROVAL_APPROVED && $source === 'person', 'a current personal fix approval after rejection retains its human source');
wa_check(automation_approval_script_state($restored, [$unknown, $currentYes], $medium, $source) === MP_APPROVAL_APPROVED && $source === 'standing',
    'a newer approval of an older version allows standing coverage despite an earlier unknown value');
$mixedHistory = [$approved[0], $oldNo];
$mixed = automation_approval_material_states('automation', $subject, $script, [], $mixedHistory, $medium);
wa_check($mixed['script_state'] === MP_APPROVAL_APPROVED && $mixed['subject_state'] === MP_APPROVAL_UNREVIEWED
    && ($mixed['rejection_note'] ?? null) === $rejectionNote, 'an exact personal script approval cannot grant the fix standing approval across a newer rejection');
wa_check(automation_approval_material_states('automation', $subject, $restored, [], [$oldNo], null)
    === automation_approval_material_states('automation', $subject, $restored, [], [$oldNo], $off), 'absent and disabled policies preserve the personal states and display shape after rejection');
foreach ([['scope_type'=>'global', 'scope_id'=>null], ['scope_type'=>'client', 'scope_id'=>3]] as $scope) {
    wa_check(automation_approval_subject_state('automation', $scope + $subject, $script, [], $medium, scriptDecisions: []) === MP_APPROVAL_APPROVED,
        'an exact-profile fix qualifies in ' . $scope['scope_type'] . ' scope');
}
wa_check(!automation_approval_gate(automation_approval_subject_state('automation', $subject, $script, [], $off),
    automation_approval_script_state($script, [], $off))['ok'] && $subject['is_enabled'] === 1, 'policy withdrawal leaves the switch on and denies the pure gate');
wa_check(mp_approval_activation_guard('script', 'approved', 0, 1) !== null
    && mp_approval_activation_guard('automation', 'approved', 1, 0) !== null, 'existing activation guard refuses approval while live');

$pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY, status TEXT);
    CREATE TABLE users(id INTEGER PRIMARY KEY, tenant_id INT, role TEXT, is_active INT);
    CREATE TABLE ai_staff_members(id INTEGER PRIMARY KEY, tenant_id INT);
    CREATE TABLE automation_approval_decisions(id INTEGER PRIMARY KEY, tenant_id INT, subject_type TEXT, subject_id INT,
        fingerprint TEXT, decision TEXT, note TEXT, decided_by INT, decided_at TEXT);
    CREATE TABLE audit_log(id INTEGER PRIMARY KEY, tenant_id INT, user_id INT, agent_id INT, action TEXT, detail TEXT, ip TEXT,
        actor_type TEXT, ai_staff_id INT, on_behalf_of_user_id INT, case_owner_user_id INT);
    INSERT INTO tenants VALUES(1,'active'),(2,'active');
    INSERT INTO users VALUES(1,1,'admin',1),(2,1,'tech',1),(3,2,'admin',1);
    INSERT INTO automation_approval_decisions(id, tenant_id, decision) VALUES(1,2,'rejected');");
$pdo->exec("CREATE TABLE scripts(id INTEGER PRIMARY KEY, tenant_id INT, version INT, catalog_key TEXT, catalog_revision TEXT, catalog_imported_at TEXT,
        name TEXT, description TEXT, language TEXT, platform TEXT, body TEXT, risk_level TEXT, generated_by_ai INT, review_required INT, ai_review_status TEXT);
    CREATE TABLE automations(id INTEGER PRIMARY KEY, tenant_id INT, script_id INT, name TEXT, match_rule TEXT, cooldown_min INT, max_per_day INT, is_enabled INT);
    CREATE TABLE automation_v2_policies(automation_id INTEGER PRIMARY KEY, match_rule_key TEXT, match_metric_key TEXT, match_instance TEXT,
        verification_timeout_min INT, circuit_failure_limit INT, circuit_window_min INT, tenant_hourly_cap INT, eligible_seen_within_min INT);
    CREATE TABLE script_schedules(id INTEGER PRIMARY KEY, tenant_id INT, script_id INT, name TEXT, recurrence TEXT, interval_min INT, is_enabled INT);
    INSERT INTO script_schedules VALUES(16,1,7,'Reviewed task','interval',60,0),(17,1,7,'Waiting task','interval',60,0);");
$insertFixture = static function (string $table, array $row) use ($pdo): void {
    $fields = implode(',', array_keys($row));
    $marks = implode(',', array_fill(0, count($row), '?'));
    $pdo->prepare("INSERT INTO $table ($fields) VALUES ($marks)")->execute(array_values($row));
};
$insertFixture('scripts', $script);
$insertFixture('automations', ['is_enabled' => 0] + array_diff_key($subject, ['v2_policy' => true]));
$insertFixture('automation_v2_policies', $subject['v2_policy']);
$schedule = $pdo->query('SELECT * FROM script_schedules WHERE id=16')->fetch();
foreach ([['script',7,$fingerprint], ['automation',12,$subjectFp], ['schedule',16,automation_approval_schedule_fingerprint($schedule, $fingerprint)]] as [$kind, $id, $fp]) {
    $pdo->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,decided_by)
        VALUES (1,?,?,?,'approved',1)")->execute([$kind, $id, $fp]);
}
$GLOBALS['CONFIG'] = ['automation' => ['enabled' => true, 'scheduled_enabled' => true]];
$pageChecks = static function () use ($pdo, $subjectFp): array {
    $before = wa_approvals($pdo);
    $reads = [automation_approval_state('script', 7), automation_approval_review_context('automation', 12), automation_approval_can_enable('schedule', 17)];
    $reserve = static fn(array $ctx) => ['ok'=>true, 'script_id'=>(int)$ctx['script']['id']];
    $reservations = [automation_approval_guarded('automation', 12, $reserve, true), automation_approval_guarded('schedule', 16, $reserve, true),
        automation_approval_guarded('schedule', 17, $reserve, true)];
    wa_check($reservations[0]['ok'] && $reservations[1]['ok'] && !$reservations[2]['ok'], 'both dispatcher reservation gates retain personal decisions');
    $result = [automation_set_enabled(12, true), schedule_set_enabled(16, true), schedule_set_enabled(17, true)];
    wa_check($result[0]['ok'] && $result[0]['changed'] && $result[1]['ok'] && $result[1]['changed'], 'personal approvals allow each public page toggle');
    wa_check(!$result[2]['ok'] && str_contains($result[2]['error'], 'Waiting task'), 'public toggle names the item needing its own click');
    $pdo->beginTransaction();
    try { $claim = automation_approval_claim_gates_locked($pdo, 12, $subjectFp); }
    finally { $pdo->rollBack(); }
    wa_check($claim === ['contract_current' => true, 'approval_current' => true], 'personal approvals pass the existing claim');
    wa_check(automation_set_enabled(12, false)['ok'] && schedule_set_enabled(16, false)['ok'], 'public containment switches still turn off');
    wa_check(wa_approvals($pdo) === $before, 'wrappers, display and claim preserve personal history');
    return [$reads, $result, $reservations, $claim];
};
$originalDecisions = wa_approvals($pdo);
wa_check(automation_standing_read($pdo) === null && automation_approval_script_state($script, $approved, automation_standing_read($pdo)) === MP_APPROVAL_APPROVED,
    'pre-migration personal approval still works');
$pdo->beginTransaction();
wa_check(automation_standing_read($pdo, true) === null && $pdo->inTransaction(), 'missing policy table leaves the caller transaction intact');
$pdo->rollBack();
$requiresTransaction = false;
try { automation_standing_read($pdo, true); } catch (LogicException $error) { $requiresTransaction = true; }
wa_check($requiresTransaction, 'locking reads require a transaction');
foreach ([['HY000',1205],['40001',1213],['HY000',2006],['HY000',2013],['08S01',0],['42000',1142]] as [$sqlState,$driverCode]) {
    $error = new PDOException('Synthetic policy read failure');
    $error->errorInfo = [$sqlState,$driverCode,'synthetic'];
    $pdo->policyReadFailure = $error;
    $pdo->beginTransaction();
    try {
        $result = automation_standing_read($pdo,true);
        wa_check($driverCode===1142 && $result===null, 'unreadable table provides no policy inside a valid transaction');
    } catch (PDOException $raised) {
        wa_check($driverCode!==1142 && $raised===$error, 'original retryable failure reaches the transaction owner '.$sqlState.'/'.$driverCode);
    } finally { $pdo->rollBack(); $pdo->policyReadFailure=null; }
}
$pdo->exec('CREATE TABLE automation_standing_policy(tenant_id INTEGER PRIMARY KEY, revision INT, enabled INT, max_risk TEXT, set_by_user_id INT, set_at TEXT);
    CREATE TABLE automation_standing_policy_history(tenant_id INT, revision INT, enabled INT, max_risk TEXT, set_by_user_id INT, set_at TEXT, PRIMARY KEY(tenant_id, revision));');
$set = static fn(string $choice, int $revision, bool $tick = false, ?string $ids = ''): array =>
    wa_checked($pdo, static fn() => automation_standing_set_by_admin($pdo, $choice, $revision, $tick, $ids));
wa_check(automation_standing_read($pdo) === null, 'tenant defaults to Off');
$absentPolicyResults = $pageChecks();
$admin = $GLOBALS['wa_user'];
$_SERVER['REQUEST_METHOD'] = 'GET';
wa_check($set('medium', 0)['reason'] === 'admin_required', 'GET refused');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [];
$csrfRefused = false;
try { $set('low', 0); } catch (DomainException $error) { $csrfRefused = true; }
wa_check($csrfRefused && automation_standing_read($pdo) === null, 'missing CSRF refused');
$_POST = ['csrf' => 'synthetic-form'];
$GLOBALS['wa_user'] = null;
wa_check($set('medium', 0)['reason'] === 'admin_required', 'signed-out request');
$GLOBALS['wa_user'] = ['id' => 2, 'role' => 'tech'] + $admin;
wa_check($set('medium', 0)['reason'] === 'admin_required', 'technician refused');
$GLOBALS['wa_user'] = ['id' => 2] + $admin;
wa_check($set('medium', 0)['reason'] === 'admin_required', 'database role checked');
$GLOBALS['wa_user'] = ['id' => 3] + $admin;
wa_check($set('medium', 0)['reason'] === 'admin_required', 'foreign operator refused under lock');
$GLOBALS['wa_user'] = $admin;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
wa_check($set('medium', 0)['reason'] === 'admin_required', 'inactive operator refused under lock');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
wa_check(!$set('medium', 0)['ok'] && automation_standing_read($pdo) === null, 'suspended tenant cannot set policy');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
$actor = ['id' => 8, 'role_key' => 'l1_tech', 'tenant_id' => 1];
wa_check(ai_staff_scope($pdo, $actor, static fn() => $set('medium', 0))['reason'] === 'admin_required', 'AI staff scope refused even with signed-in admin');
wa_check($set('high', 0)['reason'] === 'invalid_setting', 'high cannot be saved');
wa_check($set('medium', -1)['reason'] === 'invalid_setting', 'invalid revision refused');
wa_check(automation_standing_read($pdo) === null && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0, 'refusals saved nothing');
wa_check($set('medium', 0) === ['ok' => true, 'revision' => 1], 'admin saves first revision');
$saved = automation_standing_read($pdo);
wa_check($saved['max_risk'] === 'medium' && (int)$saved['set_by_user_id'] === 1 && mp_catalog_imported_at_valid($saved['set_at']), 'saves author and UTC time');
wa_check(automation_approval_script_state($script, [], $saved) === MP_APPROVAL_APPROVED, 'policy row supplies revision-one coverage when explicitly passed');
wa_check($set('low', 0)['reason'] === 'stale_revision' && automation_standing_read($pdo) === $saved, 'stale form preserves newer policy');
wa_check($set('low', 1)['revision'] === 2 && automation_approval_script_state($script, [], automation_standing_read($pdo)) === MP_APPROVAL_UNREVIEWED, 'lowering ceiling withdraws medium coverage');
wa_check($set('off', 2)['revision'] === 3 && automation_approval_script_state($lowScript, [], automation_standing_read($pdo)) === MP_APPROVAL_UNREVIEWED, 'Off withdraws low coverage');
wa_check($pageChecks() === $absentPolicyResults, 'state, review context, page toggle results and claim match for absent and disabled policy');
$history = $pdo->query('SELECT * FROM automation_standing_policy_history ORDER BY revision')->fetchAll();
$audits = $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll();
wa_check(array_column($history, 'revision') === [1,2,3] && array_column($history, 'enabled') === [1,1,0], 'one ordered history row per successful save');
wa_check(count($audits) === 3 && $audits[2]['action'] === 'standing_approval_set' && $audits[2]['actor_type'] === 'user'
    && (int)$audits[2]['user_id'] === 1 && $audits[2]['ai_staff_id'] === null
    && $audits[2]['detail'] === 'old_enabled=1 old_max_risk=low old_revision=2 new_enabled=0 new_max_risk=low new_revision=3 starts_count=0 starts=', 'policy audit records operator, both settings, zero count and the empty start list');
foreach (['audit_log', 'automation_standing_policy_history'] as $table) {
    $pdo->exec("CREATE TRIGGER refuse_fixture BEFORE INSERT ON $table BEGIN SELECT RAISE(ABORT, 'fixture'); END");
    wa_check($set('medium', 3)['reason'] === 'storage_unavailable' && (int)automation_standing_read($pdo)['revision'] === 3
        && $pdo->query('SELECT * FROM automation_standing_policy_history ORDER BY revision')->fetchAll() === $history
        && $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll() === $audits, 'all writes roll back on ' . $table . ' failure');
    $pdo->exec('DROP TRIGGER refuse_fixture');
}
wa_check(wa_approvals($pdo) === $originalDecisions, 'entire personal history remains identical across all policy reads and writes');

// A different built-in has no clicks. Seed the On flag to exercise the recorder's actual live-item contract.
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn() => gmdate('Y-m-d H:i:s'));
$secondEntry = $catalog['fix_restart_audiosrv'];
$secondScript = ['id' => 8] + standing_test_script($secondEntry);
$insertFixture('scripts', $secondScript);
$secondProfile = $secondEntry['self_heal'];
$secondRule = $secondProfile['triggers'][0]['rule_key'];
$onItem = ['id' => 22, 'tenant_id' => 1, 'script_id' => 8, 'name' => 'Audio service', 'match_rule' => $secondRule,
    'cooldown_min' => $secondProfile['cooldown_min'], 'max_per_day' => $secondProfile['max_per_day'], 'is_enabled' => 1];
$insertFixture('automations', $onItem);
$insertFixture('automation_v2_policies', self_healing_v2_profile_bind(22, $secondProfile, $secondRule)['policy']);
$preview = static fn(): array => automation_standing_starting_items($pdo, automation_standing_read($pdo), ['off', 'low', 'medium']);
wa_check(automation_standing_rendered_ids('s10,a10,s2,a2,a10') === ['a2','a10','s2','s10'],
    'submitted keys are compared as a set sorted by kind and numeric ID');
$savedRows = static fn(): array => [automation_standing_read($pdo),
    $pdo->query('SELECT * FROM automation_standing_policy_history ORDER BY revision')->fetchAll(),
    $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll()];
$insertFix = static function (int $id, string $name, int $on, int $tenant = 1) use ($insertFixture, $onItem, $secondProfile, $secondRule): void {
    $insertFixture('automations', ['id' => $id, 'tenant_id' => $tenant, 'name' => $name, 'is_enabled' => $on] + $onItem);
    $insertFixture('automation_v2_policies', self_healing_v2_profile_bind($id, $secondProfile, $secondRule)['policy']);
};
$insertFix(23, 'Second audio fix', 0);
$insertFix(24, 'Foreign audio fix', 1, 2);
wa_check(automation_set_enabled(12, true)['ok'], 'a live personally approved fix is present for the preview');
$pdo->exec('UPDATE script_schedules SET script_id=8, is_enabled=1 WHERE id=17');
$snap = $savedRows();
wa_check($preview() === ['off'=>[], 'low'=>[], 'medium'=>['a22'=>'Audio service']], 'only medium would start the live blocked fix; an unreviewed schedule sharing its script, off, already passing and foreign items are absent');
wa_check($set('medium', 3, false, 'a22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'missing tick refuses before policy, history or audit writes');
foreach (['', '22', 's22', 'a23', 'a22,a23', 'a22,unknown', 'a022', 's4294967296', null] as $wrongIds) {
    wa_check($set('medium', 3, true, $wrongIds)['reason'] === 'confirm_running' && $savedRows() === $snap, 'checked but mismatched or malformed preview refuses without writes');
}
$pdo->exec('UPDATE automations SET is_enabled=1 WHERE id=23');
wa_check($set('medium', 3, true, 'a22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'an additional fix switched on since render requires a fresh confirmation');
$pdo->exec('UPDATE automations SET is_enabled=0 WHERE id=22');
wa_check($set('medium', 3, true, 'a22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'a different ID at the same count also refuses');
$pdo->exec('UPDATE automations SET is_enabled=0 WHERE id=23');
wa_check($set('medium', 3, true, 'a22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'the last previewed fix disappearing also requires a fresh list');
$insertFixture('script_schedules', ['id'=>22, 'script_id'=>8, 'name'=>'Nightly audio check', 'is_enabled'=>0] + $schedule);
$scheduleFp = automation_approval_current_fingerprint('schedule', 22);
wa_check(automation_approval_record('schedule', 22, 'approved', '', 1, $scheduleFp)['ok'], 'a person approves the switched-off schedule while its medium script is unreviewed');
$pdo->exec('UPDATE script_schedules SET is_enabled=1 WHERE id=22');
$snap = $savedRows();
wa_check($preview() === ['off'=>[], 'low'=>[], 'medium'=>['s22'=>'Nightly audio check']], 'medium would start the personally approved schedule alone; the unreviewed schedule using the same script stays blocked');
wa_check($set('medium', 3, false, 's22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'a schedule alone requires the medium tick and refusal writes nothing');
wa_check($set('medium', 3, true, 'a22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'a schedule replacing a fix with the same numeric ID invalidates the checked preview');
$pdo->exec('UPDATE script_schedules SET interval_min=61 WHERE id=22');
wa_check($preview()['medium'] === [] && $set('medium', 3, true, 's22')['reason'] === 'confirm_running' && $savedRows() === $snap,
    'a changed schedule loses its personal approval and invalidates the checked preview');
$pdo->exec('UPDATE script_schedules SET interval_min=60 WHERE id=22');
$pdo->exec('UPDATE automations SET is_enabled=1 WHERE id=22');
wa_check($preview()['medium'] === ['a22'=>'Audio service', 's22'=>'Nightly audio check']
    && $set('medium', 3, true, 's22')['reason'] === 'confirm_running' && $savedRows() === $snap, 'both names and both typed keys are required when the fix is switched on too');
wa_check($set('medium', 3, true, 's22,a22')['revision'] === 4, 'admin confirms both live items');
$latestDetail = static fn(): string => $pdo->query("SELECT detail FROM audit_log WHERE action='standing_approval_set' ORDER BY id DESC LIMIT 1")->fetchColumn();
wa_check(str_ends_with($latestDetail(), ' starts_count=2 starts=a22,s22') && $preview() === ['off'=>[], 'low'=>[], 'medium'=>[]], 'audit preserves both kinds at the same ID in sorted order and an already passing item is never a new start');
wa_check(automation_set_enabled(12, false)['ok'], 'return the personally approved fixture to Off');
$pdo->exec('UPDATE script_schedules SET is_enabled=0 WHERE id IN (17,22)');
$policy = automation_standing_read($pdo);
$scriptFp = automation_approval_current_fingerprint('script', 8);
$onFp = automation_approval_current_fingerprint('automation', 22);
wa_check(automation_approval_script_state($secondScript, automation_approval_decisions_for('script', 8), $policy) === MP_APPROVAL_APPROVED
    && automation_approval_subject_state('automation', automation_approval_fetch_subject('automation', 22), $secondScript, [], $policy, scriptDecisions: []) === MP_APPROVAL_APPROVED,
    'both prerequisites in this fixture come from standing approval');
$beforeClicks = wa_approvals($pdo);
$noScriptClick = automation_approval_record('script', 8, 'approved', '', 1, $scriptFp);
$noItemClick = automation_approval_record('automation', 22, 'approved', '', 1, $onFp);
wa_check(!$noScriptClick['ok'] && $noScriptClick['error'] === mp_approval_activation_guard('script', 'approved', 0, 1)
    && !$noItemClick['ok'] && $noItemClick['error'] === mp_approval_activation_guard('automation', 'approved', 1, 0)
    && wa_approvals($pdo) === $beforeClicks, 'the real recorder refuses both live approval clicks with no writes');
$rejection = automation_approval_record('script', 8, 'rejected', 'Fixture rejection', 1, $scriptFp);
wa_check($rejection['ok'] && automation_approval_script_state($secondScript, automation_approval_decisions_for('script', 8), $policy) === MP_APPROVAL_REJECTED
    && (int)automation_approval_fetch_subject('automation', 22)['is_enabled'] === 1, 'a personal rejection takes precedence immediately while the switch stays on');
wa_check(script_save(8, $secondScript['name'], $secondScript['description'], $secondScript['language'], $secondScript['body'], 1)['ok'],
    'the script editor saves the same shipped body after a rejection');
$resaved = script_get(8);
$newScriptFp = automation_approval_current_fingerprint('script', 8);
$newFixFp = automation_approval_current_fingerprint('automation', 22);
wa_check((int)$resaved['version'] === (int)$secondScript['version'] + 1 && $resaved['body'] === $secondScript['body']
    && $scriptFp !== $newScriptFp && $onFp !== $newFixFp, 'both personal fingerprints change on an unchanged save');
$beforeGates = wa_approvals($pdo);
$fix = automation_approval_state('automation', 22);
wa_check($fix['state'] === MP_APPROVAL_UNREVIEWED && $fix['script_state'] === MP_APPROVAL_STALE
    && $fix['policy_note'] === $rejectionNote && automation_approval_state('script', 8)['policy_note'] === $rejectionNote,
    'the fix and script keep their personal states and explain the earlier rejection');
wa_check(automation_approval_review_context('automation', 22)['rejection_note'] === $rejectionNote
    && automation_approval_review_context('script', 8)['rejection_note'] === $rejectionNote, 'both approval cards get the rejection note');
$starts = automation_standing_starting_items($pdo, null, ['medium']);
wa_check(!isset($starts['medium']['a22']) && !automation_approval_can_enable('automation', 22)['ok'],
    'the wider policy preview and read-only switch check exclude the switched-on fix');
$pdo->beginTransaction();
try { $claim = automation_approval_claim_gates_locked($pdo, 22, $newFixFp); }
finally { $pdo->rollBack(); }
wa_check($claim === ['contract_current'=>true, 'approval_current'=>false], 'a matching queued fingerprint reaches and fails the history check');
wa_check(automation_set_enabled(22, false)['ok'], 'operator turns off the referencing item');
wa_check(!automation_set_enabled(22, true)['ok'] && !(int)automation_approval_fetch_subject('automation', 22)['is_enabled']
    && wa_approvals($pdo) === $beforeGates, 'the page cannot switch the fix back on or change personal history');
$click = automation_approval_record('script', 8, 'approved', '', 1, $newScriptFp);
$secondScript = $resaved;
$decisions = automation_approval_decisions_for('script', 8);
wa_check($click['ok'] && (int)$decisions[0]['decided_by'] === 1 && count($decisions) === 2
    && automation_standing_approval_source(automation_approval_script_state($secondScript, $decisions), 'script', null, $secondScript, $policy, $decisions) === 'person'
    && (int)automation_approval_fetch_subject('automation', 22)['is_enabled'] === 0, 'the subsequent Off-state approval is recorded as that person');
// A new personal version can go stale while the shipped material remains eligible.
$pdo->exec("UPDATE scripts SET version=version+1 WHERE id=7");
$subjectFp = automation_approval_current_fingerprint('automation', 12);
$reserve = static fn(array $ctx): array => ['ok'=>true, 'subject_id'=>(int)$ctx['subject']['id']];
$gateMatrix = static function (string $case, bool $allowed) use ($pdo, $subjectFp, $reserve): void {
    $before = wa_approvals($pdo);
    $toggle = automation_set_enabled(12, true);
    $reservation = automation_approval_guarded('automation', 12, $reserve, true);
    $pdo->beginTransaction();
    try { $claim = automation_approval_claim_gates_locked($pdo, 12, $subjectFp); }
    finally { $pdo->rollBack(); }
    wa_check($toggle['ok'] === $allowed && $reservation['ok'] === $allowed && $claim['approval_current'] === $allowed,
        "$case at the actual switch, reservation and claim");
    if ($allowed) {
        wa_check($toggle['standing_approval'] === $reservation['standing_approval']
            && $reservation['standing_approval'] === $claim['standing_approval']
            && $claim['standing_approval']['item'] === 'standing' && $claim['standing_approval']['script'] === 'standing',
            'sources and revision agree across gates');
    }
    wa_check(!schedule_set_enabled(16, true)['ok'] && !automation_approval_guarded('schedule', 16, $reserve, true)['ok'],
        "$case cannot approve a schedule by policy");
    wa_check(wa_approvals($pdo) === $before, "$case writes no decisions");
};
$gateMatrix('medium covers restored bytes', true);
$useAudit = static fn()=>$pdo->query("SELECT detail FROM audit_log WHERE action='standing_approval_used' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$pdo->beginTransaction();
try {
    $claimed = automation_approval_claim_gates_locked($pdo, 12, $subjectFp);
    automation_standing_audit_use($pdo,9,$claimed['standing_approval']);
    wa_check($useAudit()===['automation#12 script#7 item=standing script=standing rev=4'], 'claim evidence carries the locked sources and revision');
} finally { $pdo->rollBack(); }
wa_check($useAudit()===[], 'the audit cannot survive its claim transaction rolling back');
wa_check(automation_approval_state('automation', 12)['standing_approval']['revision'] === 4, 'live display uses the saved revision');
wa_check(automation_approval_review_context('automation', 12)['standing_approval']['item'] === 'standing', 'review shows the policy and keeps personal history separate');
$pdo->exec("INSERT INTO audit_log(tenant_id, action, detail) VALUES(1,'automation_toggle','automation#12 enabled approval=standing_policy rev=4')");
wa_check($set('low', 4)['ok'], 'ceiling lowered after enable');
$gateMatrix('low withdraws medium', false);
wa_check(str_contains(automation_approval_state('automation', 12)['policy_note'], 'no longer covers it')
    && str_contains(automation_approval_review_context('automation', 12)['policy_note'], 'Turn it off'), 'both displays explain a previously covered live fix');
wa_check($preview()['medium'] === ['a12'=>'Print service'] && $set('medium', 5, true, 'a12')['ok'], 'restoring the ceiling explicitly confirms the still-On fix with stale personal decisions');
$pdo->exec('UPDATE automations SET max_per_day=max_per_day+1 WHERE id=12');
$gateMatrix('profile drift', false);
$pdo->exec('UPDATE automations SET max_per_day=max_per_day-1 WHERE id=12');

// Real personal-only writers, with inert fixture modules for unrelated UI and endpoint services.
foreach (['script_run_create','script_run_admission','capabilities','script_community_store','script_community','script_audit','automation_rollup'] as $lib) {
    copy(dirname(__DIR__) . "/lib/$lib.php", "$fixtureRoot/lib/$lib.php");
}
foreach (['render','endpoint_shell','westy_cleanup_stop'] as $lib) file_put_contents("$fixtureRoot/lib/$lib.php", '<?php');
require_once "$fixtureRoot/lib/script_run_create.php";
require_once "$fixtureRoot/lib/script_community_store.php";
require_once "$fixtureRoot/lib/automation_rollup.php";
$pdo->beginTransaction();
try {
    $refusal = null;
    try { script_run_review_script($pdo, 7); } catch (ScriptRunRefused $error) { $refusal = $error->getMessage(); }
    wa_check(str_contains((string)$refusal, 'needs approval'), 'Run on computers refuses the policy-only script');
} finally { $pdo->rollBack(); }
$scriptFp = automation_approval_current_fingerprint('script', 7);
wa_check(mp_community_publish($pdo, 7, 1, $scriptFp)['reason'] === 'source_has_provenance', 'community publisher refuses the policy-only imported script');
$rollup = automation_rollup_load();
$scriptItems = array_column($rollup['script']['items'], null, 'id');
wa_check($scriptItems[7]['label'] === 'Approved by the built-in scripts policy' && $scriptItems[8]['label'] === 'Approved',
    'rollup distinguishes standing from current personal approval');
wa_check($rollup['script']['labels'] === ['Approved'=>1, 'Approved by the built-in scripts policy'=>1], 'counts preserve both label sources');
$policyLabel = 'Approved by the built-in scripts policy';
$listed = westy_admin_list($pdo,'list_automations');
wa_check(str_contains($listed['message'],'Print service (#12), on, '.$policyLabel.', script: '.$policyLabel),
    'Westy identifies the source for both the fix and its referenced script');
wa_check(westy_proposal_fix_prereqs(7)['approval_label']===$policyLabel && !isset(westy_proposal_fix_prereqs(8)['approval_label']),
    'Westy prerequisites distinguish policy-covered and personally approved scripts');
wa_check($useAudit()===[], 'approval displays, rollup and Westy reads never record policy use');
$scriptReject = automation_approval_record('script',7,'rejected','Synthetic live script rejection',1,$scriptFp);
wa_check($scriptReject['ok'] && (int)automation_approval_fetch_subject('automation',12)['is_enabled']===1, 'script rejection is accepted while its fix stays switched on');
$gateMatrix('personal rejection of the script', false);
// Restore the preceding decision history in the private fixture so the item rejection stands alone.
$pdo->exec("DELETE FROM automation_approval_decisions WHERE tenant_id=1 AND subject_type='script' AND subject_id=7 AND decision='rejected'");
$onRejection = automation_approval_record('automation', 12, 'rejected', 'Synthetic rejection', 1, $subjectFp);
wa_check($onRejection['ok'] && $onRejection['script_state'] === MP_APPROVAL_STALE, 'personal receipt excludes policy even when rejecting a live fix');
$gateMatrix('personal rejection of the item', false);
$pdo->exec("UPDATE automations SET name='Renamed print fix' WHERE id=12 AND tenant_id=1");
$renamed = automation_approval_state('automation', 12);
wa_check($renamed['state'] === MP_APPROVAL_STALE && $renamed['script_state'] === MP_APPROVAL_APPROVED
    && $renamed['policy_note'] === $rejectionNote && !automation_set_enabled(12, true)['ok']
    && !isset(automation_standing_starting_items($pdo, null, ['medium'])['medium']['a12']),
    'editing a rejected fix keeps the exact-profile fix out of the switch and widening preview');
$pdo->prepare('UPDATE automations SET name=? WHERE id=12 AND tenant_id=1')->execute([$subject['name']]);
wa_check(automation_approval_state('automation', 12)['state'] === MP_APPROVAL_REJECTED && !automation_set_enabled(12, true)['ok'],
    'restoring the fix to the rejected fingerprint keeps it blocked');
$scheduleFp = automation_approval_current_fingerprint('schedule',16);
wa_check(automation_approval_record('schedule',16,'approved','',1,$scheduleFp)['ok'], 'human gives a fresh personal approval to the Off schedule');
$mixedSchedule = schedule_set_enabled(16,true);
wa_check($mixedSchedule['ok'] && $mixedSchedule['standing_approval']['item']==='person' && $mixedSchedule['standing_approval']['script']==='standing',
    'personally reviewed schedule can use a policy-covered script without claiming the policy approved the schedule');
$scheduleRollup = automation_rollup_load()['schedule'];
wa_check(array_column($scheduleRollup['items'],null,'id')[16]['label']===$policyLabel.' (script only)'
    && $scheduleRollup['labels'][$policyLabel.' (script only)']===1, 'schedule rollup identifies the script as the only policy-approved part');

wa_check($set('off', 6)['ok'], 'turning Off needs no tick while fixes and tasks are switched on');
$pdo->exec('UPDATE automations SET is_enabled=1 WHERE id=22');
wa_check($set('low', 7)['ok'] && str_ends_with($latestDetail(), ' starts_count=0 starts='), 'live medium items need no tick for low');
$largeIds = range(4294967098, 4294967295);
foreach ($largeIds as $id) $insertFix($id, $id === $largeIds[0] ? '' : 'Fix ' . $id, 1);
$pdo->prepare('UPDATE automations SET is_enabled=2 WHERE id=?')->execute([$largeIds[0]]);
$ids = ['a22', ...array_map(static fn(int $id): string => 'a' . $id, $largeIds), 's16'];
$largePreview = $preview()['medium'];
wa_check(count($ids) === 200 && array_keys($largePreview) === $ids, 'the full 200 starting items are sorted by kind and numeric ID even beyond the ten displayed names');
wa_check($largePreview['a' . $largeIds[0]] === '#' . $largeIds[0], 'an unnamed historical fix with a nonzero On flag is still identified in the preview');
$submitted = implode(',', array_reverse([...$ids, 'a22']));
$snap = $savedRows();
foreach (['automation_v2_policies', 'script_schedules'] as $table) {
    $pdo->exec("ALTER TABLE $table RENAME TO unavailable_material");
    wa_check($set('medium', 8, true, $submitted)['reason'] === 'storage_unavailable' && $savedRows() === $snap,
        "an unreadable $table cannot authorize a policy increase");
    $pdo->exec("ALTER TABLE unavailable_material RENAME TO $table");
}
wa_check($set('medium', 8, true, $submitted)['ok'], 'confirmation compares sets, accepting reordered and repeated IDs');
$detail = $latestDetail();
$change = 'old_enabled=1 old_max_risk=low old_revision=8 new_enabled=1 new_max_risk=medium new_revision=9';
$prefix = $change . ' starts_count=200 starts=';
wa_check(strlen($detail) <= 512 && str_starts_with($detail, $prefix) && str_ends_with($detail, '+more'), 'the persisted 200-item audit fits in 512 characters and marks the omitted items');
$shown = explode(',', substr($detail, strlen($prefix), -strlen('+more')));
wa_check($shown === array_slice($ids, 0, count($shown)) && count($shown) < count($ids)
    && strlen($detail . ',' . $ids[count($shown)]) > 512, 'the receipt contains the longest sorted prefix of complete typed keys that fits with the marker');
$shortKeys = array_map(static fn(int $id): string => 'a' . $id, range(1, 99));
$exact = $change . ' starts_count=100 starts=' . implode(',', $shortKeys) . ',s10000';
wa_check(strlen($exact) === 512 && automation_standing_set_detail($change, [...$shortKeys, 's10000']) === $exact,
    'all 100 short keys are preserved without a marker when the full receipt fits exactly');
wa_check(automation_standing_set_detail($change, [...$shortKeys, 's10000', 's10001'])
    === $change . ' starts_count=101 starts=' . implode(',', $shortKeys) . '+more',
    'a further key makes room for the marker only at a whole-key boundary');
wa_check($set('low', 9)['ok'] && $set('off', 10)['ok'], 'lowering and Off both succeed without confirmation for the same live fixes');

// Both items have a current personal approval. Only their common low-risk script still needs one.
$insertFixture('scripts', ['id'=>9] + $lowScript);
$insertFixture('automations', ['id'=>25, 'script_id'=>9, 'is_enabled'=>0, 'name'=>'Low fix'] + $onItem);
$insertFixture('script_schedules', ['id'=>27, 'script_id'=>9, 'is_enabled'=>0, 'name'=>'Low task'] + $schedule);
foreach (['automation'=>25, 'schedule'=>27] as $kind => $id) {
    $fp = automation_approval_current_fingerprint($kind, $id);
    wa_check(automation_approval_record($kind, $id, 'approved', '', 1, $fp)['ok'], "record the personal $kind approval while Off");
}
$pdo->exec('UPDATE automations SET is_enabled=1 WHERE id=25');
$pdo->exec('UPDATE script_schedules SET is_enabled=1 WHERE id=27');
wa_check($preview()['low'] === ['a25'=>'Low fix', 's27'=>'Low task'] && $set('low', 11, true, 'a25,s27')['ok'],
    'a personally approved fix and schedule both start when their shared low script gains coverage');
wa_check(automation_approval_can_enable('schedule', 27)['ok'] && array_keys($preview()['medium']) === $ids,
    'raising from low excludes the fix and schedule already running under low and includes every newly covered medium item');
echo 'PASS ', $GLOBALS['wa_checks'], " standing approval checks\n";
