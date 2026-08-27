<?php
/**
 * Durable, failure-only Westy provider reporting to Safeharbor.
 *
 * A provider call happens in the request path; this module only freezes a fixed-message failure event
 * in Milepost's database. A separate CLI worker may later deliver it through one exact HMAC identity.
 * Success changes local provider-health state only. There is deliberately no resolved/closed wire
 * event, endpoint action, AI action, customer content, response body, or credential in this module.
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';

const MP_WESTY_FAILURE_SERVICE = 'milepost-westy';
const MP_WESTY_FAILURE_SURFACE = 'westy_chat';
const MP_WESTY_FAILURE_ENDPOINT = 'https://safeharbor.8westit.com/api/svc/westy.php';
const MP_WESTY_FAILURE_MAX_ATTEMPTS = 10;
const MP_WESTY_FAILURE_MAX_RESPONSE_BYTES = 8192;
const MP_WESTY_FAILURE_MAX_ALLOWLIST_ENTRIES = 256;
const MP_WESTY_FAILURE_BACKOFF_SECONDS = [60, 300, 900, 3600];
const MP_WESTY_FAILURE_TERMINAL_HTTP = [401, 404, 405, 422];

/** RFC 4122 UUIDv4, lower-case, with no extension dependency. */
function mp_westy_failure_uuidv4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function mp_westy_failure_uuidv4_valid(string $value): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
}

function mp_westy_failure_provider_valid(string $provider): bool
{
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,31}$/D', $provider) === 1;
}

function mp_westy_failure_model_valid(string $model): bool
{
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,127}$/D', $model) === 1;
}

/**
 * Scrub provider-authored detail for Milepost's existing local audit only. Cross-app persistence uses
 * mp_westy_failure_detail_for_class() instead, because regex cannot prove a customer name is absent.
 */
function mp_westy_failure_scrub_detail(string $detail): string
{
    $detail = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $detail) ?? '';
    $detail = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[email]', $detail) ?? '';
    $detail = preg_replace('/https?:\/\/[^\s<>"\']+/i', '[url]', $detail) ?? '';
    $detail = preg_replace(
        '/\b(api[_-]?key|authorization|bearer|password|passwd|secret|token)\b\s*[:=]\s*[^\s,;]+/i',
        '$1=[redacted]',
        $detail
    ) ?? '';
    $detail = preg_replace('/\bsk-[A-Za-z0-9_-]{8,}\b/', '[redacted]', $detail) ?? '';
    $detail = preg_replace('/\beyJ[A-Za-z0-9_-]{12,}(?:\.[A-Za-z0-9_-]{6,}){1,2}\b/', '[redacted]', $detail) ?? '';
    $detail = preg_replace('/\b(?:[A-Fa-f0-9]{40,}|[A-Za-z0-9+\/_-]{64,}={0,2})\b/', '[redacted]', $detail) ?? '';
    $detail = preg_replace_callback('/(["\'])(.*?)\1/s', static function (array $match): string {
        return mb_strlen((string)$match[2], 'UTF-8') > 40 ? $match[1] . '…' . $match[1] : $match[0];
    }, $detail) ?? '';
    $detail = trim(preg_replace('/\s+/u', ' ', strip_tags($detail)) ?? '');
    if ($detail === '') $detail = 'Provider call failed without a safe diagnostic.';
    return mb_substr($detail, 0, 500, 'UTF-8');
}

/** The cross-app diagnostic is closed vocabulary; provider-authored text remains local to Milepost. */
function mp_westy_failure_detail_for_class(string $errorClass): string
{
    return match ($errorClass) {
        'provider_call_failed' => 'AI provider request failed.',
        'empty_response' => 'AI provider returned an empty reply.',
        default => throw new InvalidArgumentException('invalid Westy failure class'),
    };
}

/** DEFAULT-OFF network gate. Recording failures is intentionally independent of this switch. */
function mp_westy_failure_dispatch_enabled(): bool
{
    $raw = cfg('westy_failure_reporting', []);
    return is_array($raw) && ($raw['enabled'] ?? null) === true;
}

/**
 * Both allowlists are closed and strict. There is only one legal service identity, but requiring it
 * in server config makes network activation a second explicit choice beside the tenant canary.
 *
 * @return array{tenant_slugs:list<string>,services:list<string>}|null
 */
