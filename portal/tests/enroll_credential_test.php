<?php
/** S5b wire vectors and decisions. No portal configuration or database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
// Exercise the real pure tenant gate in isolation. Its normal bootstrap loads site configuration.
$fixture = sys_get_temp_dir() . '/mp-credential-pure-' . bin2hex(random_bytes(8));
if (!mkdir($fixture, 0700)) throw new RuntimeException('Cannot create the pure fixture');
register_shutdown_function(static function () use ($fixture): void {
    foreach (['tenancy.php', 'bootstrap.php'] as $file) if (is_file($fixture . '/' . $file)) unlink($fixture . '/' . $file);
    rmdir($fixture);
});
if (!copy(__DIR__ . '/../lib/tenancy.php', $fixture . '/tenancy.php')
    || file_put_contents($fixture . '/bootstrap.php', '<?php') === false) throw new RuntimeException('Cannot prepare the pure fixture');
require_once $fixture . '/tenancy.php';
require_once __DIR__ . '/../lib/enroll_credential.php';

function ec_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException($name);
}

$key = str_repeat('ab', 32);
$token = mp_et_make(str_repeat('S5-fixture/', 4), 71);
$fp = '4ce4190a37c9adc7c2d44e8e3db3cf1b';
foreach ([[$key, '2c9364bbe7942e52524e71e9c409a461'], [$token, $fp]] as [$value, $expected]) {
    ec_check(mp_ec_fingerprint($value) === $expected && mp_ec_fingerprint(strtoupper($value)) === $expected,
        'S5b row 3 fixed labelled SHA-256 vector and case folding');
    foreach ([$value, 'milepost/enroll-credential/v1' . $value, "milepost/enroll-credential/v2\0" . $value] as $wrong) {
        ec_check(substr(hash('sha256', $wrong), 0, 32) !== $expected, 'S5b row 3 label and NUL separator');
    }
}
$record = ['enroll_cred_kind' => 'token', 'enroll_cred_fp' => $fp];
$empty = ['enroll_cred_kind' => null, 'enroll_cred_fp' => null];
ec_check(mp_ec_state([], $fp, $token) === 'off', 'S5b row 7 missing columns disable refresh');
foreach ([1, '1', null, true, [], [$fp], new stdClass(), '', strtoupper($fp), substr($fp, 1), $fp . '0',
          str_repeat('z', 32), $fp . "\n", ' ' . $fp] as $bad) {
    foreach ([$record, $empty] as $agent) {
        ec_check(mp_ec_state($agent, $bad, null) === 'off', 'S5b row 3 malformed proof cannot trigger a rotation or an offer');
    }
}
ec_check(mp_ec_state($empty, $fp, null) === 'unrecorded', 'S5b row 7 present NULL requests ordinary rotation');
ec_check(mp_ec_state($record, str_repeat('0', 32), $token) === 'other', 'S5b row 3 wrong fingerprint');
ec_check(mp_ec_state(['enroll_cred_kind' => 'token'], $fp, $token) === 'other', 'S5b row 3 incomplete record');
foreach (['key', 'unknown'] as $kind) {
    foreach ([$token, $key, null] as $current) {
        ec_check(mp_ec_state(['enroll_cred_kind' => $kind] + $record, $fp, $current) === 'other', 'S5b row 4 key and unknown kinds');
    }
}
ec_check(mp_ec_state($record, $fp, null) === 'current', 'S5b row 3 no current mint yields no offer');
ec_check(mp_ec_state($record, $fp, strtoupper($token)) === 'current', 'S5b row 3 current token');
ec_check(mp_ec_state($record, $fp, $token . 'x') === 'stale', 'S5b row 3 recorded proof and changed token');

$agent = ['tenant_id' => 7, 'client_id' => 20];
$now = 1800000000;
$link = ['client_tenant_id' => '7', 'tenant_status' => 'active', 'client_id' => '20',
    'is_active' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', $now)];
ec_check(mp_ec_link_ok($agent, $link, $now), 'S5b row 2 active link at the exact expiry boundary');
foreach ([['client_tenant_id' => 8], ['client_tenant_id' => null], ['tenant_status' => 'suspended'],
          ['client_id' => 21], ['client_id' => 0], ['client_id' => null]] as $change) {
    ec_check(!mp_ec_link_ok($agent, $change + $link, $now), 'S5b row 1 tenant and customer must match');
}
foreach ([['client_id' => null], ['client_id' => 0], ['tenant_id' => 8]] as $change) {
    ec_check(!mp_ec_link_ok($change + $agent, $link, $now), 'S5b row 1 computer without matching ownership');
}
foreach ([null, ['is_active' => 0] + $link, ['expires_at' => 'not-a-date'] + $link,
          ['expires_at' => gmdate('Y-m-d H:i:s', $now - 1)] + $link] as $invalid) {
    ec_check(!mp_ec_link_ok($agent, $invalid, $now), 'S5b row 2 deleted, off or expired link');
}
$cutoffNow = gmmktime(12, 34, 56, 2, 29, 2024);
foreach ([
    'missing cutoff' => null, 'empty cutoff' => '', 'non-string cutoff' => 123,
    'array cutoff' => [], 'short date' => '2024-2-29 12:34:56', 'time zone suffix' => '2024-02-29 12:34:56Z',
    'ISO separator' => '2024-02-29T12:34:56', 'trailing newline' => "2024-02-29 12:34:56\n",
    'embedded NUL' => "2024-02-29\0 12:34:56", 'year zero' => '0000-01-01 00:00:00',
    'impossible date' => '2023-02-29 12:34:56', 'impossible time' => '2024-02-28 24:00:00',
    'future cutoff' => '2024-02-29 12:34:57',
] as $case => $value) {
    ec_check(mp_ec_cutoff($value, $cutoffNow) === null, 'S5b 12.4 cutoff rejects ' . $case);
}
foreach (['2024-02-29 12:34:56', '2024-02-28 23:59:59'] as $utc) {
    ec_check(mp_ec_cutoff($utc, $cutoffNow) === $utc, 'S5b 12.4 real UTC cutoff through the current second');
}
echo "PASS S5b credential fingerprints, states, link ownership and UTC cutoffs\n";
