<?php
/** Hermetic process proof for the complete, admin-only confirmed-upgrade review page. */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';   // the real page head and tabs, for the render stand-in

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$pass = 0; $fail = 0;
function slur(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}
function slur_names(array $run): array
{
    return array_map(static fn (array $event): string => (string)($event['name'] ?? ''), $run['meta']['events'] ?? []);
}
function slur_event(array $run, string $name): ?array
{
    foreach ($run['meta']['events'] ?? [] as $event) if (($event['name'] ?? null) === $name) return $event;
    return null;
}

require_once dirname(__DIR__) . '/lib/script_library_comparison.php';
$comparison = mp_script_line_comparison("first\nold\nlast", "first\nnew\nlast");
slur('comparison marks only the changed lines and keeps the common context',
    $comparison['current_states'] === ['same', 'removed', 'same']
    && $comparison['replacement_states'] === ['same', 'added', 'same']);
$inserted = mp_script_line_comparison("first\nlast", "first\nnew\nlast");
slur('insertions do not mark the following unchanged line as replaced',
    $inserted['current_states'] === ['same', 'same']
    && $inserted['replacement_states'] === ['same', 'added', 'same']);
$duplicate = mp_script_line_comparison("a\nb\na\nc", "a\na\nc");
slur('deletions match repeated lines in order',
    $duplicate['current_states'] === ['same', 'removed', 'same', 'same']
    && $duplicate['replacement_states'] === ['same', 'same', 'same']);
$inner = mp_script_line_comparison("old\nkept\nold", "new\nkept\nnew");
slur('unchanged lines inside the changed section are preserved',
    $inner['current_states'] === ['removed', 'same', 'removed']
    && $inner['replacement_states'] === ['added', 'same', 'added']);
$empty = mp_script_line_comparison('', 'new');
slur('empty bodies are not represented by an invented line', $empty['current'] === []
    && $empty['replacement'] === ['new'] && $empty['replacement_states'] === ['added']);
$text = "Write-Output 'é'\r\n\r\n</pre><script>not_markup</script>\r\n";
$unchanged = mp_script_line_comparison($text, str_replace("\r\n", "\n", $text));
slur('Unicode, blank lines and a final newline survive without treating line endings as script changes',
    implode("\n", $unchanged['current']) === str_replace("\r\n", "\n", $text)
    && array_unique($unchanged['current_states']) === ['same']);
$large = mp_script_line_comparison("start\n" . str_repeat("old\n", 401) . 'end',
    "start\n" . str_repeat("new\n", 401) . 'end');
slur('large changed sections bound comparison work without hiding either complete body',
    $large['grouped'] && count($large['current']) === 403 && count($large['replacement']) === 403
    && $large['current_states'][0] === 'same' && $large['current_states'][402] === 'same'
    && count(array_filter($large['current_states'], static fn(string $state): bool => $state === 'removed')) === 401);

$beforeMemory = memory_get_usage(true);
$newlines = mp_script_line_comparison(str_repeat("\n", 262144), str_repeat("\n", 262143));
slur('newline-heavy 256KiB bodies fall back before allocating line arrays',
    $newlines['mode'] === 'plain' && $newlines['current'] === [] && $newlines['replacement'] === []
    && memory_get_usage(true) - $beforeMemory < 8 * 1024 * 1024);
slur('line cap admits 5000 lines but not 5001',
    mp_script_line_comparison(str_repeat("\n", 4999), '')['mode'] === 'lines'
    && mp_script_line_comparison(str_repeat("\n", 5000), '')['mode'] === 'plain');
slur('invalid UTF8 on either side declines comparison',
    mp_script_line_comparison("bad\xFF", 'good')['mode'] === 'invalid_utf8'
    && mp_script_line_comparison('good', "bad\xFF")['mode'] === 'invalid_utf8');
