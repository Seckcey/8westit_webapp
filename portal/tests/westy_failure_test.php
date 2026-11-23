<?php
/** Westy provider-failure contract: hermetic SQLite, private config, and no network. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function westy_failure_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function westy_failure_throws(callable $callback, string $class): bool
{
    try { $callback(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-westy-failure-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cleanup = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)) return;
    if (!str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if (is_link($entry->getPathname()) || $entry->isFile()) @unlink($entry->getPathname());
        elseif ($entry->isDir()) @rmdir($entry->getPathname());
    }
    @rmdir($real);
};
register_shutdown_function($cleanup);

$libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
$configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach (['bootstrap.php', 'tenancy.php', 'westy_failure.php'] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$fixtureConfig = <<<'PHP'
<?php
return [
    'db' => ['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'unused','charset'=>'utf8mb4'],
    'tenancy' => ['mode'=>'pool'],
    'westy_failure_reporting' => [
        'enabled'=>false,
        'tenant_slugs'=>[],
        'services'=>[],
        'endpoint'=>'https://safeharbor.8westit.com/api/svc/westy.php',
        'hmac_secret'=>'CHANGE_ME_DEDICATED_WESTY_FAILURE_HMAC_SECRET',
        'timeout_seconds'=>12,
    ],
];
PHP;
if (file_put_contents($configDir . DIRECTORY_SEPARATOR . 'config.php', $fixtureConfig) !== strlen($fixtureConfig)) {
    fwrite(STDERR, "Could not write fixture config.\n"); exit(2);
}
require_once $libDir . DIRECTORY_SEPARATOR . 'westy_failure.php';

$uuids = [];
for ($i = 0; $i < 32; $i++) $uuids[] = mp_westy_failure_uuidv4();
westy_failure_check(count(array_unique($uuids)) === 32
    && count(array_filter($uuids, 'mp_westy_failure_uuidv4_valid')) === 32,
    'event ids are unique lower-case RFC4122 UUIDv4 values');
westy_failure_check(!mp_westy_failure_uuidv4_valid(strtoupper($uuids[0])),
    'noncanonical event ids are refused');

$dirty = "email owner@example.com token=supersecret sk-abcdefghijklmnop https://bad.test/x?q=s "
    . '"' . str_repeat('customer body ', 8) . '" ' . str_repeat('A', 80);
$scrubbed = mp_westy_failure_scrub_detail($dirty);
westy_failure_check(!str_contains($scrubbed, 'owner@example.com')
    && !str_contains($scrubbed, 'supersecret')
    && !str_contains($scrubbed, 'sk-abcdefghijklmnop')
    && !str_contains($scrubbed, 'bad.test')
    && !str_contains($scrubbed, str_repeat('A', 80))
    && mb_strlen($scrubbed, 'UTF-8') <= 500,
    'scrubber removes email, credentials, URLs, quoted bodies and token-shaped blobs');

$payload = mp_westy_failure_payload(
    'openai', 'gpt-5.2', 'provider_call_failed', 'AI provider request failed.',
    '2026-08-27T12:00:00Z'
);
westy_failure_check(array_keys($payload) === ['event','app','surface','occurred_at','failure']
    && array_keys($payload['failure']) === ['provider','model','http_status','error_class','error_detail']
    && $payload['event'] === 'failure' && $payload['app'] === 'milepost'
    && $payload['surface'] === 'westy_chat' && $payload['failure']['http_status'] === 0,
    'wire payload is the exact failure-only Safeharbor shape');
westy_failure_check(mp_westy_failure_event_valid($payload)
    && !mp_westy_failure_event_valid($payload + ['event_id'=>$uuids[0]])
    && !mp_westy_failure_event_valid(array_replace_recursive($payload, ['failure'=>['http_status'=>500]]))
    && !mp_westy_failure_event_valid(array_replace_recursive($payload, ['failure'=>['error_detail'=>'Customer Echo Incorporated']]))
    && !mp_westy_failure_event_valid(array_merge($payload, ['event'=>'resolved'])),
    'validator rejects extra identity, provider HTTP claims, provider-authored detail, and every non-failure event');

$raw = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
$signed = mp_westy_failure_sign_request($raw, 'fixture-secret', 1787832000);
westy_failure_check($signed === [
    'timestamp'=>'1787832000',
    'signature'=>hash_hmac('sha256', "1787832000\n" . $raw, 'fixture-secret'),
], 'HMAC matches Safeharbor timestamp-newline-body authentication');
westy_failure_check(mp_westy_failure_backoff_seconds(1) === 60
    && mp_westy_failure_backoff_seconds(2) === 300
    && mp_westy_failure_backoff_seconds(3) === 900
    && mp_westy_failure_backoff_seconds(4) === 3600
    && mp_westy_failure_backoff_seconds(10) === 3600,
    'retry schedule is 1m, 5m, 15m, then 1h');

$receipt = '{"ok":true,"ticket":44,"action":"created"}';
westy_failure_check(mp_westy_failure_validate_response($receipt, 200) === null
    && mp_westy_failure_validate_response('{"ok":true,"ticket":null,"action":"ignored"}', 200) === null,
    'only exact typed created/updated/ignored Safeharbor receipts succeed');
westy_failure_check(mp_westy_failure_validate_response('{"ok":true,"ticket":"44","action":"created"}', 200) === 'invalid_response'
    && mp_westy_failure_validate_response('{"ok":true,"ticket":44,"action":"closed"}', 200) === 'invalid_response'
    && mp_westy_failure_validate_response('{"ok":true,"ticket":44,"action":"created","extra":1}', 200) === 'invalid_response'
    && mp_westy_failure_validate_response($receipt, 201) === 'http_201',
    'coerced, closing, extra-key, and broad-2xx receipts fail');

global $CONFIG;
westy_failure_check(mp_westy_failure_dispatch_enabled() === false
    && mp_westy_failure_dispatch_allowlists() === ['tenant_slugs'=>[], 'services'=>[]]
    && mp_westy_failure_dispatch_transport() === null,
    'fresh configuration is dark with empty route lists and no usable secret');
$CONFIG['westy_failure_reporting']['enabled'] = true;
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['8west'];
$CONFIG['westy_failure_reporting']['services'] = ['milepost-westy'];
$CONFIG['westy_failure_reporting']['hmac_secret'] = str_repeat('a', 64);
westy_failure_check(mp_westy_failure_dispatch_enabled()
    && mp_westy_failure_route_allowed(mp_westy_failure_dispatch_allowlists_required(), '8west')
    && mp_westy_failure_dispatch_transport() === [
        'endpoint'=>MP_WESTY_FAILURE_ENDPOINT, 'hmac_secret'=>str_repeat('a', 64), 'timeout_seconds'=>12,
    ], 'network route needs enabled plus exact tenant, exact service, endpoint, and dedicated secret');
$CONFIG['westy_failure_reporting']['services'] = ['milepost'];
westy_failure_check(mp_westy_failure_dispatch_allowlists() === null,
    'existing alert service identity cannot open the Westy route');
$CONFIG['westy_failure_reporting']['services'] = ['milepost-westy'];
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['8west','8west'];
westy_failure_check(mp_westy_failure_dispatch_allowlists() === null,
    'duplicate tenant routes invalidate the entire configuration');
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['other'];
westy_failure_check(mp_westy_failure_dispatch_allowlists() === null,
    'a non-dogfood tenant cannot activate this release');
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['8west','other'];
westy_failure_check(mp_westy_failure_dispatch_allowlists() === null,
    'multi-tenant expansion is refused until the replay contract is upgraded');
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['8west'];
$CONFIG['westy_failure_reporting']['endpoint'] = 'https://example.invalid/api/svc/westy.php';
westy_failure_check(mp_westy_failure_dispatch_transport() === null,
    'lookalike receiver hosts cannot receive frozen failures');
$CONFIG['westy_failure_reporting']['endpoint'] = MP_WESTY_FAILURE_ENDPOINT;

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY,slug TEXT NOT NULL,status TEXT NOT NULL)");
$pdo->exec("CREATE TABLE westy_provider_health (
    tenant_id INTEGER NOT NULL,provider TEXT NOT NULL,model TEXT NOT NULL,surface TEXT NOT NULL,
    health_state TEXT NOT NULL DEFAULT 'healthy',consecutive_failures INTEGER NOT NULL DEFAULT 0,
    first_failure_at TEXT NULL,last_failure_at TEXT NULL,last_success_at TEXT NULL,last_occurred_at TEXT NULL,
    last_failure_event_id TEXT NULL,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(tenant_id,provider,model,surface))");
$pdo->exec("CREATE TABLE westy_failure_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,event_id TEXT NOT NULL UNIQUE,
    payload_json TEXT NOT NULL,payload_sha256 TEXT NOT NULL,attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 10,last_error TEXT NOT NULL DEFAULT '',last_http_status INTEGER NULL,
    next_attempt_at TEXT NOT NULL,delivered_at TEXT NULL,dead_lettered_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO tenants(id,slug,status) VALUES(1,'8west','active'),(2,'other','active')");
tenant_bind(1);

$providerReflected = 'Provider echoed Customer Echo Incorporated and endpoint WORKSTATION-7.';
$localAuditOnly = mp_westy_failure_scrub_detail($providerReflected);
$first = mp_westy_failure_record(
    $pdo, 1, $uuids[0], 'openai', 'gpt-5.2', 'provider_call_failed', 1787832000
);
$second = mp_westy_failure_record(
    $pdo, 1, $uuids[1], 'openai', 'gpt-5.2', 'provider_call_failed', 1787832000
);
$health = $pdo->query("SELECT * FROM westy_provider_health WHERE tenant_id=1")->fetch();
$frozenRows = $pdo->query('SELECT payload_json FROM westy_failure_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
westy_failure_check($first['enqueued'] && $second['enqueued']
    && $first['occurred_at'] === '2026-08-27T12:00:00Z'
    && $second['occurred_at'] === '2026-08-27T12:00:01Z'
    && (int)$health['consecutive_failures'] === 2 && $health['health_state'] === 'failing'
    && (int)$pdo->query('SELECT COUNT(*) FROM westy_failure_outbox')->fetchColumn() === 2,
    'two real same-second failures get distinct monotonic wire times and durable health counts');
westy_failure_check(str_contains($localAuditOnly, 'Customer Echo Incorporated')
    && !str_contains(implode("\n", $frozenRows), 'Customer Echo Incorporated')
    && !str_contains(implode("\n", $frozenRows), 'WORKSTATION-7')
    && str_contains((string)$frozenRows[0], 'AI provider request failed.'),
    'provider-reflected customer and endpoint text remains local and never enters frozen payload bytes');
$beforeReplay = json_encode([$health, $pdo->query('SELECT * FROM westy_failure_outbox ORDER BY id')->fetchAll()]);
$replay = mp_westy_failure_record(
    $pdo, 1, $uuids[0], 'openai', 'gpt-5.2', 'provider_call_failed', 1787832999
);
$afterReplay = json_encode([
    $pdo->query("SELECT * FROM westy_provider_health WHERE tenant_id=1")->fetch(),
    $pdo->query('SELECT * FROM westy_failure_outbox ORDER BY id')->fetchAll(),
]);
westy_failure_check(!$replay['enqueued'] && $replay['occurred_at'] === $first['occurred_at']
    && $beforeReplay === $afterReplay,
    'exact event-id replay returns the frozen event with zero database writes');
westy_failure_check(westy_failure_throws(
    fn() => mp_westy_failure_record(
        $pdo, 1, $uuids[0], 'openai', 'gpt-5.2', 'empty_response', 1787832000
    ), TenantLifecycleInvalid::class
), 'same event id with changed facts is refused');
$applicationFrozenBefore = json_encode($pdo->query(
    'SELECT tenant_id,event_id,payload_json,payload_sha256 FROM westy_failure_outbox ORDER BY id'
)->fetchAll());

$rowsBeforeSuccess = (int)$pdo->query('SELECT COUNT(*) FROM westy_failure_outbox')->fetchColumn();
mp_westy_failure_record_success($pdo, 1, 'openai', 'gpt-5.2', 1787832002);
$healthy = $pdo->query("SELECT * FROM westy_provider_health WHERE tenant_id=1")->fetch();
westy_failure_check($healthy['health_state'] === 'healthy' && (int)$healthy['consecutive_failures'] === 0
    && $healthy['first_failure_at'] === null
    && $healthy['last_occurred_at'] === '2026-08-27 12:00:01'
    && (int)$pdo->query('SELECT COUNT(*) FROM westy_failure_outbox')->fetchColumn() === $rowsBeforeSuccess,
    'success changes local health only and never creates a close/resolve delivery');

$CONFIG['westy_failure_reporting']['tenant_slugs'] = [];
$calls = 0;
$sentBodies = [];
$sender = static function (string $body, ?string &$error, ?int &$status, ?bool &$terminal) use (&$calls, &$sentBodies): bool {
    $calls++; $sentBodies[]=$body; $status=200; $terminal=false; return true;
};
$blocked = mp_westy_failure_dispatch_due($pdo, 10, $sender);
westy_failure_check($blocked === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $calls === 0,
    'enabled transport with no tenant canary performs no send and consumes no attempt');
$CONFIG['westy_failure_reporting']['tenant_slugs'] = ['8west'];
$delivered = mp_westy_failure_dispatch_due($pdo, 1, $sender);
westy_failure_check($delivered === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0] && $calls === 1,
    'allowlisted worker delivers one frozen failure and records the strict receipt');
westy_failure_check(count($sentBodies) === 1
    && !str_contains($sentBodies[0], 'Customer Echo Incorporated')
    && !str_contains($sentBodies[0], 'WORKSTATION-7')
    && str_contains($sentBodies[0], 'AI provider request failed.'),
    'dispatcher bytes contain only the fixed class-derived diagnostic');

$pdo->exec("UPDATE westy_failure_outbox SET next_attempt_at='2000-01-01 00:00:00' WHERE delivered_at IS NULL");
$retrySender = static function (string $body, ?string &$error, ?int &$status, ?bool &$terminal): bool {
    $error='invalid_response'; $status=200; $terminal=false; return false;
};
$retry = mp_westy_failure_dispatch_due($pdo, 10, $retrySender);
$retriedRow = $pdo->query("SELECT * FROM westy_failure_outbox WHERE delivered_at IS NULL")->fetch();
westy_failure_check($retry === ['due'=>1,'sent'=>0,'failed'=>1,'dead'=>0]
    && (int)$retriedRow['attempts'] === 1 && $retriedRow['last_error'] === 'invalid_response'
    && $retriedRow['last_http_status'] === 200 && $retriedRow['dead_lettered_at'] === null,
    'malformed HTTP 200 response retries with a bounded code and stores no response body');
$pdo->exec("UPDATE westy_failure_outbox SET next_attempt_at='2000-01-01 00:00:00' WHERE delivered_at IS NULL");
$terminalSender = static function (string $body, ?string &$error, ?int &$status, ?bool &$terminal): bool {
    $error='http_401'; $status=401; $terminal=true; return false;
};
$terminalResult = mp_westy_failure_dispatch_due($pdo, 10, $terminalSender);
$deadRow = $pdo->query("SELECT * FROM westy_failure_outbox WHERE delivered_at IS NULL")->fetch();
westy_failure_check($terminalResult === ['due'=>1,'sent'=>0,'failed'=>1,'dead'=>1]
    && (int)$deadRow['attempts'] === 2 && $deadRow['dead_lettered_at'] !== null
    && $deadRow['last_error'] === 'http_401',
    'authority failure dead-letters immediately and cannot retry under a wrong identity');
$applicationFrozenAfter = json_encode($pdo->query(
    'SELECT tenant_id,event_id,payload_json,payload_sha256 FROM westy_failure_outbox ORDER BY id'
)->fetchAll());
westy_failure_check($applicationFrozenBefore === $applicationFrozenAfter,
    'delivery updates bounded retry state without changing tenant, event, payload, or hash bytes');

$driftInsert = $pdo->prepare(
    'INSERT INTO westy_failure_outbox
        (tenant_id,event_id,payload_json,payload_sha256,next_attempt_at)
     VALUES(?,?,?,?,?)'
);
$driftInsert->execute([
    1, $uuids[4], (string)$frozenRows[0] . ' ', hash('sha256', (string)$frozenRows[0]),
    '2000-01-01 00:00:00',
]);
$driftCalls = 0;
$driftSender = static function (
    string $body, ?string &$error, ?int &$status, ?bool &$terminal
) use (&$driftCalls): bool { $driftCalls++; return true; };
westy_failure_check(westy_failure_throws(
    fn() => mp_westy_failure_dispatch_due($pdo, 10, $driftSender),
    TenantLifecycleInvalid::class
) && $driftCalls === 0,
    'dispatcher recomputes the payload SHA and refuses drift before network delivery');
$pdo->exec('DELETE FROM westy_failure_outbox WHERE event_id=' . $pdo->quote($uuids[4]));

tenant_unbind();
$scopeProof = tenant_scope(2, static function () use ($pdo, $uuids): array {
    $otherResult = mp_westy_failure_record(
        $pdo, 2, $uuids[2], 'openai', 'gpt-5.2', 'empty_response', 1787832000
    );
    $wrongScope = westy_failure_throws(
        fn() => mp_westy_failure_record(
            $pdo, 1, $uuids[3], 'openai', 'gpt-5.2', 'empty_response', 1787832000
        ), InvalidArgumentException::class
    );
    return ['other'=>$otherResult, 'wrong_scope'=>$wrongScope];
});
westy_failure_check($scopeProof['other']['enqueued'] && $scopeProof['wrong_scope'],
    'writes require the exact bound active tenant and cannot cross scope');

$source = (string)file_get_contents($repoRoot . '/portal/public/api/assistant_chat.php');
$providerCallAt = strpos($source, 'ai_provider_complete($sys, $userTurn, westy_chat_schema(), $selection)');
$firstReporterUuidAt = strpos($source, 'mp_westy_failure_uuidv4()');
westy_failure_check(str_contains($source, '$selection = ai_resolve_selection([]);')
    && str_contains($source, 'ai_provider_complete($sys, $userTurn, westy_chat_schema(), $selection)')
    && str_contains($source, "(ai_config()['provider'] ?? '') !== 'stub'")
    && str_contains($source, '$providerCallWasEligible = $reportProviderFailure && ai_provider_ready($provider);')
    && str_contains($source, 'if ($providerCallWasEligible && empty($r[\'refusal\']))')
    && str_contains($source, "empty(\$r['refusal'])")
    && substr_count($source, 'mp_westy_failure_record(') === 2
    && str_contains($source, 'mp_westy_failure_record_success('),
    'chat endpoint reports failed and empty provider calls, skips setup failures/refusals, and records non-empty success');
westy_failure_check(is_int($providerCallAt) && is_int($firstReporterUuidAt)
    && $firstReporterUuidAt > $providerCallAt
    && substr_count($source, 'mp_westy_failure_uuidv4()') === 2,
    'optional reporter UUID generation occurs only after provider dispatch inside failure handling');
$flowStart = strpos($source, '$sys = westy_chat_system_prompt()');
$flowEnd = strpos($source, '// Phase 6.2b:', is_int($flowStart) ? $flowStart : 0);
$successfulFlow = is_int($flowStart) && is_int($flowEnd)
    ? substr($source, $flowStart, $flowEnd - $flowStart) : '';
$successHarness = <<<'PHP'
<?php
declare(strict_types=1);
$fixture_uuid_calls=0;
$fixture_health_calls=0;
$user = ['id' => 1, 'role' => 'tech'];
$msg = 'question';
$inv = [];
$userTurn = $msg;
$gtid = 1;
$uid = $user['id'];
function westy_chat_system_prompt(): string { return 'system'; }
function westy_drafts_grounding(array $inventory): string { return ''; }
function mp_help_westy_matches(array $user, string $message, ?PDO $pdo=null, ?bool &$available=null): array {
    $available = true;
    return [];
}
function mp_help_westy_rules(): string { return ''; }
function mp_help_westy_block(array $matches): string { return ''; }
function ai_resolve_selection(array $input): array {
    return ['provider'=>'openai','model'=>'gpt-5.2','effort'=>'medium'];
}
function ai_config(): array { return ['provider'=>'openai']; }
function ai_provider_ready(string $provider): bool { return true; }
function westy_chat_schema(): array { return ['type'=>'object']; }
function ai_provider_complete(string $system,string $user,array $schema,array $selection): array {
    return ['ok'=>true,'data'=>['reply'=>'normal answer','proposal'=>null]];
}
function mp_westy_failure_uuidv4(): string {
    $GLOBALS['fixture_uuid_calls']++;
    throw new RuntimeException('simulated UUID generator failure');
}
function mp_westy_failure_record(mixed ...$args): void { throw new RuntimeException('unexpected failure report'); }
function db(): stdClass { return new stdClass(); }
function mp_westy_failure_record_success(mixed ...$args): void { $GLOBALS['fixture_health_calls']++; }
function audit(mixed ...$args): void { }
function json_err(string $message,int $status): never { throw new RuntimeException('unexpected outward error'); }
PHP;
$successHarness .= "\n" . $successfulFlow
    . "\necho \$reply . '|' . \$fixture_uuid_calls . '|' . \$fixture_health_calls;\n";
$successHarnessPath = $fixture . DIRECTORY_SEPARATOR . 'successful-chat-reporter-order.php';
$successHarnessWritten = $successfulFlow !== ''
    && file_put_contents($successHarnessPath, $successHarness) === strlen($successHarness);
$successHarnessResult = ['status'=>-1,'output'=>''];
if ($successHarnessWritten) {
    $process = proc_open(
        [PHP_BINARY, $successHarnessPath],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes
    );
    if (is_resource($process)) {
        fclose($pipes[0]);
        $successHarnessResult['output']=(string)stream_get_contents($pipes[1])
            . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $successHarnessResult['status']=proc_close($process);
    }
}
westy_failure_check($successHarnessResult === ['status'=>0,'output'=>'normal answer|0|1'],
    'a throwing reporter UUID generator is never reached and cannot alter a normal successful chat');
westy_failure_check(!preg_match('/mp_westy_failure_record\([^;]*(?:\$msg|\$hist|\$userTurn|\$reply)/s', $source),
    'chat text and provider reply are never arguments to the failure reporter');
westy_failure_check(!preg_match('/mp_westy_failure_record\([^;]*(?:\$why|\$safeWhy)/s', $source)
    && !str_contains($source, "'provider_call_failed', \$safeWhy"),
    'provider-authored error text remains in the local audit and never becomes a frozen failure argument');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
