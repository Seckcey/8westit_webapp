<?php
/** Hermetic process contract for the real publish, owner-withdrawal, and confirmed-upgrade POST controllers. */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';   // the real page head and tabs, for the render stand-in

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$pass = 0; $fail = 0;
function slm(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "  ok  $name\n"; } else { $fail++; echo "FAIL  $name\n"; } }
function slm_names(array $run): array {
    return array_map(static fn (array $event): string => (string)($event['name'] ?? ''), $run['meta']['events'] ?? []);
}
function slm_event(array $run, string $name): ?array {
    foreach ($run['meta']['events'] ?? [] as $event) if (($event['name'] ?? null) === $name) return $event;
    return null;
}

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-community-management-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/public', 0700, true) || !mkdir($root . '/portal/lib', 0700, true)) {
    fwrite(STDERR, "fixture create failed\n"); exit(2);
}
register_shutdown_function(static function () use ($root, $parent): void {
    $real = realpath($root);
    if ($real === false
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $parent) . '/')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($real);
});
$portal = dirname(__DIR__);
foreach (['script_library_publish.php', 'script_library_withdraw.php', 'script_library_upgrade.php'] as $file) {
    if (!copy($portal . '/public/' . $file, $root . '/portal/public/' . $file)) {
        fwrite(STDERR, "fixture route copy failed\n"); exit(2);
    }
}

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
function slm_fixture_event(string $name, array $detail = []): void { $GLOBALS['slm_events'][] = ['name' => $name, 'detail' => $detail]; }
function enforce_https(): void { slm_fixture_event('https'); }
function require_admin(?string $returnTo = null): array {
    slm_fixture_event('admin');
    return ['id' => ($GLOBALS['slm_scenario'] ?? '') === 'actor_invalid' ? 0 : 19, 'role' => 'admin'];
}
function security_headers(): void { slm_fixture_event('security_headers'); }
function csrf_check(): void {
    if (($GLOBALS['slm_scenario'] ?? '') === 'bad_csrf') { slm_fixture_event('csrf_refused'); http_response_code(403); exit('Invalid CSRF token.'); }
    slm_fixture_event('csrf');
}
function cfg(string $key, $default = null) {
    slm_fixture_event('cfg');
    return ['publish_enabled' => $GLOBALS['slm_gate'] ?? true, 'upgrade_enabled' => $GLOBALS['slm_gate'] ?? true];
}
function tenant_require(): int {
    slm_fixture_event('tenant');
    if (($GLOBALS['slm_scenario'] ?? '') === 'tenant_refused') throw new RuntimeException('fixture tenant refusal');
    return 7;
}
function db(): object { slm_fixture_event('db', ['session_status' => session_status()]); return (object)['fixture' => true]; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void {
    slm_fixture_event('layout_header', ['title' => $title, 'sensitive' => $sensitiveResponse]); echo '<main>';
}
function layout_footer(bool $sensitiveResponse = false): void { slm_fixture_event('layout_footer'); echo '</main>'; }
PHP . "\n" . page_head_source();   // the page head and its row of tabs, exactly as lib/render.php prints them
$surfaceStub = <<<'PHP'
<?php
declare(strict_types=1);
function slm_base_request(array $post, string $action, bool $withReason): array {
    $expected = $withReason ? ['action', 'csrf', 'reason_code', 'review_token'] : ['action', 'csrf', 'review_token'];
    $keys = array_keys($post); sort($keys, SORT_STRING);
    if ($keys !== $expected || ($post['action'] ?? null) !== $action
        || !is_string($post['csrf'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $post['csrf']) !== 1
        || !is_string($post['review_token'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $post['review_token']) !== 1) {
        return ['ok' => false, 'reason' => 'invalid_request'];
    }
    if ($withReason && mp_script_library_withdraw_reason((string)($post['reason_code'] ?? '')) === null) {
        return ['ok' => false, 'reason' => 'invalid_request'];
    }
    return ['ok' => true, 'action' => $action, 'review_token' => $post['review_token']]
        + ($withReason ? ['reason_code' => $post['reason_code']] : []);
}
function mp_script_library_publish_request(array $post, ?string $rawBody = null): array {
    slm_fixture_event('publish_parser', ['raw' => $rawBody]); return slm_base_request($post, 'publish', false);
}
function mp_script_library_withdraw_request(array $post, ?string $rawBody = null): array {
    slm_fixture_event('withdraw_parser', ['raw' => $rawBody]); return slm_base_request($post, 'withdraw', true);
}
function mp_script_library_upgrade_request(array $post, ?string $rawBody = null): array {
    slm_fixture_event('upgrade_parser', ['raw' => $rawBody]);
    $expected = ['action', 'confirm', 'csrf', 'review_token']; $keys = array_keys($post); sort($keys, SORT_STRING);
    if ($keys !== $expected || ($post['action'] ?? null) !== 'upgrade' || ($post['confirm'] ?? null) !== 'replace'
        || !is_string($post['csrf'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $post['csrf']) !== 1
        || !is_string($post['review_token'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $post['review_token']) !== 1) {
        return ['ok' => false, 'reason' => 'invalid_request'];
    }
    return ['ok' => true, 'action' => 'upgrade', 'confirmed' => true, 'review_token' => $post['review_token']];
}
function mp_script_library_publish_enabled($config): bool {
    $enabled = is_array($config) && ($config['publish_enabled'] ?? null) === true;
    slm_fixture_event('publish_gate', ['enabled' => $enabled]); return $enabled;
}
function mp_script_library_upgrade_enabled($config): bool {
    $enabled = is_array($config) && ($config['upgrade_enabled'] ?? null) === true;
    slm_fixture_event('upgrade_gate', ['enabled' => $enabled]); return $enabled;
}
function mp_script_library_withdraw_reason(string $code): ?string {
    return ['safety_concern' => 'Withdrawn because of a safety concern.',
        'incorrect_behavior' => 'Withdrawn because the script behaved incorrectly.',
        'superseded' => 'Withdrawn because a newer publication replaces it.',
        'no_longer_supported' => 'Withdrawn because the publisher no longer supports it.'][$code] ?? null;
}
PHP;
$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_positive_id($value): ?int { return is_int($value) && $value > 0 ? $value : null; }
function mp_community_publish($pdo, int $sourceId, int $actorId, string $fingerprint): array {
    slm_fixture_event('publish_store', compact('sourceId', 'actorId', 'fingerprint') + [
        'post_keys' => array_keys($_POST), 'session_status' => session_status(),
    ]);
    if (($GLOBALS['slm_scenario'] ?? '') === 'store_throw') throw new RuntimeException('PRIVATE_STORE_EXCEPTION');
    return ['ok' => (bool)($GLOBALS['slm_store_ok'] ?? true), 'reason' => (string)($GLOBALS['slm_store_reason'] ?? 'published')];
}
function mp_community_withdraw($pdo, $publicationId, int $actorId, string $revision, string $reason): array {
    slm_fixture_event('withdraw_store', compact('publicationId', 'actorId', 'revision', 'reason') + [
        'post_keys' => array_keys($_POST), 'session_status' => session_status(),
    ]);
    if (($GLOBALS['slm_scenario'] ?? '') === 'store_throw') throw new RuntimeException('PRIVATE_STORE_EXCEPTION');
    return ['ok' => (bool)($GLOBALS['slm_store_ok'] ?? true), 'reason' => (string)($GLOBALS['slm_store_reason'] ?? 'withdrawn')];
}
function mp_community_upgrade(
    $pdo,
    int $scriptId,
    $publicationId,
    int $actorId,
    string $localFingerprint,
    string $revision,
    bool $confirmed
): array {
    slm_fixture_event('upgrade_store', compact(
        'scriptId', 'publicationId', 'actorId', 'localFingerprint', 'revision', 'confirmed'
    ) + ['post_keys' => array_keys($_POST), 'session_status' => session_status()]);
    if (($GLOBALS['slm_scenario'] ?? '') === 'store_throw') throw new RuntimeException('PRIVATE_STORE_EXCEPTION');
    return ['ok' => (bool)($GLOBALS['slm_store_ok'] ?? true),
        'reason' => (string)($GLOBALS['slm_store_reason'] ?? 'upgraded')];
}
PHP;
$tokenStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_review_token_consume(array &$session, string $token, int $tenantId, int $userId, string $action, int $now): array {
    slm_fixture_event('consume', compact('tenantId', 'userId', 'action') + ['token_shape' => preg_match('/^[0-9a-f]{64}$/D', $token) === 1]);
    $session['burned'] = true;
    if (($GLOBALS['slm_scenario'] ?? '') === 'bad_token') return ['ok' => false, 'reason' => 'review_required'];
    if ($action === 'publish') $binding = ['tenant_id' => 7, 'uid' => 19, 'action' => 'publish',
        'source_script_id' => 42, 'source_fingerprint' => str_repeat('d', 64)];
    elseif ($action === 'withdraw') $binding = ['tenant_id' => 7, 'uid' => 19, 'action' => 'withdraw',
        'publication_id' => '18446744073709551615', 'catalog_revision' => str_repeat('e', 64)];
    else $binding = ['tenant_id' => 7, 'uid' => 19, 'action' => 'upgrade', 'local_script_id' => 55,
        'publication_id' => '18446744073709551614', 'local_fingerprint' => str_repeat('f', 64),
        'catalog_revision' => str_repeat('c', 64)];
    if (($GLOBALS['slm_scenario'] ?? '') === 'bad_binding') $binding['extra'] = 'bad';
    return ['ok' => true, 'reason' => 'consumed', 'binding' => $binding];
}
function mp_community_review_token_exact_keys(array $value, array $expected): bool {
    $actual = array_keys($value); sort($actual, SORT_STRING); sort($expected, SORT_STRING); return $actual === $expected;
}
function mp_community_review_token_normalize_evidence(string $action, array $evidence): ?array {
    if ($action === 'publish') return is_int($evidence['source_script_id'] ?? null)
        && preg_match('/^[0-9a-f]{64}$/D', (string)($evidence['source_fingerprint'] ?? '')) === 1 ? $evidence : null;
    if ($action === 'withdraw') return is_string($evidence['publication_id'] ?? null)
        && preg_match('/^[1-9][0-9]{0,19}$/D', $evidence['publication_id']) === 1
        && preg_match('/^[0-9a-f]{64}$/D', (string)($evidence['catalog_revision'] ?? '')) === 1 ? $evidence : null;
    if ($action === 'upgrade') return is_int($evidence['local_script_id'] ?? null)
        && is_string($evidence['publication_id'] ?? null)
        && preg_match('/^[1-9][0-9]{0,19}$/D', $evidence['publication_id']) === 1
        && preg_match('/^[0-9a-f]{64}$/D', (string)($evidence['local_fingerprint'] ?? '')) === 1
        && preg_match('/^[0-9a-f]{64}$/D', (string)($evidence['catalog_revision'] ?? '')) === 1 ? $evidence : null;
    return null;
}
PHP;
foreach (['render.php' => $renderStub, 'script_library_surface.php' => $surfaceStub,
    'script_community_store.php' => $storeStub, 'script_community_review_token.php' => $tokenStub] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) !== strlen($contents)) {
        fwrite(STDERR, "fixture stub write failed\n"); exit(2);
    }
}
$worker = <<<'PHP'
<?php
declare(strict_types=1);
$decoded = base64_decode((string)($argv[1] ?? ''), true);
$env = is_string($decoded) ? json_decode($decoded, true) : null;
if (!is_array($env)) exit(2);
$route = in_array(($env['route'] ?? ''), ['publish', 'withdraw', 'upgrade'], true)
    ? (string)$env['route'] : 'publish';
$testConstant = match ($route) {
    'publish' => 'MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST',
    'withdraw' => 'MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST',
    default => 'MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST',
};
define($testConstant, true);
$GLOBALS['slm_events'] = [];
$GLOBALS['slm_scenario'] = (string)($env['scenario'] ?? '');
$GLOBALS['slm_gate'] = $env['gate'] ?? true;
$GLOBALS['slm_store_ok'] = $env['store_ok'] ?? true;
$GLOBALS['slm_store_reason'] = $env['store_reason'] ?? match ($route) {
    'publish' => 'published',
    'withdraw' => 'withdrawn',
    default => 'upgraded',
};
$_SERVER['REQUEST_METHOD'] = (string)($env['method'] ?? 'POST');
$_SERVER['QUERY_STRING'] = $env['query'] ?? '';
$_SERVER['CONTENT_TYPE'] = $env['content_type'] ?? 'application/x-www-form-urlencoded';
$_GET = is_array($env['get'] ?? null) ? $env['get'] : [];
$_POST = is_array($env['post'] ?? null) ? $env['post'] : [];
$_FILES = is_array($env['files'] ?? null) ? $env['files'] : [];
$GLOBALS['__MP_CLI_INPUT'] = is_string($env['raw_body'] ?? null) ? $env['raw_body'] : '';
ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); $_SESSION = [];
$closer = static function () use ($env): bool {
    if (!empty($env['close_fail'])) { slm_fixture_event('session_close_failed'); return false; }
    $before = session_status(); $saved = session_write_close();
    slm_fixture_event('session_close', ['before' => $before, 'after' => session_status(), 'saved' => $saved]); return $saved;
};
$GLOBALS['__MP_SCRIPT_LIBRARY_PUBLISH_SESSION_WRITE_CLOSE'] = $closer;
$GLOBALS['__MP_SCRIPT_LIBRARY_WITHDRAW_SESSION_WRITE_CLOSE'] = $closer;
$GLOBALS['__MP_SCRIPT_LIBRARY_UPGRADE_SESSION_WRITE_CLOSE'] = $closer;
register_shutdown_function(static function (): void {
    $status = http_response_code(); if (!is_int($status)) $status = 200;
    fwrite(STDERR, "\n__MP_MANAGEMENT_META__" . base64_encode((string)json_encode([
        'status' => $status, 'events' => $GLOBALS['slm_events'], 'session_status' => session_status(),
    ], JSON_UNESCAPED_SLASHES)) . "\n");
});
require __DIR__ . '/portal/public/script_library_' . $route . '.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) !== strlen($worker)) { fwrite(STDERR, "worker write failed\n"); exit(2); }

function slm_run(string $root, array $env): array {
    $encoded = base64_encode((string)json_encode($env, JSON_UNESCAPED_SLASHES));
    $process = proc_open([PHP_BINARY, $root . '/worker.php', $encoded],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fclose($pipes[0]); $html = (string)stream_get_contents($pipes[1]); $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    $meta = [];
    if (preg_match('/__MP_MANAGEMENT_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) === 1) {
        $decoded = base64_decode($match[1], true); $candidate = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($candidate)) $meta = $candidate;
    }
    return compact('exit', 'html', 'stderr', 'meta');
}

$csrf = str_repeat('a', 64); $token = str_repeat('b', 64);
$publish = ['route' => 'publish', 'post' => ['csrf' => $csrf, 'action' => 'publish', 'review_token' => $token],
    'raw_body' => 'csrf=' . $csrf . '&action=publish&review_token=' . $token, 'gate' => true];
$withdraw = ['route' => 'withdraw', 'post' => ['csrf' => $csrf, 'action' => 'withdraw', 'review_token' => $token,
    'reason_code' => 'safety_concern'], 'raw_body' => 'csrf=' . $csrf . '&action=withdraw&review_token=' . $token
        . '&reason_code=safety_concern', 'gate' => false];
$upgrade = ['route' => 'upgrade', 'post' => ['csrf' => $csrf, 'action' => 'upgrade', 'review_token' => $token,
    'confirm' => 'replace'], 'raw_body' => 'csrf=' . $csrf . '&action=upgrade&review_token=' . $token
        . '&confirm=replace', 'gate' => true];

$publishOk = slm_run($root, $publish);
slm('publish order is auth, strict parser, CSRF, literal gate, tenant, consume, durable close, DB, store',
    slm_names($publishOk) === ['https', 'admin', 'security_headers', 'publish_parser', 'csrf', 'cfg',
        'publish_gate', 'tenant', 'consume', 'session_close', 'db', 'publish_store', 'layout_header', 'layout_footer']);
$publishStore = slm_event($publishOk, 'publish_store')['detail'] ?? [];
slm('publish store receives only server-bound source identity, actor, and fingerprint after session close',
    ($publishStore['sourceId'] ?? null) === 42 && ($publishStore['actorId'] ?? null) === 19
    && ($publishStore['fingerprint'] ?? null) === str_repeat('d', 64)
    && ($publishStore['post_keys'] ?? null) === ['csrf', 'action', 'review_token']
    && ($publishStore['session_status'] ?? null) === PHP_SESSION_NONE
    && str_contains($publishOk['html'], 'Script published') && !str_contains($publishOk['html'], $token));
$publishOff = slm_run($root, array_replace($publish, ['gate' => false]));
slm('publish gate defaults closed before tenant, token consumption, DB, or mutation',
    str_contains($publishOff['html'], 'Community publishing is off')
    && !in_array('tenant', slm_names($publishOff), true) && !in_array('consume', slm_names($publishOff), true)
    && !in_array('db', slm_names($publishOff), true) && !in_array('publish_store', slm_names($publishOff), true));

$withdrawOk = slm_run($root, $withdraw);
slm('withdrawal has no release gate and burns its review before the exact owner-withdraw store call',
    slm_names($withdrawOk) === ['https', 'admin', 'security_headers', 'withdraw_parser', 'csrf', 'tenant',
        'consume', 'session_close', 'db', 'withdraw_store', 'layout_header', 'layout_footer']
    && !in_array('cfg', slm_names($withdrawOk), true) && !in_array('publish_gate', slm_names($withdrawOk), true));
$withdrawStore = slm_event($withdrawOk, 'withdraw_store')['detail'] ?? [];
slm('withdraw store preserves full publication width and receives only the fixed server-mapped reason',
    ($withdrawStore['publicationId'] ?? null) === '18446744073709551615'
    && ($withdrawStore['actorId'] ?? null) === 19 && ($withdrawStore['revision'] ?? null) === str_repeat('e', 64)
    && ($withdrawStore['reason'] ?? null) === 'Withdrawn because of a safety concern.'
    && ($withdrawStore['post_keys'] ?? null) === ['csrf', 'action', 'review_token', 'reason_code']
    && ($withdrawStore['session_status'] ?? null) === PHP_SESSION_NONE
    && str_contains($withdrawOk['html'], 'Publication withdrawn') && !str_contains($withdrawOk['html'], $token));

$upgradeOk = slm_run($root, $upgrade);
slm('upgrade order is auth, strict confirmation, CSRF, independent gate, tenant, consume, durable close, DB, store',
    slm_names($upgradeOk) === ['https', 'admin', 'security_headers', 'upgrade_parser', 'csrf', 'cfg',
        'upgrade_gate', 'tenant', 'consume', 'session_close', 'db', 'upgrade_store', 'layout_header', 'layout_footer']);
$upgradeStore = slm_event($upgradeOk, 'upgrade_store')['detail'] ?? [];
slm('upgrade store receives only server-bound identities and exact digests plus the finite confirmed boolean',
    ($upgradeStore['scriptId'] ?? null) === 55
    && ($upgradeStore['publicationId'] ?? null) === '18446744073709551614'
    && ($upgradeStore['actorId'] ?? null) === 19
    && ($upgradeStore['localFingerprint'] ?? null) === str_repeat('f', 64)
    && ($upgradeStore['revision'] ?? null) === str_repeat('c', 64)
    && ($upgradeStore['confirmed'] ?? null) === true
    && ($upgradeStore['post_keys'] ?? null) === ['csrf', 'action', 'review_token', 'confirm']
    && ($upgradeStore['session_status'] ?? null) === PHP_SESSION_NONE
    && str_contains($upgradeOk['html'], 'Private copy replaced') && !str_contains($upgradeOk['html'], $token));
$upgradeOff = slm_run($root, array_replace($upgrade, ['gate' => false]));
slm('upgrade gate defaults closed before tenant, token consumption, DB, or mutation',
    str_contains($upgradeOff['html'], 'Community upgrades are off')
    && !in_array('tenant', slm_names($upgradeOff), true) && !in_array('consume', slm_names($upgradeOff), true)
    && !in_array('db', slm_names($upgradeOff), true) && !in_array('upgrade_store', slm_names($upgradeOff), true));
$upgradeUnconfirmed = $upgrade;
unset($upgradeUnconfirmed['post']['confirm']);
$upgradeUnconfirmed['raw_body'] = 'csrf=' . $csrf . '&action=upgrade&review_token=' . $token;
$unconfirmed = slm_run($root, $upgradeUnconfirmed);
slm('upgrade refuses a missing explicit replacement confirmation before CSRF, gate, token, or DB',
    slm_names($unconfirmed) === ['https', 'admin', 'security_headers', 'upgrade_parser', 'layout_header', 'layout_footer']
    && !str_contains($unconfirmed['html'], $token));

foreach ([$publish, $withdraw, $upgrade] as $base) {
    $route = $base['route'];
    $badToken = slm_run($root, array_replace($base, ['scenario' => 'bad_token']));
    slm("$route invalid token is burned and closed before refusal without DB or store", in_array('session_close', slm_names($badToken), true)
        && !in_array('db', slm_names($badToken), true) && !in_array($route . '_store', slm_names($badToken), true));
    $closeFail = slm_run($root, array_replace($base, ['close_fail' => true]));
    slm("$route refuses a failed durable session close before DB or store", in_array('session_close_failed', slm_names($closeFail), true)
        && !in_array('db', slm_names($closeFail), true) && !in_array($route . '_store', slm_names($closeFail), true));
    $withAuthority = $base; $withAuthority['post']['tenant_id'] = 999;
    $invalid = slm_run($root, $withAuthority);
    slm("$route refuses browser-supplied tenant authority before token consumption", !in_array('consume', slm_names($invalid), true)
        && !in_array('db', slm_names($invalid), true) && !str_contains($invalid['html'], '999'));
}
$method = slm_run($root, array_replace($publish, ['method' => 'GET']));
slm('management controllers authenticate then advertise POST as their only method', slm_names($method) === [
    'https', 'admin', 'security_headers', 'layout_header', 'layout_footer',
] && str_contains($method['html'], 'Publish request refused'));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