slur('line ending-only changes are distinguished from equal and changed text',
    $unchanged['line_endings_only'] && !mp_script_line_comparison('same','same')['line_endings_only']
    && !mp_script_line_comparison("a\r\n", "b\n")['line_endings_only']);

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-community-upgrade-review-' . bin2hex(random_bytes(8));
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
if (!copy($portal . '/public/script_library_upgrade_review.php', $root . '/portal/public/script_library_upgrade_review.php')
    || !copy($portal . '/lib/script_library_surface.php', $root . '/portal/lib/script_library_surface.php')
    || !copy($portal . '/lib/script_library_comparison.php', $root . '/portal/lib/script_library_comparison.php')) {
    fwrite(STDERR, "fixture copy failed\n"); exit(2);
}

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
define('MP_ASSET_VER', 'test');
function slur_fixture_event(string $name, array $detail = []): void {
    $GLOBALS['slur_events'][] = ['name' => $name, 'detail' => $detail];
}
function enforce_https(): void { slur_fixture_event('https'); }
function require_admin(?string $returnTo = null): array { slur_fixture_event('admin'); return ['id' => 19, 'role' => 'admin']; }
function security_headers(): void { slur_fixture_event('security_headers'); }
function cfg(string $key, $default = null) {
    slur_fixture_event('cfg');
    return $key === 'script_community' ? ['upgrade_enabled' => ($GLOBALS['slur_gate'] ?? true)] : $default;
}
function tenant_require(): int { slur_fixture_event('tenant'); return 7; }
function csrf_token(): string { slur_fixture_event('csrf'); return str_repeat('a', 64); }
function db(): object { slur_fixture_event('db'); return (object)['fixture' => true]; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void {
    slur_fixture_event('layout_header', ['title' => $title, 'sensitive' => $sensitiveResponse,
        'session_status' => session_status()]); echo '<main>';
}
function layout_footer(bool $sensitiveResponse = false): void { slur_fixture_event('layout_footer'); echo '</main>'; }
PHP . "\n" . page_head_source();   // the page head and its row of tabs, exactly as lib/render.php prints them
$auditStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_catalogue(): array {
    return ['service_disruption' => ['label' => 'Interrupts a service'],
        'filesystem_destructive' => ['label' => 'Deletes files']];
}
function mp_script_risk_signals(string $body): array { return []; }
PHP;
$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_positive_id($value): ?int { return is_int($value) && $value > 0 ? $value : null; }
function mp_community_upgrade_review($pdo, $publicationId): array {
    slur_fixture_event('upgrade_review', ['publication_id' => $publicationId]);
    $scenario = (string)($GLOBALS['slur_scenario'] ?? '');
    if ($scenario === 'store_throw') throw new RuntimeException('PRIVATE_DB_EXCEPTION');
    if ($scenario === 'missing_local') return ['ok' => false, 'reason' => 'local_copy_missing',
        'error' => 'PRIVATE_LOCAL_ERROR_SENTINEL'];
    $local = [
        'id' => 55, 'version' => 3, 'name' => '<img src=x onerror=old_name_attack>',
        'description' => '<b>old_description_attack</b>', 'language' => 'powershell', 'platform' => 'powershell',
        'risk_level' => 'low', 'review_required' => 0, 'risk_signals' => ['service_disruption'],
        'body' => "Write-Output old\n</pre><script>old_body_attack</script>",
        'catalog_key' => 'community_0123456789abcdef0123456789abcdef',
        'catalog_revision' => str_repeat('d', 64), 'catalog_imported_at' => '2026-08-21 10:00:00',
        'publication_id' => '18446744073709551613', 'publisher_tenant_id' => 41,
        'source_script_version' => 8, 'published_at' => '2026-08-21 09:00:00',
        'fingerprint' => str_repeat('f', 64),
    ];
    $target = [
        'id' => '18446744073709551615', 'catalog_key' => $local['catalog_key'],
        'catalog_revision' => str_repeat('e', 64), 'publisher_tenant_id' => 41,
        'source_script_version' => 9, 'name' => '<svg onload=new_name_attack>',
        'description' => '<i>new_description_attack</i>', 'language' => 'powershell', 'platform' => 'powershell',
        'risk_level' => 'high', 'review_required' => 1, 'risk_signals' => ['filesystem_destructive'],
        'body' => "Remove-Item C:\\Temp\\*\n</pre><script>new_body_attack</script>",
        'published_at' => '2026-08-21 12:00:00',
    ];
    if ($scenario === 'large_body') { $local['body'] = str_repeat("\n", 262140) . '<old>'; $target['body'] = str_repeat("\n", 262140) . '<new>'; }
    if ($scenario === 'invalid_local') $local['body'] = "bad\xFF";
    if ($scenario === 'invalid_target') $target['body'] = "bad\xFF";
    if ($scenario === 'line_endings') { $local['body'] = "one\r\ntwo\r\n"; $target['body'] = "one\ntwo\n"; }
    return ['ok' => true, 'reason' => $scenario === 'up_to_date' ? 'up_to_date' : 'upgrade_available',
        'action' => $scenario === 'up_to_date' ? 'none' : 'update', 'local' => $local, 'target' => $target];
}
PHP;
$tokenStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_review_token_refusal(): array { return ['ok' => false, 'reason' => 'review_required']; }
function mp_community_review_token_issue(
    array &$session,
    int $tenantId,
    int $userId,
    string $action,
    array $evidence,
    int $now
): array {
    $token = str_repeat('b', 64); $digest = hash('sha256', $token);
    $session['mp_community_review_tokens'][$digest] = compact('tenantId', 'userId', 'action', 'evidence');
    slur_fixture_event('token_issue', compact('tenantId', 'userId', 'action', 'evidence'));
    return ['ok' => true, 'reason' => 'issued', 'token' => $token, 'expires_at' => $now + 900];
}
PHP;
foreach ([
    'render.php' => $renderStub,
    'script_audit.php' => $auditStub,
    'script_community_store.php' => $storeStub,
    'script_community_review_token.php' => $tokenStub,
] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) !== strlen($contents)) {
        fwrite(STDERR, "fixture stub write failed: $file\n"); exit(2);
    }
}

