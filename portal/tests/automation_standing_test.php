<?php
declare(strict_types=1);
require_once __DIR__ . '/automation_standing_fixture.php';

final class StandingTestSqlite extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(preg_replace('/ FOR (?:SHARE|UPDATE)$/D', '', $query), $options);
    }
}

$pdo = new StandingTestSqlite('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
standing_test_application($pdo);
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
wa_check(count($catalog) === count(MP_SCRIPT_CATALOG_PINS) && !array_diff_key(MP_SCRIPT_CATALOG_PINS, $catalog), 'pin set equals catalog');
foreach ($catalog as $key => $entry) wa_check(mp_catalog_pin_ok($entry), 'body pin for ' . $key);

$medium = ['tenant_id' => 1, 'enabled' => 1, 'max_risk' => 'medium', 'revision' => 6];
$low = ['max_risk' => 'low'] + $medium;
$off = ['enabled' => 0] + $medium;
$entry = $catalog['fix_restart_spooler'];
$script = standing_test_script($entry);
$lowScript = standing_test_script($catalog['maint_flush_dns']);
wa_check(automation_standing_covers_script($script, $medium, $catalog), 'current medium script');
wa_check(automation_standing_covers_script($lowScript, $low, $catalog), 'low script at low ceiling');
wa_check(automation_standing_covers_script($lowScript, $medium, $catalog), 'low script at medium ceiling');
wa_check(!automation_standing_covers_script($script, $low, $catalog), 'actual medium risk above ceiling');
wa_check(!automation_standing_covers_script(standing_test_script($catalog['maint_clear_print_queue']), $medium, $catalog), 'high never covered');
foreach ([
    'edited body' => ['body' => $script['body'] . "\n# fixture"],
    'bumped local version only' => ['version' => 2],
    'missing version' => ['version' => null],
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
    wa_check(automation_standing_approval_source($personal, 'script', null, $candidate, $medium) === $source, 'attribution for ' . $personal);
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
$subjectState = automation_approval_subject_state('automation', $subject, $script, [], $medium);
wa_check($subjectState === MP_APPROVAL_APPROVED && automation_approval_subject_state('automation', $subject, $script, $stale, $medium) === $subjectState, 'unreviewed and stale subject');
wa_check(automation_approval_subject_state('automation', $subject, $script, null, $medium) === MP_APPROVAL_STORAGE, 'unavailable subject decisions');
wa_check(automation_approval_subject_state('automation', $subject, null, [], $medium) === MP_APPROVAL_MISSING_REFERENCE, 'missing subject reference');
wa_check(!automation_approval_gate($subjectState, automation_approval_script_state($script, $rejected, $medium))['ok'], 'rejection blocks a policy-covered item');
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
    $result = [automation_set_enabled(12, true), schedule_set_enabled(16, true), schedule_set_enabled(17, true)];
    wa_check($result[0]['ok'] && $result[0]['changed'] && $result[1]['ok'] && $result[1]['changed'], 'personal approvals allow each public page toggle');
    wa_check(!$result[2]['ok'] && str_contains($result[2]['error'], 'Waiting task'), 'public toggle names the item needing its own click');
    $pdo->beginTransaction();
    try { $claim = automation_approval_claim_gates_locked($pdo, 12, $subjectFp); }
    finally { $pdo->rollBack(); }
    wa_check($claim === ['contract_current' => true, 'approval_current' => true], 'personal approvals pass the existing claim');
    wa_check(automation_set_enabled(12, false)['ok'] && schedule_set_enabled(16, false)['ok'], 'public containment switches still turn off');
    wa_check(wa_approvals($pdo) === $before, 'wrappers, display and claim preserve personal history');
    return [$reads, $result, $claim];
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
$pdo->exec('CREATE TABLE automation_standing_policy(tenant_id INTEGER PRIMARY KEY, revision INT, enabled INT, max_risk TEXT, set_by_user_id INT, set_at TEXT);
    CREATE TABLE automation_standing_policy_history(tenant_id INT, revision INT, enabled INT, max_risk TEXT, set_by_user_id INT, set_at TEXT, PRIMARY KEY(tenant_id, revision));');
$set = static fn(string $choice, int $revision): array => wa_checked($pdo, static fn() => automation_standing_set_by_admin($pdo, $choice, $revision));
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
    && $audits[2]['detail'] === 'old_enabled=1 old_max_risk=low old_revision=2 new_enabled=0 new_max_risk=low new_revision=3', 'policy audit records operator and both settings');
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
wa_check($set('medium', 3)['revision'] === 4, 'policy covers the separate live-item fixture');
$policy = automation_standing_read($pdo);
$scriptFp = automation_approval_current_fingerprint('script', 8);
$onFp = automation_approval_current_fingerprint('automation', 22);
wa_check(automation_approval_script_state($secondScript, automation_approval_decisions_for('script', 8), $policy) === MP_APPROVAL_APPROVED
    && automation_approval_subject_state('automation', automation_approval_fetch_subject('automation', 22), $secondScript, [], $policy) === MP_APPROVAL_APPROVED,
    'both prerequisites in this fixture come from standing approval');
$noScriptClick = automation_approval_record('script', 8, 'approved', '', 1, $scriptFp);
$noItemClick = automation_approval_record('automation', 22, 'approved', '', 1, $onFp);
wa_check(!$noScriptClick['ok'] && $noScriptClick['error'] === mp_approval_activation_guard('script', 'approved', 0, 1)
    && !$noItemClick['ok'] && $noItemClick['error'] === mp_approval_activation_guard('automation', 'approved', 1, 0)
    && wa_approvals($pdo) === $originalDecisions, 'the real recorder refuses both live approval clicks with no writes');
$rejection = automation_approval_record('script', 8, 'rejected', 'Fixture rejection', 1, $scriptFp);
wa_check($rejection['ok'] && automation_approval_script_state($secondScript, automation_approval_decisions_for('script', 8), $policy) === MP_APPROVAL_REJECTED
    && (int)automation_approval_fetch_subject('automation', 22)['is_enabled'] === 1, 'a personal rejection takes precedence immediately while the switch stays on');
wa_check(automation_set_enabled(22, false)['ok'], 'operator turns off the referencing item');
$click = automation_approval_record('script', 8, 'approved', '', 1, $scriptFp);
$decisions = automation_approval_decisions_for('script', 8);
wa_check($click['ok'] && (int)$decisions[0]['decided_by'] === 1 && count($decisions) === 2
    && automation_standing_approval_source(automation_approval_script_state($secondScript, $decisions), 'script', null, $secondScript, $policy) === 'person'
    && (int)automation_approval_fetch_subject('automation', 22)['is_enabled'] === 0, 'the subsequent Off-state approval is recorded as that person');
echo 'PASS ', $GLOBALS['wa_checks'], " standing approval checks\n";
