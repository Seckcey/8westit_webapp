<?php
/** M1–M6. Real HTTP responses, committed rows and rolled-back failures on disposable MySQL 8.0. */
declare(strict_types=1);
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__ . '/customer_portal_mysql_test.php';
require_once $root . '/lib/bootstrap.php';
require_once $root . '/lib/enroll_refusals.php';
require_once $root . '/lib/audit_trail.php';
require_once $root . '/lib/installer_funnel.php';

$migration = mp_test_migration('2026-12-02_enroll_refusals.sql');
cp_check(preg_match('/^-- (DROP TABLE IF EXISTS enroll_refusals;)\r?$/m', file_get_contents($migration), $down) === 1,
    'M1 manual down SQL exists');
$downSql = $down[1];
$exists = static fn(): int => (int)$p->query("SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='enroll_refusals'")->fetchColumn();

// Import the shipped base into an empty database. Compare its fresh-install DDL with down/up/replay.
$fresh = $schema . '_ddl';
$p->exec("CREATE DATABASE `$fresh` CHARACTER SET utf8mb4");
try {
    $p->exec("USE `$fresh`");
    mp_test_execute_sql_file($p, __DIR__ . '/../db/schema.sql');
    $show = static fn(): string => $p->query('SHOW CREATE TABLE enroll_refusals')->fetch(PDO::FETCH_NUM)[1];
    $baseDdl = $show();
    $before = $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $p->exec($downSql);
    cp_check($exists() === 0 && count($p->query('SHOW TABLES')->fetchAll()) === count($before) - 1, 'M1 down drops only refusals');
    mp_test_execute_sql_file($p, $migration);
    mp_test_execute_sql_file($p, $migration);
    cp_check($show() === $baseDdl && $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) === $before, 'M1 identical fresh and upgraded schemas');
    $indexes = $p->query("SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND table_name='enroll_refusals' GROUP BY index_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    ksort($indexes);
    cp_check($indexes === ['PRIMARY' => 'agent_uid', 'idx_enroll_refusals_ip_burst' => 'last_ip,burst_started_at',
        'idx_enroll_refusals_seen' => 'last_seen_at'], 'M1 unique identity and both indexes in order');
    $columns = $p->query("SELECT column_name, CONCAT(data_type, COALESCE(CONCAT('(',character_maximum_length,')'),''),
        IF(column_type LIKE '%unsigned',' unsigned',''), IF(is_nullable='YES',' null',''))
        FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='enroll_refusals'
        ORDER BY ordinal_position")->fetchAll(PDO::FETCH_KEY_PAIR);
    cp_check($columns === ['agent_uid'=>'char(36)', 'reason'=>'varchar(40)', 'hostname'=>'varchar(128)', 'os_name'=>'varchar(128)',
        'agent_version'=>'varchar(32)', 'last_ip'=>'varchar(45)', 'first_seen_at'=>'datetime', 'last_seen_at'=>'datetime',
        'refusal_count'=>'int unsigned', 'last_audited_at'=>'datetime null', 'burst_started_at'=>'datetime null', 'burst_count'=>'int unsigned',
        'parked_at'=>'datetime null', 'park_window_started_at'=>'datetime null', 'park_window_count'=>'int unsigned', 'park_disabled'=>'tinyint unsigned']
        && !str_contains($baseDdl, 'FOREIGN KEY'), 'M1 exact column types, lengths, nullability and no foreign key');
    cp_check((int)$p->query("SELECT COUNT(*) FROM information_schema.columns c JOIN information_schema.keywords k
        ON k.word=UPPER(c.column_name) WHERE c.table_schema=DATABASE() AND c.table_name='enroll_refusals' AND k.reserved=1")->fetchColumn() === 0,
        'M1 no reserved column name on this MySQL version');
    $insert = $p->prepare("INSERT INTO enroll_refusals(agent_uid,reason,hostname,os_name,agent_version,last_ip,first_seen_at,last_seen_at,refusal_count)
        VALUES(?,'bad_key','','','','',UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)");
    $example = 'aaaaaaaa-0000-4000-8000-000000000001';
    $insert->execute([$example]);
    foreach ([[strtoupper($example), 3819], [$example, 1062]] as [$invalid, $expectedError]) {
        $actualError = 0;
        try { $insert->execute([$invalid]); } catch (PDOException $e) { $actualError = (int)$e->errorInfo[1]; }
        cp_check($actualError === $expectedError, 'M1 database enforces lowercase and uniqueness');
    }
} finally {
    $p->exec("USE `$schema`");
    $p->exec("DROP DATABASE `$fresh`");
}

mp_test_execute_sql_file($p, $migration);
$p->exec("SET time_zone = '+00:00'");
$bad = bin2hex(random_bytes(32));
$newKey = static function (?int $client, string $label = '', ?string $expiry = null, int $active = 1) use ($p): string {
    $value = bin2hex(random_bytes(32));
    $p->prepare('INSERT INTO enrollment_keys(client_id,label,key_value,expires_at,is_active) VALUES(?,?,?,?,?)')
        ->execute([$client, $label, $value, $expiry, $active]);
    return $value;
};
$good = $newKey(10);
$expired = $newKey(10, '', '2000-01-01');
$turnedOff = $newKey(10, '', null, 0);
$uid = 'aaaaaaaa-bbbb-4444-8888-abcdef123456';
$body = ['enrollment_key' => $bad, 'agent_uid' => $uid, 'hostname' => 'Synthetic computer',
    'os_name' => 'Microsoft Windows 11', 'agent_version' => '1.24.0'];
$row = static function (string $id) use ($p): ?array {
    $q = $p->prepare('SELECT * FROM enroll_refusals WHERE agent_uid=?');
    $q->execute([strtolower($id)]);
    return $q->fetch() ?: null;
};
$audits = static fn() => $p->query("SELECT detail FROM audit_log WHERE action='enroll' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$reset = static function () use ($p): void {
    $p->exec('DELETE FROM audit_log');
    $p->exec('DELETE FROM enroll_refusals');
};
$agents = static fn() => $p->query('SELECT * FROM agents ORDER BY id')->fetchAll();
$waitForQuery = static function (string $pattern) use ($p, $schema): bool {
    for ($deadline = microtime(true) + 8; microtime(true) < $deadline; usleep(10000)) {
        foreach ($p->query('SHOW FULL PROCESSLIST')->fetchAll() as $process) {
            $process = array_change_key_case($process, CASE_LOWER);
            if ($process['db'] === $schema && preg_match($pattern, (string)$process['info'])) return true;
        }
    }
    return false;
};
$listener = stream_socket_server('tcp://127.0.0.1:0');
if (!$listener) throw new RuntimeException('Loopback listener unavailable');
$address = stream_socket_get_name($listener, false);
fclose($listener);
// This is the cli-server SAPI. Its requests must immediately see rewrites to the fixture config.
$server = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, '-t', $root . '/public'],
    [0 => ['pipe','r'], 1 => ['file',$root . '/http.log','a'], 2 => ['file',$root . '/http.log','a']], $pipes);