$worker = <<<'PHP'
<?php
declare(strict_types=1);
$decoded = base64_decode((string)($argv[1] ?? ''), true);
$env = is_string($decoded) ? json_decode($decoded, true) : null;
if (!is_array($env)) exit(2);
$GLOBALS['slur_events'] = [];
$GLOBALS['slur_scenario'] = (string)($env['scenario'] ?? '');
$GLOBALS['slur_gate'] = $env['gate'] ?? true;
$_SERVER['REQUEST_METHOD'] = (string)($env['method'] ?? 'GET');
$_SERVER['QUERY_STRING'] = (string)($env['raw_query'] ?? 'publication=18446744073709551615');
$_GET = is_array($env['get'] ?? null) ? $env['get'] : ['publication' => '18446744073709551615'];
$_POST = []; $_FILES = [];
ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); $_SESSION = [];
register_shutdown_function(static function (): void {
    $status = http_response_code(); if (!is_int($status)) $status = 200;
    $sessionBytes = (string)json_encode($_SESSION, JSON_UNESCAPED_SLASHES);
    fwrite(STDERR, "\n__MP_UPGRADE_REVIEW_META__" . base64_encode((string)json_encode([
        'status' => $status, 'events' => $GLOBALS['slur_events'], 'session_status' => session_status(),
        'digest_persisted' => str_contains($sessionBytes, hash('sha256', str_repeat('b', 64))),
        'raw_token_persisted' => str_contains($sessionBytes, str_repeat('b', 64)),
    ], JSON_UNESCAPED_SLASHES)) . "\n");
});
require __DIR__ . '/portal/public/script_library_upgrade_review.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) !== strlen($worker)) {
    fwrite(STDERR, "worker write failed\n"); exit(2);
}

function slur_run(string $root, array $env = []): array
{
    $encoded = base64_encode((string)json_encode($env, JSON_UNESCAPED_SLASHES));
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', $root . '/worker.php', $encoded],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fclose($pipes[0]); $html = (string)stream_get_contents($pipes[1]); $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process); $meta = [];
    if (preg_match('/__MP_UPGRADE_REVIEW_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) === 1) {
        $decoded = base64_decode($match[1], true); $candidate = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($candidate)) $meta = $candidate;
    }
    return compact('exit', 'html', 'stderr', 'meta');
}

$largeBody = slur_run($root, ['scenario' => 'large_body']);
slur('large-body review renders both escaped plain bodies under 128M',
    $largeBody['exit'] === 0 && str_contains($largeBody['html'], 'Too long to compare line by line.')
    && str_contains($largeBody['html'], '&lt;old&gt;') && str_contains($largeBody['html'], '&lt;new&gt;')
    && substr_count($largeBody['html'], 'style="white-space:pre-wrap"') === 4
    && !str_contains($largeBody['html'], 'script-comparison-line is-'));
foreach (['invalid_local', 'invalid_target'] as $scenario) {
    $invalidBody = slur_run($root, ['scenario' => $scenario]);
    slur($scenario . ' renders an explicit integrity warning instead of the comparison',
        $invalidBody['exit'] === 0 && str_contains($invalidBody['html'], 'This script contains characters that cannot be shown; compare it outside Milepost before approving.')
        && !str_contains($invalidBody['html'], 'script-comparison-body'));
}
$lineEndings = slur_run($root, ['scenario' => 'line_endings']);
slur('line-ending-only review says so and marks no added or removed lines',
    $lineEndings['exit'] === 0 && str_contains($lineEndings['html'], 'Only line endings changed.')
    && !str_contains($lineEndings['html'], 'is-added') && !str_contains($lineEndings['html'], 'is-removed'));