function mp_westy_failure_dispatch_allowlists(): ?array
{
    $raw = cfg('westy_failure_reporting', []);
    if (!is_array($raw)) return null;
    $tenantSlugs = $raw['tenant_slugs'] ?? [];
    $services = $raw['services'] ?? [];
    if (!is_array($tenantSlugs) || !array_is_list($tenantSlugs)
        || !is_array($services) || !array_is_list($services)
        || count($tenantSlugs) > MP_WESTY_FAILURE_MAX_ALLOWLIST_ENTRIES
        || count($services) > 1) {
        return null;
    }
    $seen = [];
    foreach ($tenantSlugs as $slug) {
        if (!is_string($slug) || !mp_tenant_slug_valid($slug) || isset($seen[$slug])) return null;
        $seen[$slug] = true;
    }
    if ($services !== [] && $services !== [MP_WESTY_FAILURE_SERVICE]) return null;
    return ['tenant_slugs' => $tenantSlugs, 'services' => $services];
}

/** @return array{tenant_slugs:list<string>,services:list<string>} */
function mp_westy_failure_dispatch_allowlists_required(): array
{
    $allowlists = mp_westy_failure_dispatch_allowlists();
    if ($allowlists === null) throw new TenantLifecycleInvalid('Westy failure reporting allowlists are invalid');
    return $allowlists;
}

function mp_westy_failure_route_allowed(array $allowlists, string $tenantSlug): bool
{
    return $allowlists['services'] === [MP_WESTY_FAILURE_SERVICE]
        && in_array($tenantSlug, $allowlists['tenant_slugs'], true);
}

/** @return array{endpoint:string,hmac_secret:string,timeout_seconds:int}|null */
function mp_westy_failure_dispatch_transport(): ?array
{
    $raw = cfg('westy_failure_reporting', []);
    if (!is_array($raw)) return null;
    $endpoint = $raw['endpoint'] ?? null;
    $secret = $raw['hmac_secret'] ?? null;
    $timeout = $raw['timeout_seconds'] ?? 12;
    if (!is_string($endpoint) || !hash_equals(MP_WESTY_FAILURE_ENDPOINT, $endpoint)
        || !is_string($secret) || strlen($secret) < 32 || str_starts_with($secret, 'CHANGE_ME_')
        || !is_int($timeout) || $timeout < 1 || $timeout > 30) {
        return null;
    }
    return ['endpoint' => $endpoint, 'hmac_secret' => $secret, 'timeout_seconds' => $timeout];
}

/** Plain Safeharbor service HMAC: SHA-256 over "{timestamp}\n{raw_body}". */
function mp_westy_failure_sign_request(string $rawBody, string $secret, ?int $timestamp = null): array
{
    $timestamp ??= time();
    return [
        'timestamp' => (string)$timestamp,
        'signature' => hash_hmac('sha256', $timestamp . "\n" . $rawBody, $secret),
    ];
}

function mp_westy_failure_backoff_seconds(int $attemptsAfterFailure): int
{
    if ($attemptsAfterFailure < 1) return MP_WESTY_FAILURE_BACKOFF_SECONDS[0];
    return MP_WESTY_FAILURE_BACKOFF_SECONDS[
        min($attemptsAfterFailure, count(MP_WESTY_FAILURE_BACKOFF_SECONDS)) - 1
    ];
}

/** @return array<string,mixed> exact failure-only Safeharbor wire payload */
function mp_westy_failure_payload(
    string $provider,
    string $model,
    string $errorClass,
    string $errorDetail,
    string $occurredAt
): array {
    if (!mp_westy_failure_provider_valid($provider)
        || !mp_westy_failure_model_valid($model)
        || !in_array($errorClass, ['provider_call_failed', 'empty_response'], true)
        || $errorDetail !== mp_westy_failure_detail_for_class($errorClass)
        || !mp_westy_failure_occurred_at_valid($occurredAt)) {
        throw new InvalidArgumentException('invalid Westy failure event');
    }
    return [
        'event' => 'failure',
        'app' => 'milepost',
        'surface' => MP_WESTY_FAILURE_SURFACE,
        'occurred_at' => $occurredAt,
        'failure' => [
            'provider' => $provider,
            'model' => $model,
            'http_status' => 0,
            'error_class' => $errorClass,
            'error_detail' => $errorDetail,
        ],
    ];
}

function mp_westy_failure_occurred_at_valid(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable
        && ($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))
        && $date->format('Y-m-d\TH:i:s\Z') === $value;
}

