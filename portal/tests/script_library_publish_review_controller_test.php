<?php
/** Hermetic process proof for the admin-only, GET-only Community publish review controller. */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';   // the real page head and tabs, for the render stand-in

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-publish-review-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/public', 0700, true)
    || !mkdir($root . '/portal/lib', 0700, true)
    || !mkdir($root . '/sessions', 0700, true)) {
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
foreach (['script_library_surface.php', 'script_community.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) {
        fwrite(STDERR, "fixture library copy failed\n"); exit(2);
    }
}
if (!copy(
    $portal . '/public/script_library_publish_review.php',
    $root . '/portal/public/script_library_publish_review.php'
)) {
    fwrite(STDERR, "fixture page copy failed\n"); exit(2);
}

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_fixture_event(string $name, array $detail = []): void {
    $GLOBALS['mp_fixture_events'][] = ['name' => $name, 'detail' => $detail];
}
function enforce_https(): void { mp_fixture_event('https'); }
function require_admin(?string $returnTo = null): array {
    mp_fixture_event('admin');
    return ['id' => 77, 'role' => 'admin', 'username' => 'fixture-admin'];
}
function cfg(string $key, $default = null) {
    return $key === 'script_community' ? ($GLOBALS['mp_fixture_config'] ?? $default) : $default;
}
function tenant_require(): int { mp_fixture_event('tenant'); return 23; }
function csrf_token(): string {
    mp_fixture_event('csrf');
    $_SESSION['csrf'] = str_repeat('c', 64);
    return $_SESSION['csrf'];
}
function security_headers(): void { mp_fixture_event('security_headers'); }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void {
    $sessionBytes = is_string($GLOBALS['mp_fixture_session_file'] ?? null)
        && is_file($GLOBALS['mp_fixture_session_file'])
        ? (string)file_get_contents($GLOBALS['mp_fixture_session_file']) : '';
    mp_fixture_event('layout_header', [
        'session_active' => session_status() === PHP_SESSION_ACTIVE,
        'intent_persisted' => str_contains($sessionBytes, hash('sha256', str_repeat('b', 64))),
        'raw_token_persisted' => str_contains($sessionBytes, str_repeat('b', 64)),
        'sensitive' => $sensitiveResponse,
    ]);
    echo '<main data-sensitive="' . ($sensitiveResponse ? 'yes' : 'no') . '">';
}
function layout_footer(bool $sensitiveResponse = false): void { mp_fixture_event('layout_footer'); echo '</main>'; }
PHP . "\n" . page_head_source();   // the page head and its row of tabs, exactly as lib/render.php prints them
$scriptsStub = <<<'PHP'
<?php
declare(strict_types=1);
function script_get(int $id): ?array {
    mp_fixture_event('script_get', ['id' => $id]);
    if (($GLOBALS['mp_fixture_scenario'] ?? '') === 'missing') return null;
    return [
        'id' => $id, 'tenant_id' => 23, 'version' => 9,
        'name' => '</h3><script>name_attack</script>',
        'description' => '<b>description_attack</b>',
        'language' => 'powershell', 'platform' => 'powershell',
        'risk_level' => 'medium', 'generated_by_ai' => 0, 'ai_review_status' => 'none',
        'review_required' => 1, 'body' => "Remove-Item C:\\Temp\\*\n</pre><script>body_attack</script>",
        'catalog_key' => null, 'catalog_revision' => null, 'catalog_imported_at' => null,
        'community_publication_id' => null, 'community_publisher_tenant_id' => null,
        'community_source_script_id' => null, 'community_revision' => null, 'community_imported_at' => null,
    ];
}
PHP;
$approvalStub = <<<'PHP'
<?php
declare(strict_types=1);
const MP_APPROVAL_APPROVED = 'approved';
function automation_approval_script_fingerprint(array $script): string {
    return hash('sha256', (string)($script['id'] ?? '') . ':' . (string)($script['version'] ?? '') . ':' . (string)($script['body'] ?? ''));
}
function automation_approval_state(string $kind, int $id): array {
    mp_fixture_event('approval_state', ['kind' => $kind, 'id' => $id]);
    $script = script_get($id);
    $fingerprint = is_array($script) ? automation_approval_script_fingerprint($script) : '';
    if (($GLOBALS['mp_fixture_scenario'] ?? '') === 'stale') $fingerprint = str_repeat('d', 64);
    $state = ($GLOBALS['mp_fixture_scenario'] ?? '') === 'unapproved' ? 'pending' : 'approved';
    return ['state' => $state, 'fingerprint' => $fingerprint, 'script_state' => ''];
}
PHP;
$riskStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_catalogue(): array { return ['filesystem_destructive' => ['label' => 'Deletes files']]; }
function mp_script_risk_signals(string $body): array { return str_contains($body, 'Remove-Item') ? ['filesystem_destructive'] : []; }
PHP;
$tokenStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_review_token_refusal(): array { return ['ok' => false, 'reason' => 'review_required']; }
function mp_community_review_token_issue(array &$session, int $tenantId, int $userId, string $action, array $evidence, int $now): array {
    $token = str_repeat('b', 64);
    $session['mp_community_review_tokens'][hash('sha256', $token)] = compact('tenantId', 'userId', 'action', 'evidence', 'now');
    mp_fixture_event('review_token_issue', compact('tenantId', 'userId', 'action', 'evidence'));
    return ['ok' => true, 'reason' => 'issued', 'token' => $token, 'expires_at' => $now + 900];
}
PHP;
foreach ([
    'render.php' => $renderStub,
    'scripts.php' => $scriptsStub,
    'automation_approval.php' => $approvalStub,
    'script_audit.php' => $riskStub,
    'script_community_review_token.php' => $tokenStub,
] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) === false) {
        fwrite(STDERR, "fixture stub write failed\n"); exit(2);
    }
}