$ok = slur_run($root);
$issue = slur_event($ok, 'token_issue')['detail'] ?? [];
slur('eligible review binds the exact server-read local fingerprint and target revision',
    ($issue['tenantId'] ?? null) === 7 && ($issue['userId'] ?? null) === 19
    && ($issue['action'] ?? null) === 'upgrade'
    && ($issue['evidence'] ?? null) === [
        'local_script_id' => 55,
        'publication_id' => '18446744073709551615',
        'local_fingerprint' => str_repeat('f', 64),
        'catalog_revision' => str_repeat('e', 64),
    ]);
slur('review shows both complete bodies and provenance while escaping all tenant-controlled markup',
    str_contains($ok['html'], 'Write-Output old') && str_contains($ok['html'], 'Remove-Item C:\\Temp\\*')
    && str_contains($ok['html'], '&lt;script&gt;old_body_attack&lt;/script&gt;')
    && str_contains($ok['html'], '&lt;script&gt;new_body_attack&lt;/script&gt;')
    && !str_contains($ok['html'], '<script>old_body_attack</script>')
    && !str_contains($ok['html'], '<script>new_body_attack</script>')
    && str_contains($ok['html'], '18446744073709551613')
    && str_contains($ok['html'], '18446744073709551615')
    && str_contains($ok['html'], 'Changed evidence:')
    && str_contains($ok['html'], 'script body')
    && str_contains($ok['html'], 'declared risk'));
slur('review marks removed and added lines before the unchanged replacement form',
    str_contains($ok['html'], 'script-comparison-line is-removed')
    && str_contains($ok['html'], 'script-comparison-line is-added')
    && strpos($ok['html'], 'script-comparison-body') < strpos($ok['html'], 'action="script_library_upgrade.php"'));
slur('eligible review emits only an opaque-token form with an explicit required replacement checkbox',
    str_contains($ok['html'], 'action="script_library_upgrade.php"')
    && str_contains($ok['html'], 'name="action" value="upgrade"')
    && str_contains($ok['html'], 'name="confirm" value="replace" required')
    && str_contains($ok['html'], 'name="review_token" value="' . str_repeat('b', 64) . '"')
    && !str_contains($ok['html'], 'name="local_script_id"')
    && !str_contains($ok['html'], 'name="publication_id"')
    && !str_contains($ok['html'], 'name="local_fingerprint"'));
slur('review persists only the token digest, closes the session, and renders as sensitive no-store content',
    ($ok['meta']['digest_persisted'] ?? null) === true && ($ok['meta']['raw_token_persisted'] ?? null) === false
    && ($ok['meta']['session_status'] ?? null) === PHP_SESSION_NONE
    && (slur_event($ok, 'layout_header')['detail']['sensitive'] ?? null) === true);

$off = slur_run($root, ['gate' => false]);
slur('literal-false gate still permits full review but issues no token or replacement form',
    in_array('upgrade_review', slur_names($off), true) && !in_array('token_issue', slur_names($off), true)
    && str_contains($off['html'], 'Confirmed private-copy upgrades are currently off')
    && !str_contains($off['html'], 'action="script_library_upgrade.php"'));
$truthy = slur_run($root, ['gate' => 1]);
slur('merely truthy upgrade configuration remains off',
    !in_array('token_issue', slur_names($truthy), true)
    && str_contains($truthy['html'], 'Confirmed private-copy upgrades are currently off'));

$current = slur_run($root, ['scenario' => 'up_to_date']);
slur('an already-current private copy renders evidence but never receives replacement authority',
    !in_array('token_issue', slur_names($current), true)
    && str_contains($current['html'], 'already matches the selected publication'));
$missing = slur_run($root, ['scenario' => 'missing_local']);
slur('missing or edited local copies use one non-reflective conflict without a token',
    ($missing['meta']['status'] ?? null) === 409 && !in_array('token_issue', slur_names($missing), true)
    && str_contains($missing['html'], 'does not have an unchanged older private copy')
    && !str_contains($missing['html'], 'PRIVATE_LOCAL_ERROR_SENTINEL'));
$invalid = slur_run($root, ['get' => ['publication' => '01'], 'raw_query' => 'publication=01']);
slur('invalid selectors fail before DB or store access',
    ($invalid['meta']['status'] ?? null) === 400 && !in_array('db', slur_names($invalid), true)
    && !in_array('upgrade_review', slur_names($invalid), true));
$method = slur_run($root, ['method' => 'POST']);
slur('review page authenticates then advertises GET as its only method',
    ($method['meta']['status'] ?? null) === 405
    && slur_names($method) === ['https', 'admin', 'security_headers']);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