function mp_westy_failure_event_valid(array $event): bool
{
    $keys = array_keys($event);
    sort($keys);
    if ($keys !== ['app', 'event', 'failure', 'occurred_at', 'surface']
        || ($event['event'] ?? null) !== 'failure'
        || ($event['app'] ?? null) !== 'milepost'
        || ($event['surface'] ?? null) !== MP_WESTY_FAILURE_SURFACE
        || !is_string($event['occurred_at'] ?? null)
        || !is_array($event['failure'] ?? null)) return false;
    $failure = $event['failure'];
    $failureKeys = array_keys($failure);
    sort($failureKeys);
    if ($failureKeys !== ['error_class', 'error_detail', 'http_status', 'model', 'provider']
        || ($failure['http_status'] ?? null) !== 0
        || !is_string($failure['provider'] ?? null)
        || !is_string($failure['model'] ?? null)
        || !is_string($failure['error_class'] ?? null)
        || !is_string($failure['error_detail'] ?? null)) return false;
    try {
        return mp_westy_failure_payload(
            $failure['provider'], $failure['model'], $failure['error_class'],
            $failure['error_detail'], $event['occurred_at']
        ) === $event;
    } catch (Throwable $e) {
        return false;
    }
}

/** Require the bound active tenant and return its immutable transport slug. */
function mp_westy_failure_active_tenant_slug(PDO $pdo, int $tenantId): string
{
    if (tenant_require() !== $tenantId) throw new TenantLifecycleInvalid('Westy failure tenant scope does not match');
    $statement = $pdo->prepare("SELECT slug FROM tenants WHERE id = ? AND status = 'active'");
    if (!$statement instanceof PDOStatement || $statement->execute([$tenantId]) !== true) {
        throw new TenantLifecycleInvalid('Westy failure tenant lookup failed');
    }
    $slug = $statement->fetchColumn();
    if (!is_string($slug) || !mp_tenant_slug_valid($slug)) {
        throw new TenantLifecycleInvalid('Westy failure tenant is invalid');
    }
    return $slug;
}

