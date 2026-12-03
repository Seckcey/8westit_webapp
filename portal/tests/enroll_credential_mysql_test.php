<?php
/** Disposable two-tenant fixture. The inherited harness owns its private schema and portal copy. */
declare(strict_types=1);
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__ . '/customer_portal_mysql_test.php';
require_once $root . '/lib/bootstrap.php';
require_once $root . '/lib/enroll_credential.php';
mp_test_execute_sql_file($p, mp_test_migration('2026-12-02_enroll_refusals.sql'));
$migration = mp_test_migration('2026-12-03_agent_enroll_credential.sql');
mp_test_execute_sql_file($p, $migration);
$p->exec("SET time_zone='+00:00'");
$p->exec("ALTER TABLE agents ADD last_user VARCHAR(128) DEFAULT '', ADD public_ip VARCHAR(45) DEFAULT '',
    ADD local_ip VARCHAR(45) DEFAULT '', ADD rustdesk_id VARCHAR(32) DEFAULT '', ADD rustdesk_pass VARCHAR(128) DEFAULT '',
    ADD rustdesk_version VARCHAR(32) DEFAULT '', ADD isolated TINYINT NULL, ADD modules_json TEXT NULL");
$p->exec('CREATE TABLE jobs(id INT PRIMARY KEY, agent_id INT NOT NULL, job_type VARCHAR(32), status VARCHAR(20)) ENGINE=InnoDB');
foreach (['enroll_exchange', 'heartbeat'] as $route) copy(__DIR__ . '/../public/api/' . $route . '.php', $root . '/public/api/' . $route . '.php');
mkdir($root . '/cron');
copy(__DIR__ . '/../cron/enroll_credential_report.php', $root . '/cron/enroll_credential_report.php');
// Read the endpoint's actual status on a separate descriptor. Its stdout stays byte-for-byte intact.
file_put_contents($root . '/status.php', <<<'PHP'
<?php
register_shutdown_function(static function (): void { file_put_contents('php://fd/3', (string)http_response_code()); });
PHP);

function ec_start(array $command, string $input = ''): array
{
    $child = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        3 => ['pipe', 'w'], 4 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) throw new RuntimeException('Cannot start the fixture process');
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    return [$child, $pipes];
}

function ec_finish(array $started): array
{
    [$child, $pipes] = $started;
    $body = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $status = stream_get_contents($pipes[3]);
    foreach ([1, 2, 3, 4] as $fd) fclose($pipes[$fd]);
    if (proc_close($child) !== 0 || preg_match('/(?:Warning|Fatal error|Parse error|Deprecated):/i', $errors)) {
        throw new RuntimeException('The credential fixture process failed');
    }
    return [(int)$status, $body];
}

$one = static function (string $sql, ...$params) use ($p): ?array {
    $q = $p->prepare($sql);
    $q->execute($params);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
};
$agent = static fn(string $uid): ?array => $one('SELECT * FROM agents WHERE agent_uid=?', $uid);
$funnelCount = static fn(): int => (int)$one("SELECT COUNT(*) AS n FROM audit_log WHERE action='installer_enrollment_check'")['n'];
$auditCount = static fn(): int => (int)$one("SELECT COUNT(*) AS n FROM audit_log WHERE action='enroll_credential_offered'")['n'];
$deviceAudits = static fn(int $id): int => (int)$one("SELECT COUNT(*) AS n FROM audit_log WHERE agent_id=? AND action='enroll_credential_offered'", $id)['n'];
$recordedAt = static function (int $id, ?string $at) use ($p): void {
    $p->prepare('UPDATE agents SET enroll_cred_at=? WHERE id=?')->execute([$at, $id]);
};
$saveConfig = static function () use ($root, &$config): void {
    if (!file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';')) {
        throw new RuntimeException('Cannot write disposable portal configuration');
    }
};
$newKey = static function (?int $clientId) use ($p): array {
    $value = bin2hex(random_bytes(32));
    $p->prepare('INSERT INTO enrollment_keys(client_id,key_value) VALUES(?,?)')->execute([$clientId, $value]);
    return [(int)$p->lastInsertId(), $value];
};
$startPage = static function (string $route, array $body, ?string $bearer = null, bool $race = false) use ($root): array {
    $env = base64_encode(json_encode(['method' => 'POST', 'auth' => $bearer], JSON_THROW_ON_ERROR));
    $prepend = $race ? '/race_status.php' : '/status.php';
    return ec_start([PHP_BINARY, '-d', 'auto_prepend_file=' . $root . $prepend, __DIR__ . '/run_page.php',
        $root . '/public/api/' . $route . '.php', $env], json_encode($body, JSON_THROW_ON_ERROR));
};
$page = static fn(string $route, array $body, ?string $bearer = null): array => ec_finish($startPage($route, $body, $bearer));
$admit = static function (string $route, array $fields, ?string $bearer = null) use ($page, $agent): array {
    [$status, $wire] = $page($route, $fields + ['hostname' => 'S5b fixture', 'os_name' => 'Microsoft Windows 11',
        'os_version' => '10', 'agent_version' => '1.29.0'], $bearer);
    $answer = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
    $token = $answer['token'] ?? null;
    $row = $agent(trim($fields['agent_uid']));
    cp_check($status === 200 && ($answer['ok'] ?? null) === true && is_string($token)
        && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 && $row && hash('sha256', $token) === $row['auth_token_hash'],
        'S5b row 8 real enrollment returned the committed bearer');
    return [$token, $wire];
};
$beat = static function (string $bearer, array $body) use ($page): array {
    [$status, $wire] = $page('heartbeat', $body + ['agent_version' => '1.29.0'], $bearer);
    cp_check($status === 200 && (json_decode($wire, true, 32, JSON_THROW_ON_ERROR)['ok'] ?? false) === true,
        'S5b row 7 accepted heartbeat');
    return [$status, $wire];
};
$runReport = static fn(): string => ec_finish(ec_start([PHP_BINARY, $root . '/cron/enroll_credential_report.php']))[1];
$oldSecret = $config['app_secret'];
require __DIR__ . '/enroll_credential_http_cases.php';

// S5b row 8. Both credential forms, reattachment, rotation and a late post-commit writer.
[$id, $key] = $newKey(10);
$oldCode = mp_et_make($oldSecret, $id);
$oldFp = mp_ec_fingerprint($oldCode);
$uid = $uuid(6100);
[$keyBearer] = $admit('enroll', ['agent_uid' => $uid, 'enrollment_key' => strtoupper($key)]);
$checkRecord = static function (string $uid, int $id, string $kind, string $fp, ?string $boundHash = null) use ($agent): array {
    $row = $agent($uid);
    cp_check((int)$row['enroll_key_id'] === $id && $row['enroll_cred_kind'] === $kind && $row['enroll_cred_fp'] === $fp
        && $row['enroll_cred_auth_hash'] === ($boundHash ?? $row['auth_token_hash'])
        && $row['enroll_cred_at'] !== null && $row['enroll_cred_offered_at'] === null, 'S5b row 8 exact post-commit record');
    return $row;
};
$checkRecord($uid, $id, 'key', mp_ec_fingerprint($key));
[$bearer] = $admit('enroll_exchange', ['agent_uid' => $uid, 'enroll_token' => strtoupper($oldCode)]);
$row = $checkRecord($uid, $id, 'token', $oldFp);
$agentId = (int)$row['id'];
mp_ec_record($p, 1, $agentId, hash('sha256', $keyBearer), $id, 'key', mp_ec_fingerprint($key));
mp_ec_record($p, 2, $agentId, hash('sha256', $bearer), $id, 'key', mp_ec_fingerprint($key));
$checkRecord($uid, $id, 'token', $oldFp);
$base = $beat($bearer, []);
cp_check($beat($bearer, ['enroll_refresh' => $oldFp]) === $base, 'S5b row 8 current proof needs no offer');