if (!is_resource($server)) throw new RuntimeException('Could not start enrollment fixture');
fclose($pipes[0]);
$lastReply = null;
$check = static function (bool $ok, string $name) use (&$lastReply): void {
    if (!$ok && $lastReply !== null) {
        [$status, $wire, $retry] = $lastReply;
        // Keep the actual wire body and Retry-After values in failure output, redacting credentials.
        $wire = preg_replace('/("(?:token|relay_key)"\s*:\s*")[^"]+/', '$1[redacted]', $wire);
        $wire = preg_replace('/[0-9a-f]{64}/i', '[redacted]', $wire);
        $name .= ' HTTP ' . json_encode([$status, $wire, $retry], JSON_INVALID_UTF8_SUBSTITUTE);
    }
    cp_check($ok, $name);
};
$parseReply = static function (array $headers, string $wire) use (&$lastReply, $check): array {
    $hasStatus = preg_match('~^HTTP/\S+ (\d+)~', $headers[0] ?? '', $m);
    $retry = [];
    foreach ($headers as $header) {
        if (stripos($header, 'Retry-After:') === 0) $retry[] = trim(substr($header, strlen('Retry-After:')));
    }
    $lastReply = [(int)($m[1] ?? 0), $wire, $retry];
    if (!$hasStatus) $check(false, 'Missing HTTP status');
    return $lastReply;
};
$post = static function (array $changes = [], ?string $bearer = null, string $sourceIp = '127.0.0.1') use ($address, $body, $parseReply): array {
    $headers = ['Content-Type: application/json'];
    if ($bearer !== null) $headers[] = 'Authorization: Bearer ' . $bearer;
    $context = stream_context_create(['socket' => ['bindto' => $sourceIp . ':0'], 'http' => ['method' => 'POST', 'header' => $headers, 'timeout' => 8,
        'ignore_errors' => true, 'follow_location' => 0, 'content' => json_encode(array_replace($body, $changes), JSON_THROW_ON_ERROR)]]);
    $wire = file_get_contents('http://' . $address . '/api/enroll.php', false, $context);
    if ($wire === false) throw new RuntimeException('No HTTP answer');
    return $parseReply($http_response_header, $wire);
};
$error = static fn(int $status, string $message): array => [$status, json_encode(['ok' => false, 'error' => $message]),
    $status === 410 ? ['259200'] : []];