/** Decode one application-frozen row and prove its event id, tenant, bytes and SHA-256 remain consistent. */
function mp_westy_failure_event_from_outbox_row(array $row, int $tenantId): array
{
    if ((int)($row['tenant_id'] ?? 0) !== $tenantId
        || !is_string($row['event_id'] ?? null)
        || !mp_westy_failure_uuidv4_valid((string)$row['event_id'])
        || !is_string($row['payload_json'] ?? null)
        || !is_string($row['payload_sha256'] ?? null)
        || !hash_equals((string)$row['payload_sha256'], hash('sha256', (string)$row['payload_json']))) {
        throw new TenantLifecycleInvalid('Westy frozen failure is inconsistent');
    }
    try {
        $event = json_decode((string)$row['payload_json'], true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('Westy frozen failure is invalid');
    }
    if (!is_array($event) || !mp_westy_failure_event_valid($event)) {
        throw new TenantLifecycleInvalid('Westy frozen failure is invalid');
    }
    return $event;
}

/**
 * Freeze one real failed provider attempt with a fixed class-derived diagnostic. Exact event-id replay is zero-write and returns the
 * original payload; changing any failure fact under the same event id is refused.
 *
 * @return array{event_id:string,occurred_at:string,enqueued:bool,payload:array}
 */
function mp_westy_failure_record(
    PDO $pdo,
    int $tenantId,
    string $eventId,
    string $provider,
    string $model,
    string $errorClass,
    ?int $observedAt = null
): array {
    if (tenant_require() !== $tenantId || !mp_westy_failure_uuidv4_valid($eventId)
        || !mp_westy_failure_provider_valid($provider) || !mp_westy_failure_model_valid($model)
        || !in_array($errorClass, ['provider_call_failed', 'empty_response'], true)) {
        throw new InvalidArgumentException('invalid Westy failure record');
    }
    // Never freeze provider-authored error text. It may echo a customer/company name even after regex
    // scrubbing. The wire receives only the fixed message derived from the already-closed error class.
    $safeDetail = mp_westy_failure_detail_for_class($errorClass);
    $observedAt ??= time();

    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
        $tenantId, $eventId, $provider, $model, $errorClass, $safeDetail, $observedAt
    ): array {
        $existingStatement = tenant_prepare(
            $transactionPdo,
            'SELECT * FROM westy_failure_outbox WHERE event_id = ? AND tenant_id = ?',
            $tenantId
        );
        $existingStatement->execute([$eventId, $tenantId]);
        $existing = $existingStatement->fetch();
        if (is_array($existing)) {
            $payload = mp_westy_failure_event_from_outbox_row($existing, $tenantId);
            $expected = mp_westy_failure_payload(
                $provider, $model, $errorClass, $safeDetail, (string)$payload['occurred_at']
            );
            if ($payload !== $expected) throw new TenantLifecycleInvalid('Westy event-id replay changed');
            return [
                'event_id' => $eventId,
                'occurred_at' => (string)$payload['occurred_at'],
                'enqueued' => false,
                'payload' => $payload,
            ];
        }

        if ((string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $healthStatement = tenant_prepare(
                $transactionPdo,
                'SELECT * FROM westy_provider_health
                  WHERE tenant_id = ? AND provider = ? AND model = ? AND surface = ?',
                $tenantId
            );
        } else {
            $healthStatement = tenant_prepare(
                $transactionPdo,
                'SELECT * FROM westy_provider_health
                  WHERE tenant_id = ? AND provider = ? AND model = ? AND surface = ? FOR UPDATE',
                $tenantId
            );
        }
        $healthStatement->execute([$tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE]);
        $health = $healthStatement->fetch();

        $wireEpoch = $observedAt;
        if (is_array($health) && is_string($health['last_occurred_at'] ?? null)) {
            $priorEpoch = strtotime((string)$health['last_occurred_at'] . ' UTC');
            if ($priorEpoch !== false) $wireEpoch = max($wireEpoch, $priorEpoch + 1);
        }
        $occurredAt = gmdate('Y-m-d\TH:i:s\Z', $wireEpoch);
        $payload = mp_westy_failure_payload($provider, $model, $errorClass, $safeDetail, $occurredAt);
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $raw);
        $observedSql = gmdate('Y-m-d H:i:s', $observedAt);
        $wireSql = gmdate('Y-m-d H:i:s', $wireEpoch);

        if (is_array($health)) {
            $lastFailureEpoch = is_string($health['last_failure_at'] ?? null)
                ? strtotime((string)$health['last_failure_at'] . ' UTC') : false;
            $lastFailureSql = gmdate(
                'Y-m-d H:i:s',
                $lastFailureEpoch === false ? $observedAt : max($observedAt, $lastFailureEpoch)
            );
            tenant_query(
                $transactionPdo,
                "UPDATE westy_provider_health
                    SET health_state = 'failing',
                        consecutive_failures = consecutive_failures + 1,
                        first_failure_at = COALESCE(first_failure_at, ?),
                        last_failure_at = ?,
                        last_occurred_at = ?, last_failure_event_id = ?
                  WHERE tenant_id = ? AND provider = ? AND model = ? AND surface = ?",
                [$observedSql, $lastFailureSql, $wireSql, $eventId,
                 $tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE],
                $tenantId
            );
        } else {
            tenant_query(
                $transactionPdo,
                "INSERT INTO westy_provider_health
                    (tenant_id,provider,model,surface,health_state,consecutive_failures,
                     first_failure_at,last_failure_at,last_occurred_at,last_failure_event_id)
                 VALUES(?,?,?,?,'failing',1,?,?,?,?)",
                [$tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE,
                 $observedSql, $observedSql, $wireSql, $eventId],
                $tenantId
            );
        }
        tenant_query(
            $transactionPdo,
            'INSERT INTO westy_failure_outbox
                (tenant_id,event_id,payload_json,payload_sha256,max_attempts,next_attempt_at)
             VALUES(?,?,?,?,?,?)',
            [$tenantId, $eventId, $raw, $hash, MP_WESTY_FAILURE_MAX_ATTEMPTS, $observedSql],
            $tenantId
        );
        return [
            'event_id' => $eventId,
            'occurred_at' => $occurredAt,
            'enqueued' => true,
            'payload' => $payload,
        ];
    });
}

