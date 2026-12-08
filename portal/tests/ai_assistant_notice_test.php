<?php
/** Stale approval notices. Real approval, tenancy and audit code with private storage and signed in-process ID answers. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/fixtures/ai_role_transports.php';

$root = sys_get_temp_dir() . '/mp-assistant-notice-' . bin2hex(random_bytes(8));
mkdir($root . '/lib/tenant_ai', 0700, true);
mkdir($root . '/config', 0700, true);
$files = ['ai_assistant_notice.php', 'ai.php', 'ai_assistant_routing.php', 'tenancy.php', 'automation_approval.php', 'westy_credentials.php',
    'mailer.php', 'tenant_ai/tenant_ai_contract.php', 'tenant_ai/tenant_ai_client.php',
    'tenant_ai/tenant_ai_provider.php', 'tenant_ai/tenant_ai_runner.php'];
register_shutdown_function(static function () use ($root, $files): void {
    foreach ($files as $file) if (is_file($root . '/lib/' . $file)) unlink($root . '/lib/' . $file);
    foreach (['lib/bootstrap.php', 'config/config.php'] as $file) if (is_file($root . '/' . $file)) unlink($root . '/' . $file);
    foreach (['/lib/tenant_ai', '/lib', '/config', ''] as $dir) rmdir($root . $dir);
});
foreach ($files as $file) copy(__DIR__ . '/../lib/' . $file, $root . '/lib/' . $file);
// Supply the same fixture PDO to the gate and the review card. Keep the real audit writer and schema probe.
$bootstrap = str_replace('function db(): PDO', 'function unused_notice_fixture_db(): PDO',
    file_get_contents(__DIR__ . '/../lib/bootstrap.php'), $count);
if ($count !== 1) throw new LogicException('Missing database fixture seam');
file_put_contents($root . '/lib/bootstrap.php', $bootstrap);
file_put_contents($root . '/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool']];");
s15_fixture_transports($root . '/lib');
function db(): PDO { return $GLOBALS['noticePdo']; }
function westy_policy_read(PDO $pdo, bool $lock = false): array { return []; }
require $root . '/lib/ai_assistant_notice.php';

$checks = 0;
function notice_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException('FAIL ' . $name);
    ++$GLOBALS['checks'];
}

$fingerprint = hash('sha256', 'first fixture configuration');
$approved = ['id' => '10', 'fingerprint' => $fingerprint, 'decision' => 'approved'];
$rejected = ['id' => 9, 'fingerprint' => str_repeat('b', 64), 'decision' => 'rejected'];
$history = [$approved, $rejected];
foreach (['active', 'internal_legacy'] as $status) {
    notice_check(ai_assistant_notice_due(MP_APPROVAL_STALE, $history, $status, true), 'latest approval on ' . $status);
}
notice_check(!ai_assistant_notice_due(MP_APPROVAL_STALE, $history, 'active', false), 'AI off');
foreach (['unavailable', 'needs_setup', 'unknown', ''] as $status) {
    notice_check(!ai_assistant_notice_due(MP_APPROVAL_STALE, $history, $status, true), 'ineligible ID status ' . $status);
}
foreach ([MP_APPROVAL_APPROVED, MP_APPROVAL_UNREVIEWED, MP_APPROVAL_REJECTED, MP_APPROVAL_STORAGE, MP_APPROVAL_MALFORMED] as $state) {
    notice_check(!ai_assistant_notice_due($state, $history, 'active', true), 'ineligible gate state ' . $state);
}
foreach ([null, [], [2 => $approved], [$approved, ['id' => '11'] + $rejected], [$approved, null],
    [$approved, ['id' => '010'] + $rejected], [$approved, ['decision' => 'unknown'] + $rejected],
    [$approved, ['fingerprint' => []] + $rejected], [$approved, ['fingerprint' => $fingerprint . "\n"] + $rejected],
    [['fingerprint' => strtoupper($fingerprint)] + $approved]] as $bad) {
    notice_check(!ai_assistant_notice_due(MP_APPROVAL_STALE, $bad, 'active', true), 'ineligible or malformed history');
}
foreach ([0, '000', -2, 1.5, true, null, '+2', '1e2', []] as $badId) {
    notice_check(!ai_assistant_notice_due(MP_APPROVAL_STALE, [['id' => $badId] + $approved], 'active', true), 'invalid decision ID');
}
notice_check(ai_assistant_notice_due(MP_APPROVAL_STALE, [
    ['id' => '18446744073709551614'] + $rejected, ['id' => '18446744073709551615'] + $approved,
], 'active', true), 'digit-string IDs retain their ordering without integer overflow');

$ref = ai_assistant_notice_ref($fingerprint);
$other = ai_assistant_notice_ref($rejected['fingerprint']);
notice_check(preg_match('/\A[0-9a-f]{16}\z/', $ref) === 1 && !str_contains($fingerprint, $ref), 'short opaque reference');
notice_check(ai_assistant_notice_ref($fingerprint) === $ref && $other !== $ref, 'stable reference for the same digest only');
foreach (['', substr($fingerprint, 1), $fingerprint . "\n", str_repeat('z', 64), strtoupper($fingerprint)] as $bad) {
    notice_check(ai_assistant_notice_ref($bad) === '', 'invalid fingerprint');
}

$now = 1750000000;
$row = static fn(string $detail, int $at): array => ['detail' => $detail, 'created_at' => gmdate('Y-m-d H:i:s', $at)];
$sent = "ref=$ref result=sent recipients=2";
$failed = $row("ref=$ref result=failed recipients=2", $now);
$attempt = static fn(int $id): array => ['id' => $id] + $row("ref=$ref result=attempt recipients=2", $now);
$outcome = $row("ref=$ref result=failed recipients=2 attempt_id=14", $now);
foreach ([
    ['send', []], ['skip', [$row($sent, $now)]], ['skip', [$row("ref=$ref result=no_recipients recipients=0", $now)]],
    ['send', [$row("ref=$other result=sent recipients=1", $now)]],
    ['send', [$row($sent, $now - MP_ASSISTANT_NOTICE_LOOKBACK_S)]],
    ['skip', [$row($sent, $now - MP_ASSISTANT_NOTICE_LOOKBACK_S + 1)]],
    ['skip', [$row($sent, $now + 300)]],
    ['send', [$failed, $failed]], ['skip', [$failed, $failed, $failed]],
    ['send', [$failed, $outcome, $attempt(14)]], ['skip', [$failed, $failed, $attempt(14)]],
    ['skip', [$attempt(16), $outcome, $attempt(14), $attempt(10)]], ['skip', [$failed, $failed, $outcome]],
    ['send', [$row("prefix $sent", $now), $row($sent . "\n", $now), $row("ref=a$ref result=sent recipients=1", $now),
        $row("ref=$ref result=sent recipients=1x", $now), $row("$sent attempt_id=14", $now), [], ['detail' => []]]],
    ['send', [$failed, $failed, $row("ref=$ref result=failed recipients=2 attempt_id=14\n", $now),
        $row("ref=$ref result=failed recipients=2 attempt_id=0", $now)]],
] as [$expected, $rows]) {
    notice_check(ai_assistant_notice_plan($rows, $ref, $now) === $expected, 'seven-day delivery plan ' . $expected);
}
notice_check(ai_assistant_notice_plan([], 'invalid', $now) === 'skip', 'invalid reference');

$review = [
    'subject' => ['provider' => 'openai', 'model' => 'base-model', 'tenant_ai_auth' => 'subscription',
        'system_prompt' => 'private instructions', 'diag_prompt' => 'private diagnostics'],
    'roles' => [
        ['role_label' => 'Reviewer', 'provider_label' => 'Anthropic', 'model_label' => "Review\r\nModel", 'auth' => 'api_key'],
        ['role_label' => 'Supervisor', 'provider_label' => 'OpenAI', 'model_label' => 'Supervisor Model', 'auth' => 'subscription'],
    ],
    'explanation' => 'The reviewer needs approval.', 'fingerprint' => $fingerprint,
    'history' => [['note' => 'private decision note']], 'endpoint' => 'https://private.example.invalid',
    'api_key' => 'private fixture key', 'runner' => ['connection' => 'private fixture reference'], 'credential_version' => 'private version',
];
[$subject, $body] = ai_assistant_notice_message($review, 'https://portal.example.invalid:8443/');
notice_check(str_ends_with($body, "Only an administrator can approve this configuration. This email carries no credentials.\n"),
    'the closing line explains who can approve and that the message carries no credentials');
foreach (['base-model', 'Reviewer', 'Review Model', 'Supervisor', 'Supervisor Model', 'Anthropic', 'subscription', 'API key',
    $review['explanation'], 'https://portal.example.invalid:8443/automation_approvals.php'] as $expected) {
    notice_check(str_contains($body, $expected), 'expected public fact ' . $expected);
}
notice_check(!str_contains($subject . $body, 'private') && !str_contains($body, "\nModel")
    && preg_match('/[0-9a-f]{64}/i', $subject . $body) === 0, 'private fields stay out of mail');
foreach (['http://hidden.invalid', 'https://hidden.invalid/path', 'https://hidden.invalid?query',
    'https://hidden.invalid#fragment', 'https://name@hidden.invalid', "https://hidden.invalid\r\n"] as $badUrl) {
    [, $plain] = ai_assistant_notice_message($review, $badUrl);
    notice_check(str_contains($plain, 'automation_approvals.php') && !str_contains($plain, 'hidden.invalid'), 'bare HTTPS origin only');
}
$review['subject']['model'] = $fingerprint;
$review['roles'] = [];
$review['roles_unavailable'] = true;
[, $body] = ai_assistant_notice_message($review, '');
notice_check(!str_contains($body, $fingerprint) && str_contains(strtolower($body), 'could not be read'), 'unknown roles and fingerprint-shaped labels');
foreach (['https://private.example.invalid/api', 'sk-' . str_repeat('s', 24), 'c_' . str_repeat('x', 36)] as $sensitive) {
    [, $body] = ai_assistant_notice_message(['subject' => ['provider' => 'openai', 'model' => 'ordinary-model'],
        'roles' => [['role_label' => 'Reviewer', 'model_label' => $sensitive, 'model' => 'safe-fallback']]], '');
    notice_check(!str_contains($body, $sensitive) && str_contains($body, 'safe-fallback'), 'sensitive-looking role label uses the public model ID');
}
[, $body] = ai_assistant_notice_message(['subject' => ['provider' => 'xai', 'model' => 'xai-model'],
    'roles' => [['role_label' => 'Reviewer', 'model_label' => '0', 'provider_label' => 'xAI']]], '');
notice_check(str_contains($body, 'xai-model') && str_contains($body, 'xAI, 0 ('), 'short public model labels retain their spelling');
$legacy = ['provider' => 'anthropic', 'model' => 'legacy-model'];
[, $legacyBody] = ai_assistant_notice_message(['subject' => $legacy], '');
[, $v1Body] = ai_assistant_notice_message(['subject' => $legacy + ['tenant_ai_effort' => 'low']], '');
notice_check(str_contains($v1Body, 'API key') && str_contains($legacyBody, 'local connection') && !str_contains($legacyBody, 'API key'),
    'a v1 answer uses an API key, while local legacy authentication is absent from the card');

// Observe the real audit SELECT and allow a concurrent admin or ID change after it.
class NoticeFixtureStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if (preg_match('/^SELECT\b.*\bFROM audit_log\b/is', $this->queryString)) {
            $GLOBALS['noticeReads'][] = [$this->queryString, $params];
            $after = $GLOBALS['afterNoticeRead'] ?? null;
            unset($GLOBALS['afterNoticeRead']);
            if ($after !== null) $after();
        }
        return $ok;
    }
}
if (!isset($noticePdo)) {
    $dsn = 'sqlite:file:mp-notice-' . bin2hex(random_bytes(8)) . '?mode=memory&cache=shared';
    $noticePdo = new PDO($dsn);
    $noticeReader = new PDO($dsn);
}
$p = $noticePdo;
$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$p->setAttribute(PDO::ATTR_STATEMENT_CLASS, [NoticeFixtureStatement::class]);
$mysql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
$id = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
$clock = 1750000000;
$auditTime = gmdate('Y-m-d H:i:s', $clock);
$p->exec("CREATE TABLE automation_approval_decisions (id $id, tenant_id INT, subject_type VARCHAR(20), subject_id INT,
    fingerprint CHAR(64), decision VARCHAR(16), note TEXT, decided_by INT, decided_at DATETIME DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE users (id INT PRIMARY KEY, tenant_id INT, email VARCHAR(190), is_active INT, role VARCHAR(20));
    CREATE TABLE tenant_settings (tenant_id INT PRIMARY KEY, alert_email_to TEXT);
    CREATE TABLE audit_log (id $id, tenant_id INT, user_id INT, agent_id INT, action VARCHAR(64), detail VARCHAR(512),
        ip VARCHAR(45), created_at DATETIME NOT NULL DEFAULT '$auditTime');
    CREATE INDEX idx_audit_tenant_created ON audit_log (tenant_id, created_at);
    INSERT INTO users VALUES (1,21,'admin@example.invalid',1,'admin'),(2,22,'other-admin@example.invalid',1,'admin'),
        (3,21,'disabled@example.invalid',0,'admin'),(4,21,'tech@example.invalid',1,'tech'),
        (5,21,'ALERT@example.invalid',1,'admin'),(6,21,'malformed',1,'admin')");
$settings = $p->prepare('INSERT INTO tenant_settings VALUES (?,?)');
$settings->execute([21, '["alert@example.invalid","bad"]']);
$settings->execute([22, '["other-alert@example.invalid"]']);
$record = $p->prepare("INSERT INTO automation_approval_decisions (tenant_id,subject_type,subject_id,fingerprint,decision,note)
    VALUES (?,'assistant',?,?,?,'private decision note')");
$audit = static fn(): array => $p->query('SELECT id,tenant_id,user_id,agent_id,action,detail FROM audit_log ORDER BY id')->fetchAll();
$decisions = static fn(): array => $p->query('SELECT * FROM automation_approval_decisions ORDER BY id')->fetchAll();
$messages = [];
$mail = static function (array $to, string $subject, string $body, ?string &$error) use (&$messages): bool {
    $messages[] = [$to, $subject, $body];
    return true;
};
$tick = static fn(?callable $send = null): string => ai_assistant_notice_tick($p, $send ?? $mail, $clock);
$current = static fn(): string => ai_assistant_fingerprint(ai_assistant_material(), true);
$noticeReads = [];
s15_reset_ai();
$CONFIG['base_url'] = 'https://portal.example.invalid';
// Signed version 2 base with a selectable model. No status request needs a credential.
$model = 'gpt-6-luna';
$s15_ai['change_reply'] = static function (array $answer) use (&$model): array {
    if ($answer['status'] !== 'active') return $answer;
    unset($answer['catalog']);
    $answer['version'] = 2;
    $answer['model'] = $model;
    $answer['auth'] = 'api_key';
    $answer['model_info'] = ['label' => 'Fixture model', 'efforts' => ['low'], 'default_effort' => 'low',
        'max_input_tokens' => 16000, 'max_output_tokens' => 4000, 'capabilities' => ['text', 'structured'],
        'rates_basis' => 'provider', 'rates' => ['input' => 1, 'cached_input' => 0, 'cache_write' => 0,
            'cache_write_1h' => 0, 'output' => 1]];
    return $answer;
};

tenant_scope(21, static function () use ($p, $noticeReader, $mysql, $audit, $decisions, $record, $tick, $current, $clock,
    &$model, &$messages, &$noticeReads): void {
    $initial = $current();
    $record->execute([21, MP_ASSISTANT_SUBJECT_ID, $initial, 'approved']);
    $before = $decisions();
    notice_check($tick() === 'not_due' && !$messages && !$noticeReads && !$audit(), 'approved configuration does no notification work');
    $model = 'gpt-6.1-sol';
    notice_check($tick() === 'not_due' && !$noticeReads, 'a carried approval also does no notification work');
    $model = 'fixture-held-model';
    $fp = $current();
    $expected = 'ref=' . ai_assistant_notice_ref($fp) . ' result=sent recipients=2';
    $GLOBALS['s15_ai']['status'] = 'unavailable';
    notice_check($tick() === 'not_due' && !$messages && !$noticeReads && !$audit(), 'ID unavailable is quiet');
    $GLOBALS['s15_ai']['status'] = 'active';
    $normalReply = $GLOBALS['s15_ai']['change_reply'];
    $dropReply = static function (int $at) use ($normalReply): void {
        $reads = 0;
        $GLOBALS['s15_ai']['change_reply'] = static function (array $answer) use ($normalReply, &$reads, $at): array {
            return ++$reads === $at ? [] : $normalReply($answer);
        };
    };
    $dropReply(2);
    notice_check($tick() === 'not_due' && !$noticeReads && !$audit(), 'a missing ID status before the audit read is quiet');
    $dropReply(3);
    notice_check($tick() === 'not_due' && !$noticeReads && !$audit(), 'an unreadable material snapshot never reaches the audit lookup');
    $GLOBALS['s15_ai']['change_reply'] = $normalReply;
    $p->beginTransaction();
    notice_check($tick() === 'unavailable' && $p->inTransaction() && !$noticeReads && !$messages, 'caller owns its open transaction');
    $p->rollBack();
    $foreign = $p->prepare('INSERT INTO audit_log (tenant_id,action,detail,created_at) VALUES (?,?,?,?)');
    $at = gmdate('Y-m-d H:i:s', $clock);
    $foreign->execute([22, MP_ASSISTANT_NOTICE_ACTION, $expected, $at]);
    $foreign->execute([21, 'unrelated_action', $expected, $at]);
    notice_check($tick() === 'sent' && count($messages) === 1, 'foreign tenant and action cannot suppress this delivery');
    [$to, $subject, $body] = $messages[0];
    notice_check($to === ['alert@example.invalid', 'admin@example.invalid'], 'only this tenant’s active admins and configured recipients');
    notice_check(str_contains($body, $model) && str_contains($body, 'has not been reviewed')
        && !str_contains($subject . $body, $fp) && !str_contains($body, 'private decision note'), 'actual card supplies safe model and reason');
    $rows = $audit();
    notice_check(count($rows) === 4 && $rows[2]['detail'] === str_replace('result=sent', 'result=attempt', $expected)
        && $rows[3]['detail'] === $expected, 'one attempt and one confirmed delivery');
    foreach (array_slice($rows, 2) as $receipt) {
        notice_check((int)$receipt['tenant_id'] === 21 && $receipt['user_id'] === null && $receipt['agent_id'] === null
            && $receipt['action'] === MP_ASSISTANT_NOTICE_ACTION, 'exact tenant system audit');
    }
    notice_check($tick() === 'skipped' && count($messages) === 1 && $audit() === $rows, 'next tick skips');
    // Unrelated and malformed rows must not push a valid receipt past a query limit.
    for ($i = 0; $i < 140; ++$i) {
        $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, $expected . ' trailing junk', $at]);
    }
    notice_check($tick() === 'skipped' && count($messages) === 1, 'bounded reads still find an older valid receipt');
    $p->prepare('UPDATE audit_log SET created_at=? WHERE detail=? AND tenant_id=21')
        ->execute([gmdate('Y-m-d H:i:s', $clock - MP_ASSISTANT_NOTICE_LOOKBACK_S), $expected]);
    notice_check($tick() === 'sent' && count($messages) === 2, 'weekly reminder despite malformed rows');

    $model = 'second-held-model';
    notice_check($tick() === 'sent' && count($messages) === 3, 'new configuration gets a separate notice immediately');
    notice_check($decisions() === $before, 'delivery, deduplication and reminders never write approval history');
    $record->execute([21, MP_ASSISTANT_SUBJECT_ID, $current(), 'approved']);
    notice_check($tick() === 'not_due' && count($messages) === 3, 'admin approved this exact configuration');
    $model = 'third-held-model';
    $record->execute([21, MP_ASSISTANT_SUBJECT_ID, $initial, 'rejected']);
    $rows = $audit();
    notice_check($tick() === 'not_due' && $audit() === $rows && count($messages) === 3, 'newest historical rejection stays quiet');
    $record->execute([21, MP_ASSISTANT_SUBJECT_ID, $initial, 'approved']);

    $attempts = 0;
    $ref = ai_assistant_notice_ref($current());
    $fail = static function (array $to, string $subject, string $body, ?string &$err) use (&$attempts): bool {
        $err = [
            "RCPT TO <private@example.invalid> rejected: 550 5.1.1 private endpoint\r\n" . str_repeat('private', 50),
            "Graph sendMail rejected (HTTP 403): private provider reply\nprivate note",
            'connect failed: private server (10060)',
        ][$attempts++];
        return false;
    };
    $log = $GLOBALS['root'] . '/notice-error.log';
    $priorLog = ini_set('error_log', $log);
    try {
        for ($i = 0; $i < 3; ++$i) {
            notice_check($tick($fail) === 'failed', 'false mail return is a failed attempt');
        }
        notice_check($tick($fail) === 'skipped' && $attempts === 3, 'three failed sends exhaust the retry window');
        $rows = array_slice($audit(), -6);
        for ($i = 0; $i < 6; $i += 2) {
            notice_check($rows[$i]['detail'] === "ref=$ref result=attempt recipients=2"
                && $rows[$i + 1]['detail'] === "ref=$ref result=failed recipients=2 attempt_id=" . $rows[$i]['id'],
                'each failed send has a terminal receipt linked to its attempt');
        }
        $model = 'delivery-errors';
        notice_check($tick(static fn() => throw new RuntimeException('private mailer error')) === 'failed'
            && $tick(static fn() => 1) === 'failed', 'thrown and non-boolean mail outcomes are failures');
        $expectedFailure = 'ref=' . ai_assistant_notice_ref($current()) . ' result=failed recipients=2';
        $rows = array_slice($audit(), -4);
        notice_check($rows[1]['detail'] === $expectedFailure . ' attempt_id=' . $rows[0]['id']
            && $rows[3]['detail'] === $expectedFailure . ' attempt_id=' . $rows[2]['id'], 'mail exceptions never enter audit');
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        notice_check(count($lines) === 5 && !str_contains(implode("\n", $lines), 'private'), 'one safe diagnostic per failed mail call');
        foreach (['RCPT TO rejected: 550 5.1.1', 'Graph sendMail rejected (HTTP 403)', 'connect failed (10060)',
            'RuntimeException', 'unspecified mailer failure'] as $i => $reason) {
            notice_check(str_ends_with($lines[$i], '[milepost] assistant approval notice not sent: ' . $reason),
                'mailer diagnostic preserves the operation or status');
        }
    } finally {
        ini_set('error_log', $priorLog);
        if (is_file($log)) unlink($log);
    }
    try {
        $tick(static fn() => throw new TenantNotScoped('fixture tenancy refusal'));
        notice_check(false, 'mailer tenancy refusal must propagate');
    } catch (TenantNotScoped) {}
    $model = 'before-race';
    $beforeRace = $audit();
    $GLOBALS['afterNoticeRead'] = static function () use (&$model): void { $model = 'changed-during-tick'; };
    notice_check($tick() === 'not_due' && count($messages) === 3 && $audit() === $beforeRace, 'changed fingerprint cancels delivery');
    $GLOBALS['afterNoticeRead'] = static function () use ($record, $current): void {
        $record->execute([21, MP_ASSISTANT_SUBJECT_ID, $current(), 'approved']);
    };
    notice_check($tick() === 'not_due' && count($messages) === 3 && $audit() === $beforeRace, 'concurrent approval cancels delivery');
    $model = 'id-offline-before-send';
    $GLOBALS['afterNoticeRead'] = static function (): void { $GLOBALS['s15_ai']['status'] = 'unavailable'; };
    notice_check($tick() === 'not_due' && count($messages) === 3 && $audit() === $beforeRace, 'ID outage during lookup cancels delivery');
    $GLOBALS['s15_ai']['status'] = 'active';
    $GLOBALS['afterNoticeRead'] = static fn() => $dropReply(2);
    notice_check($tick() === 'not_due' && count($messages) === 3 && $audit() === $beforeRace, 'a missing ID status at recheck cancels delivery');
    $GLOBALS['s15_ai']['change_reply'] = $normalReply;
    $GLOBALS['afterNoticeRead'] = static fn() => $p->beginTransaction();
    try {
        notice_check($tick() === 'unavailable' && $p->inTransaction() && count($messages) === 3 && $audit() === $beforeRace,
            'a transaction opened during lookup also precludes delivery');
    } finally {
        if ($p->inTransaction()) $p->rollBack();
    }
    $GLOBALS['afterNoticeRead'] = static fn() => throw new RuntimeException('private storage exception');
    $priorLog = ini_set('error_log', $log);
    try {
        notice_check($tick() === 'unavailable' && count($messages) === 3 && $audit() === $beforeRace, 'ordinary lookup error is contained');
        $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        notice_check(count($lines) === 1 && str_ends_with($lines[0], '[milepost] assistant approval notice unavailable: RuntimeException')
            && !str_contains($lines[0], 'private'), 'logs only one generic line and the exception class');
    } finally {
        ini_set('error_log', $priorLog);
        if (is_file($log)) unlink($log);
    }

    $model = 'database-clock-ahead';
    $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, 'ref=' . ai_assistant_notice_ref($current()) . ' result=sent recipients=2',
        gmdate('Y-m-d H:i:s', $clock + 300)]);
    $rows = $audit();
    notice_check($tick() === 'skipped' && $audit() === $rows && count($messages) === 3, 'a future database receipt dedupes the tick');

    $model = 'paged-attempt-budget';
    $ref = ai_assistant_notice_ref($current());
    $oldFailure = "ref=$ref result=failed recipients=2";
    $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, "ref=$ref result=attempt recipients=2", $at]);
    $id = $p->lastInsertId();
    $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, $oldFailure, $at]);
    for ($i = 0; $i < 64; ++$i) $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, $oldFailure . ' junk', $at]);
    $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, $oldFailure . ' attempt_id=' . $id, $at]);
    notice_check(ai_assistant_notice_audit_plan($p, $ref, $clock) === 'send', 'a failure and its attempt on different pages count once');
    $foreign->execute([21, MP_ASSISTANT_NOTICE_ACTION, $oldFailure, $at]);
    notice_check(ai_assistant_notice_audit_plan($p, $ref, $clock) === 'skip', 'legacy failures and new attempts share the window');

    $model = 'audit-write-fault';
    $ref = ai_assistant_notice_ref($current());
    $beforeWrites = $audit();
    $sendCalls = 0;
    $durable = [];
    $committed = $noticeReader->prepare('SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND action=? AND detail=?');
    $observeSend = static function () use ($p, $committed, $ref, &$sendCalls, &$durable): bool {
        ++$sendCalls;
        $committed->execute([21, MP_ASSISTANT_NOTICE_ACTION, "ref=$ref result=attempt recipients=2"]);
        $durable[] = !$p->inTransaction() && (int)$committed->fetchColumn() === $sendCalls;
        $committed->closeCursor();
        return true;
    };
    $priorLog = ini_set('error_log', $log);
    try {
        foreach (['attempt', 'sent'] as $fault) {
            $match = "NEW.detail LIKE '% result=$fault %'";
            $p->exec('CREATE TRIGGER notice_write_fault BEFORE INSERT ON audit_log FOR EACH ROW ' .
                ($mysql ? "BEGIN IF $match THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture write fault'; END IF; END"
                    : "WHEN $match BEGIN SELECT RAISE(ABORT,'fixture write fault'); END"));
            try {
                if ($fault === 'attempt') {
                    notice_check($tick($observeSend) === 'unavailable' && $sendCalls === 0 && $audit() === $beforeWrites
                        && !$p->inTransaction(), 'failed reservation leaves no receipt, open transaction or mail call');
                } else {
                    for ($i = 0; $i < 10; ++$i) {
                        notice_check(ai_assistant_notice_tick($p, $observeSend, $clock + 60 * $i)
                            === ($i < MP_ASSISTANT_NOTICE_MAX_FAILED ? 'unavailable' : 'skipped'),
                            'persistent post-send write failure on tick ' . ($i + 1));
                    }
                    notice_check($sendCalls === MP_ASSISTANT_NOTICE_MAX_FAILED && $durable === array_fill(0, $sendCalls, true)
                        && count($audit()) === count($beforeWrites) + $sendCalls, 'only three sends, each preceded by a committed attempt');
                }
            } finally {
                $p->exec('DROP TRIGGER notice_write_fault');
            }
        }
    } finally {
        ini_set('error_log', $priorLog);
        if (is_file($log)) unlink($log);
    }

    $model = 'no-recipients-model';
    $p->exec("UPDATE users SET is_active=0 WHERE tenant_id=21; UPDATE tenant_settings SET alert_email_to='[]' WHERE tenant_id=21");
    $before = $decisions();
    $rowCount = count($audit());
    notice_check($tick() === 'no_recipients' && $tick() === 'skipped' && count($messages) === 3
        && count($audit()) === $rowCount + 1, 'empty audience records once');
    $rows = $audit();
    notice_check(end($rows)['detail'] === 'ref=' . ai_assistant_notice_ref($current()) . ' result=no_recipients recipients=0'
        && $decisions() === $before, 'no-recipient receipt leaves decisions intact');
    $many = array_map(static fn(int $i): string => "person$i@example.invalid", range(1, 50));
    $p->prepare('UPDATE tenant_settings SET alert_email_to=? WHERE tenant_id=21')->execute([json_encode($many)]);
    notice_check(ai_assistant_notice_recipients($p, 21) === array_slice($many, 0, 40), 'cap on distinct valid addresses');
    try {
        ai_assistant_notice_recipients($p, 22);
        notice_check(false, 'explicit recipient tenant cannot widen bound scope');
    } catch (TenantScopeMissing|TenantNotScoped) {}
});
tenant_scope(22, static function () use ($current, $record, $tick, &$model, &$messages): void {
    notice_check($tick() === 'not_due', 'other tenant has its own empty decision history');
    $record->execute([22, MP_ASSISTANT_SUBJECT_ID, $current(), 'approved']);
    $model = 'other-tenant-held-model';
    notice_check($tick() === 'sent' && end($messages)[0] === ['other-alert@example.invalid', 'other-admin@example.invalid'],
        'other tenant sends to its own recipients only');
});
try {
    $tick();
    notice_check(false, 'missing tenant scope must propagate');
} catch (TenantScopeMissing) {}
notice_check(array_unique(array_column($s15_ai['requests'], 0)) === ['status'] && !$s15_ai['calls'], 'status-only ID reads and no model calls');
// Explain the statement actually used by the tick. MySQL chooses a plan by table statistics.
[$sql, $params] = end($noticeReads);
$explain = $p->prepare(($mysql ? 'EXPLAIN ' : 'EXPLAIN QUERY PLAN ') . $sql);
$explain->execute($params);
$paths = $explain->fetchAll();
notice_check($mysql ? str_contains((string)$paths[0]['possible_keys'], 'idx_audit_tenant_created')
    : str_contains($paths[0]['detail'], 'idx_audit_tenant_created (tenant_id=? AND created_at>?)'),
    'tenant and UTC range can use the audit index');
if ($mysql) echo 'MySQL audit read access type ' . $paths[0]['type'] . ', selected index ' . ($paths[0]['key'] ?? '(none)') . ".\n";
echo "Assistant notice: $checks checks passed.\n";
