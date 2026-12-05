<?php
/** P1 portal contracts on synthetic inputs and a private core-package fixture. No database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/agent_update_core_fixture.php';

// Load the real library and its dependencies in a private tree with an in-memory config accessor.
$root = core_test_root();
core_test_put($root . '/lib/bootstrap.php', "<?php\n");
foreach (['lan_install', 'windows_package', 'installer_delivery', 'agent_modules', 'endpoint_shell_policy', 'lan_deploy', 'tenancy'] as $lib) {
    if (!copy(__DIR__ . "/../lib/$lib.php", "$root/lib/$lib.php")) throw new RuntimeException("Missing fixture library: $lib");
}
ob_start();
require_once $root . '/lib/lan_install.php';
$includeOutput = ob_get_clean();

function cfg(string $key, $default = null)
{
    return $GLOBALS['li_test_config'][$key] ?? $default;
}

final class LiTestFailure extends RuntimeException {}

function li_expect(bool $ok, string $description): void
{
    if (!$ok) throw new LiTestFailure($description);
}

function li_expect_invalid(callable $call, string $description): void
{
    try {
        $call();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new LiTestFailure($description);
}

function li_case(string $name, callable $test): void
{
    global $failed;
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $failed++;
        // Unexpected exceptions can contain input or local paths.
        $why = $error instanceof LiTestFailure ? $error->getMessage() : get_class($error);
        fwrite(STDERR, "FAIL $name ($why)\n");
    }
}

$failed = 0;
$pin = ['catalog_sha256' => hash('sha256', 'catalog fixture'), 'sha256' => hash('sha256', 'core fixture'),
    'bytes' => 12, 'version' => '1.30.0'];
$base = 'https://portal.example.test/milepost';

li_case('including the library leaves portal initialization to its caller', static function () use ($root, $includeOutput): void {
    li_expect($includeOutput === '', 'include emitted no output');
    li_expect(!in_array(realpath($root . '/lib/bootstrap.php'), get_included_files(), true), 'bootstrap did not run');
});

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
    $marker = 'private-' . bin2hex(random_bytes(8));
    foreach (['https://' . $marker . '@portal.example.test', $base . '/' . $marker . '?query=1', $base . "\n"] as $url) {
        $why = li_not_ready($pin, $key, $url);
        li_expect(is_string($why) && !str_contains($why, $marker) && !str_contains($why, $key), 'URL diagnostics omit private input');
    }
    $why = li_not_ready(['version' => '/private/' . $marker] + $pin, $key, $base);
    li_expect(is_string($why) && !str_contains($why, $marker), 'package diagnostics omit paths');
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

li_case('review binds canonical integer facts, issue time and expiry', static function () use ($facts): void {
    $key = random_bytes(32);
    $now = 1800000000;
    $token = li_review_token($key, $facts, $now, 30);
    $expectedMac = hash_hmac('sha256', json_encode(['lan-install-review-v1', $now, $now + 30, $facts], JSON_THROW_ON_ERROR), $key);
    li_expect($token === 'li1.' . $now . '.' . ($now + 30) . '.' . $expectedMac, 'only issue time, expiry and the HMAC travel');
    $forged = substr($token, 0, -1) . (str_ends_with($token, '0') ? '1' : '0');
    li_expect(!li_review_verify($key, $forged, $facts, $now), 'well-formed token with a changed MAC');
    $equivalent = array_reverse($facts, true);
    foreach (['user_id', 'deployment_id', 'client_id'] as $id) $equivalent[$id] = (string)$equivalent[$id];
    $equivalent['node_ids'] = ['17', 5, 17, '5'];
    $equivalent['account'] = ['cred_ref' => '7', 'mode' => 'stored'];
    li_expect(li_review_verify($key, $token, $equivalent, $now), 'key order, node order, duplicates and canonical decimal IDs');
    li_expect($token === li_review_token($key, $equivalent, $now, 30), 'equivalent reviews sign identically');
    foreach (['08', '+8', '8.0', ' 8', str_repeat('9', 30), 8.0, true, 0, -8, []] as $invalid) {
        $bad = ['client_id' => $invalid] + $facts;
        li_expect_invalid(fn() => li_review_token($key, $bad, $now), 'ambiguous or invalid integer rejected at issue');
        li_expect(!li_review_verify($key, $token, $bad, $now), 'invalid fact rejected at verification');
    }
    foreach (['node_ids' => [5, []], 'account' => ['mode' => []], 's24' => [], 'package_sha256' => null] as $field => $bad) {
        li_expect(!li_review_verify($key, $token, [$field => $bad] + $facts, $now), 'malformed nested review fact');
    }
    foreach (['', random_bytes(31)] as $weak) {
        li_expect_invalid(fn() => li_review_token($weak, $facts, $now), 'short review subkey refused');
        li_expect(!li_review_verify($weak, $token, $facts, $now), 'short verification subkey refused');
    }
    li_expect(!li_review_verify($key, $token, $facts, $now - 1), 'review not valid before issue');
    li_expect(!li_review_verify($key, $token, $facts, $now + 30), 'expiry is exclusive');
    $minimum = li_review_token($key, $facts, $now, 0);
    li_expect(li_review_verify($key, $minimum, $facts, $now) && !li_review_verify($key, $minimum, $facts, $now + 1),
        'minimum lifetime is one second');
    $maximum = li_review_token($key, $facts, $now, 900);
    li_expect(li_review_verify($key, $maximum, $facts, $now + 599) && !li_review_verify($key, $maximum, $facts, $now + 600),
        'maximum lifetime is ten minutes');
    $changedTime = str_replace((string)($now + 30), (string)($now + 60), $token);
    li_expect($changedTime !== $token && !li_review_verify($key, $changedTime, $facts, $now), 'altering expiry invalidates the MAC');
    $changedIssue = str_replace((string)$now, (string)($now - 1), $token);
    li_expect($changedIssue !== $token && !li_review_verify($key, $changedIssue, $facts, $now - 1), 'altering issue time invalidates the MAC');
    li_expect(!str_contains($token, $key) && !str_contains($token, $facts['package_sha256']) && !str_contains($token, $facts['s24']),
        'the review carries no key or fact payload');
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

li_case('queue rejects inconsistent accounts, package pins, URLs and empty batches', static function () use ($pin, $base): void {
    $target = [['ip' => '192.0.2.11']];
    $once = ['mode' => 'once'];
    foreach ([[], ['mode' => 'other'], ['mode' => 'stored'], ['mode' => 'stored', 'cred_ref' => null]] as $account) {
        li_expect_invalid(fn() => li_build_payload(1, $target, $pin, $base, $account), 'missing or unknown account choice');
    }
    foreach ([0, -1, '7', true, 1.5] as $ref) {
        li_expect_invalid(fn() => li_build_payload(1, $target, $pin, $base, ['mode' => 'stored', 'cred_ref' => $ref]),
            'stored reference must be a positive integer');
    }
    foreach (['once', 'machine'] as $mode) foreach ([0, 7, '7'] as $ref) {
        li_expect_invalid(fn() => li_build_payload(1, $target, $pin, $base, ['mode' => $mode, 'cred_ref' => $ref]),
            'only a stored account carries a reference');
    }
    foreach (array_keys($pin) as $field) {
        $missing = $pin;
        unset($missing[$field]);
        li_expect_invalid(fn() => li_build_payload(1, $target, $missing, $base, $once), 'all package fields are required');
    }
    foreach (['catalog_sha256', 'sha256'] as $field) foreach ([str_repeat('F', 64), str_repeat('g', 64), str_repeat('1', 63)] as $digest) {
        li_expect_invalid(fn() => li_build_payload(1, $target, [$field => $digest] + $pin, $base, $once), 'strict lowercase SHA-256');
    }
    foreach ([['bytes' => 0], ['bytes' => -2], ['bytes' => '12'], ['version' => ''], ['version' => []], ['version' => 'not-a-version']] as $bad) {
        li_expect_invalid(fn() => li_build_payload(1, $target, $bad + $pin, $base, $once), 'malformed package field');
    }
    foreach (['http://portal.example.test', 'https://example@portal.example.test', $base . '?q=1', $base . "\n"] as $url) {
        li_expect_invalid(fn() => li_build_payload(1, $target, $pin, $url, $once), 'unsafe portal address');
    }
    foreach ([0, -1] as $id) li_expect_invalid(fn() => li_build_payload($id, $target, $pin, $base, $once), 'invalid deployment');
    foreach ([[], [null, ['ip' => []], ['ip' => '192.0.2.999'], ['ip' => '2001:db8::1']]] as $empty) {
        li_expect_invalid(fn() => li_build_payload(1, $empty, $pin, $base, $once), 'no valid distinct IPv4 targets');
    }
});

li_case('queue normalizes discovery data and emits only its wire fields', static function () use ($pin, $base): void {
    $targets = [
        ['ip' => '192.0.2.1', 'mac' => '02-ab-cd-ef-00-01', 'name' => " lab\0-\nα "],
        ['ip' => '192.0.2.1', 'name' => 'duplicate'],
        ['ip' => '192.0.2.2', 'mac' => '02abCDef0002', 'name' => str_repeat('é', 256)],
        ['ip' => '192.0.2.3', 'mac' => '02-ab:cd-ef-00-03', 'name' => []],
        ['ip' => '192.0.2.4', 'mac' => 'xyz02:ab:cd:ef:00:04', 'name' => "\0\n"],
        ['ip' => '192.0.2.5', 'mac' => [], 'name' => "\xff"],
        ['ip' => '192.0.2.6', 'name' => 'install_ticket=' . bin2hex(random_bytes(8))],
        ['ip' => '192.0.2.7', 'name' => "lab\npassword=" . bin2hex(random_bytes(8))],
    ];
    $job = json_decode(li_build_payload(1, $targets, $pin, $base, ['mode' => 'machine']), true, 16, JSON_THROW_ON_ERROR);
    $rows = $job['targets'];
    li_expect(count($rows) === 7 && $rows[0] === ['ip' => '192.0.2.1', 'mac' => '02:AB:CD:EF:00:01', 'name' => 'lab-α'],
        'first observation wins and its identifiers are normalized');
    li_expect($rows[1]['mac'] === '02:AB:CD:EF:00:02' && $rows[1]['name'] === str_repeat('é', 255),
        'compact MAC and host name column width');
    foreach (array_slice($rows, 2) as $row) {
        li_expect($row['mac'] === null && $row['name'] === null, 'invalid optional discovery data becomes null');
    }
    $keys = array_keys($job);
    sort($keys);
    li_expect($keys === ['account', 'base_url', 'deployment_id', 'package', 'targets'] && $job['base_url'] === $base,
        'only the five queue fields appear at the top level');
    li_expect($job['package'] == $pin && $job['account'] === ['mode' => 'machine', 'cred_ref' => null],
        'package and account have only their reviewed fields');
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
    foreach (LI_STATES as $state) li_expect(!li_state_can_move($state, $state), 'a repeated state does not advance');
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
    $unknown = li_reason_text('unexpected_fixture_code', null);
    li_expect($unknown === li_reason_text('<unused>', 1603) && !str_contains($unknown, 'unexpected_fixture_code')
        && preg_match('/^[A-Z].+ .+\.$/D', $unknown) === 1, 'unknown reasons share one readable sentence');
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

li_case('final results keep the first IP and only typed, bounded facts', static function (): void {
    $rows = [
        ['ip' => '192.0.2.1', 'state' => 'failed', 'reason_code' => 'unrecognized', 'msi_exit' => '1603', 'cleanup' => 'other'],
        ['ip' => '192.0.2.1', 'state' => 'installed', 'reason_code' => 'msi_busy', 'msi_exit' => 0, 'cleanup' => 'done'],
    ];
    foreach ([-1, 65536, true, [], 1603.5, 0, 65535] as $i => $exit) {
        $rows[] = ['ip' => '192.0.2.' . ($i + 2), 'state' => 'failed', 'reason_code' => [], 'msi_exit' => $exit,
            'cleanup' => $exit === 0 ? 'done' : [], 'detail' => ['unexpected']];
    }
    $rows[] = ['ip' => '192.0.2.90', 'state' => 'invalid'];
    $rows[] = ['ip' => '192.0.2.90', 'state' => 'installed'];
    $json = json_encode(['targets' => $rows], JSON_THROW_ON_ERROR);
    $parsed = li_parse_final($json);
    li_expect(count($parsed) === 8 && !isset($parsed['192.0.2.90']) && $parsed['192.0.2.1']['state'] === 'failed'
        && $parsed['192.0.2.1']['reason_code'] === null && $parsed['192.0.2.1']['cleanup'] === 'none',
        'duplicate IP, unknown reason and cleanup');
    foreach ([null, null, null, null, null, null, 0, 65535] as $i => $expectedExit) {
        $row = $parsed['192.0.2.' . ($i + 1)];
        li_expect($row['msi_exit'] === $expectedExit && $row['cleanup'] === ($expectedExit === 0 ? 'done' : 'none'),
            'typed exit code and cleanup enum');
    }
    li_expect(li_parse_final(str_pad($json, 65536)) === $parsed && li_parse_final(str_pad($json, 65537)) === [],
        '64 KiB input limit applies before parsing');
    foreach (['{"targets":{"0":{"ip":"192.0.2.1","state":"installed"}}}', '["unexpected"]', '{"targets":[null,[],42]}', "\xff"] as $bad) {
        li_expect(li_parse_final($bad) === [], 'hostile JSON shape');
    }
});

li_case('final detail is redacted before the UTF-8 byte limit', static function (): void {
    $parse = static function (string $detail): string {
        $json = json_encode(['targets' => [['ip' => '192.0.2.1', 'state' => 'failed', 'detail' => $detail]]], JSON_THROW_ON_ERROR);
        return li_parse_final($json)['192.0.2.1']['detail'];
    };
    $prefix = str_repeat('x', 198);
    li_expect($parse($prefix . '€z') === $prefix && $parse($prefix . 'éz') === $prefix . 'é', 'whole UTF-8 characters fit in 200 bytes');
    $marker = 'unused-' . bin2hex(random_bytes(8));
    foreach (['password=' . $marker, '"token":"' . $marker . '"', 'install_ticket=' . $marker, 'Authorization: Bearer ' . $marker] as $sensitive) {
        li_expect(!str_contains($parse('fixture ' . $sensitive), $marker), 'labeled private data is removed');
    }
    $tokenShape = 'k1-' . str_repeat('0', 26);
    $detail = $parse(str_repeat('x', 180) . ' ' . $tokenShape);
    li_expect(!str_contains($detail, substr($tokenShape, 0, 12)), 'redaction sees the complete value across the cut');
    $ticketShape = 'eyJ' . str_repeat('A', 50) . '.' . str_repeat('B', 43);
    li_expect(!str_contains($parse('fixture ' . $ticketShape), substr($ticketShape, 0, 20)), 'unissued ticket-shaped text redacted');
    $reviewShape = 'li1.100.130.' . str_repeat('0', 64);
    li_expect(!str_contains($parse('fixture ' . $reviewShape), substr($reviewShape, 0, 20)), 'unissued review-shaped text redacted');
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

li_case('verdict arrays match the existing deploy contract', static function () use ($root): void {
    require_once $root . '/lib/lan_deploy.php';
    $ip = '192.0.2.1';
    $finish = 1800000000;
    $utc = gmdate('Y-m-d H:i:s', $finish);
    li_expect(li_target_verdict([], null, $finish) === ld_deploy_verdict(null, $ip, null, $finish), 'missing row shape');
    foreach (['queued' => 'queued', 'checking' => 'running', 'copying' => 'running', 'starting' => 'running', 'installing' => 'running'] as $state => $old) {
        li_expect(li_target_verdict(['state' => $state], null, $finish) === ld_deploy_verdict(['status' => $old], $ip, null, $finish),
            'in-progress shape');
    }
    foreach ([
        ['failed', 'auth_failed', 'auth failed'], ['failed', 'auth_local_account_filtered', 'auth failed'],
        ['failed', 'smb_unreachable', 'smb unreachable'], ['failed', 'msi_exit', 'msiexec exit 1603'],
        ['skipped', 'mac_changed', 'skipped'], ['installed', null, 'installed (exit 0)'],
    ] as [$state, $reason, $detail]) {
        foreach ([$utc, null, 'invalid'] as $at) {
            $row = ['state' => $state, 'reason_code' => $reason, 'detail' => $detail, 'finished_at' => $at];
            $job = ['status' => 'done', 'output' => "$ip: $detail", 'finished_at' => $at];
            foreach ([[$finish, $finish], [$finish + 1, $finish + 2], [$finish - 1, $finish + 3600], [null, $finish + 3601]] as [$enrolled, $now]) {
                li_expect(li_target_verdict($row, $enrolled, $now) === ld_deploy_verdict($job, $ip, $enrolled, $now),
                    'terminal verdict has exactly the legacy keys, values and units');
            }
        }
    }
    li_expect(li_target_verdict(['state' => 'invalid'], null, $finish) === ld_deploy_verdict(['status' => 'done'], $ip, null, $finish),
        'unrecognized result shape');
});

exit($failed === 0 ? 0 : 1);
