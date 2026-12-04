<?php
/** P1 portal contracts on synthetic inputs and a private core-package fixture. No database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/agent_update_core_fixture.php';

// Load the real library and its dependencies in a private tree with an in-memory config accessor.
$root = core_test_root();
core_test_put($root . '/lib/bootstrap.php', "<?php\n");
foreach (['lan_install', 'windows_package', 'installer_delivery', 'agent_modules', 'lan_deploy', 'tenancy'] as $lib) {
    if (!copy(__DIR__ . "/../lib/$lib.php", "$root/lib/$lib.php")) throw new RuntimeException("Missing fixture library: $lib");
}
require_once $root . '/lib/lan_install.php';

function cfg(string $key, $default = null)
{
    return $GLOBALS['li_test_config'][$key] ?? $default;
}

final class LiTestFailure extends RuntimeException {}

function li_expect(bool $ok, string $description): void
{
    if (!$ok) throw new LiTestFailure($description);
}

function li_case(string $name, callable $test): void
{
    global $failed;
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $failed++;
        // Only our own assertions and the scaffold message are safe to print.
        $why = $error instanceof LiTestFailure || ($error instanceof LogicException && $error->getMessage() === 'not implemented')
            ? $error->getMessage() : get_class($error);
        fwrite(STDERR, "FAIL $name ($why)\n");
    }
}

$failed = 0;
$pin = ['catalog_sha256' => hash('sha256', 'catalog fixture'), 'sha256' => hash('sha256', 'core fixture'),
    'bytes' => 12, 'version' => '1.30.0'];
$base = 'https://portal.example.test/milepost';

li_case('method selection', static function (): void {
    foreach ([[], ['lan_deploy' => false], ['lan_deploy' => []]] as $config) {
        $GLOBALS['li_test_config'] = $config;
        li_expect(li_method() === 'legacy', 'missing or malformed configuration defaults to legacy');
    }
    foreach (['legacy', 'auto', 'v2', 'other', null, true, ['v2']] as $method) {
        $GLOBALS['li_test_config'] = ['lan_deploy' => ['method' => $method]];
        $expected = in_array($method, ['auto', 'v2'], true) ? $method : 'legacy';
        li_expect(li_method() === $expected, 'only the configured method values are accepted');
    }
});

li_case('core package pin', static function () use ($root): void {
    $catalog = core_test_catalog($root);
    $digest = core_test_pin($root, $catalog);
    $delivery = core_test_policy() + ['core_catalog_sha256' => $digest];
    $core = $catalog['packages']['core'];
    $expected = ['bytes' => $core['bytes'], 'catalog_sha256' => $digest, 'sha256' => $core['sha256'],
        'version' => $catalog['versions']['agent']];
    $streams = count(get_resources('stream'));
    $actual = li_package_pin($root, $delivery);
    li_expect(is_array($actual), 'published core has a pin');
    ksort($actual);
    li_expect($actual === $expected, 'the pin contains exactly the four verified values');
    li_expect(count(get_resources('stream')) === $streams, 'the verified handle is closed');
    li_expect(li_package_pin($root, []) === null, 'no configured publication');
    li_expect(li_package_pin($root, ['core_catalog_sha256' => str_repeat('0', 64)] + $delivery) === null, 'changed catalog');
    $path = "$root/installers/packages/{$catalog['source_commit']}/core/{$core['filename']}";
    core_test_put($path, str_repeat('x', $core['bytes']));
    li_expect(li_package_pin($root, $delivery) === null, 'changed MSI of the same size');
    unlink($path);
    li_expect(li_package_pin($root, $delivery) === null, 'missing MSI');
});

li_case('readiness', static function () use ($pin, $base): void {
    $key = bin2hex(random_bytes(32));
    li_expect(li_not_ready($pin, $key, $base) === null, 'verified package and configured portal are ready');
    foreach ([[null, $key, $base], [$pin, null, $base], [$pin, 'short', $base],
              [$pin, $key, 'http://portal.example.test'], [$pin, $key, $base . '?x=1']] as [$package, $secret, $url]) {
        $why = li_not_ready($package, $secret, $url);
        li_expect(is_string($why) && trim($why) !== '' && !str_contains($why, $key), 'unavailable inputs give a safe explanation');
    }
});

li_case('sender choice', static function (): void {
    $v2 = ['id' => 31];
    $legacy = ['id' => 32];
    foreach (['legacy', 'auto', 'v2'] as $method) {
        foreach ([[$v2, $legacy], [$v2, null], [null, $legacy], [null, null]] as [$newSender, $oldSender]) {
            $expected = match ($method) {
                'legacy' => $oldSender ? 'legacy' : 'none',
                'v2' => $newSender ? 'v2' : 'none',
                'auto' => $newSender ? 'v2' : ($oldSender ? 'legacy' : 'none'),
            };
            li_expect(li_choose_path($method, $newSender, $oldSender) === $expected, "$method sender availability");
        }
    }
});

$facts = ['client_id' => 8, 's24' => '192.0.2', 'node_ids' => [5, 17], 'deployment_id' => 42,
    'account' => ['mode' => 'stored', 'cred_ref' => 7], 'package_sha256' => $pin['sha256'], 'user_id' => 19];

li_case('malformed review verification', static function () use ($facts): void {
    $key = random_bytes(32);
    foreach (['', 'malformed'] as $bad) li_expect(!li_review_verify($key, $bad, $facts, 1800000000), 'invalid review');
});

li_case('review token and verification', static function () use ($facts): void {
    $key = random_bytes(32);
    $now = 1800000000;
    $token = li_review_token($key, $facts, $now);
    li_expect($token !== '' && li_review_verify($key, $token, $facts, $now + 599), 'unchanged review within ten minutes');
    li_expect(!li_review_verify($key, $token, $facts, $now + 601), 'default review lifetime');
    $short = li_review_token($key, $facts, $now, 30);
    li_expect(li_review_verify($key, $short, $facts, $now + 29) && !li_review_verify($key, $short, $facts, $now + 31),
        'explicit review lifetime');
    $tampered = ($token[0] === 'A' ? 'B' : 'A') . substr($token, 1);
    li_expect(!li_review_verify($key, $tampered, $facts, $now), 'tampered review');
    li_expect(!li_review_verify(random_bytes(32), $token, $facts, $now), 'different signing key');
    foreach (['client_id' => 9, 's24' => '198.51.100', 'node_ids' => [5, 18], 'deployment_id' => 43,
              'account' => ['mode' => 'stored', 'cred_ref' => 8], 'package_sha256' => hash('sha256', 'other core'),
              'user_id' => 20] as $field => $changed) {
        li_expect(!li_review_verify($key, $token, [$field => $changed] + $facts, $now), "changed $field");
    }
    li_expect(!li_review_verify($key, $token, ['account' => ['mode' => 'machine', 'cred_ref' => null]] + $facts, $now),
        'changed account mode');
});

li_case('queued payload', static function () use ($pin, $base): void {
    li_expect(LI_MAX_TARGETS === 32, 'batch limit');
    $extra = array_fill_keys(['password', 'token', 'ticket'], 'unused-' . bin2hex(random_bytes(6)));
    $first = ['ip' => '192.0.2.1', 'mac' => '02:00:00:00:00:01', 'name' => 'fixture-one'];
    $targets = [$first + $extra, $first, ['ip' => '2001:db8::1'], ['ip' => '192.0.2.999'], ['ip' => 'fixture.invalid']];
    $ips = [$first['ip']];
    for ($i = 2; $i <= 35; $i++) {
        $targets[] = ['ip' => "192.0.2.$i", 'mac' => null, 'name' => null];
        $ips[] = "192.0.2.$i";
    }
    $expectedPin = $pin;
    ksort($expectedPin);
    foreach (['stored' => 7, 'once' => null, 'machine' => null] as $mode => $ref) {
        $account = ['mode' => $mode, 'cred_ref' => $ref];
        $wire = li_build_payload(42, $targets, $pin + $extra, $base, $account + $extra);
        $job = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);
        li_expect(($job['deployment_id'] ?? null) === 42, 'deployment reference');
        li_expect(array_column($job['targets'], 'ip') === array_slice($ips, 0, 32), 'distinct IPv4 targets up to the limit');
        li_expect(count($job['targets']) === 32 && $job['targets'][0]['mac'] === $first['mac']
            && $job['targets'][0]['name'] === $first['name'], 'discovery facts preserved');
        li_expect(($job['account']['mode'] ?? null) === $mode && ($job['account']['cred_ref'] ?? null) === $ref, 'account selection');
        // The plan names the pin fields but does not prescribe a wrapper key.
        $hasPin = false;
        foreach (array_merge([$job], array_values($job)) as $value) {
            if (!is_array($value)) continue;
            $fields = array_intersect_key($value, $pin);
            ksort($fields);
            if ($fields === $expectedPin) $hasPin = true;
        }
        li_expect($hasPin && in_array($base, $job, true), 'verified package pin and portal address');
        foreach ($extra as $key => $marker) {
            li_expect(stripos($wire, $key) === false && !str_contains($wire, $marker), 'no sensitive input fields or values');
        }
    }
});

li_case('progress states', static function (): void {
    $active = ['queued', 'checking', 'copying', 'starting', 'installing'];
    $terminal = ['installed', 'failed', 'skipped'];
    li_expect(LI_STATES === array_merge($active, $terminal), 'fixed progress states');
    foreach ($active as $i => $from) {
        foreach ($active as $j => $to) {
            if ($i !== $j) li_expect(li_state_can_move($from, $to) === ($i < $j), "$from to $to");
        }
    }
    li_expect(li_state_can_move('checking', 'skipped') && li_state_can_move('copying', 'failed'), 'early final reports');
    li_expect(li_state_can_move('installing', 'installed') && li_state_can_move('queued', 'installed'), 'success even if progress posts were lost');
    foreach ($terminal as $from) {
        foreach (LI_STATES as $to) {
            if ($from !== $to) li_expect(!li_state_can_move($from, $to), "final $from to $to");
        }
    }
    li_expect(!li_state_can_move('unknown', 'installed') && !li_state_can_move('queued', 'unknown'), 'unknown states');
});

li_case('reason codes and text', static function (): void {
    $reasons = ['smb_unreachable', 'mac_changed', 'outside_subnet', 'auth_failed', 'auth_local_account_filtered',
        'task_service_blocked', 'task_create_failed', 'copy_failed', 'msi_exit', 'msi_busy', 'timeout', 'budget',
        'package_untrusted', 'package_revocation_offline', 'package_changed'];
    $actual = LI_REASONS;
    sort($actual);
    sort($reasons);
    li_expect($actual === $reasons, 'fixed reason vocabulary');
    foreach ($reasons as $reason) {
        $sentence = trim(li_reason_text($reason, null));
        li_expect($sentence !== '' && $sentence !== $reason && str_contains($sentence, ' '), "readable text for $reason");
    }
    li_expect(str_contains(li_reason_text('msi_exit', 1603), '1603'), 'Windows Installer exit code in the explanation');
});

li_case('final result parsing', static function (): void {
    foreach (['', '{', 'null', '{"targets":false}'] as $bad) li_expect(li_parse_final($bad) === [], 'malformed result');
    // An unissued string matching the enrollment-token grammar exercises redaction without using a credential.
    $marker = 'k1-' . str_repeat('0', 26);
    $unused = 'unused-' . bin2hex(random_bytes(6));
    $first = ['ip' => '192.0.2.1', 'state' => 'failed', 'reason_code' => 'msi_exit', 'msi_exit' => 1603,
        'cleanup' => 'left', 'detail' => "fixture $marker " . str_repeat('x', 260)]
        + array_fill_keys(['password', 'token', 'ticket'], $unused);
    $rows = [$first, ['ip' => 'invalid-address'] + $first, ['ip' => '192.0.2.99', 'state' => 'invented'] + $first];
    for ($i = 2; $i <= 35; $i++) $rows[] = ['ip' => "192.0.2.$i"] + $first;
    $parsed = li_parse_final(json_encode(['targets' => $rows], JSON_THROW_ON_ERROR));
    li_expect(count($parsed) === LI_MAX_TARGETS, 'bounded final results');
    $byIp = [];
    foreach ($parsed as $key => $row) {
        $ip = $row['ip'] ?? $key;
        li_expect(is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'only IPv4 results');
        li_expect(in_array($row['state'], LI_STATES, true), 'only known states');
        $byIp[$ip] = $row;
    }
    $result = $byIp[$first['ip']] ?? [];
    li_expect(($result['state'] ?? '') === 'failed' && ($result['reason_code'] ?? '') === 'msi_exit'
        && ($result['msi_exit'] ?? null) === 1603 && ($result['cleanup'] ?? '') === 'left', 'per-target final facts');
    li_expect(str_contains($result['detail'], 'fixture') && strlen($result['detail']) <= 200, 'safe bounded detail');
    $encoded = json_encode($parsed, JSON_THROW_ON_ERROR);
    li_expect(!str_contains($encoded, $marker) && !str_contains($encoded, $unused), 'redacted result with no extra fields');
});

li_case('enrollment verdict', static function (): void {
    $finish = 1800000000;
    $target = ['state' => 'installed', 'finished_at' => gmdate('Y-m-d H:i:s', $finish), 'detail' => 'fixture'];
    li_expect(li_target_verdict([], null, $finish)['state'] === 'none', 'no target');
    foreach (['queued' => 'queued', 'checking' => 'running', 'copying' => 'running', 'starting' => 'running',
              'installing' => 'running', 'failed' => 'not_installed', 'skipped' => 'not_installed'] as $state => $verdict) {
        li_expect(li_target_verdict(['state' => $state] + $target, $finish, $finish)['state'] === $verdict, $state);
    }
    li_expect(li_target_verdict($target, $finish, $finish)['state'] === 'enrolled', 'enrollment at finish counts');
    li_expect(li_target_verdict($target, $finish + 1, $finish + 2)['state'] === 'enrolled', 'later enrollment counts');
    li_expect(li_target_verdict($target, $finish - 1, $finish + 3600)['state'] === 'installed_waiting', 'stale enrollment at grace boundary');
    li_expect(li_target_verdict($target, null, $finish + 3601)['state'] === 'never_enrolled', 'default grace elapsed');
    li_expect(li_target_verdict($target, null, $finish + 3, 2)['state'] === 'never_enrolled', 'custom grace elapsed');
    li_expect(li_target_verdict(['finished_at' => null] + $target, $finish, $finish)['state'] === 'not_installed', 'missing finish time');
});

exit($failed === 0 ? 0 : 1);
