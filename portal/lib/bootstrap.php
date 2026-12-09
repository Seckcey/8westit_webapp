<?php
/**
 * Shared bootstrap: loads config, opens DB, defines helpers.
 * Every entry point (web page or API) includes this first.
 */
declare(strict_types=1);

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

define('APP_ROOT', dirname(__DIR__));

$configPath = APP_ROOT . '/config/config.php';
$preflightBootstrap = defined('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG')
    && MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG === true;
if (!is_file($configPath)) {
    http_response_code(500);
    // Owner-run preflights need a catchable, non-zero failure if the config disappears between their
    // readability check and this include. Browser behavior stays byte-for-byte unchanged.
    if ($preflightBootstrap) {
        throw new RuntimeException('configuration unavailable');
    }
    exit('Configuration missing. Copy config/config.sample.php to config/config.php.');
}
if ($preflightBootstrap) {
    // Close the remaining check/include race without leaking an absolute path or parser detail. A
    // concurrent disappearance, unreadable file, parse error, or non-array config becomes the same
    // fixed catchable refusal. Buffering also prevents a partially replaced/plaintext file from
    // echoing its contents before it is rejected. Normal browser bootstrap keeps its old behavior.
    $bufferLevel = ob_get_level();
    ob_start();
    try {
        $loadedConfig = @include $configPath;
        $configOutput = (string)ob_get_contents();
    } catch (Throwable $e) {
        while (ob_get_level() > $bufferLevel) @ob_end_clean();
        throw new RuntimeException('configuration unavailable');
    }
    while (ob_get_level() > $bufferLevel) @ob_end_clean();
    if (!is_array($loadedConfig) || $configOutput !== '') {
        throw new RuntimeException('configuration unavailable');
    }
    $CONFIG = $loadedConfig;
} else {
    $CONFIG = require $configPath;
}

