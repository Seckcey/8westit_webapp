<?php
/** Cases executed by enroll_credential_mysql_test.php through run_page.php and the real handlers. */
declare(strict_types=1);
if (!isset($page, $p, $newKey, $admit, $agent, $beat, $funnelCount, $migration)) exit(2);

// S5b row 7. Keep the same bearer, agent row, body and response bytes across both schema shapes.
[$legacyId, $legacyKey] = $newKey(10);
$legacyToken = mp_et_make($oldSecret, $legacyId);
$proof = mp_ec_fingerprint($legacyToken);
$module = ['name' => 'execution', 'version' => '0.160.1', 'state' => 'ready', 'error' => '', 'pct' => 100];
$legacyCases = [];
foreach (['1.24.0', '1.28.0', '1.29.0'] as $i => $version) {
    $uid = $uuid(6000 + $i);
    [$bearer] = $admit('enroll_exchange', ['enroll_token' => $legacyToken, 'agent_uid' => $uid, 'agent_version' => $version]);
    $body = ['agent_version' => $version, 'last_user' => 'fixture', 'local_ip' => '192.0.2.8'];
    if ($version !== '1.24.0') $body += ['capabilities' => ['modules_v1'], 'modules' => [$module]];
    $baseline = $beat($bearer, $body);
    cp_check(!array_key_exists('enroll_refresh', json_decode($baseline[1], true))
        && $beat($bearer, $body + ['enroll_refresh' => $proof]) === $baseline,
        "S5b row 7 $version current record preserves the no-field answer");
    $legacyCases[] = [$version, $bearer, $body, $baseline];
}

// S5b row 8. An enrollment mints a fresh, random bearer every time. Compare the remaining
// response bytes and verify each actual bearer against the committed hash before normalizing it.
$routes = ['enroll' => ['enrollment_key' => $legacyKey], 'enroll_exchange' => ['enroll_token' => $legacyToken]];
$admissionBytes = [];
foreach ($routes as $route => $fields) {
    [$bearer, $reply] = $admit($route, $fields + ['agent_uid' => $uuid(6010)]);
    $admissionBytes[$route] = str_replace($bearer, '<issued>', $reply);
}
$p->exec('ALTER TABLE agents DROP COLUMN enroll_key_id, DROP COLUMN enroll_cred_kind, DROP COLUMN enroll_cred_fp,
    DROP COLUMN enroll_cred_auth_hash, DROP COLUMN enroll_cred_at, DROP COLUMN enroll_cred_offered_at');
cp_check(!array_key_exists('enroll_cred_kind', $agent($uuid(6010)))
    && !array_key_exists('enroll_cred_auth_hash', $agent($uuid(6010))), 'S5b row 7 the fixture has the predecessor schema');
foreach ($legacyCases as [$version, $bearer, $body, $baseline]) {
    $without = $beat($bearer, $body);
    cp_check($without === $baseline && $beat($bearer, $body + ['enroll_refresh' => $proof]) === $without,
        "S5b row 7 $version identical status and bytes without the columns, including a well-formed opt-in");
}
foreach ($routes as $route => $fields) {
    [$bearer, $reply] = $admit($route, $fields + ['agent_uid' => $uuid(6010)]);
    cp_check(str_replace($bearer, '<issued>', $reply) === $admissionBytes[$route], "S5b row 8 $route succeeds before migration");
}
cp_check(str_contains($runReport(), 'Credential recording is unavailable before the migration.'),
    'S5b row 7 read-only report explains the missing columns');
mp_test_execute_sql_file($p, $migration);
foreach ($legacyCases as [$version, $bearer, $body, $baseline]) {
    $without = $beat($bearer, $body);
    cp_check($without === $baseline && $beat($bearer, $body + ['enroll_refresh' => null]) === $without,
        "S5b row 7 $version unchanged after columns are restored");
    $expected = json_decode($without[1], true, 32, JSON_THROW_ON_ERROR);
    cp_check(!isset($expected['rotate_token']), 'S5b row 7 fixture isolates the new rotation request');
    $expected['rotate_token'] = true;
    [$status, $wire] = $beat($bearer, $body + ['enroll_refresh' => $proof]);
    $answer = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
    ksort($answer);
    ksort($expected);
    cp_check($status === 200 && $answer === $expected, 'S5b row 7 recorded NULL only requests ordinary rotation');
    cp_check(!array_key_exists('enroll_refresh_recorded_before', $config) && $answer['rotate_token'] === true
        && !isset($answer['enroll_refresh']), 'S5b 12.4 unrecorded computer rotates without a cutoff');
}
[$status, $wire] = $page('heartbeat', ['enroll_refresh' => $proof], 'unknown-fixture-bearer');
cp_check($status === 401 && !isset(json_decode($wire, true)['enroll_refresh']), 'S5b row 6 authenticated POST only');

// S5b row 10. run_page.php exits after shutdown handlers, so the claimed funnel row is visible.
$uid = $uuid(6020);
$before = $funnelCount();
[$bearer] = $admit('enroll_exchange', ['enroll_token' => $legacyToken, 'agent_uid' => '  ' . $uid . '  ']);
$funnel = $one("SELECT tenant_id, detail FROM audit_log WHERE action='installer_enrollment_check' ORDER BY id DESC LIMIT 1");
$dl = mp_et_attempt($oldSecret, $legacyId, $uid);
cp_check($funnelCount() === $before + 1 && (int)$funnel['tenant_id'] === 1
    && str_starts_with($funnel['detail'], 'dl=' . $dl . ' kid=' . $legacyId . ' ')
    && str_contains($funnel['detail'], 'phase=exchange result=ok'), 'S5b row 10 install writes one row for the trimmed uid');
$admit('enroll_exchange', ['enroll_token' => $legacyToken, 'agent_uid' => $uid], $bearer);
cp_check($funnelCount() === $before + 1, 'S5b row 10 authenticated rotation writes no funnel row');
[$status, $wire] = $page('enroll_exchange', ['enroll_token' => $legacyToken]);
cp_check($status === 400 && $wire === '{"ok":false,"error":"Invalid agent_uid"}' && $funnelCount() === $before + 2
    && str_contains($one("SELECT detail FROM audit_log WHERE action='installer_enrollment_check' ORDER BY id DESC LIMIT 1")['detail'],
        'phase=exchange result=refused'), 'S5b row 10 early 400 records a refusal before the rotation decision');
