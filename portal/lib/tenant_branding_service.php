<?php
/** Dedicated, logo-only wire protocol. Secrets are literal UTF-8/ASCII hex strings, not decoded. */
declare(strict_types=1);
require_once __DIR__ . '/tenant_branding.php';

const MP_BRAND_API_PATH = '/api/svc/tenant-branding.php';

function mp_brand_key($key): bool
{
    return is_string($key) && preg_match('/\A[a-f0-9]{64}\z/D', $key) === 1;
}

function mp_brand_keys(array $value, array $expected): bool
{
    $actual = array_keys($value);
    sort($actual); sort($expected);
    return $actual === $expected;
}

/** Count object members outside strings; exact schemas below reject duplicated JSON keys. */
function mp_brand_json(string $raw, int $members): ?array
{
    $string = false; $escape = false; $count = 0;
    for ($i = 0, $n = strlen($raw); $i < $n; ++$i) {
        $c = $raw[$i];
        if ($string) {
            if ($escape) $escape = false;
            elseif ($c === '\\') $escape = true;
            elseif ($c === '"') $string = false;
        } elseif ($c === '"') $string = true;
        elseif ($c === ':') ++$count;
    }
    if ($count !== $members) return null;
    try { $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { return null; }
    return is_array($value) && !array_is_list($value) ? $value : null;
}

function mp_brand_request_signature(string $key, string $app, string $timestamp, string $nonce, string $raw): string
{
    return hash_hmac('sha256', implode("\n", ['8west-msp-brand-v1', 'request', $app, 'POST', MP_BRAND_API_PATH,
        $timestamp, $nonce, hash('sha256', $raw)]), $key);
}

function mp_brand_response_signature(string $key, string $app, int $status, string $timestamp, string $nonce, string $raw): string
{
    return hash_hmac('sha256', implode("\n", ['8west-msp-brand-v1', 'response', $app, (string)$status,
        $timestamp, $nonce, hash('sha256', $raw)]), $key);
}

/** No legacy service_auth, RT keys, or registration path is used. */
function mp_brand_service(PDO|callable $database, array $server, string $raw, array $keys, int $now): array
{
    $app = $server['HTTP_X_8W_BRAND_APP'] ?? '';
    $timestamp = $server['HTTP_X_8W_BRAND_TIMESTAMP'] ?? '';
    $nonce = $server['HTTP_X_8W_BRAND_NONCE'] ?? '';
    $signature = $server['HTTP_X_8W_BRAND_SIGNATURE'] ?? '';
    $key = $keys[$app] ?? null;
    $signed = false;
    $reply = static function (int $status, array $payload) use (&$signed, $key, $app, $timestamp, $nonce): array {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ['status' => $status, 'body' => $body, 'signature' => $signed
            ? mp_brand_response_signature($key, $app, $status, $timestamp, $nonce, $body) : null];
    };
    $error = static fn(int $status, string $code): array => $reply($status, ['version' => 1, 'error' => $code]);
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') return $error(405, 'method_not_allowed');
    if (($server['REQUEST_URI'] ?? '') !== MP_BRAND_API_PATH || strlen($raw) > 512) return $error(400, 'invalid_request');
    if (!in_array($app, ['id', 'safeharbor', 'coastmark'], true) || !mp_brand_key($key)
        || !is_string($timestamp) || preg_match('/\A[0-9]{10}\z/D', $timestamp) !== 1
        || abs($now - (int)$timestamp) > 60 || !is_string($nonce) || preg_match('/\A[a-f0-9]{32}\z/D', $nonce) !== 1
        || !mp_brand_key($signature) || !hash_equals(mp_brand_request_signature($key, $app, $timestamp, $nonce, $raw), $signature)) {
        return $error(401, 'unauthorized');
    }
    $request = mp_brand_json($raw, 2);
    if ($request === null || !mp_brand_keys($request, ['version', 'provider_tenant_slug'])
        || $request['version'] !== 1 || !mp_brand_slug($request['provider_tenant_slug'])) return $error(400, 'invalid_request');
    $signed = true;
    try {
        // Refuse malformed/unconfigured requests before opening any database connection.
        $pdo = $database instanceof PDO ? $database : $database();
        if (!$pdo instanceof PDO) return $error(503, 'unavailable');
        $slug = $request['provider_tenant_slug'];
        $tenant = tenant_registry_lookup($slug, $pdo);
        if (!$tenant || $tenant['status'] !== 'active') return $error(403, 'provider_unavailable');
        return tenant_scope((int)$tenant['id'], static function () use ($pdo, $slug, $nonce, $app, $reply, $error): array {
            $provider = suite_managed_provider($pdo, $slug, false);
            if ($provider === null || (int)$provider['tenant_id'] !== tenant_require()) return $error(403, 'provider_unavailable');
            try {
                $q = $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)');
                $q->execute(['br1:' . $nonce]);
            } catch (PDOException $failure) {
                if (($failure->errorInfo[1] ?? null) === 1062
                    || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $failure->getCode() === '23000'
                        && ($failure->errorInfo[1] ?? null) === 19)) return $error(401, 'unauthorized');
                return $error(503, 'unavailable');
            }
            $brand = mp_brand_read($pdo, tenant_require());
            mp_audit_write($pdo, tenant_require(), null, null, 'tenant_brand_read',
                json_encode(['consumer' => $app, 'provider' => $slug, 'revision' => $brand['revision'], 'result' => 'ok'], JSON_THROW_ON_ERROR), null, true);
            return $reply(200, ['version' => 1, 'provider_tenant_slug' => $slug, 'revision' => $brand['revision'], 'logo' => $brand['logo']]);
        });
    } catch (Throwable $failure) { return $error(503, 'unavailable'); }
}
