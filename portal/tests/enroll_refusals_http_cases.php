<?php
/** Additional cases for enroll_refusals_mysql_test.php's private HTTP server and disposable DB. */
declare(strict_types=1);
if (!defined('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP') || !isset($post, $reset, $downSql)) exit(2);

// M4 / T12. Exercise the last refusal before each boundary and the first eligible answer.
$reset();
$parkUid = $uuid(1001);
$legacy = ['agent_uid' => $parkUid];
$beforeAgents = $agents();
$keys = static fn() => $p->query('SELECT * FROM enrollment_keys ORDER BY id')->fetchAll();
$beforeKeys = $keys();
$installResults = static fn() => mp_if_report($p, 1, 7, false);
$beforeResults = $installResults();
$check($post($legacy) === $error(403, $badMessage), 'M4 new Windows UID');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 23 HOUR, refusal_count=19 WHERE agent_uid=?')->execute([$parkUid]);
$check($post($legacy) === $error(403, $badMessage), 'M4 count alone cannot park');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 1 DAY, refusal_count=18 WHERE agent_uid=?')->execute([$parkUid]);
$check($post($legacy) === $error(403, $badMessage), 'M4 age alone cannot park');
$check($post($legacy + ['os_name' => 'macOS']) === $error(403, $badMessage), 'M4 macOS never parks');
$check($post($legacy + $stopFlag) === $error(410, $badMessage), 'M4 stop-aware Windows never parks');

$config['enroll_refusals'] = ['park_old_agents' => false];
$saveConfig = static function () use (&$config, $root): void {
    $php = '<?php return ' . var_export($config, true) . ';';
    if (file_put_contents($root . '/config/config.php', $php) !== strlen($php)) throw new RuntimeException('Could not write the fixture config');
};
$saveConfig();
$check($post($legacy) === $error(403, $badMessage) && $row($parkUid)['parked_at'] === null, 'M4 switch off');
unset($config['enroll_refusals']);
$saveConfig();
$burstBeforePark = (int)$row($parkUid)['burst_count'];
$check($post($legacy + ['enroll_stop' => '1']) === $park, 'M4 exact three-field legacy wire response, default on');
$details = $audits();
$check($details === [$badAudit, $parkAudit] && mp_audit_action_label('enroll', $details[1]) === 'Refused a computer setup'
    && (int)$row($parkUid)['burst_count'] === $burstBeforePark && (int)$row($parkUid)['park_window_count'] === 1,
    'M4 first park is labeled a refused setup and counted only through its audit');
// Simulate gaps of more than ten minutes, all within the same park day. Actually issue all 30 answers.
$ageBursts = static function () use ($p): void {
    $p->exec('UPDATE enroll_refusals SET burst_started_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE WHERE burst_count>0');
    $p->exec('UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE');
};
for ($i = 2; $i <= 30; ++$i) {
    if ($i % 5 === 2) $ageBursts();
    $check($post($legacy) === $park, 'M4 park answer ' . $i);
}
$check($audits() === [$badAudit, $parkAudit] && (int)$row($parkUid)['park_window_count'] === 30, 'M4 no duplicate park audit');
$check($post($legacy) === $error(403, $badMessage) && (int)$row($parkUid)['park_disabled'] === 1
    && (int)$row($parkUid)['park_window_count'] === 30, 'M4 answer 31 is a real refusal');
$p->prepare('UPDATE enroll_refusals SET park_window_started_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_uid=?')->execute([$parkUid]);
$check($post($legacy) === $error(403, $badMessage), 'M4 disabled UID stays disabled in a new window');
$check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE (action='enroll' AND detail NOT LIKE 'rejected%')
    OR action IN ('enroll_reattach','enrollment_receipt')")->fetchColumn() === 0, 'M4 no successful setup, reattachment or receipt for parking');
$check($agents() === $beforeAgents && $keys() === $beforeKeys && $installResults() === $beforeResults,
    'M4 all park answers preserve every agent, enrollment key and Install results number');
$validToken($post($legacy + ['enrollment_key' => $good]), $parkUid);
$check($row($parkUid) === null && array_sum(array_column($installResults()['days'], 'windows')) === 1,
    'M4 the next request with a valid key clears the disabled row and counts a real Windows setup');

