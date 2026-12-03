<?php
/** Row 12. Real registered resolver, advisory lock, count and tenant-scoped audit writer. */
declare(strict_types=1);
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__.'/customer_portal_mysql_test.php';
require_once $root.'/lib/bootstrap.php';
require_once $root.'/lib/installer_funnel.php';

$addKey = $p->prepare('INSERT INTO enrollment_keys(id,client_id,key_value) VALUES(?,?,?)');
$newKey = static function (int $client, ?int $id = null) use ($addKey, $p): int {
    $addKey->execute([$id, $client, bin2hex(random_bytes(32))]);
    return $id ?? (int)$p->lastInsertId();
};
// run_page finishes the real endpoint's shutdown callbacks before returning to the row count.
mp_test_execute_sql_file($p, mp_test_migration('2026-12-02_enroll_refusals.sql'));
copy(__DIR__.'/../public/api/enroll_exchange.php', $root.'/public/api/enroll_exchange.php');
$installKey = $newKey(10);
$exchange = static function (string $uid, ?string $bearer = null) use ($root,$installKey,$config): array {
    $request = base64_encode(json_encode(['method'=>'POST','auth'=>$bearer], JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/enroll_exchange.php',$request],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    fwrite($pipes[0], json_encode(['agent_uid'=>$uid,'hostname'=>'Funnel fixture','os_name'=>'Windows','os_version'=>'10','agent_version'=>'1.29.0',
        'enroll_stop'=>1,'enroll_token'=>mp_et_make($config['app_secret'],$installKey)], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $wire = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    cp_check(proc_close($process) === 0 && $err === '', 'fixture exchange completed without errors');
    return json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
};
$rows = static fn(): array => $p->query("SELECT detail FROM audit_log WHERE action='installer_enrollment_check' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$detail = static fn(string $uid, string $result): string =>
    'dl='.mp_et_attempt($config['app_secret'],$installKey,$uid).' kid='.$installKey.' phase=exchange result='.$result.' client=alpha';
$device = $uuid(8123);
$otherDevice = $uuid(8124);
$firstInstall = $exchange($device);
$expected = [$detail($device, 'ok')];
cp_check(!empty($firstInstall['token']) && $rows() === $expected, 'first install writes one exchange funnel row');
$withMadeUpBearer = $exchange($otherDevice, 'made-up-bearer');
$expected[] = $detail($otherDevice, 'ok');
cp_check(!empty($withMadeUpBearer['token']) && $rows() === $expected, 'first install with a made-up Bearer writes one exchange funnel row');
$rotated = $exchange(" \t".$device." ", $firstInstall['token']);
cp_check(!empty($rotated['token']) && $rotated['token'] !== $firstInstall['token'] && $rows() === $expected,
    'successful Bearer rotation with a padded UID adds no install attempt');
$p->prepare('UPDATE enrollment_keys SET is_active=0 WHERE id=?')->execute([$installKey]);
$offReply = ['ok'=>false, 'error'=>'Enrollment key not recognized'];
cp_check($exchange($device, $rotated['token']) === $offReply && $rows() === $expected, 'refused Bearer rotation adds no install attempt');
$expected[] = $detail($device, 'refused');
cp_check($exchange($device, $firstInstall['token']) === $offReply && $rows() === $expected,
    'an enrolled computer with its stale Bearer on a disabled link writes one refused row');
$expected[] = $detail('invalid-uid', 'refused');
cp_check($exchange('invalid-uid', $rotated['token']) === ['ok'=>false, 'error'=>'Invalid agent_uid'] && $rows() === $expected,
    'malformed UID with a current Bearer writes one refused row');
// Make only the rotation query fail on this disabled link in the disposable schema.
$p->exec('ALTER TABLE agents RENAME COLUMN is_archived TO fixture_archived');
try {
    $expected[] = $detail($device, 'refused');
    cp_check($exchange($device, $rotated['token']) === $offReply && $rows() === $expected,
        'a rotation lookup failure writes one ordinary refusal');
} finally {
    $p->exec('ALTER TABLE agents RENAME COLUMN fixture_archived TO is_archived');
}
// These two real row ids share the prefix 8d3174 under the existing synthetic fixture secret.
$one = $newKey(10, 1705); $another = $newKey(11, 1858); $otherTenant = $newKey(20);
$attemptFor = static fn(int $kid, int $device) => ['src'=>'agent','kid'=>$kid,
    'dl'=>mp_et_attempt($config['app_secret'], $kid, $uuid($device))];
$fields = mp_if_parse_stage(json_encode(['v'=>1, 'stage'=>'agent_start', 'status'=>'completed', 'exit_code'=>0, 'agent_uid'=>$uuid(1)]), 'agent');
$record = static function (array $attempt) use ($fields): int {
    $owner = mp_if_owner($attempt, true);
    return $owner === null ? 401 : mp_if_record($attempt, $owner, 'installer_stage', $fields);
};
$first = $attemptFor($one, 1);
$seed = $p->prepare("INSERT INTO audit_log(tenant_id,action,detail,created_at) VALUES(?,'installer_stage',?,?)");
$seedFor = static function (array $attempt, int $tenant, int $n, string $when) use ($seed, $fields): void {
    $detail = mp_if_detail('installer_stage', $attempt, 'Seed', $fields);
    for ($i = 0; $i < $n; ++$i) $seed->execute([$tenant,$detail,$when]);
};
$now = gmdate('Y-m-d H:i:s');
$seedFor($first, 1, 1, gmdate('Y-m-d H:i:s', time() - 8 * 86400));
$seedFor($first, 1, 59, $now);
cp_check($record($first) === 204 && $record($first) === 429, 'row 12 60th accepted and 61st refused, outside seven days ignored');
// Fill other devices' daily rows; the last two calls exercise the real count-and-write boundary.
$p->beginTransaction();
for ($i = 0; $i < 1939; $i++) $seedFor($attemptFor($one, 2 + intdiv($i, 59)), 1, 1, $now);
$p->commit();
$fresh = $attemptFor($one, 1000);
$seedFor($fresh, 1, 3, gmdate('Y-m-d H:i:s', time() - 2 * 86400));
cp_check($record($fresh) === 204 && $record($attemptFor($one, 1001)) === 429, 'row 12 2000th accepted and 2001st refused within 24 hours');
$colliding = $attemptFor($another, 1);
cp_check(substr($first['dl'], 0, 6) === substr($colliding['dl'], 0, 6) && $record($colliding) === 204
    && $record($attemptFor($otherTenant, 1)) === 204, 'row 12 colliding key prefixes and other tenants have independent caps');
$check = $p->prepare('SELECT tenant_id,detail FROM audit_log WHERE detail LIKE ?');
$check->execute(['dl='.$attemptFor($otherTenant, 1)['dl'].' %']);
$written = $check->fetchAll();
cp_check(count($written) === 1 && (int)$written[0]['tenant_id'] === 2 && str_ends_with($written[0]['detail'], ' client=gamma'), 'row 12 write belongs to the resolved customer');
$off = $newKey(10);
$p->prepare('UPDATE enrollment_keys SET is_active=0 WHERE id=?')->execute([$off]);
$invalid = $attemptFor($off, 7);
cp_check($record($invalid) === 401, 'row 12 disabled key cannot emit a beacon');
$p->prepare('UPDATE enrollment_keys SET is_active=1, expires_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE id=?')->execute([$off]);
cp_check($record($invalid) === 401, 'row 12 expired key cannot emit a beacon');
$p->exec("UPDATE tenants SET status='suspended' WHERE id=2");
cp_check($record($attemptFor($otherTenant, 3)) === 401, 'row 12 suspended tenant cannot emit a beacon');
$owner = mp_if_owner($invalid);
$owner['key_valid'] = false;
$refusal = ['phase'=>'exchange', 'result'=>'refused'];
for ($i = 1; $i <= 20; ++$i) {
    cp_check(mp_if_record($attemptFor($off, $i), $owner, 'installer_enrollment_check', $refusal) === 204, 'row 12 invalid-key refusal under cap');
}
cp_check(mp_if_record($attemptFor($off, 30), $owner, 'installer_enrollment_check', $refusal) === 429, 'row 12 21st invalid-key refusal suppressed');
$check->execute(['dl='.substr($invalid['dl'],0,6).'__________ kid='.$off.' %']);
cp_check(count($check->fetchAll()) === 20, 'row 12 invalid beacon and over-budget refusal wrote no audit row');
echo "PASS S5 MySQL agent funnel caps and tenant ownership\n";
