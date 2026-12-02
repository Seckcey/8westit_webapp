<?php
/** Additional cases for enroll_refusals_mysql_test.php's private HTTP server and disposable DB. */
declare(strict_types=1);
if (!defined('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP') || !isset($post, $reset, $downSql)) exit(2);

// M4 / T12. Exercise the last refusal before each boundary and the first eligible answer.
$reset();
$parkUid = $uuid(1001);
$legacy = ['agent_uid' => $parkUid];
$beforeAgents = $agents();
$uses = static fn() => $p->query('SELECT id,use_count FROM enrollment_keys ORDER BY id')->fetchAll();
$beforeUses = $uses();
cp_check($post($legacy) === $error(403, $badMessage), 'M4 new Windows UID');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 23 HOUR, refusal_count=19 WHERE agent_uid=?')->execute([$parkUid]);
cp_check($post($legacy) === $error(403, $badMessage), 'M4 count alone cannot park');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 1 DAY, refusal_count=18 WHERE agent_uid=?')->execute([$parkUid]);
cp_check($post($legacy) === $error(403, $badMessage), 'M4 age alone cannot park');
cp_check($post($legacy + ['os_name' => 'macOS']) === $error(403, $badMessage), 'M4 macOS never parks');
cp_check($post($legacy + $stopFlag) === $error(410, $badMessage), 'M4 stop-aware Windows never parks');

$config['enroll_refusals'] = ['park_old_agents' => false];
$saveConfig = static function () use (&$config, $root): void {
    file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
};
$saveConfig();
cp_check($post($legacy) === $error(403, $badMessage) && $row($parkUid)['parked_at'] === null, 'M4 switch off');
unset($config['enroll_refusals']);
$saveConfig();
cp_check($post($legacy + ['enroll_stop' => '1']) === $park, 'M4 exact three-field legacy wire response, default on');
cp_check($audits() === [$badAudit, $parkAudit] && (int)$row($parkUid)['park_window_count'] === 1, 'M4 one park audit');
// Simulate gaps of more than ten minutes, all within the same park day. Actually issue all 30 answers.
$ageBursts = static function () use ($p): void {
    $p->exec('UPDATE enroll_refusals SET burst_started_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE WHERE burst_count>0');
    $p->exec('UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE');
};
for ($i = 2; $i <= 30; ++$i) {
    if ($i % 5 === 2) $ageBursts();
    cp_check($post($legacy) === $park, 'M4 park answer ' . $i);
}
cp_check($audits() === [$badAudit, $parkAudit] && (int)$row($parkUid)['park_window_count'] === 30, 'M4 no duplicate park audit');
cp_check($post($legacy) === $error(403, $badMessage) && (int)$row($parkUid)['park_disabled'] === 1
    && (int)$row($parkUid)['park_window_count'] === 30, 'M4 answer 31 is a real refusal');
$p->prepare('UPDATE enroll_refusals SET park_window_started_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_uid=?')->execute([$parkUid]);
cp_check($post($legacy) === $error(403, $badMessage), 'M4 disabled UID stays disabled in a new window');
$p->prepare('UPDATE enroll_refusals SET park_disabled=0, parked_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_uid=?')->execute([$parkUid]);
cp_check($post($legacy + ['enrollment_key' => $expired]) === $park
    && $audits() === [$badAudit, $parkAudit, $expiredAudit, $parkAudit], 'M4 resumed parking and changed reason');
cp_check($agents() === $beforeAgents && $uses() === $beforeUses, 'M4 all park answers leave every agent and key use unchanged');
$validToken($post($legacy + ['enrollment_key' => $good]), $parkUid);
cp_check($row($parkUid) === null, 'M4 an eligible legacy UID with a valid key immediately enrolls');