// Fail only the optional record write, leaving the real enrollment transaction and receipt alone.
$lagUid = $uuid(6101);
[$lagKeyBearer] = $admit('enroll', ['agent_uid' => $lagUid, 'enrollment_key' => $key]);
$lagKeyHash = hash('sha256', $lagKeyBearer);
$p->exec("CREATE TRIGGER fixture_record_lag BEFORE UPDATE ON agents FOR EACH ROW BEGIN
    IF NOT (NEW.enroll_cred_fp <=> OLD.enroll_cred_fp) OR NOT (NEW.enroll_cred_auth_hash <=> OLD.enroll_cred_auth_hash) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture record unavailable'; END IF; END");
try {
    [$lagBearer, $lagReply] = $admit('enroll_exchange', ['agent_uid' => $lagUid, 'enroll_token' => $oldCode], $lagKeyBearer);
    $checkRecord($lagUid, $id, 'key', mp_ec_fingerprint($key), $lagKeyHash);
    $withoutLag = $beat($lagBearer, []);
    $expectedLag = json_decode($withoutLag[1], true, 32, JSON_THROW_ON_ERROR);
    $expectedLag['rotate_token'] = true;
    [$lagStatus, $lagWire] = $beat($lagBearer, ['enroll_refresh' => $oldFp]);
    $lagAnswer = json_decode($lagWire, true, 32, JSON_THROW_ON_ERROR);
    ksort($lagAnswer);
    ksort($expectedLag);
    cp_check(str_replace($lagBearer, '<issued>', $lagReply) === $admissionBytes['enroll_exchange']
        && !isset(json_decode($withoutLag[1], true, 32, JSON_THROW_ON_ERROR)['rotate_token'])
        && $lagStatus === 200 && $lagAnswer === $expectedLag,
        'S5b row 8 committed enrollment survives a lagging record');
} finally {
    $p->exec('DROP TRIGGER fixture_record_lag');
}
[$lagBearer] = $admit('enroll_exchange', ['agent_uid' => $lagUid, 'enroll_token' => $oldCode], $lagBearer);
$trusted = $checkRecord($lagUid, $id, 'token', $oldFp);

// Cross the actual UTC recording second. Both sides of the leak cutoff use untouched enrollment timestamps.
$afterSecond = static function (string $recorded) use ($p): string {
    $until = microtime(true) + 5;
    do {
        $utc = $p->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        if ($utc > $recorded && $utc <= gmdate('Y-m-d H:i:s')) return $utc;
        usleep(20000);
    } while (microtime(true) < $until);
    throw new RuntimeException('Fixture clocks did not reach the next UTC second');
};
$cutoff = $afterSecond(max($row['enroll_cred_at'], $trusted['enroll_cred_at']));
$config['enroll_refresh_recorded_before'] = $cutoff;
$saveConfig();
$afterSecond($cutoff);
$leakUid = $uuid(6102);
[$leakBearer] = $admit('enroll_exchange', ['agent_uid' => $leakUid, 'enroll_token' => $oldCode]);
$exposed = $checkRecord($leakUid, $id, 'token', $oldFp);
$edgeUid = $uuid(6103);
[$edgeBearer] = $admit('enroll_exchange', ['agent_uid' => $edgeUid, 'enroll_token' => $oldCode]);
$edgeId = (int)$agent($edgeUid)['id'];
$oneSecondEarlier = gmdate('Y-m-d H:i:s', strtotime($cutoff . ' UTC') - 1);
$recordedAt($edgeId, $oneSecondEarlier);
$newSecret = str_repeat('S5b-second-fixture/', 3);
$config['app_secret'] = $newSecret;
$saveConfig();
$newCode = mp_et_make($newSecret, $id);
$newFp = mp_ec_fingerprint($newCode);
cp_check($oldCode !== $newCode && $oldFp !== $newFp, 'S5b row 8 two distinct secret generations');
$hasCode = static fn(array $beatResult): bool =>
    (json_decode($beatResult[1], true, 32, JSON_THROW_ON_ERROR)['enroll_refresh'] ?? null) === ['token' => $newCode];
cp_check($exposed['enroll_cred_at'] > $cutoff && $beat($leakBearer, ['enroll_refresh' => $oldFp]) === $beat($leakBearer, [])
    && $deviceAudits((int)$exposed['id']) === 0 && $agent($leakUid)['enroll_cred_offered_at'] === null,
    'S5b 12.4 leak holds a real code enrollment made after the cutoff across the secret change');
cp_check($trusted['enroll_cred_at'] < $cutoff && $hasCode($beat($lagBearer, ['enroll_refresh' => $oldFp]))
    && $deviceAudits((int)$trusted['id']) === 1, 'S5b 12.4 leak permits the computer recorded before the cutoff');
$config['enroll_refresh_recorded_before'] = $afterSecond($exposed['enroll_cred_at']);
$saveConfig();
cp_check($hasCode($beat($leakBearer, ['enroll_refresh' => $oldFp])) && $deviceAudits((int)$exposed['id']) === 1,
    'S5b 12.4 reviewed computer refreshes after the cutoff advances');

$without = $beat($edgeBearer, []);
foreach (['missing' => null, 'empty' => '', 'wrong form' => 'yesterday', 'impossible date' => '2023-02-29 12:00:00',
          'future' => gmdate('Y-m-d H:i:s', time() + 86400)] as $case => $value) {
    if ($value === null) unset($config['enroll_refresh_recorded_before']);
    else $config['enroll_refresh_recorded_before'] = $value;
    $saveConfig();
    cp_check($beat($edgeBearer, ['enroll_refresh' => $oldFp]) === $without && $deviceAudits($edgeId) === 0
        && $agent($edgeUid)['enroll_cred_offered_at'] === null, 'S5b 12.4 no offer or audit for cutoff ' . $case);
}
$config['enroll_refresh_recorded_before'] = $cutoff;
$saveConfig();
foreach (['NULL' => null, 'at cutoff' => $cutoff] as $case => $value) {
    $recordedAt($edgeId, $value);
    cp_check($beat($edgeBearer, ['enroll_refresh' => $oldFp]) === $without && $deviceAudits($edgeId) === 0
        && $agent($edgeUid)['enroll_cred_offered_at'] === null, 'S5b 12.4 no offer or audit for record ' . $case);
}
$recordedAt($edgeId, $oneSecondEarlier);
cp_check($hasCode($beat($edgeBearer, ['enroll_refresh' => $oldFp])) && $deviceAudits($edgeId) === 1,
    'S5b 12.4 record one second before the cutoff receives the code');

// S5b rows 1, 2, 4, 6 and 8. A separate tenant makes the report counts exact, including a moved
// computer whose former link is still visible, and a foreign link that is outside this tenant's read.
$p->exec("INSERT INTO tenants VALUES(3,'s5b-report','active')");
foreach ([30, 31] as $customer) {
    $p->prepare('INSERT INTO clients VALUES(?,3,?,?,?)')->execute([$customer, 'Report ' . $customer, '', $uuid($customer)]);
}
$reportStates = ['key','current','needs refresh','link off','link expired','link deleted','other customer','not recorded','foreign link','archived',
    'refresh held','key deleted','key off','key expired'];
$expectedDetails = [];
$reportHashes = [];
foreach ($reportStates as $i => $state) {
    [$linkId, $value] = $newKey($state === 'foreign link' ? 10 : 30);
    $hostName = $state === 'needs refresh' ? $oldCode . "\n" . $key : 'Report ' . $i;
    $version = $state === 'needs refresh' ? $oldFp : '1.29.0';
    $hash = hash('sha256', random_bytes(32));
    $reportHashes[] = $hash;
    $client = $state === 'other customer' ? 31 : 30;
    $p->prepare("INSERT INTO agents(tenant_id,client_id,agent_uid,auth_token_hash,hostname,agent_version,last_seen_at,is_archived)
        VALUES(3,?,?,?,?,?,'2026-12-01 01:02:03',?)")->execute([$client, $uuid(6200 + $i), $hash, $hostName, $version, (int)($state === 'archived')]);
    $deviceId = (int)$p->lastInsertId();
    if ($state !== 'not recorded') {
        $kind = str_starts_with($state, 'key') ? 'key' : 'token';
        $code = $kind === 'key' ? $value : mp_et_make(in_array($state, ['needs refresh','refresh held'], true) ? $oldSecret : $newSecret, $linkId);
        mp_ec_record($p, 3, $deviceId, $hash, $linkId, $kind, mp_ec_fingerprint($code));
        $recordedAt($deviceId, $state === 'refresh held' ? $cutoff : $oneSecondEarlier);
    }
    if (in_array($state, ['link off','key off'], true)) $p->prepare('UPDATE enrollment_keys SET is_active=0 WHERE id=?')->execute([$linkId]);
    if (in_array($state, ['link expired','key expired'], true)) $p->prepare("UPDATE enrollment_keys SET expires_at='2000-01-01' WHERE id=?")->execute([$linkId]);
    if (in_array($state, ['link deleted','key deleted'], true)) $p->prepare('DELETE FROM enrollment_keys WHERE id=?')->execute([$linkId]);
    if (!str_starts_with($state, 'key') && !in_array($state, ['current', 'archived'], true)) {
        $expectedDetails[$deviceId] = ['type' => 'computer', 'tenant_id' => 3, 'client_id' => $client, 'agent_id' => $deviceId,
            'hostname' => $state === 'needs refresh' ? "[redacted]\n[redacted]" : $hostName,
            'agent_version' => $state === 'needs refresh' ? '[redacted]' : $version, 'last_seen_at' => '2026-12-01 01:02:03',
            'setup_link_id' => $state === 'not recorded' ? null : $linkId, 'state' => $state === 'foreign link' ? 'link deleted' : $state];
    }
}
$wireReport = $runReport();
foreach ([$key, $oldCode, $newCode, $oldFp, $newFp, ...$reportHashes] as $sensitive) {
    cp_check(stripos($wireReport, $sensitive) === false, 'S5b row 6 report excludes credentials and fingerprints even in computer text');
}
$details = $customers = [];
$tenant = null;
$reportLines = array_map(static fn(string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
    explode("\n", trim($wireReport)));
$header = ['type' => 'cutoff', 'enroll_refresh_recorded_before' => $cutoff];
cp_check(array_shift($reportLines) === $header && !in_array('cutoff', array_column($reportLines, 'type'), true),
    'S5b 12.4 report names the cutoff in its first line');
foreach ($reportLines as $entry) {
    if ($entry['tenant_id'] !== 3) continue;
    if ($entry['type'] === 'computer') $details[$entry['agent_id']] = $entry;
    if ($entry['type'] === 'customer') $customers[$entry['client_id']] = $entry;
    if ($entry['type'] === 'tenant') $tenant = $entry;
}
ksort($details);
$counts = ['key' => 4, 'current' => 1, 'needs refresh' => 1, 'refresh held' => 1, 'link off' => 1, 'link expired' => 1,
    'link deleted' => 2, 'other customer' => 1, 'not recorded' => 1];
cp_check($details === $expectedDetails && $tenant['counts'] == $counts && $tenant['current_versions'] === ['1.29.0' => 1],
    'S5b row 8 report lists every attention state with bounded identity and counts every state per tenant');
unset($counts['other customer']);
cp_check($customers[30]['counts'] == $counts && $customers[31]['counts'] === ['other customer' => 1],
    'S5b row 1 report counts by current customer and reveals no foreign link status');
cp_check($tenant['counts']['refresh held'] === 1 && $tenant['counts']['key'] === 4,
    'S5b 12.4 report holds the cutoff boundary and counts key holders with deleted off or expired links');
unset($config['enroll_refresh_recorded_before']);
$saveConfig();
$lines = array_map(static fn(string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
    explode("\n", trim($runReport())));
cp_check(array_shift($lines) === ['type' => 'cutoff', 'enroll_refresh_recorded_before' => 'none']
    && !in_array('cutoff', array_column($lines, 'type'), true),
    'S5b 12.4 report explicitly names an unset cutoff');
$unconfigured = array_column(array_filter($lines, static fn(array $r): bool => $r['type'] === 'tenant'), null, 'tenant_id');
$heldCounts = $tenant['counts'];
unset($heldCounts['needs refresh']);
$heldCounts['refresh held'] = 2;
cp_check($unconfigured[3]['counts'] == $heldCounts, 'S5b 12.4 report holds every otherwise eligible record without a cutoff');
$config['enroll_refresh_recorded_before'] = $cutoff;
$saveConfig();

$before = $auditCount();
foreach ([1, '1', str_repeat('0', 32), strtoupper($oldFp), [$oldFp], substr($oldFp, 1), $oldFp . '0', null, $oldFp . "\n"] as $bad) {
    cp_check($beat($bearer, ['enroll_refresh' => $bad]) === $base && $auditCount() === $before,
        'S5b row 3 malformed or wrong proof preserves bytes and audit');
}

// S5b rows 1, 2 and 9. Use a real stale proof for each recorded link and observe the real heartbeat.
$deniedOffer = static function (string $device, string $auth, string $fp, string $name) use ($agent, $auditCount, $beat): void {
    $prior = $agent($device);
    $n = $auditCount();
    $without = $beat($auth, []);
    $with = $beat($auth, ['enroll_refresh' => $fp, 'enroll_key_id' => 1, 'tenant_id' => 2, 'client_id' => 20]);
    $after = $agent($device);
    cp_check($with === $without && $auditCount() === $n && $after['enroll_cred_offered_at'] === null
        && $prior['client_id'] === $after['client_id'] && $prior['tenant_id'] === $after['tenant_id'], $name);
};
foreach ([['other tenant', 20], ['other customer', 11], ['computer with no customer', 10], ['off', 10],
          ['expired', 10], ['deleted', 10], ['link without a customer', null]] as $i => [$reason, $client]) {
    [$otherId] = $newKey($client);
    $fp = mp_ec_fingerprint(mp_et_make($oldSecret, $otherId));
    $device = $uuid(6120 + $i);
    [$auth] = $admit('enroll', ['agent_uid' => $device, 'enrollment_key' => $key]);
    $sample = $agent($device);
    mp_ec_record($p, 1, (int)$sample['id'], $sample['auth_token_hash'], $otherId, 'token', $fp);
    $recordedAt((int)$sample['id'], $oneSecondEarlier);
    if ($reason === 'computer with no customer') $p->prepare('UPDATE agents SET client_id=NULL WHERE id=?')->execute([$sample['id']]);
    if ($reason === 'off') $p->prepare('UPDATE enrollment_keys SET is_active=0 WHERE id=?')->execute([$otherId]);
    if ($reason === 'expired') $p->prepare("UPDATE enrollment_keys SET expires_at='2000-01-01' WHERE id=?")->execute([$otherId]);
    if ($reason === 'deleted') $p->prepare('DELETE FROM enrollment_keys WHERE id=?')->execute([$otherId]);
    $deniedOffer($device, $auth, $fp, 'S5b row ' . (in_array($reason, ['off','expired','deleted'], true) ? 2 : 1) . ' ' . $reason);
}
$grant = mp_cp_enrollment_create($p, $cfg, $scope, ['request_key' => bin2hex(random_bytes(16)), 'platform' => 'windows'], time());
$grantLink = $one('SELECT enrollment_key_id FROM customer_portal_enrollments WHERE reference=?', $grant['reference']);
$grantId = (int)$grantLink['enrollment_key_id'];
$grantCode = mp_et_make($newSecret, $grantId);
$grantUid = $uuid(6130);
[$grantBearer] = $admit('enroll_exchange', ['agent_uid' => $grantUid, 'enroll_token' => $grantCode]);
cp_check((int)$one('SELECT is_active FROM enrollment_keys WHERE id=?', $grantId)['is_active'] === 0,
    'S5b row 2 customer-portal exchange consumed the one-use link');
$grantAgent = $agent($grantUid);
$recordedAt((int)$grantAgent['id'], $oneSecondEarlier);
$grantAgent = $agent($grantUid);
$grantOffer = mp_ec_offer($p, $grantAgent, mp_ec_fingerprint($grantCode), $oldSecret, time(), $cutoff);
cp_check($grantOffer === ['rotate' => false, 'token' => null] && $auditCount() === $before, 'S5b row 2 consumed link gets no offer or audit');

// S5b row 7. A real failed statement inside the optional block preserves status and every response byte.
$p->exec('ALTER TABLE agents RENAME COLUMN enroll_cred_offered_at TO fixture_offer_time');
try {
    cp_check($beat($bearer, ['enroll_refresh' => $oldFp]) === $beat($bearer, []), 'S5b row 7 thrown claim leaves check-in intact');
} finally {
    $p->exec('ALTER TABLE agents RENAME COLUMN fixture_offer_time TO enroll_cred_offered_at');
}
// S5b row 6. A failed audit and its claim roll back together.
$priorClaim = $agent($uid)['enroll_cred_offered_at'];
$p->exec("CREATE TRIGGER fixture_fail_offer BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.action = 'enroll_credential_offered' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit unavailable'; END IF; END");
try {
    cp_check($beat($bearer, ['enroll_refresh' => $oldFp]) === $base && $auditCount() === $before
        && $agent($uid)['enroll_cred_offered_at'] === $priorClaim, 'S5b row 6 failed audit withholds the offer');
} finally {
    $p->exec('DROP TRIGGER fixture_fail_offer');
}
[$status, $wire] = $beat($bearer, ['enroll_refresh' => $oldFp, 'enroll_key_id' => $grantId, 'tenant_id' => 2, 'client_id' => 20]);
$offered = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
cp_check($priorClaim === null && $offered['enroll_refresh'] === ['token' => $newCode] && $deviceAudits($agentId) === 1,
    'S5b 12.4 failed audit rolls back the claim and the next heartbeat is offered');
cp_check($offered['enroll_refresh'] === ['token' => $newCode], 'S5b row 1 only the recorded setup link supplies the new code');
unset($offered['enroll_refresh']);
cp_check($offered === json_decode($base[1], true) && $auditCount() === $before + 1, 'S5b row 6 only the response field and one audit');
$audit = $one("SELECT tenant_id,agent_id,detail FROM audit_log WHERE action='enroll_credential_offered' ORDER BY id DESC LIMIT 1");
cp_check((int)$audit['tenant_id'] === 1 && (int)$audit['agent_id'] === $agentId && $audit['detail'] === 'key=' . $id,
    'S5b row 6 tenant and agent stamped with integer-only detail');
cp_check($beat($bearer, ['enroll_refresh' => $oldFp]) === $base && $auditCount() === $before + 1, 'S5b row 5 second request within the hour');
cp_check($agent($uid)['client_id'] === $row['client_id'] && $agent($uid)['tenant_id'] === $row['tenant_id'], 'S5b row 9 offer preserves both owners');

// Each child identifies its SQL session before starting. A swallowed deadlock must also fail the fixture.
file_put_contents($root . '/race_status.php', <<<'PHP'
<?php
require __DIR__ . '/status.php';
require_once __DIR__ . '/lib/bootstrap.php';
$raceDb = db();
$raceDb->exec('SET SESSION innodb_lock_wait_timeout=30');
file_put_contents('php://fd/4', $raceDb->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n");
register_shutdown_function(static function () use ($raceDb): void {
    $errors = $raceDb->query('SELECT SUM_ERROR_RAISED FROM performance_schema.events_errors_summary_by_thread_by_error
        WHERE THREAD_ID=PS_CURRENT_THREAD_ID() AND ERROR_NUMBER=1213')->fetchColumn();
    if ($errors === false || (int)$errors !== 0) throw new RuntimeException('Race participant deadlock check failed');
});
PHP);
file_put_contents($root . '/claim.php', <<<'PHP'
<?php
require __DIR__ . '/lib/tenancy.php';
require_once __DIR__ . '/lib/enroll_credential.php';
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
tenant_bind(tenant_of_agent($input['row']));
echo json_encode(mp_ec_offer(db(), $input['row'], $input['fp'], cfg('app_secret'), time(),
    cfg('enroll_refresh_recorded_before', null)), JSON_THROW_ON_ERROR);
PHP);
$startOffer = static fn(array $snapshot, string $proof): array =>
    ec_start([PHP_BINARY, '-d', 'auto_prepend_file=' . $root . '/race_status.php', $root . '/claim.php'],
        json_encode(['row' => $snapshot, 'fp' => $proof], JSON_THROW_ON_ERROR));
$sessionId = static function (array $child): int {
    stream_set_timeout($child[1][4], 10);
    $id = trim((string)fgets($child[1][4]));
    if (!ctype_digit($id) || (int)$id <= 0) throw new RuntimeException('Missing race participant connection id');
    return (int)$id;
};
$parentId = (int)$p->query('SELECT CONNECTION_ID()')->fetchColumn();
// The processlist ids identify both ends of an actual InnoDB wait, including the table it is waiting on.
$waitLock = static function (int $waiter, int $blocker, string $table) use ($p, $schema): void {
    $wait = $p->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads r ON r.THREAD_ID=w.REQUESTING_THREAD_ID
        JOIN performance_schema.threads b ON b.THREAD_ID=w.BLOCKING_THREAD_ID
        JOIN performance_schema.data_locks l ON l.ENGINE=w.ENGINE AND l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
        WHERE r.PROCESSLIST_ID=? AND b.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=? AND l.OBJECT_NAME=?');
    $deadline = microtime(true) + 10;
    do {
        $wait->execute([$waiter, $blocker, $schema, $table]);
        if ((int)$wait->fetchColumn() > 0) return;
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException("Did not observe connection $waiter waiting on $blocker on $table");
};
$no = ['rotate' => false, 'token' => null];
$yes = ['rotate' => false, 'token' => $newCode];
$p->prepare('UPDATE agents SET enroll_cred_offered_at=UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE id=?')->execute([$agentId]);
$snapshot = $agent($uid);
unset($config['enroll_refresh_recorded_before']);
$saveConfig();
$child = null;
$p->beginTransaction();
try {
    $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
    $child = $startOffer($snapshot, $oldFp);
    $sessionId($child);
    $read = [$child[1][1]];
    $write = $except = null;
    if (stream_select($read, $write, $except, 8) !== 1) throw new RuntimeException('Offer attempted to wait with no cutoff');
    $finished = $child;
    $child = null;
    $reply = json_decode(ec_finish($finished)[1], true, 32, JSON_THROW_ON_ERROR);
    cp_check($reply === $no && $deviceAudits($agentId) === 1
        && $agent($uid)['enroll_cred_offered_at'] === $snapshot['enroll_cred_offered_at'],
        'S5b 12.4 missing cutoff returns while the tenant lock is still held');
} finally {
    $p->rollBack();
    if ($child !== null) ec_finish($child);
    $config['enroll_refresh_recorded_before'] = $cutoff;
    $saveConfig();
}
$p->beginTransaction();
try {
    cp_check(mp_ec_offer($p, $snapshot, $oldFp, $newSecret, time(), $cutoff) === $no
        && mp_ec_offer($p, ['enroll_cred_kind' => null] + $snapshot, $oldFp, $newSecret, time(), null) === $no
        && $p->inTransaction() && $deviceAudits($agentId) === 1
        && $agent($uid)['enroll_cred_offered_at'] === $snapshot['enroll_cred_offered_at'],
        'S5b 12.4 offer leaves the caller transaction open and untouched');
} finally {
    if ($p->inTransaction()) $p->rollBack();
}
// The first offer holds the tenant and waits on the computer. The second waits on the first tenant lock.
$children = [];
$replies = [];
$p->beginTransaction();
try {
    $p->prepare('SELECT id FROM agents WHERE id=? FOR UPDATE')->execute([$agentId]);
    $children[] = $startOffer($snapshot, $oldFp);
    $firstId = $sessionId($children[0]);
    $waitLock($firstId, $parentId, 'agents');
    $children[] = $startOffer($snapshot, $oldFp);
    $waitLock($sessionId($children[1]), $firstId, 'tenants');
    $p->commit();
} finally {
    if ($p->inTransaction()) $p->rollBack();
    foreach ($children as $child) $replies[] = json_decode(ec_finish($child)[1], true, 32, JSON_THROW_ON_ERROR);
}
cp_check(($replies === [$yes, $no] || $replies === [$no, $yes]) && $auditCount() === $before + 2, 'S5b row 5 one winner and one audit');
cp_check($replies === [$yes, $no] && $deviceAudits($agentId) === 2
    && $agent($uid)['enroll_cred_offered_at'] !== $snapshot['enroll_cred_offered_at']
    && $agent($uid)['tenant_id'] === $snapshot['tenant_id'] && $agent($uid)['client_id'] === $snapshot['client_id'],
    'S5b 12.4 concurrent claims wait on computer then tenant and only the first earns the hour');

$priorFunnel = $funnelCount();
[$newBearer] = $admit('enroll_exchange', ['agent_uid' => $uid, 'enroll_token' => $newCode], $bearer);
$checkRecord($uid, $id, 'token', $newFp);
cp_check($beat($newBearer, ['enroll_refresh' => $newFp]) === $beat($newBearer, []) && $auditCount() === $before + 2
    && $funnelCount() === $priorFunnel, 'S5b row 8 accepting the refreshed code stops offers and clears the claim');
[$keyBearer] = $admit('enroll', ['agent_uid' => $uid, 'enrollment_key' => $key], $newBearer);
$checkRecord($uid, $id, 'key', mp_ec_fingerprint($key));
foreach ([mp_ec_fingerprint($key), $newFp, $oldFp] as $proof) {
    $deniedOffer($uid, $keyBearer, $proof, 'S5b row 4 key enrollment after code receives no offer');
}

// S5b rows 6 and 9. Inspect all audit rows in the disposable schema, including both exchange generations.
$allAudits = json_encode($p->query('SELECT * FROM audit_log')->fetchAll(), JSON_THROW_ON_ERROR);
foreach ([$oldCode, $newCode, $key, $oldFp, $newFp, mp_ec_fingerprint($key), $grantCode, mp_ec_fingerprint($grantCode)] as $sensitive) {
    cp_check(stripos($allAudits, $sensitive) === false, 'S5b row 6 audit storage excludes credentials and fingerprints');
}
// S5 rows 8 and 9 also run unchanged in enroll_exchange_mysql_test.php in the preceding CI line.
[$foreignId] = $newKey(20);
[$otherId] = $newKey(11);
foreach ([$foreignId, $otherId] as $wrongId) {
    [$status, $wire] = $page('enroll_exchange', ['enroll_token' => mp_et_make($newSecret, $wrongId), 'agent_uid' => $uid]);
    cp_check($status === 403 && $wire === '{"ok":false,"error":"Enrollment key not accepted"}'
        && (int)$agent($uid)['tenant_id'] === 1 && (int)$agent($uid)['client_id'] === 10
        && $agent($uid)['auth_token_hash'] === hash('sha256', $keyBearer), 'S5b row 9 wrong tenant or customer preserves ownership and sign-in');
}
// One fresh computer, link and customer per interleaving. The offer always receives the pre-change snapshot.
$races = [
    'computer lock without a change' => ['agents', 'SELECT id FROM agents WHERE id=? FOR UPDATE', true],
    'link lock without a change' => ['enrollment_keys', 'SELECT id FROM enrollment_keys WHERE id=? FOR UPDATE', true],
    'customer lock without a change' => ['clients', 'SELECT id FROM clients WHERE id=? FOR UPDATE', true],
    'tenant lock without a change' => ['tenants', 'SELECT id FROM tenants WHERE id=? FOR UPDATE', true],
    'computer moved to another customer' => ['agents', 'UPDATE agents SET client_id=11 WHERE id=?'],
    'computer archived' => ['agents', 'UPDATE agents SET is_archived=1 WHERE id=?'],
    'sign-in replaced directly' => ['agents', 'UPDATE agents SET auth_token_hash=SHA2(UUID(),256) WHERE id=?'],
    'record bound to another sign-in' => ['agents', 'UPDATE agents SET enroll_cred_auth_hash=SHA2(UUID(),256) WHERE id=?'],
    'record replaced by code' => ['agents', null],
    'record replaced by key' => ['agents', null],
    'recorded link changed' => ['agents', 'UPDATE agents SET enroll_key_id=NULL WHERE id=?'],
    'record moved to the cutoff' => ['agents', 'UPDATE agents SET enroll_cred_at=? WHERE id=?', false, [$cutoff]],
    'link turned off' => ['enrollment_keys', 'UPDATE enrollment_keys SET is_active=0 WHERE id=?'],
    'link expired' => ['enrollment_keys', "UPDATE enrollment_keys SET expires_at='2000-01-01' WHERE id=?"],
    'link deleted' => ['enrollment_keys', 'DELETE FROM enrollment_keys WHERE id=?'],
    'link customer changed' => ['enrollment_keys', 'UPDATE enrollment_keys SET client_id=11 WHERE id=?'],
    'link customer detached' => ['enrollment_keys', 'UPDATE enrollment_keys SET client_id=NULL WHERE id=?'],
    'link customer removed' => ['clients', 'DELETE FROM clients WHERE id=?'],
    'customer became reserved' => ['clients', 'UPDATE clients SET name=? WHERE id=?', false, [MP_HOUSE_RECLAIM_CLIENT_NAME]],
    'tenant no longer active' => ['tenants', "UPDATE tenants SET status='suspended' WHERE id=?"],
];
$i = 0;
foreach ($races as $name => $race) {
    [$table, $sql] = $race;
    $control = $race[2] ?? false;
    $customer = 100 + ++$i;
    $owner = $name === 'tenant no longer active' ? 2 : 1;
    $p->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([$customer, $owner, 'Race ' . $i, '', $uuid($customer)]);
    [$raceKey, $keyValue] = $newKey($customer);
    $raceUid = $uuid(6300 + $i);
    $hash = hash('sha256', random_bytes(32));
    $p->prepare('INSERT INTO agents(tenant_id,client_id,agent_uid,auth_token_hash) VALUES(?,?,?,?)')
        ->execute([$owner, $customer, $raceUid, $hash]);
    $device = (int)$p->lastInsertId();
    $proof = mp_ec_fingerprint(mp_et_make($oldSecret, $raceKey));
    $expectedCode = mp_et_make($newSecret, $raceKey);
    mp_ec_record($p, $owner, $device, $hash, $raceKey, 'token', $proof);
    $recordedAt($device, $oneSecondEarlier);
    $snapshot = $agent($raceUid);
    $ids = ['agents' => $device, 'enrollment_keys' => $raceKey, 'clients' => $customer, 'tenants' => $owner];
    $child = null;
    $p->beginTransaction();
    try {
        if ($sql === null) {
            // Isolate the real post-enrollment writer from the sign-in replacement tested separately.
            $kind = $name === 'record replaced by key' ? 'key' : 'token';
            $fp = mp_ec_fingerprint($kind === 'key' ? $keyValue : $expectedCode);
            mp_ec_record($p, $owner, $device, $hash, $raceKey, $kind, $fp);
            $recordedAt($device, $oneSecondEarlier);
        } else {
            $stmt = $p->prepare($sql);
            $stmt->execute([...($race[3] ?? []), $ids[$table]]);
            $stmt->closeCursor();
        }
        $changed = $agent($raceUid);
        $child = $startOffer($snapshot, $proof);
        $waitLock($sessionId($child), $parentId, $table);
        $p->commit();
    } finally {
        if ($p->inTransaction()) $p->rollBack();
        if ($child !== null) $reply = json_decode(ec_finish($child)[1], true, 32, JSON_THROW_ON_ERROR);
    }
    $after = $agent($raceUid);
    $raceLabel = ($name === 'record bound to another sign-in' ? 'S5b 12.5 ' : 'S5b 12.4 ') . $name;
    cp_check($reply === ['rotate' => false, 'token' => $control ? $expectedCode : null] && $deviceAudits($device) === (int)$control
        && ($control ? $after['enroll_cred_offered_at'] !== null : $after['enroll_cred_offered_at'] === $snapshot['enroll_cred_offered_at'])
        && $after['client_id'] === $changed['client_id'] && $after['tenant_id'] === $changed['tenant_id'], $raceLabel);
}

// Pause the real enrollment transaction after its bearer update. Only this fixture has the barrier table and trigger.
$p->exec('CREATE TABLE fixture_ec_barrier(id INT PRIMARY KEY, visits INT NOT NULL) ENGINE=InnoDB');
$p->exec('INSERT INTO fixture_ec_barrier VALUES(1,0)');
$p->exec("CREATE TRIGGER fixture_ec_exchange AFTER UPDATE ON agents FOR EACH ROW BEGIN
    IF NOT (NEW.auth_token_hash <=> OLD.auth_token_hash) THEN UPDATE fixture_ec_barrier SET visits=visits+1 WHERE id=1; END IF; END");
foreach (['other computer' => 'enroll_exchange', 'same computer by code' => 'enroll_exchange', 'same computer by key' => 'enroll'] as $case => $route) {
    $control = $case === 'other computer';
    $targetUid = $uuid(6400 + ++$i);
    [$targetBearer] = $admit('enroll_exchange', ['agent_uid' => $targetUid, 'enroll_token' => $newCode]);
    $target = $agent($targetUid);
    mp_ec_record($p, 1, (int)$target['id'], $target['auth_token_hash'], $id, 'token', $oldFp);
    $recordedAt((int)$target['id'], $oneSecondEarlier);
    $snapshot = $agent($targetUid);
    $writerUid = $control ? $uuid(6500 + $i) : $targetUid;
    $writerBearer = $targetBearer;
    if ($control) [$writerBearer] = $admit('enroll_exchange', ['agent_uid' => $writerUid, 'enroll_token' => $newCode]);
    $body = ['agent_uid' => $writerUid, 'hostname' => 'Exchange race', 'os_name' => 'Windows 11', 'agent_version' => '1.29.0'];
    $body += $route === 'enroll' ? ['enrollment_key' => $key] : ['enroll_token' => $newCode];
    $exchange = $offerChild = null;
    $p->beginTransaction();
    try {
        $p->query('SELECT id FROM fixture_ec_barrier WHERE id=1 FOR UPDATE')->fetchColumn();
        $exchange = $startPage($route, $body, $writerBearer, true);
        $exchangeId = $sessionId($exchange);
        $waitLock($exchangeId, $parentId, 'fixture_ec_barrier');
        $offerChild = $startOffer($snapshot, $oldFp);
        $waitLock($sessionId($offerChild), $exchangeId, 'tenants');
        $p->commit();
    } finally {
        if ($p->inTransaction()) $p->rollBack();
        if ($exchange !== null) [$status, $wire] = ec_finish($exchange);
        if ($offerChild !== null) $reply = json_decode(ec_finish($offerChild)[1], true, 32, JSON_THROW_ON_ERROR);
    }
    $issued = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
    $writer = $agent($writerUid);
    $after = $agent($targetUid);
    cp_check($status === 200 && ($issued['ok'] ?? null) === true && is_string($issued['token'] ?? null)
        && $issued['token'] !== $writerBearer && hash('sha256', $issued['token']) === $writer['auth_token_hash']
        && $writer['enroll_cred_kind'] === ($route === 'enroll' ? 'key' : 'token')
        && $writer['enroll_cred_fp'] === ($route === 'enroll' ? mp_ec_fingerprint($key) : $newFp)
        && $reply === ($control ? $yes : $no) && $deviceAudits((int)$target['id']) === (int)$control
        && ($control ? $after['enroll_cred_offered_at'] !== null : $after['enroll_cred_offered_at'] === $snapshot['enroll_cred_offered_at'])
        && $after['client_id'] === $snapshot['client_id'] && $after['tenant_id'] === $snapshot['tenant_id'],
        'S5b 12.4 real enrollment and offer finish without deadlock for ' . $case);
}
$p->exec('DROP TRIGGER fixture_ec_exchange');

// S5b 12.5. Same-code re-enrollment whose optional record write fails (rotation with bearer and take-over without).
$config['app_secret'] = $oldSecret;
unset($config['enroll_refresh_recorded_before']);
$saveConfig();
[$sameLinkId] = $newKey(10);
$sameOldCode = mp_et_make($oldSecret, $sameLinkId);
$sameOldFp = mp_ec_fingerprint($sameOldCode);
$sameNewCode = mp_et_make($newSecret, $sameLinkId);
$sameNewFp = mp_ec_fingerprint($sameNewCode);
$sameCases = [];
foreach (['rotation' => true, 'take-over' => false] as $mode => $withBearer) {
    $sameUid = $uuid($withBearer ? 6701 : 6702);
    [$firstBearer] = $admit('enroll_exchange', ['agent_uid' => $sameUid, 'enroll_token' => $sameOldCode]);
    $recorded = $checkRecord($sameUid, $sameLinkId, 'token', $sameOldFp);
    $sameCases[$mode] = ['uid' => $sameUid, 'firstBearer' => $firstBearer, 'recorded' => $recorded, 'withBearer' => $withBearer];
}
$sameCutoff = $afterSecond(max($sameCases['rotation']['recorded']['enroll_cred_at'],
    $sameCases['take-over']['recorded']['enroll_cred_at']));
$config['enroll_refresh_recorded_before'] = $sameCutoff;
$saveConfig();
$afterSecond($sameCutoff);
$p->exec("CREATE TRIGGER fixture_record_lag BEFORE UPDATE ON agents FOR EACH ROW BEGIN
    IF NOT (NEW.enroll_cred_auth_hash <=> OLD.enroll_cred_auth_hash) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture record unavailable'; END IF; END");
try {
    foreach ($sameCases as $mode => &$case) {
        [$nextBearer] = $admit('enroll_exchange', ['agent_uid' => $case['uid'], 'enroll_token' => $sameOldCode],
            $case['withBearer'] ? $case['firstBearer'] : null);
        $afterLag = $agent($case['uid']);
        cp_check($nextBearer !== $case['firstBearer']
            && $afterLag['auth_token_hash'] === hash('sha256', $nextBearer)
            && $afterLag['auth_token_hash'] !== $case['recorded']['auth_token_hash']
            && (int)$afterLag['enroll_key_id'] === $sameLinkId
            && $afterLag['enroll_cred_kind'] === 'token'
            && $afterLag['enroll_cred_fp'] === $sameOldFp
            && $afterLag['enroll_cred_auth_hash'] === $case['recorded']['auth_token_hash']
            && $afterLag['enroll_cred_at'] === $case['recorded']['enroll_cred_at']
            && $afterLag['enroll_cred_at'] < $sameCutoff,
            "S5b 12.5 same-code $mode commits new sign-in while pre-cutoff record lags");
        $case['nextBearer'] = $nextBearer;
    }
    unset($case);
    $config['app_secret'] = $newSecret;
    $saveConfig();
    foreach ($sameCases as $mode => $case) {
        $deviceId = (int)$case['recorded']['id'];
        $noField = $beat($case['nextBearer'], []);
        $expectedBeat = json_decode($noField[1], true, 32, JSON_THROW_ON_ERROR);
        $expectedBeat['rotate_token'] = true;
        [$beatStatus, $beatWire] = $beat($case['nextBearer'], ['enroll_refresh' => $sameOldFp]);
        $beatAns = json_decode($beatWire, true, 32, JSON_THROW_ON_ERROR);
        ksort($beatAns);
        ksort($expectedBeat);
        $afterBeat = $agent($case['uid']);
        cp_check(!isset(json_decode($noField[1], true, 32, JSON_THROW_ON_ERROR)['rotate_token'])
            && $beatStatus === 200 && !isset($beatAns['enroll_refresh']) && $beatAns === $expectedBeat
            && $deviceAudits($deviceId) === 0
            && $afterBeat['enroll_cred_offered_at'] === $case['recorded']['enroll_cred_offered_at']
            && stripos($beatWire, $afterBeat['auth_token_hash']) === false
            && stripos($beatWire, $afterBeat['enroll_cred_auth_hash']) === false,
            "S5b 12.5 same-code $mode unbound record gets no code or audit and requests rotation");
    }
    $lagReportRaw = $runReport();
    $lagReportByAgent = [];
    foreach (explode("\n", trim($lagReportRaw)) as $line) {
        $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        if (($decoded['type'] ?? '') === 'computer') $lagReportByAgent[(int)$decoded['agent_id']] = $decoded;
    }
    foreach ($sameCases as $mode => $case) {
        $deviceId = (int)$case['recorded']['id'];
        $afterLag = $agent($case['uid']);
        cp_check(($lagReportByAgent[$deviceId]['state'] ?? null) === 'not recorded'
            && array_key_exists('setup_link_id', $lagReportByAgent[$deviceId])
            && $lagReportByAgent[$deviceId]['setup_link_id'] === null
            && stripos($lagReportRaw, $afterLag['auth_token_hash']) === false
            && stripos($lagReportRaw, $afterLag['enroll_cred_auth_hash']) === false,
            "S5b 12.5 same-code $mode unbound record reports as not recorded");
    }
} finally {
    $p->exec('DROP TRIGGER fixture_record_lag');
    $config['app_secret'] = $newSecret;
    $saveConfig();
}
$tenantCurrentBefore = 0;
foreach (explode("\n", trim($lagReportRaw)) as $line) {
    $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (($decoded['type'] ?? '') === 'tenant' && ($decoded['tenant_id'] ?? 0) === 1) {
        $tenantCurrentBefore = (int)($decoded['counts']['current'] ?? 0);
    }
}
foreach ($sameCases as $mode => &$case) {
    [$reboundBearer] = $admit('enroll_exchange', ['agent_uid' => $case['uid'], 'enroll_token' => $sameNewCode], $case['nextBearer']);
    $rebound = $checkRecord($case['uid'], $sameLinkId, 'token', $sameNewFp);
    cp_check($rebound['enroll_cred_auth_hash'] === hash('sha256', $reboundBearer)
        && $rebound['enroll_cred_at'] > $sameCutoff,
        "S5b 12.5 same-code $mode recovery exchange records and binds the new sign-in");
    $case['rebound'] = $rebound;
}
unset($case);
$reboundReportLines = array_map(static fn(string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
    explode("\n", trim($runReport())));
$reboundComputers = [];
$tenantCurrentAfter = 0;
foreach ($reboundReportLines as $entry) {
    if (($entry['type'] ?? '') === 'computer') $reboundComputers[(int)$entry['agent_id']] = $entry;
    if (($entry['type'] ?? '') === 'tenant' && ($entry['tenant_id'] ?? 0) === 1) {
        $tenantCurrentAfter = (int)($entry['counts']['current'] ?? 0);
    }
}
cp_check(!isset($reboundComputers[(int)$sameCases['rotation']['recorded']['id']])
    && !isset($reboundComputers[(int)$sameCases['take-over']['recorded']['id']])
    && $tenantCurrentAfter === $tenantCurrentBefore + 2,
    'S5b 12.5 recovered computers disappear from attention list and count as current');

// S5b 12.5. Sign-in replaced directly (no enrollment), then check-in with the new bearer.
$config['enroll_refresh_recorded_before'] = $cutoff;
$saveConfig();
$directUid = $uuid(6703);
[$directOldBearer] = $admit('enroll_exchange', ['agent_uid' => $directUid, 'enroll_token' => $sameNewCode]);
$directBefore = $agent($directUid);
$directId = (int)$directBefore['id'];
mp_ec_record($p, 1, $directId, $directBefore['auth_token_hash'], $sameLinkId, 'token', $sameOldFp);
$recordedAt($directId, $oneSecondEarlier);
$directRecorded = $agent($directUid);
$directBearer = bin2hex(random_bytes(32));
$directHash = hash('sha256', $directBearer);
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=?')->execute([$directHash, $directId]);
$directNoField = $beat($directBearer, []);
$directExpected = json_decode($directNoField[1], true, 32, JSON_THROW_ON_ERROR);
$directExpected['rotate_token'] = true;
[$directStatus, $directWire] = $beat($directBearer, ['enroll_refresh' => $sameOldFp]);
$directAns = json_decode($directWire, true, 32, JSON_THROW_ON_ERROR);
ksort($directAns);
ksort($directExpected);
$directAfter = $agent($directUid);
$directReport = [];
foreach (explode("\n", trim($runReport())) as $line) {
    $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (($decoded['type'] ?? '') === 'computer') $directReport[(int)$decoded['agent_id']] = $decoded;
}
cp_check($directAfter['enroll_cred_at'] === $oneSecondEarlier
    && $directAfter['enroll_cred_auth_hash'] === $directRecorded['auth_token_hash']
    && $directAfter['auth_token_hash'] === $directHash
    && !isset(json_decode($directNoField[1], true, 32, JSON_THROW_ON_ERROR)['rotate_token'])
    && $directStatus === 200 && !isset($directAns['enroll_refresh']) && $directAns === $directExpected
    && $deviceAudits($directId) === 0
    && $directAfter['enroll_cred_offered_at'] === $directRecorded['enroll_cred_offered_at']
    && ($directReport[$directId]['state'] ?? null) === 'not recorded',
    'S5b 12.5 direct sign-in replacement gets no code or audit, requests rotation, and reports as not recorded');

// S5b 12.6. Pre-lock refusal for held computer (at cutoff) and computer inside its claimed hour; 61-minute positive control.
$preLockUid = $uuid(6704);
[$preLockBearer] = $admit('enroll_exchange', ['agent_uid' => $preLockUid, 'enroll_token' => $sameNewCode]);
$preLockRow = $agent($preLockUid);
$preLockId = (int)$preLockRow['id'];
mp_ec_record($p, 1, $preLockId, $preLockRow['auth_token_hash'], $sameLinkId, 'token', $sameOldFp);
$recordedAt($preLockId, $cutoff);
$heldSnapshot = $agent($preLockUid);
$recordedAt($preLockId, $oneSecondEarlier);
$p->prepare('UPDATE agents SET enroll_cred_offered_at=UTC_TIMESTAMP() - INTERVAL 30 MINUTE WHERE id=?')->execute([$preLockId]);
$insideHourSnapshot = $agent($preLockUid);
$child = null;
$p->beginTransaction();
try {
    $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
    foreach ([
        'held computer at cutoff' => $heldSnapshot,
        'computer inside its claimed hour' => $insideHourSnapshot,
    ] as $label => $snap) {
        $child = $startOffer($snap, $sameOldFp);
        $sessionId($child);
        $read = [$child[1][1]];
        $write = $except = null;
        if (stream_select($read, $write, $except, 8) !== 1) {
            throw new RuntimeException('Offer attempted to wait on tenant lock for ' . $label);
        }
        $finished = $child;
        $child = null;
        $reply = json_decode(ec_finish($finished)[1], true, 32, JSON_THROW_ON_ERROR);
        cp_check($reply === $no && $deviceAudits($preLockId) === 0
            && $agent($preLockUid)['enroll_cred_offered_at'] === $insideHourSnapshot['enroll_cred_offered_at'],
            "S5b 12.6 $label returns while the tenant lock is still held");
    }
} finally {
    if ($p->inTransaction()) $p->rollBack();
    if ($child !== null) ec_finish($child);
}
$p->prepare('UPDATE agents SET enroll_cred_offered_at=UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE id=?')->execute([$preLockId]);
$expiredHourSnapshot = $agent($preLockUid);
$positiveChild = $startOffer($expiredHourSnapshot, $sameOldFp);
$sessionId($positiveChild);
$positiveReply = json_decode(ec_finish($positiveChild)[1], true, 32, JSON_THROW_ON_ERROR);
cp_check($positiveReply === ['rotate' => false, 'token' => $sameNewCode] && $deviceAudits($preLockId) === 1
    && $agent($preLockUid)['enroll_cred_offered_at'] !== $expiredHourSnapshot['enroll_cred_offered_at'],
    'S5b 12.6 computer whose claimed hour ended 61 minutes ago is still offered');

// S5b 12.6. Report lists a reserved customer's stale computer as link off, never needs refresh.
$reservedClient = 90;
$p->prepare('INSERT INTO clients VALUES(?,1,?,?,?)')
    ->execute([$reservedClient, MP_HOUSE_RECLAIM_CLIENT_NAME, MP_HOUSE_RECLAIM_CLIENT_NOTE, $uuid($reservedClient)]);
[$reservedKeyId] = $newKey($reservedClient);
$reservedUid = $uuid(6705);
$reservedHash = hash('sha256', random_bytes(32));
$p->prepare("INSERT INTO agents(tenant_id,client_id,agent_uid,auth_token_hash,hostname,agent_version,last_seen_at,is_archived)
    VALUES(1,?,?,?,'Reserved computer','1.29.0','2026-12-01 01:02:03',0)")
    ->execute([$reservedClient, $reservedUid, $reservedHash]);
$reservedAgentId = (int)$p->lastInsertId();
mp_ec_record($p, 1, $reservedAgentId, $reservedHash, $reservedKeyId, 'token',
    mp_ec_fingerprint(mp_et_make($oldSecret, $reservedKeyId)));
$recordedAt($reservedAgentId, $oneSecondEarlier);
$reservedComputer = null;
$reservedCustomerLine = null;
foreach (explode("\n", trim($runReport())) as $line) {
    $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (($decoded['type'] ?? '') === 'computer' && ($decoded['agent_id'] ?? 0) === $reservedAgentId) $reservedComputer = $decoded;
    if (($decoded['type'] ?? '') === 'customer' && ($decoded['client_id'] ?? 0) === $reservedClient) $reservedCustomerLine = $decoded;
}
cp_check($reservedComputer !== null && $reservedComputer['state'] === 'link off'
    && $reservedCustomerLine !== null && ($reservedCustomerLine['counts'] ?? null) === ['link off' => 1],
    'S5b 12.6 report shows a reserved customer stale computer as link off');

// Single mode is valid only with the house registry row. The other synthetic tenants have finished their cases.
$p->exec('DELETE FROM tenants WHERE id IN (2,3)');
$config['tenancy']['mode'] = 'single';
$saveConfig();
$singleUid = $uuid(6600);
[$singleBearer] = $admit('enroll_exchange', ['agent_uid' => $singleUid, 'enroll_token' => $newCode]);
$single = $agent($singleUid);
$singleId = (int)$single['id'];
mp_ec_record($p, 1, $singleId, $single['auth_token_hash'], $id, 'token', $oldFp);
$recordedAt($singleId, $oneSecondEarlier);
$single = $agent($singleUid);
$beat($singleBearer, []);
foreach (['missing', 'zero'] as $case) {
    $snapshot = $single;
    if ($case === 'missing') unset($snapshot['tenant_id']);
    else $snapshot['tenant_id'] = 0;
    // The real stored row is still eligible in tenant 1. Falling back to the bound tenant would disclose its code.
    $child = $startOffer($snapshot, $oldFp);
    $sessionId($child);
    cp_check(json_decode(ec_finish($child)[1], true, 32, JSON_THROW_ON_ERROR) === $no && $deviceAudits($singleId) === 0
        && $agent($singleUid)['enroll_cred_offered_at'] === null, 'S5b 12.4 single mode refuses snapshot tenant ' . $case);
}
foreach (['NULL' => null, 'zero' => 0] as $case => $owner) {
    $p->prepare('UPDATE agents SET tenant_id=? WHERE id=?')->execute([$owner, $singleId]);
    $without = $page('heartbeat', ['agent_version' => '1.29.0'], $singleBearer);
    $with = $page('heartbeat', ['agent_version' => '1.29.0', 'enroll_refresh' => $oldFp], $singleBearer);
    cp_check($without === [403, '{"ok":false,"error":"Not accepted"}'] && $with === $without && $deviceAudits($singleId) === 0
        && $agent($singleUid)['enroll_cred_offered_at'] === null, 'S5b 12.4 single mode preserves check-in for stored tenant ' . $case);
}
$p->prepare('UPDATE agents SET tenant_id=1 WHERE id=?')->execute([$singleId]);
$p->exec('ALTER TABLE agents RENAME COLUMN tenant_id TO fixture_tenant_id');
try {
    $without = $page('heartbeat', ['agent_version' => '1.29.0'], $singleBearer);
    $with = $page('heartbeat', ['agent_version' => '1.29.0', 'enroll_refresh' => $oldFp], $singleBearer);
    cp_check($without === [403, '{"ok":false,"error":"Not accepted"}'] && $with === $without && $deviceAudits($singleId) === 0
        && $agent($singleUid)['enroll_cred_offered_at'] === null, 'S5b 12.4 single mode preserves check-in for an absent tenant column');
} finally {
    $p->exec('ALTER TABLE agents RENAME COLUMN fixture_tenant_id TO tenant_id');
}
cp_check($hasCode($beat($singleBearer, ['enroll_refresh' => $oldFp])) && $deviceAudits($singleId) === 1,
    'S5b 12.4 single mode offers to the same computer with its stored tenant');
echo "PASS S5b credential enrollment, heartbeat, concurrency and report ($checks checks)\n";