$badMessage = 'Enrollment key not recognized';
$expiredMessage = 'Enrollment key has expired';
$badAudit = 'rejected bad key host=Synthetic computer';
$expiredAudit = 'rejected expired key host=Synthetic computer';
$parkAudit = 'rejected parked host=Synthetic computer';
$park = [200, '{"ok":true,"token":"","heartbeat_secs":259200}', []];
$limit = $error(429, 'Too many attempts');
$stopFlag = ['enroll_stop' => true];
$validToken = static function (array $reply, string $id) use ($p, $check): string {
    $json = json_decode($reply[1], true);
    $check($reply[0] === 200 && $reply[2] === [] && ($json['ok'] ?? false) === true && is_string($json['token'] ?? null)
        && preg_match('/^[a-f0-9]{64}$/D', $json['token']) === 1, 'valid enrollment returns a real credential');
    $q = $p->prepare('SELECT auth_token_hash FROM agents WHERE agent_uid=?');
    $q->execute([$id]);
    $check($q->fetchColumn() === hash('sha256', $json['token']), 'credential matches the committed agent');
    return $json['token'];
};
try {
    for ($attempt = 0; $attempt < 150; ++$attempt) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
        if ($socket) { fclose($socket); break; }
        usleep(20000);
    }
    cp_check($attempt < 150, 'HTTP server ready');

    // M2 / T14: compare actual HTTP status, literal wire body and all Retry-After headers.
    foreach ([[$bad, $badMessage], [$turnedOff, $badMessage], [$expired, $expiredMessage]] as [$key, $message]) {
        $check($post(['enrollment_key' => $key]) === $error(403, $message), 'M2 ordinary key refusal');
        $check($post(['enrollment_key' => $key, 'enroll_stop' => 1]) === $error(410, $message), 'M2 stop-aware key refusal');
    }
    $p->prepare("INSERT INTO clients VALUES(13,1,?,'',NULL)")->execute([MP_HOUSE_RECLAIM_CLIENT_NAME]);
    $p->exec("UPDATE tenants SET status='suspended' WHERE id=2");
    $otherUid = $uuid(412);
    $p->prepare("INSERT INTO agents(tenant_id,client_id,agent_uid,hostname) VALUES(2,20,?,'Synthetic other tenant'),(1,11,?,'Synthetic other client')")
        ->execute([$otherUid, $uuid(413)]);
    $reset();
    $candidateKeys = ['key_without_client' => $newKey(null), 'tenant_unresolved' => $newKey(9999),
        'tenant_not_active' => $newKey(20)];
    $gateDetail = static function (string $reason, string $key) use ($p): string {
        $id = $p->prepare('SELECT id FROM enrollment_keys WHERE key_value=?');
        $id->execute([$key]);
        return 'rejected ' . $reason . ' key#' . (int)$id->fetchColumn() . ' host=Synthetic computer';
    };
    foreach ([
        ['key_without_client', $candidateKeys['key_without_client'], $uid], ['tenant_unresolved', $candidateKeys['tenant_unresolved'], $uid],
        ['tenant_not_active', $candidateKeys['tenant_not_active'], $uid], ['reserved_client', $newKey(13), $uid],
        ['customer_enrollment_authority', $newKey(10, 'Customer portal Synthetic'), $uid],
        ['tenant_mismatch', $good, $otherUid], ['customer_mismatch', $good, $uuid(413)],
    ] as [$reason, $key, $device]) {
        $reply = $post(['enrollment_key' => $key, 'agent_uid' => $device] + $stopFlag);
        $details = $audits();
        $expected = isset($candidateKeys[$reason]) ? $gateDetail($reason, $key) : 'rejected ' . $reason . ' host=Synthetic computer';
        $refusal = $row($device);
        $check($reply === $error(403, 'Enrollment key not accepted')
            && ($refusal['reason'] ?? null) === $reason && end($details) === $expected, 'M2 gate ' . $reason);
        $check(!str_contains(json_encode($refusal), 'key#') && !array_key_exists('key_id', $refusal)
            && !str_contains(json_encode([$refusal, $details]), $key), 'M3 gate keeps the key number out of refusal storage and the key value out of both stores');
    }
    $p->exec('CREATE TRIGGER s6_force_state_change BEFORE UPDATE ON enrollment_keys FOR EACH ROW SET NEW.use_count=OLD.use_count');
    $check($post(['enrollment_key' => $good] + $stopFlag) === $error(403, 'Enrollment key not accepted')
        && $row($uid)['reason'] === 'state_changed', 'M2 locked authority changed');
    $p->exec('DROP TRIGGER s6_force_state_change');

    // M3 / T13: audit plus unlogged deltas must trip on request eleven for either UID distribution.
    foreach ([false, true] as $distinct) {
        $reset();
        for ($i = 0; $i < 10; ++$i) {
            $device = $distinct ? $uuid(500 + $i) : ($i % 2 ? strtoupper($uid) : $uid);
            $check($post(['agent_uid' => $device]) === $error(403, $badMessage), "M3 refusal " . ($i + 1));
        }
        $check($post(['agent_uid' => $uuid(599)]) === $limit && $row($uuid(599)) === null, 'M3 eleventh refused before allocating a new UID');
        $expectedRows = $distinct ? 10 : 1;
        $check((int)$p->query('SELECT COUNT(*) FROM enroll_refusals')->fetchColumn() === $expectedRows
            && (int)$p->query('SELECT SUM(burst_count) FROM enroll_refusals')->fetchColumn() === 10 - $expectedRows
            && $audits() === array_merge(array_fill(0, $expectedRows, $badAudit), ['rejected throttled host=Synthetic computer']),
            'M3 counts each attempt exactly once');
        if ($distinct) {
            $check($post(['agent_uid' => $uuid(598)], null, '127.0.0.2') === $error(403, $badMessage),
                'M3 ten audited UIDs from one address leave a second address free');
        }
        $chosen = $distinct ? $uuid(500) : $uid;
        $p->prepare('UPDATE enroll_refusals SET park_disabled=1, refusal_count=99, first_seen_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_uid=?')->execute([$chosen]);
        $validToken($post(['agent_uid' => $chosen, 'enrollment_key' => $good] + $stopFlag), $chosen);
        $check($row($chosen) === null, 'M2 accepted key clears even a disabled row at the address limit');
    }
    $reset();
    $post();
    $p->prepare("UPDATE enroll_refusals SET last_ip='192.0.2.5', burst_count=10, burst_started_at=UTC_TIMESTAMP() WHERE agent_uid=?")->execute([$uid]);
    $check($post(['agent_uid' => $uuid(600)]) === $error(403, $badMessage), 'M3 another address cannot throttle this one');
    $p->prepare("UPDATE enroll_refusals SET last_ip='127.0.0.1', burst_started_at=UTC_TIMESTAMP()-INTERVAL 600 SECOND WHERE agent_uid=?")->execute([$uid]);
    $check($post(['agent_uid' => $uuid(601)]) === $error(403, $badMessage), 'M3 closed 600-second burst is excluded');
    $p->prepare('UPDATE enroll_refusals SET burst_started_at=UTC_TIMESTAMP() WHERE agent_uid=?')->execute([$uid]);
    $check($post(['agent_uid' => $uuid(602)]) === $limit, 'M3 same-address live burst does throttle');

    // Drive the actual transactional writer at exact instants without sleeping or altering server time.
    $reset();
    $start = time() - 2 * 86400;
    $req = ['agent_uid' => $uid, 'reason' => 'bad_key', 'hostname' => 'Synthetic computer', 'last_ip' => '192.0.2.19',
        'os_name' => 'macOS', 'agent_version' => 'test', 'public_key_refusal' => true, 'enroll_stop' => false];
    $record = static function (int $offset, string $reason = 'bad_key') use ($p, $start, $req, $badAudit, $expiredAudit): int {
        return mp_enroll_record_refusal($p, $start + $offset, array_replace($req, ['reason' => $reason]),
            $reason === 'bad_key' ? $badAudit : $expiredAudit, true, 10, static fn(): int => 0);
    };
    $record(0); $record(5); $record(86400);
    $check($audits() === [$badAudit] && (int)$row($uid)['refusal_count'] === 3, 'M3 exact 24-hour boundary');
    $record(86401); $record(86402, 'expired_key');
    $check($audits() === [$badAudit, $badAudit, $expiredAudit] && (int)$row($uid)['refusal_count'] === 5,
        'M3 old audit and changed reason each write one row');

    $reset();
    $secretEcho = bin2hex(random_bytes(24));
    $post(['hostname' => 'Synthetic ' . strtoupper($bad), 'os_name' => 'Windows ' . $secretEcho,
        'agent_version' => $secretEcho], $secretEcho);
    $saved = $row($uid);
    $check($saved['hostname'] === 'Synthetic [redacted]' && $saved['os_name'] === 'Windows [redacted]'
        && $saved['agent_version'] === '[redacted]' && $audits() === ['rejected bad key host=Synthetic [redacted]'],
        'M3 even credentials echoed inside metadata are redacted before truncation');
    $check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id IS NOT NULL OR user_id IS NOT NULL OR agent_id IS NOT NULL")->fetchColumn() === 0,
        'M3 ordinary refusals use only platform audit rows');

    // Exactly 100 strictly stale rows per insert; updating an existing UID must not prune.
    $old = $p->prepare("INSERT INTO enroll_refusals(agent_uid,reason,hostname,os_name,agent_version,last_ip,first_seen_at,last_seen_at,refusal_count)
        VALUES(?,'bad_key','','','','192.0.2.1',?,?,1)");
    $stale = gmdate('Y-m-d H:i:s', $start - 91 * 86400);
    for ($i = 0; $i < 101; ++$i) $old->execute([$uuid(700 + $i), $stale, $stale]);
    $edge = gmdate('Y-m-d H:i:s', $start - 90 * 86400);
    $old->execute([$uuid(899), $edge, $edge]);
    $countOld = static fn(): int => (int)$p->query("SELECT COUNT(*) FROM enroll_refusals WHERE last_ip='192.0.2.1'")->fetchColumn();
    $record(0);
    $check($countOld() === 102, 'M3 update never prunes');
    $insertAt = static function (int $n) use ($p, $start, $req, $uuid, $badAudit): void {
        mp_enroll_record_refusal($p, $start, array_replace($req, ['agent_uid' => $uuid($n)]), $badAudit, true, 10, static fn(): int => 0);
    };
    $insertAt(900);
    $check($countOld() === 2 && $row($uuid(899)) !== null, 'M3 prune cap and strict 90-day cutoff');
    $insertAt(901);
    $check($countOld() === 1 && $row($uuid(899)) !== null, 'M3 next insert drains remaining stale row');

    // Use the production writer with two slots. Its caller sends the usual error body for 403/429.
    $reset();
    $capped = static function (int $device, string $ip) use ($p, $req, $uuid, $badAudit): int {
        $recent = $p->prepare("SELECT COUNT(*) FROM audit_log WHERE action='enroll' AND detail LIKE 'rejected%'
            AND ip=? AND created_at > UTC_TIMESTAMP()-INTERVAL 600 SECOND");
        $countAudited = static function () use ($recent, $ip): int {
            $recent->execute([$ip]);
            return (int)$recent->fetchColumn();
        };
        $request = array_replace($req, ['agent_uid' => $uuid($device), 'last_ip' => $ip, 'enroll_stop' => true]);
        return mp_enroll_record_refusal($p, time(), $request, $badAudit, true, 10, $countAudited, 2);
    };
    $tracked = static fn(): int => (int)$p->query('SELECT COUNT(*) FROM enroll_refusals')->fetchColumn();
    $ip = '192.0.2.41';
    cp_check($capped(910, $ip) === 410 && $capped(911, $ip) === 410 && $tracked() === 2, 'M3 fill both refusal slots');
    // The preliminary count can be nine and the transaction can see ten, even at capacity.
    $arrival = array_replace($req, ['agent_uid' => $uuid(912), 'last_ip' => $ip]);
    $countAtAdmission = static fn(): int => $p->inTransaction() ? 10 : 9;
    cp_check(mp_enroll_record_refusal($p, time(), $arrival, $badAudit, true, 10, $countAtAdmission, 2) === 429
        && $row($uuid(912)) === null && $audits() === [$badAudit, $badAudit], 'M3 the count inside the transaction decides admission');
    for ($i = 0; $i < 8; ++$i) cp_check($capped(910, $ip) === 410, 'M3 tracked UID retains stop and counters at capacity');
    cp_check((int)$row($uuid(910))['burst_count'] === 8 && count($audits()) === 2, 'M3 full combined window with only two audits');
    for ($i = 0; $i < 8; ++$i) cp_check($capped(912, $ip) === 403, 'M3 untracked stop-aware caller gets legacy 403 at capacity');
    cp_check($audits() === array_fill(0, 10, $badAudit) && $capped(912, $ip) === 429 && $tracked() === 2 && $row($uuid(912)) === null,
        'M3 untracked UID uses only audited refusals at capacity');
    $p->prepare('UPDATE enroll_refusals SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE agent_uid=?')->execute([$uuid(911)]);
    $freshIp = '192.0.2.42';
    cp_check($capped(912, $freshIp) === 403 && $tracked() === 1 && $row($uuid(911)) === null && $row($uuid(912)) === null,
        'M3 an arrival at a full table gets the legacy refusal and its prune frees a stale slot');
    cp_check($capped(912, $freshIp) === 410 && $tracked() === 2 && $row($uuid(912)) !== null,
        'M3 the next first sighting can take the freed slot');

    // Hold admission on one connection. The second must observe the last slot filled after it started.
    $reset();
    cp_check($capped(913, $ip) === 410, 'M3 one slot remains before simultaneous first sightings');
    $held = mp_enroll_lock_new_refusal($p, $uuid(914));
    cp_check($held !== null, 'M3 first writer holds the insert lock');
    $child = null;
    try {
        $childCode = <<<'PHP'
require $argv[1] . '/lib/bootstrap.php';
require $argv[1] . '/lib/enroll_refusals.php';
$request = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
echo mp_enroll_record_refusal(db(), time(), $request, 'rejected bad key host=Synthetic computer', true, 10, static fn(): int => 0, 2);
PHP;
        $waitingRequest = array_replace($req, ['agent_uid' => $uuid(915), 'last_ip' => $freshIp, 'enroll_stop' => true]);
        $child = proc_open([PHP_BINARY, '-r', $childCode, $root, json_encode($waitingRequest, JSON_THROW_ON_ERROR)],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $childPipes);
        if (!is_resource($child)) throw new RuntimeException('Could not start the second capacity writer');
        fclose($childPipes[0]);
        cp_check($waitForQuery('/^SELECT GET_LOCK\(/i') && $capped(914, $ip) === 410,
            'M3 first writer commits the last slot while the second waits');
    } finally {
        $p->prepare('SELECT RELEASE_LOCK(?)')->execute([$held]);
        if (is_resource($child)) {
            $answer = stream_get_contents($childPipes[1]); fclose($childPipes[1]);
            $childError = stream_get_contents($childPipes[2]); fclose($childPipes[2]);
            $exit = proc_close($child);
        }
    }
    cp_check($exit === 0 && $childError === '' && $answer === '403' && $tracked() === 2 && $row($uuid(915)) === null
        && $audits() === [$badAudit, $badAudit, $badAudit], 'M3 waiting writer gets an audited 403 at capacity, actual status ' . $answer);

    $reset();
    for ($i = 0; $i < 10; ++$i) mp_audit_write($p, null, null, null, 'enroll', $badAudit, '127.0.0.1');
    $held = mp_enroll_lock_new_refusal($p, $uid);
    cp_check($held !== null, 'M3 fixture connection holds the first-sighting lock during both HTTP requests');
    try {
        $startNs = hrtime(true);
        $reply = $post($stopFlag);
        $elapsed = (hrtime(true) - $startNs) / 1e9;
        $check($reply === $limit && $elapsed < 2 && $row($uid) === null,
            sprintf('M3 ten audited refusals return 429 before the insert-lock timeout (%.3fs)', $elapsed));

        $startNs = hrtime(true);
        $reply = $post($stopFlag, null, '127.0.0.2');
        $elapsed = (hrtime(true) - $startNs) / 1e9;
        $check($reply === $error(403, $badMessage) && $elapsed >= 1.9 && $row($uid) === null
            && $audits() === array_merge(array_fill(0, 10, $badAudit), ['rejected throttled host=Synthetic computer', $badAudit]),
            sprintf('M3 under-limit first sighting waits two seconds and gets the legacy audited 403 (%.3fs)', $elapsed));
    } finally {
        $p->prepare('SELECT RELEASE_LOCK(?)')->execute([$held]);
    }

    // Remaining HTTP cases run against the same isolated schema and deployed endpoint copy.
    require __DIR__ . '/enroll_refusals_http_cases.php';
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "PASS enrollment refusals M1–M6 ($checks checks)\n";