// M5. Execute the actual down SQL and drive the old contract repeatedly, including its audit-only 429.
$reset();
$p->exec($downSql);
cp_check($exists() === 0, 'M5 genuinely missing table');
foreach ([[$bad, $badMessage, $badAudit], [$bad, $badMessage, $badAudit], [$expired, $expiredMessage, $expiredAudit]] as [$key, $message, $detail]) {
    cp_check($post(['enrollment_key' => $key] + $stopFlag) === $error(403, $message), 'M5 missing table returns the original wire answer');
}
cp_check($audits() === [$badAudit, $badAudit, $expiredAudit], 'M5 exact legacy audit rows');
for ($i = 3; $i < 10; ++$i) cp_check($post() === $error(403, $badMessage), 'M5 legacy count');
cp_check($post($stopFlag) === $limit && count($audits()) === 11, 'M5 old 429 after ten audit rows');
$p->exec("CREATE TRIGGER s6_fail_limit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.detail LIKE 'rejected throttled %' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
cp_check($post($stopFlag) === $error(403, $badMessage)
    && $audits() === array_merge([$badAudit, $badAudit, $expiredAudit], array_fill(0, 7, $badAudit),
        ['rejected throttled host=Synthetic computer', $badAudit]), 'M5 a throwing limit audit falls back to the original refusal');
$p->exec('DROP TRIGGER s6_fail_limit');
$validToken($post(['enrollment_key' => $good, 'agent_uid' => $uuid(1002)]), $uuid(1002));

mp_test_execute_sql_file($p, $migration);
$reset();
$fail = " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic bookkeeping failure'";
$p->exec('CREATE TRIGGER s6_fail_write BEFORE INSERT ON enroll_refusals FOR EACH ROW' . $fail);
cp_check($post($stopFlag) === $error(403, $badMessage) && $audits() === [$badAudit] && $row($uid) === null,
    'M5 throwing write falls back exactly once');
$p->exec('DROP TRIGGER s6_fail_write');
$reset();
// Pruning runs after the new row and its audit. A late failure must roll back both before fallback.
$old->execute([$uuid(1003), $stale, $stale]);
$p->exec('CREATE TRIGGER s6_fail_prune BEFORE DELETE ON enroll_refusals FOR EACH ROW' . $fail);
cp_check($post(['enrollment_key' => $expired] + $stopFlag) === $error(403, $expiredMessage)
    && $row($uid) === null && $row($uuid(1003)) !== null && $audits() === [$expiredAudit], 'M5 throwing prune rolls back row and audit');
$p->exec('DROP TRIGGER s6_fail_prune');
$reset();
cp_check($post($legacy) === $error(403, $badMessage), 'M5 establish a refusal row');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY, refusal_count=19 WHERE agent_uid=?')->execute([$parkUid]);
$prior = $row($parkUid);
$p->exec("CREATE TRIGGER s6_fail_park BEFORE INSERT ON audit_log FOR EACH ROW
    BEGIN IF NEW.detail LIKE 'parked %' THEN" . $fail . "; END IF; END");
cp_check($post($legacy) === $error(403, $badMessage) && $row($parkUid) === $prior && $audits() === [$badAudit, $badAudit],
    'M5 failed park audit returns 403 and rolls back every park counter');
$p->exec('DROP TRIGGER s6_fail_park');
$p->exec('CREATE TRIGGER s6_fail_clear BEFORE DELETE ON enroll_refusals FOR EACH ROW' . $fail);
$validToken($post($legacy + ['enrollment_key' => $good]), $parkUid);
cp_check($row($parkUid) === $prior, 'M5 a throwing clear cannot lose an accepted enrollment');
$p->exec('DROP TRIGGER s6_fail_clear');

// M6: migrated storage, same UID, and both forms of proven rotation. The older rt_hello test
// also runs unchanged against its original pre-migration fixture.
$reset();
$rotationUid = $uuid(1010);
$rotationBody = ['agent_uid' => $rotationUid, 'agent_version' => '1.27.0'];
$token = $validToken($post($rotationBody + ['enrollment_key' => $good]), $rotationUid);
cp_check($post($rotationBody) === $error(403, $badMessage), 'M6 ordinary refusal seeds the same UID');
$prior = $row($rotationUid);
$before = $audits();
for ($i = 0; $i < 6; ++$i) cp_check($post($rotationBody + $stopFlag, $token) === $error(403, $badMessage), 'M6 proven rotation refusal');
cp_check($post($rotationBody + $stopFlag, $token) === $limit, 'M6 seventh rotation is throttled on the computer');
$rotationRows = $p->query("SELECT a.tenant_id, a.agent_id, a.detail FROM audit_log a WHERE a.action='token_rotation_refused' ORDER BY a.id")->fetchAll();
$q = $p->prepare('SELECT id FROM agents WHERE agent_uid=?'); $q->execute([$rotationUid]);
$agentId = (int)$q->fetchColumn();
cp_check(count($rotationRows) === 6 && $agentId > 0, 'M6 six rotation audit rows');
foreach ($rotationRows as $audit) {
    cp_check((int)$audit['agent_id'] === $agentId && (int)$audit['tenant_id'] === 1 && $audit['detail'] === 'reason=bad_key', 'M6 original rotation audit identity and text');
}
$renewed = $validToken($post($rotationBody + ['enrollment_key' => $good] + $stopFlag, $token), $rotationUid);
cp_check($renewed !== $token && $row($rotationUid) === $prior && $audits() === $before,
    'M6 refused and successful proven rotations never modify the ordinary refusal row or address audit');

// T14. Prove the first lookup saw a valid key before changing it under the tenant lock. A generic
// locked recheck must remain generic for both stop-aware and park-eligible callers.
foreach (['bad_key', 'expired_key'] as $reason) {
    foreach ([true, false] as $stop) {
        $reset();
        $raceUid = $uuid(1011);
        cp_check($post(['agent_uid' => $raceUid]) === $error(403, $badMessage), 'M2 race fixture row');
        $p->prepare('UPDATE enroll_refusals SET refusal_count=19, first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_uid=?')->execute([$raceUid]);
        $raceKey = $newKey(10);
        $p->beginTransaction();
        $socket = null;
        try {
            $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetch();
            $socket = stream_socket_client('tcp://' . $address, $errno, $errstr, 5);
            if (!$socket) throw new RuntimeException('Could not connect enrollment race fixture');
            stream_set_timeout($socket, 12);
            $payload = json_encode(array_replace($body, ['agent_uid' => $raceUid, 'enroll_stop' => $stop, 'enrollment_key' => $raceKey]), JSON_THROW_ON_ERROR);
            fwrite($socket, "POST /api/enroll.php HTTP/1.0\r\nHost: $address\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: "
                . strlen($payload) . "\r\n\r\n" . $payload);
            $waiting = false;
            for ($deadline = microtime(true) + 8; microtime(true) < $deadline && !$waiting; usleep(20000)) {
                foreach ($p->query('SHOW FULL PROCESSLIST')->fetchAll() as $process) {
                    $process = array_change_key_case($process, CASE_LOWER);
                    if ($process['db'] === $schema && preg_match('/^SELECT status FROM tenants WHERE id = .+ FOR UPDATE$/i', (string)$process['info'])) {
                        $waiting = true;
                        break;
                    }
                }
            }
            cp_check($waiting, 'M2 endpoint reached the tenant lock with its valid candidate key');
            $change = $reason === 'bad_key' ? 'is_active=0' : "expires_at='2000-01-01'";
            $p->prepare("UPDATE enrollment_keys SET $change WHERE key_value=?")->execute([$raceKey]);
            $p->commit();
            [$head, $wire] = explode("\r\n\r\n", stream_get_contents($socket), 2);
            cp_check(preg_match('~^HTTP/\S+ 403\b~', $head) === 1 && stripos($head, 'Retry-After:') === false
                && $wire === $error(403, 'Enrollment key not accepted')[1] && $row($raceUid)['reason'] === $reason,
                'M2 raced key keeps its generic refusal and records the internal reason');
        } finally {
            if ($p->inTransaction()) $p->rollBack();
            if (is_resource($socket)) fclose($socket);
        }
    }
}