$worker = <<<'PHP'
<?php
declare(strict_types=1);
$GLOBALS['mp_fixture_events'] = [];
$GLOBALS['mp_fixture_scenario'] = (string)($argv[3] ?? '');
$GLOBALS['mp_fixture_config'] = match ((string)($argv[4] ?? 'missing')) {
    'literal_true' => ['publish_enabled' => true],
    'false' => ['publish_enabled' => false],
    'int_one' => ['publish_enabled' => 1],
    'string_true' => ['publish_enabled' => 'true'],
    'malformed' => 'true',
    default => null,
};
$_SERVER['REQUEST_METHOD'] = (string)($argv[1] ?? 'GET');
$_SERVER['QUERY_STRING'] = (string)($argv[2] ?? '');
parse_str($_SERVER['QUERY_STRING'], $_GET);
session_save_path(__DIR__ . '/sessions');
session_name('EIGHTWEST_RMM');
session_id((string)$argv[5]);
session_start();
$_SESSION = [];
$GLOBALS['mp_fixture_session_file'] = __DIR__ . '/sessions/sess_' . (string)$argv[5];
register_shutdown_function(static function (): void {
    $status = http_response_code();
    if (!is_int($status)) $status = 200;
    fwrite(STDERR, "\n__MP_META__" . base64_encode((string)json_encode([
        'status' => $status, 'events' => $GLOBALS['mp_fixture_events'],
    ], JSON_UNESCAPED_SLASHES)) . "\n");
});
require __DIR__ . '/portal/public/script_library_publish_review.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) === false) { fwrite(STDERR, "worker write failed\n"); exit(2); }

function spr_run(string $root, string $method, string $query, string $scenario = '', string $gate = 'missing'): array
{
    $sessionId = 'mpspr' . bin2hex(random_bytes(8));
    $process = proc_open(
        [PHP_BINARY, $root . '/worker.php', $method, $query, $scenario, $gate, $sessionId],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root
    );
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fclose($pipes[0]);
    $html = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    if (!is_string($html) || !is_string($stderr) || preg_match('/__MP_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) !== 1) {
        throw new RuntimeException('fixture metadata unavailable: ' . (string)$stderr);
    }
    $meta = json_decode((string)base64_decode($match[1], true), true);
    if (!is_array($meta)) throw new RuntimeException('fixture metadata invalid');
    $sessionFile = $root . '/sessions/sess_' . $sessionId;
    return ['exit' => $exit, 'html' => $html, 'status' => (int)$meta['status'],
        'events' => $meta['events'], 'session' => is_file($sessionFile) ? (string)file_get_contents($sessionFile) : ''];
}
function spr_names(array $run): array { return array_map(static fn (array $e): string => (string)$e['name'], $run['events']); }
function spr_events(array $run, string $name): array {
    return array_values(array_filter($run['events'], static fn (array $e): bool => ($e['name'] ?? '') === $name));
}
$pass = 0; $fail = 0;
function spr(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "  ok  $name\n"; } else { $fail++; echo "FAIL  $name\n"; } }