// Both audits would be due on resumption. Ten requests, including that park, fill one address window.
$reset();
$resumedUid = $uuid(1004);
$resumed = ['agent_uid' => $resumedUid];
$check($post($resumed) === $error(403, $badMessage), 'M4 establish the resumed-park fixture');
$p->prepare('UPDATE enroll_refusals SET refusal_count=19, first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY,
    last_audited_at=UTC_TIMESTAMP()-INTERVAL 2 DAY, parked_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE agent_uid=?')->execute([$resumedUid]);
for ($i = 2; $i <= 10; ++$i) {
    $check($post($resumed + ['enrollment_key' => $expired]) === $park, 'M4 resumed park at address request ' . $i);
}
$check($audits() === [$badAudit, $parkAudit] && $row($resumedUid)['reason'] === 'expired_key'
    && (int)$row($resumedUid)['burst_count'] === 8, 'M4 two rejected audits and eight suppressed refusals');
$check($post(['agent_uid' => $uuid(1005)]) === $limit, 'M4 the eleventh refusal trips the address limit');
$validToken($post($resumed + ['enrollment_key' => $good]), $resumedUid);
$check($row($resumedUid) === null, 'M4 the parked computer enrolls on its next request even at the address limit');

$reset();
$stoppedUid = $uuid(1006);
$stopped = ['agent_uid' => $stoppedUid] + $stopFlag;
$check($post($stopped) === $error(410, $badMessage) && (int)$row($stoppedUid)['refusal_count'] === 1, 'M2 stop recorded');
$validToken($post($stopped + ['enrollment_key' => $good]), $stoppedUid);
$check($row($stoppedUid) === null, 'M2 the stopped computer enrolls on its next request');

$reset();
$config['enroll_refusals'] = ['park_old_agents' => false];
$saveConfig();
$offUid = $uuid(1009);
$off = ['agent_uid' => $offUid];
$check($post($off) === $error(403, $badMessage), 'M4 establish a row with the operator switch off');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY, refusal_count=49 WHERE agent_uid=?')->execute([$offUid]);
$check($post($off) === $error(403, $badMessage) && (int)$row($offUid)['refusal_count'] === 50, 'M4 eligible computer gets 403 while parking is off');
$validToken($post($off + ['enrollment_key' => $good]), $offUid);
$check($row($offUid) === null, 'M4 a valid key enrolls immediately with the operator switch off');
unset($config['enroll_refusals']);
$saveConfig();

// The local fixture binds real TCP source addresses. Age only the address windows between groups of ten.
$reset();
$knownUid = $uuid(1007);
$known = ['agent_uid' => $knownUid];
$addressA = '127.0.0.2';
$addressB = '127.0.0.3';
$originalToken = $validToken($post($known + ['enrollment_key' => $good], null, $addressB), $knownUid);
for ($i = 1; $i <= 25; ++$i) {
    if ($i === 11 || $i === 21) $ageBursts();
    $check($post($known, null, $addressA) === $error(403, $badMessage), 'M3 known UID, refused request ' . $i);
    if ($i === 10) {
        $probe = ['agent_uid' => $uuid(1008)];
        $check($post($probe, null, $addressA) === $limit, 'M3 ten refusals limit address A');
        $check($post($probe, null, $addressB) === $error(403, $badMessage) && $row($probe['agent_uid'])['last_ip'] === $addressB,
            'M3 the same bad key from address B gets its ordinary refusal');
        $check($post($probe, null, $addressB) === $error(403, $badMessage) && (int)$row($probe['agent_uid'])['burst_count'] === 1,
            'M3 the first audit at B does not combine with the nine suppressed attempts at A');
    }
}
$check((int)$row($knownUid)['refusal_count'] === 25 && $row($knownUid)['last_ip'] === $addressA,
    'M3 all 25 refused attempts for the known computer came from address A');
$recovered = $validToken($post($known + ['enrollment_key' => $good], null, $addressB), $knownUid);
$check($recovered !== $originalToken && $row($knownUid) === null, 'M2 real computer at B immediately receives a fresh committed token and clears the row');

$reset();
foreach ([$addressA, $addressA, $addressB, $addressB] as $sourceIp) {
    $check($post([], null, $sourceIp) === $error(403, $badMessage), 'M3 a laptop that moves once gets its ordinary refusal');
}
$auditIps = $p->query("SELECT ip FROM audit_log WHERE action='enroll' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$check($audits() === [$badAudit, $badAudit] && $auditIps === [$addressA, $addressB] && (int)$row($uid)['burst_count'] === 1,
    'M3 only the first refusal at each address is audited for a laptop that moves once');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY, refusal_count=19 WHERE agent_uid=?')->execute([$uid]);
$check($post([], null, $addressA) === $park && $audits() === [$badAudit, $badAudit, $badAudit]
    && (int)$row($uid)['burst_count'] === 0, 'M4 a move that starts parking writes only the ordinary rejected audit');

$reset();
for ($attempt = 1; $attempt <= 10; ++$attempt) {
    foreach ([$addressA, $addressB] as $sourceIp) {
        $check($post([], null, $sourceIp) === $error(403, $badMessage), "M3 alternating UID, refusal $attempt at $sourceIp");
    }
}
$check($audits() === array_fill(0, 20, $badAudit) && (int)$row($uid)['burst_count'] === 0,
    'M3 each change of address is counted once through its ordinary audit');
foreach ([$addressA, $addressB] as $sourceIp) {
    $check($post([], null, $sourceIp) === $limit, "M3 alternating UID, eleventh refusal at $sourceIp is throttled");
}

// M5. Execute the actual down SQL and drive the old contract repeatedly, including its audit-only 429.
$reset();
$p->exec($downSql);
$check($exists() === 0, 'M5 genuinely missing table');
$expectedGates = [];
foreach ($candidateKeys as $reason => $key) {
    $expectedGates[] = $gateDetail($reason, $key);
    $check($post(['enrollment_key' => $key] + $stopFlag) === $error(403, 'Enrollment key not accepted')
        && $audits() === $expectedGates, 'M5 original candidate-gate fallback audit for ' . $reason);
}
$p->exec('DELETE FROM audit_log');
foreach ([[$bad, $badMessage, $badAudit], [$bad, $badMessage, $badAudit], [$expired, $expiredMessage, $expiredAudit]] as [$key, $message, $detail]) {
    $check($post(['enrollment_key' => $key] + $stopFlag) === $error(403, $message), 'M5 missing table returns the original wire answer');
}
$check($audits() === [$badAudit, $badAudit, $expiredAudit], 'M5 exact legacy audit rows');
for ($i = 3; $i < 10; ++$i) $check($post() === $error(403, $badMessage), 'M5 legacy count');
$check($post($stopFlag) === $limit && count($audits()) === 11, 'M5 old 429 after ten audit rows');
$p->exec("CREATE TRIGGER s6_fail_limit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.detail LIKE 'rejected throttled %' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
$check($post($stopFlag) === $error(403, $badMessage)
    && $audits() === array_merge([$badAudit, $badAudit, $expiredAudit], array_fill(0, 7, $badAudit),
        ['rejected throttled host=Synthetic computer', $badAudit]), 'M5 a throwing limit audit falls back to the original refusal');
$p->exec('DROP TRIGGER s6_fail_limit');
$validToken($post(['enrollment_key' => $good, 'agent_uid' => $uuid(1002)]), $uuid(1002));

mp_test_execute_sql_file($p, $migration);
$reset();
$fail = " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic bookkeeping failure'";
$p->exec('CREATE TRIGGER s6_fail_write BEFORE INSERT ON enroll_refusals FOR EACH ROW' . $fail);
$check($post($stopFlag) === $error(403, $badMessage) && $audits() === [$badAudit] && $row($uid) === null,
    'M5 throwing write falls back exactly once');
$p->exec('DROP TRIGGER s6_fail_write');
$reset();
// Pruning runs after the new row and its audit. A late failure must roll back both before fallback.
$old->execute([$uuid(1003), $stale, $stale]);
$p->exec('CREATE TRIGGER s6_fail_prune BEFORE DELETE ON enroll_refusals FOR EACH ROW' . $fail);
$check($post(['enrollment_key' => $expired] + $stopFlag) === $error(403, $expiredMessage)
    && $row($uid) === null && $row($uuid(1003)) !== null && $audits() === [$expiredAudit], 'M5 throwing prune rolls back row and audit');
$p->exec('DROP TRIGGER s6_fail_prune');
$reset();
$check($post($legacy) === $error(403, $badMessage), 'M5 establish a refusal row');
$p->prepare('UPDATE enroll_refusals SET first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY, refusal_count=19 WHERE agent_uid=?')->execute([$parkUid]);
$prior = $row($parkUid);
$p->exec("CREATE TRIGGER s6_fail_park BEFORE INSERT ON audit_log FOR EACH ROW
    BEGIN IF NEW.detail LIKE 'rejected parked %' THEN" . $fail . "; END IF; END");
$check($post($legacy) === $error(403, $badMessage) && $row($parkUid) === $prior && $audits() === [$badAudit, $badAudit],
    'M5 failed park audit returns 403 and rolls back every park counter');
$p->exec('DROP TRIGGER s6_fail_park');
$p->exec('CREATE TRIGGER s6_fail_clear BEFORE DELETE ON enroll_refusals FOR EACH ROW' . $fail);
$validToken($post($legacy + ['enrollment_key' => $good]), $parkUid);
$check($row($parkUid) === $prior, 'M5 a throwing clear cannot lose an accepted enrollment');
$p->exec('DROP TRIGGER s6_fail_clear');

// M6: migrated storage, same UID, and both forms of proven rotation. The older rt_hello test
// also runs unchanged against its original pre-migration fixture.
$reset();
$rotationUid = $uuid(1010);
$rotationBody = ['agent_uid' => $rotationUid, 'agent_version' => '1.27.0'];
$token = $validToken($post($rotationBody + ['enrollment_key' => $good]), $rotationUid);
$check($post($rotationBody) === $error(403, $badMessage), 'M6 ordinary refusal seeds the same UID');
$prior = $row($rotationUid);
$before = $audits();
for ($i = 0; $i < 6; ++$i) $check($post($rotationBody + $stopFlag, $token) === $error(403, $badMessage), 'M6 proven rotation refusal');
$check($post($rotationBody + $stopFlag, $token) === $limit, 'M6 seventh rotation is throttled on the computer');
$rotationRows = $p->query("SELECT a.tenant_id, a.agent_id, a.detail FROM audit_log a WHERE a.action='token_rotation_refused' ORDER BY a.id")->fetchAll();
$q = $p->prepare('SELECT id FROM agents WHERE agent_uid=?'); $q->execute([$rotationUid]);
$agentId = (int)$q->fetchColumn();
$check(count($rotationRows) === 6 && $agentId > 0, 'M6 six rotation audit rows');
foreach ($rotationRows as $audit) {
    $check((int)$audit['agent_id'] === $agentId && (int)$audit['tenant_id'] === 1 && $audit['detail'] === 'reason=bad_key', 'M6 original rotation audit identity and text');
}
$renewed = $validToken($post($rotationBody + ['enrollment_key' => $good] + $stopFlag, $token), $rotationUid);
$check($renewed !== $token && $row($rotationUid) === $prior && $audits() === $before,
    'M6 refused and successful proven rotations never modify the ordinary refusal row or address audit');

// T14. Prove the first lookup saw a valid key before changing it under the tenant lock. A generic
// locked recheck must remain generic for both stop-aware and park-eligible callers.
foreach (['bad_key', 'expired_key'] as $reason) {
    foreach ([true, false] as $stop) {
        $reset();
        $raceUid = $uuid(1011);
        $check($post(['agent_uid' => $raceUid]) === $error(403, $badMessage), 'M2 race fixture row');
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
            $waiting = $waitForQuery('/^SELECT status FROM tenants WHERE id = .+ FOR UPDATE$/i');
            if ($waiting) {
                $change = $reason === 'bad_key' ? 'is_active=0' : "expires_at='2000-01-01'";
                $p->prepare("UPDATE enrollment_keys SET $change WHERE key_value=?")->execute([$raceKey]);
                $p->commit();
            } else {
                $p->rollBack();
            }
            [$head, $wire] = array_pad(explode("\r\n\r\n", stream_get_contents($socket), 2), 2, '');
            $reply = $parseReply(explode("\r\n", $head), $wire);
            $check($waiting, 'M2 endpoint reached the tenant lock with its valid candidate key');
            $check($reply === $error(403, 'Enrollment key not accepted') && $row($raceUid)['reason'] === $reason,
                'M2 raced key keeps its generic refusal and records the internal reason');
        } finally {
            if ($p->inTransaction()) $p->rollBack();
            if (is_resource($socket)) fclose($socket);
        }
    }
}