/** Mark a non-empty provider response healthy locally. No outbox row or network event is created. */
function mp_westy_failure_record_success(
    PDO $pdo,
    int $tenantId,
    string $provider,
    string $model,
    ?int $observedAt = null
): void {
    if (tenant_require() !== $tenantId || !mp_westy_failure_provider_valid($provider)
        || !mp_westy_failure_model_valid($model)) {
        throw new InvalidArgumentException('invalid Westy success record');
    }
    $successAt = gmdate('Y-m-d H:i:s', $observedAt ?? time());
    mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
        $tenantId, $provider, $model, $successAt
    ): void {
        if ((string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $statement = tenant_prepare(
                $transactionPdo,
                'SELECT * FROM westy_provider_health
                  WHERE tenant_id = ? AND provider = ? AND model = ? AND surface = ?',
                $tenantId
            );
        } else {
            $statement = tenant_prepare(
                $transactionPdo,
                'SELECT * FROM westy_provider_health
                  WHERE tenant_id = ? AND provider = ? AND model = ? AND surface = ? FOR UPDATE',
                $tenantId
            );
        }
        $statement->execute([$tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE]);
        $health = $statement->fetch();
        if (is_array($health)) {
            $lastSuccessEpoch = is_string($health['last_success_at'] ?? null)
                ? strtotime((string)$health['last_success_at'] . ' UTC') : false;
            $candidateEpoch = strtotime($successAt . ' UTC');
            if ($candidateEpoch === false) throw new TenantLifecycleInvalid('Westy success time is invalid');
            $lastSuccessSql = gmdate(
                'Y-m-d H:i:s',
                $lastSuccessEpoch === false ? $candidateEpoch : max($candidateEpoch, $lastSuccessEpoch)
            );
            tenant_query(
                $transactionPdo,
                "UPDATE westy_provider_health
                    SET health_state='healthy', consecutive_failures=0, first_failure_at=NULL,
                        last_success_at=?
                  WHERE tenant_id=? AND provider=? AND model=? AND surface=?",
                [$lastSuccessSql, $tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE],
                $tenantId
            );
            return;
        }
        tenant_query(
            $transactionPdo,
            "INSERT INTO westy_provider_health
                (tenant_id,provider,model,surface,health_state,consecutive_failures,last_success_at)
             VALUES(?,?,?,?,'healthy',0,?)",
            [$tenantId, $provider, $model, MP_WESTY_FAILURE_SURFACE, $successAt],
            $tenantId
        );
    });
}