$post = spr_run($root, 'POST', 'script=7');
spr('non-GET refuses before source or approval reads', $post['status'] === 405
    && spr_names($post) === ['https', 'admin', 'security_headers'] && $post['html'] === 'Method not allowed.');
$invalid = spr_run($root, 'GET', 'script=01');
spr('invalid selector returns fixed 400 without source or approval reads', $invalid['status'] === 400
    && !in_array('script_get', spr_names($invalid), true)
    && str_contains($invalid['html'], 'The share request is invalid.'));
$off = spr_run($root, 'GET', 'script=7');
spr('default-off review renders exact escaped evidence but no publish authority', $off['status'] === 200
    && str_contains($off['html'], '&lt;/pre&gt;&lt;script&gt;body_attack&lt;/script&gt;')
    && !str_contains($off['html'], '</pre><script>body_attack</script>')
    && spr_events($off, 'review_token_issue') === [] && !str_contains($off['html'], '<form')
    && str_contains($off['html'], 'publishing is currently off'));
$nonLiteralOff = true;
foreach (['false', 'int_one', 'string_true', 'malformed'] as $gate) {
    $run = spr_run($root, 'GET', 'script=7', '', $gate);
    if (spr_events($run, 'review_token_issue') !== [] || str_contains($run['html'], '<form')) $nonLiteralOff = false;
}
spr('false and merely truthy publish gates remain off', $nonLiteralOff);
$on = spr_run($root, 'GET', 'script=7', '', 'literal_true');
$issue = spr_events($on, 'review_token_issue')[0]['detail'] ?? [];
$layout = spr_events($on, 'layout_header')[0]['detail'] ?? [];
$bodyAt = strpos($on['html'], '&lt;/pre&gt;&lt;script&gt;body_attack&lt;/script&gt;');
$formAt = strpos($on['html'], '<form');
spr('literal-true gate issues one publish intent bound to the displayed exact version', count(spr_events($on, 'review_token_issue')) === 1
    && ($issue['tenantId'] ?? null) === 23 && ($issue['userId'] ?? null) === 77
    && ($issue['action'] ?? null) === 'publish'
    && ($issue['evidence']['source_script_id'] ?? null) === 7
    && preg_match('/^[0-9a-f]{64}$/D', (string)($issue['evidence']['source_fingerprint'] ?? '')) === 1
    && is_int($bodyAt) && is_int($formAt) && $bodyAt < $formAt
    && str_contains($on['html'], 'action="script_library_publish.php"'));
spr('publish intent is digest-persisted and session-closed before rendering', ($layout['session_active'] ?? null) === false
    && ($layout['intent_persisted'] ?? null) === true && ($layout['raw_token_persisted'] ?? null) === false
    && str_contains($on['session'], hash('sha256', str_repeat('b', 64)))
    && !str_contains($on['session'], str_repeat('b', 64)));
$stale = spr_run($root, 'GET', 'script=7', 'stale', 'literal_true');
$unapproved = spr_run($root, 'GET', 'script=7', 'unapproved', 'literal_true');
spr('stale or unapproved evidence never issues a token or form', spr_events($stale, 'review_token_issue') === []
    && spr_events($unapproved, 'review_token_issue') === []
    && !str_contains($stale['html'], '<form') && !str_contains($unapproved['html'], '<form'));
$missing = spr_run($root, 'GET', 'script=7', 'missing', 'literal_true');
spr('missing tenant-visible source is a neutral 404 with no authority', $missing['status'] === 404
    && spr_events($missing, 'review_token_issue') === [] && !str_contains($missing['html'], '<form'));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