/** Open a shared PDO connection. */
function db(): PDO
{
    static $pdo = null;
    global $CONFIG;
    if ($pdo === null) {
        $d = $CONFIG['db'];
        $port = !empty($d['port']) ? ";port={$d['port']}" : '';
        $dsn = "mysql:host={$d['host']}{$port};dbname={$d['name']};charset={$d['charset']}";
        $pdo = new PDO($dsn, $d['user'], $d['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Pin the session to UTC so NOW()/CURRENT_TIMESTAMP match PHP's UTC clock,
        // regardless of the hosting server's local time zone (HostGator varies).
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

function cfg(string $key, $default = null)
{
    global $CONFIG;
    return $CONFIG[$key] ?? $default;
}

/** Force HTTPS if configured. */
function enforce_https(): void
{
    if (!cfg('force_https')) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$https) {
        $url = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '');
        header('Location: ' . $url, true, 301);
        exit;
    }
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * Emit baseline security headers for browser-facing responses. Wired into layout_header(),
 * login.php/setup.php (which render their own <head>), and json_out().
 *
 * The CSP is deliberately pragmatic, not strict: the pages still carry ~10 inline <script>
 * blocks and ~29 inline event handlers, so script-src needs 'unsafe-inline' until those are
 * extracted (a nonce-based CSP is a separate refactor). Even so, this gains clickjacking
 * protection (frame-ancestors / X-Frame-Options), MIME-sniffing, referrer scoping, and
 * base-uri / form-action pinning at zero functional cost. The sole external browser dependency is
 * the reviewed shared Westy layout origin: it may serve scripts and styles, but cannot receive API
 * calls, render images, submit forms, frame the app, or widen any other CSP directive.
 *
 * HSTS is emitted only when THIS request already arrived over HTTPS (browsers ignore the
 * header on plaintext responses anyway — RFC 6797).
 */
function security_headers(): void
{
    if (headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://westy.8westit.com; style-src 'self' 'unsafe-inline' https://westy.8westit.com; img-src 'self' data: https://id.8westit.com; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if ($https) header('Strict-Transport-Security: max-age=31536000');
}

/**
 * Does audit_log carry the Phase 7 T-2 tenant_id column yet? Probed once per PDO and cached. The
 * connection is explicit when a caller already owns a transaction; the optional default preserves
 * the historical probe API for ordinary audit() callers. Never cache one connection's result as the
 * answer for another connection: runtime adapters and their disposable-DB tests may legitimately use
 * different schemas in one process.
 *
 * A failed probe reads as "no column". Legacy audit() then attempts its historical pre-T-2 INSERT and
 * fails loudly if storage itself is unavailable. Callers that require tenant-aware evidence pass
 * tenantColumnRequired=true to mp_audit_write(), which refuses instead of degrading.
 */
function mp_audit_has_tenant_column(?PDO $pdo = null): bool
{
    $connection = $pdo ?? db();
    static $hasByConnection = null;
    if (!$hasByConnection instanceof WeakMap) $hasByConnection = new WeakMap();
    if (isset($hasByConnection[$connection])) return $hasByConnection[$connection];

    $has = false;
    try {
        if ((string)$connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            // Fixed table name, used only by hermetic tests. Production remains MySQL.
            $st = $connection->query("PRAGMA table_info('audit_log')");
            if ($st instanceof PDOStatement) {
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    if ((string)($column['name'] ?? '') === 'tenant_id') {
                        $has = true;
                        break;
                    }
                }
            }
        } else {
            $st = $connection->query("SHOW COLUMNS FROM audit_log LIKE 'tenant_id'");
            $has = $st instanceof PDOStatement && $st->fetch() !== false;
        }
    } catch (Throwable $e) {
        $has = false;
    }
    $hasByConnection[$connection] = $has;
    return $has;
}

/**
 * Write one audit row through the supplied PDO.
 *
 * This is the transaction-safe primitive. It never resolves tenant context and never calls db(); a
 * caller may therefore make its state mutation and durable audit evidence one atomic transaction.
 * tenantColumnRequired is for tenant-sensitive writes that must refuse on pre-T-2/drifted storage
 * rather than silently produce an unattributed legacy row.
 */
function mp_audit_write(
    PDO $pdo,
    ?int $tenantId,
    ?int $userId,
    ?int $agentId,
    string $action,
    string $detail = '',
    ?string $ip = null,
    bool $tenantColumnRequired = false
): void {
    foreach ([$tenantId, $userId, $agentId] as $identity) {
        if ($identity !== null && ($identity <= 0 || $identity > 4294967295)) {
            throw new InvalidArgumentException('invalid audit identity');
        }
    }
    if (trim($action) === '' || mb_strlen($action) > 64 || str_contains($action, "\0")) {
        throw new InvalidArgumentException('invalid audit action');
    }

    $hasTenantColumn = mp_audit_has_tenant_column($pdo);
    if ($tenantColumnRequired && (!$hasTenantColumn || $tenantId === null)) {
        throw new RuntimeException('tenant-aware audit storage unavailable');
    }

    $boundedDetail = mb_substr($detail, 0, 512);
    $boundedIp = mb_substr($ip ?? client_ip(), 0, 45);
    if(is_file(__DIR__.'/ai_staff.php'))require_once __DIR__.'/ai_staff.php';
    $staffId=function_exists('ai_staff_stamp')?ai_staff_stamp($pdo,$tenantId):null;
    $staffColumns=function_exists('ai_staff_audit_columns')&&ai_staff_audit_columns($pdo);
    if($staffId!==null&&!$staffColumns)throw new RuntimeException('AI audit storage unavailable');
    if ($hasTenantColumn&&$staffColumns) {
        // on_behalf_of_user_id is the sponsor at the moment this row is written (null: nobody is
        // responsible); the person whose case it is goes in case_owner_user_id.
        $stmt=$pdo->prepare('INSERT INTO audit_log (tenant_id,user_id,agent_id,action,detail,ip,actor_type,ai_staff_id,on_behalf_of_user_id,case_owner_user_id) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $params=[$tenantId,$userId,$agentId,$action,$boundedDetail,$boundedIp,
            $staffId!==null?'ai_staff':($userId!==null?'user':'system'),$staffId,
            $staffId!==null?ai_staff_sponsor_now($pdo):null,
            $staffId!==null?(ai_staff_current()['case_owner_user_id']??null):null];
    } elseif ($hasTenantColumn) {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log (tenant_id, user_id, agent_id, action, detail, ip) VALUES (?,?,?,?,?,?)'
        );
        $params = [$tenantId, $userId, $agentId, $action, $boundedDetail, $boundedIp];
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log (user_id, agent_id, action, detail, ip) VALUES (?,?,?,?,?)'
        );
        $params = [$userId, $agentId, $action, $boundedDetail, $boundedIp];
    }
    if (!$stmt instanceof PDOStatement || $stmt->execute($params) !== true || $stmt->rowCount() !== 1) {
        throw new RuntimeException('audit write failed');
    }
}

/**
 * Every audited action in the product writes through here — it is audit_log's single exclusive write
 * path, which is why one edit implements founder ruling R6 (2026-08-09): audit rows are stamped with
 * the acting tenant AT WRITE TIME. Measured on production the same day, 8,048 of 9,904 rows carry
 * neither user_id nor agent_id, so tenancy can never be reconstructed through a join afterwards — the
 * stamp is the only reliable attribution, and it is what break-glass disclosure (T-0 §2.2) rides on.
 *
 * NULL means platform-level: a cron sweep, a failed login with no user, an enrollment rejection.
 * Stamping those "8 West" would be a lie. tenant_effective() is consulted only when tenancy.php is
 * loaded — cron entry points do not load it, and their rows are exactly the ones that must record
 * NULL. A tenant-resolution failure must never break auditing, hence the swallow-to-NULL.
 */
function audit(?int $userId, ?int $agentId, string $action, string $detail = ''): void
{
    $tenantId = null;
    if (function_exists('tenant_effective')) {
        try { $tenantId = tenant_effective(); } catch (Throwable $e) { $tenantId = null; }
    }
    $pdo = db();
    mp_audit_write($pdo, $tenantId, $userId, $agentId, $action, $detail, client_ip(), false);
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Send a JSON response and stop. */
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    security_headers();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function json_err(string $msg, int $code = 400): void
{
    json_out(['ok' => false, 'error' => $msg], $code);
}

/** Read a JSON request body. Callers enforcing JSON object/list distinctions can also inspect the original bytes. */
function read_json_body(?string &$raw = null): array
{
    // CLI-only test seam: php://input is empty under the CLI SAPI, so the local test
    // harness (portal/tests/run_page.php) injects the body here. Inert on the web.
    $raw = (PHP_SAPI === 'cli' && isset($GLOBALS['__MP_CLI_INPUT']))
        ? (string)$GLOBALS['__MP_CLI_INPUT']
        : (file_get_contents('php://input') ?: '');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