/** Strict Safeharbor receipt. Success is never inferred from broad 2xx or an untyped body. */
function mp_westy_failure_validate_response(string $rawResponse, int $httpStatus): ?string
{
    if ($httpStatus !== 200) return 'http_' . max(0, min(999, $httpStatus));
    if (strlen($rawResponse) > MP_WESTY_FAILURE_MAX_RESPONSE_BYTES) return 'response_too_large';
    try {
        $receipt = json_decode($rawResponse, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return 'invalid_response';
    }
    if (!is_array($receipt)) return 'invalid_response';
    $keys = array_keys($receipt);
    sort($keys);
    if ($keys !== ['action', 'ok', 'ticket'] || ($receipt['ok'] ?? null) !== true
        || !in_array($receipt['action'] ?? null, ['created', 'updated', 'ignored'], true)
        || !(is_int($receipt['ticket'] ?? null) || ($receipt['ticket'] ?? null) === null)) {
        return 'invalid_response';
    }
    return null;
}

/**
 * POST one frozen event. The response body is bounded in memory and never stored or logged.
 *
 * @param bool|null $terminal set true only for the fixed authority/contract 4xx list
 */
function mp_westy_failure_post(
    string $rawBody,
    ?string &$error = null,
    ?int &$httpStatus = null,
    ?bool &$terminal = null
): bool {
    $terminal = false;
    $config = mp_westy_failure_dispatch_transport();
    if ($config === null) { $error = 'invalid_configuration'; return false; }
    if (!function_exists('curl_init')) { $error = 'transport_unavailable'; return false; }
    try {
        $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $error = 'invalid_frozen_event'; $terminal = true; return false;
    }
    if (!is_array($event) || !mp_westy_failure_event_valid($event)) {
        $error = 'invalid_frozen_event'; $terminal = true; return false;
    }

    $signed = mp_westy_failure_sign_request($rawBody, $config['hmac_secret']);
    $response = '';
    $responseTooLarge = false;
    $ch = curl_init($config['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-8W-Service: ' . MP_WESTY_FAILURE_SERVICE,
            'X-8W-Timestamp: ' . $signed['timestamp'],
            'X-8W-Signature: ' . $signed['signature'],
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => min(8, $config['timeout_seconds']),
        CURLOPT_TIMEOUT => $config['timeout_seconds'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$responseTooLarge): int {
            if (strlen($response) + strlen($chunk) > MP_WESTY_FAILURE_MAX_RESPONSE_BYTES) {
                $responseTooLarge = true;
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($responseTooLarge) { $error = 'response_too_large'; return false; }
    if ($ok === false) { $error = 'transport_error'; return false; }
    $terminal = in_array($httpStatus, MP_WESTY_FAILURE_TERMINAL_HTTP, true);
    $error = mp_westy_failure_validate_response($response, $httpStatus);
    return $error === null;
}

/**
 * Drain due rows for one bound active tenant.
 *
 * @param null|callable(string,?string&,?int&,?bool&):bool $sender
 * @return array{due:int,sent:int,failed:int,dead:int}
 */
function mp_westy_failure_dispatch_due(PDO $pdo, int $limit = 10, ?callable $sender = null): array
{
    $empty = ['due' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0];
    if (!mp_westy_failure_dispatch_enabled()) return $empty;
    $customSender = $sender !== null;
    $sender ??= static function (
        string $rawBody, ?string &$error, ?int &$httpStatus, ?bool &$terminal
    ): bool {
        return mp_westy_failure_post($rawBody, $error, $httpStatus, $terminal);
    };
    $tenantId = tenant_require();
    $tenantSlug = mp_westy_failure_active_tenant_slug($pdo, $tenantId);
    $allowlists = mp_westy_failure_dispatch_allowlists_required();
    if (!mp_westy_failure_route_allowed($allowlists, $tenantSlug)) return $empty;
    if (!$customSender && mp_westy_failure_dispatch_transport() === null) {
        throw new TenantLifecycleInvalid('Westy failure reporting transport is invalid');
    }
    $now = gmdate('Y-m-d H:i:s');
    $statement = tenant_prepare(
        $pdo,
        'SELECT * FROM westy_failure_outbox
          WHERE tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL
            AND next_attempt_at<=? AND attempts<max_attempts
          ORDER BY id ASC LIMIT ' . max(1, min(100, $limit)),
        $tenantId
    );
    $statement->execute([$tenantId, $now]);
    $candidates = $statement->fetchAll();
    $result = $empty;

    foreach ($candidates as $candidate) {
        $outcome = mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
            $candidate, $tenantId, $tenantSlug, $now, $sender
        ): ?array {
            if ((string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $lock = tenant_prepare(
                    $transactionPdo,
                    'SELECT * FROM westy_failure_outbox
                      WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL
                        AND next_attempt_at<=? AND attempts<max_attempts',
                    $tenantId
                );
            } else {
                $lock = tenant_prepare(
                    $transactionPdo,
                    'SELECT * FROM westy_failure_outbox
                      WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL
                        AND next_attempt_at<=? AND attempts<max_attempts FOR UPDATE',
                    $tenantId
                );
            }
            $lock->execute([(int)$candidate['id'], $tenantId, $now]);
            $row = $lock->fetch();
            if (!is_array($row)) return null;
            if (!mp_westy_failure_route_allowed(mp_westy_failure_dispatch_allowlists_required(), $tenantSlug)) {
                return null;
            }
            mp_westy_failure_event_from_outbox_row($row, $tenantId);
            $error = null;
            $httpStatus = null;
            $terminal = false;
            if ($sender((string)$row['payload_json'], $error, $httpStatus, $terminal)) {
                tenant_query(
                    $transactionPdo,
                    "UPDATE westy_failure_outbox
                        SET delivered_at=?, last_error='', last_http_status=?
                      WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL",
                    [gmdate('Y-m-d H:i:s'), $httpStatus, (int)$row['id'], $tenantId],
                    $tenantId
                );
                return ['sent' => true, 'dead' => false];
            }
            $attempts = (int)$row['attempts'] + 1;
            $dead = $terminal === true || $attempts >= (int)$row['max_attempts'];
            $safeError = is_string($error) && preg_match('/^[a-z0-9_]{1,64}$/D', $error) === 1
                ? $error : 'delivery_failed';
            $safeStatus = $httpStatus === null ? null : max(0, min(999, $httpStatus));
            tenant_query(
                $transactionPdo,
                'UPDATE westy_failure_outbox
                    SET attempts=?,last_error=?,last_http_status=?,next_attempt_at=?,dead_lettered_at=?
                  WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL',
                [
                    $attempts, $safeError, $safeStatus,
                    gmdate('Y-m-d H:i:s', time() + mp_westy_failure_backoff_seconds($attempts)),
                    $dead ? gmdate('Y-m-d H:i:s') : null,
                    (int)$row['id'], $tenantId,
                ],
                $tenantId
            );
            return ['sent' => false, 'dead' => $dead];
        });
        if ($outcome === null) continue;
        $result['due']++;
        if ($outcome['sent']) $result['sent']++;
        else { $result['failed']++; if ($outcome['dead']) $result['dead']++; }
    }
    return $result;
}
