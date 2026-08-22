<?php
/** Hermetic process-level proof for the admin-only, GET-only Script Library controller. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-script-library-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/public', 0700, true) || !mkdir($root . '/portal/lib', 0700, true)) {
    fwrite(STDERR, "fixture create failed\n"); exit(2);
}
register_shutdown_function(static function () use ($root, $parent): void {
    $real = realpath($root);
    if ($real === false
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $parent) . '/')) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($real);
});

$portal = dirname(__DIR__);
foreach (['script_library_surface.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) {
        fwrite(STDERR, "fixture library copy failed\n"); exit(2);
    }
}
if (!copy($portal . '/public/script_library.php', $root . '/portal/public/script_library.php')) {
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
    return ['id' => 77, 'role' => 'admin', 'username' => 'fixture-admin', 'full_name' => 'Fixture Admin'];
}
function security_headers(): void { mp_fixture_event('security_headers'); }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void {
    mp_fixture_event('layout_header', [
        'global_alert_count' => $showGlobalAlertCount,
        'sensitive' => $sensitiveResponse,
    ]);
    echo '<!doctype html><main data-sensitive="' . ($sensitiveResponse ? 'yes' : 'no') . '">';
}
function layout_footer(bool $sensitiveResponse = false): void {
    mp_fixture_event('layout_footer', ['sensitive' => $sensitiveResponse]);
    echo '</main>';
}
PHP;
$riskStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_catalogue(): array {
    return [
        'filesystem_destructive' => ['label' => 'Deletes files'],
        'service_disruption' => ['label' => 'Interrupts a service'],
    ];
}
function mp_script_risk_signals(string $body): array {
    return str_contains($body, 'Remove-Item') ? ['filesystem_destructive'] : ['service_disruption'];
}
PHP;
$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_fixture_publication(bool $mine = false): array {
    $row = [
        'id' => '18446744073709551615',
        'catalog_key' => 'community_fixture',
        'catalog_revision' => str_repeat('a', 64),
        'publisher_tenant_id' => 41,
        'source_script_id' => 9001,
        'source_script_version' => 9,
        'name' => '<img src=x onerror=alert("name_attack")>',
        'description' => '<b>description_attack</b> & review',
        'language' => 'powershell',
        'platform' => 'powershell',
        'risk_level' => 'high<script>risk_attack</script>',
        'review_required' => 1,
        'risk_signals' => ['filesystem_destructive', '<script>signal_attack</script>'],
        'body' => "Remove-Item C:\\Temp\\*\n</pre><script>body_attack</script>",
        'published_at' => '2026-08-21 12:00:00',
        'published_by' => 'private_actor_sentinel',
        'withdrawn_by' => 'private_withdrawer_sentinel',
    ];
    if ($mine) {
        $row['withdrawn'] = true;
        $row['withdrawn_at'] = '2026-08-22 12:00:00';
        $row['withdrawal_reason'] = '</dd><script>reason_attack</script>';
    }
    return $row;
}
function db(): object {
    mp_fixture_event('db');
    if (($GLOBALS['mp_fixture_scenario'] ?? '') === 'db_unavailable') {
        throw new RuntimeException('private_database_error_sentinel');
    }
    return (object)['fixture' => true];
}
function mp_community_browse($pdo, $before, int $limit): array {
    mp_fixture_event('browse', ['before' => $before, 'limit' => $limit]);
    $row = mp_fixture_publication(false);
    return ['ok' => true, 'reason' => 'browsed', 'items' => [$row], 'next_before_id' => $row['id']];
}
function mp_community_detail($pdo, $publication): array {
    mp_fixture_event('detail', ['publication' => $publication]);
    if (($GLOBALS['mp_fixture_scenario'] ?? '') === 'not_visible') {
        return ['ok' => false, 'reason' => 'not_visible', 'error' => 'The publication is not visible to this tenant.'];
    }
    return ['ok' => true, 'reason' => 'visible', 'publication' => mp_fixture_publication(false)];
}
function mp_community_mine($pdo, $before, int $limit): array {
    mp_fixture_event('mine', ['before' => $before, 'limit' => $limit]);
    $row = mp_fixture_publication(true);
    unset($row['body'], $row['withdrawal_reason']);
    return ['ok' => true, 'reason' => 'listed', 'items' => [$row], 'next_before_id' => null];
}
function mp_community_mine_detail($pdo, $publication): array {
    mp_fixture_event('mine_detail', ['publication' => $publication]);
    return ['ok' => true, 'reason' => 'owned', 'publication' => mp_fixture_publication(true)];
}
function mp_builtin_script_catalog(): array {
    return [[
        'key' => 'fixture_builtin',
        'category' => 'remediation<script>category_attack</script>',
        'name' => '<img src=x onerror=alert("builtin_name_attack")>',
        'description' => '<b>builtin_description_attack</b>',
        'language' => 'powershell',
        'risk_level' => 'high',
        'body' => "Remove-Item C:\\Temp\\*\n</pre><script>builtin_body_attack</script>",
        'self_heal' => ['private' => 'self_heal_sentinel'],
    ]];
}
PHP;
$worker = <<<'PHP'
<?php
declare(strict_types=1);
$GLOBALS['mp_fixture_events'] = [];
$GLOBALS['mp_fixture_scenario'] = (string)($argv[3] ?? '');
$_SERVER['REQUEST_METHOD'] = (string)($argv[1] ?? 'GET');
$rawQuery = (string)($argv[2] ?? '');
$_SERVER['QUERY_STRING'] = $rawQuery;
parse_str($rawQuery, $_GET);
register_shutdown_function(static function (): void {
    $status = http_response_code();
    if (!is_int($status)) $status = 200;
    $meta = json_encode(['status' => $status, 'events' => $GLOBALS['mp_fixture_events']], JSON_UNESCAPED_SLASHES);
    fwrite(STDERR, "\n__MP_SCRIPT_LIBRARY_META__" . base64_encode((string)$meta) . "\n");
});
require __DIR__ . '/portal/public/script_library.php';
PHP;
foreach ([
    'render.php' => $renderStub,
    'script_audit.php' => $riskStub,
    'script_community_store.php' => $storeStub,
] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) === false) {
        fwrite(STDERR, "fixture stub write failed\n"); exit(2);
    }
}
if (file_put_contents($root . '/worker.php', $worker) === false) {
    fwrite(STDERR, "fixture worker write failed\n"); exit(2);
}

/** @return array{exit:int,html:string,status:int,events:array<int,array{name:string,detail:array}>} */
function script_library_controller_run(string $root, string $method, string $query, string $scenario = ''): array
{
    $process = proc_open(
        [PHP_BINARY, $root . '/worker.php', $method, $query, $scenario],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fclose($pipes[0]);
    $html = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    if (!is_string($html) || !is_string($stderr)
        || preg_match('/__MP_SCRIPT_LIBRARY_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) !== 1) {
        throw new RuntimeException('fixture metadata unavailable: ' . (string)$stderr);
    }
    $decoded = base64_decode($match[1], true);
    $meta = is_string($decoded) ? json_decode($decoded, true) : null;
    if (!is_array($meta) || !is_array($meta['events'] ?? null)) {
        throw new RuntimeException('fixture metadata invalid');
    }
    return ['exit' => $exit, 'html' => $html, 'status' => (int)$meta['status'], 'events' => $meta['events']];
}

$pass = 0; $fail = 0;
function slc(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}
/** @return list<string> */
function slc_event_names(array $run): array
{
    return array_map(static fn (array $event): string => (string)($event['name'] ?? ''), $run['events']);
}

$post = script_library_controller_run($root, 'POST', 'view=community');
slc('non-GET refuses with 405 after authentication and before any library gather',
    $post['exit'] === 0 && $post['status'] === 405
    && slc_event_names($post) === ['https', 'admin', 'security_headers']
    && $post['html'] === 'Method not allowed.');

$invalid = script_library_controller_run($root, 'GET', 'view=community&before=01');
slc('invalid query returns a fixed 400 without a library database read',
    $invalid['status'] === 400
    && slc_event_names($invalid) === ['https', 'admin', 'layout_header', 'layout_footer']
    && str_contains($invalid['html'], 'The script-library request is invalid.'));

$databaseUnavailable = script_library_controller_run($root, 'GET', 'view=community', 'db_unavailable');
slc('database bootstrap failure returns one generic 503 without leaking exception text',
    $databaseUnavailable['status'] === 503
    && slc_event_names($databaseUnavailable) === ['https', 'admin', 'db', 'layout_header', 'layout_footer']
    && str_contains($databaseUnavailable['html'], 'Community-library storage is unavailable.')
    && !str_contains($databaseUnavailable['html'], 'private_database_error_sentinel'));
$duplicate = script_library_controller_run($root, 'GET', 'view=community&view=mine');
slc('duplicate query keys are rejected before PHP parameter collapse can select a view',
    $duplicate['status'] === 400
    && slc_event_names($duplicate) === ['https', 'admin', 'layout_header', 'layout_footer']);

$communityList = script_library_controller_run($root, 'GET', 'view=community&before=18446744073709551615');
$communityEvents = $communityList['events'];
$browseDetail = $communityEvents[3]['detail'] ?? [];
slc('Community list preserves a full unsigned cursor and uses one bounded store read',
    $communityList['status'] === 200
    && slc_event_names($communityList) === ['https', 'admin', 'db', 'browse', 'layout_header', 'layout_footer']
    && ($browseDetail['before'] ?? null) === '18446744073709551615'
    && ($browseDetail['limit'] ?? null) === 20);
slc('Community summary escapes cross-tenant text and never renders a body or private actor field',
    str_contains($communityList['html'], '&lt;img src=x onerror=alert(&quot;name_attack&quot;)&gt;')
    && str_contains($communityList['html'], '&lt;b&gt;description_attack&lt;/b&gt; &amp; review')
    && !str_contains($communityList['html'], 'body_attack')
    && !str_contains($communityList['html'], 'private_actor_sentinel')
    && !str_contains($communityList['html'], 'private_withdrawer_sentinel'));

$communityDetail = script_library_controller_run(
    $root, 'GET', 'view=community&publication=18446744073709551615'
);
$detailEvents = $communityDetail['events'];
slc('Community detail preserves the full unsigned publication identity in one store call',
    $communityDetail['status'] === 200
    && slc_event_names($communityDetail) === ['https', 'admin', 'db', 'detail', 'layout_header', 'layout_footer']
    && (($detailEvents[3]['detail']['publication'] ?? null) === '18446744073709551615'));
slc('Community detail is sensitive, escapes the frozen body, and omits publisher-private evidence',
    str_contains($communityDetail['html'], 'data-sensitive="yes"')
    && ($detailEvents[4]['detail']['global_alert_count'] ?? null) === false
    && ($detailEvents[4]['detail']['sensitive'] ?? null) === true
    && str_contains($communityDetail['html'], '&lt;/pre&gt;&lt;script&gt;body_attack&lt;/script&gt;')
    && !str_contains($communityDetail['html'], '</pre><script>body_attack</script>')
    && !str_contains($communityDetail['html'], 'reason_attack')
    && !str_contains($communityDetail['html'], 'private_actor_sentinel'));

$notVisible = script_library_controller_run($root, 'GET', 'view=community&publication=999', 'not_visible');
slc('unavailable Community detail is one neutral 404 that does not reflect the requested identity',
    $notVisible['status'] === 404
    && str_contains($notVisible['html'], 'That publication is not available in this view.')
    && !str_contains($notVisible['html'], '999'));

$mineDetail = script_library_controller_run($root, 'GET', 'view=mine&publication=42');
slc('Mine detail escapes owned withdrawal evidence but never renders actor identifiers',
    $mineDetail['status'] === 200
    && str_contains($mineDetail['html'], '&lt;/dd&gt;&lt;script&gt;reason_attack&lt;/script&gt;')
    && !str_contains($mineDetail['html'], '</dd><script>reason_attack</script>')
    && !str_contains($mineDetail['html'], 'private_actor_sentinel')
    && !str_contains($mineDetail['html'], 'private_withdrawer_sentinel'));

$builtInList = script_library_controller_run($root, 'GET', 'view=built-in');
slc('Built-in list performs no library or global-count gather and remains escaped and body-free',
    $builtInList['status'] === 200
    && slc_event_names($builtInList) === ['https', 'admin', 'layout_header', 'layout_footer']
    && ($builtInList['events'][2]['detail']['global_alert_count'] ?? null) === false
    && ($builtInList['events'][2]['detail']['sensitive'] ?? null) === true
    && str_contains($builtInList['html'], '&lt;img src=x onerror=alert(&quot;builtin_name_attack&quot;)&gt;')
    && !str_contains($builtInList['html'], 'builtin_body_attack')
    && !str_contains($builtInList['html'], 'self_heal_sentinel'));

$builtInDetail = script_library_controller_run($root, 'GET', 'view=built-in&entry=fixture_builtin');
slc('Built-in detail escapes the exact body without adding an operational call',
    $builtInDetail['status'] === 200
    && slc_event_names($builtInDetail) === ['https', 'admin', 'layout_header', 'layout_footer']
    && str_contains($builtInDetail['html'], '&lt;/pre&gt;&lt;script&gt;builtin_body_attack&lt;/script&gt;')
    && !str_contains($builtInDetail['html'], '</pre><script>builtin_body_attack</script>'));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
